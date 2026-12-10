<?php
declare(strict_types=1);

/**
 * Version 78 (workbook v35, second file of 10 December 2026):
 *  - Reading Entry: "allow user to input Previous reading, this is for the migration from Old to New system ... a
 *    maximum of two instances after that, the previous reading is locked and the user cannot enter anymore of the
 *    Previous Reading, only the Present Reading can be inputted";
 *  - Collections (Cashier) > Bill this member now > Reading Entry: "input unrecorded Reading of the Selected member and
 *    Bill the member of his/her Water Bill" (the reading saved and posted at once, as Generate SOA / Post Billing posts);
 *  - Imported Records: "Multiple delete of imported records, be it Savings, Share Capital, Time Deposit, Loans" (and
 *    the water bills of the picture).
 * The pages over HTTP (the boxes, the cashier's window, Delete selected, and the New member window that says why a
 * member cannot be saved) are tested in tests/water/e2e_http.php, section v78.
 */
require_once APP_ROOT . '/water/common/waterReadingPostingHelpers.php';
require_once APP_ROOT . '/water/common/collectionBillingHelpers.php';
require_once APP_ROOT . '/water/process/organizationUnitHelpers.php';

/** Two more open billing periods after period 1 (September 2026), for the readings that follow one another */
function v78Periods(): array
{
    static $p = null;
    if ($p !== null) {
        return $p;
    }
    $now = date('Y-m-d H:i:s');
    foreach ([[781, 'V78-1026', '2026-10-01 00:00:00', '2026-10-31 23:59:00'], [782, 'V78-1126', '2026-11-01 00:00:00', '2026-11-30 23:59:00']] as [$id, $code, $start, $end]) {
        if (!DB::value('SELECT period_id FROM bill_periods WHERE period_id = :p', ['p' => $id])) {
            DB::insert('bill_periods', ['period_id' => $id, 'bp_code' => $code, 'start_date' => $start, 'end_date' => $end, 'status' => 'open',
                'opened_by' => $GLOBALS['adminId'], 'created_at' => $now, 'updated_at' => $now]);
        }
    }
    $p = array_map(fn($id) => DB::row('SELECT * FROM bill_periods WHERE period_id = :p', ['p' => $id]), [1, 781, 782]);
    return $p;
}

/** The error message of a refused call ('' when it was not refused) */
function v78Refused(callable $fn): string
{
    try {
        $fn();
    } catch (Throwable $e) {
        if (DB::inTransaction()) {
            DB::rollBack();
        }
        return $e->getMessage();
    }
    return '';
}

