<?php
declare(strict_types=1);

/**
 * The requests of ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v31.xlsx (version 70), Members & Others > Consolidated
 * Import, the importation file of the transition from the former system:
 *  - O36-O38: a water account no. that is not on file is accepted: the water-service account is recorded first, for its
 *    member, with that number (the rate code and pipe size of its row, of the page, or none yet), then the bill
 *    balances of that account are posted to it; an account no. on file stays as before;
 *  - O39: the same for the savings, time deposits and loans: they are made by the import with the numbers of the file;
 *  - C75-C76: the date of birth is not required for the member types Associate - Joint, Regular - Joint and Associate -
 *    Institutional (Import Members and the Consolidated Import); the other members still need it.
 * The page is checked over HTTP (tests/water/e2e_http.php, section v70).
 */
require_once APP_ROOT . '/water/common/importReviewHelpers.php';
require_once APP_ROOT . '/water/common/billBalanceUploadHelpers.php';

/** The water account, dates and bill codes of the version 70 tests (made once) */
function v70Fixture(): array
{
    static $f = null;
    if ($f !== null) {
        return $f;
    }
    Auth::actAs($GLOBALS['adminId']);
    $f56 = v56Fixture();
    $f = ['fee' => $f56['fee'], 'pipe' => $f56['pipe'], 'class' => $f56['class']];
    // a water-service account on file whose holder is not a member yet
    $f['water'] = wt_account(970001, 'Velasco', 'Ramon', null);
    $f['cut'] = date('Y-m-d', strtotime(today() . ' -5 days'));
    $f['release'] = Coop::addMonths(today(), -6);
    $f['deposited'] = date('Y-m-d', strtotime(today() . ' -70 days'));
    $f['first_pipe'] = (int)DB::value('SELECT pipe_size_id FROM water_pipe_sizes WHERE is_active = 1 ORDER BY pipe_size_id LIMIT 1');
    return $f;
}

/** A member's row of the transition file: the member type given, the date of birth only when given */
function v70Member(string $no, string $last, string $first, string $type, string $birth = '', array $more = []): array
{
    return ['member_no' => $no, 'last_name' => $last, 'first_name' => $first, 'middle_name' => '-', 'birth_date' => $birth, 'member_type' => $type,
        'membership_date' => '2026-01-01', 'barangay' => 'Poblacion', 'city' => 'Argao', 'province' => 'Cebu'] + $more;
}

/** The lines of a kind of a file by their member no. (member lines) or line no. */
function v70By(int $id, string $kind = 'member'): array
{
    $out = [];
    foreach (v56Lines($id, $kind) as $l) {
        $out[$kind === 'member' ? ($l['values']['member_no'] ?? '(none)') : $l['line']] = $l;
    }
    return $out;
}

/** A member row of Import Members with every column (blank when not given) */
function v70ImportRow(int $line, array $v): array
{
    $r = ['_line' => $line];
    foreach (CsvImports::cols('members') as $k => $_) {
        $r[$k] = trim((string)($v[$k] ?? ''));
    }
    return $r;
}

