<?php
declare(strict_types=1);

/**
 * The importer changes of version 72 (Members & Others > Consolidated Import), asked in the conversation:
 *  - a bill balance cell that is blank or zero makes no line (the review says how many were left out);
 *  - a blank billing type is worked out from the bill code: the water bill's code is a water bill (Post Billing),
 *    made an unpaid water bill of the former system (billing period FORMER-<bill date>) and collected at the cashier;
 *    a code a recurring plan bills, Recurring; with installments left, Installment; any other code, One-Time;
 *  - the bill code names are matched in any capitals and spacing;
 *  - the "no interest rate" message of a time deposit names the date deposited (and the dates the rates take effect);
 *  - a blank time deposit term is the product's term, not the days between the dates;
 *  - a line dated after the cut-off date of the page is refused (version 73: a line's own later cut-off date is
 *    taken with a note; a bill dated after the cut-off is refused).
 * The page is checked over HTTP (tests/water/e2e_http.php, section v72).
 */
require_once APP_ROOT . '/water/common/importReviewHelpers.php';
require_once APP_ROOT . '/water/common/billBalanceUploadHelpers.php';
require_once APP_ROOT . '/water/common/billingPeriodHelpers.php';
require_once APP_ROOT . '/water/common/readingHelpers.php';

/** The products, water account and dates of the version 72 tests (made once) */
function v72Fixture(): array
{
    static $f = null;
    if ($f !== null) {
        return $f;
    }
    Auth::actAs($GLOBALS['adminId']);
    $f56 = v56Fixture();
    $f = ['fee' => $f56['fee'], 'class' => $f56['class'], 'cut' => date('Y-m-d', strtotime(today() . ' -5 days')), 'release' => Coop::addMonths(today(), -6),
        'water_code' => (string)DB::value('SELECT code FROM bill_codes WHERE code_id = :c', ['c' => $GLOBALS['wt']['code']])];
    // time deposits of 365 days whose rate is for exactly 365 days; one with no term; one whose rates are for short terms
    $td = ['liability_account_id' => acct('2310'), 'accrued_account_id' => acct('2320'), 'maturity_value' => 365, 'maturity_unit' => 'days', 'is_active' => 1, 'calendar_days' => 365];
    $mk = function (string $code, string $name, array $extra) use ($td) {
        $id = (int)DB::value('SELECT id FROM sav_products WHERE code = :c', ['c' => $code]);
        return $id ?: DB::insert('sav_products', ['code' => $code, 'name' => $name, 'product_type' => 'time_deposit'] + $extra + $td);
    };
    $f['td365'] = $mk('V72Y', 'Time Deposit 365 Days V72', []);
    $f['tdnone'] = $mk('V72N', 'Time Deposit V72 No Term', ['maturity_value' => 0]);
    $f['tdshort'] = $mk('V72S', 'Time Deposit V72 Short', []);
    $rate = fn(int $p, string $r, array $more = []) => DB::insert('sav_product_rates', $more + ['product_id' => $p, 'amount_from' => '0', 'amount_to' => '999999999999.99',
        'term_from' => 0, 'term_to' => 0, 'effective_date' => '2020-01-01', 'rate' => $r, 'posting_method' => 'maturity']);
    $rate($f['td365'], '5.5000', ['term_from' => 365, 'term_to' => 365]);
    $rate($f['tdnone'], '4.2500');
    $rate($f['tdshort'], '3.0000', ['term_from' => 30, 'term_to' => 89]);
    $rate($f['tdshort'], '3.5000', ['term_from' => 90, 'term_to' => 179]);
    Savings::resetProducts();
    CsvImports::$memo = false;
    LoanImport::$memo = false;
    CsvImports::check('savings', [], []);
    LoanImport::check([], []);
    ConsolidatedImport::reset();
    return $f;
}

/** A file of the Consolidated Import read, its page's values set and checked; returns [batch id, summary] */
function v72File(array $rows, string $name, string $cut): array
{
    $b = v56Read(v56Csv($rows), $name);
    $id = (int)$b['id'];
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $cut, 'savings_txn_code' => 'INI', 'balancing_account' => '3900', 'class_id' => (string)v72Fixture()['class']]);
    return [$id, v56Check($id)];
}

