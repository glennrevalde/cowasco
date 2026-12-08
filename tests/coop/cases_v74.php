<?php
declare(strict_types=1);

/**
 * Version 74 (workbook v33, and the user's message of 8 December 2026 on the water bills):
 *  - Member Center: the filter Per account (Share Capital, Savings, Time Deposit, Loans, Water Bill) and the column
 *    Water Bill (the balance of the member's water bills);
 *  - the water bills shown one row per bill date, never added up per account ("the water bill should be displayed per
 *    bill date, do not lump"), and the Consolidated Import saving each bill row as its own bill on its bill date;
 *  - Consolidated Import: Show only with problem, the lines in red by problem;
 *  - Members & Others > Batch Member Edit: the members found by filters, the details chosen, edited in a grid (all or
 *    none) or one value for every member found.
 * The pages over HTTP are tested in tests/water/e2e_http.php, section v74.
 */

/** A member of the version 74 tests (active), with some details given */
function v74Member(string $last, string $first, array $more = []): int
{
    return coop_fx_member($GLOBALS['ids'], $last, $first, $more);
}

test('Version 74: Member Center filters the members per account (share capital, savings, time deposit, loans, water bill) and shows the balance of their water bills, one row per bill date on the member', function () {
    $f = v72Fixture();
    $loan = ['loan_name' => 'Regular Loan', 'loan_principal' => '12000.00', 'loan_term' => '12 months', 'loan_mode' => 'Monthly', 'loan_amort_type' => 'Diminishing, equal amortization',
        'loan_rate' => '18', 'loan_release_date' => $f['release'], 'loan_principal_paid' => '2000.00', 'loan_interest_paid' => '800.00', 'loan_penalties_paid' => '0'];
    $d = fn(int $days) => date('Y-m-d', strtotime($f['cut'] . ' -' . $days . ' days'));
    $rows = [
        v73Member('V74-001', 'Acosta', 'Ana', ['savings_code' => '01', 'savings_balance' => '500.00']),
        v73Member('V74-002', 'Bautista', 'Ben', []),
        $loan,
        // three water bills of one account, each on its own bill date (and two on one date), the account of a member
        v73Member('V74-003', 'Cruz', 'Carla', ['water_account_no' => 'V74-W003', 'water_zone' => '1']),
        ['bill_charge_code' => $f['water_code'], 'bill_balance' => '300.00', 'bill_date' => $d(60)],
        ['bill_charge_code' => $f['water_code'], 'bill_balance' => '125.50', 'bill_date' => $d(30)],
        ['bill_charge_code' => $f['water_code'], 'bill_balance' => '80.25', 'bill_date' => $d(30)],
        ['bill_charge_code' => $f['water_code'], 'bill_balance' => '210.00', 'bill_date' => $f['cut']],
        v73Member('V74-004', 'Dela Cruz', 'Dina', []),
        ['td_principal' => '20000.00', 'td_date_deposited' => $d(60), 'td_term' => '180', 'td_rate' => '4', 'td_product' => '04'],
    ];
    [$id, $sum] = v72File($rows, 'v74_accounts.csv', $f['cut']);
    eq($sum['bad'], 0, 'the file: nothing in red');
    v56Save($id);
    $by = fn(string $kind) => DB::column("SELECT m.member_no FROM members m WHERE m.member_no LIKE 'V74-00%' AND " . Members::accountKindSql($kind) . ' ORDER BY m.member_no');
    eq(array_keys(Members::accountKindOptions()), ['share_capital', 'savings', 'time_deposit', 'loans', 'water_bill'], 'the choices of Per account, as the workbook names them');
    eq($by('savings'), ['V74-001'], 'Savings: the member with an open savings account');
    eq($by('loans'), ['V74-002'], 'Loans: the member with an open loan');
    eq($by('water_bill'), ['V74-003'], 'Water Bill: the member with a water-service account');
    eq($by('time_deposit'), ['V74-004'], 'Time Deposit: the member with an open time deposit');
    $shareNos = DB::column("SELECT DISTINCT m.member_no FROM members m JOIN sav_accounts a ON a.member_id = m.id JOIN sav_products p ON p.id = a.product_id
                             WHERE m.member_no LIKE 'V74-00%' AND p.product_type = 'share_capital' AND a.status <> 'closed' ORDER BY m.member_no");
    eq($by('share_capital'), $shareNos, 'Share Capital: the members with an open share capital account');
    // a closed account is not counted
    $acct = (int)DB::value("SELECT a.id FROM sav_accounts a JOIN members m ON m.id = a.member_id JOIN sav_products p ON p.id = a.product_id WHERE m.member_no = 'V74-001' AND p.product_type IN ('ordinary', 'special')");
    DB::update('sav_accounts', ['status' => 'closed'], 'id = :id', ['id' => $acct]);
    eq($by('savings'), [], 'a closed savings account: the member is not found');
    DB::update('sav_accounts', ['status' => 'active'], 'id = :id', ['id' => $acct]);
    check(Members::accountKindSql('nothing') === null, 'an unknown kind: no condition');

    // the bills: each row of the file its own bill on its bill date, never added up per account
    $m3 = DB::row("SELECT * FROM members WHERE member_no = 'V74-003'");
    $bills = DB::all('SELECT b.billing_date, b.amount_due FROM water_accounts w JOIN bill_readings b ON b.member_id = w.pkey WHERE w.party_id = :p ORDER BY b.billing_date, b.reading_id', ['p' => $m3['party_id']]);
    eq(array_map(fn($b) => [substr((string)$b['billing_date'], 0, 10), Dec::fix($b['amount_due'])], $bills),
        [[$d(60), '300.00'], [$d(30), '125.50'], [$d(30), '80.25'], [$f['cut'], '210.00']], 'saved: four bills, each on its bill date with its own amount (two on one date kept apart)');
    $inv = DB::all("SELECT t.txn_date, t.total FROM bill_readings b JOIN transactions t ON t.id = b.billing_journal_voucher_id JOIN water_accounts w ON w.pkey = b.member_id
                     WHERE w.party_id = :p ORDER BY t.txn_date, t.id", ['p' => $m3['party_id']]);
    eq(array_map(fn($t) => [$t['txn_date'], Dec::fix($t['total'])], $inv), [[$d(60), '300.00'], [$d(30), '125.50'], [$d(30), '80.25'], [$f['cut'], '210.00']],
        '...each with its own invoice dated on its bill date');

    // the column Water Bill: the open balance of the member's water bills, as the member's balances show it
    $page = DB::all("SELECT * FROM members WHERE member_no LIKE 'V74-00%' ORDER BY member_no");
    $wb = Members::waterBalances($page);
    eq($wb, [(int)$m3['id'] => '715.75'], 'Water Bill: 715.75 for the member with the account; no figure for the members without one');
    eq($wb[(int)$m3['id']], MemberBalances::waterBalance($m3), '...the same as the member\'s balances');
    eq(Members::waterBalances([]), [], 'no member: nothing');

    // the member's water bills: one row per bill date, oldest first; a row opens that one bill
    $l1 = MemberBalances::level1($m3, 'water');
    eq(array_map(fn($r) => [$r['date'], $r['amount'], $r['balance']], $l1['rows']), [[$d(60), '300.00', '300.00'], [$d(30), '125.50', '125.50'], [$d(30), '80.25', '80.25'], [$f['cut'], '210.00', '210.00']],
        'Water bills: one row per bill, by its bill date (not one row per account or bill code)');
    eq(array_column($l1['columns'], 'label'), ['Bill date', 'Bill', 'Billed', 'Paid', 'Balance'], '...the columns');
    eq($l1['total'], '715.75', '...and the total still owed');
    check((bool)preg_match('/^bw\d+$/', $l1['rows'][1]['drill']), 'a row opens its bill: ' . $l1['rows'][1]['drill']);
    $l2 = MemberBalances::level2($m3, 'water', $l1['rows'][1]['drill']);
    eq([$l2['total'], count($l2['sections'][0]['tables'][0]['rows']), $l2['sections'][0]['facts']['Bill date'] ?? ''], ['125.50', 1, fdate($d(30))], 'the bill of that date alone, with its payments');
    check(str_ends_with($l2['name'], 'dated ' . fdate($d(30))), 'its name says its date: ' . $l2['name']);
    check(MemberBalances::level2($m3, 'water', 'bw999999999') === null, 'a bill that is not the member\'s: nothing');
    $byCode = MemberBalances::level2($m3, 'water', 'c' . (int)DB::value('SELECT code_id FROM bill_codes WHERE code = :c', ['c' => $f['water_code']]));
    eq(count($byCode['sections'][0]['tables'][0]['rows']), 4, 'the bills of a bill code (a report\'s link) still open, every bill in date order');
});

test('Version 74: Consolidated Import, Show only with problem: the lines in red grouped by problem (names, numbers, dates and amounts left out), a problem\'s lines alone', function () {
    $f = v72Fixture();
    eq(ConsolidatedImport::problemText('Albarracin, Antonio, born 01/01/2000, is already a member: 105363. To add the accounts to that member, enter member no. 105363 on this line.', ['Albarracin', 'Antonio']),
        '..., born ..., is already a member: ... To add the accounts to that member, enter member no. ... on this line.', 'a member\'s name, date and numbers as "..."');
    eq(ConsolidatedImport::problemText('Account 41016 already has a water bill of the former system dated 07/02/2025 (WTR-4242, 174.00, billing period FORMER-20250702): this file was saved before.'),
        'Account ... already has a water bill of the former system dated ... (..., billing period ...): this file was saved before.', 'an account no., a date, a reference, an amount and a period code as "..."');
    eq(ConsolidatedImport::problemText('Lines 4, 9 and 12 have member type "Associate X": write one of REG, ASI.'), 'Lines ... have member type "...": write one of REG, ASI.', 'line numbers and a value in quotes as "..."');
    eq(ConsolidatedImport::problemText('Member 101853 already has Regular Savings account 00101853031 with transactions.'), 'Member ... already has Regular Savings account ... with transactions.', 'the product\'s name kept, the numbers not');
    $rows = [
        v73Member('V74-101', 'Zamora', 'Zeny', ['member_type' => 'V74 NO SUCH TYPE']),
        v73Member('V74-102', 'Yap', 'Yolanda', ['member_type' => 'V74 NO SUCH TYPE']),
        v73Member('V74-103', 'Xavier', 'Xena', ['membership_date' => 'not a date']),
        v73Member('V74-104', 'Wong', 'Wilma', []),
    ];
    [$id, $sum] = v72File($rows, 'v74_problems.csv', $f['cut']);
    $b = ConsolidatedImport::batch($id);
    eq(ConsolidatedImport::badLines($b, 'member'), 3, 'three member lines in red');
    $p = ConsolidatedImport::problems($b, 'member');
    eq(count($p), 2, 'two problems: ' . implode(' | ', array_column($p, 'text')));
    eq($p[0]['lines'], 2, 'the most frequent first: the member type of two lines, one problem');
    check(!str_contains($p[0]['text'], 'Zamora') && !str_contains($p[0]['text'], 'Yap'), '...told without the members\' names: ' . $p[0]['text']);
    check(str_contains($p[0]['example'], 'V74 NO SUCH TYPE'), '...an example as the line has it: ' . $p[0]['example']);
    $lines = ConsolidatedImport::lines($b, 'member', ['status' => 'pending', 'bad' => 1, 'problem' => $p[0]['key']], 1);
    eq(array_map(fn($l) => $l['values']['last_name'], $lines['lines']), ['Zamora', 'Yap'], 'the problem chosen: its two lines alone');
    eq(ConsolidatedImport::lines($b, 'member', ['status' => 'pending', 'bad' => 1], 1)['total'], 3, 'Show only with problem: the three lines in red, not the good one');
    eq(ConsolidatedImport::lines($b, 'member', ['status' => 'pending', 'bad' => 1, 'problem' => 'nosuchkey'], 1)['total'], 0, 'a problem no longer there: no line');
    eq(ConsolidatedImport::problems($b, 'loan'), [], 'a kind with no line in red: no problem');
    refuses(fn() => ConsolidatedImport::problems($b, 'nothing'), 'Choose what to show', 'an unknown kind');
    ConsolidatedImport::cancel($b);
});

test('Version 74: Batch Member Edit: every detail of the membership can be chosen; the filters (member type, sex, per account, account class, address sub-group ...) find the members; a value is checked as the member form checks it', function () {
    MemberBatch::reset();
    $fields = MemberBatch::fields();
    foreach (['member_type_id', 'last_name', 'first_name', 'institution_name', 'birth_date', 'gender', 'civil_status', 'tin', 'mobile', 'email', 'res_barangay', 'prov_city', 'off_street',
              'education', 'occupation', 'employment_type', 'membership_date', 'subscribed_shares', 'par_value', 'cluster_id', 'segment_id', 'account_officer_id',
              'account_class', 'account_group', 'address_subgroup', 'savings_group', 'alert_note', 'notes', 'water_zone', 'water_rc_id', 'water_connection_status'] as $k) {
        check(isset($fields[$k]), 'the detail ' . $k . ' can be chosen');
    }
    check(isset($fields['branch_id']), 'the branch, the cooperative having several');
    foreach (['member_no', 'status', 'hold_flag', 'photo_file', 'party_id'] as $k) {
        check(!isset($fields[$k]), 'not here: ' . $k . ' (Member Information)');
    }
    eq(array_values(array_unique(array_column($fields, 'group'))), array_keys(MemberBatch::GROUPS), 'the details in the groups of Member Information, in order');
    eq(MemberBatch::chosen(''), MemberBatch::DEFAULT_FIELDS, 'nothing chosen: the first choice (member type, sex, civil status, address sub-group, account class)');
    eq(MemberBatch::chosen(['gender', 'nope', 'gender', 'tin']), ['gender', 'tin'], 'the details chosen, unknown ones and repeats dropped');
    eq(MemberBatch::chosen('notes,gender'), ['notes', 'gender'], '...or as a list in the address');

    // the checks of a value
    eq(MemberBatch::clean('birth_date', '03/14/1985'), ['1985-03-14', null], 'a date as MM/DD/YYYY');
    eq(MemberBatch::clean('birth_date', 'x')[1], 'Enter a date (YYYY-MM-DD or MM/DD/YYYY).', 'not a date');
    eq(MemberBatch::clean('membership_date', date('Y-m-d', strtotime('+3 days')))[1], 'The date cannot be after today.', 'a membership date after today');
    eq(MemberBatch::clean('gender', 'female'), ['F', null], 'a choice by its name');
    eq(MemberBatch::clean('civil_status', 'Divorced')[1], '"Divorced" is not one of the choices of civil status.', 'not one of the choices');
    eq(MemberBatch::clean('last_name', ' ', 'individual')[1], 'Enter the last name.', 'a person\'s last name is needed');
    eq(MemberBatch::clean('last_name', '', 'joint'), [null, null], '...not a joint account\'s');
    eq(MemberBatch::clean('institution_name', '', 'institutional')[1], 'Enter the name of the joint account or institution.', 'an institution\'s name is needed');
    eq(MemberBatch::clean('member_type_id', '')[1], 'Enter the member type.', 'the member type is needed');
    eq(MemberBatch::clean('subscribed_shares', '12a')[1], 'Enter a whole number.', 'shares: a whole number');
    eq(MemberBatch::clean('par_value', '1,000'), ['1000.00', null], 'an amount with a comma');
    eq(MemberBatch::clean('par_value', '0')[1], 'Enter an amount more than zero.', 'a par value of zero');
    eq(MemberBatch::clean('email', 'not-mail')[1], 'The e-mail address is not valid.', 'an e-mail address');
    eq(MemberBatch::clean('suffix', str_repeat('x', 11))[1], 'Up to 10 characters.', 'too long');
    eq(MemberBatch::clean('water_sequence', 'A#1')[1], 'Letters, numbers, spaces, periods, underscores, slashes and hyphens only.', 'a meter sequence as Water Defaults checks it');
    eq(MemberBatch::clean('water_connection_status', '')[1], 'Choose the water: connection status.', 'the connection status cannot be blank');
    eq(MemberBatch::clean('nope', 'x')[1], 'This detail cannot be changed here.', 'an unknown detail');

    // the filters
    $a = v74Member('V74Filter', 'Alma', ['gender' => 'F']);
    $b = v74Member('V74Filter', 'Bert', ['gender' => 'M']);
    $c = v74Member('V74Filter', 'Cita', ['gender' => 'F']);
    DB::update('members', ['address_subgroup' => 'V74 Purok 1', 'account_class' => null], 'id IN (' . $a . ',' . $b . ')');
    DB::update('members', ['gender' => null, 'civil_status' => null], 'id = :id', ['id' => $c]);
    $found = function (array $g) {
        [$w, $p] = MemberBatch::where(MemberBatch::filters($g + ['q' => 'V74Filter']));
        return array_map('intval', DB::column("SELECT m.id FROM members m WHERE $w ORDER BY m.id", $p));
    };
    eq($found([]), [$a, $b, $c], 'by name');
    eq($found(['gender' => 'F']), [$a], 'Sex: female');
    eq($found(['gender' => 'none']), [$c], 'Sex: not given');
    eq($found(['civil' => 'none']), [$c], 'Civil status: not given');
    eq($found(['address_subgroup' => 'V74 Purok 1']), [$a, $b], 'Address sub-group');
    eq($found(['address_subgroup' => '(none)']), [$c], 'Address sub-group: none given');
    eq($found(['account_class' => '(none)']), [$a, $b, $c], 'Account class: none given');
    eq($found(['acct' => 'loans']), [], 'Per account: loans (none of them has one)');
    eq($found(['type' => (string)DB::value("SELECT id FROM member_types WHERE code = 'REG'")]), [$a, $b, $c], 'Member type');
    eq($found(['since_from' => '2022-01-15', 'since_to' => '2022-01-15']), [$a, $b, $c], 'Member since');
    eq($found(['since_from' => '2022-01-16']), [], '...after it: none');
    eq(MemberBatch::filters(['gender' => 'X', 'acct' => 'nope', 'q' => ['array'], 'since_from' => 'x'])['gender'] . '|' . MemberBatch::filters(['acct' => 'nope'])['acct'] . '|' . MemberBatch::filters(['q' => ['x']])['q'], '||',
        'an unknown value of a filter is dropped');
    eq(MemberBatch::count(MemberBatch::filters(['q' => 'V74Filter', 'gender' => 'M'])), 1, 'how many the filters find');
    $page = MemberBatch::page(MemberBatch::filters(['q' => 'V74Filter']), ['gender', 'address_subgroup', 'par_value', 'membership_date'], 1, 25);
    eq(array_map(fn($r) => [$r['gender'], $r['address_subgroup'], $r['par_value'], $r['membership_date']], array_values($page)),
        [['F', 'V74 Purok 1', '100.00', '2022-01-15'], ['M', 'V74 Purok 1', '100.00', '2022-01-15'], ['', '', '100.00', '2022-01-15']], 'a page of the grid: the values of the details chosen');
});

test('Version 74: Batch Member Edit saves the grid all or none, each member as Member Information saves it (its name everywhere, its TIN and mobile kept, the audit trail)', function () {
    MemberBatch::reset();
    $a = v74Member('V74Save', 'Andres', ['mobile' => '09170000001']);
    $b = v74Member('V74Save', 'Belen', ['tabs' => ['contacts' => [['contact_type' => 'mobile', 'country_code' => '63', 'number' => '09179999999', 'is_primary' => 1]]]]);
    DB::update('members', ['tin' => '123-456-789', 'mobile' => '09171112222'], 'id = :id', ['id' => $b]);
    DB::run('UPDATE other_names SET tin = :t WHERE member_id = :m', ['t' => '123-456-789', 'm' => $b]);
    $before = DB::row('SELECT * FROM members WHERE id = :id', ['id' => $a]);
    // one wrong value: nothing saved, the wrong one said
    $r = MemberBatch::save([$a => ['civil_status' => 'single', 'gender' => 'M'], $b => ['last_name' => '', 'par_value' => '-1']]);
    eq($r['errors'] ?? null, [$b => ['last_name' => 'Enter the last name.', 'par_value' => 'Enter an amount more than zero.']], 'two wrong values of one member: said on their cells');
    eq(DB::value('SELECT civil_status FROM members WHERE id = :id', ['id' => $a]), $before['civil_status'], '...and the good member is not saved either (all or none)');
    eq(MemberBatch::save([999999999 => ['gender' => 'M']])['errors'] ?? null, [999999999 => ['_' => 'This member is no longer on file.']], 'a member no longer on file');
    refuses(fn() => MemberBatch::save([]), 'Nothing was changed', 'no change');
    // the values as they are: nothing to save
    eq(MemberBatch::save([$a => ['gender' => $before['gender'], 'par_value' => '100']]), ['saved' => 0, 'rows' => []], 'the values already so: nothing saved');
    // a grouping list's value must be on its list, as on Member Information
    eq(MemberBatch::save([$b => ['address_subgroup' => 'V74 Purok 2']])['errors'][$b]['address_subgroup'] ?? '', '"V74 Purok 2" is not one of the choices of address sub-group.', 'an address sub-group not on its list: refused');
    Members::saveSubgroup(null, 'V74 Purok 2', 0, true, 'coop.member');
    MemberBatch::reset();
    $audit0 = (int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE record_type = 'member_batch'");
    // saved
    $r = MemberBatch::save([$a => ['civil_status' => 'single', 'gender' => 'M', 'occupation' => 'Farmer'], $b => ['first_name' => 'Belinda', 'middle_name' => 'Cruz', 'address_subgroup' => 'V74 Purok 2']]);
    eq($r['saved'] ?? null, 2, 'two members saved' . (isset($r['errors']) ? ': ' . json_encode($r['errors']) : ''));
    eq([$r['rows'][$a]['civil_status'], $r['rows'][$a]['gender'], $r['rows'][$b]['full_name']], ['single', 'M', 'V74Save, Belinda C.'], 'the values as now kept, and the new name');
    $ma = DB::row('SELECT * FROM members WHERE id = :id', ['id' => $a]);
    $mb = DB::row('SELECT * FROM members WHERE id = :id', ['id' => $b]);
    eq([$ma['civil_status'], $ma['gender'], $ma['occupation'], $ma['mobile'], $ma['birth_date'], $ma['res_street']], ['single', 'M', 'Farmer', '09170000001', $before['birth_date'], $before['res_street']],
        'the member: the details changed, the others as they were');
    eq([$mb['full_name'], $mb['address_subgroup'], $mb['tin'], $mb['mobile']], ['V74Save, Belinda C.', 'V74 Purok 2', '123-456-789', '09171112222'],
        'the other: its name made again; its TIN kept; its mobile kept (not replaced by the first mobile of its contacts)');
    eq(DB::row('SELECT name, tin FROM other_names WHERE member_id = :m', ['m' => $b]), ['name' => 'V74Save, Belinda C.', 'tin' => '123-456-789'], 'its name on the names list, its TIN kept there');
    eq((string)DB::value('SELECT legal_name FROM parties WHERE id = :p', ['p' => $mb['party_id']]), (string)Party::personName('Belinda', 'Cruz', 'V74Save', ''), 'its party (customer, supplier) named so too');
    eq((int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE record_type = 'member_batch'"), $audit0 + 1, 'one line of Batch Member Edit in the audit trail');
    $log = DB::row("SELECT * FROM audit_trail WHERE record_type = 'member_batch' ORDER BY id DESC LIMIT 1");
    check(str_contains((string)$log['reason'], 'Civil status') && str_contains((string)$log['reason'], 'First name') && $log['page_key'] === MemberBatch::PAGE, 'it says what changed: ' . $log['reason']);
    check((int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE record_type = 'member' AND record_id = :m AND action = 'edit' AND page_key = :p", ['m' => $b, 'p' => MemberBatch::PAGE]) === 1,
        'and each member its own edit, as Member Information writes it');
    // what Member Information checks too
    $c = v74Member('V74Save', 'Carmen');
    DB::update('members', ['passbook_no' => 'V74-PB1'], 'id = :id', ['id' => $c]);
    eq(MemberBatch::save([$a => ['passbook_no' => 'V74-PB1']])['errors'][$a]['passbook_no'] ?? '', 'Passbook no. V74-PB1 is given to member ' . DB::value('SELECT member_no FROM members WHERE id = :id', ['id' => $c]) . '.',
        'a passbook no. of another member');
    eq(MemberBatch::save([$a => ['last_name' => 'V74Save', 'first_name' => 'Carmen']])['errors'][$a]['_'] ?? '',
        'A member with the same name and date of birth already exists (member no. ' . DB::value('SELECT member_no FROM members WHERE id = :id', ['id' => $c]) . '). Tick "This is a different person" to save anyway.',
        'a new name another member has, with the same date of birth: refused as Member Information refuses it');
    eq(DB::value('SELECT first_name FROM members WHERE id = :id', ['id' => $a]), 'Andres', '...nothing saved');
    $joint = (int)DB::value("SELECT id FROM member_types WHERE member_kind = 'joint' AND is_active = 1 LIMIT 1");
    if ($joint) {
        DB::update('members', ['member_kind' => 'joint', 'institution_name' => 'V74 Joint Account', 'member_type_id' => $joint], 'id = :id', ['id' => $c]);
        $reg = (string)DB::value("SELECT id FROM member_types WHERE code = 'REG'");
        check(str_starts_with(MemberBatch::save([$c => ['member_type_id' => $reg]])['errors'][$c]['member_type_id'] ?? '', 'Choose a member type of a joint account'), 'a joint account given a person\'s member type: refused');
    }
});

test('Version 74: Batch Member Edit gives one value to every member found, a step at a time; a member that cannot take it is left as it is; the Water Defaults go to the member\'s water-service account', function () {
    MemberBatch::reset();
    $ids = [];
    foreach (['Ada', 'Bob', 'Cy', 'Dee'] as $n) {
        $ids[] = v74Member('V74All', $n, ['gender' => 'F']);
    }
    DB::update('members', ['civil_status' => 'widowed'], 'id = :id', ['id' => $ids[1]]);
    $f = MemberBatch::filters(['q' => 'V74All']);
    $r = MemberBatch::setAll($f, 'civil_status', 'Widowed', 0);
    eq([$r['done'], $r['saved'], $r['same'], $r['skipped'], $r['total']], [true, 3, 1, [], 4], 'civil status "Widowed" for the four: three changed, one already so');
    eq(DB::column("SELECT DISTINCT civil_status FROM members WHERE last_name = 'V74All'"), ['widowed'], 'every member found has it');
    $log = DB::row("SELECT * FROM audit_trail WHERE record_type = 'member_batch' ORDER BY id DESC LIMIT 1");
    eq([$log['record_ref'], $log['reason']], ['Batch Member Edit: Civil status set for 3 member(s)', 'Civil status = Widowed for the members found'], 'the audit trail: the detail, the value and how many');
    // the next step goes on after the last member done
    $r = MemberBatch::setAll($f, 'occupation', 'Vendor', $ids[1]);
    eq([$r['saved'], $r['after']], [2, $ids[3]], 'from the member after the one given: the two others');
    eq(DB::column("SELECT occupation FROM members WHERE last_name = 'V74All' ORDER BY id"), ['Teacher', 'Teacher', 'Vendor', 'Vendor'], '...the first two as they were');
    // a member that cannot take the value: left as it is, with the reason
    DB::update('members', ['member_kind' => 'joint', 'institution_name' => 'V74All Joint', 'last_name' => 'V74All'], 'id = :id', ['id' => $ids[3]]);
    refuses(fn() => MemberBatch::setAll($f, 'last_name', 'X', 0), 'each member\'s own', 'a member\'s own detail (a name) is not given to every member');
    refuses(fn() => MemberBatch::setAll($f, 'gender', 'Unknown', 0), '"Unknown" is not one of the choices of sex', 'a value no member can take: refused before any member is changed');
    refuses(fn() => MemberBatch::setAll($f, 'nope', 'x', 0), 'Choose the detail to set', 'an unknown detail');
    $joint = (int)DB::value("SELECT id FROM member_types WHERE member_kind = 'joint' AND is_active = 1 LIMIT 1");
    if ($joint) {
        DB::update('members', ['member_type_id' => $joint], 'id = :id', ['id' => $ids[3]]);
        $r = MemberBatch::setAll($f, 'member_type_id', (string)DB::value("SELECT id FROM member_types WHERE code = 'REG'"), 0);
        eq([$r['saved'], $r['same'], count($r['skipped'])], [0, 3, 1], 'a person\'s member type for every member: the joint account left as it is');
        check(str_contains($r['skipped'][0][0], (string)DB::value('SELECT member_no FROM members WHERE id = :id', ['id' => $ids[3]])) && str_starts_with($r['skipped'][0][1], 'Choose a member type of a joint account'),
            '...listed (member no. and name) with the reason: ' . implode(': ', $r['skipped'][0]));
    }

    // the Water Defaults: on the member, and on its water-service account
    $m = DB::row("SELECT * FROM members WHERE member_no = 'V74-003'");
    if ($m && MemberBatch::waterEditable()) {
        $r = MemberBatch::save([(int)$m['id'] => ['water_zone' => '7', 'water_sequence' => 'V74-SEQ-1']]);
        eq($r['saved'] ?? null, 1, 'the zone and the meter sequence of a member with a water-service account: saved');
        $w = DB::row("SELECT zone, meter_sequence FROM water_accounts WHERE account_number = 'V74-W003'");
        eq([(string)$w['zone'], (string)$w['meter_sequence']], ['7', 'V74-SEQ-1'], '...on its water-service account too, as the member form does');
        eq([$r['rows'][(int)$m['id']]['water_zone'], $r['rows'][(int)$m['id']]['water_sequence']], ['7', 'V74-SEQ-1'], '...and shown so in the grid');
        eq(MemberBatch::save([(int)$m['id'] => ['water_connection_date' => '2026-05-01', 'water_disconnection_date' => '2026-04-01']])['errors'][(int)$m['id']]['water_disconnection_date'] ?? '',
            'The disconnection date cannot be before the connection date.', 'a disconnection date before the connection date');
    }
});

test('Version 74: Batch Member Edit is a page of Members & Others under Member Center, given to the roles of Member Information; the confidential details and the Water Defaults only for the users who may see and change them', function () {
    $page = DB::row("SELECT p.*, o.sort_order AS after FROM pages p JOIN pages o ON o.page_key = 'coop.members' WHERE p.page_key = 'coop.member_batch'");
    check($page !== null, 'the page is there');
    eq([$page['name'], (int)$page['show_in_menu'], $page['menu_group']], ['Batch Member Edit', 1, 'Transactions'], 'named Batch Member Edit, in the menu, under Transactions');
    check((int)$page['sort_order'] > (int)$page['after'] && (int)$page['sort_order'] < (int)DB::value("SELECT sort_order FROM pages WHERE page_key = 'coop.member_statement'"), 'right under Member Center');
    $rights = fn(string $k) => DB::all('SELECT r.role_id, r.allowed, r.can_edit FROM role_page_access r JOIN pages p ON p.id = r.page_id WHERE p.page_key = :k AND r.allowed = 1 ORDER BY r.role_id', ['k' => $k]);
    eq($rights('coop.member_batch'), $rights('coop.member'), 'the roles of Member Information, with its rights');
    // the update script again: nothing changes, said once in the audit trail
    $n = (int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE record_ref = 'Batch Member Edit' AND action = 'access_change'");
    run_sql_file(DB::pdo(), APP_ROOT . '/database/migrations/2027_06_20_batch_member_edit.sql');
    eq([(int)DB::value("SELECT COUNT(*) FROM pages WHERE page_key = 'coop.member_batch'"), (int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE record_ref = 'Batch Member Edit' AND action = 'access_change'")],
        [1, $n], 'run again: one page, nothing more in the audit trail');
    check(!Schema::pending() || !in_array('database/migrations/2027_06_20_batch_member_edit.sql', Schema::pending(), true), 'the database is at the program\'s version');

    // a membership clerk without the confidential right nor Water Service Accounts: those details are not offered
    $role = (int)(DB::value("SELECT id FROM roles WHERE name = 'V74 Batch Editor'") ?: DB::insert('roles', ['name' => 'V74 Batch Editor', 'description' => 'Edits members in batch']));
    foreach (['coop.member_batch', 'coop.member', 'coop.members'] as $pk) {
        DB::run('INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve) SELECT :r, id, 1, 0, 1, 0, 0, 0 FROM pages WHERE page_key = :k', ['r' => $role, 'k' => $pk]);
    }
    $uid = (int)(DB::value("SELECT id FROM users WHERE username = 'v74batch'") ?: DB::insert('users', ['username' => 'v74batch', 'password_hash' => password_hash('Demo@12345', PASSWORD_DEFAULT),
        'full_name' => 'Batch Editor', 'email' => 'v74batch@samplecoop.test', 'status' => 'active', 'must_change_password' => 0, 'password_changed_at' => date('Y-m-d H:i:s')]));
    DB::run('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:u, :r)', ['u' => $uid, 'r' => $role]);
    Auth::actAs($uid);
    Access::reset();
    MemberBatch::reset();
    $fields = MemberBatch::fields();
    check(Access::can(MemberBatch::PAGE, 'edit'), 'the clerk may edit here');
    foreach (['birth_date', 'tin', 'mobile', 'email', 'res_street', 'prov_city'] as $k) {
        check(!isset($fields[$k]), 'a confidential detail not offered: ' . $k);
    }
    check(isset($fields['off_street']) && isset($fields['gender']), 'the other details are');
    check(!isset($fields['water_zone']) && !MemberBatch::waterEditable(), 'the Water Defaults not offered without Edit on Water Service Accounts');
    eq(MemberBatch::clean('tin', '1')[1], 'This detail cannot be changed here.', 'a confidential detail sent anyway: refused');
    Auth::actAs($GLOBALS['adminId']);
    Access::reset();
    MemberBatch::reset();
});
