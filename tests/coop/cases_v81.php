<?php
declare(strict_types=1);

/**
 * Version 81 (workbook v38): editing an installment invoice.
 *   - The Tax chosen on an item group line goes to every item of the group (and its price variance), so a group
 *     changed to ZR (0%) saves no tax, and the amortizations follow the new amount.
 *   - Once the payment of the downpayment is deleted, voided or no longer applied to the invoice, the downpayment is
 *     edited on the invoice again (none, received now, from a payment already received, or not received yet).
 */

require_once APP_ROOT . '/modules/customers/_installments.php';

function v81_tax(string $code): int
{
    return (int)DB::value('SELECT id FROM tax_codes WHERE code = :c', ['c' => $code]);
}

/** The sample item group GRP-WFH (laptop, mouse, backpack), its items taxed VAT12, with stock to sell */
function v81_group(): int
{
    static $grp = null;
    if ($grp) {
        return $grp;
    }
    $grp = (int)DB::value("SELECT id FROM items WHERE code = 'GRP-WFH'");
    check($grp > 0, 'the sample item group GRP-WFH');
    $members = ItemGroups::members($grp);
    foreach ($members as $m) {
        DB::update('items', ['tax_code_id' => v81_tax('VAT12')], 'id = :i', ['i' => (int)$m['id']]);
    }
    DB::update('items', ['tax_code_id' => null], 'id = :i', ['i' => $grp]);
    $vendor = (int)DB::value('SELECT id FROM vendors ORDER BY id LIMIT 1');
    pt_bill($vendor, '2027-08-01', array_map(fn($m) => ['item_id' => (int)$m['id'], 'qty' => 20, 'rate' => (float)$m['cost']], $members));
    return $grp;
}

/** The invoice lines of one group line, as the form posts it ($tax: a tax code id, '' for none, null for no Tax box) */
function v81_group_rows(int $grp, string $price, $tax, string $lineIds = ''): array
{
    $r = ['item_id' => $grp, 'qty' => 1, 'rate' => $price, 'group_line_ids' => $lineIds];
    if ($tax !== null) {
        $r['tax_code_id'] = (string)$tax;
    }
    return [$r];
}

/** The group shown as one line, as the edit form shows it: what it posts back to keep its saved lines */
function v81_line_ids(int $txnId): string
{
    $g = array_values(array_filter(ItemGroups::collapse(Txn::lines($txnId)), fn($l) => !empty($l['_group'])));
    return (string)($g[0]['group_line_ids'] ?? '');
}

/** Saves an installment invoice as the form does: the invoice, then its plan, all or nothing */
function v81_save(?int $id, int $cust, string $date, array $rows, array $plan): int
{
    return DB::tx(function () use ($id, $cust, $date, $rows, $plan) {
        $h = ['txn_date' => $date, 'customer_id' => $cust, 'site_id' => pt_site(), 'account_id' => Accts::get('ar'), 'due_date' => $date];
        if (!$id) {
            $h['txn_no'] = Seq::next(Installments::SEQ);
        }
        $nid = Txn::save('invoice', $h, parse_item_lines($rows, 'sales', ['customer_id' => $cust]), $id, $id ? ['reason' => 'Version 81 test edit'] : []);
        Installments::savePlan($nid, $plan + ['pay_mode' => 'monthly', 'penalty_rate' => '2', 'penalty_grace_days' => 15], Installments::PAGE);
        Installments::reset();
        return $nid;
    });
}