test('Version 78: the Previous Reading typed for the migration from the former system, at most twice an account; then locked to the last reading', function () {
    $pdo = DB::pdo();
    $uid = (int)$GLOBALS['adminId'];
    [$p1, $p2, $p3] = v78Periods();
    check(wr_typed_previous_ready($pdo), 'the update script added bill_readings.prev_reading_typed');
    eq(WR_TYPED_PREVIOUS_MAX, 2, 'two times an account');
    $a = wt_account(7801, 'Migrado', 'Primo', null);
    $save = fn(array $period, int $pres, $prev = null, ?int $rid = null, string $mode = 'INDIVIDUAL') =>
        DB::tx(fn() => wr_save_draft_reading($pdo, $period, $a, $pres, $mode, 'test', $uid, $rid, null, $prev));

    // a new account: the last reading is 0, the meter of the former system shows 1,234
    $s = wr_typed_previous_state(true, 0, null, true, wr_typed_previous_used($pdo, $a));
    eq([$s['editable'], $s['left'], $s['typed']], [true, 2, false], 'a new account: the box can be typed, two times left');
    check(str_contains($s['note'], '2 more times'), 'its note: ' . $s['note']);
    $r1 = $save($p1, 1250, 1234);
    eq([$r1['prev_reading'], $r1['prev_reading_typed'], $r1['prev_reading_derived'], $r1['consumption']], [1234, true, 0, 16], 'typed 1,234: 16 m3 consumed, not 1,250');
    eq((int)DB::value('SELECT prev_reading_typed FROM bill_readings WHERE reading_id = :r', ['r' => $r1['reading_id']]), 1, 'kept as typed');
    eq(wr_typed_previous_used($pdo, $a), 1, 'one time used');
    // the same unposted reading changed again: the same time
    $r1 = $save($p1, 1262, 1240, (int)$r1['reading_id']);
    eq([$r1['prev_reading'], $r1['consumption'], wr_typed_previous_used($pdo, $a)], [1240, 22, 1], 'changed to 1,240: still one time');
    // saved again without the box (a batch of an older page): the typed reading stays
    $r1 = $save($p1, 1262, null, (int)$r1['reading_id'], 'BATCH');
    eq([$r1['prev_reading'], $r1['prev_reading_typed']], [1240, true], 'saved without the box: 1,240 stays typed');
    $log = DB::row("SELECT details FROM water_audit_logs WHERE table_name = 'bill_readings' AND record_id = :r ORDER BY log_id DESC LIMIT 1", ['r' => (string)$r1['reading_id']]);
    check($log && str_contains((string)$log['details'], '"previous_reading_typed":true') && str_contains((string)$log['details'], '"previous_reading_server_derived":0'), 'the audit log says it was typed, and what the last reading was');

    // the next period starts from the present reading; typing that same reading is not a time
    $r2 = $save($p2, 1280, 1262);
    eq([$r2['prev_reading'], $r2['prev_reading_typed'], wr_typed_previous_used($pdo, $a)], [1262, false, 1], 'typing the last reading itself is not a time');
    $s = wr_typed_previous_state(true, 1262, DB::row('SELECT * FROM bill_readings WHERE reading_id = :r', ['r' => $r2['reading_id']]), true, wr_typed_previous_used($pdo, $a, (int)$r2['reading_id']));
    check($s['editable'] && $s['left'] === 1 && str_contains($s['note'], 'one more time'), 'one more time: ' . $s['note']);
    $r2 = $save($p2, 1300, 1270, (int)$r2['reading_id']);
    eq([$r2['prev_reading_typed'], $r2['consumption'], wr_typed_previous_used($pdo, $a)], [true, 30, 2], 'the second time: 1,270, two used');

    // the third period: locked to the last reading
    $s = wr_typed_previous_state(true, 1300, null, true, wr_typed_previous_used($pdo, $a));
    check(!$s['editable'] && $s['left'] === 0 && str_starts_with($s['note'], 'Locked'), 'the third: the box is locked (' . $s['note'] . ')');
    $msg = v78Refused(fn() => $save($p3, 1320, 1305));
    check(str_contains($msg, 'already typed twice') && str_contains($msg, '(1300)'), 'a third typed previous reading is refused: ' . $msg);
    eq((int)DB::value('SELECT COUNT(*) FROM bill_readings WHERE member_id = :a AND period_id = :p', ['a' => $a, 'p' => $p3['period_id']]), 0, 'nothing saved');
    $r3 = $save($p3, 1320);
    eq([$r3['prev_reading'], $r3['prev_reading_typed'], $r3['consumption']], [1300, false, 20], 'the present reading alone: from the last reading, 1,300');
    eq($save($p3, 1325, 1300, (int)$r3['reading_id'])['prev_reading_typed'], false, 'the last reading sent back as typed: not a time');

    // the checks of a typed previous reading
    check(str_contains(v78Refused(fn() => $save($p3, 1325, '12.5', (int)$r3['reading_id'])), 'Previous reading must be a non-negative whole number'), 'a previous reading not whole is refused');
    $b = wt_account(7802, 'Migrado', 'Segunda', null);
    $msg = v78Refused(fn() => DB::tx(fn() => wr_save_draft_reading($pdo, $p1, $b, 100, 'INDIVIDUAL', 'test', $uid, null, null, 150)));
    check(str_contains($msg, 'cannot be lower than the previous reading typed, 150'), 'the present below the typed previous is refused: ' . $msg);

    // a deleted unposted reading gives its time back; a later reading keeps the earlier one as it is
    check(v78Refused(fn() => $save($p2, 1300, 1271, (int)$r2['reading_id'])) !== '', 'an earlier reading is not changed after a later one');
    DB::tx(fn() => wr_delete_draft_reading($pdo, $p3, (int)$r3['reading_id'], 'Read again', $uid));
    DB::tx(fn() => wr_delete_draft_reading($pdo, $p2, (int)$r2['reading_id'], 'Typed by mistake', $uid));
    eq(wr_typed_previous_used($pdo, $a), 1, 'the second typed reading deleted: one time used again');
    // the counts of a batch (the period's own reading left out)
    $c = wt_account(7803, 'Migrado', 'Tercera', null);
    DB::tx(fn() => wr_save_draft_reading($pdo, $p1, $c, 40, 'BATCH', 'test', $uid, null, null, 10));
    eq(wr_typed_previous_used_map($pdo, [$a, $b, $c], (int)$p2['period_id']), [$a => 1, $c => 1], 'per account, for a batch of the next period');
    eq(wr_typed_previous_used_map($pdo, [$a, $c], (int)$p1['period_id']), [], 'the period\'s own readings left out');
    // a posted reading's typed previous reading stays and still counts
    $s = wr_typed_previous_state(true, 0, ['reading_id' => 1, 'prev_reading' => 1240, 'prev_reading_typed' => 1], false, 0);
    eq([$s['editable'], $s['previous'], $s['typed']], [false, 1240, true], 'posted: shown as typed, not to be changed');
    // before the update script the box stays as it was
    $s = wr_typed_previous_state(false, 500, null, true, 0);
    eq([$s['editable'], $s['previous']], [false, 500], 'without the update script: from the last reading only');
});

