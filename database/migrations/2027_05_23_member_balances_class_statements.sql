-- =====================================================================
--  G-SMaRT Integrated Cooperative System - migration: version 64 (workbook v26)
--
--  Four reports of Members & Others, each given to every role that opens the report it comes from, with the
--  same Print right:
--    Member Master List per Detailed Account   (from Member Master List)
--    Statement of Financial Condition by Class (from Statement of Financial Condition)
--    Statement of Operations by Class          (from Statement of Operations)
--    Statement of Changes in Equity by Class   (from Statement of Changes in Equity)
--  Each is listed right after the report it comes from (Report Center, the side menu).
--
--  The other changes of version 64 need nothing in the database: the Water bills balance of the member panel
--  and the drill-down of its five balances (Member Information), and the Water bills column of the Member
--  Master List. No table and no amount is changed.
--
--  For an EXISTING database of version 63 or earlier (with the earlier migrations run).
--  New installs do not need it (tools/install.php runs it).
--  Safe to run more than once. Works on MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the database > Import > choose this file > Go
--    Navicat:    right-click the database > Execute SQL File
--    or:         mysql -u root -p your_database < 2027_05_23_member_balances_class_statements.sql
-- =====================================================================

SET NAMES utf8mb4;

-- run once: 4 when the four pages are there already
SET @mbc_done = (SELECT COUNT(*) FROM pages WHERE page_key IN ('rpt.coop_member_accounts', 'rpt.coop_sfc_class', 'rpt.coop_sop_class', 'rpt.coop_sce_class'));

SET @m_coop = COALESCE((SELECT module_id FROM pages WHERE page_key = 'rpt.coop_members' LIMIT 1), (SELECT id FROM modules WHERE code = 'coop' LIMIT 1));
SET @s_mem = (SELECT COALESCE(MAX(sort_order), 2270) FROM pages WHERE page_key = 'rpt.coop_members');
SET @s_sfc = (SELECT COALESCE(MAX(sort_order), 2310) FROM pages WHERE page_key = 'rpt.coop_sfc');
SET @s_sop = (SELECT COALESCE(MAX(sort_order), 2320) FROM pages WHERE page_key = 'rpt.coop_sop');
SET @s_sce = (SELECT COALESCE(MAX(sort_order), 2330) FROM pages WHERE page_key = 'rpt.coop_sce');

-- ---------------------------------------------------------------------
--  1. The four report pages
-- ---------------------------------------------------------------------

INSERT IGNORE INTO pages (page_key, module_id, name, page_type, menu_group, sort_order, show_in_menu) VALUES
  ('rpt.coop_member_accounts', @m_coop, 'Member Master List per Detailed Account',   'report', 'Reports', @s_mem + 5, 1),
  ('rpt.coop_sfc_class',       @m_coop, 'Statement of Financial Condition by Class', 'report', 'Reports', @s_sfc + 5, 1),
  ('rpt.coop_sop_class',       @m_coop, 'Statement of Operations by Class',          'report', 'Reports', @s_sop + 5, 1),
  ('rpt.coop_sce_class',       @m_coop, 'Statement of Changes in Equity by Class',   'report', 'Reports', @s_sce + 5, 1);

-- how many rights each page has already (none: a new page)
SET @r_mem = (SELECT COUNT(*) FROM role_page_access x JOIN pages p ON p.id = x.page_id WHERE p.page_key = 'rpt.coop_member_accounts');
SET @r_sfc = (SELECT COUNT(*) FROM role_page_access x JOIN pages p ON p.id = x.page_id WHERE p.page_key = 'rpt.coop_sfc_class');
SET @r_sop = (SELECT COUNT(*) FROM role_page_access x JOIN pages p ON p.id = x.page_id WHERE p.page_key = 'rpt.coop_sop_class');
SET @r_sce = (SELECT COUNT(*) FROM role_page_access x JOIN pages p ON p.id = x.page_id WHERE p.page_key = 'rpt.coop_sce_class');

-- ---------------------------------------------------------------------
--  2. The rights: every role that opens the report each one comes from, with the same Print right (a page that
--     has rights already keeps them as they were set on Page Access Configuration)
-- ---------------------------------------------------------------------

INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, 0, 0, 0, src.can_print, 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key = 'rpt.coop_members'
  JOIN pages dst ON dst.page_key = 'rpt.coop_member_accounts'
 WHERE src.allowed = 1 AND @r_mem = 0;

INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, 0, 0, 0, src.can_print, 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key = 'rpt.coop_sfc'
  JOIN pages dst ON dst.page_key = 'rpt.coop_sfc_class'
 WHERE src.allowed = 1 AND @r_sfc = 0;

INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, 0, 0, 0, src.can_print, 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key = 'rpt.coop_sop'
  JOIN pages dst ON dst.page_key = 'rpt.coop_sop_class'
 WHERE src.allowed = 1 AND @r_sop = 0;

INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
SELECT src.role_id, dst.id, 1, 0, 0, 0, src.can_print, 0
  FROM role_page_access src
  JOIN pages sp  ON sp.id = src.page_id AND sp.page_key = 'rpt.coop_sce'
  JOIN pages dst ON dst.page_key = 'rpt.coop_sce_class'
 WHERE src.allowed = 1 AND @r_sce = 0;

-- ---------------------------------------------------------------------
--  3. The change in the audit trail (the first time only)
-- ---------------------------------------------------------------------

INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'admin', 'admin.page_access', 'access_change', 'page',
       'Member Master List per Detailed Account; Statement of Financial Condition, Operations and Changes in Equity by Class',
       'Migration 2027_05_23 (version 64): the four report pages, given to the roles that open the reports they come from'
  FROM DUAL
 WHERE @mbc_done = 0;

-- Done. Press Ctrl+F5 once in the browser. The reports are under Members & Others > Reports and in the Report Center.
