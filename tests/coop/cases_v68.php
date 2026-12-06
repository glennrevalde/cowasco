<?php
declare(strict_types=1);

/**
 * Version 68: the requests of ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v29.xlsx:
 *  - Members & Others > Imported Records shows what the Consolidated Import brought, as the other imports': each kind
 *    by the import that brought it (a tab for each: Consolidated Import, the kind's own import page, Opening Balances
 *    Import) and filtered by its product: the savings product, the loan product, the time deposit product, the bill
 *    code of a water bill (found by its code or its name);
 *  - the Collection menu of Water Billing moved to Teller, as Teller > Water Bill Collection (Collection Management,
 *    Collections (Cashier), Payment History, Disconnection Management), with the migration 2027_06_06.
 * The page and the menus are also run over HTTP (tests/water/e2e_http.php, section v68) and in the browser.
 */

require_once APP_ROOT . '/water/common/importReviewHelpers.php';
require_once APP_ROOT . '/water/common/billBalanceUploadHelpers.php';

/** Every record of a kind as the page lists it with $f (all its pages) */
function v68All(string $kind, array $f): array
{
    $out = [];
    $page = 1;
    do {
        $r = ImportedRecords::list($kind, ImportedRecords::filters($kind, $f), $page);
        foreach ($r['rows'] as $row) {
            $out[] = $row;
        }
        $pages = (int)ceil(max(1, $r['total']) / ImportedRecords::PAGE_ROWS);
    } while ($page++ < $pages && $page < 200);
    return $out;
}

/** The id of a record as the page keys it */
function v68Id(string $kind, array $r): int
{
    return (int)($kind === 'water' ? $r['line_id'] : $r['id']);
}

/** The value of the product filter a record has */
function v68Product(string $kind, array $r): string
{
    return match ($kind) {
        'loans' => (string)$r['product_id'],
        'water' => $r['bill_code_id'] === null ? ImportedRecords::NO_BILL_CODE : (string)$r['bill_code_id'],
        default => (string)$r['product_id'],
    };
}

/**
 * The records of every import, made once: a Consolidated Import of three members (savings of two products, two loans
 * of two products, a time deposit, a one-time, an installment and a fixed share capital bill balance, each member's
 * water-service account opened), a balance of Import Savings, one of Opening Balances Import and a bill balance of
 * Upload Bill Balances.
 */
