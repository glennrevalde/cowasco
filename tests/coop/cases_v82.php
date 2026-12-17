<?php
declare(strict_types=1);

/**
 * Version 82 (workbook v39): the Filter beside the title of the Loan Accounts Center.
 *   - Open Loans: the loans not yet fully paid (current, past due, restructured), as before.
 *   - Closed Loans: the fully paid loans (paid, or paid off by a new loan: renewed). Their Loan Ledger, Internal Ledger
 *     and amortization schedule are still opened from the toolbar.
 *   - The Status box of the Filter panel narrows either one (Due in 7 days, Matured, each status); written off,
 *     cancelled and every loan are under neither.
 * The page over HTTP (the markup, the rows, print, Export to Excel) is checked by tests/water/e2e_http.php, section v82.
 */

require_once APP_ROOT . '/modules/coop/_coop.php';
require_once APP_ROOT . '/modules/coop/_loan_ledgers.php';

/** The loans the center lists for a Status, by the condition the page uses */
function v82_listed(string $status): array
{
    $p = [];
    $where = la_status_where($status, $p);
    return array_map('intval', DB::column("SELECT l.id FROM loan_accounts l WHERE 1 = 1$where ORDER BY l.id", $p));
}

/**
 * The subsidiary ledgers less the general ledger, as assertSlGl() compares them: each savings liability account, the
 * loans' principal and their accrued interest. Earlier tests write some savings balances without a journal entry on
 * purpose (the version 64 fixture), so a test of its own compares this before and after its own postings.
 */
function v82_gaps(): array
{
    $out = [];
    foreach (DB::all("SELECT DISTINCT COALESCE(p.liability_account_id, 0) AS acct, p.product_type FROM sav_products p") as $r) {
        $acctId = (int)$r['acct'] ?: Savings::liabilityAccount(['liability_account_id' => null, 'product_type' => $r['product_type']]);
        $sl = (string)DB::value('SELECT COALESCE(SUM(a.balance),0) FROM sav_accounts a JOIN sav_products p ON p.id = a.product_id WHERE COALESCE(p.liability_account_id, 0) = :a', ['a' => (int)$r['acct']]);
        $out['savings ' . DB::value('SELECT code FROM accounts WHERE id = :a', ['a' => $acctId])] = bcadd($sl, gl($acctId), 2);
    }
    $recv = acct('1210');
    $out['loans principal'] = bcsub((string)DB::value("SELECT COALESCE(SUM(principal_balance),0) FROM loan_accounts WHERE receivable_account_id = :a AND status IN ('current','past_due','restructured')", ['a' => $recv]), gl($recv), 2);
    $irec = Accts::get('loan_interest_receivable');
    $out['accrued interest'] = bcsub((string)DB::value("SELECT COALESCE(SUM(interest_accrued),0) FROM loan_accounts WHERE status IN ('current','past_due','restructured')"), gl($irec), 2);
    return $out;
}

/** The loans of the given statuses, straight from the table */
function v82_of(array $statuses): array
{
    return array_map('intval', DB::column("SELECT id FROM loan_accounts WHERE status IN ('" . implode("','", $statuses) . "') ORDER BY id"));
}

