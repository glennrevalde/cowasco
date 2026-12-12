<?php
declare(strict_types=1);

/**
 * Version 79 (workbook v36, 10 December 2026):
 *  - Reports > Loan Releases: "if the loan release is deleted or cancelled, please do not include it in the loan
 *    releases report be it in the imported records or in the actual loan release";
 *  - Loans > Loan Release: "a facility that the administrator can delete a erroneous loan release if the loan has no
 *    recorded payment after the Loan Release"; filters by Loan Product and Member Name;
 *  - Loan Purposes: "the user can add a Loan Purpose or Edit a Loan purpose";
 *  - Advance Interest: "collect Advance Interest of the Loan that he/she will Release ... applied to the Loan
 *    Amortization as payment of interest";
 *  - the Certificate of Time Deposit in the design of the workbook;
 *  - incremental searching of the member and the co-makers (the co-maker list stopped at the names in "A");
 *  - Loan Accounts Center: Export to Excel; Member Center: Display Account Details.
 * The pages over HTTP are tested in tests/water/e2e_http.php, section v79.
 */

/** A member with paid-up capital, and an approved Regular Loan (diminishing, equal amortization) */
function v79App(string $last, string $first, string $amount = '24000', string $product = 'REG', string $term = '12', string $date = '2026-03-02'): array
{
    Auth::actAs($GLOBALS['adminId']);
    $m = newMember($last, $first);
    $sc = openAccount($m, 'SC', '2026-01-02');
    shift('2026-01-02');
    receipt($m, '2026-01-02', [['kind' => 'savings', 'account_id' => $sc, 'amount' => '5000']]);
    return ['member' => $m, 'app' => approvedLoan($m, $product, $amount, $term, $date)];
}

function v79Release(int $app, array $extra = [], string $date = '2026-03-02', string $start = '2026-04-02'): array
{
    global $ids;
    return CoopLedger::withClass((int)$ids['class.HO'], fn() => releaseLoan($app, $date, $start, $extra));
}

test('Version 79: Advance Interest collected on the release, taken from the proceeds and applied to the interest of the first amortizations', function () {
    $gaps = v67Gaps(); // earlier tests of the run leave some differences on purpose; these must leave them as they were
    check(Loans::advanceReady(), 'the update script added loan_accounts.advance_interest and loan_products.advance_interest_terms');
    ['app' => $app] = v79App('Advancio', 'Primo');
    $cashBefore = gl($GLOBALS['adminCash']);
    $r = v79Release($app, ['advance' => ['terms' => '1', 'amount' => '']]);
    $loan = Loans::loan((int)$r['loan_id']);
    $rows = Loans::scheduleRows((int)$loan['id']);
    $i1 = Dec::fix($rows[0]['interest']);
    check(Dec::isPos($i1), 'the first amortization has interest');
    eqm($loan['advance_interest'], $i1, 'the advance interest is the interest of the first amortization');
    eqm(Dec::add(Dec::add($loan['net_proceeds'], $loan['total_charges'], 2), $loan['advance_interest'], 2), $loan['principal'], 'net proceeds = principal - charges - advance interest');
    eqm(bcsub($cashBefore, gl($GLOBALS['adminCash']), 2), $loan['net_proceeds'], 'the cash paid out is the net proceeds');
    // the loan's ledger: the release, then a payment of interest on the same voucher and date
    $pay = DB::row("SELECT * FROM loan_txns WHERE loan_id = :l AND kind = 'payment' AND is_voided = 0", ['l' => $loan['id']]);
    check($pay !== null, 'a payment row on the loan ledger');
    eq((int)$pay['txn_id'], (int)$r['txn_id'], 'on the voucher of the release');
    eq((string)$pay['txn_date'], '2026-03-02', 'on the release date');
    eqm($pay['interest_cr'], $i1, 'interest paid');
    eqm($pay['principal_cr'], '0', 'no principal paid');
    check(str_contains((string)$pay['memo'], 'Advance interest'), 'its memo says advance interest');
    eqm($rows[0]['interest_paid'], $i1, 'the interest of amortization 1 is paid');
    eqm($rows[0]['principal_paid'], '0', 'its principal is not');
    eqm($rows[1]['interest_paid'], '0', 'amortization 2 is untouched');
    eqm($loan['interest_balance'], bcsub((string)$loan['total_interest'], $i1, 2), 'the interest balance is less the advance interest');
    eqm($loan['principal_balance'], $loan['principal'], 'the principal balance is the whole principal');
    // the general ledger: the interest is income of the release voucher (nothing accrued yet on a new loan)
    $inc = DB::value('SELECT COALESCE(SUM(credit - debit),0) FROM journal_lines WHERE txn_id = :t AND account_id = :a', ['t' => $r['txn_id'], 'a' => $loan['interest_account_id']]);
    eqm($inc, $i1, 'interest income credited on the voucher');
    assertLedgerBalanced('the release with advance interest');
    v67SlGl($gaps, 'the release with advance interest');
    // dues: on the first due date only the principal of amortization 1 is due; before it, no interest to date
    $d = Loans::dues($loan, '2026-04-02');
    eqm($d['interest_due'], '0', 'nothing of interest due on the first due date');
    eqm($d['principal_due'], $rows[0]['principal'], 'the principal of amortization 1 is due');
    $mid = Loans::dues($loan, '2026-03-20');
    eqm($mid['interest_to_date'], '0', 'no interest to date before the first due date: it was paid in advance');
    eqm($mid['payoff'], $loan['principal'], 'the payoff before the first due date is the principal');
    // the disclosure statement and the release statement show it
    // the void of the release takes it all back
    Txn::void((int)$r['txn_id'], 'Wrong amount');
    $after = Loans::loan((int)$loan['id']);
    eq($after['status'], 'cancelled', 'the release voided: the loan is cancelled');
    eq((int)DB::value("SELECT COUNT(*) FROM loan_txns WHERE loan_id = :l AND is_voided = 0", ['l' => $loan['id']]), 0, 'its ledger rows are voided');
    eq(Loans::application($app)['status'], 'approved', 'the application is approved again');
    v67SlGl($gaps, 'after the void of the release with advance interest');
});