test('Version 72: a bill balance cell that is blank or zero makes no line of the Consolidated Import (either layout); the review says how many were left out', function () {
    $f = v72Fixture();
    $rows = [
        // one row per member: a recurring balance of 0, a one-time balance, a share capital balance shown as a dash
        v58Member('V72-001', 'Alcaraz', 'Lorna', ['cut_off_date' => $f['cut'], 'water_account_no' => 'V72-W001', 'recurring_balance' => '0', 'recurring_code' => 'V55 GARBAGE FEE',
            'one_time_balance' => '1500.00', 'one_time_code' => $f['fee'], 'share_capital_balance' => '-']),
        // rows under the member: a zero balance, a billing type with no balance, a negative balance, "P 0.00"
        ['bill_charge_code' => $f['fee'], 'bill_balance' => '0.00'],
        ['bill_type' => 'One-Time', 'bill_charge_code' => $f['fee'], 'bill_balance' => ''],
        ['bill_charge_code' => $f['fee'], 'bill_balance' => '-25.00'],
        ['bill_charge_code' => $f['fee'], 'bill_balance' => '₱ 0.00'],
    ];
    [$id, $sum] = v72File($rows, 'v72_zero.csv', $f['cut']);
    $bills = array_values(v56Lines($id, 'bill'));
    eq(count($bills), 2, 'two bill lines: the one-time balance of 1,500.00 and the negative one (the blank and zero balances make none)');
    eq([$bills[0]['values']['bill_balance'] ?? '', $bills[1]['values']['bill_balance'] ?? ''], ['1500.00', '-25.00'], '...their balances');
    eq($bills[0]['errors'], [], 'the one-time balance good');
    eq($bills[1]['errors'], ['The balance must be more than zero (a paid bill has no balance to upload).'], 'a negative balance is still a line in red (it is not a zero)');
    eq($sum['skipped_bills'], 5, 'the review counts the 5 bill balances left out (0, a dash, 0.00, blank, P 0.00)');
    eq(ConsolidatedImport::fields()['bill_balance']['hint'], 'The amount still unpaid. Blank or zero: no line is made (nothing unpaid on that bill).', 'the column says so');
});

