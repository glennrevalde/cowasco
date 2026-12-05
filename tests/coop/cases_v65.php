<?php
declare(strict_types=1);

/**
 * Version 65: the requests of ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v27.xlsx (Loans > Setup > Loan Products).
 *  - Import loan products from a CSV file, an Excel workbook (.xlsx) or an Excel 97-2003 workbook (.xls), with the
 *    templates (Excel and CSV) of the import;
 *  - every product shown for review (its details as a form) and corrected before the upload, which saves every product
 *    or none;
 *  - delete a loan product made by mistake while no loan was released with it; a product with loan releases is never
 *    deleted.
 * The .xls files are in tests/coop/fixtures: written by xlwt (Python) and by LibreOffice (the workbook in the mini
 * stream, rows of several numbers as MULRK), shared strings over CONTINUE records, an Excel 95 (BIFF5) workbook.
 * The page itself (the import, the review, the delete) is checked over HTTP (tests/water/e2e_http.php).
 */

const V65_FIX = __DIR__ . '/fixtures/';

/** The rows of a CSV text of loan products, keyed by line, after the check */
function v65Check(string $csv): array
{
    $rows = CsvReview::readText($csv, LoanProductImport::cols(), LoanProductImport::aliases());
    [$checked, $sum, $general] = LoanProductImport::check($rows, []);
    $by = [];
    foreach ($checked as $r) {
        $by[(int)$r['_line']] = $r;
    }
    return [$by, $sum, $general, $checked];
}

/** A CSV text of rows (column => value) with the columns of every row */
function v65Csv(array $rows): string
{
    $head = [];
    foreach ($rows as $r) {
        $head = array_values(array_unique(array_merge($head, array_keys($r))));
    }
    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, $head, ',', '"', '');
    foreach ($rows as $r) {
        fputcsv($fh, array_map(fn($k) => (string)($r[$k] ?? ''), $head), ',', '"', '');
    }
    rewind($fh);
    $t = (string)stream_get_contents($fh);
    fclose($fh);
    return $t;
}

/** A product row that passes the check */
function v65Good(string $code, array $more = []): array
{
    return $more + ['code' => $code, 'name' => 'V65 product ' . $code, 'interest_method' => 'Diminishing balance', 'rate_default' => '12', 'mode_of_payment' => 'Monthly',
        'term_min' => '1', 'term_max' => '12', 'amount_min' => '1000', 'amount_max' => '50000'];
}

