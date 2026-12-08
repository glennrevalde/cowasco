<?php
declare(strict_types=1);

/**
 * Version 64: the requests of ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v26.xlsx.
 *  - Member Information, the member panel: a Water bills balance (every bill code of the member's water-service
 *    accounts) beside Share capital, Savings, Time deposits and Loans; each of the five opens by product, account,
 *    loan code or bill code, and each of those by its transactions (deposits, dividends and withdrawals; deposits,
 *    interest and withdrawals; deposits and accruals; releases and payments; invoices and payments);
 *  - Member Master List: the water bills still owed by each member with a water connection;
 *  - Member Master List per Detailed Account: every member with paid-up capital, savings, time deposits and loans
 *    receivable per product, water bills per bill code and the other receivables kept with a subsidiary ledger;
 *  - Statement of Financial Condition, of Operations and of Changes in Equity by Class (Members & Others), whose Total
 *    is the statement and whose classes add up to it;
 *  - the migration 2027_05_23: the four report pages, with the rights of the reports they come from.
 * The pages (the window of the balances, the reports, the Report Center) are checked over HTTP (tests/water/e2e_http.php).
 */
require_once APP_ROOT . '/modules/coop/_coop.php';
require_once APP_ROOT . '/modules/coop/_member_balances.php';

/** The member of the version 64 tests (made once): a balance of every kind, and a member with none of the water */
function v64Fixture(): array
{
    static $made = null;
    if ($made !== null) {
        return $made;
    }
    global $ids;
    Auth::actAs($GLOBALS['adminId']);
    $wt = $GLOBALS['wt'];
    $now = date('Y-m-d H:i:s');
    // a member with a share capital account and a water-service account of the member's party
    $who = v42Member('Lacson', 'Mirasol', 964001);
    $m = $who['member'];
    $f = ['m' => $m, 'sc' => $who['sc'], 'water' => 964001];
    $f['rs'] = openAccount($m, 'RS', '2026-01-05');
    $f['ss'] = openAccount($m, 'SS', '2026-01-05');
    DB::run("UPDATE sav_accounts SET status = 'active' WHERE id IN (:a, :b) AND status = 'pending'", ['a' => $f['rs'], 'b' => $f['ss']]);
    $mv = fn(int $a, string $code, string $side, string $amt, string $date, array $o = []) => Savings::move(Savings::account($a), $code, $side, $amt, $date, $o);
    // share capital: two deposits, interest on share capital (tax withheld on it) and patronage refund, a transfer out
    $mv($f['sc'], 'CSD', 'credit', '3000', '2026-01-10', ['or_no' => 'V64-001', 'description' => 'Initial share capital']);
    $mv($f['sc'], 'CSD', 'credit', '2000', '2026-02-10', ['or_no' => 'V64-002']);
    $mv($f['sc'], 'ISC', 'credit', '300', '2026-03-31', ['description' => 'Interest on share capital 2025']);
    $mv($f['sc'], 'WTX', 'debit', '30', '2026-03-31', ['description' => 'Tax withheld on the interest on share capital']);
    $mv($f['sc'], 'PR', 'credit', '200', '2026-03-31', ['description' => 'Patronage refund 2025']);
    $mv($f['sc'], 'TRO', 'debit', '500', '2026-06-01', ['description' => 'Transfer to savings']);
    // regular savings: deposits, interest and its tax, a withdrawal, and a deposit corrected (error correct: negated)
    $mv($f['rs'], 'CSD', 'credit', '5000', '2026-01-12', ['or_no' => 'V64-003']);
    $mv($f['rs'], 'CSD', 'credit', '100', '2026-01-15', ['or_no' => 'V64-004']);
    $mv($f['rs'], 'ECSD', 'credit', '100', '2026-01-15', ['negate' => true, 'description' => 'Error correct of V64-004']);
    $mv($f['rs'], 'INT', 'credit', '25.50', '2026-03-31');
    $mv($f['rs'], 'WTX', 'debit', '5.10', '2026-03-31');
    $mv($f['rs'], 'CSW', 'debit', '1000', '2026-04-15', ['or_no' => 'V64-005']);
    // special savings: one deposit
    $mv($f['ss'], 'CSD', 'credit', '1500', '2026-02-01', ['or_no' => 'V64-006']);
    // a time deposit placed in cash, two month-end accruals, and interest brought in with it before them
    [$f['td_place']] = TimeDeposits::place($m, $ids['sav.TD'], '20000', 180, '2026-06-01', ['kind' => 'cash', 'cash_account_id' => $GLOBALS['adminCash']], [], 'sav.td');
    $f['td'] = (int)DB::value('SELECT account_id FROM td_placements WHERE id = :p', ['p' => $f['td_place']]);
    DB::insert('td_accruals', ['placement_id' => $f['td_place'], 'accrual_date' => '2026-06-30', 'period_from' => '2026-06-01', 'period_to' => '2026-06-30', 'amount' => '82.19', 'txn_id' => null]);
    DB::insert('td_accruals', ['placement_id' => $f['td_place'], 'accrual_date' => '2026-07-31', 'period_from' => '2026-07-01', 'period_to' => '2026-07-31', 'amount' => '84.93', 'txn_id' => null]);
    DB::run("UPDATE td_placements SET accrued_interest = '182.12' WHERE id = :p", ['p' => $f['td_place']]);
    // an emergency loan (no charge credited to an account), released and paid once
    $app = approvedLoan($m, 'EMR', '6000', '6', '2026-02-01', 'Approved by the Board for the version 64 test');
    $f['loan'] = (int)releaseLoan($app, '2026-02-05', '2026-02-20')['loan_id'];
    shift(today(), '1000');
    $f['or'] = receipt($m, '2026-02-20', [['kind' => 'loan', 'loan_id' => $f['loan'], 'amount' => '1500']]);
    // water: a bill of 12 m3 paid 100.00 at the water cashier, a one-time bill open, and a cancelled one
    [$f['reading'], $f['wamt']] = wt_bill(964001, 12, '2026-10-01');
    $f['pay'] = wt_collect(964001, [['type' => 'water', 'id' => $f['reading'], 'payment_amount' => '100.00']], '2026-10-05');
    $f['code'] = (int)(DB::value("SELECT code_id FROM bill_codes WHERE code = 'V64 RECONNECTION'")
        ?: DB::insert('bill_codes', ['code' => 'V64 RECONNECTION', 'description' => 'Reconnection fee', 'type' => 'Service', 'ar_account' => $wt['ar'], 'income_account' => $wt['sales'],
            'cost_price' => 0, 'sales_price' => '0.00', 'allow_member_discount' => 0, 'created_at' => $now, 'updated_at' => $now]));
    $ref = fn() => DB::insert('global_billing_sequence', ['created_at' => $now]);
    $f['ot'] = DB::insert('one_time_bills', ['global_ref_number' => $ref(), 'member_id' => 964001, 'bill_code_id' => $f['code'], 'quantity' => 1, 'bill_date' => '2026-10-20', 'due_date' => '2026-11-04',
        'term_days' => 15, 'total_amount' => '350.00', 'gross_amount' => '350.00', 'amount_paid' => '50.00', 'status' => 'unpaid', 'created_by' => (int)$GLOBALS['adminId'], 'created_at' => $now]);
    DB::insert('one_time_bills', ['global_ref_number' => $ref(), 'member_id' => 964001, 'bill_code_id' => $f['code'], 'quantity' => 1, 'bill_date' => '2026-10-21', 'due_date' => '2026-11-05',
        'term_days' => 15, 'total_amount' => '999.00', 'gross_amount' => '999.00', 'amount_paid' => '0.00', 'status' => 'cancelled', 'created_by' => (int)$GLOBALS['adminId'], 'created_at' => $now]);
    // a member without a water-service account
    $f['plain'] = newMember('Ocampo', 'Bettina');
    $f['member'] = Coop::member($m);
    return $made = $f;
}