test('Version 72: a blank billing type is worked out from the bill code (the water bill\'s code is a Water Bill of Post Billing; a recurring plan\'s code Recurring; with installments, Installment; else One-Time), shown filled in; the codes matched in any capitals and spacing', function () {
    $f = v72Fixture();
    $d1 = date('Y-m-d', strtotime($f['cut'] . ' -1 day'));
    $rows = [
        v58Member('V72-011', 'Bacani', 'Teofilo', ['cut_off_date' => $f['cut'], 'water_account_no' => 'V72-W011']),
        ['bill_charge_code' => ' water  bill ', 'bill_balance' => '845.50'],                                   // a: the water bill's code, in other capitals and spacing
        ['bill_charge_code' => 'v55 garbage fee', 'bill_balance' => '120.00'],                                  // b: a code an active recurring plan bills
        ['bill_charge_code' => 'V55  CONNECTION   FEE', 'bill_balance' => '1500.00', 'bill_installments' => '3'], // c: with installments left
        ['bill_charge_code' => 'V55 NO PLAN', 'bill_balance' => '300.00'],                                      // d: any other code
        ['bill_charge_code' => 'NO SUCH CODE', 'bill_balance' => '50.00'],                                      // e: not a bill code
        ['bill_balance' => '60.00'],                                                                            // f: neither a type nor a code
        ['bill_type' => 'Water Bill', 'bill_charge_code' => 'V55 NO PLAN', 'bill_balance' => '10.00'],          // g: a water bill of another code
        ['bill_type' => 'One-Time', 'bill_charge_code' => 'Water Bill', 'bill_balance' => '10.00'],             // h: the water bill's code as a one-time bill
        ['bill_type' => 'water bill', 'bill_balance' => '210.25', 'bill_date' => $d1],                          // i: a water bill with no code, another date
        ['bill_charge_code' => 'WATER BILL', 'bill_balance' => '5.00'],                                         // j: a second water bill on the date of a
    ];
    [$id, $sum] = v72File($rows, 'v72_types.csv', $f['cut']);
    $l = array_values(v56Lines($id, 'bill'));
    eq(count($l), 10, 'a line for each bill balance');
    $errs = array_map(fn($x) => $x['errors'], $l);
    eq([$errs[0], $errs[1], $errs[2], $errs[3], $errs[8]], [[], [], [], [], []], 'the water bill, the recurring, installment and one-time balances and the water bill with no code: good');
    eq(array_map(fn($x) => (array)$x['filled'], [$l[0], $l[1], $l[2], $l[3], $l[8]]),
        [['bill_type' => 'Water Bill'], ['bill_type' => 'Recurring'], ['bill_type' => 'Installment'], ['bill_type' => 'One-Time'], ['bill_charge_code' => $f['water_code']]],
        'the billing type worked out shows in its blank cell (the water bill\'s code in the blank cell of a water bill)');
    eq([$l[0]['values']['bill_type'] ?? '', $l[0]['values']['bill_charge_code'] ?? ''], ['', 'water  bill'], '...the values of the file are kept as they are (the spaces inside too)');
    check(in_array('Billing type Water Bill, worked out from the charge category ' . $f['water_code'] . ' (the water bill\'s code, billed by Post Billing).', $l[0]['notes'], true), 'said under the line: ' . implode(' | ', $l[0]['notes']));
    check(in_array('Billing type Recurring, worked out from the charge category V55 GARBAGE FEE (a recurring plan bills it).', $l[1]['notes'], true), '...recurring: ' . implode(' | ', $l[1]['notes']));
    check(in_array('Billing type Installment, worked out from the charge category V55 CONNECTION FEE (installments left or a payment mode is given).', $l[2]['notes'], true), '...installment');
    check(in_array('Billing type One-Time, worked out from the charge category V55 NO PLAN (no recurring plan bills it).', $l[3]['notes'], true), '...one-time');
    check((bool)array_filter($l[0]['notes'], fn($n) => str_starts_with($n, 'Water bill of 845.50, dated ' . bbu_date($f['cut']) . ', due ' . bbu_date($f['cut']) . ', in the billing period FORMER-' . str_replace('-', '', $f['cut']))),
        'the water bill: in the billing period of the former system of its date');
    check(str_contains($l[0]['info'], 'Water Bill, ' . $f['water_code']), '...Water Bill: ' . strip_tags($l[0]['info']));
    eq($errs[4], ['No charge category NO SUCH CODE in Bill Codes: the billing type cannot be worked out from it. Correct the charge category, or choose the billing type.'], 'a code that is not a bill code: in red');
    eq($errs[5], ['Choose the billing type: Recurring, Installment, One-Time, Fixed Share Capital or Water Bill, or give the charge category to work it out from.'], 'no type and no code: in red');
    eq($errs[6], ['A water bill\'s charge category is the water bill\'s code, ' . $f['water_code'] . ', not V55 NO PLAN.'], 'a water bill of another code: in red');
    eq($errs[7], ['The bill code Water Bill is the water bill\'s: its balances are water bills (Post Billing), not one-time bills. Choose the billing type Water Bill.'], 'the water bill\'s code as a one-time bill: in red, the way said');
    // version 73: a second water bill of the account on one date is another bill of that day (the file as it is)
    $cut8 = str_replace('-', '', $f['cut']);
    eq($errs[9], [], 'two water bills of one account on one date: good (version 73)');
    check(in_array('Line ' . $l[0]['line'] . ' has a water bill of this account dated ' . bbu_date($f['cut']) . ' too: this one is another bill of that day, in the billing period FORMER-' . $cut8 . '-2.', $l[9]['notes'], true),
        '...another bill of that day, in its own billing period FORMER-<date>-2: ' . implode(' | ', $l[9]['notes']));
    $cols = array_column(ConsolidatedImport::columns(ConsolidatedImport::batch($id), 'bill'), 'options', 'key');
    check(in_array(['Water Bill', 'Water Bill (Post Billing)'], $cols['bill_type'], true), 'the billing types of the review: Water Bill (Post Billing) among them');
    eq(ConsolidatedImport::fields()['bill_type']['req'], false, 'the billing type is no longer needed (worked out from the charge category)');

    // the lines in red removed: saved
    foreach ([4, 5, 6, 7] as $i) {
        ConsolidatedImport::remove(ConsolidatedImport::batch($id), $l[$i]['id']);
    }
    $sum = v56Check($id);
    eq([$sum['bad'], $sum['ready']], [0, true], 'ready to save');
    v56Save($id);
    $acct = (int)DB::value("SELECT pkey FROM water_accounts WHERE account_number = 'V72-W011'");
    $wb = DB::all('SELECT br.*, bp.bp_code, bp.status AS pstatus, bp.start_date, bp.end_date FROM bill_readings br JOIN bill_periods bp ON bp.period_id = br.period_id WHERE br.member_id = :a ORDER BY br.amount_due DESC', ['a' => $acct]);
    eq(array_map(fn($x) => [Dec::fix($x['amount_due']), $x['billing_date'], (int)$x['is_billed'], (int)$x['is_paid'], (int)$x['consumption'], $x['bp_code'], $x['pstatus']], $wb),
        [['845.50', $f['cut'], 1, 0, 0, 'FORMER-' . str_replace('-', '', $f['cut']), 'closed'], ['210.25', $d1, 1, 0, 0, 'FORMER-' . str_replace('-', '', $d1), 'closed'],
         ['5.00', $f['cut'], 1, 0, 0, 'FORMER-' . $cut8 . '-2', 'closed']],
        'saved: three posted water bills of the account, unpaid, no reading, each in a closed billing period of the former system of its date (the second of a day in FORMER-<date>-2)');
    eq([$wb[0]['start_date'], $wb[0]['end_date']], [$f['cut'] . ' 00:00:00', $f['cut'] . ' 23:59:00'], '...the period is the bill date');
    $post = WaterPosting::byEvent(WaterPosting::eventKey('water', (int)$wb[0]['reading_id']));
    eq([(int)WaterPosting::billArAccount('water', (int)$wb[0]['reading_id']), Dec::fix($post['amount'] ?? '0'), (string)$wb[0]['billing_journal_voucher_id']],
        [$GLOBALS['wt']['ar'], '845.50', (string)$post['txn_id']], '...its invoice: the A/R of the water bill\'s code, 845.50');
    $clearing = WaterPosting::legacyClearingAccount();
    eqm(DB::value('SELECT SUM(credit) FROM journal_lines WHERE txn_id = :t AND account_id = :a', ['t' => $post['txn_id'], 'a' => $clearing]), '845.50', '...credited to the legacy water balances clearing account (an opening balance, not income)');
    eq(DB::column("SELECT billing_type FROM water_balance_upload_lines WHERE water_account_id = :a ORDER BY line_no", ['a' => $acct]), ['water', 'recurring', 'installment', 'one_time', 'water', 'water'],
        'the upload of the balances lists them with their billing types');
    // the Statement of Account lists them as water bills of the former system
    $soa = array_values(array_map(fn($i) => [$i['type'], $i['description'], $i['detail'], $i['balance']], array_filter(isoa_open_invoices(DB::pdo(), [$acct], today()), fn($i) => $i['type'] === 'water')));
    sort($soa);
    eq($soa,
        [['water', 'Water bill of the former system', 'Unpaid at the cut-off, billing period FORMER-' . str_replace('-', '', $d1), '210.25'],
         ['water', 'Water bill of the former system', 'Unpaid at the cut-off, billing period FORMER-' . $cut8, '845.50'],
         ['water', 'Water bill of the former system', 'Unpaid at the cut-off, billing period FORMER-' . $cut8 . '-2', '5.00']],
        'the Statement of Account lists the three water bills of the former system');
    // collected at the cashier as any water bill
    $c = wt_collect($acct, [['type' => 'water', 'id' => (int)$wb[0]['reading_id'], 'payment_amount' => '845.50']], today());
    check(!empty($c['receipt_no']), 'collected at Collections (Cashier): receipt ' . ($c['receipt_no'] ?? ''));
    eq([(int)DB::value('SELECT is_paid FROM bill_readings WHERE reading_id = :r', ['r' => $wb[0]['reading_id']]), Dec::fix(DB::value('SELECT amount_paid FROM bill_readings WHERE reading_id = :r', ['r' => $wb[0]['reading_id']]))],
        [1, '845.50'], '...the water bill paid');
    // the Bill Accounts Center lists it as a water bill of its period
    $ba = array_map(fn($r) => [$r['description'], $r['detail'], Dec::fix($r['balance']), $r['state']], BillAccounts::rows(BillAccounts::filters(['status' => 'all', 'type' => 'water', 'q' => 'V72-W011'])));
    sort($ba);
    $want = [['Water bill of the former system', 'period FORMER-' . str_replace('-', '', $d1), '210.25', 'overdue'], ['Water bill of the former system', 'period FORMER-' . $cut8, '0.00', 'paid'],
        ['Water bill of the former system', 'period FORMER-' . $cut8 . '-2', '5.00', DB::value("SELECT CASE WHEN due_date < CURDATE() THEN 'overdue' ELSE 'unpaid' END FROM bill_readings WHERE member_id = :a AND amount_due = 5", ['a' => $acct])]];
    sort($want);
    eq($ba, $want, 'the Bill Accounts Center lists the water bills of the former system, one paid');
});

