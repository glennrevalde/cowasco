<?php
declare(strict_types=1);

/**
 * The requests of ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v32.xlsx (version 71), on importation (the Consolidated
 * Import, Import Loans, Import Savings, Import Time Deposits, Opening Balances Import, Imported Records):
 *  - O31 (picture 1): an overpayment of interest and of penalties is accepted; only an overpayment of the principal is
 *    refused;
 *  - O51-O53 (picture 2): a savings account of the former system is opened by the import and its balance accepted even
 *    when the product is not open to the member's type (every type of savings: savings, share capital, time deposits),
 *    and above the product's maximum (a time deposit under its minimum placement);
 *  - O99-O100 (picture 3): a time deposit with no interest rate takes the interest rate set up on its product, filled in.
 * The pages are checked over HTTP (tests/water/e2e_http.php, section v71).
 */

/** The products, member and dates of the version 71 tests (made once) */
function v71Fixture(): array
{
    static $f = null;
    if ($f !== null) {
        return $f;
    }
    Auth::actAs($GLOBALS['adminId']);
    $f = ['cut' => date('Y-m-d', strtotime(today() . ' -5 days')), 'deposited' => date('Y-m-d', strtotime(today() . ' -150 days'))];
    $f['matures'] = date('Y-m-d', strtotime($f['deposited'] . ' +365 days'));
    $f['asi'] = (int)DB::value("SELECT id FROM member_types WHERE code = 'ASI'") ?: (int)DB::value("SELECT id FROM member_types WHERE code <> 'REG' ORDER BY id LIMIT 1");
    $f['reg'] = (int)DB::value("SELECT id FROM member_types WHERE code = 'REG'");
    $sc = acct('3010');
    $mk = function (string $code, string $name, string $type, array $extra) {
        $id = (int)DB::value('SELECT id FROM sav_products WHERE code = :c', ['c' => $code]);
        return $id ?: DB::insert('sav_products', ['code' => $code, 'name' => $name, 'product_type' => $type, 'is_active' => 1, 'calendar_days' => 365] + $extra);
    };
    // a preferred share capital open to the associate members only, with a maximum balance (picture 2)
    $f['pref'] = $mk('V71P', 'Paid Up Share Capital - Preferred V71', 'share_capital', ['liability_account_id' => $sc, 'par_value' => '100', 'share_class' => 'preferred',
        'eligible_types' => (string)$f['asi'], 'max_balance' => '1000']);
    // time deposits of 365 days (picture 3): open to the associate members only, its rate set up after the deposits were placed
    $td = ['liability_account_id' => acct('2310'), 'accrued_account_id' => acct('2320'), 'maturity_value' => 365, 'maturity_unit' => 'days'];
    $f['td'] = $mk('V71T', 'Time Deposit 365 Days V71', 'time_deposit', $td + ['opening_amount' => '50000', 'max_balance' => '400000', 'eligible_types' => (string)$f['asi']]);
    $f['td_future'] = $mk('V71F', 'Time Deposit V71 Later', 'time_deposit', $td);
    $f['td_one'] = $mk('V71O', 'Time Deposit V71 One Rate', 'time_deposit', $td);
    $f['td_none'] = $mk('V71N', 'Time Deposit V71 No Rate', 'time_deposit', $td);
    $f['td_terms'] = $mk('V71M', 'Time Deposit V71 Short', 'time_deposit', $td);
    $rate = fn(int $p, string $r, string $eff, array $more = []) => DB::insert('sav_product_rates', $more + ['product_id' => $p, 'amount_from' => '0', 'amount_to' => '999999999999.99',
        'term_from' => 0, 'term_to' => 0, 'effective_date' => $eff, 'rate' => $r, 'posting_method' => 'maturity']);
    $rate($f['td'], '5.2500', today());
    $rate($f['td_future'], '4.7500', date('Y-m-d', strtotime(today() . ' +10 days')));
    $rate($f['td_one'], '3.9000', '2020-01-01', ['amount_to' => '9999.99']);
    $rate($f['td_terms'], '3.0000', '2020-01-01', ['term_from' => 30, 'term_to' => 89]);
    $rate($f['td_terms'], '3.5000', '2020-01-01', ['term_from' => 90, 'term_to' => 179]);
    // the lists the imports read once a request are read again (products added): a check with the memo off forgets them
    Savings::resetProducts();
    CsvImports::$memo = false;
    LoanImport::$memo = false;
    CsvImports::check('savings', [], []);
    LoanImport::check([], []);
    ConsolidatedImport::reset();
    return $f;
}

