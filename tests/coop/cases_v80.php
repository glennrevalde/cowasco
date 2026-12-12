<?php
declare(strict_types=1);

/**
 * Version 80 (workbook v37): installment invoices (Customers > Create Installment Invoices) and the Terms box with
 * New and Edit.
 */

require_once APP_ROOT . '/modules/customers/_installments.php';

/** A customer and a service item for the installment tests */
function v80_customer(string $name): int
{
    return (int)(DB::value('SELECT id FROM customers WHERE name = :n', ['n' => $name]) ?: DB::insert('customers', ['name' => $name, 'billing_address' => 'Poblacion', 'is_active' => 1]));
}

function v80_item(): int
{
    return pt_item('V80MOTOR', 'Motorcycle (sold on installment)', 'service', '120000', '0', false);
}

function v80_term(int $months): int
{
    $id = DB::value('SELECT id FROM terms WHERE installment_months = :m ORDER BY id LIMIT 1', ['m' => $months]);
    return $id ? (int)$id : TermsList::save(null, ['months' => $months], 'months', Installments::PAGE)['id'];
}

/** An installment invoice of $amount, as the form saves it: the invoice, its downpayment and its schedule */
function v80_invoice(int $cust, string $date, string $amount, array $plan): int
{
    return DB::tx(function () use ($cust, $date, $amount, $plan) {
        $id = Txn::save('invoice', ['txn_date' => $date, 'customer_id' => $cust, 'site_id' => pt_site(), 'account_id' => Accts::get('ar'),
            'due_date' => $date, 'txn_no' => Seq::next(Installments::SEQ)],
            parse_item_lines([['item_id' => v80_item(), 'qty' => 1, 'rate' => $amount]], 'sales', ['customer_id' => $cust]));
        Installments::savePlan($id, $plan + ['pay_mode' => 'monthly', 'penalty_rate' => '0', 'penalty_grace_days' => 0, 'down_how' => 'none'], Installments::PAGE);
        return $id;
    });
}

/** A customer payment received through Receive Payments, applied to an invoice (or not applied: $target null) */
function v80_payment(int $cust, string $date, string $amount, ?int $target): int
{
    return Txn::save('payment', ['txn_date' => $date, 'customer_id' => $cust, 'account_id' => Accts::get('undeposited_funds'), 'account2_id' => Accts::get('ar'),
        'total' => $amount, 'discount_amount' => 0, 'withholding_amount' => 0, 'payment_method_id' => pt_pm('Cash')], [], null,
        ['keep_totals' => true, 'applications' => $target ? [['target_txn_id' => $target, 'amount' => $amount]] : []]);
}

