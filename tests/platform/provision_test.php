<?php
declare(strict_types=1);

/**
 * Setting up a new company on the platform (Provision), end to end, on a template at the program's version.
 *
 * Run it through tests/platform/run.sh, which makes a throw-away copy of the program (the platform's switch file is
 * written under storage/platform of the copy) and a template database from database/accounting_system_clean.sql.
 * Run directly, it must be given the copy:  DB_NAME=<template db> php provision_test.php <program copy>
 */
if (PHP_SAPI !== 'cli' || !isset($argv[1]) || !is_file($argv[1] . '/app/bootstrap.php')) {
    exit("Run tests/platform/run.sh\n");
}
$_SESSION = [];
require $argv[1] . '/app/bootstrap.php';

$pass = 0;
$fail = 0;
function check(bool $ok, string $what): void
{
    global $pass, $fail;
    $ok ? $pass++ : $fail++;
    echo ($ok ? '  ok    ' : '  FAIL  ') . $what . "\n";
}

$tpl = Sql::to(DB::pdo()->query('SELECT DATABASE()')->fetchColumn());
check(Schema::pendingOn($tpl) === [], 'the template is at the program\'s version');

// the template describes itself: none of this may reach the new company
$tpl->run("UPDATE settings SET setting_value = 'TEMPLATE MULTI-PURPOSE COOPERATIVE' WHERE setting_key = 'coop_registered_name'");
$tpl->run("UPDATE settings SET setting_value = 'Template General Manager' WHERE setting_key = 'coop_signatory_gm'");
$tpl->run("UPDATE settings SET setting_value = 'CDA-TEMPLATE-001' WHERE setting_key = 'coop_cda_reg_no'");

$admin = (int)DB::value("SELECT id FROM users WHERE username = 'admin'");
Auth::actAs($admin);
$p = Provision::setupPrimary(['username' => 'superadmin', 'full_name' => 'Platform Admin', 'email' => '', 'password' => 'Super#Admin2026x'],
    ['name' => 'TEMPLATE COOPERATIVE', 'address' => '', 'contact_person' => '', 'phone' => '', 'email' => '', 'tin' => ''], $admin, false);
$saId = (int)Master::sql()->value("SELECT id FROM super_admins WHERE username = 'superadmin'");
$owner = ['username' => 'testowner', 'full_name' => 'Test Owner', 'email' => '', 'password' => 'Owner#Pass2026x'];

echo "New company\n";
$id = Provision::create(['name' => 'TEST COMPANY', 'address' => 'Purok Caimito, Cogon Road', 'contact_person' => '', 'phone' => '0917 000 0000',
    'email' => 'test@example.test', 'tin' => '315-619-693-0001', 'notes' => '', 'require_approval' => false], $owner, (int)$p['company_id'], $saId);
$c = Master::company($id, true);
check($c['status'] === 'active', 'TEST COMPANY is active (' . $c['status'] . ($c['last_error'] ? ': ' . $c['last_error'] : '') . ')');
$steps = Master::sql()->pairs('SELECT step, ok FROM company_provisioning_log WHERE company_id = :c', ['c' => $id]);
foreach (['copy_structure', 'copy_setup', 'triggers', 'views', 'owner_account', 'verify', 'register', 'activate'] as $s) {
    check((int)($steps[$s] ?? 0) === 1, "step $s");
}
$new = Sql::to((string)$c['db_name']);
check(Schema::pendingOn($new) === [], 'the new database matches the program (no upgrade script pending)');
check(WaterSchema::missingViews($new->pdo) === [], 'the water views chartofaccntstbl and operator are there');
check(Audit::triggersInPlace($new), 'the audit trail protection is in place');