test('Version 70: a water account no. not on file is accepted by the Consolidated Import: recorded for its member with that number (with no rate code, or the row\'s), its bill balances good; an account no. on file as before', function () {
    $f = v70Fixture();
    $rows = [
        // 1. a joint member with no date of birth, a water account no. of the former system, savings, a time deposit, a loan and bill balances
        v70Member('V70-001', 'Cruz-Santos', 'Pedro and Ana', 'Associate - Joint', '', ['water_account_no' => '741263', 'savings_code' => '03', 'savings_balance' => '1000.00',
            'savings_account_no' => 'V70-SA-001', 'cut_off_date' => $f['cut']]),
        ['savings_code' => '01', 'savings_balance' => '250.00', 'savings_account_no' => 'V70-SA-002'],
        ['td_principal' => '20000.00', 'td_date_deposited' => $f['deposited'], 'td_term' => '180 days', 'td_rate' => '4.5', 'td_certificate_no' => 'V70-TD-001'],
        ['loan_name' => 'Regular Loan', 'loan_principal' => '30000.00', 'loan_term' => '12 months', 'loan_mode' => 'Monthly', 'loan_amort_type' => 'Diminishing, equal amortization',
            'loan_rate' => '18', 'loan_release_date' => $f['release'], 'loan_principal_paid' => '10000.00', 'loan_interest_paid' => '1500.00', 'loan_penalties_paid' => '0', 'loan_no' => 'V70-LN-001'],
        ['bill_type' => 'One-Time', 'bill_charge_code' => $f['fee'], 'bill_balance' => '1500.00'],
        ['bill_type' => 'Installment', 'bill_charge_code' => $f['pipe'], 'bill_balance' => '900.00', 'bill_installments' => '3'],
        // 2. a Regular - Joint member (by its code), a number not on file with the rate code and pipe size of the row
        v70Member('V70-002', 'Lopez', 'Jose and Maria', 'RGJ', '', ['water_account_no' => '771135', 'water_rate_code' => '1', 'water_pipe_size' => '1/2', 'savings_code' => '03',
            'savings_balance' => '300.00', 'cut_off_date' => $f['cut']]),
        ['bill_type' => 'One-Time', 'bill_charge_code' => $f['fee'], 'bill_balance' => '200.00'],
        // 3. an institution (its type by name, in small letters), an account on file named with a rate code: the account's own stay
        v70Member('V70-003', 'Velasco', 'Ramon', 'associate - institutional', '', ['water_account_no' => 'W970001', 'water_rate_code' => '1', 'water_pipe_size' => '3/4',
            'savings_code' => '03', 'savings_balance' => '400.00', 'cut_off_date' => $f['cut']]),
        // 4. a regular member with no date of birth: still needed
        v70Member('V70-004', 'Tan', 'Rosa', 'REG', '', ['savings_code' => '03', 'savings_balance' => '100.00']),
        // 5. the same joint name with no date of birth twice in the file
        v70Member('V70-005', 'Cruz-Santos', 'Pedro and Ana', 'ASJ', '', ['savings_code' => '03', 'savings_balance' => '100.00']),
        // 6. the first member's new water account no. on another member's line
        v70Member('V70-006', 'Uy', 'Carlos', 'REG', '1980-01-01', ['water_account_no' => '741263']),
        ['bill_type' => 'One-Time', 'bill_charge_code' => $f['fee'], 'bill_balance' => '50.00'],
        // 7. a water account no. that cannot be one
        v70Member('V70-007', 'Ong', 'Lito', 'REG', '1981-01-01', ['water_account_no' => 'A#1/7']),
        // 8. a rate code of a number not on file, without a pipe size anywhere
        v70Member('V70-008', 'Sy', 'Nena', 'REG', '1982-01-01', ['water_account_no' => '788001', 'water_rate_code' => '1']),
    ];
    $b = v56Read(v56Csv($rows), 'v70_transition.csv');
    $id = (int)$b['id'];
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $f['cut'], 'class_id' => (string)$f['class'], 'savings_txn_code' => 'INI', 'balancing_account' => '3900']);
    v56Check($id);
    $by = v70By($id);
    $notes = fn(string $no) => implode(' ', $by[$no]['notes']);
    $errs = fn(string $no) => implode(' ', $by[$no]['errors']);
    eq($by['V70-001']['errors'], [], 'member 1 (Associate - Joint, no date of birth, a water account no. not on file): good');
    check(str_contains($notes('V70-001'), 'Water account no. 741263 is not on file: it is recorded for the member with this number (no rate code yet, pipe ')
        && str_contains($notes('V70-001'), 'then its bill balances are posted to it'), '...the account recorded with its number, before its bill balances (' . $notes('V70-001') . ')');
    check(str_contains($notes('V70-001'), 'has no rate code yet: set its rate code and pipe size on Water Service Accounts before its first reading'), '...no rate code: set it before the first reading');
    check(str_contains((string)$by['V70-001']['info'], 'water account 741263 to record'), '...the member line says so: ' . strip_tags((string)$by['V70-001']['info']));
    $bills = array_values(array_filter(v56Lines($id, 'bill'), fn($l) => $l['member_line'] === $by['V70-001']['id']));
    eq(array_map(fn($l) => $l['errors'], $bills), [[], []], '...its two bill balances good, on the account to record');
    eq($by['V70-002']['errors'], [], 'member 2 (Regular - Joint by its code, no date of birth): good');
    check(str_contains($notes('V70-002'), 'recorded for the member with this number (rate code ') && str_contains($notes('V70-002'), 'pipe 1/2'), '...recorded with the rate code and pipe size of the row');
    check(!str_contains($notes('V70-002'), 'no rate code yet'), '...no warning about the rate code');
    eq($by['V70-003']['errors'], [], 'member 3 (associate - institutional, in small letters, no date of birth; an account on file with a rate code): good');
    check(str_contains($notes('V70-003'), 'Water account no. W970001 is on file: its own rate code and pipe size stay') && str_contains($notes('V70-003'), 'Becomes the same person as the holder'),
        '...the account on file: its own rate code and pipe size stay (no longer "not both")');
    check(str_contains($errs('V70-004'), 'Enter the date of birth. It may be left blank only for ') && str_contains($errs('V70-004'), 'Associate - Joint')
        && str_contains($errs('V70-004'), 'Regular - Joint') && str_contains($errs('V70-004'), 'Associate - Institutional') && in_array('birth_date', $by['V70-004']['cells'], true),
        'a regular member with no date of birth: in red, the types that may leave it blank named (' . $errs('V70-004') . ')');
    // (version 73: each with a member no. of the former system, both are imported, said in a note)
    check(str_contains(implode(' ', $by['V70-005']['notes']), 'The same name, with no date of birth, is also on line ' . $by['V70-001']['line'] . ' of the file, with another member no. Member no. V70-005 is imported as a member of its own'),
        'the same joint name twice with no date of birth, two member nos.: taken, said');
    check(str_contains($errs('V70-006'), 'Water account no. 741263 is also on line ' . $by['V70-001']['line'] . ' of the file (another member)'), 'a new water account no. on two members: in red');
    check(str_contains($errs('V70-007'), 'The water account no. "A#1/7" may have up to 50 letters, numbers'), 'a water account no. that cannot be one: in red');
    check(str_contains($errs('V70-008'), 'Enter the pipe size of the water-service account to open (or choose it under Values for the blank cells)'), 'a rate code without a pipe size: the pipe size asked');
    // the lines in red removed: ready
    foreach (['V70-004', 'V70-005', 'V70-006', 'V70-007', 'V70-008'] as $no) {
        ConsolidatedImport::remove(ConsolidatedImport::batch($id), $by[$no]['id']);
    }
    $sum = v56Check($id);
    eq([$sum['bad'], $sum['general'], $sum['ready']], [0, [], true], 'the other lines removed: ready to save');
    // the right to open water-service accounts is asked for the accounts to record
    asUser('loans');
    $miss = implode('; ', ConsolidatedImport::missingRights(ConsolidatedImport::batch($id)));
    Auth::actAs($GLOBALS['adminId']);
    check(str_contains($miss, 'Create on Water Service Accounts'), 'a user without Create on Water Service Accounts may not record them: ' . $miss);
    $GLOBALS['v70main'] = $id;
});