test('Version 80: the amortization schedule: equal amortizations (the last takes the centavos), monthly or semi-monthly, no interest; and what it refuses', function () {
    check(Installments::ready(), 'the update 2027_07_11 is in');
    // 120,000 less 20,000 = 100,000 over 12 months
    $s = Installments::build('120000', '20000', 12, 'monthly', '2027-01-31', '2026-12-31');
    eq($s['count'], 12, '12 monthly amortizations');
    eqm($s['net'], '100000', 'net amount for installment');
    eqm($s['each'], '8333.33', 'monthly payment due');
    eq(count($s['rows']), 13, 'the downpayment (no. 0) and 12 amortizations');
    eq($s['rows'][0]['seq_no'], 0, 'no. 0 is the downpayment');
    eq($s['rows'][0]['due_date'], '2026-12-31', 'the downpayment is due on the invoice date');
    eqm($s['rows'][12]['amount'], '8333.37', 'the last amortization takes the centavos left');
    eqm(array_sum(array_map(fn($r) => (float)$r['amount'], array_slice($s['rows'], 1))), '100000', 'the amortizations add up to the net amount');
    eq($s['rows'][1]['due_date'], '2027-01-31', 'the first on the first due date');
    eq($s['rows'][2]['due_date'], '2027-02-28', 'the next month (a short month keeps its last day)');
    eq($s['rows'][3]['due_date'], '2027-03-31', 'and back to the 31st');
    eq($s['last_due'], '2027-12-31', 'the last one twelve months on');
    // semi-monthly: twice a month, every 15 days, as the loans
    $sm = Installments::build('36000', '0', 6, 'semi_monthly', '2027-01-15', '2027-01-01');
    eq($sm['count'], 12, '6 months semi-monthly = 12 amortizations');
    eqm($sm['each'], '3000', 'semi-monthly payment due');
    eq(count($sm['rows']), 12, 'no downpayment row without a downpayment');
    eq($sm['rows'][1]['due_date'], '2027-01-30', '15 days after the first');
    eq(Installments::firstDue('2027-01-01', 'semi_monthly'), '2027-01-16', 'the first due date proposed: one period after the invoice date');
    eq(Installments::firstDue('2027-01-31', 'monthly'), '2027-02-28', 'monthly: a month after');
    refuses(fn() => Installments::build('1000', '1000', 3, 'monthly', '2027-02-01', '2027-01-01'), 'must be less than the amount', 'a downpayment of the whole amount');
    refuses(fn() => Installments::build('1000', '0', 3, 'weekly', '2027-02-01', '2027-01-01'), 'Monthly or Semi-Monthly', 'another mode of payment');
    refuses(fn() => Installments::build('1000', '0', 3, 'monthly', '2026-12-01', '2027-01-01'), 'cannot be before the invoice date', 'a first due date before the invoice');
    refuses(fn() => Installments::build('0.05', '0', 12, 'monthly', '2027-02-01', '2027-01-01'), 'too small for 12', 'less than a centavo an amortization');
    refuses(fn() => Installments::build('1000', '0', 0, 'monthly', '2027-02-01', '2027-01-01'), 'number of months', 'no terms');
    $tiny = Installments::build('0.10', '0', 3, 'monthly', '2027-02-01', '2027-01-01');
    eqm($tiny['rows'][2]['amount'], '0.04', 'a few centavos: the last takes what is left, never less than a centavo');
});