test('Version 65: the .xls reader reads Excel 97-2003 workbooks (xlwt, LibreOffice, shared strings over CONTINUE records, Excel 95)', function () {
    XlsReader::$percentSign = false;
    eq(XlsReader::numbered(V65_FIX . 'v65_xlwt.xls'), [
        1 => ['code', 'name', 'rate_default', 'term_max', 'amount_max', 'note', 'when'],
        2 => ['REG', 'Regular Loan', '12', '36', '500000.5', 'Ñiño café — ünïcode ✓', '2026-12-05'],
        3 => ['EMG', 'Emergency Loan', '0.5', '6', '-25000'],
        4 => ['10001000101', 'Big number', '123456789012345', '1', '0.001', 'x', '1999-01-31'],
        7 => ['after a gap'],
    ], 'xlwt: text in UTF-16 and Latin-1, whole and decimal numbers (RK, NUMBER), a large number with every digit, dates as YYYY-MM-DD, a row after empty rows');
    eq(XlsReader::numbered(V65_FIX . 'v65_libreoffice.xls'), [
        1 => ['code', 'name', 'rate_default', 'term_max', 'when', 'flag', 'pct'],
        2 => ['SAL', 'Salary Loan', '12.5', '24', '2026-01-15', 'TRUE', '0.125'],
        3 => ['AGR', 'Agri “Loan”', '7', '12', '', 'FALSE', '0.07'],
        5 => ['1/2', '0012'],
    ], 'LibreOffice (the workbook in the mini stream): booleans, the result of a formula, text that looks like a number or a fraction kept as typed');
    $sst = XlsReader::numbered(V65_FIX . 'v65_sst_continue.xls');
    $ok = count($sst) === 201 && $sst[1] === ['code', 'name'];
    for ($i = 1; $i <= 200; $i++) {
        $want = trim(str_repeat('Ñame ' . $i . ' ', 4) . ($i % 3 === 0 ? 'ẞ' : 'é'));
        $ok = $ok && ($sst[$i + 1] ?? null) === [sprintf('C%04d', $i), $want];
    }
    check($ok, '200 names in the shared strings, run on over CONTINUE records (one or two bytes a character after each break), each read whole');
    eq(XlsReader::numbered(V65_FIX . 'v65_biff5.xls'), [
        1 => ['code', 'name', 'rate_default', 'term_max', 'when'],
        2 => ['B5', 'Préstamo café', '0.155', '24', '2026-01-04'],
        3 => ['B6', 'Second', '12', '-3'],
    ], 'Excel 5.0/95 (BIFF5, the stream "Book"): text in the code page, a negative RK number');
    $lines = explode("\n", XlsReader::csvText(V65_FIX . 'v65_xlwt.xls'));
    eq($lines[6] ?? null, '"after a gap"', 'as CSV text: an empty line for each empty row, so line 7 of the review is row 7 of the worksheet');

    // a cell shown as a percentage: 0.12 shown 12% is read as 12% when the page asks (the loan product import)
    XlsReader::$percentSign = true;
    eq(XlsReader::numbered(V65_FIX . 'v65_loan_products.xls')[2][3] ?? null, '12%', 'a rate typed 12% in Excel is read as 12% (xlwt)');
    eq(XlsReader::numbered(V65_FIX . 'v65_loan_products_lo.xls')[2][3] ?? null, '12%', '...and as LibreOffice saves it');
    eq(XlsReader::numbered(V65_FIX . 'v65_biff5.xls')[2][2] ?? null, '15.5%', '...and in an Excel 95 workbook');
    XlsReader::$percentSign = false;
    XlsxReader::$percentSign = true;
    eq(XlsxReader::numbered(V65_FIX . 'v65_percent.xlsx'), [1 => ['code', 'name', 'rate_default', 'penalty_rate'], 2 => ['XP1', 'Percent xlsx', '13.5%', '24%'], 3 => ['XP2', 'Plain', '12', '24']],
        'the .xlsx reader too: 13.5% and 24% as shown, a plain 12 as 12');
    XlsxReader::$percentSign = false;
    eq(XlsxReader::numbered(V65_FIX . 'v65_percent.xlsx')[2][2] ?? null, '0.135', 'other imports read the number as stored, as before');

    // damaged or wrong files: a message the user can act on, never a PHP error
    $tmp = tempnam(sys_get_temp_dir(), 'v65');
    $whole = (string)file_get_contents(V65_FIX . 'v65_xlwt.xls');
    file_put_contents($tmp, substr($whole, 0, 1500));
    refuses(fn() => XlsReader::numbered($tmp), 'damaged', 'a file cut short');
    file_put_contents($tmp, str_repeat('x', 2000));
    refuses(fn() => XlsReader::numbered($tmp), 'not an Excel 97-2003 workbook', 'a file that is no workbook');
    $bad = $whole;
    for ($i = 0x4C; $i < 0x4C + 4; $i++) {
        $bad[$i] = "\xEE";
    }
    file_put_contents($tmp, $bad);
    refuses(fn() => XlsReader::numbered($tmp), 'damaged', 'an allocation table that points outside the file');
    mt_srand(65);
    $odd = 0;
    for ($n = 0; $n < 150; $n++) {
        $d = $whole;
        for ($k = 0; $k < 12; $k++) {
            $d[mt_rand(512, strlen($d) - 1)] = chr(mt_rand(0, 255));
        }
        file_put_contents($tmp, $d);
        try {
            XlsReader::numbered($tmp);
        } catch (UserError $e) {
        } catch (Throwable $e) {
            $odd++;
        }
    }
    eq($odd, 0, '150 files with bytes changed at random: each read or refused with a message, none ends in a PHP error');

    // what programs save as .xls: an HTML table, an XML Spreadsheet 2003, tab-separated text; an .xlsx with the wrong name
    file_put_contents($tmp, "<html><head><meta charset=\"utf-8\"></head><body><table><tr><th>code</th><th>name</th></tr><tr><td>H1</td><td>Préstamo  HTML</td></tr><tr><td colspan=\"2\"></td></tr><tr><td>H2</td><td>Two</td></tr></table></body></html>");
    eq(XlsReader::sniff($tmp), 'html', 'an HTML table saved as .xls is known by what it holds');
    eq(CsvReview::readText(XlsReader::anyCsvText($tmp), ['code' => ['label' => 'Code'], 'name' => ['label' => 'Name']])[0]['name'] ?? null, 'Préstamo HTML', '...and read: its first table');
    file_put_contents($tmp, '<?xml version="1.0"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="S"><Table>'
        . '<Row><Cell><Data ss:Type="String">code</Data></Cell><Cell><Data ss:Type="String">when</Data></Cell></Row>'
        . '<Row ss:Index="3"><Cell><Data ss:Type="String">X1</Data></Cell><Cell ss:Index="2"><Data ss:Type="DateTime">2026-03-01T00:00:00.000</Data></Cell></Row></Table></Worksheet></Workbook>');
    eq(XlsReader::sniff($tmp), 'xml', 'an XML Spreadsheet 2003 saved as .xls');
    eq(array_slice(explode("\n", XlsReader::anyCsvText($tmp)), 0, 3), ['code,when', '', 'X1,2026-03-01'], '...read with its row and cell numbers, a date as YYYY-MM-DD');
    file_put_contents($tmp, "code\tname\nT1\tTab text\n");
    eq(XlsReader::sniff($tmp), 'text', 'tab-separated text saved as .xls');
    eq(CsvReview::readText(XlsReader::anyCsvText($tmp), ['code' => ['label' => 'Code'], 'name' => ['label' => 'Name']])[0]['name'] ?? null, 'Tab text', '...read as the CSV file it is');
    (new Xlsx())->sheet('S', [['code', 'name'], ['W1', 'From an xlsx']])->save($tmp);
    eq(XlsReader::sniff($tmp), 'zip', 'an .xlsx workbook named .xls');
    eq(CsvReview::readText(XlsReader::anyCsvText($tmp), ['code' => ['label' => 'Code'], 'name' => ['label' => 'Name']])[0]['name'] ?? null, 'From an xlsx', '...read as the .xlsx workbook it is');
    @unlink($tmp);
});