test('Version 70: saved, the water-service account of the former number is recorded first (the member\'s, no rate code or the row\'s), then its bill balances posted to it; the savings, time deposit and loan made with the numbers of the file', function () {
    $f = v70Fixture();
    $id = (int)$GLOBALS['v70main'];
    $voucher = (int)DB::value('SELECT COALESCE(MAX(id), 0) FROM transactions');
    $audit = (int)DB::value('SELECT COALESCE(MAX(id), 0) FROM audit_trail');
    $steps = v56Save($id);
    $last = end($steps);
    eq([$last['done'], $last['saved']], [true, 3], 'the three members saved');
    $mem = fn(string $no) => DB::row('SELECT * FROM members WHERE member_no = :n', ['n' => $no]);
    $m1 = $mem('V70-001');
    $m2 = $mem('V70-002');
    $m3 = $mem('V70-003');
    eq([$m1['status'], $m1['birth_date'], $m2['birth_date'], $m3['birth_date']], ['active', null, null, null], 'the joint and institutional members Active, with no date of birth');
    eq([(int)$m1['member_type_id'], (int)$m2['member_type_id'], (int)$m3['member_type_id']],
        array_map(fn($c) => (int)DB::value('SELECT id FROM member_types WHERE code = :c', ['c' => $c]), ['ASJ', 'RGJ', 'ASN']), '...of their member types');
    // the account of the former number: the member's, no rate code yet, the first active pipe size
    $w1 = DB::row("SELECT * FROM water_accounts WHERE account_number = '741263'");
    check($w1 !== null, 'water account 741263 recorded with the number of the file');
    eq([(int)$w1['party_id'], $w1['rc_id'], (int)$w1['pipe_size_id'], $w1['status'], $w1['connection_status'], $w1['lastname'], $w1['firstname']],
        [(int)$m1['party_id'], null, $f['first_pipe'], 'A', 'active', 'Cruz-Santos', 'Pedro and Ana'], '...the member\'s (the same party), active, no rate code yet, the first active pipe size, in the member\'s name');
    eq([(int)$m1['water_account_id'], $m1['water_rc_id'], $m1['water_pipe_size_id']], [(int)$w1['pkey'], null, null], '...the member\'s water account; the Water Defaults without a rate code');
    $w2 = DB::row("SELECT * FROM water_accounts WHERE account_number = '771135'");
    eq([(int)$w2['party_id'], (int)$w2['rc_id'], (int)$w2['pipe_size_id'], (int)$m2['water_account_id'], (int)$m2['water_rc_id'], (int)$m2['water_pipe_size_id']],
        [(int)$m2['party_id'], 1, 2, (int)$w2['pkey'], 1, 2], 'water account 771135 recorded with the rate code and pipe size of the row');
    $w3 = DB::row('SELECT * FROM water_accounts WHERE pkey = 970001');
    eq([(int)$w3['party_id'], (int)$w3['rc_id'], (int)$w3['pipe_size_id'], (int)$m3['water_account_id']], [(int)$m3['party_id'], 1, 2, 970001], 'the account on file: the institution\'s, its own rate code and pipe size kept');
    // recorded before the bill balances: the audit trail in that order; the balances on the account
    $water = (int)DB::value("SELECT MIN(id) FROM audit_trail WHERE id > :a AND record_type = 'water_account' AND action = 'create' AND record_ref LIKE '741263%'", ['a' => $audit]);
    $reason = (string)DB::value('SELECT reason FROM audit_trail WHERE id = :i', ['i' => $water]);
    check($water > 0 && str_contains($reason, 'recorded by the Consolidated Import'), 'the account in the audit trail: recorded by the Consolidated Import (' . $reason . ')');
    $upload = (int)DB::value("SELECT MIN(id) FROM audit_trail WHERE id > :a AND record_type = 'bill_balance_upload' AND action = 'create'", ['a' => $audit]);
    check($upload > $water, '...before the bill balances were posted (the upload of the balances after it)');
    eqm(DB::value("SELECT SUM(total_amount) FROM one_time_bills WHERE member_id = :m AND status = 'unpaid'", ['m' => $w1['pkey']]), '1500.00', 'the one-time balance posted to account 741263');
    eq((int)DB::value('SELECT COUNT(*) FROM installment_schedules s JOIN installment_bills b ON b.installment_id = s.installment_id WHERE b.member_id = :m', ['m' => $w1['pkey']]), 3,
        '...its installment balance in 3 installments');
    eqm(DB::value("SELECT SUM(total_amount) FROM one_time_bills WHERE member_id = :m AND status = 'unpaid'", ['m' => $w2['pkey']]), '200.00', 'the one-time balance of account 771135 on it');
    // the savings, the time deposit and the loan with the numbers of the file
    eq(array_map(fn($r) => [$r['account_no'], $r['status'], Dec::fix($r['balance'])], DB::all("SELECT a.account_no, a.status, a.balance FROM sav_accounts a JOIN sav_products p ON p.id = a.product_id WHERE a.member_id = :m AND p.product_type <> 'time_deposit' ORDER BY a.account_no", ['m' => $m1['id']])),
        [['V70-SA-001', 'active', '1000.00'], ['V70-SA-002', 'active', '250.00']], 'member 1: its two savings accounts made with their numbers and balances');
    $td = DB::row('SELECT p.* FROM td_placements p JOIN sav_accounts a ON a.id = p.account_id WHERE a.member_id = :m', ['m' => $m1['id']]);
    eq([$td['certificate_no'] ?? null, Dec::fix($td['principal'] ?? '0'), $td['status'] ?? null], ['V70-TD-001', '20000.00', 'active'], '...its time deposit with its certificate no.');
    $ln = DB::row('SELECT loan_no, status, principal_balance FROM loan_accounts WHERE member_id = :m', ['m' => $m1['id']]);
    eq([$ln['loan_no'] ?? null, in_array($ln['status'] ?? '', ['current', 'past_due'], true), Dec::fix($ln['principal_balance'] ?? '0')], ['V70-LN-001', true, '20000.00'], '...its loan with its loan no. and what is left');
    // what each line became
    $saved = [];
    foreach (v56Lines($id, 'member', 'saved') as $l) {
        $saved[$l['values']['member_no']] = $l['saved_ref'];
    }
    check(str_contains($saved['V70-001'] ?? '', 'water account 741263 recorded') && str_contains($saved['V70-002'] ?? '', 'water account 771135 recorded'), 'the member lines: the water account recorded (' . json_encode($saved) . ')');
    eqm(DB::value('SELECT COALESCE(SUM(debit) - SUM(credit), 0) FROM journal_lines WHERE txn_id > :v', ['v' => $voucher]), '0', 'every voucher balanced');
    // the same file again: the account no. now on file, the member its holder
    $again = v56Read(v56Csv([v70Member('', 'Reyes', 'Ana', 'REG', '1990-01-01', ['water_account_no' => '741263'])]), 'v70_again.csv');
    v56Check((int)$again['id']);
    $l = array_values(v56Lines((int)$again['id'], 'member'))[0];
    check(str_contains(implode(' ', $l['errors']), 'Water-service account 741263 is member V70-001'), 'the number again for another person: the account is member V70-001\'s now');
    ConsolidatedImport::cancel(ConsolidatedImport::batch((int)$again['id']));
});