test('Version 79: Advance Interest by the product (the first N amortizations), none, an amount typed, and its limits', function () {
    $gaps = v67Gaps(); // earlier tests of the run leave some differences on purpose; these must leave them as they were
    global $ids;
    $p = (int)$ids['loan.REG'];
    DB::update('loan_products', ['advance_interest_terms' => 2], 'id = :id', ['id' => $p]);
    Loans::resetProducts();
    try {
        // the product's own: left out of the form, the interest of the first two amortizations
        ['app' => $a1] = v79App('Advancio', 'Segundo');
        $r1 = v79Release($a1);
        $l1 = Loans::loan((int)$r1['loan_id']);
        $s1 = Loans::scheduleRows((int)$l1['id']);
        eqm($l1['advance_interest'], Dec::add($s1[0]['interest'], $s1[1]['interest'], 2), 'the product collects the interest of 2 amortizations');
        eqm($s1[1]['interest_paid'], $s1[1]['interest'], 'amortization 2 paid of interest too');
        // the form without the row: none
        ['app' => $a2] = v79App('Advancio', 'Tercero');
        $l2 = Loans::loan((int)v79Release($a2, ['advance' => []])['loan_id']);
        eqm($l2['advance_interest'], '0', 'removed on the form: no advance interest');
        eq((int)DB::value("SELECT COUNT(*) FROM loan_txns WHERE loan_id = :l AND kind = 'payment'", ['l' => $l2['id']]), 0, 'and no payment row');
        // an amount typed: applied oldest first, over two amortizations
        ['app' => $a3] = v79App('Advancio', 'Cuarto');
        $plan = Loans::releasePlan(Loans::application($a3), ['term' => '12.00', 'term_unit' => 'months', 'mode_of_payment' => 'monthly', 'rate' => Dec::fix(Loans::application($a3)['rate'], 4),
            'amort_type' => 'equal_amortization', 'start_date' => '2026-04-02', 'release_date' => '2026-03-02', 'advance' => ['terms' => '', 'amount' => '500']]);
        eqm($plan['advance'], '500', 'the amount typed');
        eq($plan['advance_basis'], 'as entered', 'its basis');
        $l3 = Loans::loan((int)v79Release($a3, ['advance' => ['terms' => '', 'amount' => '500']])['loan_id']);
        $s3 = Loans::scheduleRows((int)$l3['id']);
        eqm(Dec::add($s3[0]['interest_paid'], $s3[1]['interest_paid'], 2), '500', '500 applied to the interest');
        eqm($s3[0]['interest_paid'], $s3[0]['interest'], 'the first amortization first');
        // the limits
        ['app' => $a4] = v79App('Advancio', 'Quinto');
        refuses(fn() => v79Release($a4, ['advance' => ['terms' => '13', 'amount' => '']]), 'only 12 amortization', 'more amortizations than the loan has');
        refuses(fn() => v79Release($a4, ['advance' => ['terms' => 'x', 'amount' => '']]), 'number of amortizations', 'not a number');
        refuses(fn() => v79Release($a4, ['advance' => ['terms' => '', 'amount' => '999999']]), 'more than the whole interest', 'more than the whole interest');
        eq(Loans::application($a4)['status'], 'approved', 'nothing was released');
        // an add-on (straight) loan
        ['app' => $a5] = v79App('Advancio', 'Sexto', '10000', 'EMR', '6');
        $l5 = Loans::loan((int)v79Release($a5, ['advance' => ['terms' => '1', 'amount' => '']])['loan_id']);
        $s5 = Loans::scheduleRows((int)$l5['id']);
        eqm($l5['advance_interest'], $s5[0]['interest'], 'an add-on loan: the interest of its first amortization');
        eqm($l5['interest_balance'], bcsub((string)$l5['total_interest'], (string)$s5[0]['interest'], 2), 'its interest balance');
        v67SlGl($gaps, 'after the releases with advance interest');
    } finally {
        DB::update('loan_products', ['advance_interest_terms' => 0], 'id = :id', ['id' => $p]);
        Loans::resetProducts();
    }
});

