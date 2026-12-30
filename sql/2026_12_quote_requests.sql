-- Quote requests and "customize from a package".
--
-- request_type: 'custom' (the Customize Safari form) or 'package_quote'
-- (Request Quote on the Book Now page: a quotation for a package, with
-- no booking created yet). base_package_id: the package a quote is for,
-- or the package a customized safari started from.
--
-- Plain columns and an index only: no foreign keys and no AFTER clauses,
-- so MariaDB adds them in place without rebuilding the table.
-- Safe to run again.

SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'request_type') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN request_type ENUM(''custom'',''package_quote'') NOT NULL DEFAULT ''custom''', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'base_package_id') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN base_package_id INT NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND index_name = 'idx_custom_s_type') = 0, 'ALTER TABLE custom_safari_requests ADD INDEX idx_custom_s_type (request_type, created_at)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