test('Version 81: the Tax of an item group line goes to every item of the group: ZR saves no tax, VAT12 taxes the whole group; no Tax box keeps the group\'s own', function () {
    $grp = v81_group();
    $cust = v80_customer('V81 Group Buyer');
    $zr = v81_tax('ZR');
    $vat = v81_tax('VAT12');
    eq(ItemGroups::taxCode(['id' => $grp, 'tax_code_id' => null]), $vat, 'the form proposes VAT12 for the group (what its items have)');

    // the line taxed ZR (0%): no tax on any of its items
    $inv = pt_sale('invoice', $cust, '2027-08-02', v81_group_rows($grp, '41488', $zr));
    $lines = array_values(array_filter(Txn::lines($inv), fn($l) => !empty($l['group_ref'])));
    check(count($lines) >= 3, 'saved as the items of the group');
    eq(array_values(array_unique(array_map(fn($l) => (int)$l['tax_code_id'], $lines))), [$zr], 'every item of the group (and the variance) is ZR, as the group line');
    eqm(array_sum(array_column($lines, 'tax_amount')), '0', 'no tax on any of them');
    $t = Txn::load($inv);
    eqm($t['tax_total'], '0', 'no tax on the invoice');
    eqm($t['total'], '41488', 'the total is the group price');

    // VAT12 on the line: 12 % of the whole group
    $inv2 = pt_sale('invoice', $cust, '2027-08-02', v81_group_rows($grp, '41488', $vat));
    eqm(Txn::load($inv2)['tax_total'], '4978.56', '12 % of 41,488.00');
    eqm(Txn::load($inv2)['total'], '46466.56', 'total 46,466.56');

    // no Tax box (an import, a script): the tax the group's items have
    $inv3 = pt_sale('invoice', $cust, '2027-08-02', v81_group_rows($grp, '41488', null));
    eqm(Txn::load($inv3)['tax_total'], '4978.56', 'no Tax box: the group\'s own tax (VAT12)');
    // the Tax box left empty: no tax, as the form shows it
    $inv4 = pt_sale('invoice', $cust, '2027-08-02', v81_group_rows($grp, '41488', ''));
    eqm(Txn::load($inv4)['tax_total'], '0', 'the Tax box left empty: no tax');

    // an edit from VAT12 to ZR keeps the saved lines (their ids) and takes the tax off
    $ids = v81_line_ids($inv2);
    check($ids !== '', 'the group line carries the ids of its saved lines');
    $before = array_column(array_filter(Txn::lines($inv2), fn($l) => !empty($l['group_ref'])), 'id');
    Txn::save('invoice', ['txn_date' => '2027-08-02', 'customer_id' => $cust, 'site_id' => pt_site(), 'account_id' => Accts::get('ar'), 'due_date' => '2027-08-02'],
        parse_item_lines(v81_group_rows($grp, '41488', $zr, $ids), 'sales', ['customer_id' => $cust]), $inv2, ['reason' => 'Zero-rated']);
    $after = Txn::lines($inv2);
    eq(array_column(array_filter($after, fn($l) => !empty($l['group_ref'])), 'id'), $before, 'the same lines, edited');
    eqm(Txn::load($inv2)['tax_total'], '0', 'edited to ZR: no tax');
    eqm(Txn::load($inv2)['total'], '41488', 'and the total without it');
    eqm((string)DB::value('SELECT COALESCE(SUM(credit) - SUM(debit), 0) FROM journal_lines WHERE txn_id = :t AND account_id = :a',
        ['t' => $inv2, 'a' => (int)DB::value('SELECT sales_account_id FROM tax_codes WHERE id = :i', ['i' => $vat])]), '0', 'the output VAT taken off the books');
    assertLedgerBalanced('group tax edited');

    // the item group sales report keeps the tax of the group
    if (ItemGroups::track()) {
        eqm((string)DB::value('SELECT tax_amount FROM item_group_sales WHERE txn_id = :t', ['t' => $inv2]), '0', 'Sales by Item Group: no tax after the edit');
    }
});

test('Version 81: a group whose items carry different taxes opens item by item on the form, so each keeps its own; the buttons choose', function () {
    $mixed = [
        ['group_ref' => 1, 'group_item_id' => 5, 'group_role' => 'member', 'tax_code_id' => 1],
        ['group_ref' => 1, 'group_item_id' => 5, 'group_role' => 'member', 'tax_code_id' => 3],
        ['group_ref' => null, 'group_item_id' => null, 'tax_code_id' => 2],
    ];
    $same = [
        ['group_ref' => 1, 'group_item_id' => 5, 'group_role' => 'member', 'tax_code_id' => 1],
        ['group_ref' => 1, 'group_item_id' => 5, 'group_role' => 'variance', 'tax_code_id' => 1],
        ['group_ref' => 2, 'group_item_id' => 6, 'group_role' => 'member', 'tax_code_id' => 2],
    ];
    check(ItemGroups::mixedTax($mixed), 'two taxes in one group: mixed');
    check(!ItemGroups::mixedTax($same), 'one tax a group (two groups, two taxes): not mixed');
    $keep = $_GET['lines'] ?? null;
    unset($_GET['lines']);
    eq(ItemGroups::formMode($mixed), 'details', 'a mixed group opens item by item');
    eq(ItemGroups::formMode($same), 'groups', 'otherwise by item group');
    $_GET['lines'] = 'groups';
    eq(ItemGroups::formMode($mixed), 'groups', '"View by item group" chosen: by item group');
    $_GET['lines'] = 'details';
    eq(ItemGroups::formMode($same), 'details', '"View item details" chosen: item by item');
    if ($keep === null) {
        unset($_GET['lines']);
    } else {
        $_GET['lines'] = $keep;
    }
    check(str_contains(ItemGroups::viewSwitch('details'), 'lines=groups'), 'the group button asks for the groups by name');
    $src = (string)file_get_contents(APP_ROOT . '/modules/txn/page.php');
    check(str_contains($src, 'ItemGroups::formMode($lines)') && str_contains($src, 'group-tax-note'), 'the form uses it, with a note on such a group');
});