/** A row of Import Savings or Import Time Deposits with every column */
function v71Row(string $kind, int $line, array $v): array
{
    $r = ['_line' => $line];
    foreach (CsvImports::cols($kind) as $k => $_) {
        $r[$k] = (string)($v[$k] ?? '');
    }
    return $r;
}

test('Version 71: Import Loans accepts an overpayment of interest (beyond the schedule and the past due interest) and of penalties; the principal paid may not be more than the principal loan', function () {
    Auth::actAs($GLOBALS['adminId']);
    $mid = newMember('Overpay', 'Alma');
    $no = (string)DB::value('SELECT member_no FROM members WHERE id = :id', ['id' => $mid]);
    $release = Coop::addMonths(today(), -4);
    $base = ['member_code' => $no, 'member_name' => 'Alma Overpay', 'loan_name' => '6', 'principal' => '6000', 'term' => '12 months', 'mode' => 'Monthly', 'amort_type' => 'Diminishing, equal amortization',
        'rate' => '18', 'release_date' => $release, 'principal_paid' => '1000', 'interest_paid' => '1301.05', 'penalties_paid' => '0', 'cut_off_date' => today()];
    $sched = Loans::schedule('6000', '18', '12', 'months', 'monthly', 'diminishing', 'equal_amortization', Coop::nthDue($release, 'monthly', 1));
    $over = Dec::sub('1301.05', $sched['total_interest'], 2);
    check(Dec::isPos($over), 'the interest paid (1,301.05) is more than the whole scheduled interest (' . $sched['total_interest'] . '), as on picture 1');
    [$c] = LoanImport::check([v40Loan(2, $base)], ['balancing_account' => '3900']);
    eq($c[0]['_errors'], [], 'no longer refused ("The interest paid ... is more than the scheduled interest")');
    $n = implode(' ', $c[0]['_notes']);
    check(str_contains($n, 'Overpayment of interest accepted: the interest paid (1,301.05) is ' . Dec::money($over) . ' more than the scheduled interest (' . Dec::money($sched['total_interest']) . ')')
        && str_contains($n, 'the principal balance is not reduced by it'), 'the note says so: ' . $n);
    $res = $c[0]['_res'];
    eq([$res['interest_over'], $res['principal_balance'], $res['interest_balance'], $res['pdi'], $res['pdi_charged']], [Dec::fix($over), '5000.00', '0.00', '0.00', Dec::fix($over)],
        'all the scheduled interest paid, the overpayment kept as interest paid; the principal balance from the principal paid only');
    $r = LoanImport::post([v40Loan(2, $base)], ['balancing_account' => '3900'], 'v71 loans.csv', 'loan.accounts');
    $loan = Loans::byNo($r['refs'][0]);
    eq([$loan['principal_balance'], $loan['interest_balance'], $loan['penalty_balance'], Dec::fix($loan['total_interest'])], ['5000.00', '0.00', $res['penalty_balance'], Dec::fix(Dec::add($sched['total_interest'], $over, 2))],
        'saved: principal 5,000.00 left, no interest left (the penalties of the principal in arrears as worked out); the loan\'s interest is the schedule\'s and the overpayment');
    $extra = DB::row('SELECT * FROM loan_schedule WHERE loan_id = :l AND principal = 0 AND due_date = :d', ['l' => $loan['id'], 'd' => today()]);
    eq([Dec::fix($extra['interest'] ?? '0'), Dec::fix($extra['interest_paid'] ?? '0'), (int)($extra['is_paid'] ?? 0)], [Dec::fix($over), Dec::fix($over), 1], 'the overpayment: an amortization of interest at the cut-off date, paid');
    eq((int)DB::value('SELECT COUNT(*) FROM loan_schedule WHERE loan_id = :l AND interest_paid < interest', ['l' => $loan['id']]), 0, 'every amortization\'s interest paid');
    $memo = (string)DB::value("SELECT memo FROM loan_txns WHERE loan_id = :l AND kind = 'pastdue'", ['l' => $loan['id']]);
    eq($memo, 'Former system: interest paid beyond the schedule ' . Dec::money($over), 'the ledger says what it is');
    eqm(Loans::dues($loan, today())['interest_due'], '0', 'no interest due');
    eqm(DB::value('SELECT SUM(debit) FROM journal_lines WHERE txn_id = :t', ['t' => $loan['release_txn_id']]), '5000.00', 'the import voucher carries the principal balance only (the interest was collected by the former system)');
    // Imported Records: the loan's terms read back and worked out again give the same balances
    $l = ImportedRecords::loan((int)$loan['id']);
    $t = ImportedRecords::loanTerms($l);
    eq([$t['interest_paid'], $t['past_due_interest'], $t['penalties_paid']], ['1301.05', '', '0.00'], 'Imported Records reads back the interest paid as it was given');
    $w = ImportedRecords::loanRebuild($l, $t);
    eq([$w['errors'] ?? [], $w['res']['principal_balance'] ?? null, $w['res']['interest_balance'] ?? null], [[], '5000.00', '0.00'], '...and works the loan out again the same (it can be corrected)');

    // a matured loan: more than the scheduled interest and the past due interest worked out
    $rel2 = Coop::addMonths(today(), -10);
    $b2 = ['principal' => '10000', 'term' => '6', 'mode' => 'monthly', 'release_date' => $rel2, 'principal_paid' => '4000', 'interest_paid' => '0'] + $base;
    [$c] = LoanImport::check([v40Loan(2, $b2)], ['balancing_account' => '3900']);
    $s2 = Loans::schedule('10000', '18', '6', 'months', 'monthly', 'diminishing', 'equal_amortization', Coop::nthDue($rel2, 'monthly', 1));
    $pdi = $c[0]['_res']['pdi_worked'];
    $paid = Dec::add(Dec::add($s2['total_interest'], $pdi, 2), '75', 2);
    [$c] = LoanImport::check([v40Loan(2, ['interest_paid' => $paid] + $b2)], ['balancing_account' => '3900']);
    eq([$c[0]['_errors'], $c[0]['_res']['interest_over'], $c[0]['_res']['pdi'], $c[0]['_res']['interest_balance']], [[], '75.00', '0.00', '0.00'],
        'a matured loan: 75.00 paid beyond the schedule and the past due interest (' . Dec::money($pdi) . '): accepted, nothing left of the interest');
    check(str_contains(implode(' ', $c[0]['_notes']), 'and the past due interest worked out (' . Dec::money($pdi) . ')'), '...the note names both');
    $r = LoanImport::post([v40Loan(2, ['interest_paid' => $paid] + $b2)], ['balancing_account' => '3900'], 'v71 loans 2.csv', 'loan.accounts');
    $loan2 = Loans::byNo($r['refs'][0]);
    eq([$loan2['principal_balance'], $loan2['interest_balance']], ['6000.00', '0.00'], '...saved: the principal unpaid, no interest left');
    check(str_starts_with((string)DB::value("SELECT memo FROM loan_txns WHERE loan_id = :l AND kind = 'pastdue'", ['l' => $loan2['id']]), 'Past due interest to ' . fdate(today()) . ', with interest paid beyond the schedule 75.00'),
        '...the ledger: the past due interest with the overpayment');

    // penalties: more than those worked out on the past-due amortizations
    $b3 = ['principal' => '10001', 'term' => '12', 'release_date' => Coop::addMonths(today(), -8), 'principal_paid' => '0', 'interest_paid' => '0'] + $base;
    [$c] = LoanImport::check([v40Loan(2, $b3)], ['balancing_account' => '3900']);
    $worked = $c[0]['_res']['penalty_worked'];
    check(Dec::isPos($worked), 'a past due loan: penalties worked out (' . $worked . ')');
    $penPaid = Dec::add($worked, '500', 2);
    [$c] = LoanImport::check([v40Loan(2, ['penalties_paid' => $penPaid] + $b3)], ['balancing_account' => '3900']);
    eq([$c[0]['_errors'], $c[0]['_res']['penalty_over'], $c[0]['_res']['penalty_balance']], [[], '500.00', '0.00'], 'penalties paid 500.00 beyond those worked out: accepted, none left');
    check(str_contains(implode(' ', $c[0]['_notes']), 'Overpayment of penalties accepted: the penalties paid (' . Dec::money($penPaid) . ') are 500.00 more than the penalties worked out (' . Dec::money($worked) . ')'), '...said under the row: ' . implode(' ', $c[0]['_notes']));
    $r = LoanImport::post([v40Loan(2, ['penalties_paid' => $penPaid] + $b3)], ['balancing_account' => '3900'], 'v71 loans 3.csv', 'loan.accounts');
    $loan3 = Loans::byNo($r['refs'][0]);
    eq([$loan3['penalty_balance'], Dec::fix(DB::value("SELECT SUM(penalty_dr) FROM loan_txns WHERE loan_id = :l AND kind = 'penalty'", ['l' => $loan3['id']])),
        Dec::fix(DB::value("SELECT SUM(penalty_cr) FROM loan_txns WHERE loan_id = :l AND kind = 'payment'", ['l' => $loan3['id']]))], ['0.00', Dec::fix($penPaid), Dec::fix($penPaid)], '...saved: charged and paid as the former system did');
    // penalties paid on a current loan (none worked out)
    [$c] = LoanImport::check([v40Loan(2, ['principal' => '6001', 'release_date' => date('Y-m-d', strtotime(today() . ' -20 days')), 'principal_paid' => '0', 'interest_paid' => '0', 'penalties_paid' => '250'] + $base)], ['balancing_account' => '3900']);
    eq([$c[0]['_errors'], $c[0]['_res']['penalty_balance']], [[], '0.00'], 'penalties paid on a current loan: accepted');
    check(str_contains(implode(' ', $c[0]['_notes']), 'Penalties paid accepted (250.00)'), '...said under the row: ' . implode(' ', $c[0]['_notes']));
    // the principal: an overpayment is refused
    [$c] = LoanImport::check([v40Loan(2, ['principal' => '6002', 'principal_paid' => '6002.01'] + $base)], ['balancing_account' => '3900']);
    eq([$c[0]['_errors'], $c[0]['_cells'][0] ?? []], [['The principal paid (6,002.01) is more than the principal loan (6,002.00): an overpayment of the principal is not taken. Check the principal paid.'], ['principal_paid', 'principal']],
        'only an overpayment of the principal is refused');
});