test('Version 72: a water bill of the former system is never a previous reading; a billing period of this program may cover its date; the same water bill is not imported twice; an account\'s unpaid water bills on file are noted', function () {
    $f = v72Fixture();
    $pdo = DB::pdo();
    // an account with a reading of September (period 1) and its bill unpaid
    $acct = wt_account(972001, 'Cabrera', 'Nilo', null);
    [$r1] = wt_bill($acct, 12);
    $pres = (int)DB::value('SELECT pres_reading FROM bill_readings WHERE reading_id = :r', ['r' => $r1]);
    $common = ['bill_date' => $f['cut'], 'due_date' => '', 'recurring_code' => '', 'installment_code' => '', 'one_time_code' => '', 'installments' => '1', 'payment_mode' => 'Monthly'];
    $line = v55Line(1, ['account_no' => 'W972001', 'charge_code' => 'Water Bill', 'balance' => '400.00', 'bill_date' => $f['cut']]);
    $c = bbu_check($pdo, [$line], $common, ['water' => true, 'infer' => true]);
    eq($c[0]['_errors'], [], 'a water bill balance of the account: good');
    check(in_array('Account W972001 has 1 unpaid water bill on file (' . bbu_money(DB::value('SELECT amount_due FROM bill_readings WHERE reading_id = :r', ['r' => $r1])) . ', the last dated 10/01/2026): make sure this balance is not one of them.', $c[0]['_notes'], true),
        'the unpaid water bill on file is noted: ' . implode(' | ', $c[0]['_notes']));
    // the page of Upload Bill Balances itself still takes no water bill
    $plain = bbu_check($pdo, [$line], $common);
    eq($plain[0]['_errors'], ['Choose the billing type: Recurring, Installment, One-Time or Fixed Share Capital.'], 'Upload Bill Balances itself: no billing type worked out, no water bill (as before)');
    $up = bbu_post($pdo, [$line], $common, $f['class'], (int)$GLOBALS['adminId'], 'v72 water.csv', ['water' => true, 'infer' => true]);
    eq([$up['count'], $up['by_type']['water'] ?? null], [1, [1, 400.0]], 'recorded: one water bill');
    $former = (int)DB::value("SELECT reading_id FROM bill_readings br JOIN bill_periods bp ON bp.period_id = br.period_id WHERE br.member_id = :a AND bp.bp_code LIKE 'FORMER-%'", ['a' => $acct]);
    check($former > 0, 'the water bill of the former system made');
    $again = bbu_check($pdo, [$line], $common, ['water' => true, 'infer' => true]);
    check(in_array('Account W972001 already has a water bill of the former system dated ' . bbu_date($f['cut']) . ' (WTR-' . DB::value('SELECT global_ref_number FROM bill_readings WHERE reading_id = :r', ['r' => $former]) . ', 400.00, billing period FORMER-' . str_replace('-', '', $f['cut']) . '): this file was saved before. Remove this line, or change the bill date.', $again[0]['_errors'], true),
        'the same water bill again: refused (' . implode(' | ', $again[0]['_errors']) . ')');
    $u = bbu_upload($pdo, (int)$up['upload_id']);
    eq([$u['lines'][0]['billing_type'], $u['lines'][0]['bill_status'], $u['lines'][0]['open']], ['water', 'unpaid', 400.0], 'Upload Bill Balances shows the upload\'s water bill, unpaid');
    eq(bbu_type_label('water'), 'Water Bill', '...as a Water Bill');

    // billing periods of this program: one covering the date of the former system's bill (allowed), one after it
    $d = $f['cut'];
    $p2 = bp_insert($pdo, date('Y-m-d', strtotime($d . ' -1 day')) . ' 12:00:00', date('Y-m-d', strtotime($d . ' +1 day')) . ' 11:59:00', (int)$GLOBALS['adminId'], date('Y-m-d H:i:s'));
    check($p2 > 0, 'a billing period of this program over the date of the former system\'s water bill is made (that period does not count as an overlap)');
    $twice = '';
    try {
        bp_insert($pdo, date('Y-m-d', strtotime($d . ' -1 day')) . ' 12:00:00', date('Y-m-d', strtotime($d . ' +1 day')) . ' 11:59:00', (int)$GLOBALS['adminId'], date('Y-m-d H:i:s'));
    } catch (RuntimeException $e) {
        $twice = $e->getMessage();
    }
    check(str_contains($twice, 'overlaps billing period'), '...a second over it is refused as before: ' . $twice);
    $p3 = bp_insert($pdo, date('Y-m-d', strtotime($d . ' +1 day')) . ' 12:00:00', date('Y-m-d', strtotime($d . ' +30 days')) . ' 11:59:00', (int)$GLOBALS['adminId'], date('Y-m-d H:i:s'));
    $period3 = DB::row('SELECT * FROM bill_periods WHERE period_id = :p', ['p' => $p3]);
    eq([getPreviousReading($pdo, $acct, $p3), wr_derive_previous_reading($pdo, $acct, $period3)['reading']], [(float)$pres, $pres],
        'the previous reading of the next period is September\'s (' . $pres . '), not the former system\'s water bill (no reading)');
    DB::run('DELETE FROM bill_periods WHERE period_id IN (' . $p2 . ', ' . $p3 . ')');

    // Imported Records: the water bill of the former system listed, corrected (its invoice posted again) and deleted
    $lineId = (int)DB::value('SELECT line_id FROM water_balance_upload_lines WHERE upload_id = :u', ['u' => $up['upload_id']]);
    $rec = ImportedRecords::bill($lineId);
    eq([$rec['type_label'], $rec['amount_now'], $rec['paid'], $rec['deleted'], $rec['lock']], ['Water', '400.00', '0.00', false, null], 'Imported Records: a Water bill of 400.00, unpaid, that can be corrected');
    $listed = ImportedRecords::list('water', ImportedRecords::filters('water', ['q' => 'W972001']), 1);
    eq([(int)$listed['total'], $listed['rows'][0]['type_label'] ?? null], [1, 'Water'], '...listed among the water bills (not among the deleted)');
    $r = ImportedRecords::saveBill($lineId, '450.00', '', '', 'The former system ledger says 450.00');
    eq([Dec::fix(DB::value('SELECT amount_due FROM bill_readings WHERE reading_id = :r', ['r' => $former])), (string)ImportedRecords::bill($lineId)['amount_now']], ['450.00', '450.00'], 'corrected to 450.00: ' . $r['message']);
    eqm(DB::value("SELECT SUM(t.total) FROM water_postings w JOIN transactions t ON t.id = w.txn_id WHERE w.source_type = 'water_bill' AND w.source_id = :r AND w.status = 'posted' AND t.is_voided = 0", ['r' => (string)$former]), '450.00',
        '...its invoice posted again for 450.00 (the first voided)');
    ImportedRecords::deleteBill($lineId, 'Brought in twice by mistake');
    eq([(string)DB::value('SELECT bill_lifecycle_status FROM bill_readings WHERE reading_id = :r', ['r' => $former]), ImportedRecords::bill($lineId)['deleted']], ['deleted', true], 'deleted: the water bill marked deleted, its invoice voided');
    eqm(DB::value("SELECT COUNT(*) FROM water_postings w JOIN transactions t ON t.id = w.txn_id WHERE w.source_type = 'water_bill' AND w.source_id = :r AND t.is_voided = 0", ['r' => (string)$former]), '0', '...no live invoice left');
});