function v68Fixture(): array
{
    static $f = null;
    if ($f !== null) {
        return $f;
    }
    Auth::actAs($GLOBALS['adminId']);
    $f56 = v56Fixture();
    $f = ['fee' => $f56['fee'], 'pipe' => $f56['pipe'], 'class' => $f56['class'], 'cut' => Coop::addDays(today(), -6)];
    $second = (string)DB::value("SELECT name FROM loan_products WHERE is_active = 1 AND name <> 'Regular Loan' ORDER BY id LIMIT 1");
    $f['second_loan'] = $second;
    $person = fn(string $no, string $last, string $first) => ['member_no' => $no, 'last_name' => $last, 'first_name' => $first, 'middle_name' => 'Ocampo', 'birth_date' => '1983-08-19',
        'gender' => 'F', 'civil_status' => 'married', 'member_type' => 'REG', 'membership_date' => '2017-04-01', 'barangay' => 'Poblacion', 'city' => 'San Isidro', 'province' => 'Nueva Ecija',
        'water_rate_code' => 'RESIDENTIAL REGULAR / INSTITUTIONAL', 'water_pipe_size' => '1/2'];
    $loan = fn(string $name, string $principal, string $term, string $release, string $paid, string $interest, string $no) => ['loan_name' => $name, 'loan_principal' => $principal,
        'loan_term' => $term, 'loan_mode' => 'Monthly', 'loan_amort_type' => 'Diminishing, equal amortization', 'loan_rate' => '18', 'loan_release_date' => $release,
        'loan_principal_paid' => $paid, 'loan_interest_paid' => $interest, 'loan_penalties_paid' => '0', 'loan_no' => $no];
    $rows = [
        $person('V68-001', 'Villacorta', 'Rosario') + ['savings_code' => '01', 'savings_balance' => '1,200.00']
            + $loan('Regular Loan', '12000', '12 months', Coop::addMonths(today(), -6), '2000', '500', 'V68-LN-1')
            + ['one_time_balance' => '1500', 'one_time_code' => $f['fee']],
        $person('V68-002', 'Zaldivar', 'Perpetua') + ['savings_code' => '01', 'savings_balance' => '800']
            + $loan($second, '10000', '6 months', Coop::addMonths(today(), -3), '3000', '300', 'V68-LN-2')
            + ['installment_balance' => '900', 'installment_code' => $f['pipe'], 'installments' => '3'],
        $person('V68-003', 'Quiambao', 'Leticia') + ['savings_code' => '03', 'savings_balance' => '300']
            + ['td_principal' => '25000', 'td_accrued_interest' => '50.00', 'td_date_deposited' => Coop::addDays(today(), -40), 'td_term' => '180', 'td_rate' => '4.5', 'td_certificate_no' => 'V68-TD-1']
            + ['fsc_amount' => '100', 'share_capital_balance' => '200'],
    ];
    $b = v56Read(v56Csv($rows), 'v68 members.csv');
    $id = (int)$b['id'];
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $f['cut'], 'class_id' => (string)$f['class'], 'savings_txn_code' => 'INI', 'balancing_account' => '3900']);
    $sum = v56Check($id);
    $bad = DB::all('SELECT line_no, kind, errors FROM coop_import_lines WHERE batch_id = :b AND bad = 1', ['b' => $id]);
    $f['ci_bad'] = $bad;
    $f['ci_kinds'] = array_map(fn($k) => (int)$k['lines'], $sum['kinds']);
    v56Save($id);
    $f['ci_batch'] = $id;
    $f['ci_saved'] = (int)DB::value("SELECT COUNT(*) FROM coop_import_lines WHERE batch_id = :b AND status = 'saved'", ['b' => $id]);
    $f['members'] = array_map(fn($no) => Coop::member((int)DB::value('SELECT id FROM members WHERE member_no = :n', ['n' => $no])), ['V68-001', 'V68-002', 'V68-003']);
    // Import Savings and Opening Balances Import
    $f['own_member'] = v67Member('Ylagan', 'Consolacion');
    $f['own_entry'] = v67Savings($f['own_member'], '02', '2,000.00', $f['cut']);
    $f['obi_member'] = v67Member('Yuzon', 'Clarita');
    CoopImport::run('savings', CoopImport::parse("member_no,product,balance\n{$f['obi_member']['member_no']},01,650\n"), $f['cut'], acct('3900'), 'v68 opening savings.csv', 'coop.import');
    // Upload Bill Balances
    $f55 = v55Fixture();
    $date = Coop::addDays(today(), -5);
    $up = bbu_post(DB::pdo(), [v55Line(1, ['account_no' => 'W955002', 'billing_type' => 'One-Time', 'charge_code' => $f['fee'], 'balance' => '640.00', 'bill_date' => $date])],
        v55Common($f55, ['bill_date' => $date]), $f55['class'], (int)$GLOBALS['adminId'], 'v68 balances.csv');
    $f['upload_no'] = (string)$up['upload_no'];
    return $f;
}

