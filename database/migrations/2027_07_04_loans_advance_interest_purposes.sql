-- =====================================================================
--  G-SMaRT Integrated Cooperative System - migration: version 79
--
--  Loans (workbook v36):
--   - Advance interest: interest of the loan collected on its release, deducted from the proceeds and applied to the
--     first amortizations of the loan as payment of their interest. A loan product can collect it on every release
--     (the interest of the first N amortizations); the Loan Release Form adds, changes or removes it for a loan.
--   - Loans > Setup > Loan Purposes: the purposes offered on the loan application, added and edited there (and from
--     the Purpose box of the application itself).
--
--  What it adds
--    loan_accounts.advance_interest          the advance interest collected on the release of the loan (deducted
--                                            from its proceeds; its payment is on the loan's ledger)
--    loan_products.advance_interest_terms    the number of first amortizations whose interest the product collects
--                                            in advance on every release (0 = none, the default)
--    pages   Loans > Setup > Loan Purposes: the roles that make loan applications add and change the purposes (no
--            Delete); the roles that have Loan Products have its rights, Delete too
--
--  Nothing is deleted and no amount changes: the loans on file have no advance interest, the products collect none.
--
--  For an EXISTING database of version 78 or earlier (with the earlier migrations run).
--  New installs do not need it (tools/install.php runs it).
--  Safe to run more than once. Works on MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the database > Import > choose this file > Go
--    Navicat:    right-click the database > Execute SQL File
--    or:         mysql -u root -p your_database < 2027_07_04_loans_advance_interest_purposes.sql
-- =====================================================================

SET NAMES utf8mb4;

-- run once: 1 when the page is there already
SET @lai_done = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'pages') = 0, 1,
  (SELECT COUNT(*) FROM pages WHERE page_key = 'loan.purposes')));

-- ---------------------------------------------------------------------
--  1. loan_accounts.advance_interest
-- ---------------------------------------------------------------------
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'loan_accounts') = 0,
  'SELECT ''loan_accounts: table not installed''',
  IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'loan_accounts' AND column_name = 'advance_interest') = 0,
     'ALTER TABLE `loan_accounts` ADD COLUMN `advance_interest` DECIMAL(15,2) NOT NULL DEFAULT 0.00 AFTER `total_charges`',
     'SELECT ''loan_accounts: advance_interest already exists''')));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------------------------------------------------------------------
--  2. loan_products.advance_interest_terms
-- ---------------------------------------------------------------------
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'loan_products') = 0,
  'SELECT ''loan_products: table not installed''',
  IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'loan_products' AND column_name = 'advance_interest_terms') = 0,
     'ALTER TABLE `loan_products` ADD COLUMN `advance_interest_terms` SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER `charge_method`',
     'SELECT ''loan_products: advance_interest_terms already exists''')));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------------------------------------------------------------------
--  3. Loans > Setup > Loan Purposes, after Loan Charges
-- ---------------------------------------------------------------------
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'pages') = 0,
  'SELECT ''pages: table not installed''',
  'INSERT IGNORE INTO pages (page_key, module_id, name, page_type, menu_group, sort_order, show_in_menu, description)
   SELECT ''loan.purposes'', p.module_id, ''Loan Purposes'', ''setup'', p.menu_group, p.sort_order + 5, 1,
          ''The purposes offered on the loan application: added, renamed, put in order or switched off.''
     FROM pages p WHERE p.page_key = ''loan.charges'''));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------------------------------------------------------------------
--  4. Its rights (the first time only): the roles that make loan applications add and change the purposes (the New
--     and Edit buttons beside the Purpose box); the roles that set up the loan products have every right, Delete too
-- ---------------------------------------------------------------------
SET @sql = (SELECT IF(
  @lai_done = 1 OR (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'role_page_access') = 0,
  'SELECT ''loan.purposes: rights already given''',
  'INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
   SELECT r.role_id, n.id, 1, r.can_create, r.can_edit, 0, r.can_print, 0
     FROM role_page_access r
     JOIN pages o ON o.id = r.page_id AND o.page_key = ''loan.application''
     JOIN pages n ON n.page_key = ''loan.purposes''
    WHERE r.allowed = 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

SET @sql = (SELECT IF(
  @lai_done = 1 OR (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'role_page_access') = 0,
  'SELECT ''loan.purposes: rights already given''',
  'INSERT INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
   SELECT r.role_id, n.id, 1, r.can_create, r.can_edit, r.can_delete, r.can_print, r.can_approve
     FROM role_page_access r
     JOIN pages o ON o.id = r.page_id AND o.page_key = ''loan.products''
     JOIN pages n ON n.page_key = ''loan.purposes''
    WHERE r.allowed = 1
   ON DUPLICATE KEY UPDATE role_page_access.can_create = GREATEST(role_page_access.can_create, VALUES(can_create)),
                           role_page_access.can_edit = GREATEST(role_page_access.can_edit, VALUES(can_edit)),
                           role_page_access.can_delete = GREATEST(role_page_access.can_delete, VALUES(can_delete)),
                           role_page_access.can_print = GREATEST(role_page_access.can_print, VALUES(can_print)),
                           role_page_access.can_approve = GREATEST(role_page_access.can_approve, VALUES(can_approve))'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------------------------------------------------------------------
--  5. The change in the audit trail (the first time only)
-- ---------------------------------------------------------------------
INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'loan', 'loan.purposes', 'edit', 'table',
       'loan_accounts, loan_products, pages',
       'Migration 2027_07_04 (version 79): advance interest on loan releases, and the page Loan Purposes (add and change: the roles that make loan applications; every right: the roles that have Loan Products)'
  FROM DUAL
 WHERE @lai_done = 0;

-- Done. Press Ctrl+F5 once in the browser. Loan Purposes is under Loans > Setup.