test('Version 71: the Consolidated Import takes a loan line with more interest paid than the schedule (picture 1); a loan or time deposit rate left blank shows filled in', function () {
    $f = v71Fixture();
    $rows = [
        v58Member('V71-001', 'Alviola', 'Artemia', ['cut_off_date' => $f['cut'], 'loan_name' => 'Regular Loan', 'loan_principal' => '6000.00', 'loan_term' => '12 months', 'loan_mode' => 'Monthly',
            'loan_amort_type' => 'Diminishing, equal amortization', 'loan_rate' => '18', 'loan_release_date' => Coop::addMonths(today(), -4), 'loan_principal_paid' => '1000.00',
            'loan_interest_paid' => '1301.05', 'loan_penalties_paid' => '0']),
        // a second loan with no rate: the product's, filled in
        ['loan_name' => 'Regular Loan', 'loan_principal' => '5000.00', 'loan_term' => '6 months', 'loan_mode' => 'Monthly', 'loan_amort_type' => 'Diminishing, equal amortization', 'loan_rate' => '',
            'loan_release_date' => Coop::addMonths(today(), -2), 'loan_principal_paid' => '0', 'loan_interest_paid' => '0', 'loan_penalties_paid' => '0'],
    ];
    $b = v56Read(v56Csv($rows), 'v71_loans.csv');
    $id = (int)$b['id'];
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $f['cut'], 'savings_txn_code' => 'INI', 'balancing_account' => '3900']);
    $sum = v56Check($id);
    $loans = array_values(v56Lines($id, 'loan'));
    eq([$loans[0]['errors'], $loans[1]['errors']], [[], []], 'both loan lines good');
    check(str_contains(implode(' ', $loans[0]['notes']), 'Overpayment of interest accepted: the interest paid (1,301.05)'), 'the overpayment of interest said under the line');
    check(str_contains($loans[0]['info'], 'interest 0.00'), '...no interest left at the cut-off: ' . strip_tags($loans[0]['info']));
    eq([(array)$loans[0]['filled'], (array)$loans[1]['filled']], [[], ['loan_rate' => '18']], 'the blank rate of the second loan shows the product\'s, 18, filled in (the first gives its own)');
    eq($loans[1]['values']['loan_rate'] ?? '', '', '...the value of the file stays blank');
    eq([$sum['bad'], $sum['ready']], [0, true], 'ready to save');
    $steps = v56Save($id);
    eq(end($steps)['done'], true, 'saved');
    $ln = DB::all("SELECT l.principal_balance, l.interest_balance, l.rate FROM loan_accounts l JOIN members m ON m.id = l.member_id WHERE m.member_no = 'V71-001' ORDER BY l.id");
    eq(array_map(fn($x) => [Dec::fix($x['principal_balance']), Dec::fix($x['interest_balance']), Dec::fix($x['rate'], 2)], $ln), [['5000.00', '0.00', '18.00'], ['5000.00', Dec::fix($ln[1]['interest_balance']), '18.00']],
        'the loan with the overpaid interest: 5,000.00 left, no interest; the other at the product\'s rate');
});

