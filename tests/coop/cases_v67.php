<?php
declare(strict_types=1);

/**
 * Version 67: Members & Others > Imported Records, the records the imports brought over (and only those) corrected or
 * deleted after the import:
 *  - savings: the amount changed or deleted while its line is not printed on the passbook;
 *  - loans: the amounts and terms corrected while nothing of the loan is printed on its passbook (a mode of payment or
 *    a term corrected makes the amortization schedule again), deleted; past due interest and penalties added;
 *  - time deposits: the amounts, the member and the term corrected, or deleted;
 *  - water bills: the amount and the member or customer corrected, or deleted.
 * Each correction keeps the ledgers in agreement: an adjusting voucher on the date of the import (the import voucher
 * itself unchanged), a water bill's invoice voided and posted again; kept in import_corrections and the audit trail.
 * The page itself is run over HTTP (tests/water/e2e_http.php, section v67) and in the browser (docs/TEST_EVIDENCE.md).
 */

require_once APP_ROOT . '/water/common/importReviewHelpers.php';
require_once APP_ROOT . '/water/common/billBalanceUploadHelpers.php';

/** A savings balance imported by Import Savings; returns its entry (sav_txns.id) */
function v67Savings(array $m, string $code, string $amount, string $cut): int
{
    $cols = CsvImports::cols('savings');
    $row = v39Row(2, $cols, ['member_code' => $m['member_no'], 'member_name' => $m['full_name'], 'savings_code' => $code, 'amount' => $amount, 'savings_txn_code' => 'INI', 'cut_off_date' => $cut]);
    $r = CsvImports::post('savings', [$row], ['savings_txn_code' => 'INI', 'cut_off_date' => $cut], 'v67 savings.csv', 'sav.accounts');
    $acct = (int)DB::value('SELECT id FROM sav_accounts WHERE account_no = :n', ['n' => $r['refs'][0]]);
    return (int)DB::value("SELECT id FROM sav_txns WHERE account_id = :a AND ref_type = 'import' ORDER BY id DESC LIMIT 1", ['a' => $acct]);
}

function v67Member(string $last, string $first): array
{
    return Coop::member(newMember($last, $first));
}

