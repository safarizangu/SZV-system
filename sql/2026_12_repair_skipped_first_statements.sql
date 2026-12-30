-- Repair for statements sql/migrate.php silently skipped before the
-- SqlSplitter fix (December 2026). The old runner dropped the first
-- statement of every migration that opened with a comment header, yet
-- still recorded the file as applied.
--
-- Audited against sql/ci_schema_snapshot.sql (the last dump of a fully
-- migrated database). Only schema that is still missing there is added,
-- and every step checks information_schema first, so this file is safe
-- to run on a database that already has some or all of it.
--
-- Deliberately NOT repeated here (they change or seed real data; a person
-- should decide): the "Arusha Planet Lodge" rename and package cost seed
-- in 2026_09_package_tiers_and_costing.sql / package_costs_seed.sql, and
-- the default admin user in admin_users_setup.sql.

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'rooms') = 0, 'ALTER TABLE bookings ADD COLUMN rooms INT NULL AFTER children', 'DO 0');
PREPARE repair_stmt FROM @s;
EXECUTE repair_stmt;
DEALLOCATE PREPARE repair_stmt;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'airport_pickup') = 0, 'ALTER TABLE bookings ADD COLUMN airport_pickup TINYINT(1) NOT NULL DEFAULT 0 AFTER rooms', 'DO 0');
PREPARE repair_stmt FROM @s;
EXECUTE repair_stmt;
DEALLOCATE PREPARE repair_stmt;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'rooms') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN rooms INT NULL AFTER children', 'DO 0');
PREPARE repair_stmt FROM @s;
EXECUTE repair_stmt;
DEALLOCATE PREPARE repair_stmt;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'airport_pickup') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN airport_pickup TINYINT(1) NOT NULL DEFAULT 0 AFTER rooms', 'DO 0');
PREPARE repair_stmt FROM @s;
EXECUTE repair_stmt;
DEALLOCATE PREPARE repair_stmt;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'created_at' AND seq_in_index = 1) = 0, 'ALTER TABLE bookings ADD INDEX idx_bookings_created_at (created_at)', 'DO 0');
PREPARE repair_stmt FROM @s;
EXECUTE repair_stmt;
DEALLOCATE PREPARE repair_stmt;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'payment_status' AND seq_in_index = 1) = 0, 'ALTER TABLE bookings ADD INDEX idx_bookings_payment_status (payment_status)', 'DO 0');
PREPARE repair_stmt FROM @s;
EXECUTE repair_stmt;
DEALLOCATE PREPARE repair_stmt;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'travel_date' AND seq_in_index = 1) = 0, 'ALTER TABLE bookings ADD INDEX idx_travel_date (travel_date)', 'DO 0');
PREPARE repair_stmt FROM @s;
EXECUTE repair_stmt;
DEALLOCATE PREPARE repair_stmt;

-- Harmless, idempotent data clean-ups that were also skipped.
UPDATE accommodations SET park_key = NULL WHERE park_key = '';
UPDATE leads SET agent_id = NULL WHERE agent_id = 0;
UPDATE packages SET accommodation_level = 'luxury' WHERE accommodation_level = 'Luxury';