test('Version 68: Imported Records shows what the Consolidated Import brought: each kind by its import (a tab for each), every record under the import that brought it', function () {
    $f = v68Fixture();
    eq([$f['ci_bad'], $f['ci_kinds']['savings'] ?? 0, $f['ci_kinds']['loan'] ?? 0, $f['ci_kinds']['td'] ?? 0, $f['ci_kinds']['bill'] ?? 0], [[], 3, 2, 1, 3],
        'the Consolidated Import file: 3 savings balances, 2 loans, 1 time deposit, 3 bill balances, every line good');
    check($f['ci_saved'] >= 12, 'every line saved (' . $f['ci_saved'] . ')');
    eq(array_keys(ImportedRecords::SOURCES), array_keys(ImportedRecords::KINDS), 'a set of imports for each kind');
    eq([ImportedRecords::SOURCES['savings'], ImportedRecords::SOURCES['water']],
        [['ci' => 'Consolidated Import', 'own' => 'Import Savings', 'obi' => 'Opening Balances Import'], ['ci' => 'Consolidated Import', 'own' => 'Upload Bill Balances']],
        'the imports named as each record names its own (Consolidated Import first)');
    // every record of every kind is under exactly the import it names, and the tabs add up to the whole list
    foreach (array_keys(ImportedRecords::KINDS) as $kind) {
        foreach (['open', 'deleted'] as $status) {
            $all = v68All($kind, ['status' => $status]);
            $counts = ImportedRecords::sourceCounts($kind, ImportedRecords::filters($kind, ['status' => $status]));
            eq(array_sum($counts), count($all), "$kind ($status): the tabs add up to All imports");
            $seen = [];
            foreach (ImportedRecords::SOURCES[$kind] as $src => $label) {
                $rows = v68All($kind, ['status' => $status, 'src' => $src]);
                $wrong = array_values(array_filter($rows, fn($r) => $r['source'] !== $label));
                eq([count($rows), $wrong ? $wrong[0]['source'] : null], [$counts[$src], null], "$kind ($status), tab $label: " . count($rows) . ' record(s), each naming this import');
                foreach ($rows as $r) {
                    $seen[v68Id($kind, $r)] = ($seen[v68Id($kind, $r)] ?? 0) + 1;
                }
            }
            eq([count($seen), max(array_merge([1], array_values($seen)))], [count($all), 1], "$kind ($status): each record under one tab");
        }
    }
    // the Consolidated Import's own records
    $nos = array_column($f['members'], 'member_no');
    $sav = array_filter(v68All('savings', ['src' => 'ci', 'q' => 'V68-']), fn($r) => in_array($r['member_no'], $nos, true));
    eq(count($sav), 3, 'Savings, tab Consolidated Import: the three savings balances of the file');
    $loans = array_column(v68All('loans', ['src' => 'ci', 'q' => 'V68-LN']), 'loan_no');
    sort($loans);
    eq($loans, ['V68-LN-1', 'V68-LN-2'], 'Loans, tab Consolidated Import: its two loans');
    eq(array_column(v68All('loans', ['src' => 'own', 'q' => 'V68-LN']), 'loan_no'), [], '...not under Import Loans');
    eq(array_column(v68All('td', ['src' => 'ci', 'q' => 'V68-TD']), 'certificate_no'), ['V68-TD-1'], 'Time Deposits, tab Consolidated Import: its time deposit');
    $water = v68All('water', ['src' => 'ci']);
    $mine = array_values(array_filter($water, fn($r) => in_array((string)$r['lastname'], ['Villacorta', 'Zaldivar', 'Quiambao'], true)));
    $types = array_column($mine, 'billing_type');
    sort($types);
    eq($types, ['installment', 'one_time', 'share_capital'], 'Water Bills, tab Consolidated Import: its one-time, installment and fixed share capital balances');
    eq(array_unique(array_column($mine, 'batch')), [ImportedRecords::batchOf((string)$mine[0]['upload_file'])], '...each with the batch no. of the import');
    check(!array_filter(v68All('water', ['src' => 'own']), fn($r) => in_array((string)$r['lastname'], ['Villacorta', 'Zaldivar', 'Quiambao'], true)), '...none under Upload Bill Balances');
    check((bool)array_filter(v68All('water', ['src' => 'own', 'q' => $f['upload_no']]), fn($r) => $r['upload_no'] === $f['upload_no']), 'a balance of Upload Bill Balances under its own tab');
    // the other imports of savings
    $own = array_column(v68All('savings', ['src' => 'own', 'q' => $f['own_member']['member_no']]), 'id');
    eq($own, [$f['own_entry']], 'a balance of Import Savings under Import Savings');
    $obi = v68All('savings', ['src' => 'obi', 'q' => $f['obi_member']['member_no']]);
    eq([count($obi), $obi[0]['source'] ?? null], [1, 'Opening Balances Import'], 'a balance of Opening Balances Import under Opening Balances Import');
    // a record deleted moves to the deleted ones of its tab
    $del = (int)(array_values(array_filter($sav, fn($r) => $r['member_no'] === 'V68-002'))[0]['id'] ?? 0);
    ImportedRecords::deleteSavings($del, 'Imported twice');
    check(!in_array($del, array_column(v68All('savings', ['src' => 'ci', 'q' => 'V68-']), 'id'), true) && in_array($del, array_column(v68All('savings', ['src' => 'ci', 'status' => 'deleted', 'q' => 'V68-']), 'id'), true),
        'deleted: no longer on file under Consolidated Import, listed with its deleted ones');
});