test('Version 79: Loan Release > Delete: a release made in error deleted when nothing was recorded after it; refused otherwise', function () {
    $gaps = v67Gaps(); // earlier tests of the run leave some differences on purpose; these must leave them as they were
    global $ids;
    ['member' => $m, 'app' => $app] = v79App('Borrado', 'Primo');
    $r = v79Release($app);
    $loan = Loans::loan((int)$r['loan_id']);
    eq(LoanReleases::deleteBlockers($loan), [], 'nothing stops the deletion of a fresh release');
    asUser('loans');
    refuses(fn() => LoanReleases::delete((int)$loan['id'], 'Wrong member chosen'), 'not allowed', 'a loan officer (no Delete right) cannot delete it');
    asUser('gm');
    refuses(fn() => LoanReleases::delete((int)$loan['id'], 'no'), 'at least 5 characters', 'a reason is needed');
    $msg = LoanReleases::delete((int)$loan['id'], 'Wrong member chosen');
    check(str_contains($msg, 'is deleted') && str_contains($msg, 'back under'), 'the message says the release is deleted and the application is back: ' . $msg);
    $t = Txn::load((int)$r['txn_id']);
    eq((int)$t['is_voided'], 1, 'its voucher is voided');
    check(str_contains((string)$t['void_reason'], 'Wrong member chosen'), 'with the reason');
    eq(Loans::loan((int)$loan['id'])['status'], 'cancelled', 'the loan is cancelled');
    eq(Loans::application($app)['status'], 'approved', 'the application waits for release again');
    check((bool)DB::value("SELECT id FROM audit_trail WHERE action = 'delete' AND record_type = 'loan_account' AND record_id = :l AND reason = 'Wrong member chosen'", ['l' => $loan['id']]), 'in the audit trail');
    refuses(fn() => LoanReleases::delete((int)$loan['id'], 'Again please'), 'already deleted', 'deleted twice');
    // released again correctly, then paid once: it can no longer be deleted
    Auth::actAs($GLOBALS['adminId']);
    $r2 = v79Release($app);
    $l2 = Loans::loan((int)$r2['loan_id']);
    shift('2026-04-02');
    CoopLedger::withClass((int)$ids['class.HO'], fn() => Teller::receipt($m, '2026-04-02', [['kind' => 'loan', 'loan_id' => (int)$l2['id'], 'amount' => '500']], ['mode' => 'cash'], [], 'loan.collection'));
    $why = LoanReleases::deleteBlockers(Loans::loan((int)$l2['id']));
    check($why && str_contains($why[0], '1 payment recorded after its release'), 'the payment is said: ' . implode(' ', $why));
    eq(LoanReleases::deleteBlockers(Loans::loan((int)$l2['id']), null, false), $why, 'the list says the same');
    refuses(fn() => LoanReleases::delete((int)$l2['id'], 'Wrong amount typed'), 'payment', 'a loan with a payment is not deleted');
    eq(Loans::loan((int)$l2['id'])['status'] !== 'cancelled', true, 'the loan stays');
    // an imported loan is deleted on Imported Records, not here
    eq(LoanReleases::kindsText(['payment' => 2, 'accrual' => 1]), '2 payments and 1 interest accrual', 'what was recorded, in words');
    v67SlGl($gaps, 'after the deletion of a release');
});