test('Version 78: a reading posted at once as the water bill (Collections > Reading Entry), as Generate SOA / Post Billing posts it: the period ended, the bill date, the due date, the invoice and its class', function () {
    $pdo = DB::pdo();
    $uid = (int)$GLOBALS['adminId'];
    [$p1] = v78Periods();
    $class = (int)DB::value('SELECT id FROM classes WHERE is_active = 1 ORDER BY id LIMIT 1');
    $a = wt_account(7811, 'Cajero', 'Lectura', null);
    $today = today();
    // the dates of a posting (shared with postBilling.php)
    $d = wr_posting_dates($p1, $today, 15);
    eq([$d['due_date'], $d['late']], ['2026-10-15', $today > '2026-10-15'], 'due: the end of the period (09/30/2026) plus 15 days');
    check(str_contains(v78Refused(fn() => wr_posting_dates($p1, '2026-09-29', 15)), 'cannot be earlier than the period end'), 'a bill date before the end of the period is refused');
    check(str_contains(v78Refused(fn() => wr_posting_dates($p1, date('Y-m-d', strtotime('+2 days')), 15)), 'Future billing dates'), 'a bill date ahead of today is refused');
    check(str_contains(v78Refused(fn() => wr_posting_dates($p1, $today, 0)), 'Term days'), 'a term of 0 is refused');
    $future = ['period_id' => 0, 'end_date' => date('Y-m-d 23:59:00', strtotime('+20 days'))];
    check(!wr_period_has_ended($future) && str_contains(v78Refused(fn() => wr_posting_dates($future, $today, 15)), 'has not ended yet'), 'a period not ended yet is refused');

    // the reading typed with its previous reading and posted, as collectionReadingBill.php does in one transaction
    $before = (int)DB::value('SELECT COUNT(*) FROM transactions');
    $out = DB::tx(function () use ($pdo, $p1, $a, $uid, $today, $class) {
        $period = wr_lock_open_period($pdo, (int)$p1['period_id']);
        $dates = wr_posting_dates($period, $today, 15);
        $saved = wr_save_draft_reading($pdo, $period, $a, 4518, 'INDIVIDUAL', 'test', $uid, null, null, 4500);
        $draft = DB::row('SELECT br.*, m.status AS member_status FROM bill_readings br JOIN water_accounts m ON m.pkey = br.member_id WHERE br.reading_id = :r FOR UPDATE', ['r' => $saved['reading_id']]);
        return [$saved, wr_post_reading($pdo, $period, $draft, $today, 15, $dates['due_date'], $class, $uid, ['source' => 'test'])];
    });
    [$saved, $posted] = $out;
    $row = DB::row('SELECT * FROM bill_readings WHERE reading_id = :r', ['r' => $saved['reading_id']]);
    eq([(int)$row['prev_reading'], (int)$row['pres_reading'], (int)$row['consumption'], (int)$row['prev_reading_typed'], (int)$row['is_billed'], $row['due_date'], (int)$row['term_days'], (int)$row['class_id']],
        [4500, 4518, 18, 1, 1, '2026-10-15', 15, $class], 'saved typed 4,500 / 4,518 and posted: due 10/15/2026, term 15, the class');
    eqm($posted['amount_due'], compute_water_billing_details($pdo, $a, 18, true)['amount_due'], 'the bill: the tariff for 18 m3');
    $inv = WaterPosting::billPostings('water', (int)$saved['reading_id']);
    eq(count($inv), 1, 'one invoice');
    eqm($inv[0]['total'], $posted['amount_due'], 'the invoice is the bill');
    eq((int)DB::value('SELECT COUNT(*) FROM transactions') - $before, 1, 'one document posted');
    // posted: not posted twice, not changed as a draft
    check(v78Refused(fn() => DB::tx(fn() => wr_post_reading($pdo, $p1, DB::row('SELECT br.*, m.status AS member_status FROM bill_readings br JOIN water_accounts m ON m.pkey = br.member_id WHERE br.reading_id = :r', ['r' => $saved['reading_id']]), $today, 15, '2026-10-15', $class, $uid))) !== '', 'a posted reading is not posted again');
    check(str_contains(v78Refused(fn() => DB::tx(fn() => wr_save_draft_reading($pdo, $p1, $a, 4520, 'INDIVIDUAL', 'test', $uid))), 'already billed'), 'nor changed as a draft');
    // collected on the same receipt as any water bill
    $pay = wt_collect($a, [['db_type' => 'water', 'db_id' => (int)$saved['reading_id'], 'payment_amount' => (float)$posted['amount_due']]], $today);
    check(!empty($pay['receipt_no']), 'collected: receipt ' . ($pay['receipt_no'] ?? ''));
    eq((int)DB::value('SELECT is_paid FROM bill_readings WHERE reading_id = :r', ['r' => $saved['reading_id']]), 1, 'the bill is paid');
    assertLedgerBalanced('a reading billed and collected at the cashier');

    // the cashier's right: Reading Entry (Create) and Generate SOA / Post Billing
    Auth::actAs($GLOBALS['adminId']);
    eq(array_keys(collection_billing_kinds()), ['installment', 'onetime', 'sharecap', 'reading'], 'Reading Entry is one of the billings of Bill this member now');
    check(collection_billing_rights(DB::pdo())['reading'] === true, 'the administrator may bill a reading from the cashier');
    eq(WaterPages::processPage('collectionReadingBill'), 'water_bills_collection', 'its endpoint belongs to Collections (Cashier)');
});

