<?php
namespace App\Services;

use App\Mail\Mailer;

/**
 * The approval gate: the only place that moves a quotation through
 * draft → awaiting_approval → (changes_needed →) approved → sent, and the
 * linked booking / custom request through its review_status.
 *
 * The rule it enforces everywhere: nothing priced reaches a traveller
 * (quotation or itinerary PDF, the quote page, a payment request) unless
 * the quotation is approved AT ITS CURRENT VERSION. Editing anything that
 * changes the price or the trip bumps `version` and drops the quote back
 * to draft, so an old approval can never cover new numbers.
 *
 * quotations.status keeps its existing meaning (the sales lifecycle:
 * sent, viewed, accepted, converted…). approval_status is separate.
 */
class QuoteApproval
{
    /** Columns whose change makes an approved quote a different offer. */
    public const MATERIAL_FIELDS = [
        'grand_total', 'subtotal', 'vat', 'deposit_amount', 'discount_pct', 'markup_pct', 'discount_amount',
        'start_date', 'duration_days', 'adults', 'children', 'infants', 'rooms',
        'accommodation_level', 'meal_plan', 'itinerary', 'itinerary_id', 'line_items', 'package_id', 'destinations',
    ];

    /** Attachment document types and what releases them. */
    public const QUOTE_DOCS   = ['quotation', 'quotation_itinerary', 'quotation_invoice'];
    public const BOOKING_DOCS = ['booking', 'booking_itinerary', 'booking_invoice'];
    public const CONFIRMED_DOCS = ['voucher'];

    private static ?string $lastRefusal = null;

    // ── People ──────────────────────────────────────────────────────