test('Version 71: a savings account whose product is not open to the member\'s type is opened by the import and its balance accepted (picture 2), above the maximum balance too; the Savings Account Center still refuses it', function () {
    $f = v71Fixture();
    $cap0 = gl(acct('3010'));
    $mid = newMember('Abletes', 'Irenea');
    $m = DB::row('SELECT * FROM members WHERE id = :id', ['id' => $mid]);
    eq((int)$m['member_type_id'], $f['reg'], 'a regular member');
    $rows = [v71Row('savings', 2, ['member_code' => $m['member_no'], 'member_name' => 'Irenea Abletes', 'savings_code' => 'V71P', 'amount' => '550.00', 'cut_off_date' => $f['cut'], 'savings_txn_code' => 'INI']),
        v71Row('savings', 3, ['member_code' => $m['member_no'], 'member_name' => 'Irenea Abletes', 'savings_code' => 'V71P', 'amount' => '1500.00', 'account_no' => 'V71-PREF-2', 'cut_off_date' => $f['cut'], 'savings_txn_code' => 'INI'])];
    [$c] = CsvImports::check('savings', $rows, ['savings_txn_code' => 'INI', 'cut_off_date' => $f['cut']]);
    eq([$c[0]['_errors'], $c[1]['_errors']], [[], []], 'not refused ("Product ... is not open to the member type of ...")');
    $note = 'Paid Up Share Capital - Preferred V71 is not open to the member type of ' . $m['member_no'] . ' (' . DB::value('SELECT name FROM member_types WHERE id = :t', ['t' => $f['reg']]) . ') on Savings & Deposit Products: the account is opened all the same, as the former system has it.';
    check(in_array($note, $c[0]['_notes'], true), 'the note: ' . implode(' ', $c[0]['_notes']));
    check(in_array('The balance is above the maximum balance of Paid Up Share Capital - Preferred V71 (1,000.00): it is taken as the former system has it.', $c[1]['_notes'], true), 'above the maximum balance: taken, with a note');
    check(str_contains($c[0]['_info'], 'a new account, Active'), '...a new account, Active');
    $out = CsvImports::post('savings', $rows, ['savings_txn_code' => 'INI', 'cut_off_date' => $f['cut']], 'v71 savings.csv', 'sav.accounts');
    $acc = DB::all('SELECT account_no, status, balance FROM sav_accounts WHERE member_id = :m AND product_id = :p ORDER BY id', ['m' => $mid, 'p' => $f['pref']]);
    eq(array_map(fn($a) => [$a['status'], Dec::fix($a['balance'])], $acc), [['active', '550.00'], ['active', '1500.00']], 'both accounts opened Active with their balances');
    eq($acc[1]['account_no'], 'V71-PREF-2', '...the second with its account no.');
    eq(count($out['refs'] ?? $out), 2, 'two accounts');
    // the Savings Account Center: a new account of the product is still for the member types it is open to
    refuses(fn() => Savings::open($mid, $f['pref'], null, today(), null, 'sav.accounts'), 'not open to this member type', 'the Savings Account Center still keeps the product to its member types');
    eq([Savings::openTo(Savings::product($f['pref']), $m), Savings::openTo(Savings::product($f['pref']), ['member_type_id' => $f['asi']]), Savings::openTo(['eligible_types' => ''], $m)], [false, true, true],
        'open to: the member types ticked (none ticked: all)');

    // the Consolidated Import (picture 2): a member of the file with a share capital not open to its type
    $rows = [
        v58Member('V71-011', 'Abobo', 'Eleno', ['cut_off_date' => $f['cut'], 'savings_code' => '03', 'savings_balance' => '6856.10']),
        ['savings_code' => 'V71P', 'savings_balance' => '550.00'],
        // the product by its name
        ['savings_code' => 'Paid Up Share Capital - Preferred V71', 'savings_balance' => '25.00', 'savings_account_no' => 'V71-PREF-11'],
    ];
    $b = v56Read(v56Csv($rows), 'v71_savings.csv');
    $id = (int)$b['id'];
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $f['cut'], 'savings_txn_code' => 'INI', 'balancing_account' => '3900']);
    $sum = v56Check($id);
    $sav = array_values(v56Lines($id, 'savings'));
    eq(array_map(fn($l) => $l['errors'], $sav), [[], [], []], 'the three savings lines good');
    check(str_contains(implode(' ', $sav[1]['notes']), 'is not open to the member type of V71-011') && str_contains(implode(' ', $sav[1]['notes']), 'the account is opened all the same'), '...the preferred share capital: opened all the same');
    check(str_contains($sav[1]['info'], 'a new account, Active'), '...a new account: ' . strip_tags($sav[1]['info']));
    eq([$sum['bad'], $sum['ready']], [0, true], 'ready');
    v56Save($id);
    $m11 = (int)DB::value("SELECT id FROM members WHERE member_no = 'V71-011'");
    eq(array_map(fn($a) => [$a['account_no'], $a['status'], Dec::fix($a['balance'])], DB::all('SELECT account_no, status, balance FROM sav_accounts WHERE member_id = :m AND product_id = :p ORDER BY id', ['m' => $m11, 'p' => $f['pref']]))[1] ?? null,
        ['V71-PREF-11', 'active', '25.00'], 'saved: the accounts opened with their balances');
    eqm(DB::value('SELECT SUM(balance) FROM sav_accounts WHERE member_id = :m AND product_id = :p', ['m' => $m11, 'p' => $f['pref']]), '575.00', '...550.00 and 25.00');

    // Opening Balances Import: the same
    $mid2 = newMember('Abobo', 'Analie');
    $no2 = (string)DB::value('SELECT member_no FROM members WHERE id = :id', ['id' => $mid2]);
    $ob = CoopImport::parse("member_no,product,balance,opened_on\n" . $no2 . ",V71P,300,2020-01-01\n");
    $chk = CoopImport::check('savings', $ob, $f['cut']);
    eq($chk['ok'], true, 'Opening Balances Import: the file is good');
    CoopImport::run('savings', $ob, $f['cut'], null, 'v71 ob.csv', 'coop.import');
    eq(array_map(fn($a) => [$a['status'], Dec::fix($a['balance'])], DB::all('SELECT status, balance FROM sav_accounts WHERE member_id = :m AND product_id = :p', ['m' => $mid2, 'p' => $f['pref']])), [['active', '300.00']],
        '...the account opened with its balance (it stopped at saving before)');
    // the share capital account credited with every balance taken: 550.00 + 1,500.00, 6,856.10 + 550.00 + 25.00, 300.00
    eqm(Dec::sub($cap0, gl(acct('3010')), 2), '9781.10', 'the share capital account credited with the balances of the accounts opened');
    eqm(DB::value('SELECT SUM(balance) FROM sav_accounts WHERE product_id = :p', ['p' => $f['pref']]), Dec::add(Dec::add('2050', '575', 2), '300', 2), '...the preferred share capital accounts hold them');
});