test('Version 70: the rate code and pipe size of the page (Values for the blank cells) for the accounts to record; a number taken refused', function () {
    $f = v70Fixture();
    $rows = [
        v70Member('V70-011', 'Abad', 'Lina', 'REG', '1979-03-03', ['water_account_no' => 'V70-90001', 'cut_off_date' => $f['cut']]),
        ['bill_type' => 'One-Time', 'bill_charge_code' => $f['fee'], 'bill_balance' => '75.00'],
        // a rate code only: opened with the next number, the pipe size of the page
        v70Member('V70-012', 'Bayani', 'Rico', 'REG', '1978-04-04', ['water_rate_code' => '1']),
    ];
    $b = v56Read(v56Csv($rows), 'v70_page.csv');
    $id = (int)$b['id'];
    eq([ConsolidatedImport::batch($id)['options']['water_rate_code'], ConsolidatedImport::batch($id)['options']['water_pipe_size']], ['', ''], 'the page: no rate code or pipe size at first');
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $f['cut'], 'class_id' => (string)$f['class'], 'savings_txn_code' => 'INI', 'balancing_account' => '3900']);
    v56Check($id);
    $by = v70By($id);
    check(str_contains(implode(' ', $by['V70-012']['errors']), 'Enter the pipe size'), 'a rate code without a pipe size, none on the page: in red');
    check(str_contains(implode(' ', $by['V70-011']['notes']), 'no rate code yet'), 'a number not on file, no rate code anywhere: recorded without one');
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['water_rate_code' => '1', 'water_pipe_size' => '2']);
    eq([ConsolidatedImport::batch($id)['options']['water_rate_code'], ConsolidatedImport::batch($id)['options']['water_pipe_size']], ['1', '2'], 'the rate code and pipe size of the page kept');
    $sum = v56Check($id);
    $by = v70By($id);
    eq([$sum['bad'], $sum['ready']], [0, true], '...every line good with them');
    check(str_contains(implode(' ', $by['V70-011']['notes']), '(the page\'s), pipe 1/2 inch (the page\'s)') || str_contains(implode(' ', $by['V70-011']['notes']), '(the page\'s), pipe '), 'the account to record: the page\'s rate code and pipe size (' . implode(' ', $by['V70-011']['notes']) . ')');
    check(!str_contains(implode(' ', $by['V70-011']['notes']), 'no rate code yet'), '...no warning');
    v56Save($id);
    $w = DB::row("SELECT w.* FROM water_accounts w WHERE w.account_number = 'V70-90001'");
    eq([(int)$w['rc_id'], (int)$w['pipe_size_id']], [1, 2], 'recorded with the page\'s rate code and pipe size');
    eqm(DB::value("SELECT SUM(total_amount) FROM one_time_bills WHERE member_id = :m AND status = 'unpaid'", ['m' => $w['pkey']]), '75.00', '...its bill balance on it');
    $m12 = DB::row("SELECT * FROM members WHERE member_no = 'V70-012'");
    $w12 = DB::row('SELECT * FROM water_accounts WHERE pkey = :p', ['p' => $m12['water_account_id']]);
    eq([(int)$w12['rc_id'], (int)$w12['pipe_size_id'], (int)$w12['party_id']], [1, 2, (int)$m12['party_id']], 'the rate code alone: an account opened with the next number and the page\'s pipe size');
    check(ctype_digit((string)$w12['account_number']) && !DB::value('SELECT COUNT(*) - 1 FROM water_accounts WHERE account_number = :n', ['n' => $w12['account_number']]), '...a number of its own (' . $w12['account_number'] . ')');
    // a number another account has: refused
    refuses(fn() => WaterAccounts::open(['account_number' => 'W970001', 'lastname' => 'Test', 'firstname' => 'Taken', 'pipe_size_id' => 2], 'water.member_list'), 'already on file', 'a water account no. already on file refused');
});

