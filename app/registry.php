<?php
/**
 * Page registry: every page (screen) in the system.
 * The `pages` table is seeded from this file (tools/seed.php) and is what
 * Page Access Configuration works on. `file` + `params` tell the router what to load.
 */

// the water-billing pages join the registry at the end of 'pages'
$waterPages = WaterPages::registry();
// a page of the Water Billing menu made like the centers of the cooperative (version 57): every bill of the members and
// customers, after Billing Management
$waterAt = array_search('water.billing_management', array_keys($waterPages), true);
$waterPages = array_slice($waterPages, 0, $waterAt === false ? 0 : $waterAt + 1, true)
    + ['bill.accounts' => ['water', 'Bill Accounts Center', 'center', 'Billing', 'water/bill_accounts.php', [], 1]]
    + array_slice($waterPages, $waterAt === false ? 0 : $waterAt + 1, null, true);
// the water cashier's pages are in the Teller menu (version 68: Teller > Water Bill Collection, WaterPages::MODULES); they
// are put after the teller's own transactions, before its reports (below)
$waterTellerPages = array_filter($waterPages, fn($d) => $d[0] !== WaterPages::MODULE);
$waterPages = array_diff_key($waterPages, $waterTellerPages);

$registryOut = [
    'modules' => [
        // code => [name, icon, sort]; the sidebar shows them in this order (the cooperative's own order, version 39)
        'home'  => ['Home', 'house', 1],
        'coa'   => ['Financial', 'journal-bookmark', 2],
        // cooperative management: members, then the teller, savings and loans
        'coop'   => ['Members & Others', 'people-fill', 3],
        'teller' => ['Teller', 'safe2', 4],
        'sav'    => ['Savings & Deposits', 'piggy-bank', 5],
        'loan'   => ['Loans', 'cash-coin', 6],
        // the water utility: its operational pages (app/WaterPages.php) and its reports
        'water'  => ['Water Billing', 'droplet-half', 7],
        'bank'  => ['Banking', 'bank', 8],
        'company' => ['Company', 'buildings', 9],
        'cust'  => ['Customers', 'people', 10],
        'pos'   => ['Point of Sale', 'cart', 11],
        'vend'  => ['Vendors', 'truck', 12],
        'inv'   => ['Inventory', 'box-seam', 13],
        'fa'    => ['Fixed Assets', 'building', 14],
        // one record per person or organization, whatever roles it holds (member, customer, supplier ...)
        'party'  => ['Parties', 'person-vcard', 15],
        'bir'   => ['BIR Reports', 'file-earmark-ruled', 16],
        'dist'   => ['Year-end Distribution', 'pie-chart', 17],
        'cda'    => ['CDA Compliance', 'clipboard2-check', 18],
        'admin' => ['System Administration', 'shield-lock', 19],
    ],

    // key => [module, name, type, group, file, params, show_in_menu]
    'pages' => [
        // ---------------- Home
        'home.dashboard'   => ['home', 'Home Dashboard', 'center', 'Home', 'home/dashboard.php', [], 1],
        'home.search'      => ['home', 'Search', 'center', 'Home', 'home/search.php', [], 0],
        'home.find'        => ['home', 'Find', 'center', 'Home', 'home/find.php', [], 1],
        'rpt.find'         => ['home', 'Find Results', 'report', 'Reports', 'reports/run.php', ['report' => 'find'], 0],

        // ---------------- Chart of Accounts
        // the pages that open and keep the reports, first on the Financial menu under Reporting (version 69: moved from
        // Home; the keys stay home.*, so the links, the rights and the memorized reports are unchanged)
        'home.reports'     => ['coa', 'Report Center', 'center', 'Reporting', 'reports/center.php', [], 1],
        'home.memorized'   => ['coa', 'Memorized Reports', 'list', 'Reporting', 'reports/memorized.php', [], 1],
        'home.report_layouts' => ['coa', 'Saved Report Layouts', 'list', 'Reporting', 'reports/layouts.php', [], 1],
        'coa.accounts'         => ['coa', 'Chart of Accounts', 'list', 'Lists', 'coa/accounts.php', [], 1],
        // the account types: the built-in ones and the user's own, each a classification of the statements (app/AccountTypes.php)
        'coa.account_types'    => ['coa', 'Account Types', 'list', 'Lists', 'coa/account_types.php', [], 1],
        'coa.classes'          => ['coa', 'Class List', 'list', 'Lists', 'coa/classes.php', [], 1],
        'coa.names'            => ['coa', 'Employees & Other Names', 'list', 'Lists', 'coa/names.php', [], 1],
        'coa.memorized_txns'   => ['coa', 'Memorized Transactions', 'list', 'Lists', 'coa/memorized_txns.php', [], 1],
        'coa.budgets'          => ['coa', 'Set Up Budgets', 'setup', 'Setup', 'coa/budgets.php', ['kind' => 'budget'], 1],
        'coa.journal'          => ['coa', 'Make Journal Entries', 'transaction', 'Transactions', 'coa/journal.php', ['type' => 'journal'], 1],
        // changes to saved journal entries wait here for a second user's approval (app/JournalEdits.php)
        'coa.je_edits'         => ['coa', 'Journal Entry Changes', 'list', 'Transactions', 'coa/je_edits.php', [], 1],
        'coa.default_accounts' => ['coa', 'Module Default Accounts', 'setup', 'Setup', 'coa/default_accounts.php', [], 1],
        'coa.lists'            => ['coa', 'Terms, Tax Codes & Other Lists', 'setup', 'Setup', 'coa/lists.php', [], 1],
        'rpt.trial_balance'    => ['coa', 'Trial Balance', 'report', 'Reports', 'reports/run.php', ['report' => 'trial_balance'], 1],
        'rpt.trial_balance_class' => ['coa', 'Trial Balance by Class', 'report', 'Reports', 'reports/run.php', ['report' => 'trial_balance_class'], 1],
        'rpt.balance_sheet'    => ['coa', 'Balance Sheet', 'report', 'Reports', 'reports/run.php', ['report' => 'balance_sheet'], 1],
        'rpt.balance_sheet_summary' => ['coa', 'Balance Sheet Summary', 'report', 'Reports', 'reports/run.php', ['report' => 'balance_sheet_summary'], 1],
        'rpt.balance_sheet_class' => ['coa', 'Balance Sheet by Class', 'report', 'Reports', 'reports/run.php', ['report' => 'balance_sheet_class'], 1],
        'rpt.trial_balance_range'  => ['coa', 'Trial Balance by Date Range', 'report', 'Reports', 'reports/run.php', ['report' => 'trial_balance_range'], 1],
        'rpt.trial_balance_totals' => ['coa', 'Trial Balance of Totals', 'report', 'Reports', 'reports/run.php', ['report' => 'trial_balance_totals'], 1],
        'rpt.balance_sheet_range'  => ['coa', 'Balance Sheet by Date Range', 'report', 'Reports', 'reports/run.php', ['report' => 'balance_sheet_range'], 1],
        'rpt.budget_income'        => ['coa', 'Income Statement vs Budget', 'report', 'Reports', 'reports/run.php', ['report' => 'budget_income'], 1],
        'rpt.budget_balance'       => ['coa', 'Balance Sheet vs Budget', 'report', 'Reports', 'reports/run.php', ['report' => 'budget_balance'], 1],
        'rpt.income_statement' => ['coa', 'Income Statement', 'report', 'Reports', 'reports/run.php', ['report' => 'income_statement'], 1],
        'rpt.income_statement_summary' => ['coa', 'Income Statement Summary', 'report', 'Reports', 'reports/run.php', ['report' => 'income_statement_summary'], 1],
        'rpt.income_statement_class' => ['coa', 'Income Statement by Class', 'report', 'Reports', 'reports/run.php', ['report' => 'income_statement_class'], 1],
        'rpt.cmp_is_month'     => ['coa', 'Comparative Income Statement by Month', 'report', 'Reports', 'reports/run.php', ['report' => 'cmp_is_month'], 1],
        'rpt.cmp_is_quarter'   => ['coa', 'Comparative Income Statement by Quarter', 'report', 'Reports', 'reports/run.php', ['report' => 'cmp_is_quarter'], 1],
        'rpt.cmp_is_year'      => ['coa', 'Comparative Income Statement by Year', 'report', 'Reports', 'reports/run.php', ['report' => 'cmp_is_year'], 1],
        'rpt.cmp_is_custom'    => ['coa', 'Comparative Income Statement by Custom Range', 'report', 'Reports', 'reports/run.php', ['report' => 'cmp_is_custom'], 1],
        'rpt.cmp_bs_month'     => ['coa', 'Comparative Balance Sheet by Month', 'report', 'Reports', 'reports/run.php', ['report' => 'cmp_bs_month'], 1],
        'rpt.cmp_bs_quarter'   => ['coa', 'Comparative Balance Sheet by Quarter', 'report', 'Reports', 'reports/run.php', ['report' => 'cmp_bs_quarter'], 1],
        'rpt.cmp_bs_year'      => ['coa', 'Comparative Balance Sheet by Year', 'report', 'Reports', 'reports/run.php', ['report' => 'cmp_bs_year'], 1],
        'rpt.cmp_bs_custom'    => ['coa', 'Comparative Balance Sheet by Custom Date', 'report', 'Reports', 'reports/run.php', ['report' => 'cmp_bs_custom'], 1],
        'rpt.cash_flow'        => ['coa', 'Statement of Cash Flows', 'report', 'Reports', 'reports/run.php', ['report' => 'cash_flow'], 1],
        'rpt.cash_flow_class'  => ['coa', 'Statement of Cash Flows by Class', 'report', 'Reports', 'reports/run.php', ['report' => 'cash_flow_class'], 1],
        'rpt.general_ledger'   => ['coa', 'General Ledger', 'report', 'Reports', 'reports/run.php', ['report' => 'general_ledger'], 1],
        'rpt.subsidiary_ledger'    => ['coa', 'Subsidiary Ledger', 'report', 'Reports', 'reports/run.php', ['report' => 'subsidiary_ledger'], 1],
        'rpt.schedule_of_accounts' => ['coa', 'Schedule of Accounts', 'report', 'Reports', 'reports/run.php', ['report' => 'schedule_of_accounts'], 1],
        'rpt.journal'          => ['coa', 'Journal', 'report', 'Reports', 'reports/run.php', ['report' => 'journal'], 1],

        // ---------------- Fixed Assets
        'fa.register'          => ['fa', 'Fixed Asset Register', 'center', 'Transactions', 'fa/register.php', [], 1],
        'fa.depreciation'      => ['fa', 'Run Depreciation', 'transaction', 'Transactions', 'fa/depreciation.php', [], 1],
        'fa.disposal'          => ['fa', 'Dispose of Assets', 'transaction', 'Transactions', 'fa/disposal.php', [], 1],
        'fa.maintenance'       => ['fa', 'Asset Maintenance', 'transaction', 'Transactions', 'fa/maintenance.php', [], 1],
        'fa.pm'                => ['fa', 'Preventive Maintenance', 'transaction', 'Transactions', 'fa/pm.php', [], 1],
        'fa.categories'        => ['fa', 'Asset Categories', 'setup', 'Setup', 'fa/categories.php', [], 1],
        'fa.locations'         => ['fa', 'Asset Locations', 'setup', 'Setup', 'fa/locations.php', [], 1],
        'rpt.fa_register'      => ['fa', 'Fixed Asset Register Report', 'report', 'Reports', 'reports/run.php', ['report' => 'fa_register'], 1],
        'rpt.fa_schedule'      => ['fa', 'Depreciation Schedule by Asset', 'report', 'Reports', 'reports/run.php', ['report' => 'fa_schedule'], 1],
        'rpt.fa_by_category'   => ['fa', 'Depreciation by Category', 'report', 'Reports', 'reports/run.php', ['report' => 'fa_by_category'], 1],
        'rpt.fa_additions'     => ['fa', 'Additions and Disposals', 'report', 'Reports', 'reports/run.php', ['report' => 'fa_additions'], 1],
        'rpt.fa_maint_history' => ['fa', 'Maintenance History', 'report', 'Reports', 'reports/run.php', ['report' => 'fa_maint_history'], 1],
        'rpt.fa_maint_cost'    => ['fa', 'Maintenance Cost by Asset', 'report', 'Reports', 'reports/run.php', ['report' => 'fa_maint_cost'], 1],
        'rpt.fa_maint_parts'   => ['fa', 'Spare Parts Used', 'report', 'Reports', 'reports/run.php', ['report' => 'fa_maint_parts'], 1],
        'rpt.fa_maint_labor'   => ['fa', 'Maintenance Labor', 'report', 'Reports', 'reports/run.php', ['report' => 'fa_maint_labor'], 1],
        'rpt.fa_pm_upcoming'   => ['fa', 'Upcoming Preventive Maintenance', 'report', 'Reports', 'reports/run.php', ['report' => 'fa_pm_upcoming'], 1],
        'rpt.fa_pm_log'        => ['fa', 'Completed Preventive Maintenance', 'report', 'Reports', 'reports/run.php', ['report' => 'fa_pm_log'], 1],

        // ---------------- Customers
        'cust.center'            => ['cust', 'Customer Center', 'center', 'Transactions', 'customers/center.php', [], 1],
        'cust.estimates'         => ['cust', 'Create Estimates', 'transaction', 'Transactions', 'txn/page.php', ['type' => 'estimate'], 1],
        'cust.sales_orders'      => ['cust', 'Create Sales Orders', 'transaction', 'Transactions', 'txn/page.php', ['type' => 'sales_order'], 1],
        'cust.invoices'          => ['cust', 'Create Invoices', 'transaction', 'Transactions', 'txn/page.php', ['type' => 'invoice'], 1],
        'cust.installments'      => ['cust', 'Create Installment Invoices', 'transaction', 'Transactions', 'customers/installments.php', [], 1],
        'cust.batch_invoices'    => ['cust', 'Create Batch Invoices', 'transaction', 'Transactions', 'customers/batch_invoices.php', [], 1],
        'cust.sales_receipts'    => ['cust', 'Enter Sales Receipts', 'transaction', 'Transactions', 'txn/page.php', ['type' => 'sales_receipt'], 1],
        'cust.statement_charges' => ['cust', 'Enter Statement Charges', 'transaction', 'Transactions', 'txn/page.php', ['type' => 'statement_charge'], 1],
        'cust.statements'        => ['cust', 'Create Statements', 'transaction', 'Transactions', 'customers/statements.php', [], 1],
        'cust.finance_charges'   => ['cust', 'Assess Finance Charges', 'transaction', 'Transactions', 'customers/finance_charges.php', [], 1],
        'cust.forecast'          => ['cust', 'Set Up Forecast', 'setup', 'Transactions', 'coa/budgets.php', ['kind' => 'forecast'], 1],
        'cust.payments'          => ['cust', 'Receive Payments', 'transaction', 'Transactions', 'customers/payments.php', [], 1],
        'cust.credit_memos'      => ['cust', 'Create Credit Memos/Refunds', 'transaction', 'Transactions', 'txn/page.php', ['type' => 'credit_memo'], 1],
        'rpt.ar_aging_summary'   => ['cust', 'A/R Aging Summary', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'ar_aging_summary'], 1],
        'rpt.ar_aging_detail'    => ['cust', 'A/R Aging Detail', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'ar_aging_detail'], 1],
        'rpt.customer_balance_summary' => ['cust', 'Customer Balance Summary', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'customer_balance_summary'], 1],
        'rpt.customer_balance_detail'  => ['cust', 'Customer Balance Detail', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'customer_balance_detail'], 1],
        'rpt.open_invoices'      => ['cust', 'Open Invoices', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'open_invoices'], 1],
        'rpt.collections'        => ['cust', 'Collections Report', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'collections'], 1],
        'rpt.avg_days_summary'   => ['cust', 'Average Days to Pay Summary', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'avg_days_summary'], 1],
        'rpt.avg_days_detail'    => ['cust', 'Average Days to Pay', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'avg_days_detail'], 1],
        'rpt.ar_graph'           => ['cust', 'Accounts Receivable Graph', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'ar_graph'], 1],
        'rpt.unbilled_costs'     => ['cust', 'Unbilled Cost by Job', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'unbilled_costs'], 1],
        'rpt.txn_list_customer'  => ['cust', 'Transaction List by Customer', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'txn_list_customer'], 1],
        'rpt.item_price_list'    => ['cust', 'Item Price List', 'report', 'Customer and Receivables Reports', 'reports/run.php', ['report' => 'item_price_list'], 1],
        'rpt.sales_customer_summary' => ['cust', 'Sales by Customer Summary', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'sales_customer_summary'], 1],
        'rpt.forecast_vs_actual'     => ['cust', 'Forecast vs Actual by Customer', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'forecast_vs_actual'], 1],
        'rpt.sales_customer_detail'  => ['cust', 'Sales by Customer Detail', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'sales_customer_detail'], 1],
        // v54: the sales grouped by the member type (members) or customer type (the others), with subtotals per type
        'rpt.sales_customer_type_detail' => ['cust', 'Sales by Customer Detail Group by Customer/Member Type', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'sales_customer_type_detail'], 1],
        'rpt.income_customer_summary' => ['cust', 'Income by Customer Summary', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'income_customer_summary'], 1],
        'rpt.income_customer_detail'  => ['cust', 'Income by Customer Detail', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'income_customer_detail'], 1],
        'rpt.sales_item_summary'     => ['cust', 'Sales by Item Summary', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'sales_item_summary'], 1],
        'rpt.sales_item_detail'      => ['cust', 'Sales by Item Detail', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'sales_item_detail'], 1],
        'rpt.sales_item_group'       => ['cust', 'Sales by Item Group', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'sales_item_group'], 1],
        'rpt.sales_rep_summary'      => ['cust', 'Sales by Rep Summary', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'sales_rep_summary'], 1],
        'rpt.sales_rep_detail'       => ['cust', 'Sales by Rep Detail', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'sales_rep_detail'], 1],
        'rpt.inventory_sales_site'   => ['cust', 'Inventory Sales by Site', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'inventory_sales_site'], 1],
        'rpt.sales_inv_movement'     => ['cust', 'Sales Report Through Inventory Movement', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'sales_inv_movement'], 1],
        'rpt.pending_sales'          => ['cust', 'Pending Sales', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'pending_sales'], 1],
        'rpt.open_so_customer'       => ['cust', 'Open Sales Orders by Customer', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'open_so_customer'], 1],
        'rpt.open_so_item'           => ['cust', 'Open Sales Orders by Item', 'report', 'Sales Reports', 'reports/run.php', ['report' => 'open_so_item'], 1],

        // ---------------- Vendors
        'vend.center'           => ['vend', 'Vendor Center', 'center', 'Transactions', 'vendors/center.php', [], 1],
        'vend.bill_tracker'     => ['vend', 'Bill Tracker', 'center', 'Transactions', 'vendors/bill_tracker.php', [], 1],
        'vend.bills'            => ['vend', 'Enter Bills', 'transaction', 'Transactions', 'txn/page.php', ['type' => 'bill'], 1],
        'vend.debit_memos'      => ['vend', 'Supplier Debit Memos', 'transaction', 'Transactions', 'txn/page.php', ['type' => 'vendor_credit'], 1],
        'vend.pay_bills'        => ['vend', 'Pay Bills', 'transaction', 'Transactions', 'vendors/pay_bills.php', [], 1],
        'vend.receipts'         => ['vend', 'Receipt Management', 'transaction', 'Transactions', 'vendors/receipts.php', [], 1],
        'vend.purchase_orders'  => ['vend', 'Create Purchase Orders', 'transaction', 'Transactions', 'txn/page.php', ['type' => 'purchase_order'], 1],
        'vend.receive_bill'     => ['vend', 'Receive Items and Enter Bills', 'transaction', 'Transactions', 'vendors/receive.php', ['mode' => 'bill'], 1],
        'vend.receive_items'    => ['vend', 'Receive Items', 'transaction', 'Transactions', 'vendors/receive.php', ['mode' => 'receipt'], 1],
        'vend.bill_received'    => ['vend', 'Enter Bill for Received Items', 'transaction', 'Transactions', 'vendors/bill_received.php', [], 1],
        'vend.advances'         => ['vend', 'Advances to Suppliers', 'transaction', 'Transactions', 'vendors/advances.php', [], 1],
        'rpt.ap_aging_summary'  => ['vend', 'A/P Aging Summary', 'report', 'Vendors and Payables Reports', 'reports/run.php', ['report' => 'ap_aging_summary'], 1],
        'rpt.ap_aging_detail'   => ['vend', 'A/P Aging Detail', 'report', 'Vendors and Payables Reports', 'reports/run.php', ['report' => 'ap_aging_detail'], 1],
        'rpt.vendor_balance_summary' => ['vend', 'Vendor Balance Summary', 'report', 'Vendors and Payables Reports', 'reports/run.php', ['report' => 'vendor_balance_summary'], 1],
        'rpt.vendor_balance_detail'  => ['vend', 'Vendor Balance Detail', 'report', 'Vendors and Payables Reports', 'reports/run.php', ['report' => 'vendor_balance_detail'], 1],
        'rpt.unpaid_bills'      => ['vend', 'Unpaid Bills Detail', 'report', 'Vendors and Payables Reports', 'reports/run.php', ['report' => 'unpaid_bills'], 1],
        'rpt.txn_list_vendor'   => ['vend', 'Transaction List by Vendor', 'report', 'Vendors and Payables Reports', 'reports/run.php', ['report' => 'txn_list_vendor'], 1],
        'rpt.vendor_contacts'   => ['vend', 'Vendor Contact List', 'report', 'Vendors and Payables Reports', 'reports/run.php', ['report' => 'vendor_contacts'], 1],
        'rpt.expenses_vendor_summary' => ['vend', 'Expenses by Vendor Summary', 'report', 'Vendors and Payables Reports', 'reports/run.php', ['report' => 'expenses_vendor_summary'], 1],
        'rpt.expenses_vendor_detail'  => ['vend', 'Expenses by Vendor Detail', 'report', 'Vendors and Payables Reports', 'reports/run.php', ['report' => 'expenses_vendor_detail'], 1],
        'rpt.vendor_advances'   => ['vend', 'Advances to Suppliers', 'report', 'Vendors and Payables Reports', 'reports/run.php', ['report' => 'vendor_advances'], 1],

        // ---------------- Inventory
        'inv.center'           => ['inv', 'Inventory Center', 'center', 'Transactions', 'inventory/center.php', [], 1],
        'inv.items'            => ['inv', 'Item List', 'list', 'Lists', 'inventory/items.php', [], 1],
        'inv.categories'       => ['inv', 'Category List', 'list', 'Lists', 'inventory/categories.php', [], 1],
        'inv.sites'            => ['inv', 'Inventory Site List', 'list', 'Lists', 'inventory/sites.php', [], 1],
        'inv.uom'              => ['inv', 'U/M Set List', 'list', 'Lists', 'inventory/uom.php', [], 1],
        'inv.formulas'         => ['inv', 'Processing Formulas (Multi-Output BOM)', 'list', 'Lists', 'inventory/formulas.php', [], 1],
        'inv.transfers'        => ['inv', 'Transfer Inventory', 'transaction', 'Transactions', 'inventory/transfers.php', [], 1],
        'inv.adjust'           => ['inv', 'Adjust Quantity/Value on Hand', 'transaction', 'Transactions', 'inventory/adjust.php', [], 1],
        'inv.build'            => ['inv', 'Build Assemblies', 'transaction', 'Transactions', 'inventory/build.php', [], 1],
        'inv.process'          => ['inv', 'Disassemble / Process Items', 'transaction', 'Transactions', 'inventory/process.php', [], 1],
        'inv.physical_count'   => ['inv', 'Physical Inventory Count', 'transaction', 'Transactions', 'inventory/physical_count.php', [], 1],
        'inv.change_prices'    => ['inv', 'Change Item Prices', 'transaction', 'Transactions', 'inventory/change_prices.php', [], 1],
        'inv.set_prices'       => ['inv', 'Set Item Prices and Levels', 'transaction', 'Transactions', 'inventory/set_prices.php', [], 1],
        'rpt.qoh_by_site'          => ['inv', 'Quantity on Hand by Site', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'qoh_by_site'], 1],
        'rpt.inv_valuation_summary'=> ['inv', 'Inventory Valuation Summary', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'inv_valuation_summary'], 1],
        'rpt.inv_valuation_site'   => ['inv', 'Inventory Valuation Summary by Site', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'inv_valuation_site'], 1],
        'rpt.inv_valuation_detail' => ['inv', 'Inventory Valuation Detail', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'inv_valuation_detail'], 1],
        'rpt.avg_cost_changes'     => ['inv', 'Average Cost Changes', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'avg_cost_changes'], 1],
        'rpt.stock_status_item'    => ['inv', 'Inventory Stock Status by Item', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'stock_status_item'], 1],
        'rpt.stock_status_vendor'  => ['inv', 'Inventory Stock Status by Vendor', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'stock_status_vendor'], 1],
        'rpt.stock_status_site'    => ['inv', 'Inventory Stock Status by Site', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'stock_status_site'], 1],
        'rpt.physical_worksheet'   => ['inv', 'Physical Inventory Worksheet', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'physical_worksheet'], 1],
        'rpt.pending_builds'       => ['inv', 'Pending Builds', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'pending_builds'], 1],
        'rpt.pending_builds_site'  => ['inv', 'Pending Builds by Site', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'pending_builds_site'], 1],
        'rpt.processing_register'  => ['inv', 'Processing & Disassembly Register', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'processing_register'], 1],
        'rpt.coproduct_costs'      => ['inv', 'Co-product & By-product Cost Allocation', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'coproduct_costs'], 1],
        'rpt.process_yield'        => ['inv', 'Processing Yield Analysis', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'process_yield'], 1],
        'rpt.negative_inventory'   => ['inv', 'Negative Inventory Listing', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'negative_inventory'], 1],
        'rpt.inv_no_movement'      => ['inv', 'No. of Days Inventory Has No Movement', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'inv_no_movement'], 1],
        'rpt.inv_custom'           => ['inv', 'Customized Inventory Report', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'inv_custom'], 1],
        'rpt.inv_movement_summary' => ['inv', 'Inventory Movement Summary Report', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'inv_movement_summary'], 1],
        'rpt.inv_movement_detail'  => ['inv', 'Inventory Movement Detailed Report', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'inv_movement_detail'], 1],
        'rpt.inv_movement_txns'    => ['inv', 'Inventory Movement Transactions', 'report', 'Inventory Reports', 'reports/run.php', ['report' => 'inv_movement_txns'], 0],

        // ---------------- Point of Sale
        'pos.register'        => ['pos', 'POS Register', 'transaction', 'Transactions', 'pos/register.php', [], 1],
        'pos.fb'              => ['pos', 'FB POS', 'transaction', 'Transactions', 'pos/fb.php', [], 1],
        'pos.shifts'          => ['pos', 'Shifts, Cash Drops & Readings', 'transaction', 'Transactions', 'pos/shifts.php', [], 1],
        'pos.receipts'        => ['pos', 'POS Receipts, Returns & Voids', 'transaction', 'Transactions', 'pos/receipts.php', [], 1],
        'pos.approval_codes'  => ['pos', 'Approval Codes', 'transaction', 'Transactions', 'pos/approval_codes.php', [], 1],
        'pos.terminals'       => ['pos', 'POS Terminals', 'setup', 'Setup', 'pos/terminals.php', [], 1],
        'pos.fb_menu'         => ['pos', 'FB POS Menu & Groups', 'setup', 'Setup', 'pos/fb_menu.php', [], 1],
        'rpt.pos_sales_txn'      => ['pos', 'POS Sales by Transaction No. (detail)', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_sales_txn'], 1],
        'rpt.pos_sales_item'     => ['pos', 'POS Sales by Item', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_sales_item'], 1],
        'rpt.pos_sales_item_group' => ['pos', 'POS Sales by Item Group', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_sales_item_group'], 1],
        'rpt.pos_sales_category' => ['pos', 'POS Sales by Category', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_sales_category'], 1],
        'rpt.pos_sales_cashier'  => ['pos', 'POS Sales by Cashier & Payment Method', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_sales_cashier'], 1],
        // folded into the report above; kept so memorized reports and saved links still open
        'rpt.pos_sales_payment'  => ['pos', 'POS Sales by Payment Method', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_sales_payment'], 0],
        'rpt.pos_sales_hour'     => ['pos', 'POS Sales by Hour', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_sales_hour'], 1],
        'rpt.pos_daily_summary'  => ['pos', 'POS Daily Sales Summary', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_daily_summary'], 1],
        'rpt.pos_readings'       => ['pos', 'X- and Z-Reading Summary', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_readings'], 1],
        'rpt.pos_discount_log'   => ['pos', 'POS Discount Log', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_discount_log'], 1],
        'rpt.pos_void_log'       => ['pos', 'POS Void and Refund Log', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_void_log'], 1],
        'rpt.pos_ending_inventory' => ['pos', 'Ending Inventory - POS Cashier', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_ending_inventory'], 1],
        'rpt.pos_cash_count'     => ['pos', 'Cash Count Sheet', 'report', 'Reports', 'reports/run.php', ['report' => 'pos_cash_count'], 1],

        // ---------------- Banking
        'bank.write_checks'   => ['bank', 'Write Checks', 'transaction', 'Transactions', 'txn/page.php', ['type' => 'check'], 1],
        'bank.cash_voucher'   => ['bank', 'Cash Voucher', 'transaction', 'Transactions', 'banking/cash_voucher.php', [], 1],
        'bank.register'       => ['bank', 'Use Register', 'center', 'Transactions', 'banking/register.php', [], 1],
        'bank.deposits'       => ['bank', 'Make Deposits', 'transaction', 'Transactions', 'banking/deposits.php', [], 1],
        'bank.transfers'      => ['bank', 'Transfer Funds', 'transaction', 'Transactions', 'banking/transfers.php', [], 1],
        'bank.reconcile'      => ['bank', 'Reconcile', 'transaction', 'Transactions', 'banking/reconcile.php', [], 1],
        'rpt.recon_summary'   => ['bank', 'Reconciliation Summary', 'report', 'Reports', 'reports/run.php', ['report' => 'recon_summary'], 1],
        'rpt.recon_detail'    => ['bank', 'Reconciliation Detail', 'report', 'Reports', 'reports/run.php', ['report' => 'recon_detail'], 1],
        'rpt.recon_discrepancy' => ['bank', 'Reconciliation Discrepancy', 'report', 'Reports', 'reports/run.php', ['report' => 'recon_discrepancy'], 1],
        'rpt.check_register'  => ['bank', 'Check Register', 'report', 'Reports', 'reports/run.php', ['report' => 'check_register'], 1],

        // ---------------- BIR Reports (withholding taxes and VAT)
        'bir.form_2307'           => ['bir', 'Print BIR Form 2307', 'transaction', 'Transactions', 'bir/form_2307.php', [], 1],
        'bir.wht_table'           => ['bir', 'Withholding Tax Table', 'setup', 'Setup', 'bir/wht_table.php', [], 1],
        'rpt.bir_wht_summary'     => ['bir', 'Summary of Taxes Withheld from Vendors/Suppliers', 'report', 'BIR Reports', 'reports/run.php', ['report' => 'bir_wht_summary'], 1],
        'rpt.bir_ewt_register'    => ['bir', 'Expanded Withholding Tax Register (1% / 2%)', 'report', 'BIR Reports', 'reports/run.php', ['report' => 'bir_ewt_register'], 1],
        'rpt.bir_remittance'      => ['bir', 'Withholding Tax Remittances (0619-E, 1601-EQ, 1600-VT)', 'report', 'BIR Reports', 'reports/run.php', ['report' => 'bir_remittance'], 1],
        'rpt.bir_vat_withholding' => ['bir', 'VAT Withholding Register (1600-VT)', 'report', 'BIR Reports', 'reports/run.php', ['report' => 'bir_vat_withholding'], 1],
        'rpt.bir_sales_register'  => ['bir', 'Output VAT / Sales Register', 'report', 'BIR Reports', 'reports/run.php', ['report' => 'bir_sales_register'], 1],
        'rpt.bir_purchase_register' => ['bir', 'Input VAT / Purchases Register', 'report', 'BIR Reports', 'reports/run.php', ['report' => 'bir_purchase_register'], 1],
        'rpt.bir_cvat_withheld'   => ['bir', 'Creditable VAT Withheld Schedule (2550Q Schedule 3)', 'report', 'BIR Reports', 'reports/run.php', ['report' => 'bir_cvat_withheld'], 1],
        'rpt.bir_2550q'           => ['bir', 'Quarterly VAT Return Worksheet (2550Q)', 'report', 'BIR Reports', 'reports/run.php', ['report' => 'bir_2550q'], 1],

        // ---------------- System Administration
        'admin.users'            => ['admin', 'User Accounts', 'admin', 'Setup', 'admin/users.php', [], 1],
        'admin.roles'            => ['admin', 'User Role Configuration', 'admin', 'Setup', 'admin/roles.php', [], 1],
        'admin.page_access'      => ['admin', 'Page Access Configuration', 'admin', 'Setup', 'admin/page_access.php', [], 1],
        'admin.effective_access' => ['admin', 'Effective Access (View as User)', 'admin', 'Setup', 'admin/effective_access.php', [], 1],
        'admin.settings'         => ['admin', 'Company, Security & Closing Date', 'admin', 'Setup', 'admin/settings.php', [], 1],
        'admin.utilities'        => ['admin', 'Utilities: Verify & Rebuild Data', 'admin', 'Setup', 'admin/utilities.php', [], 1],
        'admin.import'           => ['admin', 'Import from CSV', 'admin', 'Utilities', 'admin/import.php', [], 1],
        'admin.backup'           => ['admin', 'Backup & Restore', 'admin', 'Utilities', 'admin/backup.php', [], 1],
        'admin.multi_company'    => ['admin', 'Multi-Company Setup', 'admin', 'Setup', 'admin/multi_company.php', [], 1],
        'admin.audit_trail'      => ['admin', 'Audit Trail', 'report', 'Audit Reports', 'admin/audit_trail.php', [], 1],
        'admin.txn_history'      => ['admin', 'Transaction History', 'report', 'Audit Reports', 'admin/txn_history.php', [], 1],
        'rpt.voided_deleted_summary' => ['admin', 'Voided and Deleted Transactions Summary', 'report', 'Audit Reports', 'reports/run.php', ['report' => 'voided_deleted_summary'], 1],
        'rpt.voided_deleted_detail'  => ['admin', 'Voided and Deleted Transactions Detail', 'report', 'Audit Reports', 'reports/run.php', ['report' => 'voided_deleted_detail'], 1],
        'rpt.user_activity'      => ['admin', 'User Activity', 'report', 'Audit Reports', 'reports/run.php', ['report' => 'user_activity'], 1],
        'rpt.login_history'      => ['admin', 'Login History', 'report', 'Audit Reports', 'reports/run.php', ['report' => 'login_history'], 1],
        'rpt.user_access'        => ['admin', 'User Access and Permission Changes', 'report', 'Audit Reports', 'reports/run.php', ['report' => 'user_access'], 1],

        // ---------------- Company (the Company Owner's pages: employees, join requests, the Company Code)
        'company.profile'        => ['company', 'Company Profile & Code', 'admin', 'Company', 'company/profile.php', [], 1],
        'company.users'          => ['company', 'Employees & Users', 'admin', 'Company', 'company/users.php', [], 1],
        'company.join_requests'  => ['company', 'Join Requests', 'admin', 'Company', 'company/users.php', ['tab' => 'pending'], 1],

        // ---------------- Cooperative: members and set-up
        'coop.members'            => ['coop', 'Member Center', 'center', 'Transactions', 'coop/members.php', [], 1],
        // version 74 (workbook v33): many members' details edited at once
        'coop.member_batch'       => ['coop', 'Batch Member Edit', 'transaction', 'Transactions', 'coop/member_batch.php', [], 1],
        'coop.member'             => ['coop', 'Member Information', 'transaction', 'Transactions', 'coop/member.php', [], 0],
        'coop.member_statement'   => ['coop', 'Member Statement of Account', 'transaction', 'Transactions', 'coop/member_statement.php', [], 1],
        // no longer in the menu (version 39): its vouchers still open from their links (view, print, void)
        'coop.vouchers'           => ['coop', 'Cooperative Vouchers', 'transaction', 'Transactions', 'coop/vouchers.php', [], 0],
        'coop.import'             => ['coop', 'Opening Balances Import', 'transaction', 'Transactions', 'coop/import.php', [], 1],
        'coop.consolidated_import' => ['coop', 'Consolidated Import', 'transaction', 'Transactions', 'coop/consolidated_import.php', [], 1],
        'coop.imported_records'   => ['coop', 'Imported Records', 'transaction', 'Transactions', 'coop/imported_records.php', [], 1],
        'coop.profile'            => ['coop', 'Cooperative Profile & Policies', 'setup', 'Setup', 'coop/profile.php', [], 1],
        'coop.branches'           => ['coop', 'Branches', 'setup', 'Setup', 'coop/branches.php', [], 1],
        'coop.lists'              => ['coop', 'Member Types, Clusters & Other Lists', 'setup', 'Setup', 'coop/lists.php', [], 1],
        'coop.passbooks'          => ['coop', 'Passbook Types', 'setup', 'Setup', 'coop/passbooks.php', [], 1],
        'coop.numbering'          => ['coop', 'Document Numbering', 'setup', 'Setup', 'coop/numbering.php', [], 1],
        'coop.templates'          => ['coop', 'Document Templates', 'setup', 'Setup', 'coop/templates.php', [], 1],
        'rpt.coop_members'        => ['coop', 'Member Master List', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_members'], 1],
        // version 64 (workbook v26): every member with each product, bill code and receivable in a column of its own
        'rpt.coop_member_accounts' => ['coop', 'Member Master List per Detailed Account', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_member_accounts'], 1],
        'rpt.coop_member_movement'=> ['coop', 'Membership Movement', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_member_movement'], 1],
        'rpt.coop_share_capital'  => ['coop', 'Share Capital Balances', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_share_capital'], 1],
        'rpt.coop_cbu'            => ['coop', 'Capital Build-up', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_cbu'], 1],
        'rpt.coop_sfc'            => ['coop', 'Statement of Financial Condition', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_sfc'], 1],
        // version 64 (workbook v26): the three cooperative statements with a column for each class (Financial > Class List)
        'rpt.coop_sfc_class'      => ['coop', 'Statement of Financial Condition by Class', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_sfc_class'], 1],
        'rpt.coop_sop'            => ['coop', 'Statement of Operations', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_sop'], 1],
        'rpt.coop_sop_class'      => ['coop', 'Statement of Operations by Class', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_sop_class'], 1],
        'rpt.coop_sce'            => ['coop', 'Statement of Changes in Equity', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_sce'], 1],
        'rpt.coop_sce_class'      => ['coop', 'Statement of Changes in Equity by Class', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_sce_class'], 1],
        'rpt.coop_statutory_funds'=> ['coop', 'Statutory Funds', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_statutory_funds'], 1],
        'rpt.coop_sl_gl'          => ['coop', 'Subsidiary vs General Ledger Reconciliation', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_sl_gl'], 1],
        'rpt.coop_document_prints'=> ['coop', 'Document Print History', 'report', 'Reports', 'reports/run.php', ['report' => 'coop_document_prints'], 1],
        'coop.business_units'     => ['coop', 'Lines of Business', 'setup', 'Setup', 'coop/business_units.php', [], 1],
        'rpt.sop_business_unit'   => ['coop', 'Statement of Operations by Line of Business', 'report', 'Reports', 'reports/run.php', ['report' => 'sop_business_unit'], 1],

        // ---------------- Parties (one record per person or organization, with its roles)
        'party.center'            => ['party', 'Party Center', 'center', 'Transactions', 'party/center.php', [], 1],
        'party.review'            => ['party', 'Identity Review', 'transaction', 'Transactions', 'party/review.php', [], 1],
        'party.statement'         => ['party', 'Consolidated Party Statement', 'report', 'Reports', 'party/statement.php', [], 1],
        'rpt.party_list'          => ['party', 'Party List', 'report', 'Reports', 'reports/run.php', ['report' => 'party_list'], 1],
        'rpt.party_role_history'  => ['party', 'Party Role History', 'report', 'Reports', 'reports/run.php', ['report' => 'party_role_history'], 1],
        'rpt.doc_reissues'        => ['party', 'Reissued Documents', 'report', 'Reports', 'reports/run.php', ['report' => 'doc_reissues'], 1],

        // ---------------- Savings, share capital and time deposits
        'sav.accounts'            => ['sav', 'Savings Account Center', 'center', 'Transactions', 'coop/sav_accounts.php', [], 1],
        'sav.transact'            => ['sav', 'Savings Account Transaction', 'transaction', 'Transactions', 'coop/sav_transact.php', [], 1],
        'sav.transfer'            => ['sav', 'Transfer Between Accounts', 'transaction', 'Transactions', 'coop/sav_transfer.php', [], 1],
        'sav.interest'            => ['sav', 'Post Savings Interest', 'transaction', 'Transactions', 'coop/sav_interest.php', [], 1],
        'sav.passbook'            => ['sav', 'Passbook Printing', 'transaction', 'Transactions', 'coop/sav_passbook.php', [], 1],
        'sav.td'                  => ['sav', 'Time Deposit Center', 'transaction', 'Transactions', 'coop/sav_td.php', [], 1],
        'sav.batch'               => ['sav', 'Batch Deductions (Payroll / CBU)', 'transaction', 'Transactions', 'coop/sav_batch.php', [], 1],
        'sav.clearing'            => ['sav', 'Check Clearing', 'transaction', 'Transactions', 'coop/sav_clearing.php', [], 1],
        'sav.products'            => ['sav', 'Savings & Deposit Products', 'setup', 'Setup', 'coop/sav_products.php', [], 1],
        'sav.txn_codes'           => ['sav', 'Savings Transaction Codes', 'setup', 'Setup', 'coop/sav_txn_codes.php', [], 1],
        'rpt.sav_list'            => ['sav', 'Savings List', 'report', 'Reports', 'reports/run.php', ['report' => 'sav_list'], 1],
        'rpt.sav_journal'         => ['sav', 'Savings Journal', 'report', 'Reports', 'reports/run.php', ['report' => 'sav_journal'], 1],
        'rpt.sav_balances'        => ['sav', 'Savings Account Balances', 'report', 'Reports', 'reports/run.php', ['report' => 'sav_balances'], 1],
        'rpt.sav_schedule'        => ['sav', 'Schedule of Savings Accounts', 'report', 'Reports', 'reports/run.php', ['report' => 'sav_schedule'], 1],
        'rpt.sav_dormant'         => ['sav', 'Dormant Accounts', 'report', 'Reports', 'reports/run.php', ['report' => 'sav_dormant'], 1],
        'rpt.sav_interest'        => ['sav', 'Interest Posting Register', 'report', 'Reports', 'reports/run.php', ['report' => 'sav_interest'], 1],
        'rpt.td_list'             => ['sav', 'Time Deposits by Product', 'report', 'Reports', 'reports/run.php', ['report' => 'td_list'], 1],
        'rpt.td_maturity'         => ['sav', 'Time Deposit Maturity Schedule', 'report', 'Reports', 'reports/run.php', ['report' => 'td_maturity'], 1],
        'rpt.td_accrued'          => ['sav', 'Time Deposit Accrued Interest', 'report', 'Reports', 'reports/run.php', ['report' => 'td_accrued'], 1],
        'rpt.sav_statement'       => ['sav', 'Savings Account Statement', 'report', 'Reports', 'reports/run.php', ['report' => 'sav_statement'], 0],

        // ---------------- Loans
        'loan.applications'       => ['loan', 'Loan Application Center', 'center', 'Transactions', 'coop/loan_applications.php', [], 1],
        'loan.application'        => ['loan', 'Loan Application Form', 'transaction', 'Transactions', 'coop/loan_application.php', [], 0],
        'loan.ci'                 => ['loan', 'Credit Investigation', 'transaction', 'Transactions', 'coop/loan_ci.php', [], 0],
        'loan.release'            => ['loan', 'Loan Release', 'transaction', 'Transactions', 'coop/loan_release.php', [], 1],
        'loan.vouchers'           => ['loan', 'Loan Release Vouchers', 'center', 'Transactions', 'coop/loan_vouchers.php', [], 1],
        'loan.accounts'           => ['loan', 'Loan Accounts Center', 'center', 'Transactions', 'coop/loan_accounts.php', [], 1],
        'loan.adjustments'        => ['loan', 'Loan Adjustments', 'transaction', 'Transactions', 'coop/loan_adjustments.php', [], 1],
        'loan.waivers'            => ['loan', 'Interest / Penalty Waiving', 'transaction', 'Transactions', 'coop/loan_waivers.php', [], 1],
        'loan.restructure'        => ['loan', 'Restructure / Renew / Write Off', 'transaction', 'Transactions', 'coop/loan_restructure.php', [], 1],
        'loan.docs'               => ['loan', 'Loan Documents', 'transaction', 'Transactions', 'coop/loan_docs.php', [], 0],
        'loan.penalties'          => ['loan', 'Post Loan Penalties & Interest Accrual', 'transaction', 'Transactions', 'coop/loan_penalties.php', [], 1],
        'loan.products'           => ['loan', 'Loan Products', 'setup', 'Setup', 'coop/loan_products.php', [], 1],
        'loan.charges'            => ['loan', 'Loan Charges', 'setup', 'Setup', 'coop/loan_charges.php', [], 1],
        'loan.purposes'           => ['loan', 'Loan Purposes', 'setup', 'Setup', 'coop/loan_purposes.php', [], 1],
        'loan.approval_matrix'    => ['loan', 'Loan Approval Matrix', 'setup', 'Setup', 'coop/loan_approval_matrix.php', [], 1],
        'rpt.loan_products'       => ['loan', 'Loan Product List', 'report', 'Reports', 'reports/run.php', ['report' => 'loan_products'], 1],
        'rpt.loan_schedule_recv'  => ['loan', 'Schedule of Loans Receivable', 'report', 'Reports', 'reports/run.php', ['report' => 'loan_schedule_recv'], 1],
        'rpt.loan_releases'       => ['loan', 'Loan Releases', 'report', 'Loans Summary', 'reports/run.php', ['report' => 'loan_releases'], 1],
        'rpt.loan_due_vs_coll'    => ['loan', 'Loan Due vs. Collection', 'report', 'Loans Summary', 'reports/run.php', ['report' => 'loan_due_vs_coll'], 1],
        'rpt.loan_due'            => ['loan', 'Loans Due for Collection', 'report', 'Loans Summary', 'reports/run.php', ['report' => 'loan_due'], 1],
        'rpt.loan_collections'    => ['loan', 'Loan Collection List', 'report', 'Loans Summary', 'reports/run.php', ['report' => 'loan_collections'], 1],
        'rpt.loan_no_payments'    => ['loan', 'Loans With No Payments', 'report', 'Loans Summary', 'reports/run.php', ['report' => 'loan_no_payments'], 1],
        'rpt.loan_soa'            => ['loan', 'Loan Statement of Account', 'report', 'Loans Summary', 'reports/run.php', ['report' => 'loan_soa'], 1],
        'rpt.loan_aging_maturity' => ['loan', 'Aging of Loans by Maturity', 'report', 'Loans Aging', 'reports/run.php', ['report' => 'loan_aging_maturity'], 1],
        'rpt.loan_aging_par'      => ['loan', 'Aging of Loans at PAR', 'report', 'Loans Aging', 'reports/run.php', ['report' => 'loan_aging_par'], 1],
        'rpt.loan_aging_amort'    => ['loan', 'Aging of Loans by Amortization', 'report', 'Loans Aging', 'reports/run.php', ['report' => 'loan_aging_amort'], 1],
        'rpt.loan_portfolio'      => ['loan', 'Loan Portfolio Analysis', 'report', 'Loans Aging', 'reports/run.php', ['report' => 'loan_portfolio'], 1],
        'rpt.loan_comaker'        => ['loan', 'Co-maker / Guarantor Exposure', 'report', 'Reports', 'reports/run.php', ['report' => 'loan_comaker'], 1],
        'rpt.loan_collateral'     => ['loan', 'Collateral Register', 'report', 'Reports', 'reports/run.php', ['report' => 'loan_collateral'], 1],
        'rpt.loan_gl_compare'     => ['loan', 'Schedule of Loans vs GL', 'report', 'Reports', 'reports/run.php', ['report' => 'loan_gl_compare'], 1],
        'rpt.loan_waivers'        => ['loan', 'Waivers and Adjustments', 'report', 'Reports', 'reports/run.php', ['report' => 'loan_waivers'], 1],
        'rpt.loan_writeoffs'      => ['loan', 'Written-off Loans and Recoveries', 'report', 'Reports', 'reports/run.php', ['report' => 'loan_writeoffs'], 1],

        // ---------------- Teller
        'teller.shift'            => ['teller', 'Teller Shift & Cash Count', 'transaction', 'Transactions', 'coop/teller_shift.php', [], 1],
        // the teller's two counters (v33: moved here from Savings & Deposits and Loans; the page keys are unchanged)
        'sav.center'              => ['teller', 'Savings Transaction Center', 'center', 'Transactions', 'coop/sav_center.php', [], 1],
        'loan.collection'         => ['teller', 'Loan Collection', 'transaction', 'Transactions', 'coop/loan_collection.php', [], 1],
        'teller.or'               => ['teller', 'Official Receipt (Member Collection)', 'transaction', 'Transactions', 'coop/teller_or.php', [], 1],
        // no longer in the menu (version 39): withdrawals are made on Savings Account Transaction; its vouchers still
        // open from their links, and a payable kept for a member is paid from Unclaimed Distributions
        'teller.disburse'         => ['teller', 'Member Disbursement (Cash Voucher)', 'transaction', 'Transactions', 'coop/teller_disburse.php', [], 0],
        'teller.receipts'         => ['teller', 'Official Receipt List', 'center', 'Transactions', 'coop/teller_receipts.php', [], 1],
        'rpt.teller_journal'      => ['teller', 'Teller Transaction Journal', 'report', 'Reports', 'reports/run.php', ['report' => 'teller_journal'], 1],
        'rpt.teller_daily'        => ['teller', 'Daily Collection & Disbursement Summary', 'report', 'Reports', 'reports/run.php', ['report' => 'teller_daily'], 1],
        'rpt.teller_over_short'   => ['teller', 'Teller Over / Short', 'report', 'Reports', 'reports/run.php', ['report' => 'teller_over_short'], 1],
        'rpt.teller_or_list'      => ['teller', 'Official Receipt Register', 'report', 'Reports', 'reports/run.php', ['report' => 'teller_or_list'], 1],
        'rpt.teller_cash_position'=> ['teller', 'Cash Position', 'report', 'Reports', 'reports/run.php', ['report' => 'teller_cash_position'], 1],

        // ---------------- Year-end distribution
        'dist.surplus'            => ['dist', 'Net Surplus Allocation', 'transaction', 'Transactions', 'coop/dist_surplus.php', [], 1],
        'dist.isc'                => ['dist', 'Interest on Share Capital', 'transaction', 'Transactions', 'coop/dist_batch.php', ['kind' => 'isc'], 1],
        'dist.pr'                 => ['dist', 'Patronage Refund', 'transaction', 'Transactions', 'coop/dist_batch.php', ['kind' => 'pr'], 1],
        'dist.batches'            => ['dist', 'Distribution Batches', 'center', 'Transactions', 'coop/dist_batches.php', [], 1],
        'rpt.dist_register'       => ['dist', 'Distribution Register', 'report', 'Reports', 'reports/run.php', ['report' => 'dist_register'], 1],
        'rpt.dist_unclaimed'      => ['dist', 'Unclaimed Distributions', 'report', 'Reports', 'reports/run.php', ['report' => 'dist_unclaimed'], 1],
        'rpt.dist_summary'        => ['dist', 'Net Surplus Allocation Summary', 'report', 'Reports', 'reports/run.php', ['report' => 'dist_summary'], 1],

        // ---------------- CDA compliance
        'cda.officers'            => ['cda', 'Officers, Committees & Trainings', 'setup', 'Setup', 'coop/cda_officers.php', [], 1],
        'cda.compliance'          => ['cda', 'Compliance Tracking', 'transaction', 'Transactions', 'coop/cda_compliance.php', [], 1],
        'cda.calendar'            => ['cda', 'Regulatory Calendar', 'transaction', 'Transactions', 'coop/cda_calendar.php', [], 1],
        'cda.capr'                => ['cda', 'CAPR Data Preparation & Export', 'transaction', 'Transactions', 'coop/cda_capr.php', [], 1],
        'cda.mappings'            => ['cda', 'Report Field Mappings', 'setup', 'Setup', 'coop/cda_mappings.php', [], 1],
        'rpt.cda_officers'        => ['cda', 'List of Officers and Committees', 'report', 'Reports', 'reports/run.php', ['report' => 'cda_officers'], 1],
        'rpt.cda_compliance'      => ['cda', 'Compliance Status', 'report', 'Reports', 'reports/run.php', ['report' => 'cda_compliance'], 1],

        // ---------------- Water Billing reports, run by the accounting report engine (app/reports/water.php)
        'rpt.water_collection_summary' => ['water', 'Collection Summary', 'report', 'Reports', 'reports/run.php', ['report' => 'water_collection_summary'], 1],
        'rpt.water_revenue_period'     => ['water', 'Revenue by Billing Period', 'report', 'Reports', 'reports/run.php', ['report' => 'water_revenue_period'], 1],
        'rpt.water_receivables_source' => ['water', 'Receivables by Source', 'report', 'Reports', 'reports/run.php', ['report' => 'water_receivables_source'], 1],
        'rpt.water_payment_history'    => ['water', 'Payment History (Ledger)', 'report', 'Reports', 'reports/run.php', ['report' => 'water_payment_history'], 1],
        'rpt.water_account_statement'  => ['water', 'Water Service Account Statement', 'report', 'Reports', 'reports/run.php', ['report' => 'water_account_statement'], 1],
        'rpt.water_posting_log'        => ['water', 'Water Posting Log & Exceptions', 'report', 'Reports', 'reports/run.php', ['report' => 'water_posting_log'], 1],
        'rpt.water_mapping_check'      => ['water', 'Account Mapping Validation', 'report', 'Reports', 'reports/run.php', ['report' => 'water_mapping_check'], 1],
    ] + $waterPages,

    // Pages shown in more than one module menu (page access is still one setting)
    'menu_aliases' => [
        // Material Issuance (water module) moves the one cooperative stock ledger: also offered under Inventory
        'inv' => ['vend.purchase_orders', 'vend.receive_items', 'water.item_issuance'],
    ],

    // A module's card on the Report Center may carry a name of its own (v29): the reports of the
    // Financial menu are the "Financial Reports"
    'report_center_names' => [
        'coa' => 'Financial Reports',
    ],

    // Pages that any logged-in user can open (not access-controlled)
    'open_routes' => [
        'auth.change_password' => 'auth/change_password.php',
        'auth.logout'          => 'auth/logout.php',
        'auth.denied'          => 'auth/denied.php',
        'auth.switch_company'  => 'auth/switch_company.php',
        'api.lookup'           => 'api/lookup.php',
        'file.logo'            => 'files/logo.php',
        'file.item_image'      => 'files/item_image.php',
        'file.attachment'      => 'files/attachment.php',
        'api.coop'             => 'coop/api.php',
        'file.member'          => 'coop/member_file.php',
    ],
];

// Teller > Water Bill Collection (version 68): after Official Receipt List, before the teller's reports (the menu shows a
// module's groups in the order of its pages; Page Access Configuration lists them in this order too)
$tellerAt = array_search('teller.receipts', array_keys($registryOut['pages']), true);
$registryOut['pages'] = $tellerAt === false ? $registryOut['pages'] + $waterTellerPages
    : array_slice($registryOut['pages'], 0, $tellerAt + 1, true) + $waterTellerPages + array_slice($registryOut['pages'], $tellerAt + 1, null, true);
return $registryOut;