test('Version 68: Imported Records filtered by product: the savings, loan and time deposit products, the bill code of a water bill (by its code or its name)', function () {
    $f = v68Fixture();
    // the choices of each kind: the products its records have, with how many, adding up to the list
    foreach (array_keys(ImportedRecords::KINDS) as $kind) {
        foreach (['', 'ci'] as $src) {
            $base = ImportedRecords::filters($kind, ['src' => $src]);
            $opts = ImportedRecords::productOptions($kind, $base);
            $all = v68All($kind, ['src' => $src]);
            eq(array_sum(array_column($opts, 1)), count($all), "$kind" . ($src ? ', Consolidated Import' : '') . ': the products\' counts add up to the list');
            $by = [];
            foreach ($all as $r) {
                $by[v68Product($kind, $r)] = ($by[v68Product($kind, $r)] ?? 0) + 1;
            }
            foreach ($opts as $v => [$label, $n]) {
                $rows = v68All($kind, ['src' => $src, 'product' => (string)$v]);
                $other = array_filter($rows, fn($r) => v68Product($kind, $r) !== (string)$v);
                eq([count($rows), $n, count($other)], [$by[(string)$v] ?? 0, $by[(string)$v] ?? 0, 0], "$kind" . ($src ? ', Consolidated Import' : '') . ", $label: only its records");
            }
        }
    }
    // the words of the choices
    $p01 = (int)DB::value("SELECT id FROM sav_products WHERE code = '01'");
    $p03 = (int)DB::value("SELECT id FROM sav_products WHERE code = '03'");
    $sp = ImportedRecords::productOptions('savings', ImportedRecords::filters('savings', ['src' => 'ci']));
    $pr = DB::row('SELECT code, name FROM sav_products WHERE id = :i', ['i' => $p01]);
    eq($sp[(string)$p01][0] ?? null, $pr['code'] . ' ' . $pr['name'], 'a savings product by its code and name');
    $v68 = fn(array $rows) => array_values(array_filter($rows, fn($r) => str_starts_with((string)($r['member_no'] ?? ''), 'V68-')));
    eq(count($v68(v68All('savings', ['src' => 'ci', 'product' => (string)$p01, 'q' => 'V68-']))), 1, 'Savings product 01: the one balance of the file left on file (the other was deleted)');
    eq(array_column($v68(v68All('savings', ['src' => 'ci', 'product' => (string)$p03, 'q' => 'V68-'])), 'member_no'), ['V68-003'], 'Savings product 03 (share capital): its member');
    $l2 = (int)DB::value('SELECT id FROM loan_products WHERE name = :n', ['n' => $f['second_loan']]);
    eq(array_column(v68All('loans', ['src' => 'ci', 'product' => (string)$l2, 'q' => 'V68-LN']), 'loan_no'), ['V68-LN-2'], 'Loan product ' . $f['second_loan'] . ': its loan');
    $lo = ImportedRecords::productOptions('loans', ImportedRecords::filters('loans', []));
    check(isset($lo[(string)$l2]) && str_contains($lo[(string)$l2][0], $f['second_loan']), 'the loan product named among the choices');
    $tdp = (int)DB::value("SELECT a.product_id FROM td_placements t JOIN sav_accounts a ON a.id = t.account_id WHERE t.certificate_no = 'V68-TD-1'");
    eq(array_column(v68All('td', ['src' => 'ci', 'product' => (string)$tdp, 'q' => 'V68-TD']), 'certificate_no'), ['V68-TD-1'], 'Time deposit product: its time deposit');
    // water: the bill code (the code and its name), the bills without one, found by the name
    $fee = DB::row('SELECT code_id, code, description FROM bill_codes WHERE code = :c', ['c' => $f['fee']]);
    $wo = ImportedRecords::productOptions('water', ImportedRecords::filters('water', []));
    eq($wo[(string)$fee['code_id']][0] ?? null, $fee['code'] . ': ' . trim((string)$fee['description']), 'a bill code by its code and its name');
    eq(array_key_last($wo), ImportedRecords::NO_BILL_CODE, 'the bills without a bill code last');
    eq($wo[ImportedRecords::NO_BILL_CODE][0] ?? null, 'No bill code (fixed share capital)', '...named so');
    $byFee = v68All('water', ['product' => (string)$fee['code_id']]);
    check($byFee && !array_filter($byFee, fn($r) => (int)$r['bill_code_id'] !== (int)$fee['code_id']), 'Bill code ' . $fee['code'] . ': only its bills (' . count($byFee) . ')');
    check(in_array($f['upload_no'], array_column($byFee, 'upload_no'), true) && in_array('Villacorta', array_column($byFee, 'lastname'), true), '...of Upload Bill Balances and of the Consolidated Import');
    eq(count(v68All('water', ['product' => (string)$fee['code_id'], 'src' => 'ci', 'q' => 'Villacorta'])), 1, '...and of the Consolidated Import alone');
    $none = v68All('water', ['product' => ImportedRecords::NO_BILL_CODE]);
    check($none && !array_filter($none, fn($r) => $r['billing_type'] !== 'share_capital'), 'No bill code: the fixed share capital balances (' . count($none) . ')');
    // a part of the bill's name that is not in its code
    $words = trim(str_ireplace((string)$fee['code'], '', trim((string)$fee['description'])));
    $byName = $words !== '' ? v68All('water', ['q' => $words]) : [];
    check($words === '' || in_array((int)$fee['code_id'], array_map('intval', array_column($byName, 'bill_code_id')), true), 'found by the bill\'s name ("' . $words . '")');
    check((bool)v68All('water', ['q' => $f['fee'], 'src' => 'ci']), '...or by its code');
    // the tabs count with the product chosen; a choice no record has stays a choice
    $c = ImportedRecords::sourceCounts('water', ImportedRecords::filters('water', ['product' => (string)$fee['code_id']]));
    eq(array_sum($c), count($byFee), 'the tabs count the bills of the bill code chosen');
    $unused = (int)DB::value('SELECT p.id FROM loan_products p WHERE NOT EXISTS (SELECT 1 FROM loan_accounts l WHERE l.product_id = p.id AND l.release_mode = \'opening\') ORDER BY p.id LIMIT 1');
    if ($unused) {
        $lo2 = ImportedRecords::productOptions('loans', ImportedRecords::filters('loans', ['product' => (string)$unused]));
        eq($lo2[(string)$unused][1] ?? null, 0, 'a loan product chosen that no imported loan has: kept among the choices, with none');
        eq(ImportedRecords::list('loans', ImportedRecords::filters('loans', ['product' => (string)$unused]), 1)['total'], 0, '...and nothing listed');
    }
    // the filters as the address gives them
    eq(ImportedRecords::filters('water', ['src' => 'obi', 'product' => 'none', 'status' => 'gone', 'q' => '  pipe ']), ['q' => 'pipe', 'status' => 'open', 'src' => '', 'product' => 'none'],
        'an import a kind does not have is no filter; "none" is a water choice');
    eq(ImportedRecords::filters('savings', ['src' => 'ci', 'product' => 'none']), ['q' => '', 'status' => 'open', 'src' => 'ci', 'product' => ''], '...not a savings one');
    eq(ImportedRecords::filters('loans', ['product' => "3' OR 1=1", 'status' => 'deleted']), ['q' => '', 'status' => 'deleted', 'src' => '', 'product' => ''], 'a product that is not a number is no filter');
    eq(ImportedRecords::counts()['savings'], count(v68All('savings', [])), 'the Savings box counts all the imports');
});