test('Version 70: Member Information saves a member whose water account has no rate code yet; choosing the rate code and pipe size sets them on the account', function () {
    $m = DB::row("SELECT * FROM members WHERE member_no = 'V70-001'");
    $w = DB::row('SELECT * FROM water_accounts WHERE pkey = :p', ['p' => $m['water_account_id']]);
    // the Water Defaults tab shows the account's values: no rate code, its pipe size; saved as they are
    $v = MemberDefaults::waterView($m);
    eq([$v['water_rc_id'], (int)$v['water_pipe_size_id']], [null, (int)$w['pipe_size_id']], 'the Water Defaults tab: no rate code, the account\'s pipe size');
    DB::update('members', ['water_rc_id' => null, 'water_pipe_size_id' => (int)$w['pipe_size_id'], 'water_zone' => 3], 'id = :id', ['id' => $m['id']]);
    eq(MemberDefaults::applyWater((int)$m['id'], 'coop.member'), (int)$w['pkey'], 'saved as shown: no "choose both" (the member\'s other details can be saved)');
    $after = DB::row('SELECT * FROM water_accounts WHERE pkey = :p', ['p' => $w['pkey']]);
    eq([$after['rc_id'], (int)$after['pipe_size_id'], (int)$after['zone']], [null, (int)$w['pipe_size_id'], 3], '...the account still without a rate code, its zone saved');
    // a pipe size changed without a rate code: both asked
    $other = (int)DB::value('SELECT pipe_size_id FROM water_pipe_sizes WHERE is_active = 1 AND pipe_size_id <> :p ORDER BY pipe_size_id LIMIT 1', ['p' => $w['pipe_size_id']]);
    DB::update('members', ['water_pipe_size_id' => $other], 'id = :id', ['id' => $m['id']]);
    refuses(fn() => MemberDefaults::applyWater((int)$m['id'], 'coop.member'), 'Choose both', 'another pipe size without a rate code: both asked');
    DB::update('members', ['water_rc_id' => 1, 'water_pipe_size_id' => 2], 'id = :id', ['id' => $m['id']]);
    MemberDefaults::applyWater((int)$m['id'], 'coop.member');
    $after = DB::row('SELECT * FROM water_accounts WHERE pkey = :p', ['p' => $w['pkey']]);
    eq([(int)$after['rc_id'], (int)$after['pipe_size_id']], [1, 2], 'the rate code and pipe size chosen: set on the account');
});

