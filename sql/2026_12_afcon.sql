-- Phase 3: AFCON 2027 landing page, match-day fixtures, add-ons and
-- visit-source (UTM) tracking. Idempotent: safe to run more than once.
--
-- Nothing here is a business fact: fixtures ship EMPTY (the page hides the
-- match-day picker until an admin adds them), no package is linked (the
-- page shows no price until one is), the capacity notice is OFF, and any
-- add-on activity that does not exist yet is created INACTIVE with price 0
-- ("Price on request") for the team to price and switch on.

CREATE TABLE IF NOT EXISTS afcon_fixtures (
  id INT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  match_date DATE NOT NULL,
  kickoff_time TIME NULL,
  home_team VARCHAR(80) NOT NULL DEFAULT '',
  away_team VARCHAR(80) NOT NULL DEFAULT '',
  stage VARCHAR(60) NOT NULL DEFAULT '',
  city VARCHAR(80) NOT NULL,
  venue VARCHAR(150) NOT NULL DEFAULT '',
  is_active TINYINT(1) NOT NULL DEFAULT 1,
  created_by INT NULL,
  created_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  KEY idx_afcon_fixture_date (is_active, match_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- One row per browser session: its first landing page (kind 'landing')
-- and, separately, its first view of the AFCON page ('afcon_view').
-- No IP address or user agent is stored.
CREATE TABLE IF NOT EXISTS attribution_visits (
  id BIGINT NOT NULL AUTO_INCREMENT PRIMARY KEY,
  kind ENUM('landing','afcon_view') NOT NULL,
  page VARCHAR(190) NOT NULL,
  utm_source VARCHAR(100) NULL,
  utm_medium VARCHAR(100) NULL,
  utm_campaign VARCHAR(100) NULL,
  utm_content VARCHAR(100) NULL,
  utm_term VARCHAR(100) NULL,
  referrer_host VARCHAR(190) NULL,
  created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
  KEY idx_attr_kind_created (kind, created_at)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Source of each booking / custom request. attribution_tracked = 1 only
-- for rows created after this release: older rows (legacy) are left at 0
-- and excluded from the KPI page rather than counted as "direct".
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
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'afcon_interest') = 0, 'ALTER TABLE bookings ADD COLUMN afcon_interest TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'afcon_fixture_id') = 0, 'ALTER TABLE bookings ADD COLUMN afcon_fixture_id INT NULL', 'DO 0');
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
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'afcon_interest') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN afcon_interest TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'afcon_fixture_id') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN afcon_fixture_id INT NULL', 'DO 0');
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

-- Settings (INSERT IGNORE: never overwrites what an admin has set).
INSERT IGNORE INTO settings (`key`, `value`) VALUES
  ('afcon_reel_url', ''),
  ('afcon_package_ids', ''),
  ('afcon_capacity_notice_on', '0'),
  ('afcon_capacity_notice', ''),
  -- One "City|Country" per line. Seeded with cities named in public
  -- reporting on the Kenya-Tanzania-Uganda bid; the team must confirm or
  -- edit them in admin/afcon.php (listed in the deployment notes).
  ('afcon_host_cities', 'Dar es Salaam|Tanzania\nArusha|Tanzania\nNairobi|Kenya\nKampala|Uganda');

-- Add-on activities: create only those with no existing match (by key or
-- by name), inactive and unpriced.
INSERT INTO activities (activity_key, name, description, price, price_unit, category, is_active)
SELECT 'balloon_safari', 'Hot Air Balloon Safari', NULL, 0, 'per_person', 'wildlife', 0 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM activities WHERE activity_key = 'balloon_safari' OR name LIKE '%balloon%');
INSERT INTO activities (activity_key, name, description, price, price_unit, category, is_active)
SELECT 'maasai_visit', 'Maasai Village Visit', NULL, 0, 'per_person', 'culture', 0 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM activities WHERE activity_key = 'maasai_visit' OR name LIKE '%maasai%');
INSERT INTO activities (activity_key, name, description, price, price_unit, category, is_active)
SELECT 'yacht_cruise', 'Yacht Cruise', NULL, 0, 'per_group', 'beach', 0 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM activities WHERE activity_key = 'yacht_cruise' OR name LIKE '%yacht%');
INSERT INTO activities (activity_key, name, description, price, price_unit, category, is_active)
SELECT 'skydiving', 'Skydiving', NULL, 0, 'per_person', 'adventure', 0 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM activities WHERE activity_key = 'skydiving' OR name LIKE '%skydiv%');
INSERT INTO activities (activity_key, name, description, price, price_unit, category, is_active)
SELECT 'scuba_diving', 'Scuba Diving', NULL, 0, 'per_person', 'beach', 0 FROM DUAL
 WHERE NOT EXISTS (SELECT 1 FROM activities WHERE activity_key = 'scuba_diving' OR name LIKE '%scuba%');

-- Which activities the AFCON page offers: the first match for each of the
-- five, active ones preferred. Set once; admin/afcon.php edits it.
INSERT IGNORE INTO settings (`key`, `value`)
SELECT 'afcon_activity_ids', CONCAT_WS(',',
  (SELECT id FROM activities WHERE activity_key = 'balloon_safari' OR name LIKE '%balloon%' ORDER BY is_active DESC, id LIMIT 1),
  (SELECT id FROM activities WHERE activity_key = 'maasai_visit'   OR name LIKE '%maasai%'  ORDER BY is_active DESC, id LIMIT 1),
  (SELECT id FROM activities WHERE activity_key = 'yacht_cruise'   OR name LIKE '%yacht%'   ORDER BY is_active DESC, id LIMIT 1),
  (SELECT id FROM activities WHERE activity_key = 'skydiving'      OR name LIKE '%skydiv%'  ORDER BY is_active DESC, id LIMIT 1),
  (SELECT id FROM activities WHERE activity_key = 'scuba_diving'   OR name LIKE '%scuba%'   ORDER BY is_active DESC, id LIMIT 1)
) FROM DUAL;