/** The sums of a level-2 view by its labels */
function v64Sums(array $d): array
{
    return array_map(fn($v) => Dec::fix($v), $d['sums']);
}

test('Version 64: the member panel has a Water bills balance (every bill code of the member\'s water-service accounts) and each of its five balances opens by product, account, loan code or bill code', function () {
    $f = v64Fixture();
    $m = $f['member'];
    $s = Coop::memberSummary($f['m'], true);
    $waterOpen = Dec::add(Dec::sub($f['wamt'], '100.00', 2), '300.00', 2);
    eqm($s['water'], $waterOpen, 'Water bills: the water bill less the 100.00 collected, and the one-time bill less its 50.00 paid (the cancelled bill left out)');
    eqm($s['share_capital'], '4970.00', 'share capital: 3,000 + 2,000 + 300 - 30 + 200 - 500');
    eqm($s['savings'], '5520.40', 'savings: 5,000 + 100 - 100 + 25.50 - 5.10 - 1,000, and 1,500 of special savings');
    eqm($s['time_deposits'], '20000.00', 'time deposits: the principal');
    eq(array_key_exists('water', Coop::memberSummary($f['m'])), true, 'the summary without the water balance still has the key');
    eq(Coop::memberSummary($f['m'])['water'], null, '...left null when not asked for (the pickers and the loan checks)');
    eq(Coop::memberSummary($f['plain'], true)['water'], null, 'a member without a water-service account has no water balance');
    // the panel: five buttons that open the balances
    $html = member_card($m);
    preg_match_all('/data-bal-open="[^"]*drill=(\w+)"/', $html, $k);
    eq($k[1], ['share', 'savings', 'td', 'loans', 'water'], 'the five balances of the member panel open their views, Water bills last');
    check(str_contains($html, 'member-card-figs has-5') && str_contains($html, '<span>Water bills</span><strong>' . Dec::money($waterOpen) . '</strong>'), 'Water bills with its amount, in a panel of five');
    $plain = member_card(Coop::member($f['plain']));
    preg_match_all('/data-bal-open="[^"]*drill=(\w+)"/', $plain, $k2);
    eq($k2[1], ['share', 'savings', 'td', 'loans'], 'a member without a water-service account: the four balances');
    check(!str_contains($plain, 'Water bills') && !str_contains($plain, 'has-5'), '...and no Water bills');
    check(str_contains(member_card($m, false, ['loans', 'p' . $GLOBALS['ids']['loan.EMR']]), 'data-bal-auto='), 'a report\'s link opens the page with the window on the view');
    // level 1: the totals are the panel's
    foreach (['share' => $s['share_capital'], 'savings' => $s['savings'], 'td' => $s['time_deposits'], 'loans' => $s['loan_balance'], 'water' => $s['water']] as $kind => $total) {
        eqm(MemberBalances::level1($m, $kind)['total'], $total, "the $kind view adds up to the panel's balance");
    }
    $sh = MemberBalances::level1($m, 'share');
    eq(array_column($sh['rows'], 'drill'), ['p' . $GLOBALS['ids']['sav.SC']], 'share capital by product');
    eq($sh['facts']['Subscribed capital'] ?? '', Dec::money($m['subscribed_capital']), '...with the subscribed capital');
    eq($sh['facts']['Unpaid subscription'] ?? '', Dec::money(Dec::max('0', Dec::sub($m['subscribed_capital'], '4970', 2))), '...and the unpaid subscription');
    $sv = MemberBalances::level1($m, 'savings');
    eq(array_column($sv['rows'], 'drill'), ['a' . $f['rs'], 'a' . $f['ss']], 'savings by account: the regular and the special savings');
    eq(array_column($sv['rows'], 'balance'), ['4020.40', '1500.00'], '...each with its balance');
    $td = MemberBalances::level1($m, 'td');
    eq([array_column($td['rows'], 'drill'), $td['rows'][0]['accrued'] ?? null], [['p' . $GLOBALS['ids']['sav.TD']], '182.12'], 'time deposits by product, with the interest accrued to date');
    $ln = MemberBalances::level1($m, 'loans');
    eq(array_column($ln['rows'], 'drill'), ['p' . $GLOBALS['ids']['loan.EMR']], 'loans by loan code');
    check(str_starts_with($ln['rows'][0]['name'], '2 Emergency Loan'), 'the loan code with its product: ' . $ln['rows'][0]['name']);
    $wa = MemberBalances::level1($m, 'water');
    // version 74: one row per bill, by its bill date (not one row per bill code)
    $bills = array_column($wa['rows'], 'balance', 'drill');
    eqm($bills['bw' . $f['reading']] ?? 'x', Dec::sub($f['wamt'], '100.00', 2), 'water bills one row per bill: the water bill');
    eq(array_values(array_map(fn($r) => $r['balance'], array_filter($wa['rows'], fn($r) => str_starts_with($r['drill'], 'bo')))), ['300.00'], '...and the one-time bill (the cancelled bill is not a bill)');
    check(isset($wa['facts']['Water-service account W964001']) && $wa['facts']['Water-service account W964001'] === 'Active, connected', 'the member\'s water-service account and its state');
    eq(MemberBalances::level1(Coop::member($f['plain']), 'water')['rows'], [], 'no water-service account: no bill code');
    eq(MemberBalances::level1(Coop::member($f['plain']), 'water')['empty'], 'No water-service account.', '...and it says so');
});

