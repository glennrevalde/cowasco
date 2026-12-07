-- =====================================================================
--  G-SMaRT Integrated Cooperative System - migration: version 69
--
--  Report Center, Memorized Reports and Saved Report Layouts move from the Home menu to the Financial menu, as
--  its first section, Reporting (before Lists: Chart of Accounts ...).
--
--  What it changes
--    pages   the three pages: module Financial, menu group "Reporting", their order before the other Financial
--            pages. Page Access Configuration and User Role Configuration list them under Financial.
--
--  The page keys (home.reports, home.memorized, home.report_layouts), the files, the addresses and the rights of
--  every role and user stay as they are: whoever opened the Report Center before opens it now from Financial. The
--  memorized reports, their schedules and the saved layouts are not touched. Nothing is deleted.
--
--  For an EXISTING database of version 68 or earlier (with the earlier migrations run).
--  New installs do not need it (tools/install.php runs it).
--  Safe to run more than once. Works on MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the database > Import > choose this file > Go
--    Navicat:    right-click the database > Execute SQL File
--    or:         mysql -u root -p your_database < 2027_06_13_report_tools_financial.sql
-- =====================================================================

SET NAMES utf8mb4;

SET @coa = (SELECT id FROM modules WHERE code = 'coa' LIMIT 1);
-- run once: the number of the three pages still outside Financial > Reporting (0 when done)
SET @rt_todo = (SELECT COUNT(*) FROM pages p
                 WHERE p.page_key IN ('home.reports', 'home.memorized', 'home.report_layouts')
                   AND (p.module_id <> @coa OR p.menu_group IS NULL OR p.menu_group <> 'Reporting'));
-- the first of the other Financial pages (Chart of Accounts): the three are put just before it
SET @coa_first = (SELECT MIN(p.sort_order) FROM pages p
                   WHERE p.module_id = @coa AND p.page_key NOT IN ('home.reports', 'home.memorized', 'home.report_layouts'));

-- ---------------------------------------------------------------------
--  1. Financial > Reporting, in the order of the menu
-- ---------------------------------------------------------------------
UPDATE pages p
  JOIN (SELECT 'home.reports' AS k, 1 AS n UNION ALL SELECT 'home.memorized', 2 UNION ALL SELECT 'home.report_layouts', 3) o ON o.k = p.page_key
   SET p.module_id = @coa, p.menu_group = 'Reporting', p.sort_order = COALESCE(@coa_first, 4) - 4 + o.n
 WHERE @rt_todo > 0 AND @coa IS NOT NULL;

-- ---------------------------------------------------------------------
--  2. The change in the audit trail (the first time only)
-- ---------------------------------------------------------------------
INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'admin', 'admin.page_access', 'access_change', 'page',
       'Financial > Reporting',
       'Migration 2027_06_13 (version 69): Report Center, Memorized Reports and Saved Report Layouts moved from Home to Financial > Reporting; the rights are unchanged'
  FROM DUAL
 WHERE @rt_todo > 0 AND @coa IS NOT NULL;

-- Done. Press Ctrl+F5 once in the browser. The pages are under Financial > Reporting.