/** The lines of a voucher: [account code, member no. or '', debit, credit] */
function v67Lines(?int $txnId): array
{
    if (!$txnId) {
        return [];
    }
    return array_map(fn($l) => [(string)$l['code'], (string)($l['member_no'] ?? ''), Dec::fix($l['debit']), Dec::fix($l['credit'])],
        DB::all('SELECT a.code, m.member_no, jl.debit, jl.credit FROM journal_lines jl JOIN accounts a ON a.id = jl.account_id LEFT JOIN other_names o ON o.id = jl.other_name_id
                  LEFT JOIN members m ON m.id = o.member_id WHERE jl.txn_id = :t ORDER BY jl.id', ['t' => $txnId]));
}

/**
 * The differences between the subsidiary ledgers and the general ledger (savings by liability account, loans
 * receivable, interest receivable), as assertSlGl() reckons them. Earlier tests of the run may leave some on purpose;
 * a correction must leave them as they were.
 */
function v67Gaps(): array
{
    $out = [];
    foreach (DB::all("SELECT DISTINCT COALESCE(p.liability_account_id, 0) AS acct, p.product_type FROM sav_products p") as $r) {
        $acctId = (int)$r['acct'] ?: Savings::liabilityAccount(['liability_account_id' => null, 'product_type' => $r['product_type']]);
        $sl = (string)DB::value('SELECT COALESCE(SUM(a.balance),0) FROM sav_accounts a JOIN sav_products p ON p.id = a.product_id WHERE COALESCE(p.liability_account_id, 0) = :a', ['a' => (int)$r['acct']]);
        $out['sav' . $acctId] = bcadd($sl, gl($acctId), 2);
    }
    $recv = acct('1210');
    $out['loans'] = bcsub((string)DB::value("SELECT COALESCE(SUM(principal_balance),0) FROM loan_accounts WHERE receivable_account_id = :a AND status IN ('current','past_due','restructured')", ['a' => $recv]), gl($recv), 2);
    $irec = Accts::get('loan_interest_receivable');
    $out['accrued'] = bcsub((string)DB::value("SELECT COALESCE(SUM(interest_accrued),0) FROM loan_accounts WHERE status IN ('current','past_due','restructured')"), gl($irec), 2);
    $tdp = acct('2320');
    $out['td_accrued'] = bcadd((string)DB::value("SELECT COALESCE(SUM(accrued_interest),0) FROM td_placements WHERE status = 'active'"), gl($tdp), 2);
    ksort($out);
    return $out;
}

/** The subsidiary ledgers agree with the general ledger as much as before the corrections */
function v67SlGl(array $before, string $what): void
{
    eq(v67Gaps(), $before, $what . ': the subsidiary ledgers and the general ledger agree as before (savings, time deposits, loans, interest receivable)');
}

test('Version 67: an imported savings balance is changed or deleted while it is not printed on the passbook; an adjusting voucher on the cut-off date keeps the ledgers in agreement', function () {
    Auth::actAs($GLOBALS['adminId']);
    $gaps = v67Gaps();
    $m = v67Member('Arcega', 'Lourdes');
    $cut = Coop::addDays(today(), -20);
    $id = v67Savings($m, '01', '12,500.00', $cut);
    $importTxn = (int)DB::value('SELECT txn_id FROM sav_txns WHERE id = :id', ['id' => $id]);
    $rows = ImportedRecords::list('savings', ['q' => $m['member_no']], 1)['rows'];
    eq(count($rows), 1, 'the imported balance is listed (and only the imported entries)');
    $r = $rows[0];
    eq([$r['amount'], $r['cut_off'], $r['source'], $r['file'], $r['lock']], ['12500.00', $cut, 'Import Savings', 'v67 savings.csv', null], 'its amount, cut-off date, import and file; it can be corrected');
    refuses(fn() => ImportedRecords::saveSavings($id, '13000', ''), 'reason', 'a correction needs its reason');
    refuses(fn() => ImportedRecords::saveSavings($id, '12500', 'Typed wrong in the file'), 'same', 'the same amount is not a correction');
    refuses(fn() => ImportedRecords::saveSavings($id, '0', 'Typed wrong in the file'), 'more than zero', 'zero is a delete, not an amount');
    $vouchers = (int)DB::value('SELECT COUNT(*) FROM transactions');
    $out = ImportedRecords::saveSavings($id, '13,000.00', 'Typed wrong in the file');
    eq((int)DB::value('SELECT COUNT(*) FROM transactions') - $vouchers, 1, 'one adjusting voucher');
    $t = Txn::load((int)$out['txn_id']);
    eq([$t['txn_type'], $t['txn_date']], ['coop_jv', $cut], 'a cooperative journal voucher dated the cut-off date of the import');
    eq(v67Lines((int)$out['txn_id']), [['2300', $m['member_no'], '0.00', '500.00'], [(string)DB::value('SELECT code FROM accounts WHERE id = :a', ['a' => Accts::get('opening_equity')]), '', '500.00', '0.00']],
        'Cr the member\'s Regular Savings 500.00, Dr the offset of the import (the code\'s GL account)');
    eq(v67Lines($importTxn)[0][3], '12500.00', 'the import voucher is not changed');
    $a = DB::row('SELECT a.balance, s.credit, s.balance_after FROM sav_accounts a JOIN sav_txns s ON s.account_id = a.id WHERE s.id = :id', ['id' => $id]);
    eq([Dec::fix($a['balance']), Dec::fix($a['credit']), Dec::fix($a['balance_after'])], ['13000.00', '13000.00', '13000.00'], 'the imported entry and the account balance are 13,000.00');
    eqm(glMember(acct('2300'), (int)$m['id']), '-13000', 'the member\'s Regular Savings in the general ledger');
    v67SlGl($gaps, 'after the change');
    assertLedgerBalanced('after the change');
    $c = DB::row('SELECT * FROM import_corrections WHERE id = :id', ['id' => $out['id']]);
    eq([$c['kind'], $c['action'], (int)$c['record_id'], Dec::fix($c['amount_before']), Dec::fix($c['amount_after']), (int)$c['txn_id'], $c['reason'], $c['member_name']],
        ['savings', 'edit', $id, '12500.00', '13000.00', (int)$out['txn_id'], 'Typed wrong in the file', $m['full_name']], 'kept with what it was, what it became, the voucher and the reason');
    check((bool)DB::value("SELECT id FROM audit_trail WHERE page_key = 'coop.imported_records' AND action = 'edit' AND record_type = 'sav_txn' AND record_id = :r", ['r' => $id]), 'in the audit trail');
    refuses(fn() => Txn::void((int)$out['txn_id'], 'test'), 'correction of an imported record', 'the adjusting voucher is not voided on its own');
    refuses(fn() => Txn::void($importTxn, 'test'), 'Imported Records', 'nor is the import');
    // a withdrawal since the import: the balance never goes below zero
    $w = DB::insert('sav_txns', ['account_id' => $r['account_id'], 'txn_date' => today(), 'txn_code' => 'CSW', 'description' => 'test withdrawal', 'debit' => '12800.00', 'credit' => '0', 'balance_after' => '200.00']);
    refuses(fn() => ImportedRecords::saveSavings($id, '1000', 'Typed wrong in the file'), 'would fall to', 'a change that would overdraw the account after its withdrawals is refused');
    refuses(fn() => ImportedRecords::deleteSavings($id, 'Not this member'), 'would fall to', '...and so is a delete');
    DB::run('DELETE FROM sav_txns WHERE id = :id', ['id' => $w]);
    Savings::rebuild((int)$r['account_id']);
    // printed on the passbook: no more changes
    DB::run('UPDATE sav_txns SET pb_printed = 1, pb_page = 1, pb_line = 3 WHERE id = :id', ['id' => $id]);
    eq(ImportedRecords::savings($id)['lock'], 'Printed on the passbook (page 1, line 3).', 'printed: the reason is shown');
    refuses(fn() => ImportedRecords::saveSavings($id, '13100', 'Typed wrong in the file'), 'Printed on the passbook', 'a printed balance is not changed');
    refuses(fn() => ImportedRecords::deleteSavings($id, 'Not this member'), 'Printed on the passbook', '...nor deleted');
    DB::run('UPDATE sav_txns SET pb_printed = 0, pb_page = NULL, pb_line = NULL WHERE id = :id', ['id' => $id]);
    $later = DB::insert('sav_txns', ['account_id' => $r['account_id'], 'txn_date' => today(), 'txn_code' => 'CSD', 'description' => 'test', 'debit' => '0', 'credit' => '0', 'balance_after' => '13000.00', 'pb_printed' => 1, 'pb_page' => 1, 'pb_line' => 4]);
    check(str_contains((string)ImportedRecords::savings($id)['lock'], 'later line'), 'a later line of the account printed: no change either');
    DB::run('DELETE FROM sav_txns WHERE id = :id', ['id' => $later]);
    // the books closed through the cut-off date: refused for a user who may not change a closed period
    Settings::set('closing_date', $cut);
    asUser('teller1');
    check(str_contains((string)ImportedRecords::savings($id)['lock'], 'closed period'), 'a closed period: not corrected');
    Auth::actAs($GLOBALS['adminId']);
    Settings::set('closing_date', '');
    // deleted
    $del = ImportedRecords::deleteSavings($id, 'Not this member\'s account');
    $s = DB::row('SELECT * FROM sav_txns WHERE id = :id', ['id' => $id]);
    eq([(int)$s['is_voided'], (int)$s['voided_txn_id'], Dec::fix(DB::value('SELECT balance FROM sav_accounts WHERE id = :a', ['a' => $r['account_id']]))], [1, (int)$del['txn_id'], '0.00'],
        'deleted: the imported entry is void (by its adjusting voucher), the account balance 0.00; the account stays');
    eq(v67Lines((int)$del['txn_id'])[0], ['2300', $m['member_no'], '13000.00', '0.00'], 'Dr the member\'s savings 13,000.00 (against the offset)');
    eqm(glMember(acct('2300'), (int)$m['id']), '0', 'nothing left of it in the general ledger');
    eq([ImportedRecords::list('savings', ['q' => $m['member_no']], 1)['total'], ImportedRecords::list('savings', ['q' => $m['member_no'], 'status' => 'deleted'], 1)['rows'][0]['lock']], [0, 'Deleted.'],
        'it leaves the list; the deleted ones are listed apart');
    eq((int)DB::value("SELECT COUNT(*) FROM import_corrections WHERE kind = 'savings' AND record_id = :r", ['r' => $id]), 2, 'the history has both corrections');
    v67SlGl($gaps, 'after the delete');
    assertLedgerBalanced('after the delete');
});

test('Version 67: a balance of Opening Balances Import (code OB) is corrected against the offset of that import; its time deposit too', function () {
    Auth::actAs($GLOBALS['adminId']);
    $gaps = v67Gaps();
    $m = v67Member('Fajardo', 'Leonora');
    $asOf = Coop::addDays(today(), -12);
    $offset = acct('3900');
    CoopImport::run('savings', CoopImport::parse("member_no,product,balance\n{$m['member_no']},02,7500\n"), $asOf, $offset, 'v67 opening savings.csv', 'coop.import');
    $id = (int)DB::value("SELECT s.id FROM sav_txns s JOIN sav_accounts a ON a.id = s.account_id WHERE a.member_id = :m AND s.ref_type = 'import' AND s.txn_code = 'OB'", ['m' => $m['id']]);
    $r = ImportedRecords::savings($id);
    eq([$r['source'], $r['cut_off'], $r['offset_account_id'], $r['lock']], ['Opening Balances Import', $asOf, $offset, null], 'an opening balance: its import, its cut-off date, the offset account chosen on that page');
    $out = ImportedRecords::saveSavings($id, '7000', 'The old passbook says 7,000.00');
    eq(v67Lines((int)$out['txn_id']), [['2305', $m['member_no'], '500.00', '0.00'], ['3900', '', '0.00', '500.00']], 'Dr the member\'s Special Savings 500.00, Cr the offset of that import');
    CoopImport::run('time_deposits', CoopImport::parse("member_no,product,principal,rate,placement_date,term_days,certificate_no,accrued_interest\n{$m['member_no']},04,40000,4,"
        . Coop::addDays($asOf, -30) . ",180,V67-OB-TD,100.00\n"), $asOf, $offset, 'v67 opening td.csv', 'coop.import');
    $td = (int)DB::value("SELECT id FROM td_placements WHERE certificate_no = 'V67-OB-TD'");
    $t = ImportedRecords::td($td);
    eq([$t['source'], $t['import_accrued'], $t['offset_account_id'], $t['lock']], ['Opening Balances Import', '100.00', $offset, null], 'its time deposit: the accrued interest of the import, the same offset');
    $out = ImportedRecords::saveTd($td, ['principal' => '40000', 'accrued_interest' => '0', 'term' => '180', 'rate' => '4'], 'No interest was accrued in the old books');
    eq([v67Lines((int)$out['txn_id']), Dec::fix(DB::value('SELECT accrued_interest FROM td_placements WHERE id = :i', ['i' => $td])), (int)DB::value('SELECT COUNT(*) FROM td_accruals WHERE placement_id = :p', ['p' => $td])],
        [[['2320', $m['member_no'], '100.00', '0.00'], ['3900', '', '0.00', '100.00']], '0.00', 0], 'the accrued interest taken back (Dr the payable, Cr the offset), the accrual of the import gone');
    v67SlGl($gaps, 'opening balances corrected');
    assertLedgerBalanced('opening balances corrected');
});

test('Version 67: an imported time deposit: the principal, the accrued interest, the member and the term (and rate) corrected, then deleted; the general ledger by member follows', function () {
    global $ids;
    Auth::actAs($GLOBALS['adminId']);
    $gaps = v67Gaps();
    $b = v67Member('Bautista', 'Remedios');
    $c = v67Member('Catacutan', 'Nestor');
    $post = Coop::addDays(today(), -5);
    $d1 = Coop::addDays(today(), -60);
    $cols = CsvImports::cols('time_deposits');
    $row = v39Row(2, $cols, ['member_code' => $b['member_no'], 'member_name' => $b['full_name'], 'td_term' => '180', 'amount' => '50000', 'date_opened' => $d1, 'maturity_date' => Coop::addDays($d1, 180),
        'certificate_no' => 'V67-TD-1', 'accrued_interest' => '300.00']);
    CsvImports::post('time_deposits', [$row], ['savings_txn_code' => 'INI', 'product' => '04', 'post_date' => $post], 'v67 td.csv', 'sav.td');
    $id = (int)DB::value("SELECT id FROM td_placements WHERE certificate_no = 'V67-TD-1'");
    $t = ImportedRecords::td($id);
    eq([$t['cut_off'], $t['import_accrued'], $t['source'], $t['lock']], [$post, '300.00', 'Import Time Deposits', null], 'listed with its cut-off date, the accrued interest of the import; it can be corrected');
    refuses(fn() => ImportedRecords::saveTd($id, ['member_id' => $b['id'], 'principal' => '50000', 'accrued_interest' => '300', 'term' => '180', 'rate' => Dec::fix($t['rate'], 4)], 'Nothing to say'), 'Nothing was changed', 'nothing changed');
    refuses(fn() => ImportedRecords::saveTd($id, ['principal' => '50000', 'accrued_interest' => '300', 'term' => 'soon'], 'The term was wrong'), 'not a term', 'a term that is not a term');
    // (version 71: a time deposit of the former system is taken under the product's minimum placement, as the import takes it)
    eq(Dec::fix(ImportedRecords::tdTerms($t, ['principal' => '5000', 'accrued_interest' => '0', 'term' => '180'])['principal']), '5000.00', 'under the product\'s minimum: taken as the former system has it');
    $out = ImportedRecords::saveTd($id, ['member_id' => $b['id'], 'principal' => '60,000.00', 'accrued_interest' => '350', 'term' => '6 months', 'rate' => ''], 'The amount was wrong');
    $p = DB::row('SELECT * FROM td_placements WHERE id = :id', ['id' => $id]);
    $mat = Coop::addMonths($d1, 6);
    $days = Coop::daysBetween($d1, $mat);
    $rate = Savings::rateFor($ids['sav.TD'], '60000', $d1, $days)['rate'];
    $calc = TimeDeposits::compute('60000', (string)$rate, $days, 'simple', 'maturity', 365);
    eq([Dec::fix($p['principal']), (int)$p['term_days'], $p['term_label'], $p['maturity_date'], Dec::fix($p['maturity_value']), Dec::fix($p['rate'], 4), Dec::fix($p['accrued_interest'])],
        ['60000.00', $days, '6 months', $mat, Dec::fix($calc['maturity_value']), Dec::fix((string)$rate, 4), '350.00'], 'the principal, the term of 6 months (its days, maturity date and value), the product\'s rate, the accrued interest');
    eq(v67Lines((int)$out['txn_id']), [['2310', $b['member_no'], '0.00', '10000.00'], ['2320', $b['member_no'], '0.00', '50.00'], [(string)DB::value('SELECT code FROM accounts WHERE id = :a', ['a' => Accts::get('opening_equity')]), '', '10050.00', '0.00']],
        'Cr Time Deposits 10,000.00 and the accrued interest payable 50.00 of the member, Dr the offset of the import');
    eq([Txn::load((int)$out['txn_id'])['txn_date'], Dec::fix(DB::value('SELECT balance FROM sav_accounts WHERE id = :a', ['a' => $p['account_id']]))], [$post, '60000.00'], 'on the cut-off date; the time deposit account 60,000.00');
    v67SlGl($gaps, 'time deposit corrected');
    // the member: the account and its general ledger lines move to the new member
    $out2 = ImportedRecords::saveTd($id, ['member_id' => $c['id'], 'principal' => '60000', 'accrued_interest' => '350', 'term' => '6 months', 'rate' => Dec::fix($p['rate'], 4)], 'Placed by the other member');
    $acct = DB::row('SELECT * FROM sav_accounts WHERE id = :a', ['a' => $p['account_id']]);
    eq([(int)$acct['member_id'], str_contains((string)$acct['account_no'], (string)$c['member_no'])], [(int)$c['id'], true], 'the account is the new member\'s (its number with the new member no.)');
    eq([glMember(acct('2310'), (int)$b['id']), glMember(acct('2310'), (int)$c['id']), glMember(acct('2320'), (int)$b['id']), glMember(acct('2320'), (int)$c['id'])],
        ['0.00', '-60000.00', '0.00', '-350.00'], 'the general ledger by member: nothing left on the first, the principal and accrued interest on the second');
    eq(count(v67Lines((int)$out2['txn_id'])), 4, 'four lines, no offset (the amounts are the same)');
    // interest accrued since the import: no more changes
    DB::insert('td_accruals', ['placement_id' => $id, 'accrual_date' => today(), 'period_from' => $post, 'period_to' => today(), 'amount' => '12.00', 'txn_id' => null]);
    check(str_contains((string)ImportedRecords::td($id)['lock'], 'accrued on it since the import'), 'an accrual run since the import: no more changes');
    DB::run('DELETE FROM td_accruals WHERE placement_id = :p AND txn_id IS NULL', ['p' => $id]);
    $del = ImportedRecords::deleteTd($id, 'Never placed');
    $p = DB::row('SELECT t.status, a.status AS account_status, a.balance FROM td_placements t JOIN sav_accounts a ON a.id = t.account_id WHERE t.id = :id', ['id' => $id]);
    eq([$p['status'], $p['account_status'], Dec::fix($p['balance']), glMember(acct('2310'), (int)$c['id']), glMember(acct('2320'), (int)$c['id'])], ['cancelled', 'closed', '0.00', '0.00', '0.00'],
        'deleted: cancelled, its account closed, nothing left in the general ledger');
    check($del['txn_id'] > 0 && ImportedRecords::list('td', ['q' => 'V67-TD-1', 'status' => 'deleted'], 1)['total'] === 1, 'listed with the deleted ones');
    v67SlGl($gaps, 'time deposit deleted');
    assertLedgerBalanced('time deposit deleted');
});

test('Version 67: an imported loan (Import Loans): its terms corrected make the schedule again, as the import makes it; the principal balance changed posts the difference; charges added are kept', function () {
    Auth::actAs($GLOBALS['adminId']);
    $gaps = v67Gaps();
    $d = v67Member('Dimalanta', 'Teofilo');
    $cut = Coop::addDays(today(), -3);
    $release = Coop::addMonths(today(), -7);
    $row = v40Loan(2, ['member_code' => $d['member_no'], 'member_name' => $d['full_name'], 'loan_name' => '6', 'principal' => '60,000.00', 'term' => '12 months', 'mode' => 'Monthly',
        'amort_type' => 'Diminishing, equal amortization', 'rate' => '18', 'release_date' => $release, 'principal_paid' => '30,000.00', 'interest_paid' => '5,000.00', 'penalties_paid' => '0', 'cut_off_date' => $cut]);
    $r = LoanImport::post([$row], ['cut_off_date' => $cut, 'balancing_account' => '3900'], 'v67 loans.csv', 'loan.accounts');
    $loan = Loans::byNo($r['refs'][0]);
    $id = (int)$loan['id'];
    $l = ImportedRecords::loan($id);
    eq([$l['origin'], $l['cut_off'], $l['source'], $l['lock'], (int)$l['offset_account_id']], ['former', $cut, 'Import Loans', null, acct('3900')], 'a loan of Import Loans: its cut-off date, the balancing account of the import; it can be corrected');
    $terms = ImportedRecords::loanTerms($l);
    eq([$terms['principal'], $terms['term'], $terms['mode'], $terms['amort_type'], $terms['rate'], $terms['release_date'], $terms['principal_paid'], $terms['interest_paid'], $terms['penalties_paid'], $terms['accrued_interest']],
        ['60000.00', '12 months', 'monthly', 'equal_amortization', '18', $release, '30000.00', '5000.00', '0.00', '0.00'], 'the form has what the import was given');
    eq([$terms['past_due_interest'], $terms['overdue_penalties']], ['', ''], 'the past due interest and penalties worked out by the program: blank (worked out again)');
    $same = ImportedRecords::loanRebuild($l, $terms);
    eq([$same['errors'], $same['balances']], [[], ['principal' => Dec::fix($loan['principal_balance']), 'interest' => Dec::fix($loan['interest_balance']), 'penalty' => Dec::fix($loan['penalty_balance'])]],
        'made again from the same values: the same balances');
    refuses(fn() => ImportedRecords::saveLoan($id, $terms, 'Nothing at all'), 'Nothing was changed', 'nothing changed');
    $bad = ImportedRecords::loanRebuild($l, ['principal_paid' => '70000'] + $terms);
    check(str_contains($bad['errors'][0][1], 'more than the principal loan') && str_contains($bad['errors'][0][0], 'principal_paid'), 'a problem names its field, as Import Loans does');
    // the mode of payment and the term corrected: a new schedule; the principal balance is the same, no voucher
    $before = (int)DB::value('SELECT COUNT(*) FROM transactions');
    $out = ImportedRecords::saveLoan($id, ['mode' => 'semi_monthly', 'term' => '15 months'] + $terms, 'Semi-monthly in the contract');
    $loan = Loans::loan($id);
    $res = LoanImport::rebuild(Loans::product((int)$loan['product_id']), ['principal' => '60000', 'rate' => '18', 'term' => '15', 'unit' => 'months', 'mode' => 'semi_monthly', 'method' => 'diminishing',
        'amort' => 'equal_amortization', 'release' => $release, 'first_due' => null, 'cutoff' => $cut, 'principal_paid' => '30000', 'interest_paid' => '5000', 'penalties_paid' => '0',
        'past_due_interest' => null, 'overdue_penalties' => null]);
    eq([$loan['mode_of_payment'], Dec::fix($loan['term']), count(Loans::scheduleRows($id)), $loan['due_date'], $loan['principal_balance'], $loan['interest_balance'], $loan['penalty_balance']],
        ['semi_monthly', '15.00', 30 + (Dec::isPos($res['pdi_charged']) ? 1 : 0), $res['maturity'], '30000.00', $res['interest_balance'], $res['penalty_balance']],
        'semi-monthly for 15 months: 30 amortizations to the new maturity, the balances as Import Loans works them out');
    eq([$out['txn_id'], (int)DB::value('SELECT COUNT(*) FROM transactions') - $before], [null, 0], 'the principal balance and accrued interest are the same: no voucher');
    eq((int)DB::value("SELECT COUNT(*) FROM loan_txns WHERE loan_id = :l AND kind = 'release'", ['l' => $id]), 1, 'one release in the ledger (the import\'s made again)');
    eq((int)DB::value("SELECT txn_id FROM loan_txns WHERE loan_id = :l AND kind = 'release'", ['l' => $id]), (int)$loan['release_txn_id'], '...still on the import voucher');
    v67SlGl($gaps, 'loan made again');
    // the principal paid corrected: the principal balance changes, the difference posted on the cut-off date
    $terms = ImportedRecords::loanTerms(ImportedRecords::loan($id));
    eq([$terms['mode'], $terms['term']], ['semi_monthly', '15 months'], 'the form now has the corrected terms');
    $out = ImportedRecords::saveLoan($id, ['principal_paid' => '25000'] + $terms, 'Paid less than the file said');
    eq([Loans::loan($id)['principal_balance'], Txn::load((int)$out['txn_id'])['txn_date']], ['35000.00', $cut], 'principal balance 35,000.00; the voucher on the cut-off date');
    eq(v67Lines((int)$out['txn_id']), [['1210', $d['member_no'], '5000.00', '0.00'], ['3900', '', '0.00', '5000.00']], 'Dr the member\'s Loans Receivable 5,000.00, Cr the balancing account of the import');
    v67SlGl($gaps, 'principal balance corrected');
    // past due interest and penalties added, on the cut-off date
    $l = ImportedRecords::loan($id);
    $ib = $l['interest_balance'];
    $pb = $l['penalty_balance'];
    refuses(fn() => ImportedRecords::addCharges($id, Coop::addDays($cut, -1), '250', '100', 'Charged by the former system'), 'before the cut-off', 'not before the cut-off date');
    refuses(fn() => ImportedRecords::addCharges($id, $cut, '0', '', 'Charged by the former system'), 'or both', 'an amount needed');
    ImportedRecords::addCharges($id, $cut, '250', '100.50', 'Charged by the former system');
    $loan = Loans::loan($id);
    eq([$loan['interest_balance'], $loan['penalty_balance'], $loan['last_penalty_date']], [Dec::fix(Dec::add($ib, '250', 2)), Dec::fix(Dec::add($pb, '100.50', 2)), $cut], 'the interest and penalty balances');
    $pdiRow = DB::row('SELECT * FROM loan_schedule WHERE loan_id = :l AND principal = 0 AND interest = 250 ORDER BY id DESC LIMIT 1', ['l' => $id]);
    eq([$pdiRow['due_date'] ?? null, (int)DB::value("SELECT COUNT(*) FROM loan_txns WHERE loan_id = :l AND kind = 'pastdue' AND memo LIKE 'Past due interest added%'", ['l' => $id])], [$cut, 1],
        'the past due interest is an amortization due on its date, in the loan\'s ledger');
    eq(count(ImportedRecords::loanCharges($id)), 2, 'two charges kept with the page');
    // the terms corrected again: the charges are kept
    $terms = ImportedRecords::loanTerms(ImportedRecords::loan($id));
    ImportedRecords::saveLoan($id, ['mode' => 'monthly', 'term' => '12 months'] + $terms, 'Monthly after all');
    $loan = Loans::loan($id);
    $res = LoanImport::rebuild(Loans::product((int)$loan['product_id']), ['principal' => '60000', 'rate' => '18', 'term' => '12', 'unit' => 'months', 'mode' => 'monthly', 'method' => 'diminishing',
        'amort' => 'equal_amortization', 'release' => $release, 'first_due' => null, 'cutoff' => $cut, 'principal_paid' => '25000', 'interest_paid' => '5000', 'penalties_paid' => '0',
        'past_due_interest' => null, 'overdue_penalties' => null]);
    eq([$loan['interest_balance'], $loan['penalty_balance'], (int)DB::value('SELECT COUNT(*) FROM loan_schedule WHERE loan_id = :l AND principal = 0 AND interest = 250', ['l' => $id])],
        [Dec::fix(Dec::add($res['interest_balance'], '250', 2)), Dec::fix(Dec::add($res['penalty_balance'], '100.50', 2)), 1], 'made again: the charges added are still on the loan');
    $nos = array_map(fn($s) => (int)$s['inst_no'], Loans::scheduleRows($id));
    eq($nos, range(1, count($nos)), 'the amortizations numbered in date order');
    $pdi = (int)DB::value("SELECT x.id FROM loan_txns x WHERE x.loan_id = :l AND x.kind = 'pastdue' AND x.is_voided = 0 AND x.memo LIKE 'Past due interest added%'", ['l' => $id]);
    ImportedRecords::removeCharge($pdi, 'Not owed after all');
    eq([Loans::loan($id)['interest_balance'], (int)DB::value('SELECT COUNT(*) FROM loan_schedule WHERE loan_id = :l AND principal = 0 AND interest = 250', ['l' => $id])], [$res['interest_balance'], 0],
        'a charge taken off: its amortization goes');
    // printed on the passbook, or moved on since the import: amounts no longer corrected (charges still added)
    DB::run("UPDATE loan_txns SET pb_printed = 1, pb_page = 1, pb_line = 2 WHERE loan_id = :l AND kind = 'release'", ['l' => $id]);
    $l = ImportedRecords::loan($id);
    eq([$l['lock'], ImportedRecords::chargeLock($l)], ['Printed on the passbook (page 1, line 2).', null], 'printed: no correction of the amounts; charges may still be added');
    refuses(fn() => ImportedRecords::saveLoan($id, ['term' => '10 months'] + ImportedRecords::loanTerms($l), 'Too late'), 'Printed on the passbook', 'refused');
    refuses(fn() => ImportedRecords::deleteLoan($id, 'Too late'), 'Printed on the passbook', '...and the delete');
    DB::run("UPDATE loan_txns SET pb_printed = 1, pb_page = NULL, pb_line = NULL WHERE loan_id = :l AND kind = 'release'", ['l' => $id]);
    $adj = DB::insert('loan_txns', ['loan_id' => $id, 'txn_date' => today(), 'kind' => 'adjustment', 'memo' => 'test', 'principal_cr' => '0']);
    check(str_starts_with((string)ImportedRecords::loan($id)['lock'], 'It was adjusted (Loan Adjustments)'), 'adjusted since the import: no correction here');
    DB::run('DELETE FROM loan_txns WHERE id = :id', ['id' => $adj]);
    // deleted
    $del = ImportedRecords::deleteLoan($id, 'A duplicate of another loan');
    $loan = Loans::loan($id);
    eq([$loan['status'], $loan['principal_balance'], (int)DB::value('SELECT COUNT(*) FROM loan_txns WHERE loan_id = :l AND is_voided = 0', ['l' => $id]), glMember(acct('1210'), (int)$d['id'])],
        ['cancelled', '0.00', 0, '0.00'], 'deleted: cancelled, its ledger void, nothing left in Loans Receivable');
    eq(v67Lines((int)$del['txn_id']), [['1210', $d['member_no'], '0.00', '35000.00'], ['3900', '', '35000.00', '0.00']], 'Cr Loans Receivable, Dr the balancing account');
    v67SlGl($gaps, 'loan deleted');
    assertLedgerBalanced('loan deleted');
});

test('Version 67: an opening loan balance (Opening Balances Import): the remaining term and mode corrected make the schedule again; the balance and the accrued interest corrected post the difference', function () {
    Auth::actAs($GLOBALS['adminId']);
    $gaps = v67Gaps();
    $e = v67Member('Evangelista', 'Rosario');
    $asOf = Coop::addDays(today(), -3);
    $first = Coop::addDays($asOf, 15);
    $rows = CoopImport::parse("member_no,product,principal_balance,first_due,remaining_term,rate,loan_no,penalty_balance,accrued_interest\n{$e['member_no']},6,30000,$first,10,18,OLD-V67-1,125.50,225.00\n");
    CoopImport::run('loans', $rows, $asOf, null, 'v67 opening loans.csv', 'coop.import');
    $loan = Loans::byNo('OLD-V67-1');
    $id = (int)$loan['id'];
    $l = ImportedRecords::loan($id);
    eq([$l['origin'], $l['cut_off'], $l['source'], $l['import_accrued'], $l['lock']], ['opening', $asOf, 'Opening Balances Import', '225.00', null], 'an opening balance, its cut-off date, the accrued interest of the import');
    $terms = ImportedRecords::loanTerms($l);
    eq([$terms['principal_balance'], $terms['interest_balance'], $terms['penalty_balance'], $terms['term'], $terms['first_due'], $terms['accrued_interest']],
        ['30000.00', '', '125.50', '10 months', $first, '225.00'], 'the form: the balances (the interest by the schedule, blank), the remaining term, the first due date');
    $out = ImportedRecords::saveLoan($id, ['term' => '15 months'] + $terms, 'Fifteen months left');
    $p = Loans::product((int)$loan['product_id']);
    [$sched, $interest] = CoopImport::openingSchedule($p, '30000', '18', '15', 'months', (string)$loan['mode_of_payment'], $first, null);
    $loan = Loans::loan($id);
    eq([count(Loans::scheduleRows($id)), $loan['due_date'], $loan['principal_balance'], $loan['interest_balance'], $loan['penalty_balance'], $out['txn_id']],
        [15, $sched['due_date'], '30000.00', Dec::fix($interest), '125.50', null], '15 amortizations; the same principal balance, no voucher');
    $out = ImportedRecords::saveLoan($id, ['principal_balance' => '28,000', 'accrued_interest' => '200'] + ImportedRecords::loanTerms(ImportedRecords::loan($id)), 'The balance of the old ledger');
    $eq = (string)DB::value('SELECT code FROM accounts WHERE id = :a', ['a' => Accts::get('opening_equity')]);
    $ir = (string)DB::value('SELECT code FROM accounts WHERE id = :a', ['a' => Accts::get('loan_interest_receivable')]);
    eq(v67Lines((int)$out['txn_id']), [['1210', $e['member_no'], '0.00', '2000.00'], [$ir, $e['member_no'], '0.00', '25.00'], [$eq, '', '2025.00', '0.00']],
        'Cr Loans Receivable 2,000.00 and Interest Receivable 25.00 of the member, Dr the offset of the import');
    eq([Loans::loan($id)['principal_balance'], Loans::loan($id)['interest_accrued']], ['28000.00', '200.00'], 'the balance and the accrued interest');
    v67SlGl($gaps, 'opening loan corrected');
    ImportedRecords::deleteLoan($id, 'Paid before the cut-off');
    eq([Loans::loan($id)['status'], glMember(acct('1210'), (int)$e['id']), glMember(Accts::get('loan_interest_receivable'), (int)$e['id'])], ['cancelled', '0.00', '0.00'], 'deleted: nothing left in either receivable');
    v67SlGl($gaps, 'opening loan deleted');
    assertLedgerBalanced('opening loan deleted');
});

test('Version 67: an uploaded water bill balance: the amount and the member or customer corrected (its invoice voided, the corrected one posted against the clearing account), or deleted; not once collected', function () {
    Auth::actAs($GLOBALS['adminId']);
    $f = v55Fixture();
    $pdo = DB::pdo();
    $date = Coop::addDays(today(), -4);
    $rows = [
        v55Line(1, ['account_no' => 'W955002', 'billing_type' => 'One-Time', 'charge_code' => 'V55 CONNECTION FEE', 'balance' => '1234.00', 'bill_date' => $date]),
        v55Line(2, ['account_no' => 'W955002', 'billing_type' => 'Installment', 'charge_code' => 'V55 PIPE', 'balance' => '1200.00', 'bill_date' => $date, 'due_date' => Coop::addDays($date, 10), 'installments' => '4', 'payment_mode' => 'Monthly']),
        v55Line(3, ['account_no' => 'W955001', 'billing_type' => 'Recurring', 'charge_code' => 'V55 GARBAGE FEE', 'balance' => '135.00', 'bill_date' => $date]),
        v55Line(4, ['account_no' => 'W955003', 'billing_type' => 'Fixed Share Capital', 'balance' => '210.00', 'bill_date' => $date]),
    ];
    $up = bbu_post($pdo, $rows, v55Common($f, ['bill_date' => $date]), $f['class'], (int)$GLOBALS['adminId'], 'v67 balances.csv');
    $lines = DB::all('SELECT * FROM water_balance_upload_lines WHERE upload_id = :u ORDER BY line_no', ['u' => $up['upload_id']]);
    $list = ImportedRecords::list('water', ['q' => $up['upload_no']], 1);
    eq([$list['total'], array_column($list['rows'], 'lock'), $list['rows'][0]['source']], [4, [null, null, null, null], 'Upload Bill Balances'], 'the four balances listed, correctable');
    // one-time: the amount
    $ot = (int)$lines[0]['line_id'];
    $bill = (int)$lines[0]['bill_id'];
    $out = ImportedRecords::saveBill($ot, '1300.00', '', '', 'The fee was 1,300.00');
    $live = WaterPosting::billPostings('one_time', $bill);
    eq([count($live), round((float)$live[0]['total'], 2), (string)$live[0]['txn_date'], str_ends_with((string)$live[0]['txn_no'], '-R1'), Dec::fix(DB::value('SELECT total_amount FROM one_time_bills WHERE bill_id = :b', ['b' => $bill]))],
        [1, 1300.0, $date, true, '1300.00'], 'the bill is 1,300.00: its first invoice voided, the corrected invoice "-R1" on the bill date');
    $clearing = WaterPosting::legacyClearingAccount();
    eq(Dec::fix((string)DB::value('SELECT SUM(credit - debit) FROM journal_lines WHERE txn_id = :t AND account_id = :a', ['t' => $live[0]['txn_id'], 'a' => $clearing])), '1300.00', 'against the Legacy Water Balances Clearing account, as the upload posted it');
    eq(Dec::fix(DB::value('SELECT amount FROM water_balance_upload_lines WHERE line_id = :l', ['l' => $ot])), '1300.00', 'the line of the upload says what the bill is now');
    // one-time: the customer
    ImportedRecords::saveBill($ot, '1300.00', 'W955001', '', 'The bill is of the other account');
    $live = WaterPosting::billPostings('one_time', $bill);
    eq([(int)DB::value('SELECT member_id FROM one_time_bills WHERE bill_id = :b', ['b' => $bill]), (int)$live[0]['water_account_id'], str_ends_with((string)$live[0]['txn_no'], '-R2')], [955001, 955001, true],
        'moved to account W955001: the bill and its invoice "-R2" are that account\'s');
    refuses(fn() => ImportedRecords::saveBill($ot, '1300', 'W999999', '', 'No such account'), 'No water-service account', 'an account that is not on file');
    // installment: the amount spread again over its installments
    $in = (int)$lines[1]['line_id'];
    ImportedRecords::saveBill($in, '1000', '', '', 'Less was owed');
    eq(array_map(fn($v) => Dec::fix($v), DB::column('SELECT amount FROM installment_schedules WHERE installment_id = :i ORDER BY due_date', ['i' => $lines[1]['bill_id']])), ['250.00', '250.00', '250.00', '250.00'],
        'the four installments of 250.00');
    eq(round((float)WaterPosting::billPostings('installment', (int)$lines[1]['bill_id'])[0]['total'], 2), 1000.0, '...its invoice 1,000.00');
    // recurring: to an account not enrolled in the plan (an ended subscription holds it)
    $rc = (int)$lines[2]['line_id'];
    ImportedRecords::saveBill($rc, '135', 'W955002', '', 'Billed to the wrong account');
    $rb = DB::row('SELECT b.*, s.status AS sub_status, s.member_id AS sub_member FROM recurring_bills b JOIN recurring_subscriptions s ON s.subscription_id = b.subscription_id WHERE b.bill_id = :b', ['b' => $lines[2]['bill_id']]);
    eq([(int)$rb['member_id'], (int)$rb['sub_member'], $rb['sub_status'], (int)$rb['journal_voucher_id'] === (int)WaterPosting::billTxnId('recurring', (int)$lines[2]['bill_id'])], [955002, 955002, 'ended', true],
        'the recurring bill is the other account\'s, on an ended subscription to the plan; its voucher the new invoice');
    // fixed share capital: the amount (no journal entry)
    $sc = (int)$lines[3]['line_id'];
    $tx = (int)DB::value('SELECT COUNT(*) FROM transactions');
    ImportedRecords::saveBill($sc, '250', '', '', 'Two months, not one');
    eq([Dec::fix(DB::value('SELECT amount FROM share_capital_bills WHERE bill_id = :b', ['b' => $lines[3]['bill_id']])), (int)DB::value('SELECT COUNT(*) FROM transactions') - $tx], ['250.00', 0], 'a share capital bill: 250.00, no journal entry');
    // collected: no more changes
    DB::run('UPDATE one_time_bills SET amount_paid = 10 WHERE bill_id = :b', ['b' => $bill]);
    eq(ImportedRecords::bill($ot)['lock'], 'Collected: 10.00 is paid on it.', 'collected: the reason is shown');
    refuses(fn() => ImportedRecords::deleteBill($ot, 'Not owed'), 'Collected', 'a collected bill is not deleted here');
    DB::run('UPDATE one_time_bills SET amount_paid = 0 WHERE bill_id = :b', ['b' => $bill]);
    // deleted
    ImportedRecords::deleteBill($ot, 'Not owed at all');
    $b = DB::row('SELECT status, bill_lifecycle_status, deleted_at FROM one_time_bills WHERE bill_id = :b', ['b' => $bill]);
    eq([$b['status'], $b['bill_lifecycle_status'], $b['deleted_at'] !== null, count(WaterPosting::billPostings('one_time', $bill))], ['deleted', 'deleted', true, 0], 'deleted: the bill marked deleted, no invoice left');
    ImportedRecords::deleteBill($sc, 'Not owed at all');
    eq((string)DB::value('SELECT status FROM share_capital_bills WHERE bill_id = :b', ['b' => $lines[3]['bill_id']]), 'cancelled', 'a share capital bill cancelled');
    eq([ImportedRecords::list('water', ['q' => $up['upload_no']], 1)['total'], ImportedRecords::list('water', ['q' => $up['upload_no'], 'status' => 'deleted'], 1)['total']], [2, 2], 'two on file, two deleted');
    eq((int)DB::value("SELECT COUNT(*) FROM import_corrections WHERE kind = 'water'"), 7, 'every correction kept');
    assertLedgerBalanced('water bills corrected');
});

test('Version 67: the page and its update script: after Consolidated Import, with its rights; the import pages and the record of each import named', function () {
    Auth::actAs($GLOBALS['adminId']);
    eq(Access::pageDef('coop.imported_records')['file'], 'coop/imported_records.php', 'the page');
    $reg = require APP_ROOT . '/app/registry.php';
    $order = array_keys($reg['pages']);
    eq(array_search('coop.imported_records', $order, true), array_search('coop.consolidated_import', $order, true) + 1, 'after Consolidated Import (a new installation)');
    $page = DB::row("SELECT p.*, o.sort_order AS ci_sort FROM pages p JOIN pages o ON o.page_key = 'coop.consolidated_import' WHERE p.page_key = 'coop.imported_records'");
    $next = DB::value('SELECT page_key FROM pages WHERE module_id = :m AND menu_group = :g AND sort_order > :s ORDER BY sort_order, id LIMIT 1', ['m' => $page['module_id'], 'g' => $page['menu_group'], 's' => $page['ci_sort']]);
    eq([$next, $page['menu_group'], (int)$page['show_in_menu']], ['coop.imported_records', 'Transactions', 1], 'in the menu, right after Consolidated Import');
    $roles = fn(string $k) => DB::all('SELECT r.role_id, r.can_create, r.can_edit, r.can_delete FROM role_page_access r JOIN pages p ON p.id = r.page_id WHERE p.page_key = :k AND r.allowed = 1 ORDER BY r.role_id', ['k' => $k]);
    eq($roles('coop.imported_records'), $roles('coop.consolidated_import'), 'given to the roles of Consolidated Import with the same rights');
    $audits = fn() => (int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE reason LIKE 'Migration 2027_05_30%'");
    $n = $audits();
    run_sql_file(DB::pdo(), APP_ROOT . '/database/migrations/2027_05_30_imported_records.sql');
    eq([(int)DB::value("SELECT COUNT(*) FROM pages WHERE page_key = 'coop.imported_records'"), $audits()], [1, $n], 'run again: one page, nothing more in the audit trail');
    Schema::flush();
    check(!in_array('database/migrations/2027_05_30_imported_records.sql', Schema::pending(), true), 'nothing pending');
    eq([ImportedRecords::sourceLabel(['kind' => 'savings', 'file_name' => 'CI-00012 members.xlsx', 'summary_json' => '{"source":"csv_review"}']),
        ImportedRecords::sourceLabel(['kind' => 'loans', 'file_name' => 'loans.csv', 'summary_json' => '{"source":"csv_review"}']),
        ImportedRecords::sourceLabel(['kind' => 'savings', 'file_name' => 'x.csv', 'summary_json' => '{"gl":[]}']),
        ImportedRecords::fileOf('CI-00012 members.xlsx'), ImportedRecords::batchOf('CI-00012 members.xlsx')],
        ['Consolidated Import', 'Import Loans', 'Opening Balances Import', 'members.xlsx', 'CI-00012'], 'each record names the import that brought it and its file');
    // a user without the page: nothing is shown or done there
    $u = (int)$GLOBALS['ids']['user.teller1'];
    Auth::actAs($u);
    Access::reset();
    check(!Access::can('coop.imported_records', 'edit') || Access::can('coop.consolidated_import', 'edit'), 'the cashier has the page only as Consolidated Import is given');
    Auth::actAs($GLOBALS['adminId']);
    Access::reset();
});