test('Version 64: a product opens its transactions: share capital deposits, dividends and withdrawals; savings deposits, interest and withdrawals; each with the balance after it', function () {
    $f = v64Fixture();
    $m = $f['member'];
    $sc = MemberBalances::level2($m, 'share', 'p' . $GLOBALS['ids']['sav.SC']);
    eq(v64Sums($sc), ['Deposits' => '5000.00', 'Dividends' => '470.00', 'Withdrawals' => '500.00', 'Balance' => '4970.00'],
        'share capital: deposits 5,000; dividends 300 interest on share capital less 30 tax plus 200 patronage refund; withdrawals 500');
    $rows = $sc['sections'][0]['tables'][0]['rows'];
    eq(array_map(fn($r) => [$r['date'], $r['deposit'], $r['dividend'], $r['withdrawal'], $r['balance']], $rows), [
        ['2026-01-10', '3000.00', '', '', '3000.00'], ['2026-02-10', '2000.00', '', '', '5000.00'], ['2026-03-31', '', '300.00', '', '5300.00'],
        ['2026-03-31', '', '-30.00', '', '5270.00'], ['2026-03-31', '', '200.00', '', '5470.00'], ['2026-06-01', '', '', '500.00', '4970.00']], 'each transaction in its column, with the balance after it');
    eq([$rows[0]['ref'], $rows[0]['what'], $rows[0]['sub']], ['V64-001', 'Cash Savings Deposit', 'Initial share capital'], 'the reference (the OR no.), the transaction code and the description');
    eq($sc['sections'][0]['note'], '', 'the transactions add up to the account\'s balance');
    eq(array_column($sc['sections'][0]['tables'][0]['columns'], 'label'), ['Date', 'Reference', 'Transaction', 'Deposit', 'Dividend', 'Withdrawal', 'Balance'], 'the columns of the share capital');
    $rs = MemberBalances::level2($m, 'savings', 'a' . $f['rs']);
    eq(v64Sums($rs), ['Deposits' => '5000.00', 'Interest' => '20.40', 'Withdrawals' => '1000.00', 'Balance' => '4020.40'],
        'savings: deposits 5,100 less the 100 corrected; interest 25.50 less 5.10 tax; the withdrawal');
    $rr = $rs['sections'][0]['tables'][0]['rows'];
    eq(array_map(fn($r) => [$r['deposit'], $r['interest'], $r['withdrawal']], array_slice($rr, 1, 2)), [['100.00', '', ''], ['-100.00', '', '']], 'an error correct of a deposit is the deposit taken back');
    eq(array_column($rs['sections'][0]['tables'][0]['columns'], 'label'), ['Date', 'Reference', 'Transaction', 'Deposit', 'Interest', 'Withdrawal', 'Balance'], 'the columns of the savings');
    eq($rs['name'], Savings::account($f['rs'])['account_no'] . ', ' . MemberBalances::level1($m, 'savings')['rows'][0]['sub'], 'the title names the account and its product');
    // a key that is not the member's opens nothing
    eq(MemberBalances::level2($m, 'savings', 'a' . $f['sc']), null, 'a share capital account is not a savings account');
    eq(MemberBalances::level2(Coop::member($f['plain']), 'savings', 'a' . $f['rs']), null, 'another member\'s account opens nothing');
    eq(MemberBalances::level2($m, 'share', 'a' . $f['sc']), null, 'share capital opens by product (p), not by account');
});