// every foreign key of the new database points at a row that is there
$broken = [];
foreach ($new->all("SELECT table_name AS t, column_name AS c, referenced_table_name AS rt, referenced_column_name AS rc
                      FROM information_schema.key_column_usage WHERE table_schema = DATABASE() AND referenced_table_name IS NOT NULL") as $fk) {
    $n = (int)$new->value("SELECT COUNT(*) FROM `{$fk['t']}` x LEFT JOIN `{$fk['rt']}` y ON y.`{$fk['rc']}` = x.`{$fk['c']}`
                            WHERE x.`{$fk['c']}` IS NOT NULL AND y.`{$fk['rc']}` IS NULL");
    if ($n) {
        $broken[] = "{$fk['t']}.{$fk['c']} ($n)";
    }
}
check($broken === [], 'every foreign key resolves' . ($broken ? ': ' . implode(', ', $broken) : ''));
// and the links the program keeps without a foreign key
$links = [
    'accounts.type_id -> account_types' => 'SELECT COUNT(*) FROM accounts a LEFT JOIN account_types t ON t.id = a.type_id WHERE a.type_id IS NOT NULL AND t.id IS NULL',
    'sav_txn_codes.opposite_account_id -> accounts' => 'SELECT COUNT(*) FROM sav_txn_codes s LEFT JOIN accounts a ON a.id = s.opposite_account_id WHERE s.opposite_account_id IS NOT NULL AND a.id IS NULL',
    'bill_codes accounts' => 'SELECT COUNT(*) FROM bill_codes b LEFT JOIN accounts a ON a.id = b.ar_account LEFT JOIN accounts i ON i.id = b.income_account
                              WHERE (b.ar_account IS NOT NULL AND a.id IS NULL) OR (b.income_account IS NOT NULL AND i.id IS NULL)',
    'water billing settings -> accounts' => "SELECT COUNT(*) FROM water_billing_settings w LEFT JOIN accounts a ON a.id = w.setting_value
                                             WHERE w.setting_key LIKE '%account_id' AND w.setting_value <> '' AND a.id IS NULL",
    'water billing settings -> the Water Bill code' => "SELECT COUNT(*) FROM water_billing_settings w LEFT JOIN bill_codes b ON b.code_id = w.setting_value
                                                       WHERE w.setting_key = 'water_billing_bill_code_id' AND b.code_id IS NULL",
    'water rates -> rate codes and bill codes' => 'SELECT COUNT(*) FROM water_meter_members m LEFT JOIN rate_code r ON r.rc_id = m.rc_id LEFT JOIN bill_codes b ON b.code_id = m.bill_code_id
                                                   WHERE r.rc_id IS NULL OR (m.bill_code_id IS NOT NULL AND b.code_id IS NULL)',
    'discount privileges -> discounts and bill codes' => 'SELECT COUNT(*) FROM discount_privilege_rules d LEFT JOIN discounts x ON x.discount_id = d.discount_id
                                                          LEFT JOIN bill_codes b ON b.code_id = d.bill_code_id WHERE x.discount_id IS NULL OR (d.bill_code_id IS NOT NULL AND b.code_id IS NULL)',
    'bill codes linked to an item (items are not copied)' => 'SELECT COUNT(*) FROM bill_codes WHERE item_id IS NOT NULL',
    'business units with a usual site (sites are not copied)' => 'SELECT COUNT(*) FROM business_units WHERE default_site_id IS NOT NULL',
];
foreach ($links as $what => $sql) {
    check((int)$new->value($sql) === 0, $what . ': none broken');
}

// the set-up lists came along, as the template has them
foreach (array_keys(Provision::COPY) as $t) {
    $want = (int)$tpl->value("SELECT COUNT(*) FROM `$t`");
    $got = (int)$new->value("SELECT COUNT(*) FROM `$t`");
    if ($want !== $got) {
        check(false, "$t: $got rows copied of $want");
    }
}
check(true, count(Provision::COPY) . ' set-up lists copied with all their rows');
check((int)$new->value("SELECT COUNT(*) FROM business_units WHERE code = 'WU'") === 1, 'the Water Utility business unit is there');
check((int)$new->value('SELECT COUNT(*) FROM account_types WHERE is_system = 1') > 0, 'the account types are there');
check(array_sum(array_map('count', Provision::copyGroups())) === count(Provision::COPY), 'the New company page shows every copied list once');

// the new company describes itself
$s = $new->pairs('SELECT setting_key, setting_value FROM settings');
check(($s['company_name'] ?? '') === 'TEST COMPANY' && ($s['company_tin'] ?? '') === '315-619-693-0001', 'company name and TIN are the new company\'s');
check(($s['coop_registered_name'] ?? '') === '' && ($s['coop_signatory_gm'] ?? '') === '' && ($s['coop_cda_reg_no'] ?? '') === '',
    'the template\'s registered name, General Manager and CDA number are not copied');
$bp = $new->row('SELECT name, address1, telephoneNo, tinNo, email FROM bussinessprofile');
check($bp && $bp['name'] === 'TEST COMPANY' && $bp['tinNo'] === '315-619-693-0001' && $bp['address1'] === 'Purok Caimito, Cogon Road',
    'the water institution profile is the new company');

// nothing beyond the set-up lists
foreach (['customers', 'vendors', 'items', 'water_accounts', 'members', 'loan_products', 'sav_products', 'classes', 'transactions', 'journal_lines'] as $t) {
    if ((int)$new->value('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = :t', ['t' => $t])) {
        check((int)$new->value("SELECT COUNT(*) FROM `$t`") === 0, "$t: empty");
    }
}
check((int)$new->value('SELECT COUNT(*) FROM users') === 1, 'the owner is the only user');

echo "Set it up again (a company whose set-up failed)\n";
$m = Master::sql();
$failedId = $m->insert('companies', ['name' => 'FAILED BEFORE', 'status' => 'failed', 'template_company_id' => (int)$p['company_id'],
    'created_by' => $saId, 'last_error' => 'Step verify: an earlier version could not finish']);
$m->insert('company_codes', ['company_id' => $failedId, 'code' => CompanyCode::generate('FAILED BEFORE'), 'status' => 'active', 'created_by' => 'test']);
Provision::retry($failedId, ['username' => 'secondowner', 'full_name' => 'Second Owner', 'email' => '', 'password' => 'Owner#Pass2026x']);
$f = Master::company($failedId, true);
check($f['status'] === 'active', 'set up again: active (' . $f['status'] . ')');
check(Schema::pendingOn(Sql::to((string)$f['db_name'])) === [], 'its database matches the program');

echo "Products and classes copied from another company (version 73)\n";
// the template's products (a company the platform sets up gets none): a class, a savings product open to two member
// types with its rate, a time deposit product, a loan charge crediting the savings product, a loan product with its rate
// and charge, one product on a GL account the new company lacks
$acc = fn(string $code) => (int)$tpl->value('SELECT id FROM accounts WHERE code = :c', ['c' => $code]);
$tpl->insert('classes', ['name' => 'MAIN', 'description' => 'Main office', 'is_active' => 1, 'sort_order' => 1]);
$tpl->insert('classes', ['name' => 'CREDIT', 'description' => 'Credit department', 'is_active' => 1, 'sort_order' => 2]);
$special = $tpl->insert('accounts', ['code' => '2397', 'name' => 'Savings Deposits - Christmas Savings', 'account_type' => 'Other Current Liability', 'category' => 'Liability',
    'normal_balance' => 'Credit', 'parent_id' => $acc('2300'), 'is_active' => 1, 'is_system' => 0]);
$types = $tpl->pairs("SELECT code, id FROM member_types WHERE code IN ('REG', 'ASI')");
$s3 = $tpl->insert('sav_products', ['code' => '3', 'name' => 'Regular Savings', 'product_type' => 'ordinary', 'liability_account_id' => $acc('2300'), 'is_active' => 1, 'calendar_days' => 365,
    'eligible_types' => $types['REG'] . ',' . $types['ASI']]);
$s4 = $tpl->insert('sav_products', ['code' => '4', 'name' => 'Christmas Savings', 'product_type' => 'special', 'liability_account_id' => $special, 'is_active' => 1, 'calendar_days' => 365]);
$s6 = $tpl->insert('sav_products', ['code' => '6', 'name' => 'Paid Up Share Capital', 'product_type' => 'share_capital', 'liability_account_id' => $acc('3010'), 'is_active' => 1, 'calendar_days' => 365, 'par_value' => '100']);
$tpl->insert('sav_products', ['code' => '19', 'name' => 'Time Deposit 365 Days', 'product_type' => 'time_deposit', 'liability_account_id' => $acc('2310'), 'accrued_account_id' => $acc('2320'),
    'maturity_value' => 365, 'maturity_unit' => 'days', 'is_active' => 1, 'calendar_days' => 365]);
$tpl->insert('sav_product_rates', ['product_id' => $s3, 'amount_from' => '0', 'amount_to' => '999999999999.99', 'term_from' => 0, 'term_to' => 0, 'effective_date' => '2020-01-01', 'rate' => '1.0000', 'posting_method' => 'quarterly']);
$cbu = $tpl->insert('loan_charges', ['code' => 'CBU', 'name' => 'Share Capital Build-up', 'charge_type' => 'savings', 'sav_product_id' => $s6, 'charge_by' => 'fixed_rate', 'value' => '2', 'effective_date' => '2020-01-01', 'is_active' => 1]);
$ins = $tpl->insert('loan_charges', ['code' => 'INS', 'name' => 'Loan Protection', 'charge_type' => 'non_financial', 'account_id' => $acc('4410'), 'charge_by' => 'rate_by_term', 'value' => '0', 'effective_date' => '2020-01-01', 'is_active' => 1]);
$tpl->insert('loan_charge_ranges', ['charge_id' => $ins, 'range_from' => '1', 'range_to' => '12', 'value' => '1.0000']);
$l23 = $tpl->insert('loan_products', ['code' => '23', 'name' => 'Regular Loan', 'loan_type' => 'Provident', 'receivable_account_id' => $acc('1210'), 'interest_account_id' => $acc('4400'),
    'penalty_account_id' => $acc('4430'), 'calendar_days' => 365, 'is_active' => 1, 'mode_of_payment' => 'monthly', 'term_unit' => 'months', 'interest_method' => 'diminishing',
    'amort_type' => 'equal_amortization', 'rate_default' => '18.0000']);
$tpl->insert('loan_product_rates', ['product_id' => $l23, 'term_from' => '1', 'term_to' => '36', 'amount_from' => '0', 'amount_to' => '0', 'effective_date' => '2020-01-01', 'rate' => '18.0000']);
$tpl->insert('loan_product_charges', ['product_id' => $l23, 'charge_id' => $cbu, 'sort_order' => 1]);
$tpl->insert('loan_product_charges', ['product_id' => $l23, 'charge_id' => $ins, 'sort_order' => 2]);
// the new company has a product of one of these codes already (its own, left as it is)
$new->insert('sav_products', ['code' => '4', 'name' => 'Its Own Christmas Savings', 'product_type' => 'special', 'liability_account_id' => (int)$new->value("SELECT id FROM accounts WHERE code = '2305'"), 'is_active' => 1, 'calendar_days' => 365]);
$c = Master::company($id, true);
$tplCompany = Master::company((int)$p['company_id'], true);
check(isset(SetupCopy::sources($id)[(int)$p['company_id']]) && !isset(SetupCopy::sources($id)[$id]), 'the companies it may copy from: the others, not itself');
$plan = SetupCopy::plan($tpl, $new);
check($plan['classes'] === ['MAIN', 'CREDIT'] && $plan['savings'] === ['3 Regular Savings', '6 Paid Up Share Capital', '19 Time Deposit 365 Days'] && $plan['loans'] === ['23 Regular Loan']
    && $plan['charges'] === ['CBU Share Capital Build-up', 'INS Loan Protection'] && $plan['accounts'] === [] && $plan['have']['savings'] === 1,
    'what is copied: 2 classes, 3 savings & deposit products (4 is there already), 1 loan product, 2 loan charges (' . json_encode($plan) . ')');
$r = SetupCopy::run($tpl, $new, $tplCompany, $c);
check($r['text'] === '2 classes, 3 savings & deposit products, 1 loan product, 2 loan charges, 2 interest rates, 2 product charges', 'copied: ' . $r['text']);
$np = $new->row("SELECT p.*, a.code AS acode FROM sav_products p JOIN accounts a ON a.id = p.liability_account_id WHERE p.code = '3'");
$newTypes = $new->pairs("SELECT id, code FROM member_types");
check($np && $np['acode'] === '2300' && implode(',', array_map(fn($i) => $newTypes[(int)$i] ?? '?', explode(',', (string)$np['eligible_types']))) === 'REG,ASI'
    && (int)$new->value('SELECT COUNT(*) FROM sav_product_rates WHERE product_id = :p', ['p' => $np['id']]) === 1, 'Regular Savings: its GL account and member types by code, its rate');
check($new->value("SELECT name FROM sav_products WHERE code = '4'") === 'Its Own Christmas Savings', 'the company\'s own product 4 left as it is');
$nl = $new->row("SELECT * FROM loan_products WHERE code = '23'");
check($nl && (int)$new->value('SELECT COUNT(*) FROM loan_product_rates WHERE product_id = :p', ['p' => $nl['id']]) === 1
    && $new->column('SELECT c.code FROM loan_product_charges pc JOIN loan_charges c ON c.id = pc.charge_id WHERE pc.product_id = :p ORDER BY pc.sort_order', ['p' => $nl['id']]) === ['CBU', 'INS'],
    'Regular Loan: its rate and its two charges');
check($new->value("SELECT p.code FROM loan_charges c JOIN sav_products p ON p.id = c.sav_product_id WHERE c.code = 'CBU'") === '6'
    && (int)$new->value("SELECT COUNT(*) FROM loan_charge_ranges r JOIN loan_charges c ON c.id = r.charge_id WHERE c.code = 'INS'") === 1, 'the charges: crediting the copied share capital product, with their ranges');
check($new->column('SELECT name FROM classes ORDER BY sort_order') === ['MAIN', 'CREDIT'], 'the classes');
check((int)$new->value("SELECT COUNT(*) FROM audit_trail WHERE action = 'setup_copied'") === 1 && (int)$m->value("SELECT COUNT(*) FROM platform_audit WHERE action = 'company_setup_copied' AND company_id = :c", ['c' => $id]) === 1,
    'in the company\'s audit trail and the platform\'s activity');
// a product on a GL account the company lacks: the account is copied with it (under its parent, by code)
$tpl->insert('sav_products', ['code' => '41', 'name' => 'Christmas Savings 2', 'product_type' => 'special', 'liability_account_id' => $special, 'is_active' => 1, 'calendar_days' => 365]);
$plan = SetupCopy::plan($tpl, $new);
check($plan['savings'] === ['41 Christmas Savings 2'] && $plan['accounts'] === ['2397 Savings Deposits - Christmas Savings'], 'a product on an account the company lacks: the account named with it');
SetupCopy::run($tpl, $new, $tplCompany, $c);
check($new->value("SELECT a.code FROM sav_products p JOIN accounts a ON a.id = p.liability_account_id WHERE p.code = '41'") === '2397'
    && $new->value("SELECT p.code FROM accounts a JOIN accounts p ON p.id = a.parent_id WHERE a.code = '2397'") === '2300', '...copied, under its parent 2300');
$again = '';
try {
    SetupCopy::run($tpl, $new, $tplCompany, $c);
} catch (Throwable $e) {
    $again = $e->getMessage();
}
check($again === 'TEST COMPANY already has every class and product of TEMPLATE COOPERATIVE: nothing to copy.', 'copied again: nothing to copy (' . $again . ')');
check(Schema::pendingOn($new) === [], 'the company\'s database still matches the program');

echo "A template that needs a program update\n";
$tpl->exec('DROP VIEW operator');
$refused = '';
try {
    Provision::create(['name' => 'OTHER COMPANY', 'address' => '', 'contact_person' => '', 'phone' => '', 'email' => '', 'tin' => '', 'notes' => '', 'require_approval' => false],
        null, (int)$p['company_id'], $saId);
} catch (Throwable $e) {
    $refused = $e->getMessage();
}
check(str_contains($refused, 'needs a database update first') && str_contains($refused, '2026_12_01_water_billing.sql'), 'refused: ' . $refused);
check((int)$m->value("SELECT COUNT(*) FROM companies WHERE name = 'OTHER COMPANY'") === 0, 'and nothing was made');
check(WaterSchema::ensureViews($tpl->pdo) === '', 'the template\'s views made again');

echo "\n$pass passed, $fail failed\n";
exit($fail ? 1 : 0);