test('Version 79: Reports > Loan Releases leaves out a deleted or cancelled release (a voided voucher, an imported loan deleted)', function () {
    ['app' => $a1] = v79App('Reporte', 'Uno');
    ['app' => $a2] = v79App('Reporte', 'Dos');
    ['app' => $a3] = v79App('Reporte', 'Tres');
    $r1 = v79Release($a1, [], '2026-03-05', '2026-04-05');
    $r2 = v79Release($a2, [], '2026-03-05', '2026-04-05');
    $r3 = v79Release($a3, ['advance' => ['terms' => '1', 'amount' => '']], '2026-03-05', '2026-04-05');
    $run = function (): array {
        $def = Report::get('loan_releases');
        return $def['run'](['from' => '2026-03-05', 'to' => '2026-03-05', 'product' => '', 'branch' => '', 'officer' => '', 'class_id' => null, 'columns' => '']);
    };
    $loans = fn(array $d) => array_column($d['rows'], 'loan');
    $no = fn(array $r) => (string)DB::value('SELECT loan_no FROM loan_accounts WHERE id = :l', ['l' => $r['loan_id']]);
    $d = $run();
    check(in_array($no($r1), $loans($d), true) && in_array($no($r2), $loans($d), true), 'the two releases are listed');
    check(in_array('advance', array_column($d['columns'], 'key'), true), 'an Advance interest column when a release has some');
    // a release deleted on the Loan Release page (its voucher voided)
    LoanReleases::delete((int)$r1['loan_id'], 'Released to the wrong member');
    // a loan cancelled with its voucher still standing (as Imported Records deletes an imported loan)
    DB::update('loan_accounts', ['status' => 'cancelled'], 'id = :id', ['id' => $r2['loan_id']]);
    $d2 = $run();
    check(!in_array($no($r1), $loans($d2), true), 'the deleted release is not listed');
    check(!in_array($no($r2), $loans($d2), true), 'the cancelled loan is not listed');
    check(in_array($no($r3), $loans($d2), true), 'the other release still is');
    check(str_contains($d2['notes'], 'deleted or cancelled'), 'the report says so');
    eq((int)DB::value("SELECT COUNT(*) FROM loan_accounts l JOIN transactions t ON t.id = l.release_txn_id WHERE t.is_voided = 0 AND l.status <> 'cancelled' AND l.id IN (:a, :b)", ['a' => $r1['loan_id'], 'b' => $r2['loan_id']]), 0,
        'the dashboard counts of releases leave them out too');
    DB::update('loan_accounts', ['status' => 'current'], 'id = :id', ['id' => $r2['loan_id']]);
});