test('Version 81: the downpayment of an installment invoice is edited again once its payment is deleted; the tax edit makes the amortizations without the tax', function () {
    $grp = v81_group();
    $cust = v80_customer('V81 Installment Buyer');
    $t12 = v80_term(12);
    $vat = v81_tax('VAT12');
    $zr = v81_tax('ZR');
    // as on the workbook: 41,488.00 + VAT = 46,466.56, a downpayment of 5,488.00 received, 12 months
    $id = v81_save(null, $cust, '2027-08-13', v81_group_rows($grp, '41488', $vat), ['terms_id' => $t12, 'first_due' => '2027-09-13',
        'down_how' => 'receive', 'down_amount' => '5488', 'down_method_id' => pt_pm('Cash'), 'down_account_id' => Accts::get('undeposited_funds')]);
    $plan = Installments::plan($id);
    eqm(Txn::load($id)['total'], '46466.56', 'the invoice with VAT');
    eqm($plan['installment_amount'], '3414.88', '40,978.56 over 12: 3,414.88');
    $ds = Installments::downState($plan);
    check($ds['locked'] && !$ds['unpaid'], 'the downpayment is a payment applied to the invoice: fixed on the form');
    $payId = (int)$plan['downpayment_txn_id'];
    eq((int)$ds['txn']['id'], $payId, 'its payment');
    eqm($ds['applied'], '5488', 'applied to the invoice');
    $html = installment_form_card(Txn::load($id), Txn::load($id), $cust, Installments::PAGE);
    check(str_contains($html, 'paid by') && str_contains($html, 'name="down_how" value="keep"'), 'the form shows it fixed, with its payment');
    check(!str_contains($html, 'id="insDownHow"'), 'no choice of how while it is paid');
    // the form cannot change it while it is paid
    v81_save($id, $cust, '2027-08-13', v81_group_rows($grp, '41488', $vat, v81_line_ids($id)), ['terms_id' => $t12, 'first_due' => '2027-09-13', 'down_how' => 'receive', 'down_amount' => '9999']);
    eqm(Installments::plan($id)['downpayment'], '5488', 'kept while its payment is applied');

    // the payment of the downpayment deleted (Receive Payments): the downpayment is not paid
    Txn::delete($payId, 'Wrong amount');
    Installments::reset();
    $plan = Installments::plan($id);
    check($plan['downpayment_txn_id'] === null, 'the invoice lets go of the deleted payment');
    eqm($plan['downpayment'], '5488', 'the downpayment stays on the plan');
    $ds = Installments::downState($plan);
    check(!$ds['locked'] && $ds['unpaid'], 'not fixed any more: not paid');
    $st = Installments::status(Txn::load($id), '2027-08-13');
    eq($st['rows'][0]['status'], 'due', 'the downpayment row is due on the invoice date');
    eqm($st['due_now'], '5488', 'due now');
    $html = installment_form_card(Txn::load($id), Txn::load($id), $cust, Installments::PAGE);
    check(str_contains($html, 'id="insDownHow"') && str_contains($html, 'is not paid'), 'the form lets it be edited, saying it is not paid');
    check((bool)preg_match('/<option value="later"[^>]*selected/', $html), '"Not received yet" chosen, so saving changes nothing by itself');
    check((bool)preg_match('/name="down_amount" value="5488.00"/', $html), 'with its amount');
    check(!str_contains($html, ', .'), 'no stray ", ." where the payment was');
    $card = installment_card(Txn::load($id));
    check(str_contains($card, 'Not yet received'), 'the invoice shows the downpayment not received');

    // the workbook's edit: the tax changed to ZR (0%), the downpayment kept: 41,488.00 less 5,488.00 = 36,000.00 in 12 of 3,000.00
    v81_save($id, $cust, '2027-08-13', v81_group_rows($grp, '41488', $zr, v81_line_ids($id)), ['terms_id' => $t12, 'first_due' => '2027-09-13', 'down_how' => 'later', 'down_amount' => '5488']);
    $t = Txn::load($id);
    eqm($t['tax_total'], '0', 'no tax after the edit');
    eqm($t['total'], '41488', 'the invoice: 41,488.00');
    $plan = Installments::plan($id);
    eqm($plan['downpayment'], '5488', 'less the downpayment');
    check($plan['downpayment_txn_id'] === null, 'still not received');
    eqm($plan['installment_amount'], '3000', 'the amortizations without the tax: 3,000.00');
    eqm(array_sum(array_map('floatval', DB::column('SELECT amount FROM installment_schedule WHERE txn_id = :t AND seq_no > 0', ['t' => $id]))), '36000', 'they add up to 36,000.00');

    // "keep" (a form opened while it was paid): kept as it is, unpaid
    v81_save($id, $cust, '2027-08-13', v81_group_rows($grp, '41488', $zr, v81_line_ids($id)), ['terms_id' => $t12, 'first_due' => '2027-09-13', 'down_how' => 'keep']);
    eqm(Installments::plan($id)['downpayment'], '5488', '"keep" keeps the downpayment');
    // received now: a new payment, applied; fixed again
    v81_save($id, $cust, '2027-08-13', v81_group_rows($grp, '41488', $zr, v81_line_ids($id)), ['terms_id' => $t12, 'first_due' => '2027-09-13',
        'down_how' => 'receive', 'down_amount' => '6000', 'down_method_id' => pt_pm('Cash'), 'down_account_id' => Accts::get('undeposited_funds')]);
    $plan = Installments::plan($id);
    eqm($plan['downpayment'], '6000', 'a new downpayment of 6,000.00');
    $new = (int)$plan['downpayment_txn_id'];
    check($new > 0 && $new !== $payId, 'received as a new payment');
    eqm(Balances::applied($id), '6000', 'applied to the invoice');
    eqm($plan['installment_amount'], '2957.33', '35,488.00 over 12');
    check(Installments::downState($plan)['locked'], 'fixed again');

    // its payment voided: not paid; the reason says so
    Txn::void($new, 'Bounced');
    Installments::reset();
    $ds = Installments::downState(Installments::plan($id));
    check($ds['unpaid'] && str_contains($ds['why'], 'is void'), 'a void payment: ' . $ds['why']);
    // no downpayment: the amortizations pay all of it
    v81_save($id, $cust, '2027-08-13', v81_group_rows($grp, '41488', $zr, v81_line_ids($id)), ['terms_id' => $t12, 'first_due' => '2027-09-13', 'down_how' => 'none']);
    $plan = Installments::plan($id);
    eqm($plan['downpayment'], '0', 'no downpayment');
    eqm($plan['installment_amount'], '3457.33', '41,488.00 over 12');
    eq((int)DB::value('SELECT COUNT(*) FROM installment_schedule WHERE txn_id = :t AND seq_no = 0', ['t' => $id]), 0, 'no downpayment row on the schedule');
    eq(Installments::downState($plan), ['locked' => false, 'unpaid' => false, 'txn' => null, 'applied' => 0.0, 'why' => ''], 'nothing to say about it');

    // from a payment already received, then taken off the invoice in Receive Payments: not paid, the reason says so
    $early = v80_payment($cust, '2027-08-10', '4000', null);
    v81_save($id, $cust, '2027-08-13', v81_group_rows($grp, '41488', $zr, v81_line_ids($id)), ['terms_id' => $t12, 'first_due' => '2027-09-13',
        'down_how' => 'apply', 'down_amount' => '4000', 'down_payment_id' => $early]);
    check(Installments::downState(Installments::plan($id))['locked'], 'a payment already received, applied: fixed');
    DB::run('DELETE FROM payment_applications WHERE payment_txn_id = :p AND target_txn_id = :t', ['p' => $early, 't' => $id]);
    Balances::refreshApplications($early, [$id]);
    $ds = Installments::downState(Installments::plan($id));
    check($ds['unpaid'] && str_contains($ds['why'], 'no longer applied'), 'taken off the invoice: ' . $ds['why']);
    // "Not received yet" is offered only for a downpayment that is not paid
    $fresh = v80_customer('V81 New Buyer');
    refuses(fn() => v81_save(null, $fresh, '2027-08-13', [['item_id' => v80_item(), 'qty' => 1, 'rate' => '12000']], ['terms_id' => $t12, 'first_due' => '2027-09-13',
        'down_how' => 'later', 'down_amount' => '2000']), 'Choose how the downpayment was received', 'not on a new invoice');
    assertLedgerBalanced('installment edits');
    check((int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE record_type = 'installment_plan' AND record_id = :t AND action = 'edit'", ['t' => $id]) >= 5, 'each change of the plan in the audit trail');
});

test('Version 81: a legacy link to a payment deleted before version 81 reads as deleted', function () {
    $cust = v80_customer('V81 Legacy Buyer');
    $id = v80_invoice($cust, '2027-08-20', '24000', ['terms_id' => v80_term(6), 'first_due' => '2027-09-20']);
    DB::update('installment_plans', ['downpayment' => '4000', 'downpayment_txn_id' => 999999999], 'txn_id = :t', ['t' => $id]);
    $ds = Installments::downState(Installments::plan($id));
    check(!$ds['locked'] && $ds['unpaid'] && $ds['why'] === 'Its payment was deleted.', 'a link to a payment that is not there: ' . $ds['why']);
    $html = installment_form_card(Txn::load($id), Txn::load($id), $cust, Installments::PAGE);
    check(str_contains($html, 'Its payment was deleted.') && !str_contains($html, ', .'), 'the form says so, with no stray ", ."');
});
