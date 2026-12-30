-- Phase 1: approval gate.
--
-- Nothing priced (quotation or itinerary PDF, quote page, payment request)
-- may reach a traveller until a quotation is approved at its current
-- version. All transitions of the columns below go through
-- App\Services\QuoteApproval; no screen writes them directly.
--
-- Every step checks information_schema first, so this file is safe to
-- run again. Backfill at the end runs only on rows still at defaults.

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'approval_status') = 0, 'ALTER TABLE quotations ADD COLUMN approval_status ENUM(''draft'',''awaiting_approval'',''changes_needed'',''approved'') NOT NULL DEFAULT ''draft'' AFTER status', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'prepared_by') = 0, 'ALTER TABLE quotations ADD COLUMN prepared_by INT NULL AFTER approval_status', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'submitted_at') = 0, 'ALTER TABLE quotations ADD COLUMN submitted_at DATETIME NULL AFTER prepared_by', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'approved_by') = 0, 'ALTER TABLE quotations ADD COLUMN approved_by INT NULL AFTER submitted_at', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'approved_at') = 0, 'ALTER TABLE quotations ADD COLUMN approved_at DATETIME NULL AFTER approved_by', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'approved_version') = 0, 'ALTER TABLE quotations ADD COLUMN approved_version INT NULL AFTER approved_at', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'approval_notes') = 0, 'ALTER TABLE quotations ADD COLUMN approval_notes TEXT NULL AFTER approved_version', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'self_approval_reason') = 0, 'ALTER TABLE quotations ADD COLUMN self_approval_reason TEXT NULL AFTER approval_notes', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'last_sent_version') = 0, 'ALTER TABLE quotations ADD COLUMN last_sent_version INT NULL AFTER self_approval_reason', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'is_legacy_approval') = 0, 'ALTER TABLE quotations ADD COLUMN is_legacy_approval TINYINT(1) NOT NULL DEFAULT 0 AFTER last_sent_version', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
-- quotations.prepared_by -> admin_users.id: same column type as admin_users.id; key only if both tables are InnoDB.
SET @rt = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'id');
SET @ct = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'prepared_by');
SET @s = IF(@rt IS NOT NULL AND @ct IS NOT NULL AND @ct <> @rt AND (SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'quotations' AND constraint_name = 'fk_quotations_prepared_by') = 0, CONCAT('ALTER TABLE quotations MODIFY COLUMN prepared_by ', @rt, ' NULL'), 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'quotations' AND constraint_name = 'fk_quotations_prepared_by') = 0, 'UPDATE quotations SET prepared_by = NULL WHERE prepared_by IS NOT NULL AND prepared_by NOT IN (SELECT id FROM admin_users)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @inno = (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('quotations', 'admin_users') AND ENGINE = 'InnoDB') = 2;
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'quotations' AND constraint_name = 'fk_quotations_prepared_by') = 0 AND @inno, 'ALTER TABLE quotations ADD CONSTRAINT fk_quotations_prepared_by FOREIGN KEY (prepared_by) REFERENCES admin_users(id) ON DELETE SET NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
-- quotations.approved_by -> admin_users.id: same column type as admin_users.id; key only if both tables are InnoDB.
SET @rt = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'id');
SET @ct = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'approved_by');
SET @s = IF(@rt IS NOT NULL AND @ct IS NOT NULL AND @ct <> @rt AND (SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'quotations' AND constraint_name = 'fk_quotations_approved_by') = 0, CONCAT('ALTER TABLE quotations MODIFY COLUMN approved_by ', @rt, ' NULL'), 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'quotations' AND constraint_name = 'fk_quotations_approved_by') = 0, 'UPDATE quotations SET approved_by = NULL WHERE approved_by IS NOT NULL AND approved_by NOT IN (SELECT id FROM admin_users)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @inno = (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('quotations', 'admin_users') AND ENGINE = 'InnoDB') = 2;
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'quotations' AND constraint_name = 'fk_quotations_approved_by') = 0 AND @inno, 'ALTER TABLE quotations ADD CONSTRAINT fk_quotations_approved_by FOREIGN KEY (approved_by) REFERENCES admin_users(id) ON DELETE SET NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'quotations' AND index_name = 'idx_quotations_approval_status') = 0, 'ALTER TABLE quotations ADD INDEX idx_quotations_approval_status (approval_status)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'review_status') = 0, 'ALTER TABLE bookings ADD COLUMN review_status ENUM(''received'',''in_review'',''awaiting_approval'',''changes_needed'',''sent'',''confirmed'') NOT NULL DEFAULT ''received'' AFTER payment_status', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'assigned_to') = 0, 'ALTER TABLE bookings ADD COLUMN assigned_to INT NULL AFTER review_status', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'assigned_at') = 0, 'ALTER TABLE bookings ADD COLUMN assigned_at DATETIME NULL AFTER assigned_to', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'review_due_at') = 0, 'ALTER TABLE bookings ADD COLUMN review_due_at DATETIME NULL AFTER assigned_at', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'escalated_at') = 0, 'ALTER TABLE bookings ADD COLUMN escalated_at DATETIME NULL AFTER review_due_at', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
-- bookings.assigned_to -> admin_users.id: same column type as admin_users.id; key only if both tables are InnoDB.
SET @rt = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'id');
SET @ct = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'assigned_to');
SET @s = IF(@rt IS NOT NULL AND @ct IS NOT NULL AND @ct <> @rt AND (SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'bookings' AND constraint_name = 'fk_bookings_assigned_to') = 0, CONCAT('ALTER TABLE bookings MODIFY COLUMN assigned_to ', @rt, ' NULL'), 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'bookings' AND constraint_name = 'fk_bookings_assigned_to') = 0, 'UPDATE bookings SET assigned_to = NULL WHERE assigned_to IS NOT NULL AND assigned_to NOT IN (SELECT id FROM admin_users)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @inno = (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('bookings', 'admin_users') AND ENGINE = 'InnoDB') = 2;
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'bookings' AND constraint_name = 'fk_bookings_assigned_to') = 0 AND @inno, 'ALTER TABLE bookings ADD CONSTRAINT fk_bookings_assigned_to FOREIGN KEY (assigned_to) REFERENCES admin_users(id) ON DELETE SET NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'bookings' AND index_name = 'idx_bookings_review') = 0, 'ALTER TABLE bookings ADD INDEX idx_bookings_review (review_status, review_due_at)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'review_status') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN review_status ENUM(''received'',''in_review'',''awaiting_approval'',''changes_needed'',''sent'',''confirmed'') NOT NULL DEFAULT ''received'' AFTER status', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'assigned_to') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN assigned_to INT NULL AFTER review_status', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'assigned_at') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN assigned_at DATETIME NULL AFTER assigned_to', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'review_due_at') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN review_due_at DATETIME NULL AFTER assigned_at', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'escalated_at') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN escalated_at DATETIME NULL AFTER review_due_at', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
-- custom_safari_requests.assigned_to -> admin_users.id: same column type as admin_users.id; key only if both tables are InnoDB.
SET @rt = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'id');
SET @ct = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'assigned_to');
SET @s = IF(@rt IS NOT NULL AND @ct IS NOT NULL AND @ct <> @rt AND (SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND constraint_name = 'fk_custom_s_assigned_to') = 0, CONCAT('ALTER TABLE custom_safari_requests MODIFY COLUMN assigned_to ', @rt, ' NULL'), 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND constraint_name = 'fk_custom_s_assigned_to') = 0, 'UPDATE custom_safari_requests SET assigned_to = NULL WHERE assigned_to IS NOT NULL AND assigned_to NOT IN (SELECT id FROM admin_users)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @inno = (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('custom_safari_requests', 'admin_users') AND ENGINE = 'InnoDB') = 2;
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND constraint_name = 'fk_custom_s_assigned_to') = 0 AND @inno, 'ALTER TABLE custom_safari_requests ADD CONSTRAINT fk_custom_s_assigned_to FOREIGN KEY (assigned_to) REFERENCES admin_users(id) ON DELETE SET NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND index_name = 'idx_custom_s_review') = 0, 'ALTER TABLE custom_safari_requests ADD INDEX idx_custom_s_review (review_status, review_due_at)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'first_response_at') = 0, 'ALTER TABLE bookings ADD COLUMN first_response_at DATETIME NULL AFTER escalated_at', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'first_response_at') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN first_response_at DATETIME NULL AFTER escalated_at', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'request_ref') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN request_ref VARCHAR(20) NULL AFTER id', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND index_name = 'uniq_custom_request_ref') = 0, 'ALTER TABLE custom_safari_requests ADD UNIQUE INDEX uniq_custom_request_ref (request_ref)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'is_planner') = 0, 'ALTER TABLE admin_users ADD COLUMN is_planner TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'can_approve_quotes') = 0, 'ALTER TABLE admin_users ADD COLUMN can_approve_quotes TINYINT(1) NOT NULL DEFAULT 0 AFTER is_planner', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'last_assigned_at') = 0, 'ALTER TABLE admin_users ADD COLUMN last_assigned_at DATETIME(6) NULL AFTER can_approve_quotes', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;