test('Version 80: an installment invoice with its downpayment received now: the payment (Receive Payments) applied, the schedule, the dues, the books', function () {
    $cust = v80_customer('V80 Buyer One');
    $t12 = v80_term(12);
    eq(Installments::termMonths($t12), 12, 'an installment term of 12 months');
    check(!isset(Lookup::terms()[$t12]), 'installment terms are not offered on the ordinary invoices and bills');
    check(isset(Installments::terms()[$t12]), 'they are offered on the installment invoices');
    $before = Seq::peek(Installments::SEQ);
    check(str_starts_with($before, 'INS-'), 'their own numbers: ' . $before);
    $arBefore = Balances::customerBalance($cust);
    $id = v80_invoice($cust, '2026-11-30', '120000', ['terms_id' => $t12, 'first_due' => '2026-12-30',
        'down_how' => 'receive', 'down_amount' => '20000', 'down_method_id' => pt_pm('Cash'), 'down_account_id' => Accts::get('undeposited_funds'), 'down_ref_no' => 'OR-777']);
    $t = Txn::load($id);
    eq($t['txn_no'], $before, 'numbered in its own series');
    check(Installments::isPlan($id), 'it is an installment invoice');
    $plan = Installments::plan($id);
    eqm($plan['downpayment'], '20000', 'the downpayment');
    eq((int)$plan['installments'], 12, 'twelve amortizations');
    eqm($plan['installment_amount'], '8333.33', 'of 8,333.33');
    $pay = Txn::load((int)$plan['downpayment_txn_id']);
    eq($pay['txn_type'], 'payment', 'the downpayment is a customer payment');
    eq($pay['ref_no'], 'OR-777', 'with its reference');
    eq($pay['txn_date'], '2026-11-30', 'on the invoice date');
    eqm(Balances::applied($id), '20000', 'applied to the invoice');
    eqm(Balances::creditRemaining($pay), '0', 'all of it');
    eq($t['due_date'], '2027-11-30', 'the invoice is due in full on its last amortization');
    eq((int)$t['terms_id'], $t12, 'on the installment terms');
    eqm(Balances::customerBalance($cust) - $arBefore, '100000', 'the customer owes the net amount');
    // as of the first due date: the first amortization is due; a day later it is overdue
    $st = Installments::status($t, '2026-12-30');
    eqm($st['paid'], '20000', 'paid so far: the downpayment');
    eqm($st['balance'], '100000', 'balance');
    eqm($st['due_now'], '8333.33', 'due on 12/30: the first amortization');
    eq($st['rows'][0]['status'], 'paid', 'the downpayment row is paid');
    eq($st['rows'][1]['status'], 'due', 'the first is due today');
    $st2 = Installments::status($t, '2027-02-15');
    eq($st2['overdue_count'], 2, 'on 2/15/2027 two amortizations are overdue');
    eqm($st2['due_now'], '16666.66', 'and due now');
    eq($st2['next']['due_date'], '2027-02-28', 'the next one');
    check(str_contains(Installments::duesText($st2), 'Due now: ') && str_contains(Installments::duesText($st2), '(2 overdue)'), 'the dues in words: ' . Installments::duesText($st2));
    eqm(Installments::collectNow($st2), '16666.66', 'what to collect now');
    // a payment of 10,000: the first amortization in full, the second in part (oldest first)
    v80_payment($cust, '2027-01-05', '10000', $id);
    Installments::reset();
    $st3 = Installments::status(Txn::load($id), '2027-02-15');
    eq($st3['rows'][1]['status'], 'paid', 'no. 1 paid');
    eqm($st3['rows'][2]['paid'], '1666.67', 'no. 2 paid in part');
    eqm($st3['due_now'], '6666.66', 'still due on 2/15: the rest of no. 2');
    eqm($st3['balance'], '90000', 'balance');
    eq($st3['paid_count'], 1, 'one amortization paid');
    // the dues of the customer (Receive Payments, POS)
    $dues = Installments::duesOf($cust, true, '2027-02-15');
    check(isset($dues[$id]) && abs($dues[$id]['due_now'] - 6666.66) < 0.005, 'the customer\'s dues list the invoice');
    // the ledger: the invoice and the downpayment balance
    eqm((string)DB::value('SELECT COALESCE(SUM(debit) - SUM(credit), 0) FROM journal_lines WHERE txn_id = :t', ['t' => $id]), '0', 'the invoice\'s entry balances');
    eqm((string)DB::value('SELECT COALESCE(SUM(debit), 0) FROM journal_lines WHERE txn_id = :t AND account_id IN (' . implode(',', Accts::arIds()) . ')', ['t' => $id]), '120000', 'A/R debited with the whole amount');
    // the link of the invoice goes to its own page
    check(str_contains(Txn::url($t), 'p=cust.installments'), 'its link opens Create Installment Invoices');
    check(str_contains((string)Report::txnLink(['txn_type' => 'invoice', 'id' => $id]), 'p=cust.installments'), 'and so do the reports');
    check(!str_contains(Txn::url(['txn_type' => 'invoice', 'id' => 999999999]), 'cust.installments'), 'an ordinary invoice stays on Create Invoices');
});