test('Version 82: a loan paid off at the counter is a Closed Loan with the date it closed; its Loan Ledger, Internal Ledger and schedule still open; a renewed loan too', function () {
    Auth::actAs($GLOBALS['adminId']);
    $gaps = v82_gaps();
    $m = newMember('Closa', 'Lina', ['membership_date' => '2025-01-01']);
    $sc = openAccount($m, 'SC', '2026-01-02');
    shift('2026-01-05');
    receipt($m, '2026-01-05', [['kind' => 'savings', 'account_id' => $sc, 'amount' => '1500']]);
    $rel = releaseLoan(approvedLoan($m, 'REG', '12000', '6', '2026-01-08'), '2026-01-10', '2026-02-10');
    $loanId = (int)$rel['loan_id'];
    check(in_array($loanId, v82_listed('open'), true) && !in_array($loanId, v82_listed('closed'), true), 'released: among the Open Loans only');
    // two amortizations paid, then the rest paid off
    receipt($m, '2026-02-10', [['kind' => 'loan', 'loan_id' => $loanId, 'amount' => '2000']]);
    receipt($m, '2026-03-10', [['kind' => 'loan', 'loan_id' => $loanId, 'amount' => '2000']]);
    $rc = receipt($m, '2026-03-20', [['kind' => 'loan', 'loan_id' => $loanId, 'payoff' => 1, 'amount' => '0']]);
    $l = Loans::loan($loanId);
    eq([$l['status'], $l['closed_on'], Dec::fix($l['principal_balance']), Dec::fix($l['interest_balance']), Dec::fix($l['penalty_balance'])], ['paid', '2026-03-20', '0.00', '0.00', '0.00'],
        'paid off: Fully paid, closed on the day it was paid off (not the day the list is looked at), nothing left');
    check(!in_array($loanId, v82_listed('open'), true) && in_array($loanId, v82_listed('closed'), true) && in_array($loanId, v82_listed('paid'), true), 'now among the Closed Loans, no longer among the Open Loans');
    eq(la_scope($l['status']), 'closed', 'its status is under Closed Loans');

    // its ledgers, as the toolbar of the center opens them (the dialog) and prints them
    ob_start();
    la_ledger($l, false, false);
    $pb = (string)ob_get_clean();
    ob_start();
    la_ledger($l, true, false);
    $all = (string)ob_get_clean();
    $led = Loans::ledgerForm($l, false);
    check(str_contains($pb, h($l['loan_no'])) && str_contains($pb, 'Principal balance <strong>0.00</strong>') && str_contains($all, 'View All'), 'Loan Ledger: the loan, its entries, the principal balance 0.00');
    check(count($led['rows'] ?? $led) >= 4, 'the release, the two payments and the payoff on it');
    ob_start();
    la_internal($l, Coop::addDays(today(), 90), false);
    $int = (string)ob_get_clean();
    $il = Loans::internalLedger($l, Coop::addDays(today(), 90));
    eq([Dec::fix($il['balance']['p']), Dec::fix($il['balance']['i']), Dec::fix($il['balance']['pen']), count(array_filter($il['rows'], fn($r) => $r['computed']))], ['0.00', '0.00', '0.00', 0],
        'Internal Ledger computed 90 days on: no interest or penalty added to a closed loan, balances 0.00');
    check(str_contains($int, h($l['loan_no'])) && !str_contains($int, 'is-computed'), '...as the dialog shows it');
    ob_start();
    la_schedule($l, false);
    $sch = (string)ob_get_clean();
    check(str_contains($sch, h($l['loan_no'])) && substr_count($sch, '<tr class="') === count(Loans::scheduleRows($loanId)), 'View Schedule: every amortization of the closed loan');
    ob_start();
    la_ledger($l, false, true);
    check(str_contains((string)ob_get_clean(), 'Loan Ledger'), '...and printed');

    // a loan renewed (paid off by a new loan, a restructuring): closed too, the new loan open, the old one's ledger opens
    $m2 = newMember('Renova', 'Ted', ['membership_date' => '2024-01-01']);
    $sc2 = openAccount($m2, 'SC', '2026-01-02');
    receipt($m2, '2026-01-05', [['kind' => 'savings', 'account_id' => $sc2, 'amount' => '2000']]);
    $old = (int)releaseLoan(approvedLoan($m2, 'REG', '20000', '12', '2026-01-10'), '2026-01-15', '2026-02-15')['loan_id'];
    $app = loanApp($m2, 'REG', '25000', '12', '2026-06-01', ['previous_loan_id' => $old, 'is_restructure' => 1]);
    check(Loans::validateApplication($app, '', 'loan.applications')['ok'], 'the restructuring application is valid');
    Loans::submitForApproval($app, 'loan.applications');
    Loans::act($app, 'approved', null, 'Version 82 test', 'loan.applications');
    $new = (int)releaseLoan($app, '2026-06-15', '2026-07-15', ['previous_loan_id' => $old, 'restructure' => true])['loan_id'];
    $ren = Loans::loan($old);
    eq([$ren['status'], $ren['closed_on'], Loans::loan($new)['status']], ['renewed', '2026-06-15', 'restructured'], 'the old loan renewed (closed on the release of the new one), the new loan restructured');
    check(in_array($old, v82_listed('closed'), true) && !in_array($old, v82_listed('open'), true), 'the renewed loan is a Closed Loan');
    check(in_array($new, v82_listed('open'), true) && !in_array($new, v82_listed('closed'), true), '...the loan that paid it off an Open Loan');
    ob_start();
    la_ledger($ren, true, false);
    check(str_contains((string)ob_get_clean(), h($ren['loan_no'])), '...its Loan Ledger opens');

    // a payment corrected: the loan is open again and leaves the Closed Loans
    $pid = (int)DB::value("SELECT id FROM loan_txns WHERE loan_id = :l AND txn_id = :t AND kind = 'payment'", ['l' => $loanId, 't' => $rc['txn_id']]);
    Txn::void((int)$rc['txn_id'], 'Version 82 test: the payoff posted by mistake');
    $l2 = Loans::loan($loanId);
    check(in_array($l2['status'], Loans::OPEN_STATUSES, true) && $l2['closed_on'] === null && $pid > 0, 'the payoff voided: open again, no closing date');
    check(in_array($loanId, v82_listed('open'), true) && !in_array($loanId, v82_listed('closed'), true), '...back among the Open Loans');
    receipt($m, '2026-03-25', [['kind' => 'loan', 'loan_id' => $loanId, 'payoff' => 1, 'amount' => '0']]);
    $l3 = Loans::loan($loanId);
    check($l3['status'] === 'paid' && $l3['closed_on'] === '2026-03-25' && in_array($loanId, v82_listed('closed'), true), 'paid off again: a Closed Loan again, with the new date');
    eq(v82_gaps(), $gaps, 'the deposits, payments, payoffs, the renewal and the void kept the subsidiary ledgers and the general ledger in step');
    assertLedgerBalanced('after the version 82 payoffs, the renewal and the void');
});

