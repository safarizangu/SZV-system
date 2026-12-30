-- Phase 2: accommodation level picker.
-- Idempotent: safe to run more than once.
--
-- level_vehicle_map: which vehicle levels (vehicles.level) and which
-- extras go with each accommodation level. Seeded with the PROPOSAL from
-- the project brief, marked 'awaiting_confirmation' until the team
-- confirms or edits it in admin/level_settings.php.

CREATE TABLE IF NOT EXISTS level_vehicle_map (
  level ENUM('budget','midrange','highend','luxury','ultra_luxury') NOT NULL PRIMARY KEY,
  vehicle_levels VARCHAR(100) NOT NULL DEFAULT 'standard',
  extras TEXT NULL,
  status ENUM('awaiting_confirmation','confirmed') NOT NULL DEFAULT 'awaiting_confirmation',
  updated_by INT NULL,
  updated_at TIMESTAMP NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

INSERT IGNORE INTO level_vehicle_map (level, vehicle_levels, extras, status) VALUES
  ('budget',       'standard',         '',                                              'awaiting_confirmation'),
  ('midrange',     'standard,comfort', 'Hot air balloon\nMaasai village visit',          'awaiting_confirmation'),
  ('highend',      'comfort',          'Private tented camps\nSundowners',               'awaiting_confirmation'),
  ('luxury',       'luxury',           'Yacht',                                          'awaiting_confirmation'),
  ('ultra_luxury', 'luxury',           'Private guide\nFly-in\nExclusive camps',         'awaiting_confirmation');

-- What the traveller picked (level, lodge per stop, vehicle), as JSON.
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bookings' AND column_name = 'level_preferences') = 0, 'ALTER TABLE bookings ADD COLUMN level_preferences JSON NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'custom_safari_requests' AND column_name = 'level_preferences') = 0, 'ALTER TABLE custom_safari_requests ADD COLUMN level_preferences JSON NULL', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;

-- An admin marks the lodge to recommend for its park and level. Empty
-- by default: until set, the package's own lodge is the recommendation
-- (when it is at the chosen level), otherwise none is marked.
SET @s = IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'accommodations' AND column_name = 'is_recommended') = 0, 'ALTER TABLE accommodations ADD COLUMN is_recommended TINYINT(1) NOT NULL DEFAULT 0', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;

SET @s = IF((SELECT COUNT(*) FROM information_schema.statistics WHERE table_schema = DATABASE() AND table_name = 'accommodations' AND index_name = 'idx_acc_park_level') = 0, 'ALTER TABLE accommodations ADD INDEX idx_acc_park_level (park_key, level, is_active)', 'DO 0');
PREPARE m FROM @s;
EXECUTE m;
DEALLOCATE PREPARE m;

-- The picker is off until the team turns it on.
INSERT IGNORE INTO settings (`key`, `value`) VALUES ('level_picker_enabled', '0');