-- Approval history. Its id columns copy the exact types of quotations.id
-- and admin_users.id (production may use INT UNSIGNED), and its foreign
-- keys are added only where both tables are InnoDB.
SET @qt = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'id');
SET @ut = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'id');
SET @s = CONCAT('CREATE TABLE IF NOT EXISTS quotation_approval_events (',
  'id INT AUTO_INCREMENT PRIMARY KEY, ',
  'quotation_id ', COALESCE(@qt, 'INT'), ' NOT NULL, ',
  'version INT NOT NULL, action VARCHAR(40) NOT NULL, ',
  'actor_id ', COALESCE(@ut, 'INT'), ' NULL, ',
  'notes TEXT NULL, documents JSON NULL, ',
  'created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP, ',
  'KEY idx_qae_quotation (quotation_id, created_at)',
  ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @inno = (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('quotation_approval_events', 'quotations') AND ENGINE = 'InnoDB') = 2;
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'quotation_approval_events' AND constraint_name = 'fk_qae_quotation') = 0 AND @inno, 'ALTER TABLE quotation_approval_events ADD CONSTRAINT fk_qae_quotation FOREIGN KEY (quotation_id) REFERENCES quotations(id) ON DELETE CASCADE', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
-- quotation_approval_events.actor_id -> admin_users.id: same column type as admin_users.id; key only if both tables are InnoDB.
SET @rt = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'id');
SET @ct = (SELECT COLUMN_TYPE FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotation_approval_events' AND column_name = 'actor_id');
SET @s = IF(@rt IS NOT NULL AND @ct IS NOT NULL AND @ct <> @rt AND (SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'quotation_approval_events' AND constraint_name = 'fk_qae_actor') = 0, CONCAT('ALTER TABLE quotation_approval_events MODIFY COLUMN actor_id ', @rt, ' NULL'), 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'quotation_approval_events' AND constraint_name = 'fk_qae_actor') = 0, 'UPDATE quotation_approval_events SET actor_id = NULL WHERE actor_id IS NOT NULL AND actor_id NOT IN (SELECT id FROM admin_users)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @inno = (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('quotation_approval_events', 'admin_users') AND ENGINE = 'InnoDB') = 2;
SET @s = IF((SELECT COUNT(*) FROM information_schema.table_constraints WHERE table_schema = DATABASE() AND table_name = 'quotation_approval_events' AND constraint_name = 'fk_qae_actor') = 0 AND @inno, 'ALTER TABLE quotation_approval_events ADD CONSTRAINT fk_qae_actor FOREIGN KEY (actor_id) REFERENCES admin_users(id) ON DELETE SET NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;

-- Approvers: on by default for superadmin and admin, never for agents.
UPDATE admin_users SET can_approve_quotes = 1 WHERE role IN ('superadmin','admin') AND can_approve_quotes = 0;
UPDATE admin_users SET can_approve_quotes = 0, is_planner = 0 WHERE role = 'agent';

-- Settings (defaults: no small-booking bypass).
INSERT IGNORE INTO settings (`key`, `value`) VALUES ('approval_small_booking_bypass', '0'), ('approval_small_booking_max_usd', '0'), ('review_deadline_hours', '24');

-- Backfill, so existing customers lose nothing. No approver is invented:
-- approved_by and approved_at stay NULL on legacy rows.
UPDATE quotations
   SET approval_status = 'approved', approved_version = version, last_sent_version = version,
       is_legacy_approval = 1,
       approval_notes = 'legacy: already with the client before the approval gate existed'
 WHERE approval_status = 'draft'
   AND is_legacy_approval = 0
   AND status IN ('sent','viewed','negotiating','accepted','converted');

-- amount_paid comes from an older, undated migration that may not have
-- run yet on a fresh install, so it is only used when present.
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'amount_paid') = 0,
  'UPDATE bookings SET review_status = ''confirmed'' WHERE review_status = ''received'' AND payment_status IN (''deposit_paid'',''fully_paid'')',
  'UPDATE bookings SET review_status = ''confirmed'' WHERE review_status = ''received'' AND (amount_paid > 0 OR payment_status IN (''deposit_paid'',''fully_paid''))');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;

UPDATE bookings b
  JOIN quotations q ON q.id = b.quotation_id
   SET b.review_status = 'sent'
 WHERE b.review_status = 'received'
   AND b.payment_status <> 'cancelled'
   AND q.status IN ('sent','viewed','negotiating','accepted','converted');

UPDATE custom_safari_requests SET review_status = 'in_review' WHERE review_status = 'received' AND status = 'in_review';
UPDATE custom_safari_requests SET review_status = 'sent'      WHERE review_status = 'received' AND status = 'quoted';
UPDATE custom_safari_requests SET review_status = 'confirmed' WHERE review_status = 'received' AND status = 'converted';
UPDATE custom_safari_requests SET request_ref = CONCAT('SZV-R', LPAD(id, 6, '0')) WHERE request_ref IS NULL;