    public static function actor(\PDO $db, ?int $id): ?array
    {
        if (!$id) return null;
        $s = $db->prepare("SELECT id, username, full_name, email, role, is_active, is_planner, can_approve_quotes
                             FROM admin_users WHERE id = ? LIMIT 1");
        $s->execute([$id]);
        return $s->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    public static function canApprove(?array $actor): bool
    {
        if (!$actor || (int)$actor['is_active'] !== 1) return false;
        if ($actor['role'] === 'superadmin') return true;
        if ($actor['role'] === 'agent') return false;
        return (int)$actor['can_approve_quotes'] === 1;
    }

    public static function isPlanner(?array $actor): bool
    {
        return $actor && (int)$actor['is_active'] === 1 && $actor['role'] !== 'agent' && (int)$actor['is_planner'] === 1;
    }

    // ── State ───────────────────────────────────────────────────────

    /** Approved at the version it is now. */
    public static function isReleased(?array $q): bool
    {
        return $q && ($q['approval_status'] ?? '') === 'approved'
            && $q['approved_version'] !== null
            && (int)$q['approved_version'] === (int)$q['version'];
    }

    /** Approved at this version AND that version has been sent to the client. */
    public static function isSentToTraveller(?array $q): bool
    {
        return self::isReleased($q) && $q['last_sent_version'] !== null
            && (int)$q['last_sent_version'] === (int)$q['version'];
    }

    public static function quote(\PDO $db, int $id, bool $forUpdate = false): ?array
    {
        $s = $db->prepare("SELECT * FROM quotations WHERE id = ? LIMIT 1" . ($forUpdate ? ' FOR UPDATE' : ''));
        $s->execute([$id]);
        return $s->fetch(\PDO::FETCH_ASSOC) ?: null;
    }

    /**
     * May the traveller who owns this booking see prices, PDFs and payment
     * options? True once its quotation has been approved and sent at the
     * current version. A legacy booking with no quotation at all qualifies
     * only once confirmed (money already received before the gate existed).
     */
    public static function bookingReleased(\PDO $db, ?array $booking): bool
    {
        if (!$booking) return false;
        if (($booking['payment_status'] ?? '') === 'cancelled') return false;
        if (!empty($booking['quotation_id'])) {
            return self::isSentToTraveller(self::quote($db, (int)$booking['quotation_id']));
        }
        return ($booking['review_status'] ?? '') === 'confirmed';
    }

    // ── Transitions ─────────────────────────────────────────────────

    /** Planner (or the agent who built it) hands the draft to an approver. */
    public static function submit(\PDO $db, int $qid, int $actorId): array
    {
        return self::transition($db, $qid, function (array $q, \PDO $db) use ($actorId) {
            $actor = self::actor($db, $actorId);
            if (!$actor || (int)$actor['is_active'] !== 1) return self::no('Unknown user.');
            if ($actor['role'] === 'agent' && (int)$q['created_by'] !== $actorId) {
                return self::no('Agents can only submit quotations they created.');
            }
            if (!in_array($q['approval_status'], ['draft', 'changes_needed'], true)) {
                return self::no('Only a draft can be submitted (this one is ' . str_replace('_', ' ', $q['approval_status']) . ').');
            }
            if ((float)$q['grand_total'] <= 0 && empty(json_decode($q['line_items'] ?? '[]', true))) {
                return self::no('Add line items before submitting.');
            }
            $db->prepare("UPDATE quotations SET approval_status = 'awaiting_approval', prepared_by = ?, submitted_at = NOW(),
                                 approval_notes = NULL WHERE id = ?")->execute([$actorId, $q['id']]);
            self::event($db, (int)$q['id'], (int)$q['version'], 'submitted', $actorId);
            self::syncLinked($db, $q, 'awaiting_approval', true);

            // Optional bypass, OFF by default (admin/settings.php).
            if (APPROVAL_SMALL_BOOKING_BYPASS && APPROVAL_SMALL_BOOKING_MAX_USD > 0
                && (float)$q['grand_total'] > 0 && (float)$q['grand_total'] <= APPROVAL_SMALL_BOOKING_MAX_USD) {
                $db->prepare("UPDATE quotations SET approval_status = 'approved', approved_by = NULL, approved_at = NOW(),
                                     approved_version = version, approval_notes = 'auto-approved: small-booking bypass setting' WHERE id = ?")
                   ->execute([$q['id']]);
                self::event($db, (int)$q['id'], (int)$q['version'], 'auto_approved_small_booking', null,
                    'grand total ' . $q['grand_total'] . ' <= ' . APPROVAL_SMALL_BOOKING_MAX_USD);
                return self::yes('Submitted and auto-approved under the small-booking setting.');
            }
            return self::yes('Submitted for approval.');
        });
    }

    /**
     * Approve the current version. The preparer may not approve their own
     * quote, except a superadmin, or an approver who gives a written reason
     * (stored and logged).
     */
    public static function approve(\PDO $db, int $qid, int $actorId, ?string $selfReason = null): array
    {
        return self::transition($db, $qid, function (array $q, \PDO $db) use ($actorId, $selfReason) {
            $actor = self::actor($db, $actorId);
            if (!self::canApprove($actor)) return self::no('You do not have permission to approve quotations.');
            if ($q['approval_status'] !== 'awaiting_approval') {
                return self::no($q['approval_status'] === 'approved' ? 'Already approved.' : 'Only a submitted quotation can be approved.');
            }
            $preparer = (int)($q['prepared_by'] ?: $q['created_by']);
            $reason = trim((string)$selfReason);
            $isSelf = $preparer === $actorId;
            if ($isSelf && $actor['role'] !== 'superadmin' && mb_strlen($reason) < 10) {
                return self::no('You prepared this quotation. Ask another approver, or give a written reason (at least 10 characters) for approving it yourself.');
            }
            $db->prepare("UPDATE quotations SET approval_status = 'approved', approved_by = ?, approved_at = NOW(),
                                 approved_version = version, self_approval_reason = ? WHERE id = ?")
               ->execute([$actorId, $isSelf ? ($reason !== '' ? $reason : 'superadmin') : null, $q['id']]);
            self::event($db, (int)$q['id'], (int)$q['version'], $isSelf ? 'self_approved' : 'approved', $actorId, $isSelf ? $reason : null);
            if ($isSelf) ActivityLog::record('self_approve', 'quotation', (int)$q['id'], ['reason' => $reason, 'version' => (int)$q['version']]);
            return self::yes('Approved version ' . $q['version'] . '.');
        });
    }

    public static function requestChanges(\PDO $db, int $qid, int $actorId, string $notes): array
    {
        return self::transition($db, $qid, function (array $q, \PDO $db) use ($actorId, $notes) {
            if (!self::canApprove(self::actor($db, $actorId))) return self::no('You do not have permission to review quotations.');
            if ($q['approval_status'] !== 'awaiting_approval') return self::no('Only a submitted quotation can be sent back.');
            $notes = trim($notes);
            if ($notes === '') return self::no('Say what needs to change.');
            $db->prepare("UPDATE quotations SET approval_status = 'changes_needed', approval_notes = ? WHERE id = ?")->execute([$notes, $q['id']]);
            self::event($db, (int)$q['id'], (int)$q['version'], 'changes_requested', $actorId, $notes);
            self::syncLinked($db, $q, 'changes_needed');
            return self::yes('Sent back to the planner with your notes.');
        });
    }

    /** Take an approved (or submitted) quote back to draft as a new version. */
    public static function reopen(\PDO $db, int $qid, int $actorId, string $reason = ''): array
    {
        return self::transition($db, $qid, function (array $q, \PDO $db) use ($actorId, $reason) {
            if (self::actor($db, $actorId) === null) return self::no('Unknown user.');
            if (!in_array($q['approval_status'], ['approved', 'awaiting_approval'], true)) return self::no('Nothing to reopen.');
            self::bumpVersion($db, $q, $actorId, 'reopened', trim($reason) ?: null);
            return self::yes('Reopened as version ' . ((int)$q['version'] + 1) . ' (draft).');
        });
    }

    /**
     * Call after saving a quotation with the row as it was before. If a
     * material field changed on a submitted or approved quote, the version
     * goes up and it returns to draft. PDFs already sent stay on record
     * (send() archives them under a versioned file name).
     */
    public static function recordEdit(\PDO $db, int $qid, array $before, ?int $actorId): bool
    {
        if (!in_array($before['approval_status'] ?? 'draft', ['approved', 'awaiting_approval'], true)) return false;
        $after = self::quote($db, $qid);
        if (!$after) return false;
        $changed = [];
        foreach (self::MATERIAL_FIELDS as $f) {
            if (!array_key_exists($f, $before)) continue;
            if (self::norm($f, $before[$f]) !== self::norm($f, $after[$f] ?? null)) $changed[] = $f;
        }
        if (!$changed) return false;
        self::bumpVersion($db, $after, $actorId, 'edited_after_approval', 'changed: ' . implode(', ', $changed));
        return true;
    }

    /**
     * Email the approved quotation + itinerary PDFs with the link to accept
     * and pay. One send per version: a double click cannot send twice.
     */
    public static function send(\PDO $db, int $qid, int $actorId): array
    {
        // 1. Claim this version inside a row lock.
        $claim = self::transition($db, $qid, function (array $q, \PDO $db) use ($actorId) {
            if (!self::actor($db, $actorId)) return self::no('Unknown user.');
            if (!self::isReleased($q)) return self::no('This quotation is not approved at its current version, so it cannot be sent.');
            if ($q['last_sent_version'] !== null && (int)$q['last_sent_version'] === (int)$q['version']) {
                return self::no('Version ' . $q['version'] . ' has already been sent.');
            }
            if (!filter_var($q['client_email'], FILTER_VALIDATE_EMAIL)) return self::no('The client email address is not valid.');
            $token = $q['public_token'] ?: bin2hex(random_bytes(24));
            $db->prepare("UPDATE quotations
                             SET last_sent_version = version, public_token = ?,
                                 status = IF(status IN ('draft','expired','declined'), 'sent', status),
                                 sent_at = NOW(),
                                 valid_until = DATE_ADD(CURDATE(), INTERVAL ? DAY)
                           WHERE id = ?")
               ->execute([$token, max(1, (int)QUOTATION_VALIDITY_DAYS), $q['id']]);
            return self::yes('claimed', ['quote' => self::quote($db, (int)$q['id'])]);
        });
        if (!$claim['ok']) return $claim;
        $q = $claim['quote'];
        $v = (int)$q['version'];

        // 2. Render this version's PDFs under versioned names (kept on record).
        $base = preg_replace('/[^A-Za-z0-9-]/', '', $q['quote_ref']) . '-v' . $v;
        $docs = array_values(array_filter([
            PdfRenderer::renderQuotation($qid, 'Quotation-' . $base),
            PdfRenderer::renderQuotationItinerary($qid, 'Itinerary-' . $base),
        ]));
        foreach ($docs as &$d) { $d['version'] = $v; } unset($d);

        // 3. Queue the email (outside the transaction: the background sender
        //    must be able to see the row, and the gate re-checks at send time).
        $acceptUrl = rtrim(APP_URL, '/') . '/api/quote_view.php?t=' . $q['public_token'];
        $queued = Mailer::queue('quotation_ready', [
            'to_email'       => $q['client_email'],
            'to_name'        => $q['client_name'],
            'client_name'    => $q['client_name'],
            'quote_ref'      => $q['quote_ref'],
            'version'        => $v,
            'grand_total'    => (float)$q['grand_total'],
            'deposit_amount' => (float)$q['deposit_amount'],
            'valid_until'    => $q['valid_until'],
            'accept_url'     => $acceptUrl,
            'has_pdfs'       => count($docs) === 2,
        ], null, null, $docs ?: null);

        if ($queued === false) {
            // Release the claim so it can be retried.
            $db->prepare("UPDATE quotations SET last_sent_version = NULL WHERE id = ? AND last_sent_version = ?")->execute([$qid, $v]);
            self::event($db, $qid, $v, 'send_failed', $actorId, Mailer::lastRefusal());
            return self::no('The email could not be queued' . (Mailer::lastRefusal() ? ': ' . Mailer::lastRefusal() : '.'));
        }

        self::event($db, $qid, $v, 'sent', $actorId, count($docs) === 2 ? null : 'PDF rendering unavailable: sent with the quote link only',
            array_map(fn($d) => ['doc' => $d['doc'], 'file' => $d['name']], $docs));
        self::syncLinked($db, $q, 'sent');

        // Deposit clock starts now, for a booking that already exists.
        $bk = $db->prepare("SELECT booking_ref, amount_paid, payment_status FROM bookings WHERE quotation_id = ? LIMIT 1");
        $bk->execute([$qid]);
        if ($b = $bk->fetch(\PDO::FETCH_ASSOC)) {
            BookingReminderScheduler::scheduleDeposit($db, $b['booking_ref']);
            // Money that arrived before approval: confirm now.
            if ((float)$b['amount_paid'] > 0 || in_array($b['payment_status'], ['deposit_paid', 'fully_paid'], true)) {
                self::markPaymentReceived($db, $b['booking_ref'], 'approved_after_payment');
            }
        }
        return self::yes('Quotation ' . $q['quote_ref'] . ' (version ' . $v . ') sent to ' . $q['client_email'] . '.');
    }

    /**
     * A deposit (or more) is on the booking. Confirms it and sends "Booking
     * Confirmed" exactly once, but only when its quote is approved and sent.
     * Otherwise the payment stays recorded and an admin is alerted: a real
     * payment is never dropped.
     */
    public static function markPaymentReceived(\PDO $db, string $ref, string $source): string
    {
        $s = $db->prepare("SELECT * FROM bookings WHERE booking_ref = ? LIMIT 1");
        $s->execute([$ref]);
        $b = $s->fetch(\PDO::FETCH_ASSOC);
        if (!$b) return 'missing';

        if (!self::bookingReleased($db, $b) && ($b['review_status'] ?? '') !== 'confirmed') {
            ActivityLog::record('payment_before_approval', 'booking', (int)$b['id'], ['booking_ref' => $ref, 'source' => $source]);
            try {
                Mailer::queueAdmin('payment_before_approval_admin', [
                    'booking_ref' => $ref, 'client_name' => $b['full_name'],
                    'amount_paid' => (float)$b['amount_paid'], 'source' => $source,
                ]);
            } catch (\Throwable $e) { error_log('[QuoteApproval] ' . $e->getMessage()); }
            return 'held';
        }

        $upd = $db->prepare("UPDATE bookings SET review_status = 'confirmed' WHERE booking_ref = ? AND review_status <> 'confirmed'");
        $upd->execute([$ref]);
        if ($upd->rowCount() === 0) return 'already_confirmed';

        if (!empty($b['quotation_id'])) {
            $q = self::quote($db, (int)$b['quotation_id']);
            if ($q) self::event($db, (int)$q['id'], (int)$q['version'], 'confirmed', null, $source);
            if ($q && !empty($q['custom_request_id'])) {
                $db->prepare("UPDATE custom_safari_requests SET review_status = 'confirmed' WHERE id = ?")->execute([(int)$q['custom_request_id']]);
            }
        }
        ActivityLog::record('booking_confirmed', 'booking', (int)$b['id'], ['booking_ref' => $ref, 'source' => $source]);
        BookingReminderScheduler::cancelPending($db, $ref, ['deposit_due']);

        $queued = Mailer::queue('booking_confirmation', [
            'to_email'            => $b['email'],
            'to_name'             => $b['full_name'],
            'client_name'         => $b['full_name'],
            'booking_ref'         => $ref,
            'package_name'        => $b['package_name'],
            'travel_date'         => $b['travel_date'],
            'travelers'           => (int)$b['travelers'],
            'accommodation_level' => $b['accommodation_level'],
            'total_amount'        => (float)$b['total_amount'],
            'deposit_amount'      => (float)$b['deposit_amount'],
            'amount_paid'         => (float)$b['amount_paid'],
        ]);
        if ($queued) $db->prepare("UPDATE bookings SET confirmation_email_sent = 1 WHERE booking_ref = ?")->execute([$ref]);
        return 'confirmed';
    }

    // ── Planner workflow on the booking / request itself ────────────

    /** A planner starts work: received → in_review, first response time recorded. */
    public static function startReview(\PDO $db, string $entity, string|int $key, int $actorId): array
    {
        $meta = PlannerAssignment::ENTITIES[$entity] ?? null;
        if (!$meta) return self::no('Unknown record.');
        $actor = self::actor($db, $actorId);
        if (!$actor || $actor['role'] === 'agent') return self::no('Only staff can review requests.');
        $upd = $db->prepare("UPDATE {$meta['table']}
                                SET review_status = 'in_review',
                                    first_response_at = COALESCE(first_response_at, NOW()),
                                    assigned_to = COALESCE(assigned_to, ?),
                                    assigned_at = COALESCE(assigned_at, NOW())
                              WHERE {$meta['key']} = ? AND review_status = 'received'");
        $upd->execute([$actorId, $key]);
        if ($entity === 'custom_request') {
            $db->prepare("UPDATE custom_safari_requests SET status = 'in_review' WHERE id = ? AND status = 'new'")->execute([$key]);
        }
        return $upd->rowCount() ? self::yes('Review started.') : self::no('Already in review or further along.');
    }

    // ── The mailer's gate ───────────────────────────────────────────

    /**
     * Null when every attachment may go to a client right now, otherwise
     * the reason. Every PDF must declare what it is (`doc` or a known
     * `lazy_render` type) and which quotation or booking it belongs to.
     */
    public static function attachmentRefusal(?array $attachments, ?\PDO $db = null): ?string
    {
        if (!$attachments) return null;
        $db ??= \App\Models\Database::getInstance();
        foreach ($attachments as $a) {
            if (!is_array($a)) return 'Malformed attachment.';
            $doc = $a['doc'] ?? $a['lazy_render'] ?? null;
            $isPdf = $doc !== null || str_ends_with(strtolower((string)($a['path'] ?? $a['name'] ?? '')), '.pdf');
            if (!$isPdf) continue;
            if ($doc === null) return 'A PDF attachment did not declare its document type.';

            if (in_array($doc, self::QUOTE_DOCS, true)) {
                $qid = (int)($a['quotation_id'] ?? (isset($a['lazy_render']) ? ($a['arg'] ?? 0) : 0));
                if (!$qid) return "The $doc PDF did not declare its quotation.";
                $q = self::quote($db, $qid);
                if (!self::isReleased($q)) return "Quotation #$qid is not approved at its current version.";
                if (isset($a['version']) && (int)$a['version'] !== (int)$q['version']) return "That PDF is of version {$a['version']}; the quotation is now at version {$q['version']}.";
                continue;
            }
            if (in_array($doc, self::BOOKING_DOCS, true) || in_array($doc, self::CONFIRMED_DOCS, true)) {
                $ref = (string)($a['booking_ref'] ?? (isset($a['lazy_render']) ? ($a['arg'] ?? '') : ''));
                if ($ref === '') return "The $doc PDF did not declare its booking.";
                $s = $db->prepare("SELECT * FROM bookings WHERE booking_ref = ? LIMIT 1");
                $s->execute([$ref]);
                $b = $s->fetch(\PDO::FETCH_ASSOC);
                if (!$b) return "Booking $ref not found.";
                if (in_array($doc, self::CONFIRMED_DOCS, true)) {
                    if (($b['review_status'] ?? '') !== 'confirmed') return "Booking $ref is not confirmed yet.";
                    continue;
                }
                if (!empty($b['quotation_id'])) {
                    if (!self::isReleased(self::quote($db, (int)$b['quotation_id']))) return "Booking $ref's quotation is not approved at its current version.";
                } elseif (($b['review_status'] ?? '') !== 'confirmed') {
                    return "Booking $ref has no approved quotation.";
                }
                continue;
            }
            return "Unknown PDF document type \"$doc\".";
        }
        return null;
    }

    // ── Internals ───────────────────────────────────────────────────

    private static function bumpVersion(\PDO $db, array $q, ?int $actorId, string $action, ?string $notes): void
    {
        $db->prepare("UPDATE quotations SET version = version + 1, approval_status = 'draft',
                             approved_by = NULL, approved_at = NULL, submitted_at = NULL WHERE id = ?")->execute([$q['id']]);
        self::event($db, (int)$q['id'], (int)$q['version'] + 1, $action, $actorId, $notes);
        self::syncLinked($db, $q, 'in_review');
    }

    /** Mirror the quote's stage onto its booking and custom request. Never moves a confirmed one back. */
    private static function syncLinked(\PDO $db, array $q, string $reviewStatus, bool $firstResponse = false): void
    {
        $fr = $firstResponse ? ', first_response_at = COALESCE(first_response_at, NOW())' : '';
        $db->prepare("UPDATE bookings SET review_status = ? $fr WHERE quotation_id = ? AND review_status <> 'confirmed'")
           ->execute([$reviewStatus, $q['id']]);
        if (!empty($q['custom_request_id'])) {
            $db->prepare("UPDATE custom_safari_requests SET review_status = ? $fr WHERE id = ? AND review_status <> 'confirmed'")
               ->execute([$reviewStatus, (int)$q['custom_request_id']]);
            if ($reviewStatus === 'sent') {
                $db->prepare("UPDATE custom_safari_requests SET status = 'quoted' WHERE id = ? AND status IN ('new','in_review')")
                   ->execute([(int)$q['custom_request_id']]);
            }
        }
    }

    public static function event(\PDO $db, int $qid, int $version, string $action, ?int $actorId, ?string $notes = null, ?array $docs = null): void
    {
        $db->prepare("INSERT INTO quotation_approval_events (quotation_id, version, action, actor_id, notes, documents) VALUES (?,?,?,?,?,?)")
           ->execute([$qid, $version, $action, $actorId ?: null, $notes, $docs ? json_encode($docs) : null]);
    }

    /** @return array<int,array<string,mixed>> newest first */
    public static function history(\PDO $db, int $qid): array
    {
        $s = $db->prepare("SELECT e.*, COALESCE(NULLIF(u.full_name,''), u.username) AS actor_name
                             FROM quotation_approval_events e LEFT JOIN admin_users u ON u.id = e.actor_id
                            WHERE e.quotation_id = ? ORDER BY e.id DESC");
        $s->execute([$qid]);
        return $s->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** Next actions this user may take on this quote (for the screens). */
    public static function allowedActions(?array $q, ?array $actor): array
    {
        if (!$q || !$actor) return [];
        $a = [];
        $st = $q['approval_status'];
        $isAgent = $actor['role'] === 'agent';
        if (in_array($st, ['draft', 'changes_needed'], true) && (!$isAgent || (int)$q['created_by'] === (int)$actor['id'])) $a[] = 'submit';
        if ($st === 'awaiting_approval' && self::canApprove($actor)) { $a[] = 'approve'; $a[] = 'request_changes'; }
        if (self::isReleased($q) && !self::isSentToTraveller($q)) $a[] = 'send';
        if (in_array($st, ['approved', 'awaiting_approval'], true) && !$isAgent) $a[] = 'reopen';
        return $a;
    }

    /** Run $fn on the row locked FOR UPDATE, inside a transaction unless one is already open. */
    private static function transition(\PDO $db, int $qid, callable $fn): array
    {
        $own = !$db->inTransaction();
        if ($own) $db->beginTransaction();
        try {
            $q = self::quote($db, $qid, true);
            $res = $q ? $fn($q, $db) : self::no('Quotation not found.');
            if ($own) { $res['ok'] ? $db->commit() : $db->rollBack(); }
            if ($res['ok'] && ($res['message'] ?? '') !== 'claimed') {
                ActivityLog::record('approval', 'quotation', $qid, ['result' => $res['message']]);
            }
            return $res;
        } catch (\Throwable $e) {
            if ($own && $db->inTransaction()) $db->rollBack();
            error_log('[QuoteApproval] ' . $e->getMessage());
            return self::no('Something went wrong; nothing was changed.');
        }
    }

    private static function norm(string $field, mixed $v): string
    {
        if ($v === null || $v === '') return '';
        if (in_array($field, ['line_items', 'itinerary', 'destinations'], true)) {
            $d = json_decode((string)$v, true);
            return $d === null ? (string)$v : json_encode($d);
        }
        if (is_numeric($v)) return (string)round((float)$v, 2);
        return (string)$v;
    }

    private static function yes(string $m, array $extra = []): array { return ['ok' => true, 'message' => $m] + $extra; }
    private static function no(string $m): array { return ['ok' => false, 'message' => $m]; }
}