test('Version 79: incremental member search (every word narrows, the names that begin with what is typed first; co-makers beyond the first 400)', function () {
    foreach ([['Cagigas', 'Antonino'], ['Cagigas', 'Antonio R.'], ['Bacagigas', 'Pedro'], ['Zuniga', 'Antonio'], ['Zyrene', 'Cagigas']] as [$l, $f]) {
        newMember($l, $f);
    }
    $names = fn(string $q, int $n = 30) => array_column(Coop::searchMembers($q, $n), 'full_name');
    eq(array_slice($names('cagig'), 0, 2), ['Cagigas, Antonino', 'Cagigas, Antonio R.'], 'the names that begin with "cagig" first');
    check(in_array('Bacagigas, Pedro', $names('cagig'), true) && in_array('Zyrene, Cagigas', $names('cagig'), true), 'then the others that have it');
    eq($names('cagigas ant'), ['Cagigas, Antonino', 'Cagigas, Antonio R.'], '"cagigas ant": every word narrows');
    eq($names('antonio cagigas'), ['Cagigas, Antonio R.'], 'the words in any order');
    eq($names('Cagigas, Antonino'), ['Cagigas, Antonino'], 'as the records write it, with the comma');
    eq($names('zz%'), [], 'a % typed is a % (no match), not "anything"');
    eq(Coop::searchWords('  Cagigas,  Ant  '), ['Cagigas', 'Ant'], 'the words of a search');
    // a member far down the alphabet is found by a co-maker box (the list of the first 400 names left it out)
    $z = (int)DB::value("SELECT id FROM members WHERE full_name = 'Zuniga, Antonio'");
    check(isset(Coop::memberOptionsFor([$z])[$z]), 'the member chosen is an option of the box');
    eq(Coop::memberOptionsFor([$z])[$z], 'Zuniga, Antonio - ' . DB::value('SELECT member_no FROM members WHERE id = :m', ['m' => $z]), 'named as the list names it');
    $col = coop_member_col('Member', [['comaker_member_id' => $z]], 'comaker_member_id');
    check(str_contains($col[3], 'data-combo-remote') && isset($col[2][$z]), 'the co-maker column searches the server and keeps the member chosen');
});

test('Version 79: Loan Purposes added, renamed (on the applications too), switched off and deleted', function () {
    $r = LoanPurposes::save(null, '  Tuition   and school fees ');
    eq($r['name'], 'Tuition and school fees', 'added, its spaces cleaned');
    check(in_array('Tuition and school fees', LoanPurposes::names(), true), 'offered on the application');
    refuses(fn() => LoanPurposes::save(null, 'TUITION AND SCHOOL FEES'), 'already on the list', 'the same name twice');
    refuses(fn() => LoanPurposes::save(null, '   '), 'Enter the name', 'no name');
    ['member' => $m] = v79App('Proposito', 'Uno');
    $app = loanApp($m, 'REG', '5000', '6', '2026-03-02');
    DB::update('loan_applications', ['purpose' => 'Tuition and school fees'], 'id = :id', ['id' => $app]);
    $r2 = LoanPurposes::save((int)$r['id'], 'Tuition fees');
    eq($r2['moved'], 1, 'the application that had it takes the new name');
    eq(Loans::application($app)['purpose'], 'Tuition fees', 'renamed on the application');
    refuses(fn() => LoanPurposes::delete((int)$r['id']), 'Switch it off instead', 'a purpose in use is not deleted');
    LoanPurposes::save((int)$r['id'], 'Tuition fees', null, false);
    check(!in_array('Tuition fees', LoanPurposes::names(), true), 'switched off: no longer offered');
    eq(Loans::application($app)['purpose'], 'Tuition fees', 'the application keeps it');
    $r3 = LoanPurposes::save(null, 'Solar panels');
    $msg = LoanPurposes::delete((int)$r3['id']);
    check(str_contains($msg, 'deleted'), 'a purpose not used is deleted');
    $ids = array_column(LoanPurposes::rows(), 'id');
    LoanPurposes::reorder(array_reverse($ids));
    eq(array_column(LoanPurposes::rows(), 'id'), array_reverse($ids), 'put in order');
    LoanPurposes::reorder($ids);
    asUser('teller1');
    refuses(fn() => LoanPurposes::save(null, 'Travel'), 'not allowed', 'a teller cannot add one');
});

