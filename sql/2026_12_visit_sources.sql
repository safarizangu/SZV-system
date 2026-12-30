-- Visit sources (UTM tracking) for every tagged link.
-- Safe to run again. Plain columns and indexes only: no foreign keys and
-- no AFTER clauses, so MariaDB adds them without rebuilding the tables.

-- One row per browser session: its first landing page and its source.
-- No IP address or user agent is stored.
CREATE TABLE IF NOT EXISTS attribution_visits (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  page VARCHAR(190) NOT NULL,
  utm_source VARCHAR(100) NULL,
  utm_medium VARCHAR(100) NULL,
  utm_campaign VARCHAR(100) NULL,
  utm_content VARCHAR(100) NULL,
  utm_term VARCHAR(100) NULL,
  referrer_host VARCHAR(190) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_attr_created (created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Only where the retired AFCON migration (2026_12_afcon.sql) already ran:
-- its NOT NULL "kind" column gets a default so new visits can be stored.
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'attribution_visits' AND column_name = 'kind' AND column_default IS NULL) = 1, 'ALTER TABLE attribution_visits MODIFY kind VARCHAR(20) NOT NULL DEFAULT ''landing''', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;

-- Source of each booking / request. attribution_tracked = 1 only for rows
-- created after this release: older rows are excluded from the KPI page
-- rather than counted as "direct".
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'utm_source') = 0, 'ALTER TABLE bookings ADD COLUMN utm_source VARCHAR(100) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'utm_medium') = 0, 'ALTER TABLE bookings ADD COLUMN utm_medium VARCHAR(100) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'utm_campaign') = 0, 'ALTER TABLE bookings ADD COLUMN utm_campaign VARCHAR(100) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'utm_content') = 0, 'ALTER TABLE bookings ADD COLUMN utm_content VARCHAR(100) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'utm_term') = 0, 'ALTER TABLE bookings ADD COLUMN utm_term VARCHAR(100) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'landing_page') = 0, 'ALTER TABLE bookings ADD COLUMN landing_page VARCHAR(190) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'referrer_host') = 0, 'ALTER TABLE bookings ADD COLUMN referrer_host VARCHAR(190) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'attribution_tracked') = 0, 'ALTER TABLE bookings ADD COLUMN attribution_tracked TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'bookings' AND index_name = 'idx_attr_tracked_created') = 0, 'ALTER TABLE bookings ADD INDEX idx_attr_tracked_created (attribution_tracked, created_at)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'utm_source') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN utm_source VARCHAR(100) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'utm_medium') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN utm_medium VARCHAR(100) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'utm_campaign') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN utm_campaign VARCHAR(100) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'utm_content') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN utm_content VARCHAR(100) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'utm_term') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN utm_term VARCHAR(100) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'landing_page') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN landing_page VARCHAR(190) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'referrer_host') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN referrer_host VARCHAR(190) NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'attribution_tracked') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN attribution_tracked TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND index_name = 'idx_attr_tracked_created') = 0, 'ALTER TABLE custom_safari_requests ADD INDEX idx_attr_tracked_created (attribution_tracked, created_at)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
