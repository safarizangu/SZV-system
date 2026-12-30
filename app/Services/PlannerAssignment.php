<?php
namespace App\Services;

/**
 * Gives every booking and custom request a named planner and a review
 * deadline (REVIEW_DEADLINE_HOURS, default 24).
 *
 * Round robin among active planners (admin_users.is_planner = 1, never the
 * agent role): the planner assigned longest ago goes next. A MySQL named
 * lock serialises the pick, so two requests submitted in the same instant
 * cannot both land on the same "next" planner.
 *
 * No planners on file: the record is left unassigned (it still gets a
 * deadline) and the caller is told, so it can alert the admin.
 */
class PlannerAssignment
{
    public const ENTITIES = [
        'booking'        => ['table' => 'bookings',               'key' => 'booking_ref'],
        'custom_request' => ['table' => 'custom_safari_requests', 'key' => 'id'],
    ];

    public static function deadlineHours(): int
    {
        return max(1, (int)(defined('REVIEW_DEADLINE_HOURS') ? REVIEW_DEADLINE_HOURS : 24));
    }

    /**
     * Auto-assign one record. Returns the planner id, or null when there is
     * no active planner (the record keeps its deadline either way).
     */
    public static function assign(\PDO $db, string $entity, string|int $key): ?int
    {
        $meta = self::ENTITIES[$entity] ?? null;
        if (!$meta) throw new \InvalidArgumentException("Unknown entity $entity");

        $locked = (int)$db->query("SELECT GET_LOCK('szv_planner_round_robin', 5)")->fetchColumn() === 1;
        try {
            $plannerId = $db->query("
                SELECT id FROM admin_users
                 WHERE is_planner = 1 AND is_active = 1 AND role <> 'agent'
                 ORDER BY last_assigned_at IS NOT NULL, last_assigned_at, id
                 LIMIT 1
            ")->fetchColumn();
            $plannerId = $plannerId ? (int)$plannerId : null;

            $db->prepare("UPDATE {$meta['table']}
                             SET assigned_to = ?, assigned_at = IF(? IS NULL, NULL, NOW()),
                                 review_due_at = COALESCE(review_due_at, DATE_ADD(NOW(), INTERVAL " . self::deadlineHours() . " HOUR))
                           WHERE {$meta['key']} = ?")
               ->execute([$plannerId, $plannerId, $key]);

            if ($plannerId) {
                $db->prepare("UPDATE admin_users SET last_assigned_at = NOW(6) WHERE id = ?")->execute([$plannerId]);
            }
        } finally {
            if ($locked) $db->query("SELECT RELEASE_LOCK('szv_planner_round_robin')");
        }

        ActivityLog::record('assign_planner', $entity, is_int($key) ? $key : null,
            ['key' => $key, 'planner_id' => $plannerId, 'mode' => 'round_robin']);
        return $plannerId;
    }

    /** Manual override by an admin or approver. $plannerId null = unassign. */
    public static function reassign(\PDO $db, string $entity, string|int $key, ?int $plannerId, ?int $actorId): array
    {
        $meta = self::ENTITIES[$entity] ?? null;
        if (!$meta) return ['ok' => false, 'message' => 'Unknown record type.'];

        $actor = QuoteApproval::actor($db, $actorId);
        if (!$actor || !(in_array($actor['role'], ['admin', 'superadmin'], true) || QuoteApproval::canApprove($actor))) {
            return ['ok' => false, 'message' => 'Only an admin or an approver can reassign a planner.'];
        }
        if ($plannerId !== null) {
            $p = QuoteApproval::actor($db, $plannerId);
            if (!$p || !QuoteApproval::isPlanner($p)) {
                return ['ok' => false, 'message' => 'That person is not an active planner.'];
            }
        }
        $db->prepare("UPDATE {$meta['table']} SET assigned_to = ?, assigned_at = IF(? IS NULL, NULL, NOW()) WHERE {$meta['key']} = ?")
           ->execute([$plannerId, $plannerId, $key]);
        ActivityLog::record('assign_planner', $entity, is_int($key) ? $key : null,
            ['key' => $key, 'planner_id' => $plannerId, 'mode' => 'manual']);
        return ['ok' => true, 'message' => $plannerId ? 'Planner reassigned.' : 'Planner removed.'];
    }

    /** @return array<int,array{id:int,full_name:string}> */
    public static function planners(\PDO $db): array
    {
        return $db->query("SELECT id, COALESCE(NULLIF(full_name,''), username) AS full_name
                             FROM admin_users WHERE is_planner = 1 AND is_active = 1 AND role <> 'agent'
                            ORDER BY full_name")->fetchAll(\PDO::FETCH_ASSOC);
    }

    /** First name only, for traveller-facing copy ("In review by Amina"). */
    public static function firstName(?string $fullName): string
    {
        $fullName = trim((string)$fullName);
        return $fullName === '' ? '' : explode(' ', $fullName)[0];
    }
}
