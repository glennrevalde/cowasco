<?php
declare(strict_types=1);

/**
 * Version 73: the Consolidated Import takes the former system's file as it is (the user's file 10: "Never ever change
 * the excel ... its in the system to successfully import"):
 *  - the member type "Associate" is the individual type for a person, the institutional one for an institution;
 *  - an institution (Associate - Institutional, no first name) needs no first name, and is saved as an institution;
 *  - two members with one name and date of birth, each with a member no. of the former system: both imported (a note);
 *  - a member without a member no. gets a number no member of the file has;
 *  - the Class column: each line's journal entry carries its row's class; a class not on Class List is added on saving;
 *  - a member with several water accounts (the rows under the member naming another account no.): each recorded, each
 *    bill posted to its own account;
 *  - a member's second line of one savings product is a second account;
 *  - the products the file names that are not set up are said once, above the lines.
 * The copy of the products and classes of another company (Platform > Company > Products and classes) is tested in
 * tests/platform/provision_test.php; the page over HTTP in tests/water/e2e_http.php, section v73.
 */

/** A member row of the tests with some of its values given (they replace the usual ones) */
function v73Member(string $no, string $last, string $first, array $more = []): array
{
    return array_merge(v58Member($no, $last, $first), $more);
}

/** The member types of the version 73 tests */
function v73Types(): array
{
    return ['asi' => (string)DB::value("SELECT code FROM member_types WHERE name = 'Associate - Individual'"),
        'asn' => (string)DB::value("SELECT code FROM member_types WHERE name = 'Associate - Institutional'")];
}