test('Version 65: Import loan products, the check of each row (the rules of the product\'s page)', function () {
    $segment = (int)(DB::value("SELECT id FROM member_segments WHERE name = 'V65 Teachers'") ?: DB::insert('member_segments', ['name' => 'V65 Teachers', 'is_active' => 1]));
    check($segment > 0, 'a member segmentation');
    // the template's example rows pass as they are
    [$head, $data] = LoanProductImport::templateRows();
    eq(array_slice($head, 0, 6), ['code', 'name', 'interest_method', 'amort_type', 'rate_default', 'mode_of_payment'], 'the template: the columns of the grid first');
    check(in_array('charges', $head, true) && in_array('requirements', $head, true) && in_array('loan_passbook', $head, true) && in_array('req_savings_mode', $head, true), '...then every detail of the product\'s page');
    $fh = fopen('php://temp', 'r+');
    fputcsv($fh, $head, ',', '"', '');
    foreach ($data as $d) {
        fputcsv($fh, $d, ',', '"', '');
    }
    rewind($fh);
    [$by, $sum] = v65Check((string)stream_get_contents($fh));
    eq([$sum['rows'], $sum['bad']], [2, 0], 'the two example products of the template pass');
    eq([$by[2]['receivable_account'], $by[2]['interest_account'], $by[2]['penalty_account'], $by[2]['loan_passbook']], ['1210', '4400', '4430', 'Loan Passbook'], '...with the loans\' module default accounts and the loan passbook');
    eq($by[3]['rate_default'], '18', '...and "1.5% a month" read as 18% a year');
    check(in_array('The default rate 1.5% a month is 18% a year.', $by[3]['_notes'], true), '...said under the row');

    $rows = [
        v65Good('v65ok', ['interest_method' => 'add-on', 'mode_of_payment' => 'semi monthly', 'rate_default' => '1.25% a month', 'is_active' => 'Y', 'charges' => 'sf; cbu', 'requirements' => "Valid ID\nPayslip | ID", 'receivable_account' => (string)DB::value("SELECT name FROM accounts WHERE code = '1210'"),
            'loan_passbook' => 'loan passbook', 'segment' => 'v65 teachers', 'needs_ci' => 'x', 'req_capital_mode' => '%', 'req_capital_value' => '10', 'calendar_days' => '360', 'interest_posting' => 'No', 'term_unit' => 'mos']),
        v65Good('', ['name' => '']),
        v65Good('LONGERTHAN10'),
        v65Good('6', ['name' => 'Regular Loan']),
        v65Good('DUP'),
        v65Good('dup'),
        v65Good('ACC', ['receivable_account' => '4400', 'interest_account' => '9999', 'penalty_account' => '1210']),
        v65Good('PBK', ['loan_passbook' => 'Regular Passbook']),
        v65Good('TRM', ['term_min' => '24', 'term_max' => '12']),
        v65Good('TR0', ['term_max' => '0']),
        v65Good('AMT', ['amount_min' => '90000', 'amount_max' => '50000']),
        v65Good('RTE', ['rate_default' => 'twelve', 'penalty_rate' => '-5']),
        v65Good('ZRO', ['rate_default' => '0']),
        v65Good('ZRY', ['rate_default' => '0', 'zero_interest' => 'yes']),
        v65Good('ZRS', ['rate_default' => '0', 'interest_method' => 'Straight (add-on)']),
        v65Good('MOD', ['mode_of_payment' => 'fortnightly', 'interest_method' => 'compound']),
        v65Good('CHG', ['charges' => 'SF, NOPE']),
        v65Good('SEG', ['segment' => 'Nobody', 'needs_collateral' => 'maybe', 'max_loans' => '0', 'req_comakers' => '1.5']),
        v65Good('AGE', ['req_age_min' => '60', 'req_age_max' => '21', 'req_savings_mode' => 'pct', 'req_savings_value' => '150']),
    ];
    [$by, $sum, $general] = v65Check(v65Csv($rows));
    eq([$sum['rows'], $general], [19, []], 'nineteen rows read');
    $ok = $by[2];
    eq($ok['_errors'], [], 'a row written the way people write it passes');
    eq([$ok['code'], $ok['interest_method'], $ok['mode_of_payment'], $ok['rate_default'], $ok['is_active'], $ok['charges'], $ok['requirements'], $ok['receivable_account'], $ok['loan_passbook'], $ok['segment'],
        $ok['needs_ci'], $ok['req_capital_mode'], $ok['calendar_days'], $ok['interest_posting'], $ok['term_unit'], $ok['amort_type'], $ok['charge_method'], $ok['penalty_base']],
        ['V65OK', 'straight', 'semi_monthly', '15', 'yes', 'SF, CBU', 'Valid ID; Payslip; ID', '1210', 'Loan Passbook', 'V65 Teachers', 'yes', 'pct', '360', 'none', 'months', 'equal_amortization', 'deducted', 'arrears'],
        '...each cell written as the program reads it (the code in capitals, a choice as its value, the account by its name made its code, the charges by code, the documents one by one, the blanks as a new product has them)');
    $has = fn(int $line, string $needle) => (bool)array_filter($by[$line]['_errors'], fn($e) => stripos($e, $needle) !== false);
    check($has(3, 'Enter the code') && $has(3, 'Enter the name'), 'no code, no name');
    check($has(4, 'longer than 10 characters'), 'a code longer than 10 characters');
    check($has(5, 'is on Loan Products already'), 'a code already on Loan Products');
    check($has(6, 'on line 7 of the file too') && $has(7, 'on line 6 of the file too'), 'a code twice in the file: both rows (the code in capitals, whatever the case typed)');
    check($has(8, 'cannot be the loans receivable account') && $has(8, 'No account 9999') && $has(8, 'cannot be the penalty income account'), 'an income account as the receivable, an account not on the chart, an asset as the penalty income');
    check($has(9, 'is a savings passbook'), 'a savings passbook');
    check($has(10, 'Check the term range'), 'the shortest term longer than the longest');
    check($has(11, 'more than 0'), 'a longest term of 0');
    check($has(12, 'Check the amount range'), 'the smallest loan more than the largest');
    check($has(13, 'The default rate (twelve) is not a rate') && $has(13, 'The penalty (-5) is not a rate'), 'a rate that is not one');
    check($has(14, 'The default rate is zero'), 'a zero default rate of a diminishing balance product, not said to be meant');
    eq([$by[15]['_errors'], $by[16]['_errors']], [[], []], '...passes with Zero-interest product Yes, and for a straight (add-on) product, as on the product\'s page');
    check($has(17, 'Mode of payment "fortnightly"') && $has(17, 'Interest method "compound"'), 'a mode of payment and an interest method not on the lists');
    check($has(18, 'No loan charge NOPE'), 'a charge not on Loan Charges');
    check($has(19, 'No member segmentation Nobody') && $has(19, 'is not Yes or No') && $has(19, 'Open loans per member (0)') && $has(19, 'Co-makers required (1.5) is not a whole number'), 'a segmentation, a Yes/No, whole numbers');
    check($has(20, 'Check the ages') && $has(20, 'more than 100%'), 'the ages the wrong way round, a savings rule of 150% of the loan');
    eq(CsvReview::named($by[8]['_errors'], LoanProductImport::cols(), $by[8]['_cells']), ['receivable_account' => true, 'interest_account' => true, 'penalty_account' => true], 'the cells a problem names are marked (they open the row\'s details)');
    check(in_array('A product named Regular Loan is on Loan Products already (code 6).', $by[5]['_notes'], true), 'a name already on file is said, not refused');

    // the headings people use, and those of the product's page
    $rows = CsvReview::readText("Product Code,Product Name,Interest Method,Interest Rate,Payment Mode,Largest loan (0 = no limit),Longest term\nHK1,Heading test,Straight,10%,Weekly,0,10\n", LoanProductImport::cols(), LoanProductImport::aliases());
    eq([$rows[0]['code'], $rows[0]['name'], $rows[0]['rate_default'], $rows[0]['mode_of_payment'], $rows[0]['amount_max'], $rows[0]['term_max']], ['HK1', 'Heading test', '10%', 'Weekly', '0', '10'], 'the headings of a former system and of the product\'s page find their columns');
    refuses(fn() => CsvReview::readText("code,name\nX,Y\n", LoanProductImport::cols(), LoanProductImport::aliases()), 'The file has no column', 'a file without the required columns');
});