test('Version 71: a time deposit with no interest rate takes the rate set up on its product, filled in (picture 3); taken for any member type and outside the minimum and maximum placement', function () {
    $f = v71Fixture();
    $td0 = gl(acct('2310'));
    $mid = newMember('Diaz', 'Benita');
    $m = DB::row('SELECT * FROM members WHERE id = :id', ['id' => $mid]);
    $td = fn(int $line, array $v) => v71Row('time_deposits', $line, $v + ['member_code' => $m['member_no'], 'member_name' => 'Benita Diaz', 'td_term' => '365', 'amount' => '100000.00',
        'date_opened' => $f['deposited'], 'maturity_date' => $f['matures'], 'product' => 'V71T', 'savings_txn_code' => 'INI']);
    $rows = [$td(2, ['certificate_no' => 'V71-TD-1']), $td(3, ['amount' => '20000.00']), $td(4, ['amount' => '500000.00']), $td(5, ['product' => 'V71F', 'amount' => '100001']),
        $td(6, ['product' => 'V71O', 'amount' => '100002']), $td(7, ['product' => 'V71N']), $td(8, ['product' => 'V71M']), $td(9, ['rate' => '6.1', 'amount' => '100003'])];
    [$c] = CsvImports::check('time_deposits', $rows, ['post_date' => $f['cut'], 'savings_txn_code' => 'INI', 'product' => '']);
    eq([$c[0]['_errors'], $c[0]['rate']], [[], '5.25'], 'no rate given: the rate of the product, 5.25, filled in (no longer "No interest rate is set up ... enter the rate")');
    $n = implode(' ', $c[0]['_notes']);
    check(str_contains($n, 'No rate given: the interest rate set up on Time Deposit 365 Days V71 (Savings & Deposit Products), 5.25 % a year, in effect from ' . fdate(today()) . ', after the date deposited.'),
        '...its rate set up after the date deposited is taken, and said: ' . $n);
    check(str_contains($n, 'Time Deposit 365 Days V71 is not open to the member type of ' . $m['member_no']), '...not open to the member\'s type: taken all the same');
    check(str_contains($c[0]['_info'], '365 days at 5.25 %'), '...365 days at 5.25 %: ' . strip_tags($c[0]['_info']));
    eq([$c[1]['_errors'], $c[2]['_errors']], [[], []], 'under the minimum and above the maximum placement: taken');
    check(str_contains(implode(' ', $c[1]['_notes']), 'The principal is under the minimum placement of Time Deposit 365 Days V71 (50,000.00): it is taken as the former system has it.'), '...under the minimum: said');
    check(str_contains(implode(' ', $c[2]['_notes']), 'The principal is above the maximum placement of Time Deposit 365 Days V71 (400,000.00): it is taken as the former system has it.'), '...above the maximum: said');
    eq([$c[3]['_errors'], $c[3]['rate']], [[], '4.75'], 'a product whose rate is set up to take effect later only: that rate');
    check(str_contains(implode(' ', $c[3]['_notes']), '4.75 % a year, set up to take effect on ' . fdate(date('Y-m-d', strtotime(today() . ' +10 days'))) . '.'), '...said');
    eq([$c[4]['_errors'], $c[4]['rate']], [[], '3.9'], 'a product with one rate (not for this principal): its one rate');
    // (version 72: the message says the date deposited, and the dates the rates take effect)
    eq($c[5]['_errors'], ['No interest rate for the time deposit of 100,000.00 for 365 days, deposited on ' . fdate($f['deposited']) . ': Time Deposit V71 No Rate has no interest rate on Savings & Deposit Products. Set its rate there, or enter the rate.'],
        'a product with no rate at all: in red, said why');
    eq($c[6]['_errors'], ['No interest rate of Time Deposit V71 Short is set up for 100,000.00 for 365 days, deposited on ' . fdate($f['deposited']) . ' (its rates: 3 % for 0.00 and over, 30 to 89 days, from 01/01/2020; 3.5 % for 0.00 and over, 90 to 179 days, from 01/01/2020): add the rate on Savings & Deposit Products, or enter the rate.'],
        'no rate of the product for the term: in red, its rates named');
    eq([$c[7]['_errors'], $c[7]['rate'], Dec::fix($c[7]['_rate'], 4)], [[], '6.1', '6.1000'], 'a rate given is kept');
    // saved: the rate of the product on the placement
    $ok = [$rows[0], $rows[1], $rows[2]];
    $out = CsvImports::post('time_deposits', $ok, ['post_date' => $f['cut'], 'savings_txn_code' => 'INI', 'product' => ''], 'v71 td.csv', 'sav.td');
    $p = DB::all('SELECT p.*, a.status AS astatus FROM td_placements p JOIN sav_accounts a ON a.id = p.account_id WHERE a.member_id = :m ORDER BY p.id', ['m' => $mid]);
    eq(array_map(fn($x) => [Dec::fix($x['principal']), Dec::fix($x['rate'], 2), (int)$x['term_days'], $x['status'], $x['astatus']], $p),
        [['100000.00', '5.25', 365, 'active', 'active'], ['20000.00', '5.25', 365, 'active', 'active'], ['500000.00', '5.25', 365, 'active', 'active']], 'placed Active at the product\'s rate, for 365 days, whatever their principal');
    eq($p[0]['certificate_no'], 'V71-TD-1', '...with the certificate no. of the file');
    // Imported Records: a correction with no rate takes the product's rate the same way
    $t = ImportedRecords::td((int)$p[0]['id']);
    $n2 = ImportedRecords::tdTerms($t, ['principal' => '100000', 'accrued_interest' => '0', 'term' => '365', 'rate' => '']);
    eq([$n2['rate'], $n2['rate_note']], ['5.2500', 'the product\'s rate, in effect from ' . fdate(today()) . ', after the date deposited'], 'Imported Records: no rate, the product\'s');
    // a placement at the counter: the product's limits and member types still hold
    refuses(fn() => TimeDeposits::place($mid, $f['td'], '20000', 365, today(), ['kind' => 'cash', 'cash_account_id' => $GLOBALS['adminCash']], [], 'sav.td'), 'minimum placement', 'a placement at the counter: the minimum placement still holds');
    eqm(Dec::sub($td0, gl(acct('2310')), 2), '620000.00', 'Time Deposits credited with the three principals (100,000.00 + 20,000.00 + 500,000.00)');
});