/** Imported records of every kind for the deletes: a Consolidated Import of three members and an upload of bill balances */
function v78Fixture(): array
{
    static $f = null;
    if ($f !== null) {
        return $f;
    }
    Auth::actAs($GLOBALS['adminId']);
    $f56 = v56Fixture();
    $f = ['fee' => $f56['fee'], 'class' => $f56['class'], 'cut' => Coop::addDays(today(), -6)];
    $person = fn(string $no, string $last, string $first) => ['member_no' => $no, 'last_name' => $last, 'first_name' => $first, 'middle_name' => 'Ocampo', 'birth_date' => '1984-02-11',
        'gender' => 'F', 'civil_status' => 'married', 'member_type' => 'REG', 'membership_date' => '2018-04-01', 'barangay' => 'Poblacion', 'city' => 'San Isidro', 'province' => 'Nueva Ecija'];
    $loan = fn(string $principal, string $no) => ['loan_name' => 'Regular Loan', 'loan_principal' => $principal, 'loan_term' => '12 months', 'loan_mode' => 'Monthly',
        'loan_amort_type' => 'Diminishing, equal amortization', 'loan_rate' => '18', 'loan_release_date' => Coop::addMonths(today(), -4), 'loan_principal_paid' => '1000',
        'loan_interest_paid' => '200', 'loan_penalties_paid' => '0', 'loan_no' => $no];
    $rows = [
        $person('V78-001', 'Borrado', 'Amparo') + ['savings_code' => '01', 'savings_balance' => '1,100.00'] + $loan('9000', 'V78-LN-1'),
        $person('V78-002', 'Borrado', 'Benita') + ['savings_code' => '01', 'savings_balance' => '700'] + $loan('6000', 'V78-LN-2'),
        $person('V78-003', 'Borrado', 'Celia') + ['savings_code' => '03', 'savings_balance' => '300']
            + ['td_principal' => '15000', 'td_accrued_interest' => '20.00', 'td_date_deposited' => Coop::addDays(today(), -30), 'td_term' => '180', 'td_rate' => '4', 'td_certificate_no' => 'V78-TD-1', 'td_product' => '04'],
    ];
    $b = v56Read(v56Csv($rows), 'v78 members.csv');
    $id = (int)$b['id'];
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $f['cut'], 'class_id' => (string)$f['class'], 'savings_txn_code' => 'INI', 'balancing_account' => '3900']);
    v56Check($id);
    $bad = DB::all('SELECT line_no, kind, errors FROM coop_import_lines WHERE batch_id = :b AND bad = 1', ['b' => $id]);
    if ($bad) {
        fail('The v78 file has lines in red: ' . json_encode($bad));
    }
    v56Save($id);
    $f55 = v55Fixture();
    $date = Coop::addDays(today(), -5);
    $lines = [];
    foreach ([1 => '510.00', 2 => '620.00', 3 => '730.00'] as $n => $amt) {
        $lines[] = v55Line($n, ['account_no' => 'W955002', 'billing_type' => 'One-Time', 'charge_code' => $f['fee'], 'balance' => $amt, 'bill_date' => $date]);
    }
    $up = bbu_post(DB::pdo(), $lines, v55Common($f55, ['bill_date' => $date]), $f55['class'], (int)$GLOBALS['adminId'], 'v78 balances.csv');
    $f['upload_no'] = (string)$up['upload_no'];
    return $f;
}

