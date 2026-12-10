<?php
declare(strict_types=1);

/**
 * Version 66: the request of ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v28.xlsx (Sheet3, Collections (Cashier)):
 * Installment Billing, One-Time Billing and Fixed Share Capital Billing for the member under collection, to bill at
 * once what was not billed yet; the member filled in, the collection form updated with the new bill.
 * Here: the rights that show the three billings, what each window lists (the bill codes, the member's share capital
 * accounts and the fixed billing an account is already on), the JSON answers of the three save endpoints and the
 * cashier page's wiring. The saves themselves, the receivables listed with their bill and the collection of the new
 * bills are run over HTTP (tests/water/e2e_http.php, section v66) and in the browser (docs/TEST_EVIDENCE.md).
 * Sheet2 repeats the v27 requests (Loan Products), done in version 65 (tests/coop/cases_v65.php).
 */

require_once APP_ROOT . '/water/common/collectionBillingHelpers.php';
require_once APP_ROOT . '/water/common/businessRequestGuard.php';

/** A user page override of a water page (allowed, Create right) */
function v66Override(int $userId, string $page, bool $allowed, bool $create): void
{
    $pid = (int)DB::value('SELECT id FROM pages WHERE page_key = :k', ['k' => 'water.' . $page]);
    DB::run('DELETE FROM user_page_overrides WHERE user_id = :u AND page_id = :p', ['u' => $userId, 'p' => $pid]);
    DB::insert('user_page_overrides', ['user_id' => $userId, 'page_id' => $pid, 'allowed' => $allowed ? 1 : 0, 'can_create' => $create ? 1 : 0,
        'can_edit' => 0, 'can_delete' => 0, 'can_print' => 0, 'can_approve' => 0]);
}

