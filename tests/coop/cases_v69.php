<?php
declare(strict_types=1);

/**
 * Version 69: the requests of ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v30.xlsx:
 *  - Report Center, Memorized Reports and Saved Report Layouts moved from the Home menu to the Financial menu
 *    (Financial > Reporting, its first section), with the migration 2027_06_13;
 *  - an imported loan's amortization schedule and ledger (View Amortization, View Ledger) on Imported Records;
 *  - Imported Records printed (a print preview that saves a PDF) and exported to Excel: the records the filters find,
 *    for savings, loans, time deposits and water bills;
 *  - Import Fixed Assets on the Fixed Asset Register: the file read for review, every row corrected or removed, then
 *    uploaded (every asset or none).
 * The pages are also run over HTTP (tests/water/e2e_http.php, section v69: the menus, the windows of the loan, the
 * printout, the PDF and the Excel file, the import of fixed assets) and in the browser.
 */

/** The rows of a CSV text as the review reads them (CsvReview with the columns and the other names of Import Fixed Assets) */
function v69Read(string $csv): array
{
    return CsvReview::readText($csv, AssetImport::cols(), AssetImport::aliases());
}

/** The row of the review whose description is $d */
function v69Row(array $rows, string $d): array
{
    foreach ($rows as $r) {
        if (($r['description'] ?? '') === $d) {
            return $r;
        }
    }
    return [];
}

/** A key of a record that names it on the list and on the printout, in the order of the list */
function v69Key(string $kind, array $r, bool $sheet): string
{
    return match ($kind) {
        'savings' => $sheet ? $r['account_no'] . '|' . $r['amount'] : $r['account_no'] . '|' . Dec::fix($r['amount']),
        'loans' => (string)$r['loan_no'],
        'td' => $sheet ? (string)$r['certificate'] : (string)$r['certificate_no'],
        default => $sheet ? $r['bill_no'] . '|' . $r['upload'] : $r['bill_no'] . '|' . $r['upload_no'] . ', line ' . (int)$r['line_no'],
    };
}