test('Version 80: the downpayment from a payment already received; an edit keeps it and makes the schedule again; a void', function () {
    $cust = v80_customer('V80 Buyer Two');
    $t6 = v80_term(6);
    $early = v80_payment($cust, '2027-01-02', '5000', null);
    eqm(Balances::creditRemaining(Txn::load($early)), '5000', 'a payment received and not applied');
    $credits = Installments::creditsFor($cust);
    check(isset($credits[$early]) && abs($credits[$early]['left'] - 5000) < 0.005, 'it is offered as the downpayment');
    refuses(fn() => v80_invoice($cust, '2027-01-10', '30000', ['terms_id' => $t6, 'first_due' => '2027-02-10', 'down_how' => 'apply', 'down_amount' => '6000', 'down_payment_id' => $early]),
        'Only ', 'more than is left of the payment is refused');
    $id = v80_invoice($cust, '2027-01-10', '30000', ['terms_id' => $t6, 'first_due' => '2027-02-10', 'down_how' => 'apply', 'down_amount' => '3000', 'down_payment_id' => $early]);
    eqm(Balances::creditRemaining(Txn::load($early)), '2000', 'the payment keeps what was not applied');
    $plan = Installments::plan($id);
    eq((int)$plan['downpayment_txn_id'], $early, 'the downpayment came from it');
    eqm($plan['installment_amount'], '4500', '27,000 over 6 months');
    // refused: a downpayment of someone else's payment
    $other = v80_customer('V80 Somebody Else');
    $theirs = v80_payment($other, '2027-01-02', '1000', null);
    refuses(fn() => v80_invoice($cust, '2027-01-10', '1200', ['terms_id' => $t6, 'first_due' => '2027-02-10', 'down_how' => 'apply', 'down_amount' => '500', 'down_payment_id' => $theirs]),
        'Choose a payment of this customer', 'another customer\'s payment is refused');
    // the edit: 12 months semi-monthly; the downpayment stays as it was recorded
    $t12 = v80_term(12);
    Installments::savePlan($id, ['terms_id' => $t12, 'pay_mode' => 'semi_monthly', 'first_due' => '2027-01-25', 'penalty_rate' => '2', 'penalty_grace_days' => 5,
        'down_how' => 'receive', 'down_amount' => '9999'], Installments::PAGE);
    $plan2 = Installments::plan($id);
    eqm($plan2['downpayment'], '3000', 'the downpayment is not changed by the form once recorded');
    eq((int)$plan2['installments'], 24, '24 semi-monthly amortizations now');
    eqm($plan2['installment_amount'], '1125', 'of 1,125.00');
    eq((int)DB::value('SELECT COUNT(*) FROM installment_schedule WHERE txn_id = :t', ['t' => $id]), 25, 'the schedule made again (downpayment + 24)');
    eq((int)DB::value("SELECT COUNT(*) FROM transactions WHERE txn_type = 'payment' AND memo LIKE :m", ['m' => 'Downpayment on%' . Txn::load($id)['txn_no'] . '%']), 0, 'no second downpayment payment');
    // refusals of the plan
    refuses(fn() => Installments::savePlan($id, ['terms_id' => $t12, 'pay_mode' => 'monthly', 'first_due' => '2027-01-25', 'penalty_rate' => '101'], Installments::PAGE), '0 to 100', 'a penalty above 100 %');
    refuses(fn() => Installments::savePlan($id, ['terms_id' => (int)DB::value('SELECT id FROM terms WHERE installment_months = 0 ORDER BY id LIMIT 1'), 'pay_mode' => 'monthly', 'first_due' => '2027-01-25'], Installments::PAGE),
        'terms of the installment', 'an ordinary term (days) is not an installment term');
    // void: as any invoice, it is voided once the payments applied to it are taken off (in Receive Payments)
    refuses(fn() => Txn::void($id, 'Sold in error'), 'Payments or credits have been applied', 'not voided while its downpayment is applied');
    DB::run('DELETE FROM payment_applications WHERE target_txn_id = :t', ['t' => $id]);
    Balances::refreshApplications($early, [$id]);
    Txn::void($id, 'Sold in error');
    Installments::reset();
    $st = Installments::status(Txn::load($id), '2027-06-30');
    eqm($st['due_now'], '0', 'a void installment invoice has nothing due');
    eq($st['rows'][1]['status'], 'void', 'its amortizations are void');
    check(!isset(Installments::duesOf($cust)[$id]), 'and it is not among the dues');
});

