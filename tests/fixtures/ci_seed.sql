-- Minimal rows the test suite reads from the database (CI loads this after
-- sql/ci_schema_snapshot.sql). Values are the ones documented in
-- tests/suites/ItineraryQuoteBuilderTest.php. Test data only: never load
-- this into a real database.
INSERT IGNORE INTO park_fees (park_key, name, adult_fee, child_fee, vehicle_fee) VALUES
  ('tarangire', 'Tarangire National Park', 53, 18, 0),
  ('serengeti', 'Serengeti National Park', 70, 20, 0);
INSERT INTO accommodations (name, level, rate_per_room, rate_per_person, single_supplement, child_rate, is_active)
  SELECT 'Tarangire River Camp', 'midrange', 0, 55, 10, 25, 1 FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM accommodations WHERE name = 'Tarangire River Camp');
INSERT INTO accommodations (name, level, rate_per_room, rate_per_person, is_active)
  SELECT 'Arusha Planet Lodge', 'midrange', 250, 0, 1 FROM DUAL
  WHERE NOT EXISTS (SELECT 1 FROM accommodations WHERE name = 'Arusha Planet Lodge');
