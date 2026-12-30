-- Phase 1: approval gate.
--
-- Nothing priced (quotation or itinerary PDF, quote page, payment request)
-- may reach a traveller until a quotation is approved at its current
-- version. All transitions of the columns below go through
-- App\Services\QuoteApproval; no screen writes them directly.
--
-- Safe to run again: every step checks information_schema first.
--
-- No foreign keys and no AFTER clauses, on purpose. On production
-- (MariaDB) adding a foreign key rebuilds the whole table and re-checks
-- the table's existing keys, which failed there with errno 150. Plain
-- columns and indexes are added in place, without a rebuild. The
-- application keeps these ids consistent itself (users are deactivated,
-- not deleted).

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'approval_status') = 0, 'ALTER TABLE quotations ADD COLUMN approval_status ENUM(''draft'',''awaiting_approval'',''changes_needed'',''approved'') NOT NULL DEFAULT ''draft''', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'prepared_by') = 0, 'ALTER TABLE quotations ADD COLUMN prepared_by INT NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'submitted_at') = 0, 'ALTER TABLE quotations ADD COLUMN submitted_at DATETIME NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'approved_by') = 0, 'ALTER TABLE quotations ADD COLUMN approved_by INT NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'approved_at') = 0, 'ALTER TABLE quotations ADD COLUMN approved_at DATETIME NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'approved_version') = 0, 'ALTER TABLE quotations ADD COLUMN approved_version INT NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'approval_notes') = 0, 'ALTER TABLE quotations ADD COLUMN approval_notes TEXT NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'self_approval_reason') = 0, 'ALTER TABLE quotations ADD COLUMN self_approval_reason TEXT NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'last_sent_version') = 0, 'ALTER TABLE quotations ADD COLUMN last_sent_version INT NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'quotations' AND column_name = 'is_legacy_approval') = 0, 'ALTER TABLE quotations ADD COLUMN is_legacy_approval TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'review_status') = 0, 'ALTER TABLE bookings ADD COLUMN review_status ENUM(''received'',''in_review'',''awaiting_approval'',''changes_needed'',''sent'',''confirmed'') NOT NULL DEFAULT ''received''', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'assigned_to') = 0, 'ALTER TABLE bookings ADD COLUMN assigned_to INT NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'assigned_at') = 0, 'ALTER TABLE bookings ADD COLUMN assigned_at DATETIME NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'review_due_at') = 0, 'ALTER TABLE bookings ADD COLUMN review_due_at DATETIME NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'escalated_at') = 0, 'ALTER TABLE bookings ADD COLUMN escalated_at DATETIME NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'first_response_at') = 0, 'ALTER TABLE bookings ADD COLUMN first_response_at DATETIME NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'review_status') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN review_status ENUM(''received'',''in_review'',''awaiting_approval'',''changes_needed'',''sent'',''confirmed'') NOT NULL DEFAULT ''received''', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'assigned_to') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN assigned_to INT NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'assigned_at') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN assigned_at DATETIME NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'review_due_at') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN review_due_at DATETIME NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'escalated_at') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN escalated_at DATETIME NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'first_response_at') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN first_response_at DATETIME NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'request_ref') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN request_ref VARCHAR(20) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'is_planner') = 0, 'ALTER TABLE admin_users ADD COLUMN is_planner TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'can_approve_quotes') = 0, 'ALTER TABLE admin_users ADD COLUMN can_approve_quotes TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'admin_users' AND column_name = 'last_assigned_at') = 0, 'ALTER TABLE admin_users ADD COLUMN last_assigned_at DATETIME(6) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'quotations' AND index_name = 'idx_quotations_approval_status') = 0, 'ALTER TABLE quotations ADD INDEX idx_quotations_approval_status (approval_status)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'bookings' AND index_name = 'idx_bookings_review') = 0, 'ALTER TABLE bookings ADD INDEX idx_bookings_review (review_status, review_due_at)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'bookings' AND index_name = 'idx_bookings_assigned_to') = 0, 'ALTER TABLE bookings ADD INDEX idx_bookings_assigned_to (assigned_to)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND index_name = 'idx_custom_s_review') = 0, 'ALTER TABLE custom_safari_requests ADD INDEX idx_custom_s_review (review_status, review_due_at)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND index_name = 'idx_custom_s_assigned_to') = 0, 'ALTER TABLE custom_safari_requests ADD INDEX idx_custom_s_assigned_to (assigned_to)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND index_name = 'uniq_custom_request_ref') = 0, 'ALTER TABLE custom_safari_requests ADD UNIQUE INDEX uniq_custom_request_ref (request_ref)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;

CREATE TABLE IF NOT EXISTS quotation_approval_events (
  id INT AUTO_INCREMENT PRIMARY KEY,
  quotation_id INT NOT NULL,
  version INT NOT NULL,
  action VARCHAR(40) NOT NULL,
  actor_id INT NULL,
  notes TEXT NULL,
  documents LONGTEXT NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_qae_quotation (quotation_id, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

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

-- amount_paid comes from an older migration that may not have run on a
-- fresh install, so it is only used when present.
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