test('Version 65: Import loan products, the upload saves every product as reviewed, or none', function () {
    global $ids;
    $before = (int)DB::value('SELECT COUNT(*) FROM loan_products');
    $good = v65Good('V65UP1', ['name' => 'V65 Upload One', 'loan_type' => 'Productive', 'description' => 'Imported', 'receivable_account' => '1210', 'interest_account' => '4400 - ' . DB::value("SELECT name FROM accounts WHERE code = '4400'"),
        'charges' => 'CBU, SF', 'requirements' => 'Valid ID; Payslip', 'rate_opt1' => '11', 'penalty_rate' => '36', 'penalty_grace_days' => '3', 'req_member_months' => '6', 'req_comakers' => '2',
        'req_ndi' => '5,000.00', 'req_savings_value' => '1000', 'req_age_min' => '18', 'req_age_max' => '65', 'needs_collateral' => 'Yes', 'sort_order' => '9', 'addl_interest' => 'none', 'diminishing_by' => 'daily']);
    $two = v65Good('V65UP2', ['name' => 'V65 Upload Two', 'interest_method' => 'Straight (add-on)', 'mode_of_payment' => 'Lump sum at maturity', 'term_unit' => 'Days', 'term_min' => '30', 'term_max' => '180', 'amount_max' => '', 'is_active' => 'No']);
    $badRow = v65Good('V65UP3', ['rate_default' => 'abc']);
    $rows = CsvReview::readText(v65Csv([$good, $two, $badRow]), LoanProductImport::cols(), LoanProductImport::aliases());
    refuses(fn() => LoanProductImport::post($rows, [], 'v65.csv', 'loan.products'), '1 row(s) have a problem', 'a row with a problem: nothing is uploaded');
    eq((int)DB::value('SELECT COUNT(*) FROM loan_products'), $before, '...not one product saved');
    $r = LoanProductImport::post(array_slice($rows, 0, 2), [], 'v65.csv', 'loan.products');
    eq([$r['count'], $r['codes']], [2, ['V65UP1', 'V65UP2']], 'the row removed, the two others uploaded');
    $p = DB::row('SELECT * FROM loan_products WHERE code = :c', ['c' => 'V65UP1']);
    eq([$p['name'], $p['loan_type'], $p['description'], (int)$p['receivable_account_id'], (int)$p['interest_account_id'], $p['penalty_account_id'], $p['interest_method'], $p['amort_type'], $p['rate_default'], $p['rate_opt1'],
        $p['rate_opt2'], $p['mode_of_payment'], $p['term_unit'], $p['term_min'], $p['term_max'], $p['amount_min'], $p['amount_max'], $p['penalty_rate'], (int)$p['penalty_grace_days'], $p['penalty_base'],
        $p['addl_interest'], $p['diminishing_by'], (int)$p['calendar_days'], $p['interest_posting'], (int)$p['req_member_months'], (int)$p['req_comakers'], $p['req_ndi'], $p['req_savings_mode'], $p['req_savings_value'],
        (int)$p['req_age_min'], (int)$p['req_age_max'], (int)$p['needs_ci'], (int)$p['needs_collateral'], (int)$p['sort_order'], (int)$p['is_active'], (int)$p['max_loans'], $p['charge_method'], json_decode((string)$p['requirements_json'], true)],
        ['V65 Upload One', 'Productive', 'Imported', coop_fx_acct('1210'), coop_fx_acct('4400'), null, 'diminishing', 'equal_amortization', '12.0000', '11.0000',
         null, 'monthly', 'months', '1.00', '12.00', '1000.00', '50000.00', '36.0000', 3, 'arrears',
         'none', 'daily', 365, 'monthly', 6, 2, '5000.00', 'min', '1000.00',
         18, 65, 0, 1, 9, 1, 1, 'deducted', ['Valid ID', 'Payslip']],
        'every detail saved as on the product\'s page');
    eq(DB::column('SELECT c.code FROM loan_product_charges pc JOIN loan_charges c ON c.id = pc.charge_id WHERE pc.product_id = :p ORDER BY pc.sort_order', ['p' => $p['id']]), ['CBU', 'SF'], '...its charges on release, in the order of the file');
    $p2 = DB::row('SELECT * FROM loan_products WHERE code = :c', ['c' => 'V65UP2']);
    eq([$p2['interest_method'], $p2['mode_of_payment'], $p2['term_unit'], $p2['term_min'], $p2['term_max'], $p2['amount_max'], (int)$p2['is_active'], $p2['receivable_account_id']],
        ['straight', 'lump_sum', 'days', '30.00', '180.00', '0.00', 0, null], 'the second: a lump sum add-on loan in days, no limit, inactive, the module default accounts');
    $audit = DB::row("SELECT * FROM audit_trail WHERE action = 'import_create' AND record_type = 'loan_product' AND record_id = :p", ['p' => $p['id']]);
    check($audit && str_contains((string)$audit['reason'], 'Loan product import: v65.csv (line 2)'), 'each product in the audit trail with the file and line it came from');
    refuses(fn() => LoanProductImport::post(array_slice($rows, 0, 1), [], 'v65.csv', 'loan.products'), 'is on Loan Products already', 'the same file again: refused, the products are on file');
    [$acc] = v65Check(v65Csv([v65Good('v65úp1')]));
    check((bool)array_filter($acc[2]['_errors'], fn($e) => str_contains($e, 'Product code V65ÚP1 is on Loan Products already (as V65UP1)')), 'a code the database takes for one on file (an accent) is refused too, naming it');
    // an imported product works as any other: an application, approved and released
    $ids['loan.V65UP1'] = (int)$p['id'];
    Loans::resetProducts();
    $m = newMember('Villareal', 'Corazon');
    DB::run("UPDATE loan_products SET req_comakers = 0, req_member_months = 0, needs_collateral = 0, req_savings_value = 0, req_ndi = 0, requirements_json = NULL WHERE id = :p", ['p' => $p['id']]);
    Loans::resetProducts();
    $app = approvedLoan($m, 'V65UP1', '20000', '12', '2026-03-01', 'V65 test override');
    $rel = releaseLoan($app, '2026-03-02', '2026-04-02');
    check(!empty($rel['loan_id']) && (int)DB::value('SELECT product_id FROM loan_accounts WHERE id = :l', ['l' => $rel['loan_id']]) === (int)$p['id'], 'a loan released with an imported product');
});

