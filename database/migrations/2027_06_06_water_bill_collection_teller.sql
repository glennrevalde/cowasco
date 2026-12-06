-- =====================================================================
--  G-SMaRT Integrated Cooperative System - migration: version 68
--
--  The water cashier's pages move from the Water Billing menu to the Teller menu, as its section
--  Water Bill Collection: Collection Management, Collections (Cashier), Payment History and Disconnection
--  Management, with the pages opened from them (Other Payments Collection, Other Payments, Collection Receipt
--  Print, Collection Corrections, Customer Ledger). They follow Official Receipt List, before the teller's reports.
--
--  What it changes
--    pages   the nine pages: module Teller, menu group "Water Bill Collection", their order after Official
--            Receipt List (the pages after it move down to make room). Page Access Configuration and User Role
--            Configuration list them under Teller.
--
--  The page keys, the files, the addresses and the rights of every role and user stay as they are: whoever opened
--  Collections (Cashier) before opens it now from Teller. Nothing is deleted and no amount changes.
--
--  For an EXISTING database of version 67 or earlier (with the earlier migrations run).
--  New installs do not need it (tools/install.php runs it).
--  Safe to run more than once. Works on MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the database > Import > choose this file > Go
--    Navicat:    right-click the database > Execute SQL File
--    or:         mysql -u root -p your_database < 2027_06_06_water_bill_collection_teller.sql
-- =====================================================================

SET NAMES utf8mb4;

SET @teller  = (SELECT id FROM modules WHERE code = 'teller' LIMIT 1);
SET @rcpt    = (SELECT sort_order FROM pages WHERE page_key = 'teller.receipts' LIMIT 1);
-- run once: the number of the nine pages still outside Teller > Water Bill Collection (0 when done or not installed)
SET @wbc_todo = (SELECT COUNT(*) FROM pages p
                  WHERE p.page_key IN ('water.collection_management', 'water.water_bills_collection', 'water.other_payments_collection',
                                       'water.other_payments', 'water.payment_history', 'water.disconnection_management',
                                       'water.collection_receipt', 'water.collection_corrections', 'water.customer_ledger')
                    AND (p.module_id <> @teller OR p.menu_group IS NULL OR p.menu_group <> 'Water Bill Collection'));

-- ---------------------------------------------------------------------
--  1. Room after Official Receipt List: the pages after it move down by ten
-- ---------------------------------------------------------------------
UPDATE pages SET sort_order = sort_order + 10
 WHERE @wbc_todo > 0 AND @teller IS NOT NULL AND @rcpt IS NOT NULL AND sort_order > @rcpt;

-- ---------------------------------------------------------------------
--  2. Teller > Water Bill Collection, in the order of the menu
-- ---------------------------------------------------------------------
UPDATE pages p
  JOIN (SELECT 'water.collection_management' AS k, 1 AS n UNION ALL SELECT 'water.water_bills_collection', 2
        UNION ALL SELECT 'water.other_payments_collection', 3 UNION ALL SELECT 'water.other_payments', 4
        UNION ALL SELECT 'water.payment_history', 5 UNION ALL SELECT 'water.disconnection_management', 6
        UNION ALL SELECT 'water.collection_receipt', 7 UNION ALL SELECT 'water.collection_corrections', 8
        UNION ALL SELECT 'water.customer_ledger', 9) o ON o.k = p.page_key
   SET p.module_id = @teller, p.menu_group = 'Water Bill Collection', p.sort_order = COALESCE(@rcpt, p.sort_order) + o.n
 WHERE @wbc_todo > 0 AND @teller IS NOT NULL;

-- ---------------------------------------------------------------------
--  3. The change in the audit trail (the first time only)
-- ---------------------------------------------------------------------
INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'admin', 'admin.page_access', 'access_change', 'page',
       'Water Bill Collection',
       'Migration 2027_06_06 (version 68): Collection Management, Collections (Cashier), Payment History and Disconnection Management (and the pages opened from them) moved from Water Billing to Teller > Water Bill Collection; the rights are unchanged'
  FROM DUAL
 WHERE @wbc_todo > 0 AND @teller IS NOT NULL;

-- Done. Press Ctrl+F5 once in the browser. The pages are under Teller > Water Bill Collection.