test('Version 80: the A/R aging follows the schedule; Assess Finance Charges charges the penalty of the invoice on overdue amortizations', function () {
    $cust = v80_customer('V80 Buyer Three');
    $t6 = v80_term(6);
    $id = v80_invoice($cust, '2027-03-01', '60000', ['terms_id' => $t6, 'first_due' => '2027-04-01', 'penalty_rate' => '3', 'penalty_grace_days' => 5]);
    $rows = array_values(array_filter(Aging::receivables('2027-05-20', $cust, false), fn($r) => (int)$r['id'] === $id));
    eq(count($rows), 6, 'one piece for each amortization not paid');
    eqm(array_sum(array_column($rows, 'open')), '60000', 'adding up to the open balance');
    eq($rows[0]['bucket'], 'd31_60', 'no. 1 (due 4/1) is 31-60 days past due on 5/20');
    eq($rows[0]['days'], 49, '49 days');
    eq($rows[1]['bucket'], 'd1_30', 'no. 2 (due 5/1) is 1-30 days past due');
    eq($rows[2]['bucket'], 'current', 'no. 3 (due 6/1) is current');
    check(str_contains($rows[0]['txn_no'], '(1 of 6)'), 'the piece says which amortization: ' . $rows[0]['txn_no']);
    eq($rows[0]['installment_seq'], 1, 'and carries its number');
    // the summary report adds the pieces by bucket
    $sum = Aging::summarize($rows, 'customer_id', 'customer');
    eqm($sum[0]['d31_60'], '10000', 'aging summary 31-60');
    eqm($sum[0]['d1_30'], '10000', 'aging summary 1-30');
    eqm($sum[0]['current'], '40000', 'aging summary current');
    // the penalty: 3 % a month on 10,000 overdue since 4/1 (grace 5 days), as of 5/20: 49 days
    $plan = Installments::plan($id);
    $pen = Installments::penalty($plan, 10000.0, '2027-04-01', '2027-05-20', null);
    eq($pen['days'], 49, 'from the due date');
    eqm(r2($pen['charge']), '490', '10,000 x 3 % x 49/30');
    $inGrace = Installments::penalty($plan, 10000.0, '2027-05-17', '2027-05-20', null);
    eqm($inGrace['charge'], '0', 'within the grace days: no penalty');
    $none = Installments::penalty(['penalty_rate' => '0', 'penalty_grace_days' => 0], 10000.0, '2027-04-01', '2027-05-20', null);
    eqm($none['charge'], '0', 'an invoice with no penalty is charged nothing');
    // the finance charge page works it out the same way (its own function)
    require_once APP_ROOT . '/modules/txn/_common.php';
    $src = (string)file_get_contents(APP_ROOT . '/modules/customers/finance_charges.php');
    check(str_contains($src, "isset(\$d['installment_seq'])") && str_contains($src, 'Installments::penalty('), 'Assess Finance Charges uses the penalty of the installment invoice');
    // a payment on 5/20 of 10,000: no. 1 is paid, no. 2 stays overdue
    v80_payment($cust, '2027-05-20', '10000', $id);
    Installments::reset();
    $rows2 = array_values(array_filter(Aging::receivables('2027-05-20', $cust, false), fn($r) => (int)$r['id'] === $id));
    eq(count($rows2), 5, 'five amortizations left');
    eq($rows2[0]['installment_seq'], 2, 'the oldest left is no. 2');
});