test('Version 78: Imported Records, Delete selected: many records of a kind deleted at once with one reason, each as its own Delete deletes it; the ones that cannot be are listed with why', function () {
    $f = v78Fixture();
    Auth::actAs($GLOBALS['adminId']);
    $glBefore = v67Gaps();
    // savings (and share capital) balances: every one the filters find
    $found = ImportedRecords::ids('savings', ['q' => 'Borrado']);
    check($found['total'] >= 3 && count($found['ids']) === $found['total'], 'Choose all found: the ' . $found['total'] . ' savings balances of the members found');
    $sav = array_values(array_filter($found['ids'], fn($id) => str_contains(ImportedRecords::refOf('savings', $id), 'Borrado')));
    $r = ImportedRecords::deleteMany('savings', $sav, 'Imported twice by mistake');
    eq([count($r['deleted']), $r['failed']], [count($sav), []], 'all deleted');
    eq(ImportedRecords::ids('savings', ['q' => 'Borrado'])['total'], 0, 'none on file for the search any more');
    eq((int)DB::value("SELECT COUNT(*) FROM import_corrections WHERE kind = 'savings' AND action = 'delete' AND reason = 'Imported twice by mistake'"), count($sav), 'each kept in the corrections with the reason');
    eq((int)DB::value("SELECT COUNT(*) FROM sav_accounts a JOIN members m ON m.id = a.member_id WHERE m.member_no LIKE 'V78-%' AND a.status = 'closed' AND a.product_id IN (SELECT id FROM sav_products WHERE product_type <> 'time_deposit')"), 0, 'the accounts stay open');

    // loans: two ticked, one of them deleted elsewhere in the meantime
    $loans = DB::column("SELECT l.id FROM loan_accounts l WHERE l.loan_no IN ('V78-LN-1', 'V78-LN-2') ORDER BY l.loan_no");
    eq(count($loans), 2, 'the two imported loans');
    ImportedRecords::deleteLoan((int)$loans[1], 'Deleted on its own first');
    $r = ImportedRecords::deleteMany('loans', $loans, 'The loans were paid before the cut-off');
    eq(count($r['deleted']), 1, 'one deleted');
    eq([count($r['failed']), $r['failed'][0]['id'], str_contains($r['failed'][0]['ref'], 'V78-LN-2'), str_contains($r['failed'][0]['error'], 'no longer on file')], [1, (int)$loans[1], true, true],
        'the other listed with why: ' . ($r['failed'][0]['error'] ?? ''));
    eq((string)DB::value("SELECT status FROM loan_accounts WHERE loan_no = 'V78-LN-1'"), 'cancelled', 'the loan is cancelled');

    // a time deposit
    $td = (int)DB::value("SELECT id FROM td_placements WHERE certificate_no = 'V78-TD-1'");
    $r = ImportedRecords::deleteMany('td', [$td], 'Withdrawn before the cut-off');
    eq([count($r['deleted']), (string)DB::value('SELECT status FROM td_placements WHERE id = :t', ['t' => $td])], [1, 'cancelled'], 'the time deposit is cancelled');

    // water bill balances: one collected on cannot be deleted
    $lines = DB::column('SELECT l.line_id FROM water_balance_upload_lines l JOIN water_balance_uploads u ON u.upload_id = l.upload_id WHERE u.upload_no = :u ORDER BY l.line_no', ['u' => $f['upload_no']]);
    $collected = (int)DB::value('SELECT bill_id FROM water_balance_upload_lines WHERE line_id = :l', ['l' => $lines[2]]);
    DB::run('UPDATE one_time_bills SET amount_paid = 5 WHERE bill_id = :b', ['b' => $collected]);
    eq(ImportedRecords::ids('water', ['q' => $f['upload_no']])['ids'], array_map('intval', $lines), 'Choose all found: the three bill balances of the upload, in the order of the list');
    $r = ImportedRecords::deleteMany('water', $lines, 'Uploaded from the wrong file');
    eq([count($r['deleted']), count($r['failed']), $r['failed'][0]['id'] ?? 0], [2, 1, (int)$lines[2]], 'two deleted, the one collected on left');
    check(str_contains($r['failed'][0]['error'], 'Collected') && str_contains($r['failed'][0]['ref'], 'line 3'), 'with why: ' . $r['failed'][0]['error']);
    eq(ImportedRecords::list('water', ['q' => $f['upload_no']], 1)['total'], 1, 'one bill balance on file');
    DB::run('UPDATE one_time_bills SET amount_paid = 0 WHERE bill_id = :b', ['b' => $collected]);

    // the limits: a reason, something chosen, a few at a time
    check(str_contains(v78Refused(fn() => ImportedRecords::deleteMany('water', [$lines[2]], 'no')), 'reason'), 'a reason of at least 5 characters');
    check(str_contains(v78Refused(fn() => ImportedRecords::deleteMany('water', [], 'Some reason')), 'Tick the records'), 'nothing chosen');
    check(str_contains(v78Refused(fn() => ImportedRecords::deleteMany('water', range(1, ImportedRecords::BULK_CHUNK + 1), 'Some reason')), 'At most ' . ImportedRecords::BULK_CHUNK), 'at most ' . ImportedRecords::BULK_CHUNK . ' a request');
    check(str_contains(v78Refused(fn() => ImportedRecords::deleteMany('nothing', [1], 'Some reason')), 'Unknown kind'), 'an unknown kind');
    eq(ImportedRecords::ids('water', ['q' => $f['upload_no'], 'status' => 'deleted'])['total'], 1, 'Choose all found takes the records on file only, whatever Show says');
    v67SlGl($glBefore, 'the imported records deleted at once');
    assertLedgerBalanced('imported records deleted at once');
});

