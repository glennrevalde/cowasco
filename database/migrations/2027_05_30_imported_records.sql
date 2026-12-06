-- =====================================================================
--  G-SMaRT Integrated Cooperative System - migration: version 67
--
--  Members & Others > Imported Records: the savings balances, loans, time deposits and water bill balances the
--  imports brought over from the former system (Opening Balances Import, Import Savings, Import Loans, Import
--  Time Deposits, Upload Bill Balances and Consolidated Import), and only those, corrected or deleted after the
--  import. Each correction posts its own adjusting voucher on the date of the import (a water bill balance: its
--  invoice voided and the corrected one posted on the bill date); the import itself is never changed.
--
--  What it adds
--    import_corrections  one row per correction: the kind (savings, loans, td, water), what was done (edit, delete,
--                        charge: past due interest or penalties added to a loan, uncharge: one taken off), the
--                        record and its number, the member or customer, what it was and what it became, the
--                        adjusting voucher (or the water invoices), the reason, who and when
--    pages               Members & Others > Imported Records, after Consolidated Import, given to the roles that
--                        have Consolidated Import with the same rights (correcting takes Edit on the page,
--                        deleting takes Delete)
--
--  Nothing is deleted and no amount changes.
--
--  For an EXISTING database of version 66 or earlier (with the earlier migrations run).
--  New installs do not need it (tools/install.php runs it).
--  Safe to run more than once. Works on MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the database > Import > choose this file > Go
--    Navicat:    right-click the database > Execute SQL File
--    or:         mysql -u root -p your_database < 2027_05_30_imported_records.sql
-- =====================================================================

SET NAMES utf8mb4;

-- run once: 1 when the page is there already
SET @ir_done = (SELECT COUNT(*) FROM pages WHERE page_key = 'coop.imported_records');

-- ---------------------------------------------------------------------
--  1. The corrections
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS `import_corrections` (
  `id` int(10) UNSIGNED NOT NULL AUTO_INCREMENT,
  `kind` varchar(10) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `action` varchar(12) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `record_id` bigint(20) UNSIGNED NOT NULL,
  `sub_id` bigint(20) UNSIGNED NULL DEFAULT NULL,
  `ref` varchar(60) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `member_name` varchar(190) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `summary` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `before_json` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  `after_json` text CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL,
  `amount_before` decimal(15, 2) NULL DEFAULT NULL,
  `amount_after` decimal(15, 2) NULL DEFAULT NULL,
  `txn_id` bigint(20) UNSIGNED NULL DEFAULT NULL,
  `doc_refs` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NULL DEFAULT NULL,
  `reason` varchar(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci NOT NULL,
  `created_by` int(10) UNSIGNED NULL DEFAULT NULL,
  `created_at` datetime NULL DEFAULT NULL,
  PRIMARY KEY (`id`),
  KEY `ix_ic_record` (`kind`, `record_id`),
  KEY `ix_ic_txn` (`txn_id`),
  KEY `ix_ic_sub` (`sub_id`),
  KEY `ix_ic_created` (`created_at`)
) ENGINE = InnoDB DEFAULT CHARSET = utf8mb4 COLLATE = utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  2. Members & Others > Imported Records (the rights of Consolidated Import)
-- ---------------------------------------------------------------------
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'pages') = 0,
  'SELECT ''pages: table not installed''',
  'INSERT IGNORE INTO pages (page_key, module_id, name, page_type, menu_group, sort_order, show_in_menu, description)
   SELECT ''coop.imported_records'', p.module_id, ''Imported Records'', ''transaction'', p.menu_group, p.sort_order + 1, 1,
          ''The savings balances, loans, time deposits and water bill balances brought over by the imports, corrected or deleted after the import.''
     FROM pages p WHERE p.page_key = ''coop.consolidated_import'''));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'role_page_access') = 0,
  'SELECT ''role_page_access: table not installed''',
  'INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
   SELECT r.role_id, n.id, r.allowed, r.can_create, r.can_edit, r.can_delete, r.can_print, r.can_approve
     FROM role_page_access r
     JOIN pages o ON o.id = r.page_id AND o.page_key = ''coop.consolidated_import''
     JOIN pages n ON n.page_key = ''coop.imported_records''
    WHERE r.allowed = 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------------------------------------------------------------------
--  3. The change in the audit trail (the first time only)
-- ---------------------------------------------------------------------
INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'admin', 'admin.page_access', 'access_change', 'page',
       'Imported Records',
       'Migration 2027_05_30 (version 67): the corrections of imported records and the page, given to the roles that have Consolidated Import'
  FROM DUAL
 WHERE @ir_done = 0;

-- Done. Press Ctrl+F5 once in the browser. The page is under Members & Others > Transactions > Imported Records.