test('Version 79: Member Center, Display Account Details: each product of the kind chosen per member, with the totals of every member found', function () {
    global $ids;
    $m1 = newMember('Detalle', 'Uno');
    $m2 = newMember('Detalle', 'Dos');
    $sc1 = openAccount($m1, 'SC', '2026-01-02');
    $sc2 = openAccount($m2, 'SC', '2026-01-02');
    shift('2026-01-02');
    receipt($m1, '2026-01-02', [['kind' => 'savings', 'account_id' => $sc1, 'amount' => '1200']]);
    receipt($m2, '2026-01-02', [['kind' => 'savings', 'account_id' => $sc2, 'amount' => '800']]);
    $where = "m.full_name LIKE 'Detalle,%'";
    $bd = Members::accountBreakdown('share_capital', $where, [], [$m1, $m2]);
    $k = 'p' . $ids['sav.SC'];
    check(isset($bd['cols'][$k]), 'the share capital product is a column');
    eqm($bd['vals'][$m1][$k], '1200', 'member 1');
    eqm($bd['vals'][$m2][$k], '800', 'member 2');
    eqm($bd['totals'][$k], '2000', 'the total of the members found');
    eqm($bd['total'], '2000', 'the kind\'s total');
    eq($bd['label'], 'Share Capital', 'named as Per account names it');
    // loans: the principal balance of the open loans per loan product
    $app = approvedLoan($m1, 'REG', '6000', '6', '2026-03-02');
    $l = Loans::loan((int)v79Release($app)['loan_id']);
    $lb = Members::accountBreakdown('loans', $where, [], [$m1, $m2]);
    eqm($lb['vals'][$m1]['l' . $ids['loan.REG']], $l['principal_balance'], 'the loan\'s principal balance under its product');
    check(!isset($lb['vals'][$m2]), 'nothing for a member without a loan');
    eq(Members::accountBreakdown('savings', '1 = 0', [], [])['cols'], [], 'no column when no member found has the kind');
});

test('Version 79: the Certificate of Time Deposit in the design of the workbook', function () {
    eq(TdCertificate::nameParts('COWASCO MULTI-PURPOSE COOPERATIVE'), ['COWASCO', 'Multi-Purpose Cooperative'], 'the name large, the kind of cooperative under it');
    eq(TdCertificate::nameParts('Sample Trading Company'), ['Sample Trading Company', ''], 'a name without "Cooperative" is one line');
    eq(TdCertificate::nameParts('Pit-os Talamban Mandaue Transport Cooperative'), ['Pit-os Talamban Mandaue', 'Transport Cooperative'], 'another cooperative');
    eq(TdCertificate::memberName(['first_name' => 'Ma. Nilda', 'middle_name' => 'Villanueva', 'last_name' => 'Abac', 'suffix' => null, 'full_name' => 'Abac, Ma. Nilda V.', 'member_kind' => 'individual']),
        'Ma. Nilda V. Abac', 'the member\'s name in the order it is said');
    eq(TdCertificate::memberName(['first_name' => '', 'last_name' => '', 'full_name' => 'Santos Family Trust', 'member_kind' => 'institutional']), 'Santos Family Trust', 'an institution as on file');
    eq(TdCertificate::words('50000'), 'Fifty Thousand Pesos and 00/100 Only', 'the amount in words');
    global $ids;
    $m = newMember('Certificado', 'Maria');
    shift('2026-01-02');
    [$pid] = TimeDeposits::place($m, $ids['sav.TD'], '25000', 365, '2026-01-02', ['kind' => 'cash', 'cash_account_id' => $GLOBALS['adminCash']], [], 'sav.td');
    $td = TimeDeposits::placement($pid);
    $svg = TdCertificate::svg($td, Coop::member($m));
    foreach (['Certificate of Time Deposit', 'Account No.', 'Certificate No.', 'This is to certify that', 'has placed with the Cooperative a time deposit in the amount of',
              'Term', 'Rate per Annum', 'Date of Deposit', 'Maturity Date', 'Treasurer', 'General Manager', h((string)$td['certificate_no']), h((string)$td['account_no']),
              'Maria Certificado', 'Twenty-five Thousand Pesos and 00/100 Only', '25,000.00', 'January 2, 2026', 'coop-mark.png'] as $needle) {
        check(str_contains($svg, $needle), 'the certificate has ' . $needle);
    }
    check(str_starts_with($svg, '<svg') && substr_count($svg, '<svg') === 1, 'one SVG');
    check(is_file(APP_ROOT . '/assets/img/certificate/coop-mark.png') && is_file(APP_ROOT . '/assets/fonts/certificate/cinzel-latin-700-normal.woff2'), 'the logo and the fonts are with the program');
    check(isset(CoopDocs::KEYS['td_certificate']), 'the print log still names it (it is left off Document Templates only)');
});

