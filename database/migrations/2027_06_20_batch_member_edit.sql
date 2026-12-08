-- =====================================================================
--  G-SMaRT Integrated Cooperative System - migration: version 74
--
--  Members & Others > Batch Member Edit: the details of many members edited at once. The members are found by
--  filters (member type, address sub-group, sex, per account, account class ...); the user chooses which of the
--  membership details to show and edits them in a grid, or gives one value to every member found. Each member is
--  saved as Member Information saves it, with the audit trail.
--
--  What it adds
--    pages   Members & Others > Batch Member Edit, under Member Center, given to the roles that have Member
--            Information with the same rights (changing the details takes Edit on the page)
--
--  No table is created or changed, nothing is deleted and no amount changes.
--
--  For an EXISTING database of version 73 or earlier (with the earlier migrations run).
--  New installs do not need it (tools/install.php runs it).
--  Safe to run more than once. Works on MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the database > Import > choose this file > Go
--    Navicat:    right-click the database > Execute SQL File
--    or:         mysql -u root -p your_database < 2027_06_20_batch_member_edit.sql
-- =====================================================================

SET NAMES utf8mb4;

-- run once: 1 when the page is there already
SET @bme_done = (SELECT COUNT(*) FROM pages WHERE page_key = 'coop.member_batch');

-- ---------------------------------------------------------------------
--  1. Members & Others > Batch Member Edit, under Member Center
-- ---------------------------------------------------------------------
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'pages') = 0,
  'SELECT ''pages: table not installed''',
  'INSERT IGNORE INTO pages (page_key, module_id, name, page_type, menu_group, sort_order, show_in_menu, description)
   SELECT ''coop.member_batch'', p.module_id, ''Batch Member Edit'', ''transaction'', p.menu_group, p.sort_order + 5, 1,
          ''The details of many members edited at once: the members found by filters, the details chosen, edited in a grid or one value for every member found.''
     FROM pages p WHERE p.page_key = ''coop.members'''));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------------------------------------------------------------------
--  2. Its rights: those of Member Information
-- ---------------------------------------------------------------------
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'role_page_access') = 0,
  'SELECT ''role_page_access: table not installed''',
  'INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
   SELECT r.role_id, n.id, r.allowed, r.can_create, r.can_edit, r.can_delete, r.can_print, r.can_approve
     FROM role_page_access r
     JOIN pages o ON o.id = r.page_id AND o.page_key = ''coop.member''
     JOIN pages n ON n.page_key = ''coop.member_batch''
    WHERE r.allowed = 1'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------------------------------------------------------------------
--  3. The change in the audit trail (the first time only)
-- ---------------------------------------------------------------------
INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'admin', 'admin.page_access', 'access_change', 'page',
       'Batch Member Edit',
       'Migration 2027_06_20 (version 74): the page Batch Member Edit, given to the roles that have Member Information'
  FROM DUAL
 WHERE @bme_done = 0;

-- Done. Press Ctrl+F5 once in the browser. The page is under Members & Others > Transactions > Batch Member Edit.