test('Version 68: Teller > Water Bill Collection: the water cashier\'s pages moved from the Water Billing menu, their rights unchanged; the update script 2027_06_06', function () {
    Auth::actAs($GLOBALS['adminId']);
    Access::reset();
    $keys = ['collection_management', 'water_bills_collection', 'other_payments_collection', 'other_payments', 'payment_history', 'disconnection_management',
        'collection_receipt', 'collection_corrections', 'customer_ledger'];
    foreach ($keys as $k) {
        $d = Access::pageDef('water.' . $k);
        eq([$d['module'], $d['group'], $d['file']], ['teller', 'Water Bill Collection', 'water/page.php'], WaterPages::PAGES[$k][0] . ': Teller > Water Bill Collection, its file the same');
    }
    eq([WaterPages::moduleOf('payment_history'), WaterPages::moduleOf('bill_codes'), WaterPages::moduleOf('reports_management'), WaterPages::moduleOf('no_such_page')], ['teller', 'water', 'water', 'water'],
        'the other water pages stay in Water Billing');
    $reg = require APP_ROOT . '/app/registry.php';
    $order = array_keys($reg['pages']);
    $at = array_search('teller.receipts', $order, true);
    eq(array_slice($order, $at + 1, 9), array_map(fn($k) => 'water.' . $k, $keys), 'after Official Receipt List (a new installation)');
    eq($order[$at + 10], 'rpt.teller_journal', '...before the teller\'s reports');
    // the menu: Teller with Transactions, Water Bill Collection and Reports; Water Billing without the collection pages
    $menu = build_menu();
    eq(array_keys($menu['teller']['groups']), ['Transactions', 'Water Bill Collection', 'Reports'], 'the Teller menu: Transactions, Water Bill Collection, Reports');
    eq(array_column($menu['teller']['groups']['Water Bill Collection'], 'name'), ['Collection Management', 'Collections (Cashier)', 'Payment History', 'Disconnection Management'],
        'Water Bill Collection: Collection Management, Collections (Cashier), Payment History, Disconnection Management');
    $waterKeys = [];
    foreach ($menu['water']['groups'] as $items) {
        $waterKeys = array_merge($waterKeys, array_column($items, 'key'));
    }
    check(!isset($menu['water']['groups']['Collection']) && !array_intersect($waterKeys, array_map(fn($k) => 'water.' . $k, $keys)), 'the Water Billing menu no longer has them');
    check(in_array('water.bill_balance_upload', $waterKeys, true) && in_array('water.member_list', $waterKeys, true), '...and keeps its other pages');
    // a water cashier who has only the collection pages: the Teller menu with Water Bill Collection alone
    $role = (int)(DB::value("SELECT id FROM roles WHERE name = 'V68 Water Cashier'") ?: DB::insert('roles', ['name' => 'V68 Water Cashier', 'description' => 'Collects water bills']));
    foreach (['water.water_bills_collection' => 1, 'water.payment_history' => 0] as $pk => $create) {
        DB::run('INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
                 SELECT :r, id, 1, :c, 0, 0, 1, 0 FROM pages WHERE page_key = :k', ['r' => $role, 'c' => $create, 'k' => $pk]);
    }
    $uid = (int)(DB::value("SELECT id FROM users WHERE username = 'v68cashier'") ?: DB::insert('users', ['username' => 'v68cashier', 'password_hash' => password_hash('Demo@12345', PASSWORD_DEFAULT),
        'full_name' => 'Water Cashier', 'email' => 'v68cashier@samplecoop.test', 'status' => 'active', 'must_change_password' => 0, 'password_changed_at' => date('Y-m-d H:i:s')]));
    DB::run('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:u, :r)', ['u' => $uid, 'r' => $role]);
    Auth::actAs($uid);
    Access::reset();
    $m = build_menu();
    eq([array_keys($m), array_keys($m['teller']['groups'] ?? []), array_column($m['teller']['groups']['Water Bill Collection'] ?? [], 'key')],
        [['teller'], ['Water Bill Collection'], ['water.water_bills_collection', 'water.payment_history']], 'a water cashier: Teller > Water Bill Collection, with the two pages given');
    check(Access::can('water.water_bills_collection', 'create') && !Access::can('water.payment_history', 'create') && !Access::page('water.bill_codes'), '...and the same rights as before');
    Auth::actAs($GLOBALS['adminId']);
    Access::reset();
    // Page Access Configuration lists them under Teller, after Official Receipt List
    $rows = DB::all("SELECT p.page_key, p.menu_group, m.code FROM pages p JOIN modules m ON m.id = p.module_id WHERE m.code = 'teller' ORDER BY p.sort_order, p.id");
    $tk = array_column($rows, 'page_key');
    $ri = array_search('teller.receipts', $tk, true);
    eq(array_slice($tk, $ri + 1, 9), array_map(fn($k) => 'water.' . $k, $keys), 'the pages table: under Teller, after Official Receipt List');
    eq(array_unique(array_column(array_slice($rows, $ri + 1, 9), 'menu_group')), ['Water Bill Collection'], '...in the group Water Bill Collection');
    // the update script on a database of version 67: the pages where they were, then moved; the rights unchanged
    $rights = fn() => DB::all("SELECT r.role_id, p.page_key, r.allowed, r.can_create, r.can_edit, r.can_delete, r.can_print, r.can_approve FROM role_page_access r JOIN pages p ON p.id = r.page_id
                                WHERE p.page_key LIKE 'water.%' ORDER BY r.role_id, p.page_key");
    $before = $rights();
    $water = (int)DB::value("SELECT id FROM modules WHERE code = 'water'");
    $base = (int)DB::value("SELECT MAX(sort_order) FROM pages") + 100;
    foreach ($keys as $i => $k) {
        DB::run("UPDATE pages SET module_id = :m, menu_group = 'Collection', sort_order = :s WHERE page_key = :k", ['m' => $water, 's' => $base + $i, 'k' => 'water.' . $k]);
    }
    Schema::flush();
    unset($_SESSION['schema_ok_2027_06_06:' . DB::databaseName()]);
    check(in_array('database/migrations/2027_06_06_water_bill_collection_teller.sql', Schema::pending(), true), 'a database of version 67: the update asked for');
    $audits = fn() => (int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE reason LIKE 'Migration 2027_06_06%'");
    $n = $audits();
    $receipts = (int)DB::value("SELECT sort_order FROM pages WHERE page_key = 'teller.receipts'");
    $journal = (int)DB::value("SELECT sort_order FROM pages WHERE page_key = 'rpt.teller_journal'");
    run_sql_file(DB::pdo(), APP_ROOT . '/database/migrations/2027_06_06_water_bill_collection_teller.sql');
    $after = DB::all("SELECT p.page_key, p.menu_group, p.sort_order, m.code FROM pages p JOIN modules m ON m.id = p.module_id WHERE p.page_key IN ('" . implode("','", array_map(fn($k) => 'water.' . $k, $keys)) . "') ORDER BY p.sort_order");
    eq([array_column($after, 'page_key'), array_unique(array_column($after, 'code')), array_unique(array_column($after, 'menu_group'))],
        [array_map(fn($k) => 'water.' . $k, $keys), ['teller'], ['Water Bill Collection']], 'run: the nine pages under Teller > Water Bill Collection, in the menu\'s order');
    eq([(int)$after[0]['sort_order'], (int)$after[8]['sort_order'], (int)DB::value("SELECT sort_order FROM pages WHERE page_key = 'rpt.teller_journal'")], [$receipts + 1, $receipts + 9, $journal + 10],
        '...right after Official Receipt List, the pages after it moved down to make room');
    eq([$audits(), $rights()], [$n + 1, $before], '...in the audit trail once; every role\'s rights as they were');
    $sorts = DB::pairs('SELECT page_key, sort_order FROM pages');
    run_sql_file(DB::pdo(), APP_ROOT . '/database/migrations/2027_06_06_water_bill_collection_teller.sql');
    eq([DB::pairs('SELECT page_key, sort_order FROM pages'), $audits()], [$sorts, $n + 1], 'run again: nothing moves, nothing more in the audit trail');
    Schema::flush();
    check(!in_array('database/migrations/2027_06_06_water_bill_collection_teller.sql', Schema::pending(), true), 'nothing pending');
    // the messages that name the page
    check(str_contains(file_get_contents(APP_ROOT . '/app/WaterPosting.php'), 'Teller > Water Bill Collection > Collections (Cashier)')
        && str_contains(file_get_contents(APP_ROOT . '/app/CoopLedger.php'), 'Teller > Water Bill Collection > Payment History (Collection Corrections)'), 'the program\'s messages name Teller > Water Bill Collection');
});