test('Version 78: the update script 2027_06_27 (MySQL 5.5): the column added once, the readings on file not typed, nothing else changed; Schema knows it', function () {
    $sql = (string)file_get_contents(APP_ROOT . '/database/migrations/2027_06_27_typed_previous_reading.sql');
    check(str_contains($sql, 'information_schema.columns') && str_contains($sql, 'PREPARE s FROM @sql'), 'added only when missing (safe to run twice)');
    check(!preg_match('/\b(DROP|DELETE|TRUNCATE)\b/i', preg_replace('/--.*$/m', '', $sql)), 'nothing dropped or deleted');
    check(!preg_match('/\bJSON_|\bWITH\s+RECURSIVE|\bGENERATED\b|\bCHECK\s*\(/i', $sql), 'MySQL 5.5 syntax only');
    run_sql_file(DB::pdo(), APP_ROOT . '/database/migrations/2027_06_27_typed_previous_reading.sql');
    run_sql_file(DB::pdo(), APP_ROOT . '/database/migrations/2027_06_27_typed_previous_reading.sql');
    eq((int)DB::value("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bill_readings' AND column_name = 'prev_reading_typed'"), 1, 'run twice: one column');
    eq((string)DB::value("SELECT COLUMN_DEFAULT FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'bill_readings' AND column_name = 'prev_reading_typed'"), '0', 'the readings already on file count as not typed');
    check(!in_array('database/migrations/2027_06_27_typed_previous_reading.sql', Schema::pending(), true), 'Schema: not pending once run');
    $install = (string)file_get_contents(APP_ROOT . '/tools/install.php');
    check(str_contains($install, '2027_06_27_typed_previous_reading.sql'), 'a new install runs it');
    foreach (['database/accounting_system.sql', 'database/accounting_system_clean.sql', 'database/migrations/2026_12_01_water_billing.sql'] as $file) {
        check(str_contains((string)file_get_contents(APP_ROOT . '/' . $file), '`prev_reading_typed` tinyint(1) NOT NULL DEFAULT 0'), $file . ' has the column');
    }
});