test('Version 65: an .xls, an .xlsx and a CSV file of the same loan products give the same review', function () {
    $cols = LoanProductImport::cols();
    $al = LoanProductImport::aliases();
    $sig = function (array $rows): array {
        [$checked, $sum] = LoanProductImport::check($rows, []);
        return array_map(fn($r) => [$r['code'], $r['interest_method'], $r['rate_default'], $r['mode_of_payment'], $r['term_unit'], $r['term_max'], $r['amount_max'], $r['is_active'], $r['requirements'], count($r['_errors'])], $checked);
    };
    XlsReader::$percentSign = true;
    $xls = $sig(CsvReview::readText(XlsReader::anyCsvText(V65_FIX . 'v65_loan_products.xls'), $cols, $al));
    $xlsLo = $sig(CsvReview::readText(XlsReader::anyCsvText(V65_FIX . 'v65_loan_products_lo.xls'), $cols, $al));
    XlsReader::$percentSign = false;
    eq($xls, [
        ['V65A', 'diminishing', '12', 'monthly', 'months', '24', '100000.00', 'yes', 'Valid ID; Payslip', 0],
        ['V65B', 'straight', '6', 'semi_monthly', 'months', '12', '0.00', 'no', '', 0],
        ['V65C', 'diminishing', '0', 'monthly', 'months', '6', '0.00', 'yes', '', 1],
    ], 'the .xls (headings as on the product\'s page, the rate typed 12%): two products ready, the zero rate not said to be meant in red');
    eq($xlsLo, $xls, 'the same workbook saved by LibreOffice (its numbers as MULRK records)');
    $data = XlsReader::numbered(V65_FIX . 'v65_loan_products.xls');
    $data[2][3] = '12%';
    $tmp = tempnam(sys_get_temp_dir(), 'v65') . '.xlsx';
    (new Xlsx())->sheet('Import', array_values($data))->save($tmp);
    eq($sig(CsvReview::readText(XlsxReader::csvText($tmp), $cols, $al)), $xls, 'as an .xlsx workbook');
    @unlink($tmp);
    $fh = fopen('php://temp', 'r+');
    foreach ($data as $line) {
        fputcsv($fh, $line, ',', '"', '');
    }
    rewind($fh);
    eq($sig(CsvReview::readText((string)stream_get_contents($fh), $cols, $al)), $xls, 'as a CSV file');
    // the Excel template downloaded, filled in and read back
    $tmp = tempnam(sys_get_temp_dir(), 'v65') . '.xlsx';
    LoanProductImport::templateWorkbook()->save($tmp);
    $zip = new ZipArchive();
    $zip->open($tmp);
    $wb = (string)$zip->getFromName('xl/workbook.xml');
    $zip->close();
    check(str_contains($wb, 'name="Import"') && str_contains($wb, 'name="Columns"') && str_contains($wb, 'name="Lists"'), 'the Excel template: the Import, Columns and Lists sheets');
    [$by, $sum] = v65Check(XlsxReader::csvText($tmp));
    eq([$sum['rows'], $sum['bad'], $by[2]['code'], $by[3]['code']], [2, 0, 'REG', 'EMR'], '...its Import sheet is a file the import reads as it is');
    @unlink($tmp);
});