test('Version 64: a time deposit product opens each placement with its deposits and its accruals; a loan code its releases and payments', function () {
    $f = v64Fixture();
    $m = $f['member'];
    $td = MemberBalances::level2($m, 'td', 'p' . $GLOBALS['ids']['sav.TD']);
    eq(v64Sums($td), ['Deposits' => '20000.00', 'Withdrawals' => '0.00', 'Principal' => '20000.00', 'Accrued interest' => '182.12'], 'the deposits, the principal and the interest accrued to date');
    $sec = $td['sections'][0];
    eq([$sec['facts']['Certificate'], $sec['facts']['Placed'], $sec['facts']['Accrued interest']], [(string)DB::value('SELECT certificate_no FROM td_placements WHERE id = :p', ['p' => $f['td_place']]), '06/01/2026', '182.12'],
        'the placement: its certificate, the date placed and the accrued interest');
    eq(array_column($sec['tables'], 'caption'), ['Deposits and withdrawals', 'Interest accruals'], 'its deposits and its accruals');
    $acc = $sec['tables'][1]['rows'];
    eq(array_map(fn($r) => [$r['date'], $r['amount'], $r['accrued']], $acc), [['2026-06-01', '15.00', ''], ['2026-06-30', '82.19', '97.19'], ['2026-07-31', '84.93', '182.12']],
        'the interest accrued before the accruals on file first (brought in with the placement), then each month-end accrual and the total accrued after it');
    eq($sec['tables'][1]['foot']['amount'] ?? '', '182.12', '...the accrued interest of the placement still running');
    $loan = Loans::loan($f['loan']);
    $ln = MemberBalances::level2($m, 'loans', 'p' . $GLOBALS['ids']['loan.EMR']);
    $owed = Dec::sum([$loan['principal_balance'], $loan['interest_balance'], $loan['penalty_balance']]);
    $rel = DB::row("SELECT principal_dr + interest_dr + penalty_dr AS dr FROM loan_txns WHERE loan_id = :l AND kind = 'release' AND is_voided = 0", ['l' => $f['loan']]);
    eq(v64Sums($ln)['Released'], Dec::fix($rel['dr']), 'Released: what the release charged the loan');
    eq(v64Sums($ln)['Paid'], '1500.00', 'Paid: the official receipt');
    eq(v64Sums($ln)['Balance'], Dec::fix($owed), 'Balance: the principal, interest and penalty still owed');
    $rows = $ln['sections'][0]['tables'][0]['rows'];
    $pay = array_values(array_filter($rows, fn($r) => $r['payment'] !== ''))[0];
    eq([$pay['date'], $pay['ref'], $pay['payment']], ['2026-02-20', $f['or']['receipt_no'], '1500.00'], 'the payment with its OR no.');
    $lt = DB::row("SELECT * FROM loan_txns WHERE loan_id = :l AND kind = 'payment' AND is_voided = 0", ['l' => $f['loan']]);
    check(str_contains($pay['sub'], 'rincipal ' . Dec::money($lt['principal_cr'])), 'the payment shows its principal part: ' . $pay['sub']);
    eq(end($rows)['balance'], Dec::fix($owed), 'the balance after the last entry is what the loan owes');
    eq($ln['sections'][0]['note'], '', '...the ledger adds up to the loan');
    check(!in_array('Charges and credits', array_column($ln['sections'][0]['tables'][0]['columns'], 'label'), true), 'no Charges and credits column on a loan without penalties, waivers or adjustments');
    eq(MemberBalances::level2(Coop::member($f['plain']), 'loans', 'p' . $GLOBALS['ids']['loan.EMR']), null, 'a member without that loan code: nothing');
});

