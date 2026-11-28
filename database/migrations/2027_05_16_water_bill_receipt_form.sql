-- =====================================================================
--  G-SMaRT Integrated Cooperative System - migration: version 61, the water bill form
--
--  The Print Receipt of the water bill / collection receipt (Collections, Payment History) prints on the
--  cooperative's pre-printed water bill form: a sheet of 8.5 x 8 inches with four forms of about 4.25 x 4 inches,
--  two receipts of two copies. Each receipt prints on one row of 8.5 x 4 inches, the COWASSCO's copy on the left
--  and the Consumer's copy on the right; only the entries print (the form has the frames, the titles and the
--  labels), in black Arial Bold for a ribbon printer (Epson LX-310), with no header or footer of the browser.
--
--  What it changes (company settings only; no table, no amount)
--    1. Company, Security & Closing Date > Water Billing > Collection: print receipt type becomes Pre-Printed (it
--       was Printed: the whole receipt on Letter bond paper).
--    2. A layout of the water bill saved on Receipt Layout Setup for Letter bond paper (the default before version
--       61) or for the former 22 x 10 cm form is put aside, so the receipt prints on the new form; a copy of it is
--       kept in the setting water_receipt_layout_collection_before_v61. A layout made for another paper stays.
--    3. Records when it did so (setting water_bill_form_since): run again, it changes nothing, so a choice made
--       later on those pages stays.
--
--  For an EXISTING database of version 60 or earlier (with the earlier migrations run).
--  New installs do not need it (tools/install.php runs it).
--  Safe to run more than once. Works on MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the database > Import > choose this file > Go
--    Navicat:    right-click the database > Execute SQL File
--    or:         mysql -u root -p your_database < 2027_05_16_water_bill_receipt_form.sql
-- =====================================================================

SET NAMES utf8mb4;

-- run once: 1 when this script has run before
SET @wbf_done = (SELECT COUNT(*) FROM settings WHERE setting_key = 'water_bill_form_since');

-- ---------------------------------------------------------------------
--  1. A saved layout for Letter bond paper or the former 22 x 10 cm form: a copy kept, then put aside
-- ---------------------------------------------------------------------

INSERT IGNORE INTO settings (setting_key, setting_value)
SELECT 'water_receipt_layout_collection_before_v61', s.setting_value
  FROM settings s
 WHERE @wbf_done = 0
   AND s.setting_key = 'water_receipt_layout_collection'
   AND (s.setting_value LIKE '{"setup":{"page_width":12240,"page_height":15840,%'
        OR s.setting_value LIKE '{"setup":{"page_width":12474,"page_height":5670,%');

UPDATE settings
   SET setting_value = ''
 WHERE @wbf_done = 0
   AND setting_key = 'water_receipt_layout_collection'
   AND (setting_value LIKE '{"setup":{"page_width":12240,"page_height":15840,%'
        OR setting_value LIKE '{"setup":{"page_width":12474,"page_height":5670,%');

-- ---------------------------------------------------------------------
--  2. The Print Receipt of the water bill: Pre-Printed
-- ---------------------------------------------------------------------

INSERT INTO settings (setting_key, setting_value) VALUES ('water_collection_receipt_type', 'preprinted')
    ON DUPLICATE KEY UPDATE setting_value = IF(@wbf_done = 0, 'preprinted', setting_value);

-- ---------------------------------------------------------------------
--  3. Record when it was done, and the change in the audit trail
-- ---------------------------------------------------------------------

INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'water', 'water.receipt_layouts', 'edit', 'setting',
       'Receipt layout: Water bill / collection receipt',
       'Migration 2027_05_16 (version 61): the water bill prints Pre-Printed on the water bill form 8.5 x 4 in, two copies side by side; a layout for Letter or 22 x 10 cm put aside (copy: water_receipt_layout_collection_before_v61)'
  FROM DUAL
 WHERE @wbf_done = 0;

INSERT IGNORE INTO settings (setting_key, setting_value) VALUES ('water_bill_form_since', DATE_FORMAT(NOW(), '%Y-%m-%d %H:%i:%s'));

-- Done. Next steps in the application:
--   Water Billing > Setup > Receipt Layout Setup: Print a test page on a form; move an entry or the whole receipt there
--   if the printer needs it (Top and Left margins).
--   Set the Epson LX-310 to the paper "Water bill form 8.5 x 4 in" (see UPGRADE_v61.txt).