test('Version 65: Delete a loan product made by mistake; a product with loan releases is never deleted', function () {
    global $ids;
    $free = (int)DB::value("SELECT id FROM loan_products WHERE code = 'V65UP2'");
    $used = (int)DB::value("SELECT id FROM loan_products WHERE code = 'V65UP1'");
    check($free > 0 && $used > 0, 'the products imported above');
    DB::insert('loan_product_rates', ['product_id' => $free, 'term_from' => '0', 'term_to' => '0', 'amount_from' => '0', 'amount_to' => '0', 'effective_date' => '2026-12-31', 'rate' => '9.0000']);
    DB::insert('loan_approval_matrix', ['level_no' => 1, 'amount_from' => '0', 'amount_to' => '0', 'product_id' => $free, 'role_id' => null, 'position' => 'V65 Committee', 'is_active' => 1]);
    DB::insert('loan_product_charges', ['product_id' => $free, 'charge_id' => $ids['charge.SF'], 'sort_order' => 1]);
    $u = LoanProducts::usage([$free, $used, $ids['loan.REG']]);
    eq([($u[$free]['loans'] ?? 0), $u[$used]['loans'], $u[$used]['applications']], [0, 1, 1], 'what uses each product: the loans released and the applications');
    $why = LoanProducts::deleteBlocker(DB::row('SELECT * FROM loan_products WHERE id = :p', ['p' => $used]));
    check($why !== null && str_contains($why, 'a loan product with loan releases cannot be deleted') && str_contains($why, 'Untick Active'), 'a product with a loan released: cannot be deleted, made inactive instead');
    refuses(fn() => LoanProducts::delete([$used], 'Wrong product', 'loan.products'), 'loan releases cannot be deleted', 'deleting it is refused');
    if (($u[$ids['loan.REG']]['loans'] ?? 0) > 0) {
        // (the loans of the earlier tests; with --filter the Regular Loan may have none)
        refuses(fn() => LoanProducts::delete([$ids['loan.REG']], 'Wrong product', 'loan.products'), 'loan releases cannot be deleted', '...as for the Regular Loan with its loans');
    }
    refuses(fn() => LoanProducts::delete([$free], '  ', 'loan.products'), 'Enter the reason', 'a delete needs its reason');
    refuses(fn() => LoanProducts::delete([$free, $used], 'Wrong products', 'loan.products'), 'cannot be deleted', 'two chosen, one with a loan: nothing is deleted');
    check((bool)DB::value('SELECT id FROM loan_products WHERE id = :p', ['p' => $free]), '...the other one is still there');

    // a product with an application only: its applications first
    $m = newMember('Abrenica', 'Lorna');
    $app = loanApp($m, 'REG', '5000', '6', '2026-03-05');
    DB::run('UPDATE loan_applications SET product_id = :p WHERE id = :a', ['p' => $free, 'a' => $app]);
    $appNo = (string)DB::value('SELECT application_no FROM loan_applications WHERE id = :a', ['a' => $app]);
    refuses(fn() => LoanProducts::delete([$free], 'Wrong product', 'loan.products'), $appNo, 'a product named by a loan application not released: refused, the application named');
    Loans::deleteApplication($app, 'Wrong product chosen', 'loan.application');
    $done = LoanProducts::delete([$free], 'Imported by mistake', 'loan.products');
    eq($done, ['V65UP2 V65 Upload Two'], 'the application deleted, the product is deleted');
    eq([(int)DB::value('SELECT COUNT(*) FROM loan_products WHERE id = :p', ['p' => $free]), (int)DB::value('SELECT COUNT(*) FROM loan_product_rates WHERE product_id = :p', ['p' => $free]),
        (int)DB::value('SELECT COUNT(*) FROM loan_product_charges WHERE product_id = :p', ['p' => $free]), (int)DB::value('SELECT COUNT(*) FROM loan_approval_matrix WHERE product_id = :p', ['p' => $free])],
        [0, 0, 0, 0], '...with its rates, its charges and its line of the Loan Approval Matrix');
    eq((int)DB::value('SELECT COUNT(*) FROM loan_approval_matrix WHERE product_id IS NULL'), 2, 'the levels of every product are kept');
    $a = DB::row("SELECT * FROM audit_trail WHERE action = 'delete' AND record_type = 'loan_product' AND record_id = :p", ['p' => $free]);
    check($a && $a['reason'] === 'Imported by mistake' && str_contains((string)$a['record_ref'], 'V65UP2'), 'the audit trail keeps the product, with the reason');
    // the code is free again: the product imported again, right this time
    $r = LoanProductImport::post(CsvReview::readText(v65Csv([v65Good('V65UP2', ['name' => 'V65 Upload Two, right'])]), LoanProductImport::cols(), LoanProductImport::aliases()), [], 'v65b.csv', 'loan.products');
    eq($r['codes'], ['V65UP2'], 'the code may be used again: the product imported again');
    $again = (int)$r['ids'][0];
    $x = (int)DB::value("SELECT id FROM loan_products WHERE code = 'V65UP2'");
    $done = LoanProducts::delete([$again, (int)DB::value("SELECT id FROM loan_products WHERE code = 'V65UP2'")], 'Twice in the list', 'loan.products');
    eq([count($done), $x], [1, $again], 'the same product chosen twice is deleted once');
    refuses(fn() => LoanProducts::delete([$again], 'Again', 'loan.products'), 'no longer on file', 'a product deleted already');
    Loans::resetProducts();
    check(Loans::product($used) !== null, 'the product with its loan is still on file');
});