test('Version 80: the Terms box: terms in days and installment terms in months added and changed from the form, with the rights of the page', function () {
    Access::reset();
    $n = TermsList::save(null, ['name' => 'Net 45', 'net_days' => 45, 'discount_pct' => '0', 'discount_days' => 0], 'days', 'cust.invoices');
    check($n['id'] > 0 && $n['name'] === 'Net 45', 'a term in days added');
    Lookup::reset();
    check(isset(Lookup::terms()[$n['id']]), 'offered on the invoices');
    refuses(fn() => TermsList::save(null, ['name' => 'net 45', 'net_days' => 45], 'days', 'cust.invoices'), 'already on the list', 'a name already on the list (any case)');
    refuses(fn() => TermsList::save(null, ['name' => 'Odd', 'net_days' => 10, 'discount_pct' => '2', 'discount_days' => 20], 'days', 'cust.invoices'), 'within 0 to 10 days', 'a discount period longer than the net days');
    refuses(fn() => TermsList::save(null, ['name' => 'Odd', 'net_days' => 10, 'discount_pct' => '2', 'discount_days' => 0], 'days', 'cust.invoices'), 'within how many days', 'a discount without its days');
    $auto = TermsList::save(null, ['name' => '', 'net_days' => 20, 'discount_pct' => '1.5', 'discount_days' => 7], 'days', 'cust.invoices');
    eq($auto['name'], '1.5% 7 Net 20', 'a name made from the figures when none is typed');
    $m = TermsList::save(null, ['name' => '', 'months' => 18], 'months', Installments::PAGE);
    eq($m['name'], '18 Months', 'an installment term named from its months');
    eq(Installments::termMonths($m['id']), 18, 'of 18 months');
    $ed = TermsList::save($m['id'], ['name' => '18 Months (Promo)', 'months' => 18], 'months', Installments::PAGE);
    eq($ed['name'], '18 Months (Promo)', 'renamed');
    refuses(fn() => TermsList::save($m['id'], ['name' => 'X', 'net_days' => 5], 'days', 'cust.invoices'), 'installment term', 'an installment term is changed from its own box');
    refuses(fn() => TermsList::save(null, ['months' => 0], 'months', Installments::PAGE), 'number of months', 'no months');
    $rows = TermsList::rows('months');
    check((bool)array_filter($rows, fn($r) => $r['id'] === $m['id']), 'the window lists the installment terms');
    check(!array_filter(TermsList::rows('days'), fn($r) => $r['installment_months'] > 0), 'and the terms in days apart');
    // the rights: an A/R clerk may add on the invoices; a user without them is refused
    $cashier = (int)DB::value("SELECT u.id FROM users u JOIN user_roles ur ON ur.user_id = u.id JOIN roles r ON r.id = ur.role_id WHERE r.name = 'Cashier' LIMIT 1");
    if ($cashier) {
        Auth::actAs($cashier);
        Access::reset();
        refuses(fn() => TermsList::save(null, ['name' => 'Net 7', 'net_days' => 7], 'days', 'cust.invoices'), 'not allowed to add terms', 'a cashier (no invoice rights) cannot add a term');
        Auth::actAs($GLOBALS['adminId']);
        Access::reset();
    }
    check((int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE record_type = 'terms' AND page_key IN ('cust.invoices', 'cust.installments')") >= 4, 'the terms added and changed are in the audit trail');
});

test('Version 80: the update script: run twice, the page with the rights of Create Invoices, the terms and the numbers', function () {
    $sql = (string)file_get_contents(APP_ROOT . '/database/migrations/2027_07_11_installment_invoices.sql');
    check(!preg_match('/\b(JSON_|WITH\s+\w+\s+AS\s*\(|OVER\s*\(|ADD COLUMN IF NOT EXISTS)/i', $sql), 'no syntax newer than MySQL 5.5');
    $pdo = DB::pdo();
    // an upgrade: the page, the installment terms and the sequence not there yet
    DB::run("DELETE FROM role_page_access WHERE page_id IN (SELECT id FROM (SELECT id FROM pages WHERE page_key = 'cust.installments') x)");
    DB::run("DELETE FROM pages WHERE page_key = 'cust.installments'");
    DB::run("DELETE FROM sequences WHERE seq_key = 'installment_invoice'");
    $used = array_map('intval', DB::column('SELECT DISTINCT terms_id FROM installment_plans WHERE terms_id IS NOT NULL'));
    DB::run('DELETE FROM terms WHERE installment_months > 0' . ($used ? ' AND id NOT IN (' . implode(',', $used) . ')' : ''));
    DB::run('UPDATE terms SET installment_months = 0, is_active = 0 WHERE installment_months > 0');   // as if none
    run_sql_file($pdo, APP_ROOT . '/database/migrations/2027_07_11_installment_invoices.sql');
    run_sql_file($pdo, APP_ROOT . '/database/migrations/2027_07_11_installment_invoices.sql');
    Access::reset();
    Installments::reset();
    eq((int)DB::value("SELECT COUNT(*) FROM pages WHERE page_key = 'cust.installments'"), 1, 'the page, once');
    eq((int)DB::value("SELECT sort_order FROM pages WHERE page_key = 'cust.installments'"), (int)DB::value("SELECT sort_order FROM pages WHERE page_key = 'cust.invoices'") + 1, 'right after Create Invoices');
    $diff = (int)DB::value("SELECT COUNT(*) FROM role_page_access a JOIN pages pa ON pa.id = a.page_id AND pa.page_key = 'cust.invoices'
                             LEFT JOIN role_page_access b ON b.role_id = a.role_id AND b.page_id = (SELECT id FROM pages WHERE page_key = 'cust.installments')
                            WHERE b.role_id IS NULL OR a.allowed <> b.allowed OR a.can_create <> b.can_create OR a.can_edit <> b.can_edit OR a.can_delete <> b.can_delete OR a.can_print <> b.can_print");
    eq($diff, 0, 'every role has on it the rights it has on Create Invoices');
    eq((string)DB::value("SELECT prefix FROM sequences WHERE seq_key = 'installment_invoice'"), 'INS-', 'their numbers: INS-');
    eq(array_map('intval', DB::column('SELECT installment_months FROM terms WHERE installment_months > 0 AND is_active = 1 ORDER BY installment_months')), [3, 6, 12, 24], 'the usual installment terms given');
    eq((int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE page_key = 'cust.installments' AND reason LIKE 'Migration 2027_07_11%'") >= 1, true, 'in the audit trail');
    Schema::flush();
    eq(Schema::pending(), [], 'no database update pending');
});
