-- =====================================================================
--  G-SMaRT Integrated Cooperative System - migration: version 80
--
--  Installment invoices (workbook v37):
--   - Customers > Create Installment Invoices: an invoice paid in equal amortizations (monthly or semi-monthly over
--     a number of months, no interest), less a downpayment received through Receive Payments, with its amortization
--     schedule. Its dues show in Receive Payments and the Point of Sale, the A/R aging follows the schedule, and an
--     overdue amortization can be charged a penalty (Assess Finance Charges).
--   - Terms: the installment terms (3 Months, 6 Months, 12 Months...) are terms with a number of months; terms are
--     added and edited from the Terms box of the invoices (the New and Edit buttons beside it).
--
--  What it adds
--    terms.installment_months     the number of months of an installment term (0 = an ordinary term in days)
--    terms                        3 Months, 6 Months, 12 Months, 24 Months (the first time, when there is none yet)
--    installment_plans            the plan of each installment invoice: months, mode of payment, first due date,
--                                 downpayment (and the payment it came from), penalty rate and grace days
--    installment_schedule         its amortizations: the downpayment (no. 0) and each amortization with its due date
--    sequences                    installment_invoice: their own numbers, INS-00001
--    pages   Customers > Create Installment Invoices, after Create Invoices, with the rights of Create Invoices
--
--  Nothing is deleted and no amount changes: the invoices on file stay as they are.
--
--  For an EXISTING database of version 79 or earlier (with the earlier migrations run).
--  New installs do not need it (tools/install.php runs it).
--  Safe to run more than once. Works on MySQL 5.5.3+ / 5.6 / 5.7 / 8.x and MariaDB 5.5+.
--
--  How to run (back up the database first):
--    phpMyAdmin: click the database > Import > choose this file > Go
--    Navicat:    right-click the database > Execute SQL File
--    or:         mysql -u root -p your_database < 2027_07_11_installment_invoices.sql
-- =====================================================================

SET NAMES utf8mb4;

-- run once: 1 when the page is there already
SET @ii_done = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'pages') = 0, 1,
  (SELECT COUNT(*) FROM pages WHERE page_key = 'cust.installments')));

-- ---------------------------------------------------------------------
--  1. terms.installment_months
-- ---------------------------------------------------------------------
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'terms') = 0,
  'SELECT ''terms: table not installed''',
  IF((SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'terms' AND column_name = 'installment_months') = 0,
     'ALTER TABLE `terms` ADD COLUMN `installment_months` SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER `discount_days`',
     'SELECT ''terms: installment_months already exists''')));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- the usual installment terms, the first time (when the company has none yet)
SET @sql = (SELECT IF(
  @ii_done = 1 OR (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'terms') = 0,
  'SELECT ''terms: installment terms already given''',
  'INSERT INTO terms (name, net_days, discount_pct, discount_days, installment_months, is_active)
   SELECT x.name, 0, 0, 0, x.months, 1
     FROM (SELECT ''3 Months'' AS name, 3 AS months UNION ALL SELECT ''6 Months'', 6 UNION ALL SELECT ''12 Months'', 12 UNION ALL SELECT ''24 Months'', 24) x
    WHERE NOT EXISTS (SELECT 1 FROM terms t WHERE t.installment_months > 0)'));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------------------------------------------------------------------
--  2. installment_plans and installment_schedule
-- ---------------------------------------------------------------------
CREATE TABLE IF NOT EXISTS installment_plans (
  txn_id              BIGINT UNSIGNED   NOT NULL PRIMARY KEY,
  terms_id            INT UNSIGNED      NULL,
  months              SMALLINT UNSIGNED NOT NULL,
  pay_mode            VARCHAR(20)       NOT NULL DEFAULT 'monthly',
  first_due           DATE              NOT NULL,
  downpayment         DECIMAL(15,2)     NOT NULL DEFAULT 0.00,
  downpayment_txn_id  BIGINT UNSIGNED   NULL,
  installments        SMALLINT UNSIGNED NOT NULL,
  installment_amount  DECIMAL(15,2)     NOT NULL DEFAULT 0.00,
  penalty_rate        DECIMAL(7,4)      NOT NULL DEFAULT 0.0000,
  penalty_grace_days  SMALLINT UNSIGNED NOT NULL DEFAULT 0,
  created_by          INT UNSIGNED      NULL,
  created_at          TIMESTAMP         NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at          DATETIME          NULL,
  KEY ix_ip_dp (downpayment_txn_id),
  CONSTRAINT fk_ip_txn FOREIGN KEY (txn_id) REFERENCES transactions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS installment_schedule (
  id        INT UNSIGNED      NOT NULL AUTO_INCREMENT PRIMARY KEY,
  txn_id    BIGINT UNSIGNED   NOT NULL,
  seq_no    SMALLINT UNSIGNED NOT NULL,
  due_date  DATE              NOT NULL,
  amount    DECIMAL(15,2)     NOT NULL,
  UNIQUE KEY uq_is_txn_seq (txn_id, seq_no),
  KEY ix_is_due (due_date),
  CONSTRAINT fk_is_txn FOREIGN KEY (txn_id) REFERENCES transactions (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- ---------------------------------------------------------------------
--  3. Their own numbers: INS-00001
-- ---------------------------------------------------------------------
INSERT IGNORE INTO sequences (seq_key, prefix, next_no, pad) VALUES ('installment_invoice', 'INS-', 1, 5);

-- ---------------------------------------------------------------------
--  4. Customers > Create Installment Invoices, after Create Invoices
-- ---------------------------------------------------------------------
SET @sql = (SELECT IF(
  (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'pages') = 0,
  'SELECT ''pages: table not installed''',
  'INSERT IGNORE INTO pages (page_key, module_id, name, page_type, menu_group, sort_order, show_in_menu, description)
   SELECT ''cust.installments'', p.module_id, ''Create Installment Invoices'', ''transaction'', p.menu_group, p.sort_order + 1, 1,
          ''Invoices paid in monthly or semi-monthly amortizations, less a downpayment, with their amortization schedule.''
     FROM pages p WHERE p.page_key = ''cust.invoices'''));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- its rights (the first time only): those of Create Invoices
SET @sql = (SELECT IF(
  @ii_done = 1 OR (SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'role_page_access') = 0,
  'SELECT ''cust.installments: rights already given''',
  'INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
   SELECT r.role_id, n.id, r.allowed, r.can_create, r.can_edit, r.can_delete, r.can_print, r.can_approve
     FROM role_page_access r
     JOIN pages o ON o.id = r.page_id AND o.page_key = ''cust.invoices''
     JOIN pages n ON n.page_key = ''cust.installments'''));
PREPARE s FROM @sql; EXECUTE s; DEALLOCATE PREPARE s;

-- ---------------------------------------------------------------------
--  5. The change in the audit trail (the first time only)
-- ---------------------------------------------------------------------
INSERT INTO audit_trail (username, user_roles, ip_address, workstation, module, page_key, action, record_type, record_ref, reason)
SELECT 'system', 'Database migration', '127.0.0.1', 'SQL migration', 'cust', 'cust.installments', 'edit', 'table',
       'terms, installment_plans, installment_schedule, sequences, pages',
       'Migration 2027_07_11 (version 80): installment invoices (Create Installment Invoices, with the rights of Create Invoices) and installment terms in months'
  FROM DUAL
 WHERE @ii_done = 0;

-- Done. Press Ctrl+F5 once in the browser. Create Installment Invoices is under Customers, after Create Invoices.