test('Version 73: "Associate" is Associate - Individual for a person and Associate - Institutional for an institution (no first name, saved as an institution); Import Members still asks', function () {
    $f = v72Fixture();
    $t = v73Types();
    $rows = [
        v73Member('V73-001', 'Abadiano', 'Elizabeth', ['member_type' => 'Associate', 'savings_code' => '01', 'savings_balance' => '3050.00']),
        // an institution of the former system: no member no., no first name, middle name "-", no date of birth
        ['last_name' => 'AQUA SOFT V73 REFILLING', 'first_name' => '', 'middle_name' => '-', 'birth_date' => '', 'member_type' => 'Associate - Institutional', 'membership_date' => '2026-01-01',
            'barangay' => 'Poblacion', 'city' => 'Argao', 'province' => 'Cebu', 'savings_code' => '01', 'savings_balance' => '500.00'],
        ['last_name' => 'ARGAO V73 MUN. HALL', 'middle_name' => '-', 'member_type' => 'Associate', 'membership_date' => '2026-01-01', 'barangay' => 'Poblacion', 'city' => 'Argao', 'province' => 'Cebu'],
    ];
    [$id, $sum] = v72File($rows, 'v73_types.csv', $f['cut']);
    $m = array_values(v56Lines($id, 'member'));
    eq(array_map(fn($l) => $l['errors'], $m), [[], [], []], 'the person "Associate", the institution and an institution written "Associate": good');
    check(in_array('Member type "Associate" is taken as Associate - Individual (' . $t['asi'] . '), the member being a person. Choose another member type to change it.', $m[0]['notes'], true),
        'the person: Associate - Individual, said (' . implode(' | ', $m[0]['notes']) . ')');
    check(in_array('Member type "Associate" is taken as Associate - Institutional (' . $t['asn'] . '), for an institution (no first name). Choose another member type to change it.', $m[2]['notes'], true),
        'no first name: Associate - Institutional, said');
    check(str_contains(strip_tags($m[1]['info']), 'Becomes AQUA SOFT V73 REFILLING, the next member no.'), 'the institution named by its name: ' . strip_tags($m[1]['info']));
    eq($sum['bad'], 0, 'nothing in red');
    v56Save($id);
    $saved = DB::all("SELECT m.member_no, m.full_name, m.member_kind, m.institution_name, t.code FROM members m JOIN member_types t ON t.id = m.member_type_id
                       WHERE m.full_name IN ('Abadiano, Elizabeth S.', 'AQUA SOFT V73 REFILLING', 'ARGAO V73 MUN. HALL') ORDER BY m.full_name");
    eq(array_map(fn($r) => [$r['full_name'], $r['member_kind'], (string)$r['institution_name'], $r['code']], $saved),
        [['Abadiano, Elizabeth S.', 'individual', '', $t['asi']], ['AQUA SOFT V73 REFILLING', 'institutional', 'AQUA SOFT V73 REFILLING', $t['asn']],
         ['ARGAO V73 MUN. HALL', 'institutional', 'ARGAO V73 MUN. HALL', $t['asn']]],
        'saved: the person an Associate - Individual, the institutions institutional members named by their names');
    // Import Members asks for the member type and the first name, as before
    $row = v70ImportRow(2, ['member_no' => '', 'last_name' => 'Plain', 'first_name' => '', 'middle_name' => '-', 'suffix' => '', 'birth_date' => '', 'member_type' => 'Associate',
        'membership_date' => '2026-01-01', 'barangay' => 'P', 'city' => 'C', 'province' => 'P']);
    [$c] = CsvImports::check('members', [$row], []);
    check(in_array('Enter the first name.', $c[0]['_errors'], true) && (bool)array_filter($c[0]['_errors'], fn($e) => str_starts_with($e, 'Member type "Associate" is not on Member Types: write one of ')),
        'Import Members: the first name and the member type still asked (' . implode(' | ', $c[0]['_errors']) . ')');
});

test('Version 73: two members of one name and date of birth, each with a member no. of the former system, are both imported; a member without a member no. gets a number the file does not use', function () {
    $f = v72Fixture();
    $base = DB::value("SELECT CONCAT(prefix, LPAD(next_no, pad, '0')) FROM sequences WHERE seq_key = 'member'");
    $next = (string)$base;
    $rows = [
        v73Member('V73-011', 'Salacut', 'Vicenta', ['middle_name' => 'P.', 'birth_date' => '2000-01-01']),
        v73Member('V73-012', 'Salacut', 'Vicenta', ['middle_name' => 'Puerto', 'birth_date' => '2000-01-01', 'member_type' => 'Associate']),
        // no member no., then a member whose former number is the next number of this system
        v73Member('', 'Nonumber', 'Avelino', ['birth_date' => '1990-02-02']),
        v73Member($next, 'Taken', 'Arlene', ['birth_date' => '1991-03-03']),
    ];
    [$id, $sum] = v72File($rows, 'v73_same.csv', $f['cut']);
    $m = v70By($id);
    eq([$m['V73-011']['errors'], $m['V73-012']['errors']], [[], []], 'the same name and date of birth with two member nos.: good');
    check((bool)array_filter($m['V73-012']['notes'], fn($n) => str_contains($n, 'is also on line ' . $m['V73-011']['line'] . ' of the file, with another member no. Member no. V73-012 is imported as a member of its own, as the former system has it.')),
        '...said on the second (' . implode(' | ', $m['V73-012']['notes']) . ')');
    eq($sum['bad'], 0, 'nothing in red');
    v56Save($id);
    eq(DB::column("SELECT member_no FROM members WHERE full_name = 'Salacut, Vicenta P.' ORDER BY member_no"), ['V73-011', 'V73-012'], 'saved: two members of one name, each with its number');
    $drawn = (string)DB::value("SELECT member_no FROM members WHERE full_name = 'Nonumber, Avelino S.'");
    eq((string)DB::value("SELECT full_name FROM members WHERE member_no = :n", ['n' => $next]), 'Taken, Arlene S.', 'the member whose former number is the next number of this system keeps it');
    check($drawn !== '' && $drawn !== $next, 'the member without a number drew another one (' . $drawn . ', not ' . $next . ')');
});

test('Version 73: the Class column: each line\'s journal entry carries its row\'s class (or the member row\'s); a class not on Class List is added on saving; no class needed on the page', function () {
    $f = v72Fixture();
    $loan = ['loan_name' => 'Regular Loan', 'loan_principal' => '12000.00', 'loan_term' => '12 months', 'loan_mode' => 'Monthly', 'loan_amort_type' => 'Diminishing, equal amortization',
        'loan_rate' => '18', 'loan_release_date' => $f['release'], 'loan_principal_paid' => '2000.00', 'loan_interest_paid' => '800.00', 'loan_penalties_paid' => '0'];
    $rows = [
        v73Member('V73-021', 'Clase', 'Maria', ['water_account_no' => 'V73-W021', 'Class' => 'V73 MAIN', 'savings_code' => '01', 'savings_balance' => '700.00']),
        $loan + ['Class' => 'V73  CREDIT'],
        ['bill_charge_code' => $f['water_code'], 'bill_balance' => '420.00', 'bill_date' => $f['cut']],
        ['savings_code' => '03', 'savings_balance' => '80.00', 'Class' => 'V73 CREDIT'],
    ];
    $b = v56Read(v56Csv($rows), 'v73_class.csv');
    $id = (int)$b['id'];
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $f['cut'], 'savings_txn_code' => 'INI', 'balancing_account' => '3900', 'class_id' => '']);
    $sum = v56Check($id);
    eq([$sum['bad'], $sum['general']], [0, []], 'good with no class chosen on the page: every bill has its class');
    eq($sum['notices'], ['Classes V73 MAIN and V73 CREDIT (the Class column of the file) are not on Class List: they are added to it when the file is saved, and the journal entries of the lines carry them.'],
        'the classes to add said once (V73  CREDIT is V73 CREDIT)');
    $l = fn(string $k) => array_values(v56Lines($id, $k));
    eq([$l('savings')[0]['values']['savings_class'] ?? '', $l('savings')[1]['values']['savings_class'] ?? '', $l('loan')[0]['values']['loan_class'] ?? '', $l('bill')[0]['values']['bill_class'] ?? ''],
        ['V73 MAIN', 'V73 CREDIT', 'V73  CREDIT', 'V73 MAIN'], 'each line its row\'s class; a row with none (the bill) the member row\'s');
    check(in_array('savings_class', array_column(ConsolidatedImport::columns(ConsolidatedImport::batch($id), 'savings'), 'key'), true), 'the review shows the class of the lines');
    v56Save($id);
    $cls = DB::pairs("SELECT name, id FROM classes WHERE name IN ('V73 MAIN', 'V73 CREDIT')");
    eq(count($cls), 2, 'saved: the two classes added to Class List');
    $member = DB::row("SELECT * FROM members WHERE member_no = 'V73-021'");
    $classOf = fn(string $kind) => DB::column("SELECT DISTINCT c.name FROM journal_lines j JOIN classes c ON c.id = j.class_id WHERE j.txn_id IN (" . match ($kind) {
        'savings' => "SELECT t.txn_id FROM sav_txns t JOIN sav_accounts a ON a.id = t.account_id WHERE a.member_id = " . (int)$member['id'],
        'loan' => "SELECT t.txn_id FROM loan_txns t JOIN loan_accounts a ON a.id = t.loan_id WHERE a.member_id = " . (int)$member['id'],
    } . ') ORDER BY c.name');
    eq($classOf('savings'), ['V73 CREDIT', 'V73 MAIN'], 'the savings balances posted under their classes (V73 MAIN and V73 CREDIT)');
    eq($classOf('loan'), ['V73 CREDIT'], 'the loan under V73 CREDIT');
    $acct = (int)DB::value("SELECT pkey FROM water_accounts WHERE account_number = 'V73-W021'");
    $bill = DB::row("SELECT * FROM bill_readings WHERE member_id = :a", ['a' => $acct]);
    eq((string)DB::value('SELECT DISTINCT c.name FROM journal_lines j JOIN classes c ON c.id = j.class_id WHERE j.txn_id = :t', ['t' => $bill['billing_journal_voucher_id']]), 'V73 MAIN',
        'the water bill\'s invoice under V73 MAIN (its member row\'s class)');
});