test('Version 64: a bill code opens its invoices and the payments applied to them, in date order with the balance', function () {
    $f = v64Fixture();
    $m = $f['member'];
    $w = MemberBalances::level2($m, 'water', 'c' . $GLOBALS['wt']['code']);
    $open = Dec::sub($f['wamt'], '100.00', 2);
    eq(v64Sums($w), ['Invoices' => Dec::fix($f['wamt']), 'Payments' => '100.00', 'Balance' => Dec::fix($open)], 'the invoice, the payment and the balance of the water bill code');
    $rows = $w['sections'][0]['tables'][0]['rows'];
    eq(count($rows), 2, 'the invoice and its payment');
    $no = 'WTR-' . ((string)DB::value('SELECT global_ref_number FROM bill_readings WHERE reading_id = :r', ['r' => $f['reading']]) ?: $f['reading']);
    eq([$rows[0]['date'], $rows[0]['ref'], $rows[0]['invoice'], $rows[0]['balance']], ['2026-10-01', $no, Dec::fix($f['wamt']), Dec::fix($f['wamt'])], 'the invoice: its date, its number and its amount');
    eq([$rows[1]['date'], $rows[1]['ref'], $rows[1]['payment'], $rows[1]['balance']], ['2026-10-05', (string)$f['pay']['receipt_no'], '100.00', Dec::fix($open)], 'the payment: the official receipt of the water cashier');
    check(str_contains($rows[0]['sub'], 'due 10/15/2026'), 'the invoice says when it is due: ' . $rows[0]['sub']);
    $ot = MemberBalances::level2($m, 'water', 'c' . $f['code']);
    $or = $ot['sections'][0]['tables'][0]['rows'];
    eq(array_map(fn($r) => [$r['invoice'], $r['payment'], $r['balance']], $or), [['350.00', '', '350.00'], ['', '50.00', '300.00']],
        'a bill paid before the receipts on file: its Paid amount stands for the payment');
    check(str_contains($or[1]['what'], 'before the receipts on file'), '...said so: ' . $or[1]['what']);
    eq(MemberBalances::level2($m, 'water', 'c999999'), null, 'a bill code the member has no bill of: nothing');
    eq(BillAccounts::codeLabel(0, '', ''), 'Water bill', 'a bill without a bill code');
    // the view and the window: the page's own answer
    $html = bal_view($m, 'water', '', MemberBalances::level1($m, 'water'), false);
    check(str_contains($html, 'data-bal-level="1"') && str_contains($html, 'data-bal-drill="bw' . $f['reading'] . '"'), 'the list: a line per bill that opens it (version 74)');
    $html2 = bal_view($m, 'water', 'c' . $f['code'], $ot, false);
    check(str_contains($html2, 'data-bal-level="2"') && str_contains($html2, 'Invoices and payments') && !str_contains($html2, 'data-bal-drill'), 'the transactions: no further line to open');
    $printed = bal_view($m, 'loans', '', MemberBalances::level1($m, 'loans'), true);
    check(!str_contains($printed, 'data-bal-drill') && !str_contains($printed, 'Choose a line'), 'printed: no line to click');
});

test('Version 64: the Member Master List has the water bills still owed by each member with a water connection, blank for the others', function () {
    $f = v64Fixture();
    $d = pt_report('coop_members', ['status' => '', 'mtype' => '', 'branch' => '', 'cluster' => '', 'q' => 'Lacson']);
    $keys = array_column($d['columns'], 'key');
    eq(array_slice($keys, array_search('loans', $keys, true)), ['loans', 'water_accounts', 'water'], 'Water bills after Loans outstanding (the account numbers an extra column)');
    $col = array_column($d['columns'], null, 'key');
    eq([$col['water']['label'], $col['water']['type'], !empty($col['water_accounts']['optional'])], ['Water bills', 'money', true], 'a money column; Water-service account is optional');
    $row = $d['rows'][0];
    eqm($row['water'], Coop::memberSummary($f['m'], true)['water'], 'the member\'s water bills: the balance of the member panel');
    eq($row['water_accounts'], 'W964001', '...and the water-service account');
    check(str_contains((string)($row['_links']['water'] ?? ''), 'drill=water'), 'the amount opens the member\'s water bills by bill code');
    $p = pt_report('coop_members', ['status' => '', 'mtype' => '', 'branch' => '', 'cluster' => '', 'q' => 'Ocampo, Bettina'])['rows'][0];
    eq([$p['water'], $p['water_accounts'], isset($p['_links']['water'])], ['', '', false], 'a member without a water-service account: blank, no link');
    $all = pt_report('coop_members', ['status' => '', 'mtype' => '', 'branch' => '', 'cluster' => '', 'q' => '']);
    eqm($all['totals']['water'], Dec::sum(array_map(fn($r) => (string)($r['water'] ?: '0'), $all['rows'])), 'the total of the column');
    $check = '0';
    foreach (MemberBalances::waterBalancesOfMembers() as $v) {
        $check = Dec::add($check, $v, 2);
    }
    eqm($all['totals']['water'], $check, '...every member with a water connection');
});