test('Version 72: a blank time deposit term is the product\'s term (not the days between the dates), the rate looked up for it; the "no interest rate" message names the date deposited', function () {
    $f = v72Fixture();
    $mid = newMember('Dacanay', 'Perla');
    $no = (string)DB::value('SELECT member_no FROM members WHERE id = :id', ['id' => $mid]);
    $td = fn(int $line, array $v) => v71Row('time_deposits', $line, $v + ['member_code' => $no, 'member_name' => 'Perla Dacanay', 'amount' => '100000.00', 'savings_txn_code' => 'INI',
        'product' => 'V72Y', 'date_opened' => '2023-06-01', 'maturity_date' => '2024-06-01']);
    // 06/01/2023 to 06/01/2024 is 366 days (February 29, 2024): the product's term, 365 days, has a rate; 366 days has none
    $rows = [$td(2, []), $td(3, ['maturity_date' => '']), $td(4, ['product' => 'V72N']), $td(5, ['product' => 'V72S']), $td(6, ['td_term' => '366'])];
    [$c] = CsvImports::check('time_deposits', $rows, ['post_date' => $f['cut'], 'savings_txn_code' => 'INI', 'product' => '']);
    eq([$c[0]['_errors'], $c[0]['td_term'], $c[0]['rate'], $c[0]['maturity_date']], [[], '365 days', '5.5', '2024-06-01'], 'no term given: the product\'s, 365 days, and its rate for 365 days (5.5); the maturity date given kept');
    $n = implode(' | ', $c[0]['_notes']);
    check(str_contains($n, 'No term given: the term of Time Deposit 365 Days V72 (Savings & Deposit Products), 365 days.'), '...said: ' . $n);
    check(str_contains($n, 'A term of 365 days (the product\'s) from 06/01/2023 ends on 05/31/2024; the maturity date given (06/01/2024) is kept: 366 days.'), '...and the day more to the maturity date given');
    check(str_contains($c[0]['_info'], '366 days at 5.5 %'), '...the interest to the maturity date given: ' . strip_tags($c[0]['_info']));
    eq([$c[1]['_errors'], $c[1]['td_term'], $c[1]['maturity_date']], [[], '365 days', '2024-05-31'], 'no term and no maturity date: the product\'s term and the maturity date from it');
    eq([$c[2]['_errors'], $c[2]['td_term'], $c[2]['rate']], [[], '366', '4.25'], 'a product with no term: the days from the date deposited to the maturity date, as before');
    check(str_contains(implode(' | ', $c[2]['_notes']), 'No term given and Time Deposit V72 No Term has no term on Savings & Deposit Products: the days from the date deposited to the maturity date, 366.'), '...said');
    eq($c[3]['_errors'], ['No interest rate of Time Deposit V72 Short is set up for 100,000.00 for 365 days, deposited on 06/01/2023 (its rates: 3 % for 0.00 and over, 30 to 89 days, from 01/01/2020; 3.5 % for 0.00 and over, 90 to 179 days, from 01/01/2020): add the rate on Savings & Deposit Products, or enter the rate.'],
        'no rate for the term: the message names the date deposited and the date each rate takes effect');
    eq([$c[4]['_errors'], $c[4]['td_term'], $c[4]['rate']], [[], '366', '5.5'], 'a term of 366 days given: kept; no tier for it, the product\'s one rate (as in version 71)');
    check(str_contains(implode(' | ', $c[4]['_notes']), '5.5 % a year, its one rate.'), '...said');
    // saved: the term of the product, the maturity date of the file
    CsvImports::post('time_deposits', [$rows[0]], ['post_date' => $f['cut'], 'savings_txn_code' => 'INI', 'product' => ''], 'v72 td.csv', 'sav.td');
    $p = DB::row('SELECT t.* FROM td_placements t JOIN sav_accounts a ON a.id = t.account_id WHERE a.member_id = :m', ['m' => $mid]);
    eq([$p['term_label'], (int)$p['term_days'], $p['maturity_date'], Dec::fix($p['rate'], 2)], ['365 days', 366, '2024-06-01', '5.50'], 'saved: 365 days at 5.5 %, maturing on the date of the file');

    // the Consolidated Import: the term filled in
    $rows = [v58Member('V72-021', 'Dumlao', 'Ireneo', ['cut_off_date' => $f['cut'], 'td_principal' => '50000.00', 'td_date_deposited' => '2023-06-01', 'td_maturity_date' => '2024-06-01', 'td_product' => 'V72Y'])];
    [$id] = v72File($rows, 'v72_td.csv', $f['cut']);
    $t = array_values(v56Lines($id, 'td'))[0];
    eq([$t['errors'], (array)$t['filled']], [[], ['td_rate' => '5.5', 'td_term' => '365 days']], 'the Consolidated Import: the product\'s term (365 days, not 366) and its rate, filled in');
    // Imported Records: the date deposited in the message too (a time deposit of the product with short terms, corrected to 400 days with no rate)
    $short = $td(7, ['product' => 'V72S', 'td_term' => '60', 'maturity_date' => '2023-07-31', 'rate' => '3']);
    CsvImports::post('time_deposits', [$short], ['post_date' => $f['cut'], 'savings_txn_code' => 'INI', 'product' => ''], 'v72 td short.csv', 'sav.td');
    $ps = (int)DB::value('SELECT t.id FROM td_placements t JOIN sav_accounts a ON a.id = t.account_id WHERE a.member_id = :m AND a.product_id = :p', ['m' => $mid, 'p' => $f['tdshort']]);
    refuses(fn() => ImportedRecords::tdTerms(ImportedRecords::td($ps), ['principal' => '100000', 'accrued_interest' => '0', 'term' => '400', 'rate' => '']),
        'for 400 days, deposited on 06/01/2023 (its rates:', 'Imported Records: the message names the date deposited');
});