test('Version 70: Import Members takes no date of birth for Associate - Joint, Regular - Joint and Associate - Institutional (by code or name); the other types still need it; saved with none', function () {
    Auth::actAs($GLOBALS['adminId']);
    CsvImports::$memo = false;
    $base = ['middle_name' => '-', 'membership_date' => '2026-01-01', 'barangay' => 'Poblacion', 'city' => 'Argao', 'province' => 'Cebu'];
    $rows = [
        v70ImportRow(2, $base + ['last_name' => 'Joint', 'first_name' => 'Ana and Ben', 'member_type' => 'Associate - Joint']),
        v70ImportRow(3, $base + ['last_name' => 'Joint', 'first_name' => 'Carla and Dan', 'member_type' => 'RGJ']),
        v70ImportRow(4, $base + ['last_name' => 'Argao Water Users', 'first_name' => 'Association', 'member_type' => 'ASSOCIATE - INSTITUTIONAL']),
        v70ImportRow(5, $base + ['last_name' => 'Single', 'first_name' => 'Ella', 'member_type' => 'REG']),
        v70ImportRow(6, $base + ['last_name' => 'Single', 'first_name' => 'Fe', 'member_type' => 'Associate - Individual']),
        v70ImportRow(7, $base + ['last_name' => 'Joint', 'first_name' => 'Gil and Hana', 'member_type' => 'ASJ', 'birth_date' => '13/40/2000']),
        v70ImportRow(8, $base + ['last_name' => 'Joint', 'first_name' => 'Ana and Ben', 'member_type' => 'ASJ']),
        v70ImportRow(9, $base + ['last_name' => 'Joint', 'first_name' => 'Ivy and Jun', 'member_type' => 'ASJ', 'birth_date' => '1970-05-05']),
        // "Associate" alone (picture 1 of the workbook): three member types begin with it
        v70ImportRow(10, $base + ['last_name' => 'Assoc', 'first_name' => 'Kara', 'member_type' => 'Associate', 'birth_date' => '1971-06-06']),
    ];
    [$checked] = CsvImports::check('members', $rows, []);
    $e = array_map(fn($r) => implode(' ', $r['_errors']), $checked);
    eq([$e[0], $e[1], $e[2]], ['', '', ''], 'Associate - Joint (by name), Regular - Joint (by code), Associate - Institutional (in capitals): no date of birth needed');
    check(str_starts_with($e[3], 'Enter the date of birth. It may be left blank only for ') && str_starts_with($e[4], 'Enter the date of birth.'), 'Regular and Associate - Individual: still needed');
    check(str_contains($e[5], 'is not a date'), 'a joint member\'s date of birth given wrong: in red');
    check(str_contains($e[6], 'The same name, with no date of birth, is also on line 2 of the file'), 'the same joint name twice with no date of birth: in red');
    eq($e[7], '', 'a joint member with a date of birth: as before');
    check(str_starts_with($e[8], 'Member type "Associate" is not on Member Types: write one of ') && str_contains($e[8], 'Associate - Individual (ASI)') && str_contains($e[8], 'Associate - Joint (ASJ)')
        && str_contains($e[8], 'Associate - Institutional (ASN)') && str_ends_with($e[8], ', or choose it.') && in_array('member_type', array_keys(CsvReview::named($checked[8]['_errors'], CsvImports::cols('members'), (array)($checked[8]['_cells'] ?? []))), true),
        'the member type "Associate": the three types it begins named, the cell in red (' . $e[8] . ')');
    [$xyz] = CsvImports::check('members', [v70ImportRow(2, $base + ['last_name' => 'X', 'first_name' => 'Y', 'member_type' => 'XYZ', 'birth_date' => '1971-06-06'])], []);
    eq($xyz[0]['_errors'], ['Member type "XYZ" is not on Member Types.'], '...a member type that begins none: as before');
    eq(CsvImports::cols('members')['birth_date']['req'], true, 'the column still in the file (most members need it)');
    check(str_contains(CsvImports::cols('members')['birth_date']['hint'], 'May be left blank for a joint or institutional member type'), '...its hint says when it may be blank');
    $names = CsvImports::birthOptionalTypes();
    sort($names);
    eq($names, ['Associate - Institutional', 'Associate - Joint', 'Regular - Joint'], 'the member types that may leave it blank: the three of the workbook');
    $r = CsvImports::post('members', [$rows[0], $rows[1], $rows[2], $rows[7]], [], 'v70_members.csv', 'coop.members');
    eq(count($r['refs']), 4, 'uploaded');
    $saved = DB::all("SELECT m.full_name, m.birth_date, t.code FROM members m JOIN member_types t ON t.id = m.member_type_id WHERE m.member_no IN ('" . implode("','", $r['refs']) . "') ORDER BY m.id");
    eq(array_map(fn($x) => [$x['code'], $x['birth_date']], $saved), [['ASJ', null], ['RGJ', null], ['ASN', null], ['ASJ', '1970-05-05']], 'saved with no date of birth (NULL), of their member types');
    // the same joint name with no date of birth on file now: the same member
    [$again] = CsvImports::check('members', [v70ImportRow(2, $base + ['last_name' => 'Joint', 'first_name' => 'Ana and Ben', 'member_type' => 'ASJ'])], []);
    check(str_contains(implode(' ', $again[0]['_errors']), 'Joint, Ana and Ben, with no date of birth, is already a member: ' . $r['refs'][0] . '.'), 'the same joint name again: already a member');
    CsvImports::$memo = false;
});