test('Version 71: the Consolidated Import fills the blank time deposit rate with the product\'s (picture 3), the term from the maturity date; shown in the cell, typed over, saved', function () {
    $f = v71Fixture();
    $rows = [
        v58Member('V71-021', 'Bagares', 'Corazon', ['cut_off_date' => $f['cut'], 'td_principal' => '100000.00', 'td_date_deposited' => $f['deposited'], 'td_maturity_date' => $f['matures'],
            'td_product' => 'V71T']),
        ['td_principal' => '381223.43', 'td_date_deposited' => $f['deposited'], 'td_maturity_date' => $f['matures'], 'td_product' => 'Time Deposit 365 Days V71', 'td_certificate_no' => 'V71-TD-21'],
    ];
    $b = v56Read(v56Csv($rows), 'v71_td.csv');
    $id = (int)$b['id'];
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $f['cut'], 'savings_txn_code' => 'INI', 'balancing_account' => '3900']);
    $sum = v56Check($id);
    $tds = array_values(v56Lines($id, 'td'));
    eq([$tds[0]['errors'], $tds[1]['errors']], [[], []], 'both time deposits good (no longer "No interest rate is set up ...")');
    // (version 72: the blank term is the product's, 365 days, not the days between the dates)
    eq([(array)$tds[0]['filled'], (array)$tds[1]['filled']], [['td_rate' => '5.25', 'td_term' => '365 days'], ['td_rate' => '5.25', 'td_term' => '365 days']], 'the blank rate shows the product\'s, 5.25, and the term 365 days, filled in');
    eq([$tds[0]['values']['td_rate'] ?? '', $tds[0]['values']['td_term'] ?? ''], ['', ''], '...the values of the file stay blank');
    check(str_contains($tds[0]['info'], '365 days at 5.25 %'), '...365 days at 5.25 %: ' . strip_tags($tds[0]['info']));
    check(str_contains(implode(' ', $tds[0]['notes']), 'No rate given: the interest rate set up on Time Deposit 365 Days V71 (Savings & Deposit Products), 5.25 % a year'), '...said under the line');
    // typed over: the rate of the line; blank again: the product's again
    $r = ConsolidatedImport::edit(ConsolidatedImport::batch($id), $tds[1]['id'], 'td_rate', '6');
    $x = array_values(array_filter($r['lines'], fn($l) => $l['id'] === $tds[1]['id']))[0];
    eq([(array)$x['filled'], $x['errors']], [['td_term' => '365 days'], []], 'a rate typed: no longer filled in');
    check(str_contains($x['info'], '365 days at 6 %'), '...the rate typed: ' . strip_tags($x['info']));
    $r = ConsolidatedImport::edit(ConsolidatedImport::batch($id), $tds[1]['id'], 'td_rate', '6.5');
    $r = ConsolidatedImport::edit(ConsolidatedImport::batch($id), $tds[1]['id'], 'td_rate', '');
    $x = array_values(array_filter($r['lines'], fn($l) => $l['id'] === $tds[1]['id']))[0];
    eq((array)$x['filled'], ['td_rate' => '5.25', 'td_term' => '365 days'], 'cleared: the product\'s rate filled in again');
    eq([$sum['bad'], $sum['ready']], [0, true], 'ready');
    v56Save($id);
    $p = DB::all("SELECT p.principal, p.rate, p.term_days, p.certificate_no FROM td_placements p JOIN sav_accounts a ON a.id = p.account_id JOIN members m ON m.id = a.member_id WHERE m.member_no = 'V71-021' ORDER BY p.id");
    eq(array_map(fn($x) => [Dec::fix($x['principal']), Dec::fix($x['rate'], 2), (int)$x['term_days']], $p), [['100000.00', '5.25', 365], ['381223.43', '5.25', 365]], 'saved at the product\'s rate, 365 days');
    eq($p[1]['certificate_no'], 'V71-TD-21', '...with the certificate no. of the file');
    $saved = array_values(v56Lines($id, 'td', 'saved'));
    eq((array)$saved[0]['filled'], ['td_rate' => '5.25', 'td_term' => '365 days'], 'a saved line still shows what was filled in');
});