test('Version 72 (version 73): a line with a cut-off date of its own later than the page\'s is taken, with a note (the member\'s, a balance\'s, a loan\'s, a time deposit\'s); a bill dated after the cut-off is refused', function () {
    $f = v72Fixture();
    $late = date('Y-m-d', strtotime(today() . ' -1 day'));
    $loan = ['loan_name' => 'Regular Loan', 'loan_principal' => '12000.00', 'loan_term' => '12 months', 'loan_mode' => 'Monthly', 'loan_amort_type' => 'Diminishing, equal amortization',
        'loan_rate' => '18', 'loan_release_date' => $f['release'], 'loan_principal_paid' => '2000.00', 'loan_interest_paid' => '800.00', 'loan_penalties_paid' => '0'];
    $rows = [
        v58Member('V72-031', 'Ebarle', 'Corazon', ['cut_off_date' => $late, 'savings_code' => '01', 'savings_balance' => '100.00']),
        v58Member('V72-032', 'Fajardo', 'Rustico', ['water_account_no' => 'V72-W032', 'savings_code' => '01', 'savings_balance' => '200.00', 'savings_cut_off_date' => $late]),
        $loan + ['loan_cut_off_date' => $late],
        ['td_principal' => '20000.00', 'td_date_deposited' => date('Y-m-d', strtotime(today() . ' -60 days')), 'td_term' => '180', 'td_rate' => '4', 'td_product' => '04', 'td_cut_off_date' => $late],
        ['bill_charge_code' => $f['fee'], 'bill_balance' => '300.00', 'bill_date' => $late],
        // a balance as of the cut-off date: good
        ['savings_code' => '03', 'savings_balance' => '50.00', 'savings_cut_off_date' => $f['cut']],
    ];
    [$id, $sum] = v72File($rows, 'v72_late.csv', $f['cut']);
    $m = v70By($id);
    $page = fdate($f['cut']);
    $taken = fn(string $what) => $what . ' ' . fdate($late) . ' is after the cut-off date of the page (' . $page . '): taken as the file has it.';
    eq($m['V72-031']['errors'], [], 'the member\'s cut-off date after the page\'s: taken');
    check(in_array($taken('The member\'s cut-off date'), $m['V72-031']['notes'], true), '...with a note: ' . implode(' | ', $m['V72-031']['notes']));
    $of = fn(string $kind) => array_values(array_filter(v56Lines($id, $kind), fn($l) => $l['member_line'] === $m['V72-032']['id']));
    $sv = $of('savings');
    eq([$sv[0]['errors'], $sv[1]['errors']], [[], []], 'a savings balance with its own later cut-off date: taken (the one as of the cut-off date good)');
    check(in_array($taken('The cut-off date of the balance'), $sv[0]['notes'], true), '...with a note');
    eq($of('loan')[0]['errors'], [], 'a loan\'s totals paid with their own later date: taken');
    check(in_array($taken('The cut-off date of the totals paid'), $of('loan')[0]['notes'], true), '...with a note');
    eq($of('td')[0]['errors'], [], 'a time deposit with its own later cut-off date: taken');
    check(in_array($taken('The cut-off date of the time deposit'), $of('td')[0]['notes'], true), '...with a note');
    eq([$of('bill')[0]['errors'], $of('bill')[0]['cells']], [['The bill date ' . fdate($late) . ' is after the cut-off date (' . $page . '): a balance of the former system is of a bill made by then.'], ['bill_date']],
        'a bill dated after the cut-off (the member\'s, the page\'s): in red, its cell');
    eq($sum['bad'], 1, 'one line in red');
    // the cut-off date of the page moved to the latest date of the file: every line good, no note
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $late]);
    $sum = v56Check($id);
    eq([$sum['bad'], $sum['general']], [0, []], 'the page\'s cut-off date moved: every line good');
});
