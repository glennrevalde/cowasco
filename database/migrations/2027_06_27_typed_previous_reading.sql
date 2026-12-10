-- =====================================================================
--  G-SMaRT Integrated Cooperative System - migration: version 78
--
--  Water Billing > Reading Entry: the Previous Reading typed by the user, for the migration from the former system
--  (the meter already shows a reading the new system does not know). It can be typed for a water-service account at
--  most twice; after that it is locked and comes from the account's last reading, and only the Present Reading is
--  typed.
--
--  What it adds
--    bill_readings.prev_reading_typed   1 when the previous reading of the reading was typed by the user instead of
--                                       taken from the account's last reading (the two times an account allows are
--                                       counted from it)
--
--  Nothing is deleted and no amount changes. The readings already on file count as not typed.
--
--  For an EXISTING database of version 77 or earlier (with the earlier migrations run).
--  New installs do not need it (tools/install.php runs it).
--  Safe to run more than once. Works on MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the database > Import > choose this file > Go
--    Navicat:    right-click the database > Execute SQL File
--    or:         mysql -u root -p your_database < 2027_06_27_typed_previous_reading.sql
-- =====================================================================

SET NAMES utf8mb4;

-- run once: 1 when the column is there already (or there is no water module)
SET @tpr_done = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'bill_readings') = 0, 1,
  (SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bill_readings' AND column_name = 'prev_reading_typed')));

-- ---------------------------------------------------------------------
--  1. bill_readings.prev_reading_typed
-- ---------------------------------------------------------------------
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'bill_readings') = 0,
  'SELECT ''bill_readings: table not installed (module not in use)''',
  IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bill_readings' AND column_name = 'prev_reading_typed') = 0,
     'ALTER TABLE `bill_readings` ADD COLUMN `prev_reading_typed` TINYINT(1) NOT NULL DEFAULT 0 AFTER `prev_reading`',
     'SELECT ''bill_readings: prev_reading_typed already exists''')));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------------------------------------------------------------------
--  2. The change in the audit trail (the first time only)
-- ---------------------------------------------------------------------
INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'water', 'water.reading_entry', 'edit', 'table',
       'bill_readings',
       'Migration 2027_06_27 (version 78): the Previous Reading can be typed for an account at most twice (bill_readings.prev_reading_typed)'
  FROM DUAL
 WHERE @tpr_done = 0;

-- Done. Press Ctrl+F5 once in the browser.