test('Version 64: Member Master List per Detailed Account: paid-up capital, savings, time deposits and loans per product, water bills per bill code and the other receivables with a subsidiary ledger', function () {
    global $ids;
    $f = v64Fixture();
    // an other receivable kept with a subsidiary ledger: an advance to the member; the loan receivable is never one
    $adv = coop_fx_new_account('1297', 'Advances to Members (V64)', 'Other Current Asset', 'Asset', 'Debit');
    DB::run('UPDATE accounts SET with_sl = 1 WHERE id IN (:a, :b)', ['a' => $adv, 'b' => acct('1210')]);
    $on = (int)DB::value('SELECT other_name_id FROM members WHERE id = :m', ['m' => $f['m']]);
    DB::tx(fn() => Txn::save('journal', ['txn_date' => '2026-05-02', 'memo' => 'Cash advance (V64)', 'status' => 'open', 'class_id' => $ids['class.HO']],
        [['line_kind' => 'journal', 'account_id' => $adv, 'amount' => 750, 'description' => 'Advance', 'other_name_id' => $on, 'class_id' => $ids['class.HO']],
         ['line_kind' => 'journal', 'account_id' => $GLOBALS['adminCash'], 'amount' => -750, 'description' => 'Paid', 'class_id' => $ids['class.HO']]]));
    MemberDefaults::reset();
    $d = pt_report('coop_member_accounts', ['status' => '', 'mtype' => '', 'branch' => '', 'cluster' => '', 'q' => 'Lacson', 'with_balance' => '']);
    $col = array_column($d['columns'], null, 'key');
    $row = $d['rows'][0];
    eq(array_values(array_unique(array_filter(array_column($d['columns'], 'band')))), ['Paid-up capital', 'Savings deposits', 'Time deposits', 'Loans receivable', 'Water bills', 'Other receivables'],
        'the groups of columns, in order');
    eqm($row['s' . $ids['sav.SC']], '4970.00', 'paid-up capital per share capital product');
    eq([$row['d' . $ids['sav.RS']], $row['d' . $ids['sav.SS']], $row['d_total']], ['4020.40', '1500.00', '5520.40'], 'savings per product, and their total');
    eqm($row['t' . $ids['sav.TD']], '20000.00', 'time deposits per product');
    eqm($row['l' . $ids['loan.EMR']], Loans::loan($f['loan'])['principal_balance'], 'loans receivable: the principal still owed, per loan product');
    eqm($row['w' . $GLOBALS['wt']['code']], Dec::sub($f['wamt'], '100.00', 2), 'water bills per bill code');
    eqm($row['w' . $f['code']], '300.00', '...each code a column');
    eqm($row['r' . $adv], '750.00', 'the other receivable: the member\'s balance on the With SL account');
    check(!isset($col['r' . acct('1210')]), 'the loan receivable account (With SL) is not an other receivable: the loans have their own columns');
    check(!isset($col['r' . $GLOBALS['wt']['ar']]), 'nor the water receivable account');
    eq($col['d_total']['band'] ?? '', 'Savings deposits', 'a group of more than one column has a Total');
    check(!isset($col['s_total']), '...one with one column has none');
    check(str_contains((string)$row['_links']['l' . $ids['loan.EMR']], 'drill=loans&key=p' . $ids['loan.EMR']), 'an amount opens the member\'s balance on that product');
    check(str_contains((string)$row['_links']['d' . $ids['sav.RS']], 'key=a' . $f['rs']), 'a savings amount opens the account');
    check(str_contains((string)$row['_links']['r' . $adv], 'p=rpt.subsidiary_ledger') && str_contains((string)$row['_links']['r' . $adv], 'sl_name=m' . $f['m']), 'an other receivable opens the member\'s subsidiary ledger of the account');
    // only members with an amount
    $p = pt_report('coop_member_accounts', ['status' => '', 'mtype' => '', 'branch' => '', 'cluster' => '', 'q' => 'Ocampo, Bettina', 'with_balance' => '1']);
    eq($p['rows'], [], 'Only members with an amount leaves out a member with nothing');
    // the whole list: the totals are the ledgers'
    $all = pt_report('coop_member_accounts', ['status' => '', 'mtype' => '', 'branch' => '', 'cluster' => '', 'q' => '', 'with_balance' => '']);
    $sum = fn(string $prefix) => Dec::sum(array_map(fn($k) => (string)$all['totals'][$k], array_filter(array_keys($all['totals']), fn($k) => preg_match('/^' . $prefix . '\d+$/', (string)$k))));
    eqm($sum('l'), DB::value("SELECT COALESCE(SUM(principal_balance), 0) FROM loan_accounts WHERE status IN ('current','past_due','restructured')"), 'the loans receivable of every member: the loan ledgers');
    eqm($sum('s'), DB::value("SELECT COALESCE(SUM(a.balance), 0) FROM sav_accounts a JOIN sav_products p ON p.id = a.product_id WHERE p.product_type = 'share_capital' AND a.status <> 'closed'"),
        'the paid-up capital of every member: the share capital ledgers');
    DB::run('UPDATE accounts SET with_sl = 0 WHERE id = :b', ['b' => acct('1210')]);
});