test('Version 69: Report Center, Memorized Reports and Saved Report Layouts on the Financial menu (Reporting), their rights unchanged; the update script 2027_06_13', function () {
    Auth::actAs($GLOBALS['adminId']);
    Access::reset();
    $keys = ['home.reports' => 'Report Center', 'home.memorized' => 'Memorized Reports', 'home.report_layouts' => 'Saved Report Layouts'];
    $files = ['home.reports' => 'reports/center.php', 'home.memorized' => 'reports/memorized.php', 'home.report_layouts' => 'reports/layouts.php'];
    foreach ($keys as $k => $name) {
        $d = Access::pageDef($k);
        eq([$d['module'], $d['group'], $d['name'], $d['file'], $d['menu']], ['coa', 'Reporting', $name, $files[$k], 1], $name . ': Financial > Reporting, its key and file the same');
    }
    $reg = require APP_ROOT . '/app/registry.php';
    $order = array_keys($reg['pages']);
    $at = array_search('coa.accounts', $order, true);
    eq(array_slice($order, $at - 3, 3), array_keys($keys), 'before Chart of Accounts (a new installation)');
    // the menu: Financial opens with Reporting; Home keeps the Home Dashboard and Find
    $menu = build_menu();
    eq(array_keys($menu['coa']['groups']), ['Reporting', 'Lists', 'Setup', 'Transactions', 'Reports'], 'the Financial menu: Reporting first, then Lists, Setup, Transactions and Reports');
    eq(array_column($menu['coa']['groups']['Reporting'], 'name'), array_values($keys), 'Reporting: Report Center, Memorized Reports, Saved Report Layouts');
    $home = [];
    foreach ($menu['home']['groups'] as $items) {
        $home = array_merge($home, array_column($items, 'name'));
    }
    eq($home, ['Home Dashboard', 'Find'], 'the Home menu: the Home Dashboard and Find');
    check(Access::page('home.reports') && Access::page('home.memorized') && Access::page('home.report_layouts'), 'the pages open as before (their keys unchanged)');
    // a user who has only the Report Center and Memorized Reports: Financial > Reporting with the two
    $role = (int)(DB::value("SELECT id FROM roles WHERE name = 'V69 Report Reader'") ?: DB::insert('roles', ['name' => 'V69 Report Reader', 'description' => 'Reads the reports']));
    foreach (['home.reports', 'home.memorized', 'home.dashboard'] as $pk) {
        DB::run('INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve)
                 SELECT :r, id, 1, 0, 0, 0, 1, 0 FROM pages WHERE page_key = :k', ['r' => $role, 'k' => $pk]);
    }
    $uid = (int)(DB::value("SELECT id FROM users WHERE username = 'v69reader'") ?: DB::insert('users', ['username' => 'v69reader', 'password_hash' => password_hash('Demo@12345', PASSWORD_DEFAULT),
        'full_name' => 'Report Reader', 'email' => 'v69reader@samplecoop.test', 'status' => 'active', 'must_change_password' => 0, 'password_changed_at' => date('Y-m-d H:i:s')]));
    DB::run('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:u, :r)', ['u' => $uid, 'r' => $role]);
    Auth::actAs($uid);
    Access::reset();
    $m = build_menu();
    eq([array_keys($m), array_keys($m['coa']['groups'] ?? []), array_column($m['coa']['groups']['Reporting'] ?? [], 'key'), array_column($m['home']['groups']['Home'] ?? [], 'key')],
        [['home', 'coa'], ['Reporting'], ['home.reports', 'home.memorized'], ['home.dashboard']], 'a report reader: Home Dashboard on Home, Financial > Reporting with the two pages given');
    check(Access::page('home.reports') && Access::can('home.reports', 'print') && !Access::page('home.report_layouts'), '...and the same rights as before');
    Auth::actAs($GLOBALS['adminId']);
    Access::reset();
    // Page Access Configuration lists them under Financial, first
    $rows = DB::all("SELECT p.page_key, p.menu_group FROM pages p JOIN modules m ON m.id = p.module_id WHERE m.code = 'coa' ORDER BY p.sort_order, p.id");
    eq(array_slice(array_column($rows, 'page_key'), 0, 4), array_merge(array_keys($keys), ['coa.accounts']), 'the pages table: first under Financial, before Chart of Accounts');
    eq(array_unique(array_column(array_slice($rows, 0, 3), 'menu_group')), ['Reporting'], '...in the group Reporting');
    eq((int)DB::value("SELECT COUNT(*) FROM pages p JOIN modules m ON m.id = p.module_id WHERE m.code = 'home' AND p.page_key IN ('home.reports', 'home.memorized', 'home.report_layouts')"), 0,
        '...no longer under Home');
    // the update script on a database of version 68: the pages under Home, then moved; the rights unchanged
    $rights = fn() => DB::all("SELECT r.role_id, p.page_key, r.allowed, r.can_create, r.can_edit, r.can_delete, r.can_print, r.can_approve FROM role_page_access r JOIN pages p ON p.id = r.page_id
                                ORDER BY r.role_id, p.page_key");
    $before = $rights();
    $homeId = (int)DB::value("SELECT id FROM modules WHERE code = 'home'");
    foreach (array_keys($keys) as $i => $k) {
        DB::run("UPDATE pages SET module_id = :m, menu_group = 'Home', sort_order = :s WHERE page_key = :k", ['m' => $homeId, 's' => 20 + 10 * $i, 'k' => $k]);
    }
    Schema::flush();
    check(in_array('database/migrations/2027_06_13_report_tools_financial.sql', Schema::pending(), true), 'a database of version 68: the update asked for');
    $audits = fn() => (int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE reason LIKE 'Migration 2027_06_13%'");
    $n = $audits();
    $first = (int)DB::value("SELECT sort_order FROM pages WHERE page_key = 'coa.accounts'");
    run_sql_file(DB::pdo(), APP_ROOT . '/database/migrations/2027_06_13_report_tools_financial.sql');
    $after = DB::all("SELECT p.page_key, p.menu_group, p.sort_order, m.code FROM pages p JOIN modules m ON m.id = p.module_id WHERE p.page_key IN ('home.reports', 'home.memorized', 'home.report_layouts') ORDER BY p.sort_order");
    eq([array_column($after, 'page_key'), array_unique(array_column($after, 'code')), array_unique(array_column($after, 'menu_group')), array_map('intval', array_column($after, 'sort_order'))],
        [array_keys($keys), ['coa'], ['Reporting'], [$first - 3, $first - 2, $first - 1]], 'run: the three under Financial > Reporting, just before Chart of Accounts, in the menu\'s order');
    eq([$audits(), $rights()], [$n + 1, $before], '...in the audit trail once; every role\'s rights as they were');
    $sorts = DB::pairs('SELECT page_key, CONCAT(module_id, \'/\', menu_group, \'/\', sort_order) FROM pages');
    run_sql_file(DB::pdo(), APP_ROOT . '/database/migrations/2027_06_13_report_tools_financial.sql');
    eq([DB::pairs('SELECT page_key, CONCAT(module_id, \'/\', menu_group, \'/\', sort_order) FROM pages'), $audits()], [$sorts, $n + 1], 'run again: nothing moves, nothing more in the audit trail');
    Schema::flush();
    check(!in_array('database/migrations/2027_06_13_report_tools_financial.sql', Schema::pending(), true), 'nothing pending');
});

test('Version 69: Imported Records printed and exported to Excel: every record the filters find (all the pages), in the order of the list, with its totals', function () {
    $f = v68Fixture();
    Auth::actAs($GLOBALS['adminId']);
    eq(ImportedRecords::EXPORT_MAX, 20000, 'a printout or an export holds up to 20,000 records');
    eq([ImportedRecords::total('nothing', []), ImportedRecords::allRows('nothing', [])], [0, []], 'an unknown kind: nothing');
    $titles = [];
    foreach (array_keys(ImportedRecords::KINDS) as $kind) {
        $sets = [[], ['src' => 'ci'], ['status' => 'deleted'], ['q' => 'a']];
        foreach (ImportedRecords::productOptions($kind, ImportedRecords::filters($kind, [])) as $v => $_) {
            $sets[] = ['product' => (string)$v];
            $sets[] = ['product' => (string)$v, 'src' => 'ci'];
        }
        foreach ($sets as $set) {
            $list = v68All($kind, $set);
            $s = ImportedRecords::sheet($kind, $set);
            $what = $kind . ' ' . json_encode($set);
            eq([$s['count'], ImportedRecords::total($kind, ImportedRecords::filters($kind, $set))], [count($list), count($list)], $what . ': as many records as the list');
            eq(array_map(fn($r) => v69Key($kind, $r, true), $s['rows']), array_map(fn($r) => v69Key($kind, $r, false), $list), $what . ': the same records, in the order of the list');
            if (!$s['rows']) {
                check($s['totals'] === null, $what . ': no total line when nothing is found');
                continue;
            }
            foreach ($s['cols'] as $k => $c) {
                if ($c['type'] === 'money') {
                    eq($s['totals'][$k], Dec::fix(Dec::sum(array_column($s['rows'], $k))), $what . ': the total of ' . $c['label']);
                }
            }
            check(str_starts_with((string)$s['totals'][array_key_first($s['cols'])], 'Total, ' . number_format(count($list)) . ' '), $what . ': the total line says how many');
            // each record's correction: as the list says it
            eq(array_column($s['rows'], 'state'), array_map(fn($r) => $r['lock'] === null ? 'Can be corrected' : rtrim((string)$r['lock'], '.'), $list), $what . ': the correction of each record');
        }
        $titles[$kind] = ImportedRecords::sheet($kind, [])['title'];
    }
    eq($titles, ['savings' => 'Imported Savings', 'loans' => 'Imported Loans', 'td' => 'Imported Time Deposits', 'water' => 'Imported Water Bills'], 'the titles');
    // the columns: what the list shows; the file of the import in the Excel file only
    $s = ImportedRecords::sheet('loans', ['src' => 'ci']);
    eq(array_column($s['cols'], 'label'), ['Member no.', 'Member', 'Loan no.', 'Loan product', 'Imported', 'Import', 'File', 'Principal balance', 'Interest balance', 'Penalties', 'Terms', 'Maturity', 'Correction'],
        'the loans: member, loan, product, import, balances, terms, maturity, correction');
    eq(array_keys(array_filter($s['cols'], fn($c) => !$c['print'])), ['file'], '...the file of the import in the Excel file only');
    $mine = array_values(array_filter($s['rows'], fn($r) => str_starts_with($r['loan_no'], 'V68-LN-')));
    eq(array_column($mine, 'loan_no'), ['V68-LN-1', 'V68-LN-2'], 'the tab Consolidated Import: its two loans');
    check(str_starts_with($mine[0]['import'], 'Consolidated Import CI-') && $mine[0]['state'] === 'Can be corrected' && $mine[0]['term'] === '12 months, Monthly, 18 %',
        '...each with its import (batch no.), its terms and its correction');
    $l = ImportedRecords::loan((int)DB::value("SELECT id FROM loan_accounts WHERE loan_no = 'V68-LN-1'"));
    eq([$mine[0]['principal'], $mine[0]['interest'], $mine[0]['maturity'], $mine[0]['member_no']], [Dec::fix($l['principal_balance']), Dec::fix($l['interest_balance']), $l['due_date'], 'V68-001'],
        '...its balances and maturity as on file');
    // the filters in words, for the heading of the printout
    $pid = (string)$l['product_id'];
    eq(ImportedRecords::showing('loans', ['src' => 'ci', 'product' => $pid, 'q' => 'Villacorta', 'status' => '']),
        'Import: Consolidated Import; Loan product: ' . ImportedRecords::productText('loans', $pid) . '; Find: Villacorta; Show: On file', 'the heading: the import, the product, the words found, on file');
    eq(ImportedRecords::showing('water', ['status' => 'deleted', 'product' => ImportedRecords::NO_BILL_CODE]), 'Import: All imports; Bill code: No bill code (fixed share capital); Show: Deleted',
        '...all imports, the bills without a bill code, deleted');
    eq(ImportedRecords::productText('savings', ''), 'All savings products', '...no product chosen');
    // the water bills of the Consolidated Import: the bill code with its name
    $w = ImportedRecords::sheet('water', ['src' => 'ci']);
    $codes = array_column(array_filter($w['rows'], fn($r) => $r['code'] !== ''), 'bill_name', 'code');
    check(isset($codes[$f['fee']], $codes[$f['pipe']]) && $codes[$f['fee']] !== '', 'the water bills: each with its bill code and its name');
    eq(array_column($w['cols'], 'label'), ['Account no.', 'Member / customer', 'Bill code', 'Bill name', 'Type', 'Bill no.', 'Bill date', 'Upload', 'Import', 'File', 'Amount', 'Correction'], '...the columns of the water bills');
    eq(array_column(ImportedRecords::sheet('td', [])['cols'], 'label'), ['Member no.', 'Member', 'Certificate no.', 'Account no.', 'Time deposit product', 'Imported', 'Import', 'File', 'Principal', 'Accrued interest', 'Term', 'Maturity', 'Correction'],
        '...of the time deposits');
    eq(array_column(ImportedRecords::sheet('savings', [])['cols'], 'label'), ['Member no.', 'Member', 'Account no.', 'Savings product', 'Imported', 'Import', 'File', 'Imported balance', 'Balance now', 'Correction'],
        '...of the savings');
});

test('Version 69: an imported loan\'s amortization schedule and loan ledger (View Amortization, View Ledger), as the Loan Accounts Center shows them', function () {
    require_once APP_ROOT . '/modules/coop/_loan_ledgers.php';
    v68Fixture();
    Auth::actAs($GLOBALS['adminId']);
    $loan = Loans::loan((int)DB::value("SELECT id FROM loan_accounts WHERE loan_no = 'V68-LN-1'"));
    eq($loan['release_mode'], 'opening', 'a loan of the Consolidated Import');
    ob_start();
    la_schedule($loan, false);
    $html = (string)ob_get_clean();
    $sched = Loans::scheduleRows((int)$loan['id']);
    check(str_contains($html, 'V68-LN-1') && substr_count($html, '<tr class="') === count($sched), 'View Amortization: the loan and each of its ' . count($sched) . ' amortizations');
    check(str_contains($html, h(fdate($sched[0]['due_date']))) && str_contains($html, cm($sched[0]['principal'])), '...with their due dates and amounts');
    ob_start();
    la_ledger($loan, false, false);
    $pb = (string)ob_get_clean();
    ob_start();
    la_ledger($loan, true, false);
    $all = (string)ob_get_clean();
    check(str_contains($pb, 'Passbook View') && str_contains($all, 'View All') && str_contains($pb, cm($loan['principal_balance'])), 'View Ledger: the passbook view and every entry, with the balances');
    ob_start();
    la_schedule($loan, true);
    check(str_contains((string)ob_get_clean(), 'Amortization Schedule'), '...printed with its heading');
});

test('Version 69: Import Fixed Assets: the file read for review, every row checked as the New asset page would (the category\'s life and method when blank), the problems in red with the cells they name', function () {
    Auth::actAs($GLOBALS['adminId']);
    $cols = AssetImport::cols();
    eq(array_keys(array_filter($cols, fn($c) => !empty($c['req']))), ['description', 'category', 'acquisition_date', 'cost'], 'needed: the description, the category, the date acquired and the cost');
    eq(array_keys(array_filter($cols, fn($c) => empty($c['more']))),
        ['asset_no', 'description', 'category', 'location', 'acquisition_date', 'cost', 'salvage_value', 'useful_life_years', 'method', 'opening_accum_dep', 'opening_through'], 'the grid: the asset and its depreciation');
    check(isset($cols['serial_no']['more'], $cols['vendor']['more'], $cols['total_units']['more'], $cols['notes']['more']), '...the other details under Details');
    eq([AssetImport::methodOf('SL'), AssetImport::methodOf('Double declining balance'), AssetImport::methodOf("Sum-of-the-years'-digits"), AssetImport::methodOf('units of production'),
        AssetImport::methodOf('straight_line'), AssetImport::methodOf('weekly')], ['straight_line', 'declining_balance', 'syd', 'units_of_production', 'straight_line', null], 'the methods as they are usually written');
    // the headings of another register (and of the Fixed Asset Register Report) are read
    $rows = v69Read("Asset No,Asset Name,Asset Category,Location,Date Acquired,Acquisition Cost,Residual Value,Useful Life,Depreciation Method,Accum. Dep.,Depreciated Through,Serial Number,Supplier,Remarks,Net book value\n"
        . "V69-A1,Water tank 10 m3,Buildings,Pump Station 9,2019-06-01,\"2,400,000.00\",0,25,Straight line,\"672,000.00\",2025-12-31,TNK-1,,From the old register,1728000\n");
    eq([$rows[0]['asset_no'], $rows[0]['description'], $rows[0]['category'], $rows[0]['acquisition_date'], $rows[0]['cost'], $rows[0]['salvage_value'], $rows[0]['useful_life_years'], $rows[0]['method'],
        $rows[0]['opening_accum_dep'], $rows[0]['opening_through'], $rows[0]['serial_no'], $rows[0]['notes'], $rows[0]['net_book_value'] ?? null],
        ['V69-A1', 'Water tank 10 m3', 'Buildings', '2019-06-01', '2,400,000.00', '0', '25', 'Straight line', '672,000.00', '2025-12-31', 'TNK-1', 'From the old register', '1728000'],
        'the other names of the columns read (a column of its own, Net book value, kept aside)');
    $existing = (string)(DB::value('SELECT asset_no FROM fixed_assets ORDER BY id LIMIT 1') ?: '');
    if ($existing === '') {
        $catId = (int)DB::value("SELECT id FROM asset_categories WHERE name = 'Furniture and Fixtures'");
        DB::insert('fixed_assets', ['asset_no' => 'V69-ONFILE', 'description' => 'On file', 'category_id' => $catId, 'acquisition_date' => '2025-01-01', 'cost' => '1000', 'useful_life_years' => 5, 'method' => 'straight_line']);
        $existing = 'V69-ONFILE';
    }
    $vendor = (string)DB::value('SELECT name FROM vendors ORDER BY id LIMIT 1');
    $future = Coop::addDays(today(), 3);
    $csv = "asset_no,description,category,location,acquisition_date,cost,salvage_value,useful_life_years,method,opening_accum_dep,opening_through,vendor,total_units,unit_label\n"
        . ",Pump house,buildings,Pump Station 9,2019-06-01,2400000,0,25,Straight-line,672000,2025-12-31,$vendor,,\n"   // 2 good: the category written in small letters
        . ",Service pickup,Transportation Equipment,,03/15/2023,1150000,115000,,,500000,,,,\n"                        // 3 good: life and method of the category, the date of the file
        . ",Office desks,Furniture and Fixtures,,15-Feb-2024,85000,,,,,,,,\n"                                         // 4 good: no depreciation before
        . ",Bottling line,Production Machinery (usage-based),,2022-01-05,900000,50000,8,Units of production,120000,2025-12-31,,,\n"   // 5 units of production without its output
        . ",Laptop set,Computer Gear,,2025-07-01,150000,0,3,SYD,,,,,\n"                                              // 6 the category is not one
        . "$existing,Number taken,Buildings,,2024-01-01,1000,,10,,,,,,\n"                                              // 7 the number is on the register
        . "V69-DUP,First,Buildings,,2024-01-01,1000,,10,,,,,,\n"                                                       // 8 the same number twice
        . "V69-DUP,Second,Buildings,,2024-01-01,1000,,10,,,,,,\n"                                                      // 9
        . ",,Buildings,,not a date,0,,0,weekly,,,,,\n"                                                                  // 10 four problems
        . ",Future,Buildings,,$future,5000,6000,5,,,,,,\n"                                                             // 11 after today; salvage more than the cost
        . ",Too much,Buildings,,2020-01-01,10000,1000,5,,9500,2025-12-31,,,\n"                                         // 12 accumulated more than cost less salvage
        . ",Through only,Buildings,,2020-01-01,10000,0,5,,,2025-12-31,,,\n"                                            // 13 depreciated through without depreciation
        . ",Before acquired,Buildings,,2024-06-15,10000,0,5,,1000,2024-03-31,,,\n"                                     // 14 through before the month acquired
        . ",Unknown vendor,Buildings,,2024-01-01,10000,0,5,,,,No Such Supplier Inc.,,\n"                               // 15
        . ",Fully depreciated,Furniture and Fixtures,,2010-01-01,50000,5000,10,,45000,2019-12-31,,,\n"                 // 16 good: fully depreciated
        . ",Life over,Furniture and Fixtures,,2010-01-01,50000,0,10,,30000,2019-12-31,,,\n";                           // 17 good, with a warning: the life is over
    $rows = v69Read($csv);
    [$out, $sum, $general] = AssetImport::check($rows, ['entry' => 'opening', 'through' => '2026-11-30']);
    eq($general, [], 'no general problem');
    $by = [];
    foreach ($out as $r) {
        $by[(int)$r['_line']] = $r;
    }
    eq(array_keys(array_filter($by, fn($r) => !$r['_errors'])), [2, 3, 4, 16, 17], 'the good rows');
    eq([$by[2]['category'], $by[2]['acquisition_date'], $by[2]['cost'], $by[2]['method'], $by[2]['vendor']], ['Buildings', '2019-06-01', '2,400,000.00', 'Straight-line', $vendor],
        'the cells written as the program reads them (the category as named on its list, the amount, the method)');
    check(str_contains($by[2]['_info'], '1,728,000.00') && str_contains($by[2]['_info'], 'Jan 2026') && str_contains($by[2]['_info'], '8,000.00'),
        'the net book value and what Run Depreciation charges next: 8,000.00 in Jan 2026 (2,400,000 over 25 years)');
    check(in_array('New location: Pump Station 9 is added to Asset Locations.', $by[2]['_notes'], true), '...a new location: added to the list');
    eq([$by[3]['useful_life_years'], $by[3]['method'], $by[3]['opening_through'], $by[3]['acquisition_date']], ['5', 'Declining balance', '2026-11-30', '2023-03-15'],
        'blank life and method: the category\'s; blank depreciated through: the date chosen for the file');
    check(in_array("Life: 5 years, the category's.", $by[3]['_notes'], true) && in_array("Method: Declining balance, the category's.", $by[3]['_notes'], true)
        && in_array('Depreciated through 11/30/2026, the date chosen for the file.', $by[3]['_notes'], true), '...each said under the row');
    check(str_contains(implode(' ', $by[4]['_notes']), 'No accumulated depreciation: Run Depreciation charges it from the month acquired, Feb 2024'), 'no depreciation before: said that it is charged from the month acquired');
    check(str_contains($by[16]['_info'], 'Fully depreciated'), 'a fully depreciated asset: said so');
    check(str_contains(implode(' ', $by[17]['_notes']), 'Its useful life ended before Jan 2020, but 20,000.00 of it is not depreciated'), 'a life over with depreciation left: a warning');
    $named = fn(int $line) => array_values(array_unique(array_merge(...array_values($by[$line]['_cells'] ?: [[]]))));
    eq([$by[5]['_errors'], $named(5)], [['Units of production: enter the estimated total output (what it will produce in its life) under Details.'], ['total_units']], 'units of production: its output needed');
    check(str_contains($by[6]['_errors'][0], '"Computer Gear" is not an asset category') && $named(6) === ['category'], 'a category that is not one');
    check(str_contains($by[7]['_errors'][0], 'is already on the register') && $named(7) === ['asset_no'], 'a number already on the register');
    eq([$by[8]['_errors'], $by[9]['_errors']], [['The asset no. V69-DUP is on 2 lines (8, 9): correct or remove all but one.'], ['The asset no. V69-DUP is on 2 lines (8, 9): correct or remove all but one.']], 'the same number twice in the file');
    eq($named(10), ['description', 'acquisition_date', 'cost', 'useful_life_years', 'method'], 'a row with every problem: the description, the date, the cost, the life and the method named');
    eq(count($by[10]['_errors']), 5, '...each with its message');
    check(str_contains($by[11]['_errors'][0], 'is after today') && str_contains($by[11]['_errors'][1], 'The salvage value is more than the cost'), 'a date after today; a salvage value more than the cost');
    check(str_contains($by[12]['_errors'][0], 'is more than the cost less the salvage value (9,000.00)'), 'accumulated depreciation more than the cost less the salvage value');
    eq($named(13), ['opening_through', 'opening_accum_dep'], 'depreciated through without accumulated depreciation');
    check(str_contains($by[14]['_errors'][0], 'is before the month it was acquired'), 'depreciated through before the month acquired');
    check(str_contains($by[15]['_errors'][0], 'No vendor is named No Such Supplier Inc.') && $named(15) === ['vendor'], 'a vendor not on the Vendor list');
    eq($sum['bad'], 11, 'eleven rows in red');
    // accumulated depreciation without a date, and no date for the file
    [$o2] = AssetImport::check(v69Read("description,category,acquisition_date,cost,opening_accum_dep\nA,Buildings,2020-01-01,1000,100\n"), ['entry' => 'opening', 'through' => '']);
    eq($o2[0]['_errors'], ['Enter the month the accumulated depreciation runs through (Depreciated through), or choose the date for the file above.'], 'accumulated depreciation needs the month it runs through');
    // a closed period: an opening balance cannot be dated in it (unless the user may record there)
    Settings::set('closing_date', '2024-12-31');
    asUser('book');
    [$o3] = AssetImport::check(v69Read("description,category,acquisition_date,cost\nOld,Buildings,2020-01-01,1000\n"), ['entry' => 'opening', 'through' => '']);
    [$o4] = AssetImport::check(v69Read("description,category,acquisition_date,cost\nOld,Buildings,2020-01-01,1000\n"), ['entry' => 'none', 'through' => '']);
    Auth::actAs($GLOBALS['adminId']);
    [$o5] = AssetImport::check(v69Read("description,category,acquisition_date,cost\nOld,Buildings,2020-01-01,1000\n"), ['entry' => 'opening', 'through' => '']);
    Settings::set('closing_date', '');
    check(str_contains($o3[0]['_errors'][0] ?? '', 'in a closed period (the books are closed through 12/31/2024)') && !$o4[0]['_errors'] && !$o5[0]['_errors'],
        'acquired in a closed period: refused for an opening balance; already in the general ledger, or a user who may, it is taken');
    // no category at all
    check(AssetImport::check([], ['entry' => 'opening'])[2] === [], 'no row, no general problem');
});

test('Version 69: Import Fixed Assets uploaded: every asset added to the register as the New asset page adds it, its opening balance posted (or none), every asset or none; Run Depreciation goes on after it', function () {
    Auth::actAs($GLOBALS['adminId']);
    $glBefore = DB::value('SELECT COUNT(*) FROM transactions');
    $assetsBefore = (int)DB::value('SELECT COUNT(*) FROM fixed_assets');
    $seq = DB::row("SELECT prefix, next_no FROM sequences WHERE seq_key = 'asset'");
    $hi = $seq['prefix'] . str_pad((string)((int)$seq['next_no'] + 40), 5, '0', STR_PAD_LEFT);
    $csv = "asset_no,description,category,location,acquisition_date,cost,salvage_value,useful_life_years,method,opening_accum_dep,opening_through,serial_no,notes\n"
        . ",V69 Pump house,Buildings,V69 Pump Station,2019-06-01,2400000,0,25,Straight-line,672000,2025-12-31,PH-1,From the old register\n"
        . "$hi,V69 Service pickup,Transportation Equipment,V69 Pump Station,2023-03-15,1150000,115000,5,Declining balance,500000,2025-12-31,ABC-123,\n"
        . ",V69 Old chairs,Furniture and Fixtures,,2010-01-01,50000,5000,10,,45000,2019-12-31,,\n"
        . ",V69 Bad row,No Such Category,,2020-01-01,1000,,5,,,,,\n";
    $rows = v69Read($csv);
    // a row in red: nothing is saved
    refuses(fn() => AssetImport::post($rows, ['entry' => 'opening', 'through' => ''], 'v69 assets.csv', 'fa.register'), '1 row(s) have a problem', 'a row in red: refused');
    eq([(int)DB::value('SELECT COUNT(*) FROM fixed_assets'), DB::value('SELECT COUNT(*) FROM transactions')], [$assetsBefore, $glBefore], '...nothing saved');
    // the row removed on the review: uploaded
    array_pop($rows);
    $logBefore = (int)DB::value("SELECT COUNT(*) FROM import_batches WHERE import_type = 'fixed_assets'");
    $res = AssetImport::post($rows, ['entry' => 'opening', 'through' => ''], 'v69 assets.csv', 'fa.register');
    eq([$res['count'], $res['entries'], $res['cost'], $res['accumulated'], $res['locations']], [3, 3, '3600000.00', '1217000.00', ['V69 Pump Station']], 'three assets, three opening balances, the new location added once');
    $next = $seq['prefix'] . str_pad((string)$seq['next_no'], 5, '0', STR_PAD_LEFT);
    eq($res['nos'][1], $hi, 'a number of the file kept');
    eq($res['nos'][0], $next, 'a blank number: the next of the register');
    eq((int)DB::value("SELECT next_no FROM sequences WHERE seq_key = 'asset'"), (int)$seq['next_no'] + 41, 'the next number goes past the number of the file');
    $a = DB::row("SELECT fa.*, l.name AS loc FROM fixed_assets fa LEFT JOIN asset_locations l ON l.id = fa.location_id WHERE fa.asset_no = :n", ['n' => $res['nos'][0]]);
    $cat = DB::row("SELECT * FROM asset_categories WHERE name = 'Buildings'");
    eq([$a['description'], (int)$a['category_id'], $a['loc'], $a['location'], $a['acquisition_date'], $a['cost'], $a['salvage_value'], $a['useful_life_years'], $a['method'],
        $a['opening_accum_dep'], $a['opening_through'], $a['serial_no'], $a['notes'], $a['status']],
        ['V69 Pump house', (int)$cat['id'], 'V69 Pump Station', 'V69 Pump Station', '2019-06-01', '2400000.00', '0.00', '25.00', 'straight_line', '672000.00', '2025-12-31', 'PH-1', 'From the old register', 'active'],
        'the asset as reviewed');
    // its opening balance: the cost to the asset account, the accumulated depreciation and the rest to Opening Balance Equity
    $lines = DB::all('SELECT account_id, debit, credit FROM journal_lines WHERE txn_id = :t ORDER BY id', ['t' => $a['acquisition_txn_id']]);
    $t = DB::row('SELECT * FROM transactions WHERE id = :t', ['t' => $a['acquisition_txn_id']]);
    eq([$t['txn_type'], $t['txn_date'], $t['memo']], ['opening_balance', '2019-06-01', 'Opening balance of asset ' . $res['nos'][0]], 'an opening balance dated the day acquired');
    eq(array_map(fn($l) => [(int)$l['account_id'], $l['debit'], $l['credit']], $lines),
        [[(int)$cat['asset_account_id'], '2400000.00', '0.00'], [Accts::get('opening_equity'), '0.00', '1728000.00'], [(int)$cat['accum_dep_account_id'], '0.00', '672000.00']],
        '...the asset account debited with the cost, the accumulated depreciation and Opening Balance Equity (the net book value) credited');
    $old = DB::row("SELECT * FROM fixed_assets WHERE asset_no = :n", ['n' => $res['nos'][2]]);
    eq([$old['status'], $old['useful_life_years'], $old['method']], ['fully_depreciated', '10.00', 'straight_line'], 'an asset depreciated to its salvage value: Fully depreciated (the category\'s method)');
    assertLedgerBalanced('the general ledger after the import of fixed assets');
    eq((int)DB::value("SELECT COUNT(*) FROM import_batches WHERE import_type = 'fixed_assets'"), $logBefore + 1, 'the upload in the import log');
    eq((int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE action = 'import_create' AND module = 'fa' AND reason LIKE 'Import Fixed Assets: v69 assets.csv%'"), 3, '...each asset in the audit trail');
    // Run Depreciation goes on from the month after the depreciation of the former register
    $asset = Depreciation::asset((int)$a['id']);
    eq([Depreciation::amountFor($asset, 2025, 12), Depreciation::amountFor($asset, 2026, 1)], [0.0, 8000.0], 'Run Depreciation: nothing through December 2025, 8,000.00 from January 2026');
    eq(Depreciation::accumulated($asset), 672000.0, '...the accumulated depreciation of the former register on the asset');
    // the same file again: refused (the number is on the register now)
    refuses(fn() => AssetImport::post([$rows[1]], ['entry' => 'opening', 'through' => ''], 'v69 again.csv', 'fa.register'), '1 row(s) have a problem', 'the same number again: refused');
    // already in the general ledger: the assets without an entry
    $gl = DB::value('SELECT COUNT(*) FROM transactions');
    $r2 = AssetImport::post(v69Read("description,category,acquisition_date,cost,opening_accum_dep,opening_through\nV69 Generator,Machinery and Equipment,2024-01-10,600000,120000,2025-12-31\n"),
        ['entry' => 'none', 'through' => ''], 'v69 no entry.csv', 'fa.register');
    $g = DB::row('SELECT * FROM fixed_assets WHERE asset_no = :n', ['n' => $r2['nos'][0]]);
    eq([$r2['entries'], $g['acquisition_txn_id'], $g['opening_accum_dep'], $g['opening_through'], DB::value('SELECT COUNT(*) FROM transactions')], [0, null, '120000.00', '2025-12-31', $gl],
        'already in the general ledger: the asset with its depreciation, no entry posted');
});

test('Version 69: Import Fixed Assets templates: the CSV and the Excel template (its columns and lists) read back for review without a problem', function () {
    Auth::actAs($GLOBALS['adminId']);
    [$head, $data] = AssetImport::templateRows();
    eq($head, array_keys(AssetImport::cols()), 'the CSV template: the columns of the review');
    $csv = implode(',', $head) . "\n";
    foreach ($data as $row) {
        $csv .= implode(',', array_map(fn($v) => str_contains($v, ',') || str_contains($v, "'") ? '"' . str_replace('"', '""', $v) . '"' : $v, $row)) . "\n";
    }
    [$out, $sum] = AssetImport::check(v69Read($csv), ['entry' => 'opening', 'through' => '']);
    eq([count($out), $sum['bad']], [4, 0], 'the four examples: no problem (one of each method)');
    eq(array_column($out, 'method'), ['Straight-line', 'Declining balance', "Sum-of-the-years'-digits", 'Units of production'], '...one of each method');
    if (!Xlsx::available()) {
        check(true, 'no zip extension: the Excel template is not offered');
        return;
    }
    $tmp = tempnam(sys_get_temp_dir(), 'v69') . '.xlsx';
    AssetImport::templateWorkbook()->save($tmp);
    $sheet = XlsxReader::numbered($tmp);
    eq($sheet[1], $head, 'the Excel template: the Import sheet has the columns');
    $text = XlsReader::anyCsvText($tmp);
    [$out2, $sum2] = AssetImport::check(CsvReview::readText($text, AssetImport::cols(), AssetImport::aliases()), ['entry' => 'opening', 'through' => '']);
    eq([count($out2), $sum2['bad'], array_column($out2, 'description')], [4, 0, array_column($out, 'description')], '...read back as an upload reads it: the four examples, no problem');
    $zip = new ZipArchive();
    $zip->open($tmp);
    $wb = (string)$zip->getFromName('xl/workbook.xml');
    $lists = (string)$zip->getFromName('xl/worksheets/sheet3.xml');
    $zip->close();
    @unlink($tmp);
    check(str_contains($wb, 'name="Import"') && str_contains($wb, 'name="Columns"') && str_contains($wb, 'name="Lists"'), '...with the sheets Columns and Lists');
    check(str_contains($lists, 'Transportation Equipment') && str_contains($lists, 'Units of production'), '...the Lists sheet: the categories and the methods');
});