test('Version 73: a member with several water accounts (the rows under the member naming another account no.): each recorded, each bill posted to its own account; a bill of an account not the member\'s is in red', function () {
    $f = v72Fixture();
    $rows = [
        v73Member('V73-031', 'Aballe', 'Alex', ['savings_code' => '01', 'savings_balance' => '3000.00']),
        ['water_account_no' => 'V73-W311', 'water_zone' => '1', 'bill_charge_code' => $f['water_code'], 'bill_balance' => '647.50', 'bill_date' => $f['cut']],
        ['water_account_no' => 'V73-W312', 'water_zone' => '1', 'bill_charge_code' => $f['water_code'], 'bill_balance' => '145.50', 'bill_date' => date('Y-m-d', strtotime($f['cut'] . ' -30 days'))],
        // the second account again, on the same date as the first account's bill: not the same bill
        ['water_account_no' => 'V73-W312', 'bill_charge_code' => $f['water_code'], 'bill_balance' => '145.50', 'bill_date' => $f['cut']],
        // an account with no bill
        ['water_account_no' => 'V73-W313', 'water_zone' => '2'],
        v73Member('V73-032', 'Other', 'Owner', ['water_account_no' => 'V73-W312']),
    ];
    [$id, $sum] = v72File($rows, 'v73_waters.csv', $f['cut']);
    $m = v70By($id);
    eq($m['V73-031']['errors'], [], 'the member with three water accounts: good');
    check(str_contains(strip_tags($m['V73-031']['info']), 'water account V73-W311 to record, water account V73-W312 to record, water account V73-W313 to record'), 'the three accounts to record: ' . strip_tags($m['V73-031']['info']));
    $bills = array_values(array_filter(v56Lines($id, 'bill'), fn($l) => $l['member_line'] === $m['V73-031']['id']));
    eq(array_map(fn($l) => [$l['values']['bill_account_no'] ?? '', $l['errors']], $bills), [['V73-W311', []], ['V73-W312', []], ['V73-W312', []]],
        'each bill of the account on its row; two bills of one date on two accounts are not the same bill');
    check(in_array('bill_account_no', array_column(ConsolidatedImport::columns(ConsolidatedImport::batch($id), 'bill'), 'key'), true), 'the review shows the water account of each bill');
    eq($m['V73-032']['errors'], ['Water account no. V73-W312 is also on line ' . $m['V73-031']['line'] . ' of the file (another member).'], 'another member with one of these accounts: in red');
    ConsolidatedImport::remove(ConsolidatedImport::batch($id), $m['V73-032']['id']);
    // a bill corrected to an account that is not the member's
    ConsolidatedImport::edit(ConsolidatedImport::batch($id), $bills[0]['id'], 'bill_account_no', 'V73-NONE');
    $b0 = array_values(array_filter(v56Lines($id, 'bill'), fn($l) => $l['id'] === $bills[0]['id']))[0];
    eq($b0['errors'], ['Water account no. V73-NONE is not one of the member\'s water accounts of the file (see the member\'s line): give it on the member\'s row, or on the row of the bill.'], 'a bill of an account not the member\'s: in red');
    ConsolidatedImport::edit(ConsolidatedImport::batch($id), $bills[0]['id'], 'bill_account_no', 'V73-W311');
    $sum = v56Check($id);
    eq($sum['bad'], 0, 'corrected: nothing in red');
    v56Save($id);
    $member = DB::row("SELECT * FROM members WHERE member_no = 'V73-031'");
    $accts = DB::all('SELECT w.account_number, w.zone, (SELECT COUNT(*) FROM bill_readings b WHERE b.member_id = w.pkey) AS bills, (SELECT SUM(amount_due) FROM bill_readings b WHERE b.member_id = w.pkey) AS amt
                        FROM water_accounts w WHERE w.party_id = :p ORDER BY w.account_number', ['p' => $member['party_id']]);
    eq(array_map(fn($a) => [$a['account_number'], (string)$a['zone'], (int)$a['bills'], Dec::fix($a['amt'] ?? '0')], $accts),
        [['V73-W311', '1', 1, '647.50'], ['V73-W312', '1', 2, '291.00'], ['V73-W313', '2', 0, '0.00']],
        'saved: the three water accounts of the member, each with its own bills');
    eq((int)$member['water_account_id'], (int)DB::value("SELECT pkey FROM water_accounts WHERE account_number = 'V73-W311'"), 'the member\'s water account: the first');
});

test('Version 73: a member\'s second line of one savings product is a second account; the products the file names that are not set up are said once above the lines', function () {
    $f = v72Fixture();
    $rows = [
        v73Member('V73-041', 'Doble', 'Ana', ['savings_code' => '01', 'savings_balance' => '16240.63']),
        ['savings_code' => '01', 'savings_balance' => '91013.18'],
        ['savings_code' => '01', 'savings_balance' => '0'],
    ];
    [$id, $sum] = v72File($rows, 'v73_two.csv', $f['cut']);
    $sv = array_values(v56Lines($id, 'savings'));
    eq(array_map(fn($l) => $l['errors'], $sv), [[], [], []], 'three lines of one product: good');
    check((bool)array_filter($sv[1]['notes'], fn($n) => str_starts_with($n, 'Line ' . $sv[0]['line'] . ' has a ') && str_ends_with($n, ' account (the next account no.), as the former system has two.')),
        '...the second is another account: ' . implode(' | ', $sv[1]['notes']));
    v56Save($id);
    $m = DB::row("SELECT * FROM members WHERE member_no = 'V73-041'");
    eq(array_map(fn($b) => Dec::fix($b), DB::column('SELECT balance FROM sav_accounts WHERE member_id = :m ORDER BY id', ['m' => $m['id']])), ['16240.63', '91013.18', '0.00'], 'saved: three accounts, each with its balance');
    eq(count(array_unique(DB::column('SELECT account_no FROM sav_accounts WHERE member_id = :m', ['m' => $m['id']]))), 3, '...each with its own account no.');
    // Import Savings still asks for the account no. of a second account of one product
    $r = ['_line' => 2, 'member_code' => 'V73-041', 'member_name' => '', 'savings_code' => '01', 'amount' => '5.00', 'account_no' => '', 'passbook_no' => '', 'opened_on' => '', 'cut_off_date' => $f['cut'], 'savings_txn_code' => 'INI'];
    [$c] = CsvImports::check('savings', [$r, ['_line' => 3] + $r], []);
    check(str_contains(implode(' ', $c[1]['_errors']), 'row on line 2 already (give each its account no. to import two accounts)'), 'Import Savings: as before');

    // codes that are not products: said once, above the lines
    $loan = ['loan_name' => '723', 'loan_principal' => '20000.00', 'loan_term' => '12 months', 'loan_mode' => 'Monthly', 'loan_amort_type' => 'Diminishing, equal amortization',
        'loan_rate' => '18', 'loan_release_date' => $f['release'], 'loan_principal_paid' => '0', 'loan_interest_paid' => '0', 'loan_penalties_paid' => '0'];
    [$id2, $sum2] = v72File([v73Member('V73-042', 'Sinproducto', 'Juan', ['savings_code' => '67', 'savings_balance' => '550.00']), ['savings_code' => '66', 'savings_balance' => '5.00'], $loan,
        ['td_principal' => '20000.00', 'td_date_deposited' => date('Y-m-d', strtotime($f['cut'] . ' -10 days')), 'td_product' => '719']], 'v73_noproducts.csv', $f['cut']);
    eq($sum2['general'], ['Savings & Deposit Products has no savings product 66 or 67 (2 savings lines); Savings & Deposit Products has no time deposit product 719 (1 time deposit line); Loan Products has no loan product 723 (1 loan line): set them up first (their GL accounts and rates), or have the Super Admin copy them from another company (Platform > the company > Products and classes). Then press Check again.'],
        'the products not set up: said once above the lines');
});