test('Version 66: the cashier bills the member under collection by the Create right of each billing page', function () {
    global $ids;
    Auth::actAs($GLOBALS['adminId']);
    Access::reset();
    // (version 78 added Reading Entry: tested in cases_v78.php)
    eq(collection_billing_rights(DB::pdo()), ['installment' => true, 'onetime' => true, 'sharecap' => ShareCapitalBilling::ready(), 'reading' => true], 'the administrator: the three billings (and Reading Entry, version 78)');
    eq(array_keys(collection_billing_kinds()), ['installment', 'onetime', 'sharecap', 'reading'], 'in the order of the workbook: Installment, One-Time, Fixed Share Capital (then Reading Entry, version 78)');
    $u = (int)$ids['user.teller1'];
    v66Override($u, 'water_bills_collection', true, true);
    v66Override($u, 'installment_bill', false, false);
    v66Override($u, 'one_time_billing', true, false);
    v66Override($u, 'share_capital_billing', true, true);
    Access::reset();
    Auth::actAs($u);
    eq(array_intersect_key(collection_billing_rights(DB::pdo()), ['installment' => 1, 'onetime' => 1, 'sharecap' => 1]), ['installment' => false, 'onetime' => false, 'sharecap' => ShareCapitalBilling::ready()],
        'a cashier: no Installment Billing (page closed), no One-Time Billing (opened without the Create right), Fixed Share Capital Billing (Create)');
    v66Override($u, 'one_time_billing', true, true);
    Access::reset();
    check(collection_billing_rights(DB::pdo())['onetime'], 'given the Create right of One-Time Billing, the cashier may bill one-time charges');
    DB::run("DELETE o FROM user_page_overrides o JOIN pages p ON p.id = o.page_id WHERE o.user_id = :u AND p.page_key IN
             ('water.water_bills_collection', 'water.installment_bill', 'water.one_time_billing', 'water.share_capital_billing')", ['u' => $u]);
    Access::reset();
    Auth::actAs($GLOBALS['adminId']);
    check(WaterPages::processPage('getCollectionBillingOptions') === 'water_bills_collection', 'the window\'s options belong to Collections (Cashier)');
});

test('Version 66: the billing window lists the bill codes (not the water bill\'s) and the account under collection', function () {
    Auth::actAs($GLOBALS['adminId']);
    $pdo = DB::pdo();
    $wt = $GLOBALS['wt'];
    $now = date('Y-m-d H:i:s');
    $svc = (int)DB::insert('bill_codes', ['code' => 'V66 PERMIT FEE', 'description' => 'Excavation permit (v66)', 'type' => 'Service', 'ar_account' => $wt['ar'], 'income_account' => $wt['sales'],
        'cost_price' => 0, 'sales_price' => '275.5', 'allow_member_discount' => 0, 'created_at' => $now, 'updated_at' => $now]);
    $mat = (int)DB::insert('bill_codes', ['code' => 'V66 VALVE', 'description' => 'Gate valve, no item yet (v66)', 'type' => 'Inventory', 'ar_account' => $wt['ar'], 'income_account' => $wt['sales'],
        'cost_price' => 0, 'sales_price' => 90, 'allow_member_discount' => 0, 'created_at' => $now, 'updated_at' => $now]);
    $codes = array_column(collection_billing_codes($pdo), null, 'id');
    check(!isset($codes[(int)$wt['code']]), 'the bill code of the water bill is left out (as on Installment and One-Time Billing)');
    eq([$codes[$svc]['code'], $codes[$svc]['price'], $codes[$svc]['inventory'], $codes[$svc]['linked'], $codes[$svc]['stock']], ['V66 PERMIT FEE', '275.50', false, true, null],
        'a service: its sales price, billed by the amount typed');
    eq([$codes[$mat]['inventory'], $codes[$mat]['linked'], $codes[$mat]['stock']], [true, false, 0.0], 'a material not linked to an item: listed, not billable until it is');
    $names = array_column(collection_billing_codes($pdo), 'code');
    $sorted = $names;
    sort($sorted, SORT_STRING);
    eq($names, $sorted, 'in the order of their codes');

    wt_account(66001, 'Villareal', 'Ines', null);
    eq(collection_billing_member($pdo, 66001), ['pkey' => 66001, 'account_number' => 'W66001', 'full_name' => 'Villareal, Ines'], 'the account under collection, its name and number');
    DB::run("UPDATE water_accounts SET status = 'I' WHERE pkey = 66001");
    eq(collection_billing_member($pdo, 66001), null, 'an inactive account is not billed');
    eq(collection_billing_member($pdo, 0), null, 'nor no account');
    DB::run("UPDATE water_accounts SET status = 'A' WHERE pkey = 66001");
    eq(collection_billing_discounts($pdo, 66001), [], 'no discount privilege: no note');
});

test('Version 66: Fixed Share Capital Billing in the window: the member of the account, its open share capital accounts, the billing an account is already on', function () {
    Auth::actAs($GLOBALS['adminId']);
    if (!ShareCapitalBilling::ready()) {
        check(true, 'Fixed Share Capital Billing is not installed in this database');
        return;
    }
    $who = v42Member('Lacson', 'Teodoro', 66002);
    $sc = collection_billing_share_capital(66002);
    $m = $sc['members'][0] ?? [];
    eq([count($sc['members']), (int)($m['id'] ?? 0), $m['status'] ?? ''], [1, $who['member'], 'active'], 'the cooperative member who is the same person as the account');
    $acct = array_values(array_filter($m['accounts'] ?? [], fn($a) => $a['id'] === $who['sc']))[0] ?? null;
    check($acct !== null && $acct['plan'] === null, 'its open share capital account, not on fixed billing yet');
    eq(array_keys($sc['frequencies']), array_keys(ShareCapitalBilling::FREQUENCIES), 'the frequencies of the billing page');
    eq($sc['max_amount'], ShareCapitalBilling::MAX_AMOUNT, 'the largest amount of a posting');
    $plan = ShareCapitalBilling::save(['member_id' => $who['member'], 'sav_account_id' => $who['sc'], 'frequency' => 'quarterly', 'start_date' => today(),
        'posting_day' => (int)date('j'), 'amount' => '250'], null, 'water.share_capital_billing');
    $acct = array_values(array_filter(collection_billing_share_capital(66002)['members'][0]['accounts'], fn($a) => $a['id'] === $who['sc']))[0];
    eq([$acct['plan']['id'], $acct['plan']['amount'], $acct['plan']['frequency'], $acct['plan']['status'], $acct['plan']['next']],
        [$plan, '250.00', 'Quarterly', 'Active', ShareCapitalBilling::nextDate(today(), 'quarterly', (int)date('j'))],
        'saved: the account shows its billing (amount, frequency, status, next posting) and is no longer offered');
    eq((int)DB::value("SELECT COUNT(*) FROM share_capital_bills WHERE plan_id = :p AND bill_date = :d AND status = 'unpaid'", ['p' => $plan, 'd' => today()]), 1,
        'the bill of today posted at once: the cashier lists it');
    wt_account(66003, 'Sison', 'Rafael', null);
    eq(collection_billing_share_capital(66003)['members'], [], 'an account that is no member of the cooperative: no member to bill');
});

test('Version 66: the three save endpoints answer the cashier\'s window in JSON, the billing pages as before', function () {
    $src = fn(string $f) => (string)file_get_contents(APP_ROOT . '/' . $f);
    check(function_exists('business_json_reply'), 'the JSON answer of a business endpoint');
    foreach (['water/process/addInstallmentBill.php' => "'installment_id' => \$installmentId", 'water/process/addOneTimeBill.php' => "'bill_ids' => \$billIds",
              'water/process/saveShareCapitalBilling.php' => "'plan_id' => \$id"] as $f => $id) {
        $s = $src($f);
        check(str_contains($s, 'business_request_wants_json()') && str_contains($s, 'business_json_reply(') && str_contains($s, $id), $f . ': a fetch call is answered in JSON with the new bill');
    }
    check(str_contains($src('water/process/addInstallmentBill.php'), "header('Location: ../views/installment_bill.php')")
        && str_contains($src('water/process/addOneTimeBill.php'), "header('Location: ../views/one_time_billing.php')"), '...a form post of the billing page still goes back to it');
    check(str_contains($src('water/process/saveShareCapitalBilling.php'), "operationToken('share_capital_billing')"), '...the share capital save gives the form token of the next save');
    $page = $src('water/views/water_bills_collection.php');
    foreach (['data-qb="installment"', 'data-qb="onetime"', 'data-qb="sharecap"', 'id="qbModal"', 'collection-billing.js', 'loadReceivables({keep: true', "tick: kind === 'installment' ? 'first' : 'all'"] as $needle) {
        check(str_contains($page, $needle), 'Collections (Cashier): ' . $needle);
    }
    check(str_contains($page, 'getAllReceivables.php') && str_contains($src('water/process/getAllReceivables.php'), "'group_id'=>(int)\$row['group_id']")
        && str_contains($src('water/process/getAllReceivables.php'), "'group_id' => (int)\$b['plan_id']"), 'each receivable names its bill, contract or billing (the new one is found)');
    $js = $src('water/common/collection-billing.js');
    foreach (['../process/addInstallmentBill.php', '../process/addOneTimeBill.php', '../process/saveShareCapitalBilling.php', '../process/getCollectionBillingOptions.php', "'X-Requested-With': 'XMLHttpRequest'"] as $needle) {
        check(str_contains($js, $needle), 'the window: ' . $needle);
    }
});