test('Version 82: Loan Accounts Center: Open Loans are the loans not yet fully paid, Closed Loans the fully paid ones (paid, renewed); the Status box under each', function () {
    eq(Loans::PAID_STATUSES, ['paid', 'renewed'], 'fully paid: paid, or paid off by a new loan');
    eq(array_values(array_intersect(Loans::PAID_STATUSES, Loans::OPEN_STATUSES)), [], 'never open and closed at once');
    eq(array_values(array_diff(array_merge(Loans::OPEN_STATUSES, Loans::PAID_STATUSES), array_keys(Loans::LOAN_STATUSES))), [], 'both are statuses of a loan');
    eq(array_values(array_diff(array_keys(Loans::LOAN_STATUSES), array_merge(Loans::OPEN_STATUSES, Loans::PAID_STATUSES))), ['written_off', 'cancelled'], 'under neither: written off and cancelled');

    // the test before this one paid off a loan at the counter and renewed another (as the earlier tests did)
    check(count(v82_of(['paid'])) > 0 && count(v82_of(['renewed'])) > 0 && count(v82_of(Loans::OPEN_STATUSES)) > 0, 'the test data holds open, fully paid and renewed loans');
    eq(v82_listed('open'), v82_of(Loans::OPEN_STATUSES), 'Open Loans: every loan current, past due or restructured, and no other');
    eq(v82_listed('closed'), v82_of(Loans::PAID_STATUSES), 'Closed Loans: every loan fully paid or renewed, and no other');
    foreach (array_keys(Loans::LOAN_STATUSES) as $st) {
        eq(v82_listed($st), v82_of([$st]), 'Status ' . Loans::LOAN_STATUSES[$st] . ': that status only');
    }
    $all = array_map('intval', DB::column('SELECT id FROM loan_accounts ORDER BY id'));
    eq(v82_listed('all'), $all, 'Every loan');
    eq(v82_listed('a word of its own'), $all, 'a Status the page does not know: every loan, as before');
    $sum = array_merge(v82_listed('open'), v82_listed('closed'), v82_of(['written_off', 'cancelled']));
    sort($sum);
    eq($sum, $all, 'open + closed + written off + cancelled = every loan, none twice');
    check(!array_diff(v82_listed('due_week'), v82_listed('open')) && !array_diff(v82_listed('matured'), v82_listed('open')), 'Due in 7 days and Matured are open loans');

    // which of the two beside the title each Status is under
    $scope = [];
    foreach (['open', 'due_week', 'matured', 'current', 'past_due', 'restructured', 'closed', 'paid', 'renewed', 'written_off', 'cancelled', 'all', 'x'] as $st) {
        $scope[$st] = la_scope($st);
    }
    eq($scope, ['open' => 'open', 'due_week' => 'open', 'matured' => 'open', 'current' => 'open', 'past_due' => 'open', 'restructured' => 'open',
        'closed' => 'closed', 'paid' => 'closed', 'renewed' => 'closed', 'written_off' => '', 'cancelled' => '', 'all' => '', 'x' => ''], 'Open Loans, Closed Loans, or neither');
    // the page's Status box lists each of them under its heading
    $page = (string)file_get_contents(APP_ROOT . '/modules/coop/loan_accounts.php');
    check(str_contains($page, "'title_after' => \$titleFilter") && str_contains($page, '<optgroup label="Open loans (not yet fully paid)">') && str_contains($page, '<optgroup label="Closed loans (fully paid)">'),
        'the page puts the Filter beside the title and groups its Status box the same way');
});