test('Version 64: the Statement of Financial Condition by Class: a column for each class, whose Total is the Statement of Financial Condition and whose classes add up to it', function () {
    global $ids;
    v64Fixture();
    // an entry with a line of each class: the head office and the branch out of balance on their own
    DB::tx(fn() => Txn::save('journal', ['txn_date' => today(), 'memo' => 'Cash moved to the branch (V64)', 'status' => 'open', 'class_id' => $ids['class.HO']],
        [['line_kind' => 'journal', 'account_id' => $ids['cash.BR2'], 'amount' => 400, 'description' => 'In', 'class_id' => $ids['class.BR2']],
         ['line_kind' => 'journal', 'account_id' => $ids['cash.HO'], 'amount' => -400, 'description' => 'Out', 'class_id' => $ids['class.HO']]]));
    $c = pt_report('coop_sfc_class', ['asof' => today()]);
    $s = pt_report('coop_sfc', ['asof' => today(), 'unit' => '']);
    $classes = array_values(array_filter(array_column($c['columns'], 'key'), fn($k) => preg_match('/^c\d+$/', $k)));
    check(in_array('c' . $ids['class.HO'], $classes, true) && in_array('c' . $ids['class.BR2'], $classes, true), 'a column for each class: ' . implode(', ', array_column($c['columns'], 'label')));
    eq(end($c['columns'])['label'], 'Total', 'the Total last');
    $byName = fn(array $rows) => array_column(array_filter($rows, fn($r) => isset($r['amount']) || isset($r['total'])), null, 'name');
    $st = $byName($s['rows']);
    $ct = $byName($c['rows']);
    eq(array_values(array_diff(array_keys($st), array_keys($ct))), [], 'every line of the Statement of Financial Condition');
    $bad = [];
    foreach ($ct as $name => $r) {
        // a line only here: an account whose classes net to nothing
        if (Dec::cmp($r['total'], (string)($st[$name]['amount'] ?? '0')) !== 0) {
            $bad[] = "$name: {$r['total']} / " . ($st[$name]['amount'] ?? 'none');
        }
        $sum = Dec::sum(array_map(fn($k) => (string)($r[$k] === '' ? '0' : $r[$k]), $classes));
        if (Dec::cmp($sum, $r['total']) !== 0) {
            $bad[] = "$name: classes $sum, total {$r['total']}";
        }
    }
    eq($bad, [], 'each line: the Total is the statement\'s amount, and the classes add up to it');
    check(str_contains($c['notes'], 'Total assets equal total liabilities'), 'assets equal liabilities and equity in total');
    check(str_contains($c['notes'], 'do not balance on their own') && str_contains($c['notes'], Classes::name($ids['class.HO'])), 'the classes out of balance on their own are named');
    $cash = $ct[(string)DB::value("SELECT CONCAT(code, ' ', name) FROM accounts WHERE id = :a", ['a' => $ids['cash.BR2']])];
    check(str_contains((string)($cash['_links']['c' . $ids['class.BR2']] ?? ''), 'class_id=' . $ids['class.BR2']), 'an amount opens the General Ledger of the account for that class');
});

test('Version 64: the Statement of Operations and of Changes in Equity by Class: Totals of the statements, classes that add up, the equity of each class that of its Financial Condition', function () {
    global $ids;
    v64Fixture();
    $from = Report::fiscalYearStart(today());
    $c = pt_report('coop_sop_class', ['from' => $from, 'to' => today()]);
    $s = pt_report('coop_sop', ['from' => $from, 'to' => today(), 'unit' => '']);
    $classes = array_values(array_filter(array_column($c['columns'], 'key'), fn($k) => preg_match('/^c\d+$/', $k)));
    $byName = fn(array $rows) => array_column(array_filter($rows, fn($r) => isset($r['amount']) || isset($r['total'])), null, 'name');
    $st = $byName($s['rows']);
    $ct = $byName($c['rows']);
    $nsName = fn(array $names) => array_values(array_filter($names, fn($n) => str_starts_with((string)$n, 'NET ')))[0] ?? '';
    $sNs = $nsName(array_keys($st));
    $cNs = $nsName(array_keys($ct));
    eq(array_values(array_diff(array_keys($st), array_keys($ct), [$sNs])), [], 'every line of the Statement of Operations');
    eqm($ct[$cNs]['total'], $st[$sNs]['amount'], 'the net surplus of the Total: the statement\'s');
    $bad = [];
    foreach ($ct as $name => $r) {
        if (!str_contains((string)$name, '%)') && $name !== $cNs && Dec::cmp($r['total'], (string)($st[$name]['amount'] ?? '0')) !== 0) {
            $bad[] = "$name: {$r['total']} / " . ($st[$name]['amount'] ?? 'none');
        }
        if (!str_contains((string)$name, '%)') && Dec::cmp(Dec::sum(array_map(fn($k) => (string)($r[$k] === '' ? '0' : $r[$k]), $classes)), $r['total']) !== 0) {
            $bad[] = "$name: the classes do not add up";
        }
    }
    eq($bad, [], 'each line: the Total is the statement\'s, and the classes add up to it');
    $signs = array_unique(array_map(fn($k) => Dec::isNeg($ct[$cNs][$k]) ? -1 : (Dec::isPos($ct[$cNs][$k]) ? 1 : 0), $classes));
    eq($cNs, in_array(-1, $signs, true) && in_array(1, $signs, true) ? 'NET SURPLUS (NET LOSS)' : (Dec::isNeg($ct[$cNs]['total']) ? 'NET LOSS' : 'NET SURPLUS'), 'the last line says what it is: ' . $cNs);
    // changes in equity: the Total is the statement; each class ends at its equity on the Statement of Financial Condition by Class
    $e = pt_report('coop_sce_class', ['from' => $from, 'to' => today()]);
    $se = pt_report('coop_sce', ['from' => $from, 'to' => today()]);
    $eClasses = array_values(array_filter(array_column($e['columns'], 'key'), fn($k) => preg_match('/^c\d+$/', $k)));
    $blocks = [];
    $cur = '';
    foreach ($e['rows'] as $r) {
        if (($r['_class'] ?? '') === 'group-row') {
            $cur = $r['name'];
            continue;
        }
        $blocks[$cur][] = $r;
    }
    eq(array_keys($blocks), ['PAID-UP SHARE CAPITAL', 'STATUTORY FUNDS', 'UNDIVIDED NET SURPLUS AND OTHER EQUITY', 'TOTAL MEMBERS\' EQUITY'], 'a block for each part of equity, then the total');
    $sBegin = $se['rows'][0];
    $sEnd = end($se['rows']);
    foreach (['PAID-UP SHARE CAPITAL' => 'cap', 'STATUTORY FUNDS' => 'fund', 'UNDIVIDED NET SURPLUS AND OTHER EQUITY' => 'other', 'TOTAL MEMBERS\' EQUITY' => 'total'] as $b => $k) {
        $rows = $blocks[$b];
        eqm($rows[0]['total'], $sBegin[$k], "$b: the balance at the start is the statement's");
        eqm(end($rows)['total'], $sEnd[$k], "$b: the balance at the end is the statement's");
    }
    $sfc = pt_report('coop_sfc_class', ['asof' => today()]);
    $eq = array_values(array_filter($sfc['rows'], fn($r) => $r['name'] === 'TOTAL MEMBERS\' EQUITY'))[0];
    $end = end($blocks['TOTAL MEMBERS\' EQUITY']);
    $bad = [];
    foreach ($eClasses as $k) {
        if (Dec::cmp((string)$end[$k], (string)($eq[$k] ?? '0')) !== 0) {
            $bad[] = $k . ': ' . $end[$k] . ' / ' . ($eq[$k] ?? '0');
        }
    }
    eq($bad, [], 'each class ends at its members\' equity on the Statement of Financial Condition by Class');
    check(!str_contains($e['notes'], 'does not agree'), 'every ending balance agrees with the ledger');
});