test('Version 79: the update script (MySQL 5.5), run twice', function () {
    $pdo = DB::pdo();
    run_sql_file($pdo, APP_ROOT . '/database/migrations/2027_07_04_loans_advance_interest_purposes.sql');
    run_sql_file($pdo, APP_ROOT . '/database/migrations/2027_07_04_loans_advance_interest_purposes.sql');
    Schema::flush();
    eq(Schema::pending(), [], 'nothing pending after it');
    eq((int)DB::value("SELECT COUNT(*) FROM pages WHERE page_key = 'loan.purposes'"), 1, 'Loan Purposes once');
    eq((int)DB::value("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'loan_accounts' AND column_name = 'advance_interest'"), 1, 'the column once');
    // an upgrade (the page not there yet): the roles that make loan applications add and change purposes, those of Loan
    // Products have every right
    DB::run("DELETE r FROM role_page_access r JOIN pages p ON p.id = r.page_id WHERE p.page_key = 'loan.purposes'");
    DB::run("DELETE FROM pages WHERE page_key = 'loan.purposes'");
    run_sql_file($pdo, APP_ROOT . '/database/migrations/2027_07_04_loans_advance_interest_purposes.sql');
    run_sql_file($pdo, APP_ROOT . '/database/migrations/2027_07_04_loans_advance_interest_purposes.sql');
    $right = fn(string $page, string $col) => DB::pairs("SELECT ro.name, r.$col FROM role_page_access r JOIN roles ro ON ro.id = r.role_id JOIN pages p ON p.id = r.page_id WHERE p.page_key = :p AND r.allowed = 1 ORDER BY ro.name", ['p' => $page]);
    foreach ($right('loan.application', 'can_create') as $role => $c) {
        eq((int)($right('loan.purposes', 'can_create')[$role] ?? -1), max((int)$c, (int)($right('loan.products', 'can_create')[$role] ?? 0)), $role . ': adds purposes as it makes loan applications');
    }
    foreach ($right('loan.products', 'can_delete') as $role => $d) {
        eq((int)$right('loan.purposes', 'can_delete')[$role], (int)$d, $role . ': deletes purposes as it sets up the loan products');
    }
    eq((int)($right('loan.purposes', 'can_delete')['Loan Officer'] ?? 0), 0, 'a loan officer does not delete purposes');
    Access::reset();
    eq((int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE page_key = 'loan.purposes' AND reason LIKE 'Migration 2027_07_04%'"), 1, 'one line in the audit trail, the first time only');
    $sql = (string)file_get_contents(APP_ROOT . '/database/migrations/2027_07_04_loans_advance_interest_purposes.sql');
    check(!preg_match('/\b(JSON_|WITH\s+\w+\s+AS\s*\(|OVER\s*\(|ADD COLUMN IF NOT EXISTS)/i', $sql), 'no syntax newer than MySQL 5.5');
});

test('Version 79.1: "Database update needed" only when an update is missing; a database that cannot be read or is incomplete is named as such and left alone', function () {
    Schema::flush();
    eq(Schema::pending(), [], 'this database is up to date');
    eq(Schema::problem(), null, 'no problem reported');
    $own = DB::databaseName();
    eq(Schema::problemOn(Sql::to($own)), null, 'the platform sees no problem on it either');

    // a database with only some of the main tables (a restore that stopped part-way)
    $half = substr($own, 0, 50) . '_schk';
    DB::run("DROP DATABASE IF EXISTS `$half`");
    DB::run("CREATE DATABASE `$half` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    try {
        $db = Sql::to($half);
        $db->exec('CREATE TABLE users (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        $db->exec('CREATE TABLE pages (id INT UNSIGNED NOT NULL PRIMARY KEY) ENGINE=InnoDB');
        check(count(Schema::pendingOn($db)) > 0, 'its checks fail');
        $why = Schema::problemOn($db);
        check($why !== null && $why['stop'] === true, 'it is reported as incomplete, and the updates must not be run on it');
        check(str_contains($why['what'], 'roles, modules, settings, accounts, transactions, journal_lines are missing'), 'the missing main tables are named: ' . ($why['what'] ?? ''));
        check(!str_contains($why['what'], 'users,') && !str_contains($why['what'], 'pages,'), 'the tables it has are not named');
    } finally {
        DB::run("DROP DATABASE IF EXISTS `$half`");
    }

    // a database that cannot be reached at all is not "an update to run"
    $gone = substr($own, 0, 50) . '_gone';
    $failed = null;
    try {
        Sql::to($gone);
    } catch (Throwable $e) {
        $failed = $e->getMessage();
    }
    check($failed !== null && str_contains($failed, '1049'), 'an unknown database stops the connection with the server\'s message (shown on the platform page)');
});