test('Version 70: the Consolidated Import keys a joint member with no date of birth by its name; a member on file named again by that name gets its member no. asked', function () {
    $f = v70Fixture();
    $joint = (string)DB::value("SELECT member_no FROM members WHERE full_name = 'Joint, Ana and Ben'");
    $b = v56Read(v56Csv([
        v70Member('', 'Joint', 'Ana and Ben', 'ASJ', '', ['savings_code' => '03', 'savings_balance' => '10.00']),
        v70Member('V70-021', 'Joint', 'Kim and Lou', 'Regular - Joint', '', ['savings_code' => '03', 'savings_balance' => '10.00']),
    ]), 'v70_keys.csv');
    $id = (int)$b['id'];
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $f['cut'], 'savings_txn_code' => 'INI', 'balancing_account' => '3900']);
    v56Check($id);
    $lines = array_values(v56Lines($id, 'member'));
    check(str_contains(implode(' ', $lines[0]['errors']), 'with no date of birth, is already a member: ' . $joint . '. To add the accounts to that member, enter member no. ' . $joint . ' on this line.'),
        'a joint member on file by its name with no date of birth: its member no. asked');
    eq($lines[1]['errors'], [], 'another joint member with no date of birth: good');
    eq((string)DB::value('SELECT key_person FROM coop_import_lines WHERE id = :i', ['i' => $lines[1]['id']]), 'joint, kim and lou|', '...found by its name with no date of birth');
    ConsolidatedImport::cancel(ConsolidatedImport::batch($id));
});