test('Version 64: the migration 2027_05_23 adds the four report pages after the reports they come from, with their rights, and can be run again', function () {
    $file = APP_ROOT . '/database/migrations/2027_05_23_member_balances_class_statements.sql';
    $keys = ['rpt.coop_member_accounts' => 'rpt.coop_members', 'rpt.coop_sfc_class' => 'rpt.coop_sfc', 'rpt.coop_sop_class' => 'rpt.coop_sop', 'rpt.coop_sce_class' => 'rpt.coop_sce'];
    $rights = fn(string $k) => DB::all('SELECT r.role_id, r.allowed, r.can_print FROM role_page_access r JOIN pages p ON p.id = r.page_id WHERE p.page_key = :k AND r.allowed = 1 ORDER BY r.role_id', ['k' => $k]);
    // a database of version 63: the pages are not there yet
    $saved = [];
    foreach ($keys as $k => $_) {
        $saved[$k] = $rights($k);
        DB::run('DELETE r FROM role_page_access r JOIN pages p ON p.id = r.page_id WHERE p.page_key = :k', ['k' => $k]);
        DB::run('DELETE FROM pages WHERE page_key = :k', ['k' => $k]);
    }
    Schema::flush();
    foreach (array_keys($_SESSION ?? []) as $sk) { if (str_starts_with((string)$sk, 'schema_ok_')) { unset($_SESSION[$sk]); } }
    check(in_array('database/migrations/2027_05_23_member_balances_class_statements.sql', Schema::pending(), true), 'until it is run, the program asks for the update script');
    $audits = fn() => (int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE reason LIKE 'Migration 2027_05_23%'");
    $before = $audits();
    run_sql_file(DB::pdo(), $file);
    foreach ($keys as $k => $src) {
        $p = DB::row('SELECT p.name, p.sort_order, p.module_id, p.page_type, p.menu_group, p.show_in_menu FROM pages p WHERE p.page_key = :k', ['k' => $k]);
        $s = DB::row('SELECT sort_order, module_id FROM pages WHERE page_key = :k', ['k' => $src]);
        check($p && (int)$p['sort_order'] === (int)$s['sort_order'] + 5 && (int)$p['module_id'] === (int)$s['module_id'] && $p['page_type'] === 'report' && $p['menu_group'] === 'Reports' && (int)$p['show_in_menu'] === 1,
            "$k: a report of Members & Others, right after $src");
        eq($rights($k), $rights($src), "$k: the roles that open $src, with the same Print right");
    }
    eq((string)DB::value("SELECT name FROM pages WHERE page_key = 'rpt.coop_sce_class'"), 'Statement of Changes in Equity by Class', 'the names of the pages');
    eq($audits(), $before + 1, 'the change is in the audit trail');
    // a right taken away on Page Access stays away when the script is run again
    DB::run("DELETE r FROM role_page_access r JOIN pages p ON p.id = r.page_id WHERE p.page_key = 'rpt.coop_sop_class' AND r.role_id = :r", ['r' => (int)$rights('rpt.coop_sop_class')[0]['role_id']]);
    $after = $rights('rpt.coop_sop_class');
    run_sql_file(DB::pdo(), $file);
    eq($rights('rpt.coop_sop_class'), $after, 'run again: the rights set on Page Access stay as they are');
    eq($audits(), $before + 1, '...and nothing more in the audit trail');
    Schema::flush();
    foreach (array_keys($_SESSION ?? []) as $sk) { if (str_starts_with((string)$sk, 'schema_ok_')) { unset($_SESSION[$sk]); } }
    check(!in_array('database/migrations/2027_05_23_member_balances_class_statements.sql', Schema::pending(), true), 'once run, nothing is asked');
    $reg = require APP_ROOT . '/app/registry.php';
    $order = array_keys($reg['pages']);
    foreach ($keys as $k => $src) {
        eq(array_search($k, $order, true), array_search($src, $order, true) + 1, "$k is right after $src in the registry (a new installation)");
    }
    foreach ($saved as $k => $rows) {
        check(count($rows) > 0, "$k had rights on the test database");
    }
});
