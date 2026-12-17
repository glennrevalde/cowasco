<?php
declare(strict_types=1);

/**
 * End-to-end acceptance tests of the water module, driven over HTTP exactly as the browser drives it (login, CSRF,
 * the JSON and form endpoints of the water pages, the accounting pages), with the results checked in the database.
 *
 *   DB_NAME=<db> php tests/water/e2e_http.php --base=http://127.0.0.1:8091 [--out=tests/water/RESULTS_E2E.md]
 *
 * The web server must serve this folder with the same DB_NAME. The database must be a fresh install with the former
 * water database migrated into it (tests/water/run_e2e.sh does all of that). Section numbers follow section 7 of the
 * implementation prompt.
 */
if (PHP_SAPI !== 'cli') {
    exit('Run this from the command line.');
}
$opts = getopt('', ['base:', 'out:']);
$base = (string)($opts['base'] ?? 'http://127.0.0.1:8091');
require __DIR__ . '/../../app/bootstrap.php';
require __DIR__ . '/e2e_lib.php';
// the water helpers, to compute what a bill must come to independently of the pages (same functions the pages use)
require __DIR__ . '/../../water/database/config.php';
require_once __DIR__ . '/../../water/common/billingHelpers.php';
require_once __DIR__ . '/../../water/common/waterRateBillingHelpers.php';
$_SESSION = [];
Tenant::bootCli();
$adminId = (int)DB::value("SELECT id FROM users WHERE username = 'admin'");
Auth::actAs($adminId);
$started = microtime(true);
$today = date('Y-m-d');
$PASS1 = 'Admin@12345';
$PASS2 = 'Water#Test2026';

$q = fn(string $sql, array $p = []) => DB::value($sql, $p);
$row = fn(string $sql, array $p = []) => DB::row($sql, $p);
$money = fn($v) => round((float)$v, 2);
$tbDiff = fn() => $money(DB::value('SELECT COALESCE(SUM(debit - credit), 0) FROM journal_lines'));
$txnBalanced = fn(int $id) => abs((float)DB::value('SELECT COALESCE(SUM(debit - credit), 0) FROM journal_lines WHERE txn_id = :t', ['t' => $id])) < 0.005;
$openOf = fn(int $txnId) => Balances::open(Txn::load($txnId));

// ======================================================================================== 0. set-up
Checks::section('0. Set-up: one login, one session, mapping checks before posting');
$admin = new Browser($base, 'admin');
Checks::true('admin signs in on the one login page (and sets a new password)', $admin->login('admin', $PASS1, $PASS2) || $admin->login('admin', $PASS2), $admin->url);
$admin->get('water/views/dashboard.php');
Checks::eq('a water page opens in the same session (no second login)', 200, $admin->status);
Checks::true('the water page shows the unified menu (Water Billing, Chart of Accounts, Customers)', str_contains($admin->body, 'wsh-sidebar') && str_contains($admin->body, 'Chart of Accounts') && str_contains($admin->body, 'Water Billing'));
Checks::true('no PHP error on the water dashboard', !preg_match('/(Fatal error|Warning:|Notice:|Deprecated:)/', $admin->body));

// the cashier's cash account and the collection policy (what an administrator sets once before go-live)
$cash = (int)$q("SELECT id FROM accounts WHERE code = '11118'");               // Cash in Vault, from the migrated chart
DB::run('UPDATE users SET coop_cash_account_id = :c WHERE id = :u', ['c' => $cash, 'u' => $adminId]);
$penaltyIncome = (int)$q("SELECT id FROM accounts WHERE category = 'Income' AND is_active = 1 AND name LIKE '%Penalt%' ORDER BY code LIMIT 1") ?: (int)$q("SELECT id FROM accounts WHERE code = '40450'");
$compromiseIncome = (int)$q("SELECT id FROM accounts WHERE code = '40450'");
$admin->post('water/process/saveCollectionPolicyConfiguration.php', ['csrf_token' => $admin->csrf(), 'collection_penalty_account_id' => $penaltyIncome,
    'collection_compromise_account_id' => $compromiseIncome, 'manual_penalty_enabled' => 1, 'manual_compromise_enabled' => 1, 'session_inactivity_hours' => 24]);
$policyMsg = preg_match('/class="[^"]*(?:alert|flash)[^"]*"[^>]*>(.*?)</s', $admin->body, $mm) ? trim(strip_tags($mm[1])) : '';
Checks::eq('collection policy saved through its page (penalty income account)', $penaltyIncome, (int)$q("SELECT setting_value FROM water_billing_settings WHERE setting_key = 'collection_penalty_account_id'"));
if ((int)$q("SELECT setting_value FROM water_billing_settings WHERE setting_key = 'collection_penalty_account_id'") !== $penaltyIncome) {
    echo "     page said: " . substr(preg_replace('/\s+/', ' ', strip_tags($admin->body)), 0, 600) . "\n";
}
// the institution identity and the report signatories: the water program refuses to bill until they are saved
$admin->post('water/process/saveInstitutionConfiguration.php', ['csrf_token' => $admin->csrf(), 'officers' => ['manager' => 'Maria Santos', 'general_manager' => 'Jose Reyes']]);
Checks::eq('report signatories saved through Institution Configuration', 2, (int)$q("SELECT COUNT(*) FROM companyofficers WHERE COALESCE(isdeleted, 0) = 0 AND name IN ('Maria Santos', 'Jose Reyes')"));

// the accounts used: active, with a rate code whose tariff computes
$accts = [];
foreach (DB::column("SELECT pkey FROM water_accounts WHERE status = 'A' AND connection_status = 'active' AND rc_id IS NOT NULL ORDER BY pkey LIMIT 400") as $id) {
    try {
        $d = compute_water_billing_details(DB::pdo(), (int)$id, 23, true);
        if ((float)$d['amount_due'] > 0) {
            $accts[] = (int)$id;
        }
    } catch (Throwable $e) {
    }
    if (count($accts) >= 6) {
        break;
    }
}
Checks::eq('six active water-service accounts with a working tariff found', 6, count($accts));
[$A, $B, $C, $D, $E, $F] = $accts;
$period = $row("SELECT * FROM bill_periods WHERE status = 'open' ORDER BY period_id DESC LIMIT 1");
Checks::true('an open billing period that has ended exists (' . ($period['bp_code'] ?? '-') . ')', $period && $period['end_date'] < date('Y-m-d H:i:s'));
$pid = (int)$period['period_id'];
// every water transaction asks for its class (Chart of Accounts > Class List, the classes of the accounting books):
// an administrator sets the classes once before go-live
$classId = (int)$q('SELECT id FROM classes WHERE is_active = 1 ORDER BY id LIMIT 1')
    ?: (int)DB::insert('classes', ['name' => 'Water Utility', 'description' => 'Water service (e2e)', 'sort_order' => 10, 'created_by' => $adminId]);
Classes::reset();
$org = ['class_id' => $classId];

// ======================================================================================== 7.1 reading -> bill -> A/R -> payment -> OR -> GL -> statement -> reports
Checks::section('7.1 Meter reading, rate computation, bill, A/R, collection, official receipt, GL, party statement, reports');
$readings = [];
foreach ([$A => 23, $B => 8, $C => 41, $D => 15, $E => 30, $F => 12] as $acct => $cons) {
    $expected = compute_water_billing_details(DB::pdo(), $acct, $cons, true);
    $admin->postJson('water/process/saveIndividualReading.php', ['period_id' => $pid, 'member_id' => $acct, 'pres_reading' => $cons]);
    $ok = ($admin->json['success'] ?? false) === true;
    Checks::true("reading saved for account $acct ($cons m3)", $ok, $admin->json['message'] ?? $admin->json['error'] ?? substr($admin->body, 0, 200));
    if ($ok) {
        $readings[$acct] = ['id' => (int)$admin->json['reading_id'], 'cons' => $cons, 'due' => $money($admin->json['amount_due'])];
        Checks::eq("account $acct: amount computed by the page = the tariff (same formula as before)", $money($expected['amount_due']), $money($admin->json['amount_due']));
    }
}
$draftTxns = (int)$q('SELECT COUNT(*) FROM transactions');
Checks::eq('draft readings post nothing to the ledger', 0, (int)$q("SELECT COUNT(*) FROM water_postings WHERE source_type = 'water_bill'"));

$admin->postJson('water/process/postBilling.php', ['action' => 'post', 'period_id' => $pid, 'filter' => 'water', 'billing_date' => $today, 'term_days' => 15]);
Checks::true('Post Billing without a class is refused (the class is required)', ($admin->json['success'] ?? true) === false && stripos((string)($admin->json['error'] ?? $admin->json['message'] ?? ''), 'class') !== false, $admin->json['error'] ?? substr($admin->body, 0, 200));
Checks::eq('...and posts nothing', 0, (int)$q("SELECT COUNT(*) FROM water_postings WHERE source_type = 'water_bill'"));
$admin->postJson('water/process/postBilling.php', ['action' => 'post', 'period_id' => $pid, 'filter' => 'water', 'billing_date' => $today, 'term_days' => 15] + $org);
Checks::true('Post Billing posts the period', ($admin->json['success'] ?? false) === true, $admin->json['error'] ?? substr($admin->body, 0, 300));
Checks::eq('every ledger line of the water bills carries the class chosen on the posting', 0, (int)$q("SELECT COUNT(*) FROM water_postings w JOIN journal_lines l ON l.txn_id = w.txn_id WHERE w.source_type = 'water_bill' AND COALESCE(l.class_id, 0) <> :c", ['c' => $classId]));
Checks::eq('the posted bills keep their class', 0, (int)$q('SELECT COUNT(*) FROM bill_readings WHERE is_billed = 1 AND period_id = :p AND COALESCE(class_id, 0) <> :c', ['p' => $pid, 'c' => $classId]));
Checks::eq('bills posted', count($readings), (int)($admin->json['posted_count'] ?? 0));
$inv = [];
foreach ($readings as $acct => $r) {
    $w = WaterPosting::byEvent('WBILL-' . $r['id']);
    Checks::true("bill of account $acct has its accounting document (event WBILL-{$r['id']})", $w !== null && $w['status'] === 'posted');
    if (!$w) {
        continue;
    }
    $t = Txn::load((int)$w['txn_id']);
    $inv[$acct] = (int)$t['id'];
    $br = $row('SELECT * FROM bill_readings WHERE reading_id = :r', ['r' => $r['id']]);
    Checks::eq("account $acct: invoice total = water bill amount", $money($br['amount_due']), $money($t['total']));
    Checks::eq("account $acct: invoice number = the bill's own reference number", (string)$br['global_ref_number'], (string)$t['txn_no']);
    Checks::eq("account $acct: invoice is A/R of the account holder's customer record", (int)$q('SELECT customer_id FROM water_accounts WHERE pkey = :a', ['a' => $acct]), (int)$t['customer_id']);
    Checks::eq("account $acct: customer record belongs to the account's party", (int)$q('SELECT party_id FROM water_accounts WHERE pkey = :a', ['a' => $acct]), (int)$q('SELECT party_id FROM customers WHERE id = :c', ['c' => $t['customer_id']]));
    Checks::true("account $acct: invoice balanced (debits = credits)", $txnBalanced((int)$t['id']));
    Checks::eq("account $acct: invoice carries the Water Utility line of business", (int)WaterPosting::unitId(), (int)$t['business_unit_id']);
    Checks::eq("account $acct: A/R debit on the water A/R account", 'Accounts Receivable', (string)$q('SELECT a.account_type FROM journal_lines j JOIN accounts a ON a.id = j.account_id WHERE j.txn_id = :t AND j.debit > 0 LIMIT 1', ['t' => $t['id']]));
}
$admin->postJson('water/process/postBilling.php', ['action' => 'post', 'period_id' => $pid, 'filter' => 'water', 'billing_date' => $today, 'term_days' => 15] + $org);
Checks::true('posting the same period again is refused', ($admin->json['success'] ?? true) === false, $admin->json['error'] ?? '');
Checks::eq('...and creates no second invoice', count($readings), (int)$q("SELECT COUNT(*) FROM water_postings WHERE source_type = 'water_bill'"));

// partial payment of A, then the rest; official receipts
$dueA = $readings[$A]['due'];
$half = $money(floor($dueA * 50) / 100);
$key1 = 'e2e' . bin2hex(random_bytes(10));
$pay = ['member_id' => $A, 'items' => [['type' => 'water', 'id' => $readings[$A]['id'], 'payment_amount' => $half]], 'tendered' => $half, 'transaction_date' => $today, 'idempotency_key' => $key1] + $org;
$noClass = $pay;
unset($noClass['class_id']);
$noClass['idempotency_key'] = 'e2e' . bin2hex(random_bytes(10));
$admin->postJson('water/process/processUnifiedPayment.php', $noClass);
Checks::true('a collection without a class is refused', ($admin->json['success'] ?? true) === false, substr($admin->body, 0, 200));
$admin->postJson('water/process/processUnifiedPayment.php', $pay);
$r1 = (string)($admin->json['receipt_no'] ?? '');
Checks::eq('the receipt and its journal entry carry the class', [$classId, $classId], [(int)$q('SELECT class_id FROM payment_transactions WHERE receipt_no = :r', ['r' => $r1]),
    (int)$q("SELECT t.class_id FROM water_postings w JOIN transactions t ON t.id = w.txn_id WHERE w.source_type = 'collection' AND w.doc_no = :r LIMIT 1", ['r' => $r1])]);
Checks::true('partial collection of account A accepted, receipt issued', ($admin->json['success'] ?? false) === true && $r1 !== '', $admin->json['error'] ?? substr($admin->body, 0, 200));
$p1 = WaterPosting::byEvent(WaterPosting::collectionKey($r1));
Checks::true('the receipt has one payment document in the ledger', $p1 !== null);
$pt1 = $p1 ? Txn::load((int)$p1['txn_id']) : null;
Checks::eq('payment number = official receipt number', $r1, (string)($pt1['txn_no'] ?? ''));
Checks::eq('payment amount', $half, $money($pt1['total'] ?? 0));
Checks::eq('payment debits the cashier\'s cash account', $cash, (int)$q('SELECT account_id FROM journal_lines WHERE txn_id = :t AND debit > 0', ['t' => $pt1['id'] ?? 0]));
Checks::eq('invoice A open balance after the partial payment', $money($dueA - $half), $openOf($inv[$A]));
Checks::eq('water bill A amount_paid', $half, $money($q('SELECT amount_paid FROM bill_readings WHERE reading_id = :r', ['r' => $readings[$A]['id']])));
Checks::true('receipt document balanced', $pt1 && $txnBalanced((int)$pt1['id']));

// the same request again (a retry after a network failure): the same receipt, nothing posted twice
$beforePay = (int)$q("SELECT COUNT(*) FROM transactions WHERE txn_type = 'payment'");
$admin->postJson('water/process/processUnifiedPayment.php', $pay);
Checks::eq('retry of the same request returns the same receipt', $r1, (string)($admin->json['receipt_no'] ?? ''));
Checks::true('retry is reported as a duplicate', ($admin->json['duplicate'] ?? false) === true);
Checks::eq('retry posts no second payment', $beforePay, (int)$q("SELECT COUNT(*) FROM transactions WHERE txn_type = 'payment'"));

// two cashiers pay the rest of A at the same moment: one succeeds, the other is refused, A/R is never over-applied
$cashier2 = new Browser($base, 'admin2');
$cashier2->login('admin', $PASS2);
$rest = $money($dueA - $half);
$job = fn(Browser $b) => [$b, $b->handle('POST', 'water/process/processUnifiedPayment.php', ['member_id' => $A, 'items' => [['type' => 'water', 'id' => $readings[$A]['id'], 'payment_amount' => $rest]], 'tendered' => $rest,
    'transaction_date' => $today, 'idempotency_key' => 'e2e' . bin2hex(random_bytes(10)), 'csrf_token' => $b->csrf()] + $org, true, ['X-CSRF-Token: ' . $b->csrf()])];
$res = Browser::parallel([$job($admin), $job($cashier2)]);
$okCount = count(array_filter($res, fn($b) => ($b->json['success'] ?? false) === true));
Checks::eq('two simultaneous collections of the same balance: exactly one accepted', 1, $okCount, $okCount === 1);
Checks::eq('invoice A fully settled, not over-applied', 0.0, $openOf($inv[$A]));
Checks::eq('water bill A is paid in full', $dueA, $money($q('SELECT amount_paid FROM bill_readings WHERE reading_id = :r', ['r' => $readings[$A]['id']])));
$rA2 = '';
foreach ($res as $b) {
    if (($b->json['success'] ?? false) === true) {
        $rA2 = (string)$b->json['receipt_no'];
    }
}

// several bills in one receipt, with a penalty the cashier enters
$items = [['type' => 'water', 'id' => $readings[$B]['id']], ['type' => 'water', 'id' => $readings[$C]['id']]];
$sameHolder = (int)$q('SELECT party_id FROM water_accounts WHERE pkey = :b', ['b' => $B]) === (int)$q('SELECT party_id FROM water_accounts WHERE pkey = :c', ['c' => $C]);
$admin->postJson('water/process/processUnifiedPayment.php', ['member_id' => $B, 'items' => [['type' => 'water', 'id' => $readings[$B]['id']]], 'tendered' => $readings[$B]['due'] + 25,
    'transaction_date' => $today, 'idempotency_key' => 'e2e' . bin2hex(random_bytes(10)), 'apply_penalty' => 1, 'penalty_amount' => 25] + $org);
$rB = (string)($admin->json['receipt_no'] ?? '');
Checks::true('collection of account B with a 25.00 penalty accepted', ($admin->json['success'] ?? false) === true, $admin->json['error'] ?? substr($admin->body, 0, 200));
$pen = $rB !== '' ? WaterPosting::byEvent(WaterPosting::collectionKey($rB) . '#PEN') : null;
Checks::true('the penalty is a finance charge of the account, settled by the same receipt', $pen !== null && $openOf((int)$pen['txn_id']) < 0.005, $pen ? 'open ' . $openOf((int)$pen['txn_id']) : 'no penalty document (penalty field name?)');
if ($pen) {
    Checks::eq('penalty credited to the penalty income account', $penaltyIncome, (int)$q('SELECT account_id FROM journal_lines WHERE txn_id = :t AND credit > 0', ['t' => $pen['txn_id']]));
}

// GL, subledger and the party statement agree
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());
foreach ([$A, $B, $C] as $acct) {
    $ob = WaterAccounts::openBalance($acct);
    Checks::eq("account $acct: water open balance = ledger open balance", $money($ob['total']), $money(WaterAccounts::ledgerBalance($acct)));
}
$partyA = (int)$q('SELECT party_id FROM water_accounts WHERE pkey = :a', ['a' => $A]);
$admin->get('index.php?p=party.statement&party=' . $partyA . '&from=' . date('Y-01-01') . '&to=' . $today);
Checks::eq('Consolidated Party Statement of account A opens', 200, $admin->status);
Checks::true('...lists the water invoice number', str_contains($admin->body, (string)$q('SELECT txn_no FROM transactions WHERE id = :t', ['t' => $inv[$A]])));
Checks::true('...lists the official receipt number', $r1 !== '' && str_contains($admin->body, $r1));
$admin->get('water/views/generate_official_receipt.php?receipt_no=' . rawurlencode($r1));
$issuer = mb_strtoupper(Coop::coopName());
Checks::true('the printable official receipt opens with its number', $admin->status === 200 && str_contains($admin->body, $r1), (string)$admin->status);
Checks::true('...issued in the cooperative\'s own name (company settings), not a hard-coded one', $issuer !== '' && str_contains($admin->body, htmlspecialchars($issuer, ENT_QUOTES)) && !str_contains($admin->body, 'COWASCO'), $issuer);
$admin->get('index.php?p=party.center&id=' . $partyA);
Checks::true('Party Center shows the water-service account of the party', str_contains($admin->body, 'Water service') && str_contains($admin->body, (string)$q('SELECT account_number FROM water_accounts WHERE pkey = :a', ['a' => $A])));
foreach (['rpt.trial_balance' => 'Trial Balance', 'rpt.general_ledger' => 'General Ledger', 'rpt.balance_sheet' => 'Balance Sheet', 'rpt.income_statement' => 'Income Statement',
          'rpt.cash_flow' => 'Cash Flows', 'rpt.ar_aging_summary' => 'A/R Aging', 'rpt.water_collection_summary' => 'Collection Summary', 'rpt.water_revenue_period' => 'Revenue by Billing Period',
          'rpt.water_receivables_source' => 'Receivables by Source', 'rpt.water_payment_history' => 'Payment History', 'rpt.water_account_statement' => 'Water Service Account Statement',
          'rpt.water_posting_log' => 'Water Posting Log', 'rpt.water_mapping_check' => 'Account Mapping Validation', 'rpt.ap_aging_summary' => 'A/P Aging', 'admin.audit_trail' => 'Audit Trail'] as $key => $label) {
    $admin->get('index.php?p=' . $key . '&from=' . date('Y-01-01') . '&to=' . $today . '&dates=custom');
    Checks::true("report $label opens without an error", $admin->status === 200 && !preg_match('/(Fatal error|Warning:|Notice:|Something went wrong)/', $admin->body), 'status ' . $admin->status);
}
$admin->get('index.php?p=rpt.water_collection_summary&from=' . $today . '&to=' . $today . '&dates=custom');
Checks::true('Collection Summary shows today\'s receipt total', str_contains($admin->body, number_format($half, 2)) || str_contains($admin->body, number_format($dueA, 2)));

// ======================================================================================== 7.4 voids, reversals, corrections
Checks::section('7.4 Corrections: bill edit before collection, refusal after, collection reversal, re-collection');
// a bill not collected yet (D) is corrected: the invoice is voided and a revision posted, both kept and linked
$oldD = $readings[$D];
$admin->post('water/process/billLifecycleProcess.php', ['csrf_token' => $admin->csrf(), 'action' => 'edit', 'bill_type' => 'water', 'bill_id' => $oldD['id'], 'pres_reading' => 19, 'reason' => 'Meter misread (e2e test)'] + $org);
$wOrig = WaterPosting::byEvent('WBILL-' . $oldD['id']);
$wRev = WaterPosting::byEvent('WBILL-' . $oldD['id'] . '-R1');
Checks::true('the original invoice is voided (kept, marked void)', $wOrig && $wOrig['status'] !== 'posted' && (int)$q('SELECT is_voided FROM transactions WHERE id = :t', ['t' => $wOrig['txn_id']]) === 1, $wOrig ? $wOrig['status'] : 'missing');
Checks::true('a revision invoice "-R1" is posted and linked to the original', $wRev && $wRev['status'] === 'posted' && (int)$wRev['reversal_of_id'] === (int)($wOrig['id'] ?? -1), $wRev ? $wRev['doc_no'] : 'missing');
if ($wRev) {
    $newDue = $money(compute_water_billing_details(DB::pdo(), $D, 19, true)['amount_due']);
    Checks::eq('revision total = the bill recomputed for 19 m3', $newDue, $money($q('SELECT total FROM transactions WHERE id = :t', ['t' => $wRev['txn_id']])));
    Checks::true('revision number shows the invoice number with -R1', str_ends_with((string)$q('SELECT txn_no FROM transactions WHERE id = :t', ['t' => $wRev['txn_id']]), '-R1'));
}
// a collected bill (A) cannot be edited
$admin->post('water/process/billLifecycleProcess.php', ['csrf_token' => $admin->csrf(), 'action' => 'edit', 'bill_type' => 'water', 'bill_id' => $readings[$A]['id'], 'pres_reading' => 30, 'reason' => 'Should be refused'] + $org);
Checks::true('editing a collected bill is refused (no new revision)', WaterPosting::byEvent('WBILL-' . $readings[$A]['id'] . '-R1') === null);
// the first receipt of A is reversed: its payment voided, the bill reopened by that amount, then collected again
$admin->post('water/process/collectionCorrectionProcess.php', ['csrf_token' => $admin->csrf(), 'receipt_no' => $r1, 'action' => 'error_correction', 'business_date' => $today, 'reason' => 'Wrong amount keyed (e2e test)'] + $org);
$p1 = WaterPosting::byEvent(WaterPosting::collectionKey($r1));
Checks::true('reversed receipt: its payment document is voided, not deleted', $p1 && $p1['status'] === 'voided' && (int)$q('SELECT is_voided FROM transactions WHERE id = :t', ['t' => $p1['txn_id']]) === 1, $p1['status'] ?? 'missing');
Checks::true('the reversal is recorded with its reason and links to the receipt', (bool)$q("SELECT id FROM water_postings WHERE event_key = :k AND reversal_of_id = :o", ['k' => 'REV-' . WaterPosting::collectionKey($r1), 'o' => $p1['id'] ?? 0]));
Checks::eq('invoice A open again by the reversed amount', $half, $openOf($inv[$A]));
Checks::eq('water bill A amount_paid restored', $money($dueA - $half), $money($q('SELECT amount_paid FROM bill_readings WHERE reading_id = :r', ['r' => $readings[$A]['id']])));
$admin->post('water/process/collectionCorrectionProcess.php', ['csrf_token' => $admin->csrf(), 'receipt_no' => $r1, 'action' => 'error_correction', 'business_date' => $today, 'reason' => 'Twice'] + $org);
Checks::eq('reversing the same receipt twice changes nothing', $half, $openOf($inv[$A]));
$admin->postJson('water/process/processUnifiedPayment.php', ['member_id' => $A, 'items' => [['type' => 'water', 'id' => $readings[$A]['id']]], 'tendered' => $half, 'transaction_date' => $today, 'idempotency_key' => 'e2e' . bin2hex(random_bytes(10))] + $org);
Checks::true('the corrected collection is made with a new receipt number', ($admin->json['success'] ?? false) === true && ($admin->json['receipt_no'] ?? '') !== $r1, $admin->json['error'] ?? '');
Checks::eq('invoice A settled again', 0.0, $openOf($inv[$A]));
Checks::eq('trial balance after corrections: debits = credits', 0.0, $tbDiff());

// ======================================================================================== other bill sources and mapping exceptions
Checks::section('7.1b One-time, installment and recurring bills; mapping exceptions block posting');
$memCode = (int)$q("SELECT code_id FROM bill_codes WHERE code = 'MEMBERSHIP FEE'");
$beforeOtb = (int)$q("SELECT COUNT(*) FROM water_postings WHERE source_type = 'one_time_bill'");
$admin->post('water/process/addOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'member_id' => $E, 'bill_code_id' => $memCode, 'quantity' => 1, 'total_amount' => 50, 'bill_date' => $today, 'due_date' => $today] + $org);
Checks::eq('a bill code whose A/R account is not a receivable cannot post (legacy set-up exception)', $beforeOtb, (int)$q("SELECT COUNT(*) FROM water_postings WHERE source_type = 'one_time_bill'"));
Checks::eq('...and no one-time bill is left half-saved', 0, (int)$q('SELECT COUNT(*) FROM one_time_bills WHERE member_id = :m', ['m' => $E]));
// the administrator corrects the bill code on its page, then the bill posts
$waterAr = (int)$q("SELECT id FROM accounts WHERE code = '11784'");
$serviceFee = (int)$q("SELECT id FROM accounts WHERE code = '40128'");
$bc = $row('SELECT * FROM bill_codes WHERE code_id = :c', ['c' => $memCode]);
$admin->post('water/process/editBillCode.php', ['csrf_token' => $admin->csrf(), 'code_id' => $memCode, 'code' => $bc['code'], 'description' => $bc['description'], 'type' => $bc['type'],
    'ar_account' => $waterAr, 'income_account' => $serviceFee, 'cost_price' => $bc['cost_price'], 'sales_price' => $bc['sales_price'], 'allow_member_discount' => $bc['allow_member_discount']]);
Checks::eq('bill code corrected on its page (A/R = Accounts Receivable - Water)', $waterAr, (int)$q('SELECT ar_account FROM bill_codes WHERE code_id = :c', ['c' => $memCode]));
$admin->post('water/process/addOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'member_id' => $E, 'bill_code_id' => $memCode, 'quantity' => 1, 'total_amount' => 50, 'bill_date' => $today, 'due_date' => $today] + $org);
$otb = (int)$q('SELECT bill_id FROM one_time_bills WHERE member_id = :m ORDER BY bill_id DESC LIMIT 1', ['m' => $E]);
$wOtb = $otb ? WaterPosting::byEvent('OTB-' . $otb) : null;
Checks::true('the one-time bill posts once the code is fixed', $wOtb !== null && $wOtb['status'] === 'posted');
if ($wOtb) {
    Checks::eq('one-time bill invoice total', 50.0, $money($q('SELECT total FROM transactions WHERE id = :t', ['t' => $wOtb['txn_id']])));
    Checks::eq('one-time bill credits the service fee income', $serviceFee, (int)$q('SELECT account_id FROM journal_lines WHERE txn_id = :t AND credit > 0', ['t' => $wOtb['txn_id']]));
}
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// installment contract on the corrected bill code: one invoice for the contract, the schedules collected against it
$admin->post('water/process/addInstallmentBill.php', ['csrf_token' => $admin->csrf(), 'member_id' => $E, 'bill_code_id' => $memCode, 'quantity' => 1, 'total_amount' => 600, 'term' => 3,
    'payment_mode' => 'monthly', 'amortization_type' => 'fixed', 'start_date' => $today] + $org);
$inst = (int)$q('SELECT installment_id FROM installment_bills WHERE member_id = :m ORDER BY installment_id DESC LIMIT 1', ['m' => $E]);
$wInst = $inst ? WaterPosting::byEvent('INST-' . $inst) : null;
Checks::true('installment contract posted as one invoice', $wInst !== null && $wInst['status'] === 'posted', $inst ? 'contract ' . $inst : 'no contract saved');
if ($wInst) {
    Checks::eq('installment invoice = contract total', $money($q('SELECT total_amount FROM installment_bills WHERE installment_id = :i', ['i' => $inst])), $money($q('SELECT total FROM transactions WHERE id = :t', ['t' => $wInst['txn_id']])));
    Checks::eq('three schedules', 3, (int)$q('SELECT COUNT(*) FROM installment_schedules WHERE installment_id = :i', ['i' => $inst]));
    $sched1 = $row('SELECT * FROM installment_schedules WHERE installment_id = :i ORDER BY due_date, schedule_id LIMIT 1', ['i' => $inst]);
    $admin->postJson('water/process/processUnifiedPayment.php', ['member_id' => $E, 'items' => [['type' => 'installment', 'id' => (int)$sched1['schedule_id']]], 'tendered' => $sched1['amount'],
        'transaction_date' => $today, 'idempotency_key' => 'e2e' . bin2hex(random_bytes(10))] + $org);
    Checks::true('first installment collected', ($admin->json['success'] ?? false) === true, $admin->json['error'] ?? substr($admin->body, 0, 200));
    Checks::eq('installment invoice open = contract less the first schedule', $money(600 - (float)$sched1['amount']), $openOf((int)$wInst['txn_id']));
}
// recurring plan: created and an account enrolled on the page (with its one-time form tokens), then the due bills generated
$tok = function (Browser $b, string $page, string $action): string {
    $b->get($page);
    foreach (preg_split('#</form>#i', $b->body) as $form) {
        if (preg_match('/name="action"\s+value="' . preg_quote($action, '/') . '"/', $form) && preg_match('/name="operation_token"\s+value="([0-9a-f]+)"/', $form, $m)) {
            return $m[1];
        }
    }
    return '';
};
$admin->post('water/views/recurring_bill.php', ['csrf_token' => $admin->csrf(), 'action' => 'create_plan', 'operation_token' => $tok($admin, 'water/views/recurring_bill.php', 'create_plan'),
    'bill_code_id' => $memCode, 'amount' => '75.00', 'frequency' => 'Monthly', 'first_billing_date' => $today, 'term_days' => 15]);
$plan = (int)$q('SELECT plan_id FROM recurring_plans ORDER BY plan_id DESC LIMIT 1');
Checks::true('recurring plan created on its page', $plan > 0);
$admin->post('water/views/recurring_bill.php', ['csrf_token' => $admin->csrf(), 'action' => 'enroll_member', 'operation_token' => $tok($admin, 'water/views/recurring_bill.php', 'enroll_member'),
    'plan_id' => $plan, 'member_id' => $F, 'subscription_start_date' => $today, 'catch_up_mode' => 'current_cycle'] + $org);
Checks::eq('account F enrolled', 1, (int)$q('SELECT COUNT(*) FROM recurring_subscriptions WHERE plan_id = :p AND member_id = :m', ['p' => $plan, 'm' => $F]));
$admin->post('water/views/recurring_bill.php', ['csrf_token' => $admin->csrf(), 'action' => 'generate_due_bills', 'operation_token' => $tok($admin, 'water/views/recurring_bill.php', 'generate_due_bills')] + $org);
$rbill = (int)$q('SELECT bill_id FROM recurring_bills WHERE member_id = :m ORDER BY bill_id DESC LIMIT 1', ['m' => $F]);
$wRb = $rbill ? WaterPosting::byEvent('RBILL-' . $rbill) : null;
Checks::true('the current-cycle recurring bill is generated and posted', $wRb !== null && $wRb['status'] === 'posted', $rbill ? 'bill ' . $rbill : 'no bill generated');
$admin->post('water/views/recurring_bill.php', ['csrf_token' => $admin->csrf(), 'action' => 'generate_due_bills', 'operation_token' => $tok($admin, 'water/views/recurring_bill.php', 'generate_due_bills')] + $org);
Checks::eq('generating again does not bill the same cycle twice', 1, (int)$q('SELECT COUNT(*) FROM recurring_bills WHERE member_id = :m AND plan_id = :p', ['m' => $F, 'p' => $plan]));
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== 7.3 inventory
Checks::section('7.3 Inventory: procurement, receipt, stock, issuance to the field, return, sale of a meter, valuation, A/P');
$meterCode = (int)$q("SELECT code_id FROM bill_codes WHERE code = 'WATER METER'");
$meterItem = (int)$q('SELECT item_id FROM bill_codes WHERE code_id = :c', ['c' => $meterCode]);
Checks::true('the inventory bill code WATER METER has its item in the one item master', $meterItem > 0);
$site = WaterPosting::siteId();
$vendor = (int)$q("SELECT v.id FROM party_crosswalk x JOIN vendors v ON v.party_id = x.party_id WHERE x.source = 'water_supp' ORDER BY x.source_id LIMIT 1");
Checks::true('a former water supplier is a supplier (vendor) of the cooperative with a party', $vendor > 0);
$qty0 = (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = :i', ['i' => $meterItem]);
// purchase on the cooperative's Enter Bills page
$admin->post('index.php?p=vend.bills&a=new', ['_csrf' => $admin->csrf(), 'save' => 1, 'txn_date' => $today, 'vendor_id' => $vendor, 'site_id' => $site, 'due_date' => $today, 'ref_no' => 'SI-E2E-1',
    'lines' => [['item_id' => $meterItem, 'description' => 'Water meter 1/2"', 'qty' => 10, 'rate' => 750, 'amount' => 7500, 'site_id' => $site]]]);
$billId = (int)$q("SELECT id FROM transactions WHERE txn_type = 'bill' AND ref_no = 'SI-E2E-1' ORDER BY id DESC LIMIT 1");
Checks::true('purchase of 10 meters entered on Enter Bills', $billId > 0, preg_match('/alert-danger[^>]*>(.*?)<\/div>/s', $admin->body, $mm) ? trim(strip_tags($mm[1])) : $admin->url);
Checks::eq('stock on hand +10 at the water site (one inventory ledger)', $qty0 + 10, (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = :i', ['i' => $meterItem]));
Checks::eq('A/P: the supplier is owed 7,500.00', 7500.0, $billId ? $openOf($billId) : 0.0);
// issuance to field work, on the water Material Issuance page
$expense = (int)$q("SELECT id FROM accounts WHERE category = 'Expense' AND is_active = 1 AND name LIKE '%Repair%' ORDER BY code LIMIT 1") ?: (int)Accts::get('default_expense');
$admin->post('water/process/saveItemIssuance.php', ['csrf_token' => $admin->csrf(), 'issuance_date' => $today, 'recipient' => 'Field crew 1', 'department' => 'Operations', 'purpose' => 'New connections (e2e)',
    'expense_account_id' => $expense, 'code_id' => [$meterCode], 'quantity' => [2]] + $org);
$iss = (int)$q('SELECT issuance_id FROM inventory_issuances ORDER BY issuance_id DESC LIMIT 1');
$wIss = $iss ? WaterPosting::byEvent('ISS-' . $iss) : null;
Checks::true('2 meters issued to the field: an inventory adjustment of the cooperative inventory', $wIss !== null && $wIss['status'] === 'posted');
Checks::eq('stock on hand after the issuance', $qty0 + 8, (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = :i', ['i' => $meterItem]));
if ($wIss) {
    Checks::eq('issuance charged to the expense account at average cost (2 x 750)', 1500.0, $money($q('SELECT COALESCE(SUM(debit), 0) FROM journal_lines WHERE txn_id = :t AND account_id = :a', ['t' => $wIss['txn_id'], 'a' => $expense])));
    Checks::true('issuance document balanced', $txnBalanced((int)$wIss['txn_id']));
}
// one meter comes back unused: the issuance is reversed (returned) on its page, and issued again with 1
$admin->post('water/process/reverseItemIssuance.php', ['csrf_token' => $admin->csrf(), 'issuance_id' => $iss, 'reason' => 'One meter returned unused (e2e)']);
Checks::eq('reversal returns the stock', $qty0 + 10, (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = :i', ['i' => $meterItem]));
Checks::true('the issuance document is voided and kept', $wIss && (int)$q('SELECT is_voided FROM transactions WHERE id = :t', ['t' => $wIss['txn_id']]) === 1);
$admin->post('water/process/saveItemIssuance.php', ['csrf_token' => $admin->csrf(), 'issuance_date' => $today, 'recipient' => 'Field crew 1', 'department' => 'Operations', 'purpose' => 'New connection (e2e)',
    'expense_account_id' => $expense, 'code_id' => [$meterCode], 'quantity' => [1]] + $org);
Checks::eq('issued again with 1 meter', $qty0 + 9, (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = :i', ['i' => $meterItem]));
// a meter sold to a consumer on a one-time bill: the bill code is fixed first (its legacy A/R was an equipment account)
$salesIncome = (int)$q("SELECT id FROM accounts WHERE category = 'Income' AND is_active = 1 AND name LIKE '%Sales%' ORDER BY code LIMIT 1") ?: (int)Accts::get('sales_income');
$bc = $row('SELECT * FROM bill_codes WHERE code_id = :c', ['c' => $meterCode]);
$admin->post('water/process/editBillCode.php', ['csrf_token' => $admin->csrf(), 'code_id' => $meterCode, 'code' => $bc['code'], 'description' => $bc['description'], 'type' => $bc['type'],
    'ar_account' => $waterAr, 'income_account' => $salesIncome, 'cogs_account' => (int)Accts::get('cogs'), 'asset_account' => (int)Accts::get('inventory_asset'), 'item_id' => $meterItem,
    'cost_price' => $bc['cost_price'], 'sales_price' => $bc['sales_price'], 'allow_member_discount' => 0]);
$admin->post('water/process/addOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'member_id' => $C, 'bill_code_id' => $meterCode, 'quantity' => 1, 'total_amount' => 1200, 'bill_date' => $today, 'due_date' => $today] + $org);
$otbM = (int)$q('SELECT bill_id FROM one_time_bills WHERE member_id = :m AND bill_code_id = :c ORDER BY bill_id DESC LIMIT 1', ['m' => $C, 'c' => $meterCode]);
$wOtbM = $otbM ? WaterPosting::byEvent('OTB-' . $otbM) : null;
Checks::true('meter sold on a one-time bill and posted', $wOtbM !== null && $wOtbM['status'] === 'posted', $otbM ? 'bill ' . $otbM : 'no bill');
Checks::eq('stock on hand after the sale', $qty0 + 8, (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = :i', ['i' => $meterItem]));
if ($wOtbM) {
    Checks::eq('cost of the meter sold (COGS 750.00) on the same invoice', 750.0, $money($q('SELECT COALESCE(SUM(debit), 0) FROM journal_lines WHERE txn_id = :t AND account_id = :a', ['t' => $wOtbM['txn_id'], 'a' => (int)Accts::get('cogs')])));
}
$val = $money($q('SELECT COALESCE(SUM(total_cost), 0) FROM inventory_movements WHERE item_id = :i', ['i' => $meterItem]));
Checks::eq('stock valuation: 8 meters x 750.00', 6000.0, $val);
$assetGl = $money($q('SELECT COALESCE(SUM(j.debit - j.credit), 0) FROM journal_lines j WHERE j.account_id = :a AND j.item_id = :i', ['a' => (int)Accts::get('inventory_asset'), 'i' => $meterItem]));
Checks::eq('inventory asset in the GL = stock valuation for the item', $val, $assetGl);
$admin->get('index.php?p=rpt.inv_valuation_summary&asof=' . $today);
Checks::true('Inventory Valuation Summary opens and lists the meter', $admin->status === 200 && str_contains($admin->body, (string)$q('SELECT code FROM items WHERE id = :i', ['i' => $meterItem])));
// the supplier is paid on Pay Bills
$bank = (int)$q("SELECT id FROM accounts WHERE account_type = 'Bank' AND is_active = 1 AND name LIKE '%Bank%' ORDER BY code LIMIT 1") ?: $cash;
$admin->post('index.php?p=vend.pay_bills', ['_csrf' => $admin->csrf(), 'txn_date' => $today, 'account_id' => $bank, 'payment_method_id' => (int)$q("SELECT id FROM payment_methods WHERE name = 'Check'"),
    'pay' => [$billId => ['selected' => 1, 'amount' => 7500]]]);
Checks::eq('supplier paid on Pay Bills: the bill is settled', 0.0, $billId ? $openOf($billId) : -1.0);
Checks::eq('A/P owed to the supplier', 0.0, $money(Balances::vendorBalance($vendor)));
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== account opening and parties
Checks::section('7.2b Opening a water-service account: party on file, duplicate check, no automatic membership');
$acctA = $row('SELECT * FROM water_accounts WHERE pkey = :p', ['p' => $A]);
$partyA = WaterAccounts::ensureParty($A);
$acctB = $row('SELECT * FROM water_accounts WHERE pkey = :p', ['p' => $B]);
$cityId = (int)$q("SELECT pkey FROM cities WHERE status = 'A' ORDER BY pkey LIMIT 1");
$membersBefore = (int)$q('SELECT COUNT(*) FROM members');
$registerBefore = (int)$q('SELECT COUNT(*) FROM membershipinfo');
$accountsBefore = (int)$q('SELECT COUNT(*) FROM water_accounts');
$openForm = fn(array $extra) => array_merge(['csrf_token' => $admin->csrf(), 'gender' => '', 'civilstatus' => '', 'zone' => '', 'meter_sequence' => '',
    'rc_id' => (int)$acctA['rc_id'], 'pipe_size_id' => (int)$acctA['pipe_size_id'], 'connection_date' => $today, 'housebldg' => '', 'street' => 'E2E Street',
    'other_address_detail' => '', 'city_id' => $cityId, 'zippostal_code' => 0], $extra);

$admin->get('water/process/searchParties.php?q=' . rawurlencode(mb_substr((string)$acctB['lastname'], 0, 6)));
Checks::true('the party search of the Open Account form finds the holder of account B', in_array((int)WaterAccounts::ensureParty($B), array_column($admin->json['parties'] ?? [], 'id'), true), substr($admin->body, 0, 200));

// a second connection of the holder of account A, opened on A's party
$admin->post('water/process/addMember.php', $openForm(['firstname' => (string)$acctA['firstname'], 'middlename' => (string)$acctA['middlename'], 'lastname' => (string)$acctA['lastname'], 'link_party_id' => $partyA]));
$newA = (int)$q('SELECT MAX(pkey) FROM water_accounts');
Checks::eq('the second account is opened', $accountsBefore + 1, (int)$q('SELECT COUNT(*) FROM water_accounts'));
Checks::eq('...on the party chosen (one party, two water-service accounts)', $partyA, (int)$q('SELECT party_id FROM water_accounts WHERE pkey = :p', ['p' => $newA]));
Checks::eq('the party now holds two water-service accounts', 2, count(WaterAccounts::ofParty($partyA)));
$admin->get('index.php?p=party.center&id=' . $partyA);
Checks::true('the Party / Member Center lists both accounts on the water tab', str_contains($admin->body, (string)$acctA['account_number']) && str_contains($admin->body, (string)$q('SELECT account_number FROM water_accounts WHERE pkey = :p', ['p' => $newA])));

// the same person typed again without choosing the party: refused until the clerk decides
$admin->post('water/process/addMember.php', $openForm(['firstname' => (string)$acctB['firstname'], 'middlename' => (string)$acctB['middlename'], 'lastname' => (string)$acctB['lastname']]));
Checks::eq('a consumer who looks like a party on file is not given a second party silently (nothing saved)', $accountsBefore + 1, (int)$q('SELECT COUNT(*) FROM water_accounts'));
$admin->get('water/views/member_list.php');
Checks::true('...the page says why and offers the party on file', str_contains($admin->body, 'may already be on file') && str_contains($admin->body, 'Use this party'));
$admin->post('water/process/addMember.php', $openForm(['firstname' => (string)$acctB['firstname'], 'middlename' => (string)$acctB['middlename'], 'lastname' => (string)$acctB['lastname'], 'distinct_party' => '1']));
$newB = (int)$q('SELECT MAX(pkey) FROM water_accounts');
Checks::eq('with "This is a different person" the account opens', $accountsBefore + 2, (int)$q('SELECT COUNT(*) FROM water_accounts'));
Checks::true('...with a party of its own', (int)$q('SELECT party_id FROM water_accounts WHERE pkey = :p', ['p' => $newB]) > 0 && (int)$q('SELECT party_id FROM water_accounts WHERE pkey = :p', ['p' => $newB]) !== (int)WaterAccounts::ensureParty($B));
Checks::eq('opening water accounts makes nobody a cooperative member (members)', $membersBefore, (int)$q('SELECT COUNT(*) FROM members'));
Checks::eq('...and writes nothing to the former membership register', $registerBefore, (int)$q('SELECT COUNT(*) FROM membershipinfo'));
Checks::true('the new parties are not members', !Party::isMember($partyA) && !Party::isMember((int)$q('SELECT party_id FROM water_accounts WHERE pkey = :p', ['p' => $newB])));

// ======================================================================================== permissions
Checks::section('7.4b Permissions: a cashier collects, cannot post billing or open the ledger set-up');
$cashierRole = (int)$q("SELECT id FROM roles WHERE name = 'Cashier'");
$uid = (int)$q("SELECT id FROM users WHERE username = 'e2ecashier'");
if (!$uid) {
    $uid = DB::insert('users', ['username' => 'e2ecashier', 'full_name' => 'E2E Cashier', 'email' => 'e2e@example.test', 'password_hash' => Auth::hash($PASS2), 'status' => 'active',
        'must_change_password' => 0, 'password_changed_at' => date('Y-m-d H:i:s'), 'coop_cash_account_id' => $cash]);
    DB::insert('user_roles', ['user_id' => $uid, 'role_id' => $cashierRole]);
}
$cas = new Browser($base, 'cashier');
Checks::true('cashier signs in', $cas->login('e2ecashier', $PASS2));
$cas->get('water/views/water_bills_collection.php');
Checks::true('cashier opens Collections (Cashier)', $cas->status === 200 && str_contains($cas->url, 'water_bills_collection'), $cas->url);
$cas->get('water/views/generate_soa.php');
Checks::true('cashier cannot open Post Billing (access denied page, 403)', $cas->status === 403 || !str_contains($cas->url, 'generate_soa'), $cas->status . ' ' . $cas->url);
Checks::true('...and the denied page says so', str_contains($cas->body, 'ccess denied') || str_contains($cas->body, 'not allowed') || str_contains($cas->body, 'permission'));
$cas->postJson('water/process/postBilling.php', ['action' => 'post', 'period_id' => $pid, 'filter' => 'water', 'billing_date' => $today, 'term_days' => 15] + $org);
Checks::eq('cashier posting billing directly to the endpoint is refused (403)', 403, $cas->status);
$cas->get('index.php?p=coa.journal');
Checks::eq('cashier cannot open Make Journal Entries (403)', 403, $cas->status);
$cas->postJson('water/process/processUnifiedPayment.php', ['member_id' => $F, 'items' => [['type' => 'water', 'id' => $readings[$F]['id']]], 'tendered' => $readings[$F]['due'], 'transaction_date' => $today, 'idempotency_key' => 'e2e' . bin2hex(random_bytes(10))] + $org);
Checks::true('cashier collects account F', ($cas->json['success'] ?? false) === true, $cas->json['error'] ?? substr($cas->body, 0, 200));
$rF = (string)($cas->json['receipt_no'] ?? '');
Checks::eq('the receipt records the cashier who collected it', $uid, (int)$q('SELECT cashier_id FROM payment_transactions WHERE receipt_no = :r', ['r' => $rF]));
Checks::eq('the payment document is attributed to the cashier', $uid, (int)$q('SELECT t.created_by FROM water_postings w JOIN transactions t ON t.id = w.txn_id WHERE w.event_key = :k', ['k' => WaterPosting::collectionKey($rF)]));
$noCsrf = new Browser($base, 'nocsrf');
$noCsrf->login('e2ecashier', $PASS2);
$ch = $noCsrf->handle('POST', 'water/process/processUnifiedPayment.php', ['member_id' => $F, 'items' => [], 'idempotency_key' => 'x' . bin2hex(random_bytes(10))], true);
$noCsrf->finish($ch, curl_exec($ch));
Checks::eq('a request without the CSRF token is refused (403, code csrf_invalid; 419 is not an Apache status)', 403, $noCsrf->status);
Checks::true('...and says the form session expired', str_contains((string)($noCsrf->json['code'] ?? ''), 'csrf') || stripos($noCsrf->body, 'expired') !== false, substr($noCsrf->body, 0, 160));

// ======================================================================================== workbook v12 (version 41)
Checks::section('v41 Member search, Ladder Rate Billing, several charges on one form, a bill issued again, receipt amounts, a collection period with times');
// the member search of Bill Readings (individual) and of the Statement of Account: it failed on every search before
$acA = $row('SELECT pkey, lastname, firstname, account_number FROM water_accounts WHERE pkey = :p', ['p' => $A]);
$admin->get('water/process/searchMembers.php?context=reading_entry&period_id=' . $pid . '&q=' . rawurlencode(trim($acA['firstname'] . ' ' . $acA['lastname'])));
$found = array_map('intval', array_column($admin->json, 'pkey'));
Checks::true('Bill Readings: the member search finds the account by its first and last name', $admin->status === 200 && in_array($A, $found, true), substr($admin->body, 0, 200));
$admin->get('water/process/searchMembers.php?context=reading_entry&period_id=' . $pid . '&q=' . rawurlencode(trim($acA['lastname'] . ', ' . $acA['firstname'])));
Checks::true('...and by "last name, first name"', in_array($A, array_map('intval', array_column($admin->json, 'pkey')), true), substr($admin->body, 0, 200));
if ((string)$acA['account_number'] !== '') {
    $admin->get('water/process/searchMembers.php?context=generate_soa&q=' . rawurlencode((string)$acA['account_number']));
    $hit = array_values(array_filter($admin->json, fn($m) => (int)$m['pkey'] === $A));
    Checks::true('Statement of Account: the member search finds the account by its account number, and shows it', $hit && ($hit[0]['account_number'] ?? '') === (string)$acA['account_number'], substr($admin->body, 0, 200));
}
$admin->get('water/process/searchMembers.php?context=generate_soa&q=' . rawurlencode('zzqx' . bin2hex(random_bytes(3))));
Checks::true('a name on no account finds nothing (an empty list, not an error)', $admin->status === 200 && $admin->json === [] && trim($admin->body) === '[]', substr($admin->body, 0, 120));

// Ladder Rate Billing on Rate Codes: each tier's own cubic meters at that tier's rate, added up
$rcA = (int)$q('SELECT rc_id FROM water_accounts WHERE pkey = :p', ['p' => $A]);
$rcRow = $row('SELECT * FROM rate_code WHERE rc_id = :r', ['r' => $rcA]);
Checks::eq('a rate code on file keeps Straight Rate Billing after the upgrade', 'straight', (string)$rcRow['billing_method']);
$straight = compute_water_billing_details(DB::pdo(), $A, 45, true);
$admin->get('water/views/rate_codes.php');
$rcTok = preg_match('#action="\.\./process/editRateCode\.php".*?name="operation_token" value="([0-9a-f]+)"#s', $admin->body, $mm) ? $mm[1] : '';
$admin->post('water/process/editRateCode.php', ['csrf_token' => $admin->csrf(), 'operation_token' => $rcTok, 'rc_id' => $rcA, 'rc_code' => $rcRow['rc_code'], 'rc_name' => $rcRow['rc_name'], 'billing_method' => 'ladder']);
Checks::eq('Rate Codes: the computation is saved as Ladder Rate Billing on its page', 'ladder', (string)$q('SELECT billing_method FROM rate_code WHERE rc_id = :r', ['r' => $rcA]));
$ladder = compute_water_billing_details(DB::pdo(), $A, 45, true);
$expect = 0.0;
foreach (array_values($ladder['rate_tiers']) as $i => $t) {
    $from = (int)$t['from_cb'];
    $to = $t['to_cb'] === null ? PHP_INT_MAX : (int)$t['to_cb'];
    if ($i > 0 && 45 < $from) {
        break;
    }
    $expect += strtoupper((string)$t['bill_type']) === 'FIXED' ? (float)$t['amount'] : round((float)$t['amount'] * max(0, min(45, $to) - $from + 1), 2);
}
Checks::eq('45 m3 on Ladder Rate Billing = each tier\'s cubic meters at its rate, added up', $money($expect), $money($ladder['base_charge']));
Checks::true('...below the Straight Rate Billing of the same 45 m3 (all of it at the rate of the tier it falls in)', $money($ladder['base_charge']) < $money($straight['base_charge']), $ladder['base_charge'] . ' / ' . $straight['base_charge']);
Checks::eq('the bill says how it was computed', 'Ladder Rate Billing', (string)$ladder['billing_method_label']);
$admin->get('water/process/getWaterRates.php');
$rateRows = array_values(array_filter((array)($admin->json['rates'] ?? $admin->json), fn($r) => is_array($r) && (int)($r['rc_id'] ?? 0) === $rcA));
Checks::true('the live preview of Bill Readings gets the computation of the rate code', $rateRows && ($rateRows[0]['billing_method'] ?? '') === 'ladder', substr($admin->body, 0, 160));
$admin->get('water/views/rate_codes.php');
$rcTok = preg_match('#action="\.\./process/editRateCode\.php".*?name="operation_token" value="([0-9a-f]+)"#s', $admin->body, $mm) ? $mm[1] : '';
$admin->post('water/process/editRateCode.php', ['csrf_token' => $admin->csrf(), 'operation_token' => $rcTok, 'rc_id' => $rcA, 'rc_code' => $rcRow['rc_code'], 'rc_name' => $rcRow['rc_name'], 'billing_method' => 'straight']);
Checks::eq('...and back to Straight Rate Billing: the same bill as before', $money($straight['base_charge']), $money(compute_water_billing_details(DB::pdo(), $A, 45, true)['base_charge']));

// Issue Individual Charge: several charge categories at once, each with its own amount (a material by its quantity)
$billsBefore = (int)$q('SELECT COUNT(*) FROM one_time_bills WHERE member_id = :m', ['m' => $C]);
$stockBefore = (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = :i', ['i' => $meterItem]);
$admin->post('water/process/addOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'member_id' => $C, 'bill_date' => $today, 'due_date' => $today,
    'charges' => [$memCode => ['on' => '1', 'amount' => '75.50'], $meterCode => ['on' => '1', 'quantity' => '1', 'amount' => '1']]] + $org);
$multi = DB::all('SELECT * FROM one_time_bills WHERE member_id = :m ORDER BY bill_id DESC LIMIT 2', ['m' => $C]);
Checks::eq('two charges ticked on one form: two one-time bills', $billsBefore + 2, (int)$q('SELECT COUNT(*) FROM one_time_bills WHERE member_id = :m', ['m' => $C]));
$byCode = array_column($multi, null, 'bill_code_id');
Checks::eq('...the typed amount of the first charge', 75.5, $money($byCode[$memCode]['total_amount'] ?? 0));
Checks::eq('...the material at its sales price times the quantity (not the amount sent)', $money($q('SELECT sales_price FROM bill_codes WHERE code_id = :c', ['c' => $meterCode])), $money($byCode[$meterCode]['total_amount'] ?? 0));
Checks::eq('...each with its own invoice', 2, count(array_filter($multi, fn($b) => (WaterPosting::byEvent('OTB-' . $b['bill_id'])['status'] ?? '') === 'posted')));
Checks::eq('...the stock of the material goes down by its quantity', $stockBefore - 1, (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = :i', ['i' => $meterItem]));
Checks::eq('...and both carry the class chosen', 0, (int)$q('SELECT COUNT(*) FROM one_time_bills WHERE bill_id IN (' . implode(',', array_map('intval', array_column($multi, 'bill_id'))) . ') AND COALESCE(class_id, 0) <> :c', ['c' => $classId]));
$admin->post('water/process/addOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'member_id' => $C, 'bill_date' => $today, 'due_date' => $today, 'charges' => []] + $org);
Checks::eq('no charge ticked: nothing is issued', $billsBefore + 2, (int)$q('SELECT COUNT(*) FROM one_time_bills WHERE member_id = :m', ['m' => $C]));

// Update Bill Record: a new charge category and date issued issue the unpaid bill again
$fee = $byCode[$memCode] ?? null;
if ($fee) {
    $yesterday = date('Y-m-d', strtotime($today . ' -1 day'));
    $origPost = WaterPosting::byEvent('OTB-' . $fee['bill_id']);
    $admin->post('water/process/editOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'bill_id' => $fee['bill_id'], 'bill_code_id' => $meterCode, 'bill_date' => $yesterday,
        'quantity' => '1', 'total_amount' => '1', 'due_date' => $today, 'status' => 'unpaid'] + $org);
    $after = $row('SELECT * FROM one_time_bills WHERE bill_id = :b', ['b' => $fee['bill_id']]);
    Checks::eq('the charge category of the bill changed', $meterCode, (int)$after['bill_code_id']);
    Checks::eq('...and its date issued', $yesterday, substr((string)$after['bill_date'], 0, 10));
    Checks::eq('...its amount follows the new category (a material at its sales price)', $money($q('SELECT sales_price FROM bill_codes WHERE code_id = :c', ['c' => $meterCode])), $money($after['total_amount']));
    Checks::eq('the first invoice is voided as replaced, not deleted', 'replaced', (string)$q('SELECT status FROM water_postings WHERE id = :i', ['i' => $origPost['id']]));
    $rev = WaterPosting::byEvent('OTB-' . $fee['bill_id'] . '-R1');
    Checks::true('the corrected invoice -R1 is posted on the new date issued', $rev && $rev['status'] === 'posted' && (string)$q('SELECT txn_date FROM transactions WHERE id = :t', ['t' => $rev['txn_id']]) === $yesterday);
    Checks::eq('...crediting the income account of the new category', (int)$q('SELECT income_account FROM bill_codes WHERE code_id = :c', ['c' => $meterCode]),
        (int)$q('SELECT account_id FROM journal_lines WHERE txn_id = :t AND credit > 0 AND account_id = :a LIMIT 1', ['t' => $rev['txn_id'] ?? 0, 'a' => (int)$q('SELECT income_account FROM bill_codes WHERE code_id = :c', ['c' => $meterCode])]));
    Checks::eq('...and the material leaves the stock', $stockBefore - 2, (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = :i', ['i' => $meterItem]));
    Checks::true('the re-issue is in the audit trail with the old and new values', (bool)$q("SELECT COUNT(*) FROM water_audit_logs WHERE action = 'REISSUE_ONE_TIME_BILL' AND record_id = :b", ['b' => (string)$fee['bill_id']]));
}
// a bill lowered before (its own credit memo, not a collection) can be issued again: the credit memo goes with it
$admin->post('water/process/addOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'member_id' => $D, 'bill_date' => $today, 'due_date' => $today,
    'charges' => [$memCode => ['on' => '1', 'amount' => '100.00']]] + $org);
$low = $row('SELECT * FROM one_time_bills WHERE member_id = :m ORDER BY bill_id DESC LIMIT 1', ['m' => $D]);
$admin->post('water/process/editOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'bill_id' => $low['bill_id'], 'bill_code_id' => $memCode, 'bill_date' => $today,
    'quantity' => '1', 'total_amount' => '80.00', 'due_date' => $today, 'status' => 'unpaid'] + $org);
$cm = $row("SELECT w.* FROM water_postings w JOIN transactions t ON t.id = w.txn_id WHERE w.source_type = 'one_time_bill' AND w.source_id = :b AND t.txn_type = 'credit_memo'", ['b' => (string)$low['bill_id']]);
Checks::true('a bill lowered from 100.00 to 80.00 gets a credit memo', $cm && $cm['status'] === 'posted');
$admin->post('water/process/editOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'bill_id' => $low['bill_id'], 'bill_code_id' => $memCode, 'bill_date' => date('Y-m-d', strtotime($today . ' -2 day')),
    'quantity' => '1', 'total_amount' => '80.00', 'due_date' => $today, 'status' => 'unpaid'] + $org);
$r1 = WaterPosting::byEvent('OTB-' . $low['bill_id'] . '-R1');
Checks::true('...then given another date issued: issued again for 80.00, the invoice and its credit memo replaced', $r1 && $r1['status'] === 'posted'
    && $money($q('SELECT total FROM transactions WHERE id = :t', ['t' => $r1['txn_id']])) === 80.0
    && (string)$q('SELECT status FROM water_postings WHERE id = :i', ['i' => $cm['id'] ?? 0]) === 'replaced', substr(preg_replace('/\s+/', ' ', strip_tags($admin->body)), 0, 200));
Checks::eq('...the A/R of the bill is the 80.00 once', 80.0, $money(array_sum(array_map(fn($w) => $openOf((int)$w['txn_id']), WaterPosting::billPostings('one_time', (int)$low['bill_id'])))));
$admin->post('water/process/editOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'bill_id' => $low['bill_id'], 'bill_code_id' => $memCode, 'bill_date' => $today,
    'quantity' => '1', 'total_amount' => '-5', 'due_date' => $today, 'status' => 'unpaid'] + $org);
Checks::eq('a negative amount is refused', 80.0, $money($q('SELECT total_amount FROM one_time_bills WHERE bill_id = :b', ['b' => $low['bill_id']])));

// a collected bill keeps its category and date
$admin->postJson('water/process/processUnifiedPayment.php', ['member_id' => $E, 'items' => [['type' => 'onetime', 'id' => $otb]], 'tendered' => 50, 'transaction_date' => $today, 'idempotency_key' => 'e2e' . bin2hex(random_bytes(10))] + $org);
Checks::true('the one-time bill of account E is collected', ($admin->json['success'] ?? false) === true, $admin->json['error'] ?? substr($admin->body, 0, 200));
$paidBill = $row('SELECT * FROM one_time_bills WHERE bill_id = :b', ['b' => $otb]);
$admin->post('water/process/editOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'bill_id' => $otb, 'bill_code_id' => $meterCode, 'bill_date' => $paidBill['bill_date'],
    'quantity' => '1', 'total_amount' => $paidBill['total_amount'], 'due_date' => $paidBill['due_date'] ?: $today, 'status' => 'paid'] + $org);
Checks::eq('changing the category of a collected bill is refused', $memCode, (int)$q('SELECT bill_code_id FROM one_time_bills WHERE bill_id = :b', ['b' => $otb]));
Checks::true('...with the reason on the page', str_contains($admin->body, 'unpaid bill only') || str_contains($admin->body, 'Payments are recorded'), substr(preg_replace('/\s+/', ' ', strip_tags($admin->body)), 0, 160));

// Official receipt: the paid bill-code amounts are changed only by a user allowed to
$admin->get('water/views/generate_official_receipt.php?receipt_no=' . rawurlencode($rF));
Checks::true('the administrator can change the receipt amounts before printing', $admin->status === 200 && str_contains($admin->body, 'service-amount-input') && !preg_match('/class="service-amount-input"[^>]*readonly/s', $admin->body));
$cas->get('water/views/generate_official_receipt.php?receipt_no=' . rawurlencode($rF));
Checks::true('a cashier without the permission sees them read-only', $cas->status === 200 && preg_match('/class="service-amount-input"[^>]*readonly/s', $cas->body) === 1 && preg_match('/id="editTotalAmount"[^>]*readonly/s', $cas->body) === 1, $cas->status . ' ' . $cas->url);
DB::run("INSERT INTO role_special_permissions (role_id, perm_key, perm_value) VALUES (:r, 'water_receipt_amounts', '1')", ['r' => $cashierRole]);
$cas->get('water/views/generate_official_receipt.php?receipt_no=' . rawurlencode($rF));
Checks::true('...and can change them once the role is given the permission', $cas->status === 200 && !preg_match('/class="service-amount-input"[^>]*readonly/s', $cas->body));
DB::run("DELETE FROM role_special_permissions WHERE role_id = :r AND perm_key = 'water_receipt_amounts'", ['r' => $cashierRole]);

// Collection Summary over a period of dates and times
// the receipts of today (recorded today, for today): whole days count them by business date, times by the moment recorded
$recs = DB::all("SELECT receipt_no, payment_date AS at FROM payment_transactions
                  WHERE transaction_status = 'active' AND COALESCE(business_date, DATE(payment_date)) = :d AND DATE(payment_date) = :d2 ORDER BY at", ['d' => $today, 'd2' => $today]);
$inBody = fn(string $body) => count(array_filter($recs, fn($r) => str_contains($body, (string)$r['receipt_no'])));
$admin->get('index.php?p=rpt.water_collection_summary&dates=custom&from=' . $today . 'T00:00&to=' . $today . 'T23:59');
Checks::eq('Collection Summary: the whole day (00:00 to 23:59) lists every receipt of the day', count($recs), $inBody($admin->body));
Checks::true('...the From and To fields take a date and time', str_contains($admin->body, 'type="datetime-local" step="60" name="from"'));
$first = $recs ? strtotime((string)$recs[0]['at']) : time();
$admin->get('index.php?p=rpt.water_collection_summary&dates=custom&from=' . $today . 'T00:00&to=' . date('Y-m-d\TH:i', $first - 60));
Checks::eq('...a period ending before the first receipt\'s time lists none', 0, $inBody($admin->body));
$admin->get('index.php?p=rpt.water_collection_summary&dates=custom&from=' . date('Y-m-d\TH:i', $first) . '&to=' . $today . 'T23:59');
Checks::eq('...a period starting at its minute lists them all again', count($recs), $inBody($admin->body));
Checks::true('...and the receipts show their time', $recs && str_contains($admin->body, date('h:i A', $first)));
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== Fixed Share Capital Billing
Checks::section('7.5 Fixed Share Capital Billing: the member\'s fixed contribution, posted on its day with no journal entry, collected by the water cashier');
// the share capital product and a member with an open share capital account, the same person (party) as water account $C
$scProduct = (int)$q("SELECT id FROM sav_products WHERE product_type = 'share_capital' AND is_active = 1 ORDER BY id LIMIT 1");
if (!$scProduct) {
    $scProduct = (int)DB::insert('sav_products', ['code' => '03', 'name' => 'Paid Up Share Capital - Common', 'product_type' => 'share_capital', 'is_active' => 1, 'calendar_days' => 365,
        'liability_account_id' => (int)$q("SELECT id FROM accounts WHERE code = '3010'"), 'par_value' => '100', 'share_class' => 'common', 'min_deposit' => '100', 'allow_withdrawal' => 1]);
}
if (!(int)$q('SELECT COUNT(*) FROM coop_branches')) {
    DB::insert('coop_branches', ['code' => 'HO', 'name' => 'Head Office', 'address' => 'Head office', 'is_head_office' => 1, 'or_prefix' => 'HO', 'is_active' => 1]);
}
$partyC = (int)$q('SELECT party_id FROM water_accounts WHERE pkey = :p', ['p' => $C]);
$scMember = DB::tx(fn() => Members::save(['member_kind' => 'individual', 'last_name' => 'Bond', 'first_name' => 'James', 'middle_name' => '', 'suffix' => '',
    'branch_id' => (int)$q('SELECT id FROM coop_branches ORDER BY is_head_office DESC, id LIMIT 1'), 'member_type_id' => (int)$q("SELECT id FROM member_types WHERE code = 'REG'"),
    'birth_date' => '1980-04-13', 'gender' => 'M', 'civil_status' => 'married', 'nationality' => 'Filipino', 'res_street' => 'Mabini Street', 'res_barangay' => 'San Roque', 'res_city' => 'San Isidro',
    'res_province' => 'Nueva Ecija', 'occupation' => 'Driver', 'employment_type' => 'employed', 'membership_date' => '2024-01-15', 'pmes_date' => '2024-01-08', 'subscribed_shares' => 100,
    'par_value' => '100', 'allow_duplicate' => 1, 'link_party_id' => $partyC], [], null, 'coop.member'));
$_POST['waive_capital'] = '1';
Members::changeStatus($scMember, 'active', '2024-01-15', 'Approved by the Board (e2e)', 'BR-2024-01', 'coop.members');
unset($_POST['waive_capital']);
$scAcct = Savings::open($scMember, $scProduct, null, '2024-01-15', null, 'sav.accounts');
DB::run("UPDATE sav_accounts SET status = 'active' WHERE id = :a", ['a' => $scAcct]);
Checks::eq('the member is the same party as water account C', $partyC, (int)$q('SELECT party_id FROM members WHERE id = :m', ['m' => $scMember]));

$admin->get('water/views/share_capital_billing.php');
Checks::true('Water Billing > Billing > Fixed Share Capital Billing opens', $admin->status === 200 && str_contains($admin->body, 'Fixed Share Capital Billing') && !preg_match('/(Fatal error|Warning:|Notice:)/', $admin->body), $admin->status . ' ' . $admin->url);
Checks::true('...in the menu after One-Time Billing', (bool)preg_match('/one_time_billing\.php.*?share_capital_billing\.php/s', $admin->body));
Checks::true('...with the transaction code upon collection (CSD) and the class', str_contains($admin->body, 'name="txn_code"') && str_contains($admin->body, '>CSD Cash Savings Deposit<') && str_contains($admin->body, 'name="class_id"'));
Checks::true('...offering the member (an open share capital account)', str_contains($admin->body, 'Bond, James'));
$scToken = fn() => preg_match('/name="operation_token" value="([0-9a-f]+)"/', $admin->get('water/views/share_capital_billing.php')->body, $m) ? $m[1] : '';
$admin->post('water/process/saveShareCapitalBilling.php', ['csrf_token' => $admin->csrf(), 'operation_token' => $scToken(), 'action' => 'settings', 'txn_code' => 'CSD', 'class_id' => $classId]);
Checks::eq('the collection settings saved: CSD, the class', 'CSD/' . $classId, $q("SELECT setting_value FROM water_billing_settings WHERE setting_key = 'share_capital_txn_code'") . '/' . $q("SELECT setting_value FROM water_billing_settings WHERE setting_key = 'share_capital_class_id'"));
$txnsBefore = (int)$q('SELECT COUNT(*) FROM transactions');
$start = date('Y-m-01', strtotime($today . ' -1 month'));
$admin->post('water/process/saveShareCapitalBilling.php', ['csrf_token' => $admin->csrf(), 'operation_token' => $scToken(), 'action' => 'save', 'member_id' => $scMember, 'sav_account_id' => $scAcct,
    'frequency' => 'monthly', 'start_date' => $start, 'posting_day' => 1, 'amount' => '50']);
$plan = $row('SELECT * FROM share_capital_plans WHERE sav_account_id = :a', ['a' => $scAcct]);
Checks::true('James Bond on fixed billing: monthly, 50.00, posting day 1', $plan && $plan['frequency'] === 'monthly' && $plan['amount'] === '50.00' && (int)$plan['posting_day'] === 1, substr(preg_replace('/\s+/', ' ', strip_tags($admin->body)), 0, 300));
$scBills = DB::all('SELECT * FROM share_capital_bills WHERE plan_id = :p ORDER BY bill_date', ['p' => $plan['plan_id'] ?? 0]);
Checks::eq('the bills of last month and this month are posted at once', 2, count($scBills));
Checks::eq('...with NO journal entry', $txnsBefore, (int)$q('SELECT COUNT(*) FROM transactions'));
$admin->post('water/process/saveShareCapitalBilling.php', ['csrf_token' => $admin->csrf(), 'operation_token' => $scToken(), 'action' => 'save', 'member_id' => $scMember, 'sav_account_id' => $scAcct,
    'frequency' => 'monthly', 'start_date' => $start, 'posting_day' => 1, 'amount' => '50']);
Checks::eq('a second billing of the same account is refused', 1, (int)$q("SELECT COUNT(*) FROM share_capital_plans WHERE sav_account_id = :a AND status <> 'deleted'", ['a' => $scAcct]));
$admin->post('water/process/saveShareCapitalBilling.php', ['csrf_token' => $admin->csrf(), 'operation_token' => 'stale', 'action' => 'hold', 'plan_id' => $plan['plan_id'], 'reason' => 'x']);
Checks::eq('a stale form is refused (operation token)', 'active', (string)$q('SELECT status FROM share_capital_plans WHERE plan_id = :p', ['p' => $plan['plan_id']]));
$admin->post('water/process/saveShareCapitalBilling.php', ['csrf_token' => $admin->csrf(), 'operation_token' => $scToken(), 'action' => 'hold', 'plan_id' => $plan['plan_id'], 'reason' => 'Paused (e2e)']);
Checks::eq('Hold: the billing stops', 'on_hold', (string)$q('SELECT status FROM share_capital_plans WHERE plan_id = :p', ['p' => $plan['plan_id']]));
$admin->post('water/process/saveShareCapitalBilling.php', ['csrf_token' => $admin->csrf(), 'operation_token' => $scToken(), 'action' => 'resume', 'plan_id' => $plan['plan_id']]);
Checks::true('Resume: active again, the next bill on the next posting day', $q('SELECT status FROM share_capital_plans WHERE plan_id = :p', ['p' => $plan['plan_id']]) === 'active'
    && $q('SELECT next_bill_date FROM share_capital_plans WHERE plan_id = :p', ['p' => $plan['plan_id']]) === date('Y-m-01', strtotime(date('Y-m-01', strtotime($today)) . ' +1 month')));
$cas->get('water/views/share_capital_billing.php');
$casMay = (int)$q("SELECT COUNT(*) FROM role_page_access r JOIN pages p ON p.id = r.page_id WHERE p.page_key = 'water.share_capital_billing' AND r.role_id = :r AND r.allowed = 1", ['r' => $cashierRole]);
Checks::true('the page follows the rights of the roles (a cashier ' . ($casMay ? 'with' : 'without') . ' One-Time Billing)', $casMay ? $cas->status === 200 : ($cas->status === 403 || !str_contains($cas->url, 'share_capital_billing')), $cas->status . ' ' . $cas->url);

// the cashier: the bills are open items of water account C
$admin->get('water/process/searchAllReceivables.php?q=' . rawurlencode((string)$q('SELECT lastname FROM water_accounts WHERE pkey = :p', ['p' => $C])));
Checks::true('the cashier finds account C with its share capital bills among the open items', in_array($C, array_map(fn($r) => (int)$r['pkey'], (array)$admin->json), true));
$admin->get('water/process/getAllReceivables.php?member_id=' . $C);
$scItems = array_values(array_filter((array)$admin->json, fn($i) => ($i['db_type'] ?? '') === 'sharecap'));
Checks::eq('...two share capital bills listed at the cashier', 2, count($scItems));
$admin->postJson('water/process/processUnifiedPayment.php', ['member_id' => $C, 'items' => [['type' => 'sharecap', 'id' => (int)$scBills[0]['bill_id'], 'payment_amount' => 50]], 'tendered' => 50,
    'transaction_date' => $today, 'idempotency_key' => 'e2e' . bin2hex(random_bytes(10))] + $org);
$scRec = (string)($admin->json['receipt_no'] ?? '');
Checks::true('the cashier collects the first bill (50.00, under the product\'s minimum deposit)', ($admin->json['success'] ?? false) === true, $admin->json['error'] ?? substr($admin->body, 0, 200));
$col = $row('SELECT * FROM share_capital_collections WHERE receipt_no = :r', ['r' => $scRec]);
$sv = $row('SELECT * FROM sav_txns WHERE id = :i', ['i' => $col['sav_txn_id'] ?? 0]);
Checks::true('...a CSD deposit on the Savings Account Transaction, the receipt as OR, waiting for the passbook', $sv && $sv['txn_code'] === 'CSD' && $sv['credit'] === '50.00' && $sv['or_no'] === $scRec && (int)$sv['pb_printed'] === 0);
$lines = DB::all('SELECT a.code, l.debit, l.credit, l.class_id FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE l.txn_id = :t ORDER BY l.debit DESC', ['t' => $col['ledger_txn_id'] ?? 0]);
Checks::eq('...its journal entry: Dr the cashier\'s cash 50.00, Cr share capital 50.00, in the class of the page', [['11118', '50.00', '0.00', $classId], ['3010', '0.00', '50.00', $classId]],
    array_map(fn($l) => [$l['code'], $l['debit'], $l['credit'], (int)$l['class_id']], $lines));
Checks::eq('...the bill paid', 'paid', (string)$q('SELECT status FROM share_capital_bills WHERE bill_id = :b', ['b' => $scBills[0]['bill_id']]));
$admin->get('water/views/collection_receipt.php?receipt_no=' . rawurlencode($scRec));
Checks::true('the receipt prints FIXED SHARE CAPITAL 50.00', $admin->status === 200 && str_contains($admin->body, 'FIXED SHARE CAPITAL') && str_contains($admin->body, '50.00'));

// the collection reports
$admin->get('index.php?p=rpt.water_collection_summary&dates=custom&from=' . $today . '&to=' . $today);
Checks::true('Collection Summary (Summary): a Share capital column beside Bills paid', str_contains($admin->body, '>Share capital<') && str_contains($admin->body, '>Bills paid<') && str_contains($admin->body, $scRec));
Checks::true('...and the Report type drop-down (Summary, Detailed)', (bool)preg_match('/name="rtype".*?>Summary<.*?>Detailed</s', $admin->body));
$admin->get('index.php?p=rpt.water_collection_summary&dates=custom&from=' . $today . '&to=' . $today . '&rtype=detailed');
$heads = preg_match_all('/<th[^>]*>(.*?)<\/th>/s', $admin->body, $hm) ? array_map(fn($h) => trim(strip_tags($h)), $hm[1]) : [];
Checks::true('Collection Summary (Detailed): a column for each code name collected (' . implode(', ', array_slice(array_filter($heads, fn($h) => $h !== '' && strtoupper($h) === $h), 0, 8)) . ')',
    in_array('FIXED SHARE CAPITAL', $heads, true) && !in_array('Bills paid', $heads, true));
$detail = Report::get('water_collection_summary');
$saved = $_GET;
$_GET = ['dates' => 'custom', 'from' => $today, 'to' => $today, 'rtype' => 'detailed'];
$det = ($detail['run'])(Report::filters($detail));
$_GET = ['dates' => 'custom', 'from' => $today, 'to' => $today];
$sum = ($detail['run'])(Report::filters($detail));
$_GET = $saved;
Checks::eq('...the same total collected as the Summary', $sum['totals']['total'], $det['totals']['total']);
$codeCols = array_values(array_filter($det['columns'], fn($c) => ($c['type'] ?? '') === 'money' && !in_array($c['key'], ['penalty', 'compromise', 'total'], true)));
$bad = 0;
foreach ($det['rows'] as $r) {
    $s = 0.0;
    foreach ($codeCols as $c) {
        $s += (float)$r[$c['key']];
    }
    $bad += abs($s + (float)$r['penalty'] + (float)$r['compromise'] - (float)$r['total']) > 0.004 ? 1 : 0;
}
Checks::eq('...each receipt: its code names, penalty and compromise add up to its total (' . count($det['rows']) . ' receipts, ' . count($codeCols) . ' code names)', 0, $bad);

// the receipt corrected: the deposit taken back (ECSD), the bill open again
$admin->post('water/process/collectionCorrectionProcess.php', ['csrf_token' => $admin->csrf(), 'receipt_no' => $scRec, 'action' => 'error_correction', 'business_date' => $today, 'reason' => 'Wrong account keyed (e2e)'] + $org);
$col = $row('SELECT * FROM share_capital_collections WHERE receipt_no = :r', ['r' => $scRec]);
Checks::true('Collection Corrections reverses the receipt of share capital only', $col && $col['status'] === 'reversed' && $q('SELECT transaction_status FROM payment_transactions WHERE receipt_no = :r', ['r' => $scRec]) === 'reversed',
    substr(preg_replace('/\s+/', ' ', strip_tags($admin->body)), 0, 300));
Checks::eq('...ECSD takes the deposit back', 'ECSD/-50.00', $q('SELECT CONCAT(txn_code, \'/\', credit) FROM sav_txns WHERE id = :i', ['i' => $col['reversal_sav_txn_id'] ?? 0]));
Checks::eq('...the bill unpaid again', 'unpaid', (string)$q('SELECT status FROM share_capital_bills WHERE bill_id = :b', ['b' => $scBills[0]['bill_id']]));
$admin->post('water/process/saveShareCapitalBilling.php', ['csrf_token' => $admin->csrf(), 'operation_token' => $scToken(), 'action' => 'delete', 'plan_id' => $plan['plan_id'], 'reason' => 'End of the e2e test']);
Checks::eq('Delete: the billing deleted, its two unpaid bills cancelled', 'deleted/2', $q('SELECT status FROM share_capital_plans WHERE plan_id = :p', ['p' => $plan['plan_id']]) . '/'
    . $q("SELECT COUNT(*) FROM share_capital_bills WHERE plan_id = :p AND status = 'cancelled'", ['p' => $plan['plan_id']]));
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v14: Term (days), batch and the imports
Checks::section('7.6 Fixed Share Capital Billing: Term (days), Batch Share Capital Billing and its import; the import of One-Time Billing charges');
// members with an open share capital account, each the same party as a water account
$mkScMember = function (string $last, string $given, int $waterKey) use ($q, $scProduct) {
    $party = (int)$q('SELECT party_id FROM water_accounts WHERE pkey = :p', ['p' => $waterKey]);
    $m = DB::tx(fn() => Members::save(['member_kind' => 'individual', 'last_name' => $last, 'first_name' => $given, 'middle_name' => '', 'suffix' => '',
        'branch_id' => (int)$q('SELECT id FROM coop_branches ORDER BY is_head_office DESC, id LIMIT 1'), 'member_type_id' => (int)$q("SELECT id FROM member_types WHERE code = 'REG'"),
        'birth_date' => '1982-06-0' . rand(1, 9), 'gender' => 'M', 'civil_status' => 'married', 'nationality' => 'Filipino', 'res_street' => 'Rizal Street', 'res_barangay' => 'San Roque',
        'res_city' => 'San Isidro', 'res_province' => 'Nueva Ecija', 'occupation' => 'Farmer', 'employment_type' => 'self_employed', 'membership_date' => '2024-02-01',
        'pmes_date' => '2024-01-20', 'subscribed_shares' => 50, 'par_value' => '100', 'allow_duplicate' => 1, 'link_party_id' => $party], [], null, 'coop.member'));
    $_POST['waive_capital'] = '1';
    Members::changeStatus($m, 'active', '2024-02-01', 'Approved (e2e)', 'BR-2024-02', 'coop.members');
    unset($_POST['waive_capital']);
    $acct = Savings::open($m, $scProduct, null, '2024-02-01', null, 'sav.accounts');
    DB::run("UPDATE sav_accounts SET status = 'active' WHERE id = :a", ['a' => $acct]);
    return ['member' => $m, 'acct' => $acct, 'no' => (string)$q('SELECT account_no FROM sav_accounts WHERE id = :a', ['a' => $acct]), 'water' => $waterKey];
};
$m1 = $mkScMember('Jordan', 'Michael', $D);
$m2 = $mkScMember('Curry', 'Stephen', $E);
$m3 = $mkScMember('Pippen', 'Scottie', $F);
$m4 = $mkScMember('Rodman', 'Dennis', $A);
$mFirst = date('Y-m-01', strtotime($today));
// Term (days) on Add member
$admin->post('water/process/saveShareCapitalBilling.php', ['csrf_token' => $admin->csrf(), 'operation_token' => $scToken(), 'action' => 'save', 'member_id' => $m1['member'], 'sav_account_id' => $m1['acct'],
    'frequency' => 'monthly', 'start_date' => $mFirst, 'posting_day' => 1, 'amount' => '40', 'term_days' => '10']);
$p1 = $row('SELECT * FROM share_capital_plans WHERE sav_account_id = :a', ['a' => $m1['acct']]);
$b1 = $row('SELECT * FROM share_capital_bills WHERE plan_id = :p ORDER BY bill_date LIMIT 1', ['p' => $p1['plan_id'] ?? 0]);
Checks::true('Add member with Term (days) 10: the bill of the 1st is due on the 11th', $p1 && (int)$p1['term_days'] === 10 && $b1 && $b1['due_date'] === date('Y-m-d', strtotime($mFirst . ' +10 days')),
    ($b1['due_date'] ?? '-') . ' ' . substr(preg_replace('/\s+/', ' ', strip_tags($admin->body)), 0, 200));
$admin->get('water/process/getAllReceivables.php?member_id=' . $D);
$sc = array_values(array_filter((array)$admin->json, fn($i) => ($i['db_type'] ?? '') === 'sharecap'));
Checks::eq('the cashier shows its due date', date('Y-m-d', strtotime($mFirst . ' +10 days')), (string)($sc[0]['sc_due_date'] ?? ''));
$admin->postJson('water/process/processUnifiedPayment.php', ['member_id' => $D, 'items' => [['type' => 'sharecap', 'id' => (int)$b1['bill_id'], 'payment_amount' => 40]], 'tendered' => 40,
    'transaction_date' => $today, 'idempotency_key' => 'e2e' . bin2hex(random_bytes(10))] + $org);
Checks::true('...and collects it', ($admin->json['success'] ?? false) === true, $admin->json['error'] ?? substr($admin->body, 0, 200));
// Batch Share Capital Billing: two members, the same amount, frequency, start date, posting day and term
$admin->get('water/views/share_capital_billing.php');
Checks::true('the page offers Batch billing and Import, and the Term (days) field', str_contains($admin->body, 'Batch Share Capital Billing') && str_contains($admin->body, 'share_capital_import.php') && str_contains($admin->body, 'name="term_days"'));
$admin->post('water/process/saveShareCapitalBilling.php', ['csrf_token' => $admin->csrf(), 'operation_token' => $scToken(), 'action' => 'batch', 'accounts_json' => json_encode([$m2['acct'], $m3['acct']]),
    'amount' => '25', 'frequency' => 'monthly', 'start_date' => $mFirst, 'posting_day' => 1, 'term_days' => '5']);
$batch = DB::all('SELECT * FROM share_capital_plans WHERE sav_account_id IN (:a, :b) ORDER BY plan_id', ['a' => $m2['acct'], 'b' => $m3['acct']]);
Checks::true('Batch billing: both members on fixed billing, 25.00 monthly, term 5, one batch number', count($batch) === 2 && $batch[0]['batch_no'] && $batch[0]['batch_no'] === $batch[1]['batch_no']
    && $batch[0]['amount'] === '25.00' && (int)$batch[1]['term_days'] === 5, substr(preg_replace('/\s+/', ' ', strip_tags($admin->body)), 0, 200));
Checks::eq('...their bills of the 1st posted, due on the 6th', 2, (int)$q('SELECT COUNT(*) FROM share_capital_bills WHERE plan_id IN (' . implode(',', array_map(fn($p) => (int)$p['plan_id'], $batch) ?: [0]) . ') AND due_date = :d',
    ['d' => date('Y-m-d', strtotime($mFirst . ' +5 days'))]));
// the import of Batch Share Capital Billing
$upload = function (Browser $b, string $path, array $fields, string $file, string $type = 'text/csv') {
    $ch = $b->handle('POST', $path, [], false, ['X-CSRF-Token: ' . $b->csrf(), 'X-Requested-With: XMLHttpRequest', 'Accept: application/json']);
    curl_setopt($ch, CURLOPT_POSTFIELDS, $fields + ['csrf_token' => $b->csrf(), 'file' => new CURLFile($file, $type, basename($file))]);
    return $b->finish($ch, curl_exec($ch));
};
$admin->get('water/views/share_capital_import.php');
Checks::true('Import Batch Share Capital Billing opens (the rights of Fixed Share Capital Billing)', $admin->status === 200 && str_contains($admin->body, 'Import Batch Share Capital Billing') && !preg_match('/(Fatal error|Warning:|Notice:)/', $admin->body));
$tpl = $admin->get('water/process/shareCapitalImport.php?action=template&format=csv')->body;
Checks::true('...its CSV template (the columns and example lines)', str_starts_with(ltrim($tpl, "\xEF\xBB\xBF"), 'account_no,member_name,amount,frequency,start_date,posting_day,term_days'));
$xl = $admin->get('water/process/shareCapitalImport.php?action=template&format=xlsx')->body;
Checks::true('...and its Excel template', str_starts_with($xl, 'PK'));
$csv = sys_get_temp_dir() . '/e2e_scimp_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($csv, "Share Capital Account,Member Name,Amount,Term\n" . ltrim($m4['no'], '0') . ",\"Rodman, Dennis\",30,OPEN\n" . $m2['no'] . ",Curry Stephen,30,\n99999999999,Nobody,30,\n");
$imp = $upload($admin, 'water/process/shareCapitalImport.php', ['action' => 'read', 'frequency' => 'monthly', 'start_date' => $mFirst, 'posting_day' => '1', 'term_days' => '3'], $csv);
$lines = array_column((array)($admin->json['rows'] ?? []), null, 'line');
Checks::true('the file read for review: 3 lines, 2 with a problem (already on fixed billing; no such account), the leading zero lost in a spreadsheet found again',
    count($lines) === 3 && ($admin->json['bad'] ?? -1) === 2 && !($lines[2]['errors'] ?? ['x']) && str_contains(implode(' ', $lines[3]['errors'] ?? []), 'already on fixed billing'), substr($admin->body, 0, 400));
$keep = [['_line' => 2, 'account_no' => ltrim($m4['no'], '0'), 'member_name' => 'Rodman, Dennis', 'amount' => '30', 'frequency' => '', 'start_date' => '', 'posting_day' => '', 'term_days' => 'OPEN']];
$defaults = ['frequency' => 'monthly', 'start_date' => $mFirst, 'posting_day' => '1', 'term_days' => '3', 'amount' => ''];
$admin->postJson('water/process/shareCapitalImport.php', ['action' => 'check', 'rows' => $keep, 'defaults' => $defaults]);
Checks::eq('...the lines in red removed: checked again, none with a problem', 0, (int)($admin->json['bad'] ?? -1));
$admin->postJson('water/process/shareCapitalImport.php', ['action' => 'post', 'rows' => $keep, 'defaults' => $defaults, 'operation_token' => 'stale', 'file' => 'test.csv']);
Checks::true('...posting with a stale form is refused', ($admin->json['success'] ?? true) === false);
$impToken = preg_match('/token: "([0-9a-f]+)"/', $admin->get('water/views/share_capital_import.php')->body, $mm) ? $mm[1] : '';
$admin->postJson('water/process/shareCapitalImport.php', ['action' => 'post', 'rows' => $keep, 'defaults' => $defaults, 'operation_token' => $impToken, 'file' => 'test.csv']);
$p4 = $row('SELECT * FROM share_capital_plans WHERE sav_account_id = :a', ['a' => $m4['acct']]);
Checks::true('...posted: Rodman on fixed billing, 30.00 from the file, monthly from the form, no due date (OPEN), an import batch number', ($admin->json['success'] ?? false) === true && $p4 && $p4['amount'] === '30.00'
    && $p4['term_days'] === null && str_starts_with((string)$p4['batch_no'], 'SCI-'), $admin->json['error'] ?? substr($admin->body, 0, 200));
// the import of One-Time Billing charges
$admin->get('water/views/one_time_billing.php');
Checks::true('One-Time Billing offers Import Charges', str_contains($admin->body, 'one_time_billing_import.php'));
$admin->get('water/views/one_time_billing_import.php');
Checks::true('Import One-Time Charges opens', $admin->status === 200 && str_contains($admin->body, 'Import One-Time Charges') && !preg_match('/(Fatal error|Warning:|Notice:)/', $admin->body));
$acctNo = fn(int $k) => (string)($q('SELECT account_number FROM water_accounts WHERE pkey = :p', ['p' => $k]) ?: $k);
$stockBefore = (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = (SELECT item_id FROM bill_codes WHERE code_id = :c)', ['c' => $meterCode]);
$csv2 = sys_get_temp_dir() . '/e2e_otbimp_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($csv2, "Account,Charge Category,Amount,Qty,Term\n" . $acctNo($A) . ",MEMBERSHIP FEE,75.25,,\n" . $acctNo($B) . ",membership fee,,,OPEN\n" . $acctNo($C) . ",WATER METER,,1,30\n"
    . $acctNo($D) . ",WATER BILL,100,,\n" . $acctNo($E) . ",WATER METER,,9999,\n");
$billsBefore = (int)$q('SELECT COUNT(*) FROM one_time_bills');
$upload($admin, 'water/process/oneTimeBillImport.php', ['action' => 'read', 'bill_date' => $today, 'term_days' => '15', 'class_id' => (string)$classId], $csv2);
$lines = array_column((array)($admin->json['rows'] ?? []), null, 'line');
Checks::true('the charges read for review: 5 lines, the water bill\'s code and a quantity above the stock in red', count($lines) === 5 && ($admin->json['bad'] ?? -1) === 2
    && str_contains(implode(' ', $lines[5]['errors'] ?? []), 'water bill') && str_contains(implode(' ', $lines[6]['errors'] ?? []), 'Not enough stock'),
    json_encode(['bad' => $admin->json['bad'] ?? null] + array_map(fn($l) => $l['errors'], $lines)));
Checks::eq('...a blank amount takes the price of the bill code (MEMBERSHIP FEE 50.00), a material its price times the quantity', [75.25, 50.0, 1200.0],
    [(float)($lines[2]['figure'] ?? 0), (float)($lines[3]['figure'] ?? 0), (float)($lines[4]['figure'] ?? 0)]);
$keep2 = [];
foreach ([2, 3, 4] as $l) {
    $keep2[] = ['_line' => $l] + $lines[$l]['values'];
}
$otbDefaults = ['bill_date' => $today, 'term_days' => '15', 'class_id' => (string)$classId, 'charge_code' => '', 'amount' => ''];
$otbToken = preg_match('/token: "([0-9a-f]+)"/', $admin->get('water/views/one_time_billing_import.php')->body, $mm) ? $mm[1] : '';
$admin->postJson('water/process/oneTimeBillImport.php', ['action' => 'post', 'rows' => $keep2, 'defaults' => $otbDefaults, 'operation_token' => $otbToken, 'file' => 'charges.csv']);
Checks::true('Issue bills: the three good lines issued', ($admin->json['success'] ?? false) === true, $admin->json['error'] ?? substr($admin->body, 0, 300));
$new = DB::all('SELECT * FROM one_time_bills ORDER BY bill_id DESC LIMIT 3');
Checks::eq('...three one-time bills', $billsBefore + 3, (int)$q('SELECT COUNT(*) FROM one_time_bills'));
$byMember = array_column($new, null, 'member_id');
Checks::true('...each with its amount and due date (15 days, OPEN, 30 days)', isset($byMember[$A], $byMember[$B], $byMember[$C]) && $byMember[$A]['total_amount'] === '75.25'
    && $byMember[$A]['due_date'] === date('Y-m-d', strtotime($today . ' +15 days')) && $byMember[$B]['due_date'] === null && $byMember[$C]['due_date'] === date('Y-m-d', strtotime($today . ' +30 days')));
$posted = 0;
foreach ($new as $b) {
    $w = $row("SELECT w.*, t.total FROM water_postings w JOIN transactions t ON t.id = w.txn_id WHERE w.source_type = 'one_time_bill' AND w.source_id = :s AND w.status = 'posted' ORDER BY w.id LIMIT 1", ['s' => (string)$b['bill_id']]);
    $posted += $w && $money($w['total']) === $money($b['total_amount']) && $txnBalanced((int)$w['txn_id']) ? 1 : 0;
}
Checks::eq('...each with its invoice on the ledger (balanced, for its amount)', 3, $posted);
Checks::eq('...the water meter out of stock (1)', $stockBefore - 1, (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = (SELECT item_id FROM bill_codes WHERE code_id = :c)', ['c' => $meterCode]));
$admin->postJson('water/process/oneTimeBillImport.php', ['action' => 'post', 'rows' => $keep2, 'defaults' => $otbDefaults, 'operation_token' => $otbToken, 'file' => 'charges.csv']);
Checks::true('...posting the same review again is refused (the form was used)', ($admin->json['success'] ?? true) === false && (int)$q('SELECT COUNT(*) FROM one_time_bills') === $billsBefore + 3);
$admin->postJson('water/process/oneTimeBillImport.php', ['action' => 'check', 'rows' => $keep2, 'defaults' => ['class_id' => ''] + $otbDefaults]);
Checks::true('no class chosen: said above the lines while checking, before anything is posted', str_contains(implode(' ', (array)($admin->json['general'] ?? [])), 'class'), substr($admin->body, 0, 300));
$postMax = (function (string $v) { $n = (float)$v; $u = strtoupper(substr(trim($v), -1)); return (int)($n * ($u === 'G' ? 1073741824 : ($u === 'M' ? 1048576 : ($u === 'K' ? 1024 : 1)))); })((string)ini_get('post_max_size'));
if ($postMax > 0 && $postMax < 64 * 1048576) {
    $huge = sys_get_temp_dir() . '/e2e_big_' . bin2hex(random_bytes(4)) . '.csv';
    $fh = fopen($huge, 'w');
    fwrite($fh, "account_no,amount\n");
    $line = str_repeat('1', 60) . ",1\n";
    for ($i = 0, $n = intdiv($postMax, strlen($line)) + 20000; $i < $n; $i++) {
        fwrite($fh, $line);
    }
    fclose($fh);
    $upload($admin, 'water/process/shareCapitalImport.php', ['action' => 'read'], $huge);
    Checks::true('a file larger than the server takes (' . ini_get('post_max_size') . ') is said to be too large', ($admin->json['success'] ?? true) === false && str_contains((string)($admin->json['error'] ?? ''), 'larger than'), substr($admin->body, 0, 200));
    @unlink($huge);
}
$cas->get('water/views/one_time_billing_import.php');
$casOtb = (int)$q("SELECT COUNT(*) FROM role_page_access r JOIN pages p ON p.id = r.page_id WHERE p.page_key = 'water.one_time_billing' AND r.role_id = :r AND r.allowed = 1", ['r' => $cashierRole]);
Checks::true('the import pages follow the rights of their page (a cashier ' . ($casOtb ? 'with' : 'without') . ' One-Time Billing)', $casOtb ? $cas->status === 200 : ($cas->status === 403 || !str_contains($cas->url, 'one_time_billing_import')), $cas->status . ' ' . $cas->url);
@unlink($csv);
@unlink($csv2);
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v15: the joint account / institution form
Checks::section('7.7 Members: the joint account and institution form in the format of the former program');
$admin->get('index.php?p=coop.member&kind=joint');
$jb = $admin->body;
Checks::true('New member > Joint account opens on Joint/Institution Details and Membership Information', $admin->status === 200 && str_contains($jb, '>Joint/Institution Details<') && str_contains($jb, '>Membership Information<')
    && !preg_match('/(Fatal error|Warning:|Notice:)/', $jb), $admin->status . ' ' . $admin->url);
Checks::true('...Family and beneficiaries, Financial and Loan and savings grouping are not its tabs', (bool)preg_match('/<li class="nav-item" data-kinds="individual" hidden>.*?Family and beneficiaries/s', $jb)
    && substr_count($jb, 'data-kinds="individual" hidden') === 3);
Checks::true('...NEW ASSOCIATE - JOINT, the membership name, the representatives, the addresses and the contact list', str_contains($jb, '>NEW<') && str_contains($jb, 'ASSOCIATE - JOINT')
    && str_contains($jb, '>Membership name<') && str_contains($jb, 'Authorized representative name') && str_contains($jb, 'name="j_off_street"') && str_contains($jb, 'id="gJContacts"'));
$pbPeek = preg_match('/data-pb-get="([^"]+)"/', $jb, $mm) ? $mm[1] : '';
Checks::true('...and Get passbook number (' . $pbPeek . ')', $pbPeek !== '');
$jType = (int)$q("SELECT id FROM member_types WHERE member_kind = 'joint' AND is_active = 1 ORDER BY sort_order, id LIMIT 1");
$branch = (int)$q('SELECT id FROM coop_branches ORDER BY is_head_office DESC, id LIMIT 1');
$admin->post('index.php?p=coop.member', ['_csrf' => $admin->csrf(), 'action' => 'save', 'member_kind' => 'joint', 'member_no' => '', 'institution_name' => 'Garcia, Lorna or Ben or Mia',
    'representatives_sent' => '1', 'representatives' => ['e0' => ['name' => 'Lorna Garcia', 'position' => 'Wife', 'rep_member_id' => ''], 'e1' => ['name' => 'Ben Garcia', 'position' => 'Husband', 'rep_member_id' => ''],
        'e2' => ['name' => 'Mia Garcia', 'position' => 'Daughter', 'rep_member_id' => '']],
    'j_res_house' => '7', 'j_res_street' => 'Luna Street', 'j_res_barangay' => 'San Roque', 'j_res_city' => 'San Isidro', 'j_res_province' => 'Nueva Ecija', 'j_res_postal' => '3106',
    'j_off_street' => 'Market Road', 'j_off_city' => 'Cabanatuan', 'j_contacts_sent' => '1', 'j_contacts' => ['e0' => ['contact_type' => 'mobile', 'country_code' => '63', 'area_code' => '', 'number' => '09181112222', 'is_primary' => '1']],
    'j_email' => 'garcia@example.com', 'j_branch_id' => $branch, 'j_member_type_id' => $jType, 'j_membership_date' => $today, 'j_pmes_date' => $today, 'j_subscribed_shares' => '5', 'j_par_value' => '100',
    'j_passbook_no' => $pbPeek, 'j_passbook_series' => '1', 'j_passbook_peek' => $pbPeek, 'j_alert_note' => 'Two representatives sign each withdrawal',
    // what an individual's boxes would send is not read for a joint account
    'last_name' => 'Ignored', 'first_name' => 'Name', 'res_street' => 'Individual street', 'dependents_sent' => '1', 'dependents' => ['e0' => ['first_name' => 'Ignored']], 'allow_duplicate' => '1']);
$jm = $row("SELECT * FROM members WHERE institution_name = 'Garcia, Lorna or Ben or Mia' ORDER BY id DESC LIMIT 1");
Checks::true('Add member: a joint account, an applicant, its name the membership name, Associate - Joint', $jm && $jm['member_kind'] === 'joint' && $jm['full_name'] === 'Garcia, Lorna or Ben or Mia'
    && $jm['status'] === 'applicant' && (int)$jm['member_type_id'] === $jType, substr(preg_replace('/\s+/', ' ', strip_tags($admin->body)), 0, 300));
Checks::eq('...its representatives with their relation', ['Lorna Garcia (Wife)', 'Ben Garcia (Husband)', 'Mia Garcia (Daughter)'],
    DB::column("SELECT CONCAT(name, ' (', position, ')') FROM member_representatives WHERE member_id = :m ORDER BY id", ['m' => $jm['id'] ?? 0]));
Checks::eq('...the joint boxes saved (the individual\'s ignored): address, office, contact list, passbook from the series, alert', ['', 'Luna Street', 'Market Road', '09181112222', $pbPeek, 'Two representatives sign each withdrawal', 0],
    [(string)$jm['last_name'], $jm['res_street'], $jm['off_street'], $jm['mobile'], $jm['passbook_no'], $jm['alert_note'], (int)$q('SELECT COUNT(*) FROM member_dependents WHERE member_id = :m', ['m' => $jm['id']])]);
$admin->get('index.php?p=coop.member&id=' . $jm['id']);
Checks::true('...opened again on its own form: Member ID, APPLICANT, ASSOCIATE - JOINT', str_contains($admin->body, '>Joint/Institution Details<') && str_contains($admin->body, 'APPLICANT')
    && str_contains($admin->body, 'ASSOCIATE - JOINT') && str_contains($admin->body, 'value="Garcia, Lorna or Ben or Mia"'));
$admin->post('index.php?p=coop.member&id=' . $jm['id'], ['_csrf' => $admin->csrf(), 'action' => 'save', 'member_kind' => 'joint', 'institution_name' => 'Garcia, Lorna or Ben or Mia',
    'representatives_sent' => '1', 'representatives' => ['e0' => ['name' => 'Lorna Garcia', 'position' => 'Wife', 'rep_member_id' => '']], 'j_res_street' => 'Luna Street', 'j_branch_id' => $branch,
    'j_member_type_id' => $jType, 'j_passbook_no' => $pbPeek]);
Checks::eq('...a passbook number kept on a save; the representatives changed', [$pbPeek, 1], [(string)$q('SELECT passbook_no FROM members WHERE id = :m', ['m' => $jm['id']]),
    (int)$q('SELECT COUNT(*) FROM member_representatives WHERE member_id = :m', ['m' => $jm['id']])]);
// a refused save shows the joint boxes as typed; a member type of another kind is refused
$regType = (int)$q("SELECT id FROM member_types WHERE member_kind = 'individual' AND is_active = 1 ORDER BY id LIMIT 1");
$admin->post('index.php?p=coop.member', ['_csrf' => $admin->csrf(), 'action' => 'save', 'member_kind' => 'institutional', 'institution_name' => 'Pantabangan Rural Health Unit',
    'representatives_sent' => '1', 'representatives' => ['e0' => ['name' => 'Rosa Dizon', 'position' => 'Chief', 'rep_member_id' => '']], 'j_res_street' => 'Health Center Road', 'j_off_city' => 'Pantabangan',
    'j_email' => 'not-an-email@', 'j_branch_id' => $branch, 'j_member_type_id' => $jType, 'j_alert_note' => 'Typed before the error', 'allow_duplicate' => '1']);
Checks::true('a refused save (an e-mail that is not valid) shows the joint boxes as typed', str_contains($admin->body, 'The e-mail address is not valid') && str_contains($admin->body, 'value="Health Center Road"')
    && str_contains($admin->body, 'value="Pantabangan"') && str_contains($admin->body, 'value="Typed before the error"') && str_contains($admin->body, '>Joint/Institution Details<'));
$admin->post('index.php?p=coop.member', ['_csrf' => $admin->csrf(), 'action' => 'save', 'member_kind' => 'institutional', 'institution_name' => 'Pantabangan Rural Health Unit',
    'representatives_sent' => '1', 'j_branch_id' => $branch, 'j_member_type_id' => $regType, 'allow_duplicate' => '1']);
Checks::true('an institution with a member type of individuals is refused', str_contains($admin->body, 'Choose a member type of an institution')
    && !(int)$q("SELECT COUNT(*) FROM members WHERE institution_name = 'Pantabangan Rural Health Unit'"), substr(preg_replace('/\s+/', ' ', strip_tags($admin->body)), 0, 200));
$admin->get('index.php?p=coop.member&kind=institutional');
Checks::true('New member > Institution: NEW ASSOCIATE - INSTITUTIONAL', str_contains($admin->body, 'ASSOCIATE - INSTITUTIONAL') && str_contains($admin->body, '>Joint/Institution Details<'));
$admin->get('index.php?p=coop.member');
Checks::true('an individual keeps Personal, Family and beneficiaries, Financial, Membership and Loan and savings grouping', str_contains($admin->body, '>Family and beneficiaries<')
    && str_contains($admin->body, '>Loan and savings grouping<') && substr_count($admin->body, 'data-kinds="individual" hidden') === 0);

// ======================================================================================== an account with no first name
Checks::section('7.8 Water-service accounts with no first name (organizations, joint accounts, institutions): their name and account number on every list');
// an active organization account with a working tariff, given a reading of the open period
$org = null;
foreach (DB::column("SELECT pkey FROM water_accounts WHERE status = 'A' AND connection_status = 'active' AND rc_id IS NOT NULL AND (firstname IS NULL OR firstname = '')
                      AND lastname <> '' AND account_number <> CAST(pkey AS CHAR) ORDER BY pkey LIMIT 60") as $id) {
    try {
        if ((float)compute_water_billing_details(DB::pdo(), (int)$id, 12, true)['amount_due'] > 0) {
            $org = $row('SELECT pkey AS member_id, account_number, lastname FROM water_accounts WHERE pkey = :p', ['p' => $id]) + ['period_id' => $pid];
            break;
        }
    } catch (Throwable $e) {
    }
}
Checks::true('the former water database has accounts with no first name (' . (int)$q("SELECT COUNT(*) FROM water_accounts WHERE firstname IS NULL OR firstname = ''") . '), one with a working tariff: ' . ($org['lastname'] ?? '-'), (bool)$org);
if ($org) {
    $admin->postJson('water/process/saveIndividualReading.php', ['period_id' => $pid, 'member_id' => (int)$org['member_id'], 'pres_reading' => 12]);
    Checks::true('...a reading saved for it', ($admin->json['success'] ?? false) === true, $admin->json['error'] ?? substr($admin->body, 0, 200));
}
if ($org) {
    $admin->get('water/process/getPeriodReadings.php?period_id=' . $org['period_id']);
    $hit = array_values(array_filter((array)($admin->json['readings'] ?? []), fn($r) => (int)$r['member_id'] === (int)$org['member_id']));
    Checks::eq('Reading Entry, Recorded Readings: the name and the account number (not "—" and the ID)', [$org['lastname'], $org['account_number']], [(string)($hit[0]['full_name'] ?? ''), (string)($hit[0]['account_number'] ?? '')]);
    $admin->get('water/process/getReadingHistory.php?context=reading_history&q=' . rawurlencode($org['account_number']));
    $hit = array_values(array_filter((array)($admin->json['readings'] ?? []), fn($r) => (int)$r['member_id'] === (int)$org['member_id']));
    Checks::true('Reading History: found by its account number, with its name', $hit && $hit[0]['full_name'] === $org['lastname'] && (string)$hit[0]['account_number'] === (string)$org['account_number'], substr($admin->body, 0, 200));
    $admin->get('water/process/searchAllReceivables.php?q=' . rawurlencode(mb_substr($org['lastname'], 0, 12)));
    $hit = array_values(array_filter((array)$admin->json, fn($r) => (int)$r['pkey'] === (int)$org['member_id']));
    Checks::true('Collections (Cashier) search: its name', !$hit || $hit[0]['full_name'] === $org['lastname'], json_encode($hit[0] ?? null));
    // the reading was only for these lists: deleted on Reading Entry (an unposted reading, version 46), so the period closes as before
    Checks::section('v46 Reading Entry: an unposted reading edited or deleted; a posted one locked');
    $rid = (int)$q('SELECT reading_id FROM bill_readings WHERE member_id = :m AND period_id = :p AND is_billed = 0', ['m' => (int)$org['member_id'], 'p' => $pid]);
    $admin->get('water/process/getPeriodReadings.php?period_id=' . $pid);
    $byId = array_column((array)($admin->json['readings'] ?? []), null, 'reading_id');
    Checks::true('Recorded Readings: the unposted reading can be edited and deleted', !empty($byId[$rid]['draft_editable']), json_encode($byId[$rid] ?? null));
    $postedRid = (int)$q('SELECT reading_id FROM bill_readings WHERE period_id = :p AND is_billed = 1 ORDER BY reading_id LIMIT 1', ['p' => $pid]);
    Checks::true('...a posted reading is locked, with the reason', $postedRid && empty($byId[$postedRid]['draft_editable']) && (string)($byId[$postedRid]['lock_reason'] ?? '') !== '', json_encode($byId[$postedRid] ?? null));
    $admin->postJson('water/process/saveIndividualReading.php', ['period_id' => $pid, 'member_id' => (int)$org['member_id'], 'pres_reading' => 15, 'reading_id' => $rid]);
    Checks::eq('Edit: the unposted reading is saved again with the new present reading', 15, (int)$q('SELECT pres_reading FROM bill_readings WHERE reading_id = :r', ['r' => $rid]));
    $nc = new Browser($base, 'nocsrf46');
    $nc->login('admin', $PASS2);
    $ch = $nc->handle('POST', 'water/process/deleteReading.php', ['period_id' => $pid, 'reading_id' => $rid, 'reason' => 'No token sent'], true);
    $nc->finish($ch, curl_exec($ch));
    Checks::eq('Delete without the security token is refused (403)', 403, $nc->status);
    $admin->postJson('water/process/deleteReading.php', ['period_id' => $pid, 'reading_id' => $rid, 'reason' => 'bad']);
    Checks::true('Delete needs a reason of at least 5 characters', ($admin->json['success'] ?? true) === false && str_contains((string)($admin->json['message'] ?? ''), '5 characters'), $admin->body);
    $admin->postJson('water/process/deleteReading.php', ['period_id' => $pid, 'reading_id' => $postedRid, 'reason' => 'Trying a posted reading']);
    Checks::true('a posted reading cannot be deleted', ($admin->json['success'] ?? true) === false && (int)$q('SELECT COUNT(*) FROM bill_readings WHERE reading_id = :r', ['r' => $postedRid]) === 1, $admin->body);
    $cas->postJson('water/process/deleteReading.php', ['period_id' => $pid, 'reading_id' => $rid, 'reason' => 'A cashier tries']);
    Checks::eq('a cashier (no Delete right on Reading Entry) is refused (403)', 403, $cas->status);
    $admin->postJson('water/process/deleteReading.php', ['period_id' => $pid, 'reading_id' => $rid, 'reason' => 'Only for the list checks']);
    Checks::true('Delete: the unposted reading is deleted', ($admin->json['success'] ?? false) === true && !(int)$q('SELECT COUNT(*) FROM bill_readings WHERE reading_id = :r', ['r' => $rid]), $admin->body);
    Checks::true('...with its reason in the audit log', str_contains((string)$q("SELECT details FROM water_audit_logs WHERE action = 'DELETE_METER_READING' AND record_id = :r ORDER BY log_id DESC LIMIT 1", ['r' => (string)$rid]), 'Only for the list checks'));
}

// ======================================================================================== workbook v16 (version 46)
Checks::section('v46 Regular - Joint, address sub-groups, incremental searching, pre-printed receipts');
$admin->get('index.php?p=coop.member&kind=joint');
Checks::true('New member > Joint account: the Type list offers Regular - Joint beside Associate - Joint', str_contains($admin->body, '>Regular - Joint<') && str_contains($admin->body, '>Associate - Joint<'));
foreach (['water/views/address_subgroups.php' => 'Address Sub-groups', 'water/views/receipt_layouts.php' => 'Receipt Layout Setup', 'water/views/receipt_layouts.php?kind=official' => 'Official receipt'] as $path => $needle) {
    $admin->get($path);
    Checks::true("$path opens", $admin->status === 200 && str_contains($admin->body, $needle), $admin->status . ' ' . $admin->url);
}
$admin->get('water/views/settings.php');
Checks::true('Water Settings links the two new pages', str_contains($admin->body, 'receipt_layouts.php') && str_contains($admin->body, 'address_subgroups.php'));
// the address sub-groups over their endpoint
$sg = 'water/process/addressSubgroups.php';
$admin->get($sg . '?action=list');
Checks::true('Address sub-groups: the list', ($admin->json['success'] ?? false) === true && is_array($admin->json['rows'] ?? null), substr($admin->body, 0, 200));
$name = 'E2E Purok ' . substr(bin2hex(random_bytes(3)), 0, 5);
$admin->postJson($sg, ['action' => 'save', 'name' => $name, 'sort_order' => 7, 'is_active' => true, 'page_key' => 'water.address_subgroups']);
$sgRow = array_values(array_filter((array)($admin->json['rows'] ?? []), fn($r) => $r['name'] === $name))[0] ?? null;
Checks::true('...added', ($admin->json['success'] ?? false) === true && $sgRow !== null, substr($admin->body, 0, 200));
$admin->postJson($sg, ['action' => 'save', 'name' => strtoupper($name), 'sort_order' => 1, 'is_active' => true, 'page_key' => 'water.address_subgroups']);
Checks::true('...the same name again is refused', ($admin->json['success'] ?? true) === false && str_contains((string)($admin->json['error'] ?? ''), 'already'), substr($admin->body, 0, 200));
$acct = (int)$q("SELECT pkey FROM water_accounts WHERE status = 'A' ORDER BY pkey LIMIT 1");
DB::run('UPDATE water_accounts SET address_subgroup = :n WHERE pkey = :k', ['n' => $name, 'k' => $acct]);
$admin->postJson($sg, ['action' => 'save', 'id' => $sgRow['id'] ?? 0, 'name' => $name . ' B', 'sort_order' => 7, 'is_active' => true, 'page_key' => 'water.address_subgroups']);
Checks::eq('...renamed, on the water-service account that has it', $name . ' B', (string)$q('SELECT address_subgroup FROM water_accounts WHERE pkey = :k', ['k' => $acct]));
$admin->postJson($sg, ['action' => 'delete', 'id' => $sgRow['id'] ?? 0, 'page_key' => 'water.address_subgroups']);
Checks::true('...deleting it while an account has it is refused', ($admin->json['success'] ?? true) === false && str_contains((string)($admin->json['error'] ?? ''), 'cannot be deleted'), substr($admin->body, 0, 200));
DB::run('UPDATE water_accounts SET address_subgroup = NULL WHERE pkey = :k', ['k' => $acct]);
$admin->postJson($sg, ['action' => 'delete', 'id' => $sgRow['id'] ?? 0, 'page_key' => 'water.address_subgroups']);
Checks::true('...deleted once nothing has it', ($admin->json['success'] ?? false) === true && !(int)$q('SELECT COUNT(*) FROM coop_lists WHERE id = :i', ['i' => $sgRow['id'] ?? 0]), substr($admin->body, 0, 200));
$ch = $nc->handle('POST', $sg, ['action' => 'save', 'name' => 'No token'], true);
$nc->finish($ch, curl_exec($ch));
Checks::eq('...a change without the security token is refused (403)', 403, $nc->status);
// incremental searching: one letter is enough; the names that start with it come first
$admin->get('water/process/searchMembers.php?context=reading_entry&period_id=' . $pid . '&q=a');
$names = array_map(fn($r) => mb_strtolower(trim((string)($r['lastname'] ?? ''))), (array)$admin->json);
$firstOther = null;
foreach ($names as $i => $n) {
    if (!str_starts_with($n, 'a')) {
        $firstOther = $i;
        break;
    }
}
Checks::true('Member search: one letter is enough, the last names that start with it first', $admin->status === 200 && $names && ($firstOther === null || !array_filter(array_slice($names, $firstOther), fn($n) => str_starts_with($n, 'a'))), implode(', ', array_slice($names, 0, 8)));
// the pre-printed receipts: the layout saved and put back; both receipts printed on their forms
$admin->post('water/views/receipt_layouts.php?kind=collection', ['csrf_token' => $admin->csrf(), 'kind' => 'collection', 'reason' => 'E2E layout',
    'setup' => array_merge(WaterReceiptLayout::defaultLayout('collection')['setup'], ['margin_top' => 144]), 'L' => ['header' => [['f' => 'account', 'x' => 600, 'y' => 1452, 'w' => 1134, 'a' => 'c']],
    'body' => [['f' => 'description', 'x' => 2484, 'y' => 0], ['f' => 'amount', 'x' => 5087, 'y' => 0, 'w' => 794, 'a' => 'r', 'fmt' => 'comma']], 'footer' => [['f' => 'amount_due', 'x' => 4208, 'y' => 0, 'w' => 1663, 'a' => 'r']]]]);
$saved = json_decode((string)$q("SELECT setting_value FROM settings WHERE setting_key = 'water_receipt_layout_collection'"), true);
Checks::true('Receipt Layout Setup: the layout of the water bill is saved', $admin->status === 200 && ($saved['header'][0]['x'] ?? null) === 600 && ($saved['setup']['margin_top'] ?? null) === 144, substr(strip_tags($admin->body), 0, 160));
$admin->get('water/views/receipt_layouts.php?kind=collection&a=test');
Checks::true('...its test page prints the layout with sample entries', $admin->status === 200 && substr_count($admin->body, 'data-f="account"') === 2 && str_contains($admin->body, '@page'));
if ($rF !== '') {
    $admin->get('water/views/collection_receipt.php?receipt_no=' . rawurlencode($rF) . '&type=preprinted');
    Checks::true('the water bill / collection receipt on its pre-printed form: only the entries, two copies', $admin->status === 200 && substr_count($admin->body, 'data-f="account"') === 2 && str_contains($admin->body, 'wrl-page'), $admin->url);
    $admin->get('water/views/generate_official_receipt.php?receipt_no=' . rawurlencode($rF) . '&type=preprinted');
    Checks::true('the official receipt on its pre-printed form', $admin->status === 200 && str_contains($admin->body, 'is-preprinted') && str_contains($admin->body, 'data-f="total_sales"'), $admin->url);
}
$admin->post('water/views/receipt_layouts.php?kind=collection', ['csrf_token' => $admin->csrf(), 'kind' => 'collection', 'action' => 'reset']);
Checks::eq('...put back to the default layout', '', (string)$q("SELECT setting_value FROM settings WHERE setting_key = 'water_receipt_layout_collection'"));

// ======================================================================================== v47
Checks::section('v47 Billing Adjustments: Edit opens the bill itself; the Individual Statement of Account');
$cls = ['class_id' => $classId];   // the class of the water forms ($org is an account row since 7.8)
$in = static fn(int $days): string => date('Y-m-d', strtotime($today . ' ' . ($days >= 0 ? '+' : '') . $days . ' days'));
$money2 = static fn($v): string => number_format((float)$v, 2, '.', '');
// an unpaid one-time bill (a service fee) of account E, nothing collected on it
$admin->post('water/process/addOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'member_id' => $E, 'bill_code_id' => $memCode, 'quantity' => 1, 'total_amount' => 55,
    'bill_date' => $today, 'due_date' => $in(5)] + $cls);
$ob = (int)$q('SELECT bill_id FROM one_time_bills WHERE member_id = :m ORDER BY bill_id DESC LIMIT 1', ['m' => $E]);
Checks::true('an unpaid one-time bill to correct (55.00, due in 5 days)', $ob > 0 && $money($q('SELECT total_amount FROM one_time_bills WHERE bill_id = :b', ['b' => $ob])) === 55.0);
$admin->get('water/views/billing_adjustments.php?type=one_time');
Checks::true('Billing Adjustments: Edit opens the bill (a link to the bill), the small Edit Uncollected Bill box is gone',
    $admin->status === 200 && str_contains($admin->body, 'billing_adjustments.php?edit=one_time-' . $ob) && !str_contains($admin->body, 'Edit Uncollected Bill'));
$admin->get('water/views/billing_adjustments.php?edit=one_time-' . $ob);
$acctE = $row('SELECT account_number, lastname FROM water_accounts WHERE pkey = :p', ['p' => $E]);
$b = $admin->body;
Checks::true('the editor shows the bill itself: its kind and invoice number, billed to, the bill code, the amount, the totals',
    $admin->status === 200 && str_contains($b, 'One-Time Bill') && str_contains($b, 'Invoice No.') && str_contains($b, 'Billed to') && str_contains($b, 'MEMBERSHIP FEE')
    && str_contains($b, 'Total amount') && str_contains($b, 'Balance due') && str_contains($b, 'Account no. ' . htmlspecialchars((string)$acctE['account_number'])), $admin->url);
Checks::true('...its correctable fields in the bill (the amount, the due date), the class and the reason beside it',
    str_contains($b, 'id="beAmount"') && str_contains($b, 'id="beDue"') && str_contains($b, 'name="class_id"') && str_contains($b, 'name="reason"') && str_contains($b, 'Save correction'));
// the preview: computed by the save's own functions, nothing written
$admin->post('water/process/previewBillCorrection.php', ['bill' => 'one_time-' . $ob, 'total_amount' => '60.00']);
Checks::true('the preview without the form token is refused (403)', $admin->status === 403 && ($admin->json['ok'] ?? true) === false, (string)$admin->status);
$admin->post('water/process/previewBillCorrection.php', ['csrf_token' => $admin->csrf(), 'bill' => 'one_time-' . $ob, 'total_amount' => '65.50', 'due_date' => $in(10)]);
$pb = $admin->json['bill'] ?? [];
Checks::true('preview: 65.50 due in 10 days, term 10 days, up by 10.50; the bill is not changed',
    ($admin->json['ok'] ?? false) === true && $money2($pb['total'] ?? 0) === '65.50' && (int)($pb['term_days'] ?? -1) === 10 && $money2($pb['change'] ?? 0) === '10.50'
    && $money($q('SELECT total_amount FROM one_time_bills WHERE bill_id = :b', ['b' => $ob])) === 55.0, json_encode($admin->json));
$admin->post('water/process/previewBillCorrection.php', ['csrf_token' => $admin->csrf(), 'bill' => 'one_time-' . $ob, 'total_amount' => '65.50', 'due_date' => $in(-3)]);
Checks::true('preview: a due date before the bill date is refused, with the reason', ($admin->json['ok'] ?? true) === false && str_contains((string)($admin->json['error'] ?? ''), 'before the bill date'), json_encode($admin->json));
$admin->post('water/process/previewBillCorrection.php', ['csrf_token' => $admin->csrf(), 'bill' => 'water-' . $readings[$A]['id'], 'pres_reading' => 40]);
Checks::true('preview of a collected water bill is refused (a debit or credit memo instead)', ($admin->json['ok'] ?? true) === false && ($admin->json['error'] ?? '') !== '', json_encode($admin->json));
// a refused save goes back to the bill with what was typed; then it is saved
$admin->post('water/process/billLifecycleProcess.php', ['csrf_token' => $admin->csrf(), 'action' => 'edit', 'return' => 'editor', 'bill_type' => 'one_time', 'bill_id' => $ob,
    'total_amount' => '65.50', 'due_date' => $in(10), 'reason' => 'no'] + $cls);
Checks::true('a refused correction (a reason too short) goes back to the bill with the message and the amount typed',
    str_contains($admin->url, 'billing_adjustments.php?edit=one_time-' . $ob) && str_contains($admin->body, 'at least 5 characters') && str_contains($admin->body, 'value="65.50"'), $admin->url);
Checks::eq('...and nothing is saved', 55.0, $money($q('SELECT total_amount FROM one_time_bills WHERE bill_id = :b', ['b' => $ob])));
$admin->post('water/process/billLifecycleProcess.php', ['csrf_token' => $admin->csrf(), 'action' => 'edit', 'return' => 'editor', 'bill_type' => 'one_time', 'bill_id' => $ob,
    'total_amount' => '65.50', 'due_date' => $in(10), 'reason' => 'Fee raised to 65.50 (e2e v47)'] + $cls);
Checks::true('the correction is saved from the bill: back on Billing Adjustments with the message', str_contains($admin->url, 'billing_adjustments.php') && !str_contains($admin->url, 'edit=') && str_contains($admin->body, 'corrected'), $admin->url);
$obRow = $row('SELECT total_amount, due_date, term_days, bill_edit_count FROM one_time_bills WHERE bill_id = :b', ['b' => $ob]);
Checks::true('the bill: 65.50, due in 10 days, term (days) 10, corrected once', $money2($obRow['total_amount']) === '65.50' && $obRow['due_date'] === $in(10)
    && (int)$obRow['term_days'] === 10 && (int)$obRow['bill_edit_count'] === 1, json_encode($obRow));
$wObR = WaterPosting::byEvent(WaterPosting::eventKey('one_time', $ob, 1));
Checks::true('its invoice is replaced by the correction "-R1" for 65.50', $wObR && $wObR['status'] === 'posted' && $money2($q('SELECT total FROM transactions WHERE id = :t', ['t' => $wObR['txn_id']])) === '65.50', $wObR['status'] ?? 'missing');
// a water bill not collected: its readings and tariff lines, the amount recomputed for another reading
$wOpen = $row("SELECT br.reading_id, br.member_id, br.prev_reading, br.pres_reading FROM bill_readings br WHERE br.is_billed = 1 AND COALESCE(br.amount_paid, 0) = 0
    AND COALESCE(br.bill_lifecycle_status, 'active') = 'active' AND NOT EXISTS (SELECT 1 FROM payment_transaction_items i WHERE i.source_type = 'water' AND i.source_id = br.reading_id)
    ORDER BY br.reading_id LIMIT 1");
if ($wOpen) {
    $admin->get('water/views/billing_adjustments.php?edit=water-' . (int)$wOpen['reading_id']);
    Checks::true('a water bill opens with its meter reading, consumption and the tariff lines', $admin->status === 200 && str_contains($admin->body, 'Meter reading')
        && str_contains($admin->body, 'Previous reading') && str_contains($admin->body, 'name="pres_reading"') && str_contains($admin->body, 'Consumption range') && str_contains($admin->body, 'Amount due'));
    $newPres = (int)$wOpen['pres_reading'] + 3;
    $admin->post('water/process/previewBillCorrection.php', ['csrf_token' => $admin->csrf(), 'bill' => 'water-' . (int)$wOpen['reading_id'], 'pres_reading' => $newPres]);
    $expect = compute_water_billing_details(DB::pdo(), (int)$wOpen['member_id'], $newPres - (int)$wOpen['prev_reading'], true)['amount_due'];
    Checks::true('preview: 3 m3 more is priced at the tariff, as the save prices it', ($admin->json['ok'] ?? false) === true && $money2($admin->json['bill']['total'] ?? -1) === $money2($expect)
        && (int)($admin->json['bill']['water']['consumption'] ?? -1) === $newPres - (int)$wOpen['prev_reading'], json_encode($admin->json));
    $admin->post('water/process/previewBillCorrection.php', ['csrf_token' => $admin->csrf(), 'bill' => 'water-' . (int)$wOpen['reading_id'], 'pres_reading' => (int)$wOpen['prev_reading'] - 1]);
    Checks::true('preview: a present reading below the previous one is refused', ($admin->json['ok'] ?? true) === false
        && (str_contains((string)($admin->json['error'] ?? ''), 'lower than the previous reading') || str_contains((string)($admin->json['error'] ?? ''), 'cannot be negative')), json_encode($admin->json));
}
// an installment contract: its schedule, a corrected total spread again over the same due dates
$admin->post('water/process/addInstallmentBill.php', ['csrf_token' => $admin->csrf(), 'member_id' => $E, 'bill_code_id' => $memCode, 'quantity' => 1, 'total_amount' => 600, 'term' => 3,
    'payment_mode' => 'monthly', 'amortization_type' => 'fixed', 'start_date' => $today] + $cls);
$inst2 = (int)$q('SELECT installment_id FROM installment_bills WHERE member_id = :m ORDER BY installment_id DESC LIMIT 1', ['m' => $E]);
$admin->get('water/views/billing_adjustments.php?edit=installment-' . $inst2);
Checks::true('an installment bill opens with its payment schedule', $admin->status === 200 && str_contains($admin->body, 'Payment schedule') && preg_match_all('/<td class="num mono" data-i="\d+">/', $admin->body) === 3);
$admin->post('water/process/previewBillCorrection.php', ['csrf_token' => $admin->csrf(), 'bill' => 'installment-' . $inst2, 'total_amount' => '601']);
Checks::eq('preview: 601.00 spread again over the three due dates', '200.34, 200.33, 200.33',
    implode(', ', array_map(fn($x) => $money2($x['amount']), $admin->json['bill']['schedule'] ?? [])));
// the rights: Billing Adjustments and a Super Administrator
$cas->get('water/views/billing_adjustments.php?edit=one_time-' . $ob);
Checks::true('a cashier cannot open the bill editor', $cas->status === 403 || !str_contains($cas->body, 'id="beForm"'), (string)$cas->status);
$cas->post('water/process/previewBillCorrection.php', ['csrf_token' => $cas->csrf(), 'bill' => 'one_time-' . $ob, 'total_amount' => '1']);
Checks::true('...nor ask for a corrected bill', $cas->status === 403 || ($cas->json['ok'] ?? false) === false, (string)$cas->status);
Checks::eq('trial balance after the corrections: debits = credits', 0.0, $tbDiff());

// the Individual Statement of Account: a second billing period, so an account has unpaid water bills in two periods
$x = $row("SELECT br.member_id, br.pres_reading FROM bill_readings br WHERE br.period_id = :p AND br.is_billed = 1 AND br.amount_due > COALESCE(br.amount_paid, 0)
    AND COALESCE(br.bill_lifecycle_status, 'active') = 'active' ORDER BY br.reading_id LIMIT 1", ['p' => $pid]);
$pEnd = substr((string)$period['end_date'], 0, 10);
$p2Start = date('Y-m-d', strtotime($pEnd . ' +1 day'));
$p2End = min(date('Y-m-d', strtotime($p2Start . ' +1 month -1 day')), $in(-1));
$admin->post('water/process/addBillPeriod.php', ['csrf_token' => $admin->csrf(), 'date_from' => $p2Start, 'date_to' => $p2End, 'duration' => 1]);
$pid2 = (int)$q("SELECT period_id FROM bill_periods WHERE period_id <> :p AND status = 'open' AND DATE(start_date) = :s ORDER BY period_id DESC LIMIT 1", ['p' => $pid, 's' => $p2Start]);
Checks::true('a second billing period after the first (Bill Period Management)', $pid2 > 0 && $x !== null, $p2Start . ' to ' . $p2End);
$X = (int)($x['member_id'] ?? 0);
$admin->postJson('water/process/saveIndividualReading.php', ['period_id' => $pid2, 'member_id' => $X, 'pres_reading' => (int)($x['pres_reading'] ?? 0) + 7]);
$admin->postJson('water/process/postBilling.php', ['action' => 'post', 'period_id' => $pid2, 'filter' => 'water', 'billing_date' => $today, 'term_days' => 15] + $cls);
Checks::eq('the account has unpaid water bills in two billing periods', 2, (int)$q("SELECT COUNT(DISTINCT period_id) FROM bill_readings WHERE member_id = :m AND is_billed = 1
    AND amount_due > COALESCE(amount_paid, 0) AND COALESCE(bill_lifecycle_status, 'active') = 'active'", ['m' => $X]));
$admin->get('water/views/generate_soa.php');
Checks::true('Generate SOA / Post Billing: the Individual Statement of Account tab', $admin->status === 200 && str_contains($admin->body, 'id="tabBtnIndividual"') && str_contains($admin->body, 'id="tab-individual"'));
$admin->get('water/views/generate_soa.php?tab=individual');
Checks::true('...?tab=individual opens on it', (bool)preg_match('/id="tab-individual" class="tab-pane active"/', $admin->body));
$admin->get('water/views/generate_soa.php?view=soa&tab=individual');
Checks::true('...and from Reports (Generate Statement of Account), beside the statement of one billing period', $admin->status === 200 && str_contains($admin->body, 'Statement by Billing Period')
    && (bool)preg_match('/id="tab-individual" class="tab-pane active"/', $admin->body));
$soa = 'water/process/getIndividualSoaData.php?context=generate_soa&';
$xAcct = $row('SELECT account_number, lastname FROM water_accounts WHERE pkey = :p', ['p' => $X]);
$admin->get($soa . 'action=search&kind=all&q=' . rawurlencode((string)$xAcct['account_number']));
$hit = array_values(array_filter($admin->json['accounts'] ?? [], fn($a) => (int)$a['id'] === $X));
Checks::true('the member or customer is found by the account number, with the unpaid invoices counted', $hit !== [] && (int)$hit[0]['open_count'] >= 2 && in_array($hit[0]['kind'], ['Member', 'Customer'], true), json_encode($hit));
$admin->get($soa . 'action=search&kind=all&q=' . rawurlencode((string)$xAcct['lastname']));
Checks::true('...and by the last name', (bool)array_filter($admin->json['accounts'] ?? [], fn($a) => (int)$a['id'] === $X));
$admin->get($soa . 'action=invoices&account_id=' . $X . '&statement_date=' . $today);
$xInv = $admin->json['invoices'] ?? [];
$got = array_map(fn($i) => $i['key'], array_values(array_filter($xInv, fn($i) => $i['type'] === 'water')));
$want = array_map(fn($r) => 'water:' . $r, DB::column("SELECT reading_id FROM bill_readings WHERE member_id = :m AND is_billed = 1 AND amount_due > COALESCE(amount_paid, 0)
    AND COALESCE(bill_lifecycle_status, 'active') <> 'deleted' ORDER BY reading_id", ['m' => $X]));
sort($got);
sort($want);
Checks::eq('every unpaid water bill is offered, whatever its billing period', implode(',', $want), implode(',', $got));
$dbOpen = $money($q("SELECT COALESCE(SUM(amount_due - COALESCE(amount_paid, 0)), 0) FROM bill_readings WHERE member_id = :m AND is_billed = 1 AND amount_due > COALESCE(amount_paid, 0) AND COALESCE(bill_lifecycle_status, 'active') <> 'deleted'", ['m' => $X])
    + $q("SELECT COALESCE(SUM(total_amount - COALESCE(amount_paid, 0)), 0) FROM one_time_bills WHERE member_id = :m AND status NOT IN ('cancelled', 'deleted') AND COALESCE(bill_lifecycle_status, 'active') <> 'deleted' AND total_amount > COALESCE(amount_paid, 0)", ['m' => $X])
    + $q("SELECT COALESCE(SUM(s.amount - COALESCE(s.amount_paid, 0)), 0) FROM installment_schedules s JOIN installment_bills b ON b.installment_id = s.installment_id WHERE b.member_id = :m AND b.status NOT IN ('cancelled', 'deleted') AND COALESCE(b.bill_lifecycle_status, 'active') <> 'deleted' AND s.amount > COALESCE(s.amount_paid, 0)", ['m' => $X])
    + $q("SELECT COALESCE(SUM(total_amount - COALESCE(amount_paid, 0)), 0) FROM recurring_bills WHERE member_id = :m AND status NOT IN ('cancelled', 'deleted') AND COALESCE(bill_lifecycle_status, 'active') <> 'deleted' AND total_amount > COALESCE(amount_paid, 0)", ['m' => $X]));
$listed = $money(array_sum(array_map(fn($i) => (float)$i['balance'], array_filter($xInv, fn($i) => $i['type'] !== 'sharecap'))));
Checks::eq('...with the balances of the bills on file (water, one-time, installment, recurring)', $dbOpen, $listed);
$admin->get($soa . 'action=invoices&account_id=' . $E . '&statement_date=' . $today);
$eBal = array_column($admin->json['invoices'] ?? [], 'balance', 'key');
Checks::true('account E: the corrected one-time bill (65.50) and every unpaid amortization of its installment contracts', ($eBal['one_time:' . $ob] ?? '') === '65.50'
    && count(array_filter(array_keys($eBal), fn($k) => str_starts_with((string)$k, 'installment:'))) >= 3, json_encode($eBal));
$admin->get($soa . 'action=invoices&account_id=' . $X . '&statement_date=' . date('Y-m-d', strtotime($pEnd . ' -60 days')));
Checks::eq('a statement dated before the bills lists none of them', 0, count(array_filter($admin->json['invoices'] ?? [], fn($i) => $i['type'] === 'water')));
$admin->get($soa . 'action=invoices&account_id=' . $X . '&statement_date=2026-02-30');
Checks::true('a statement date that is not a date is refused', ($admin->json['ok'] ?? true) === false, json_encode($admin->json));
// the statement: only the invoices chosen, as they stand; another account's bill and a paid one are left off
$pickW = $got[0] ?? 'water:0';
$admin->get($soa . 'action=statement&account_id=' . $X . '&statement_date=' . $today . '&items=' . rawurlencode($pickW . ',water:999999999,one_time:' . $ob));
$st = $admin->json;
Checks::true('the statement lists only the invoice chosen of the account; one not unpaid and another account\'s bill are left off and named',
    ($st['ok'] ?? false) === true && count($st['invoices'] ?? []) === 1 && ($st['invoices'][0]['key'] ?? '') === $pickW
    && ($st['dropped'] ?? []) === ['water:999999999', 'one_time:' . $ob], json_encode(['n' => count($st['invoices'] ?? []), 'dropped' => $st['dropped'] ?? null]));
Checks::true('...its total is that invoice\'s balance; the cooperative, the account and the General Manager are on it', ($st['totals']['total'] ?? '-') === ($st['invoices'][0]['balance'] ?? '')
    && ($st['account']['id'] ?? 0) === $X && ($st['company']['name'] ?? '') !== '' && isset($st['signatories']['general_manager']));
$admin->get($soa . 'action=statement&account_id=' . $X . '&statement_date=' . $today . '&items=');
Checks::true('a statement with no invoice chosen is refused', ($admin->json['ok'] ?? true) === false);
$admin->get('water/process/getSoaData.php?member_id=' . $X . '&period_id=' . $pid2 . '&statement_date=' . $today);
Checks::eq('the statement of one billing period still lists that period\'s water bill', 1, count($admin->json['current']['Water Bill'] ?? []));
// an installment amortization not yet due is listed, not ticked at first (an upcoming due)
$admin->get($soa . 'action=invoices&account_id=' . $E . '&statement_date=' . $today);
$upc = array_values(array_filter($admin->json['invoices'] ?? [], fn($i) => $i['type'] === 'installment' && $i['status'] === 'current'));
$due = array_values(array_filter($admin->json['invoices'] ?? [], fn($i) => $i['type'] !== 'installment' || $i['status'] !== 'current'));
Checks::true('an installment amortization not yet due is listed but not ticked at first; the others are', $upc !== [] && !array_filter($upc, fn($i) => $i['preselect'])
    && !array_filter($due, fn($i) => !$i['preselect']), json_encode(array_map(fn($i) => [$i['key'], $i['status'], $i['preselect']], $admin->json['invoices'] ?? [])));
// a member or customer with two water-service accounts: one name, both accounts, or one of them
$pp = $row('SELECT party_id, MIN(pkey) AS a1, MAX(pkey) AS a2 FROM water_accounts WHERE party_id IS NOT NULL GROUP BY party_id HAVING COUNT(*) > 1 ORDER BY party_id LIMIT 1');
if ($pp) {
    $a2no = (string)$q('SELECT account_number FROM water_accounts WHERE pkey = :p', ['p' => $pp['a2']]);
    $admin->get($soa . 'action=search&kind=all&q=' . rawurlencode($a2no));
    $person = array_values(array_filter($admin->json['accounts'] ?? [], fn($a) => in_array((int)$pp['a2'], array_map(fn($x) => (int)$x['id'], $a['accounts']), true)));
    Checks::true('a member or customer with two accounts is one name with both accounts', count($person) === 1 && count($person[0]['accounts']) === 2 && (int)$person[0]['id'] === (int)$pp['a1'], json_encode($person));
    $admin->get($soa . 'action=invoices&account_id=' . $pp['a2'] . '&scope=all&statement_date=' . $today);
    $all = $admin->json;
    Checks::true('...all accounts: the invoices of both, each with its account', count($all['scope'] ?? []) === 2
        && !array_filter($all['invoices'] ?? [], fn($i) => !in_array((int)$i['account_id'], [(int)$pp['a1'], (int)$pp['a2']], true)), json_encode($all['scope'] ?? null));
    $keys = array_column($all['invoices'] ?? [], 'key');
    Checks::eq('...no invoice twice (a share capital bill on the first account only)', count($keys), count(array_unique($keys)));
    $admin->get($soa . 'action=invoices&account_id=' . $pp['a1'] . '&scope=' . $pp['a2'] . '&statement_date=' . $today);
    Checks::true('...one account: its invoices only', ($admin->json['ok'] ?? false) && count($admin->json['scope'] ?? []) === 1
        && !array_filter($admin->json['invoices'] ?? [], fn($i) => (int)$i['account_id'] !== (int)$pp['a2'] || $i['type'] === 'sharecap'), json_encode($admin->json['scope'] ?? $admin->json));
    $admin->get($soa . 'action=invoices&account_id=' . $pp['a1'] . '&scope=' . $E . '&statement_date=' . $today);
    Checks::true('...another person\'s account is refused', ($admin->json['ok'] ?? true) === false || (int)$E === (int)$pp['a1'] || (int)$E === (int)$pp['a2'], json_encode($admin->json));
}
// a recurring bill: the same due date keeps its term; a new one counts from the end of the service period
$rb = $row('SELECT bill_id, due_date, term_days, billing_period_end FROM recurring_bills WHERE member_id = :m ORDER BY bill_id DESC LIMIT 1', ['m' => $F]);
if ($rb) {
    $admin->post('water/process/previewBillCorrection.php', ['csrf_token' => $admin->csrf(), 'bill' => 'recurring-' . $rb['bill_id'], 'total_amount' => '80.00', 'due_date' => $rb['due_date']]);
    $rbPrev = $admin->json['bill'] ?? [];
    Checks::true('a recurring bill corrected with the same due date keeps its due date and term', ($admin->json['ok'] ?? false) === true
        && array_key_exists('due_date', $rbPrev) && $rbPrev['due_date'] === null && array_key_exists('term_days', $rbPrev) && $rbPrev['term_days'] === null, json_encode($admin->json));
    $nd = date('Y-m-d', strtotime($rb['due_date'] . ' +5 days'));
    $admin->post('water/process/previewBillCorrection.php', ['csrf_token' => $admin->csrf(), 'bill' => 'recurring-' . $rb['bill_id'], 'total_amount' => '80.00', 'due_date' => $nd]);
    Checks::eq('...a new due date: the term counts from the end of its service period', (int)((strtotime($nd) - strtotime(substr((string)$rb['billing_period_end'], 0, 10))) / 86400),
        (int)($admin->json['bill']['term_days'] ?? -1));
    $admin->post('water/process/previewBillCorrection.php', ['csrf_token' => $admin->csrf(), 'bill' => 'recurring-' . $rb['bill_id'], 'total_amount' => '80.00',
        'due_date' => date('Y-m-d', strtotime(substr((string)$rb['billing_period_end'], 0, 10) . ' -1 day'))]);
    Checks::true('...a due date before the end of the service period is refused', ($admin->json['ok'] ?? true) === false || substr((string)$rb['billing_period_end'], 0, 10) <= $today, json_encode($admin->json));
}
$cas->get($soa . 'action=search&kind=all&q=a');
Checks::true('a cashier (no Post Billing) cannot read the statement data', $cas->status === 403 || ($cas->json['ok'] ?? false) !== true, (string)$cas->status);

// ======================================================================================== v49
Checks::section('v49 Data Import Management and the Technical prerequisites step removed');
$admin->get('water/views/import_management.php');
Checks::eq('the Data Import Management page is gone', 404, $admin->status);
$admin->post('water/process/stageImportCsv.php', ['csrf_token' => $admin->csrf()]);
Checks::eq('...and its endpoints', 404, $admin->status);
$admin->get('water/views/settings.php');
Checks::true('Water Settings: no Data Import Management card', $admin->status === 200 && !str_contains($admin->body, 'Data Import Management'));
$admin->get('index.php?p=admin.page_access');
Checks::true('Page Access does not offer Data Import Management (its row stays in the database)', $admin->status === 200
    && str_contains($admin->body, 'Water Settings') && !str_contains($admin->body, 'Data Import Management'));
$admin->get('index.php?p=water.dashboard');
Checks::true('the menu has no Data Import Management', $admin->status === 200 && !str_contains($admin->body, 'import_management'));
$admin->get('water/process/getSetupReadiness.php?page=dashboard');
$keys = array_column($admin->json['steps'] ?? [], 'key');
Checks::true('the set-up guide: no Technical prerequisites step, the administrator first, 6 steps (no Billing readiness since v50)', ($admin->json['success'] ?? false) === true
    && !in_array('technical', $keys, true) && ($keys[0] ?? '') === 'administrator' && (int)($admin->json['total_steps'] ?? 0) === 6, implode(',', $keys));
Checks::true('...and nothing in it about storage/imports', !str_contains((string)json_encode($admin->json), 'storage/imports'));

Checks::section('v50 An open billing period is not a step of the set-up guide');
Checks::true('the guide has no Billing readiness step', !in_array('billing', $keys, true), implode(',', $keys));
$openPeriods = DB::column("SELECT period_id FROM bill_periods WHERE status = 'open'");
DB::run("UPDATE bill_periods SET status = 'closed' WHERE status = 'open'");
$admin->get('water/process/getSetupReadiness.php?page=reading_entry');
Checks::true('with no open period, the guide on Reading Entry is complete (nothing blocks the page)', ($admin->json['complete'] ?? false) === true
    && !str_contains((string)json_encode($admin->json), 'open billing period'), (string)json_encode($admin->json['current'] ?? null));
$admin->get('water/views/reading_entry.php');
Checks::true('Reading Entry says itself that no period is open', $admin->status === 200 && str_contains($admin->body, 'No open reading periods found'));
$closedPeriod = (int)$q('SELECT period_id FROM bill_periods ORDER BY period_id DESC LIMIT 1');
$admin->postJson('water/process/saveIndividualReading.php', ['period_id' => $closedPeriod, 'member_id' => $A, 'pres_reading' => 999999]);
Checks::true('a reading for a period that is not open is refused', ($admin->json['success'] ?? true) === false
    && str_contains((string)($admin->json['message'] ?? $admin->json['error'] ?? ''), 'closed'), $admin->status . ' ' . substr($admin->body, 0, 200));
if ($openPeriods) {
    DB::run("UPDATE bill_periods SET status = 'open' WHERE period_id IN (" . implode(',', array_map('intval', $openPeriods)) . ')');
}

// ======================================================================================== v51
Checks::section('v51 Billing List with its date filters empty, set and not a date (MySQL 8 error 1525)');
$admin->get('water/views/billing_list.php');
$allRows = substr_count($admin->body, '<tr><td>');
Checks::true('date filters empty: the register loads', $admin->status === 200 && !str_contains($admin->body, 'Unable to load') && $allRows > 0, (string)$allRows);
$admin->get('water/views/billing_list.php?from=&to=&type=all&status=all&q=');
Checks::true('...also sent empty by the Apply button', $admin->status === 200 && !str_contains($admin->body, 'Unable to load') && substr_count($admin->body, '<tr><td>') === $allRows);
$admin->get('water/views/billing_list.php?from=2000-01-01&to=2000-01-31');
Checks::true('a date range with no bill: none listed, no error', $admin->status === 200 && !str_contains($admin->body, 'Unable to load') && str_contains($admin->body, 'No billing records matched.'));
$admin->get('water/views/billing_list.php?from=' . date('Y-m-d', strtotime('-5 years')) . '&to=' . date('Y-m-d', strtotime('+1 year')));
Checks::true('a date range around every bill: all listed', $admin->status === 200 && substr_count($admin->body, '<tr><td>') === $allRows);
$admin->get('water/views/billing_list.php?from=not-a-date&to=2026-02-31');
Checks::true('a "date" that is not one is ignored, not an error', $admin->status === 200 && !str_contains($admin->body, 'Unable to load') && substr_count($admin->body, '<tr><td>') === $allRows);

// ======================================================================================== v52
Checks::section('v52 Price level on the member\'s Customer Defaults (Member Center)');
/** The fields a browser sends with the form that holds $marker: no disabled field (nor one in a disabled fieldset), ticked boxes only */
$browserForm = function (string $html, string $marker): array {
    $doc = new DOMDocument();
    @$doc->loadHTML('<?xml encoding="utf-8"?>' . $html);
    $xp = new DOMXPath($doc);
    $pairs = [];
    foreach ($xp->query('//form') as $form) {
        if (!str_contains($doc->saveHTML($form), $marker)) {
            continue;
        }
        foreach ($xp->query('.//input|.//select|.//textarea', $form) as $el) {
            $name = $el->getAttribute('name');
            if ($name === '' || $el->hasAttribute('disabled') || $xp->query('ancestor::fieldset[@disabled]', $el)->length) {
                continue;
            }
            $tag = strtolower($el->nodeName);
            $type = strtolower($el->getAttribute('type'));
            if ($tag === 'input') {
                if (in_array($type, ['file', 'submit', 'button', 'image', 'reset'], true) || (in_array($type, ['checkbox', 'radio'], true) && !$el->hasAttribute('checked'))) {
                    continue;
                }
                $pairs[] = [$name, $el->hasAttribute('value') ? $el->getAttribute('value') : (in_array($type, ['checkbox', 'radio'], true) ? 'on' : '')];
            } elseif ($tag === 'textarea') {
                $pairs[] = [$name, $el->textContent];
            } else {
                $opts = $xp->query('.//option', $el);
                $chosen = [];
                foreach ($opts as $o) {
                    if ($o->hasAttribute('selected')) {
                        $chosen[] = $o->hasAttribute('value') ? $o->getAttribute('value') : $o->textContent;
                    }
                }
                if (!$chosen && !$el->hasAttribute('multiple') && $opts->length) {
                    $o = $opts->item(0);
                    $chosen[] = $o->hasAttribute('value') ? $o->getAttribute('value') : $o->textContent;
                }
                foreach ($chosen as $v) {
                    $pairs[] = [$name, $v];
                }
            }
        }
        break;
    }
    parse_str(implode('&', array_map(fn($p) => rawurlencode($p[0]) . '=' . rawurlencode($p[1]), $pairs)), $out);
    return $out;
};
$plMember = (int)$q("SELECT id FROM members WHERE member_kind = 'individual' AND status = 'active' ORDER BY id LIMIT 1");
$plCustomer = (int)(MemberDefaults::customerOf(Coop::member($plMember))['id'] ?? 0);
$plItem = (int)$q("SELECT id FROM items WHERE item_type = 'inventory' AND is_active = 1 AND sales_price > 0 ORDER BY id LIMIT 1");
$plStd = (float)$q('SELECT sales_price FROM items WHERE id = :i', ['i' => $plItem]);
$plLevel = DB::insert('price_levels', ['name' => 'Members 15% off (e2e)', 'adjust_pct' => -15, 'is_active' => 1]);
$plBefore = $q('SELECT price_level_id FROM customers WHERE id = :c', ['c' => $plCustomer]);
$admin->get('index.php?p=coop.member&id=' . $plMember);
Checks::true('the member\'s Customer Defaults tab has a Price level with the cooperative\'s levels', $admin->status === 200 && $plCustomer > 0
    && str_contains($admin->body, 'name="cust_price_level_id"') && str_contains($admin->body, '>Members 15% off (e2e)</option>'));
$plForm = $browserForm($admin->body, 'name="customer_defaults_sent"');
Checks::true('...in the form the member is saved with', isset($plForm['cust_price_level_id'], $plForm['action']) && $plForm['action'] === 'save', implode(',', array_slice(array_keys($plForm), 0, 12)));
$plForm['cust_price_level_id'] = (string)$plLevel;
$admin->post('index.php?p=coop.member&id=' . $plMember, $plForm);
Checks::eq('saved from the member form on the member\'s own customer record', $plLevel, (int)$q('SELECT price_level_id FROM customers WHERE id = :c', ['c' => $plCustomer]));
Checks::true('...with a line in the audit trail', (bool)$q("SELECT 1 FROM audit_trail WHERE record_type = 'customer' AND record_id = :c AND changes LIKE '%price_level_id%' LIMIT 1", ['c' => $plCustomer]));
$admin->get('index.php?p=api.lookup&what=price&item=' . $plItem . '&customer=' . $plCustomer . '&date=' . date('Y-m-d'));
Checks::eq('an invoice, sales receipt or order for the member asks for the price at the member\'s level (15% off)', number_format(round($plStd * 0.85, 2), 2, '.', ''),
    number_format((float)($admin->json['price'] ?? -1), 2, '.', ''));
$admin->get('index.php?p=coop.member&id=' . $plMember);
Checks::true('opened again: the level is shown chosen', (bool)preg_match('/<option value="' . $plLevel . '" selected>Members 15% off \(e2e\)<\/option>/', $admin->body));
$plForm = $browserForm($admin->body, 'name="customer_defaults_sent"');
$plForm['cust_price_level_id'] = '';
$admin->post('index.php?p=coop.member&id=' . $plMember, $plForm);
Checks::true('cleared from the form: the member pays the members\' level of the line of business, else the standard price', $q('SELECT price_level_id FROM customers WHERE id = :c', ['c' => $plCustomer]) === null);
DB::run('UPDATE customers SET price_level_id = :p WHERE id = :c', ['p' => $plBefore, 'c' => $plCustomer]);

// ======================================================================================== v53
Checks::section('v53 The accounting update (G-SMaRT Accounting versions 26 to 34)');
$v53Reports = ['rpt.pos_ending_inventory' => 'Ending Inventory - POS Cashier', 'rpt.sales_item_group' => 'Sales by Item Group',
    'rpt.pos_sales_item_group' => 'POS Sales by Item Group', 'rpt.cmp_is_month' => 'Comparative Income Statement by Month',
    'rpt.cmp_is_quarter' => 'Comparative Income Statement by Quarter', 'rpt.cmp_is_year' => 'Comparative Income Statement by Year',
    'rpt.cmp_is_custom' => 'Comparative Income Statement by Custom Range', 'rpt.cmp_bs_month' => 'Comparative Balance Sheet by Month',
    'rpt.cmp_bs_quarter' => 'Comparative Balance Sheet by Quarter', 'rpt.cmp_bs_year' => 'Comparative Balance Sheet by Year',
    'rpt.cmp_bs_custom' => 'Comparative Balance Sheet by Custom Date', 'rpt.avg_cost_changes' => 'Average Cost Changes',
    'rpt.trial_balance_class' => 'Trial Balance by Class', 'rpt.cash_flow_class' => 'Statement of Cash Flows by Class'];
$v53Bad = [];
foreach ($v53Reports as $key => $title) {
    $admin->get('index.php?p=' . $key);
    if ($admin->status !== 200 || !str_contains($admin->body, h($title)) || preg_match('/Something went wrong|SQLSTATE|Fatal error|Warning:/', $admin->body)) {
        $v53Bad[] = $key . ' (' . $admin->status . ')';
    }
}
Checks::true('the fourteen new reports open for the administrator', !$v53Bad, implode(', ', $v53Bad));
$admin->get('index.php?p=home.reports');
Checks::true('the Report Center: the search box, the Financial Reports card, and the cooperative and water cards still there',
    $admin->status === 200 && str_contains($admin->body, 'id="rcSearch"') && str_contains($admin->body, 'Financial Reports')
    && str_contains($admin->body, 'Collection Summary') && str_contains($admin->body, 'Loan Releases'));
$admin->get('index.php?p=rpt.cash_flow_class&dates=year_to_date');
Checks::true('Statement of Cash Flows by Class: the sections follow the account types, and it ties', $admin->status === 200
    && str_contains($admin->body, 'account type') && !str_contains($admin->body, 'does not tie'));
$admin->get('index.php?p=rpt.water_collection_summary&dates=custom&from=' . date('Y-m-01') . 'T08:00&to=' . date('Y-m-d') . 'T17:00');
Checks::true('the water Collection Summary keeps its date-and-time boxes', $admin->status === 200 && str_contains($admin->body, 'type="datetime-local"')
    && !str_contains($admin->body, 'name="from_time"'));
$admin->get('index.php?p=rpt.pos_ending_inventory&dates=today');
Checks::true('Ending Inventory - POS Cashier: a date box and a time box each', $admin->status === 200 && str_contains($admin->body, 'name="from_time"') && str_contains($admin->body, 'name="to_time"'));
$admin->get('index.php?p=bank.deposits');
Checks::true('Make Deposits: the card and e-wallet balances with their Details', $admin->status === 200 && str_contains($admin->body, 'Card and e-wallet settlements') && str_contains($admin->body, 'data-clr-details'));
$v53Clr = (int)$q("SELECT id FROM accounts WHERE id = (SELECT account_id FROM default_accounts WHERE setting_key = 'card_clearing')");
$admin->get('index.php?p=bank.deposits&a=clearing&account_id=' . $v53Clr . '&as_of=' . date('Y-m-d'));
Checks::true('...the Details of Card Clearing open', $admin->status === 200 && str_contains($admin->body, 'What the balance is made of'), (string)$admin->status);
foreach (['vend.receive_items' => 'Receive Items List', 'vend.receive_bill' => 'Receive Items and Enter Bills List'] as $key => $title) {
    $admin->get('index.php?p=' . $key . '&a=list');
    Checks::true("Vendors: $title", $admin->status === 200 && str_contains($admin->body, $title));
}
// an item group at a member's price level, through the price look-up of the sales forms
$v53Group = (int)$q("SELECT id FROM items WHERE item_type = 'group' ORDER BY id LIMIT 1");
if ($v53Group) {
    $v53Old = (float)$q('SELECT sales_price FROM items WHERE id = :i', ['i' => $v53Group]);
    DB::run('UPDATE items SET sales_price = 1000 WHERE id = :i', ['i' => $v53Group]);
    $v53Level = DB::insert('price_levels', ['name' => 'Members 20% off (e2e v53)', 'adjust_pct' => -20, 'is_active' => 1]);
    DB::run('UPDATE customers SET price_level_id = :p WHERE id = :c', ['p' => $v53Level, 'c' => $plCustomer]);
    $admin->get('index.php?p=api.lookup&what=price&item=' . $v53Group . '&customer=' . $plCustomer . '&date=' . date('Y-m-d'));
    Checks::eq('an item group sold to a member: the group price at the member\'s level (1,000.00 less 20%)', '800.00', number_format((float)($admin->json['price'] ?? -1), 2, '.', ''));
    DB::run('UPDATE customers SET price_level_id = :p WHERE id = :c', ['p' => $plBefore, 'c' => $plCustomer]);
    DB::run('UPDATE items SET sales_price = :s WHERE id = :i', ['s' => $v53Old, 'i' => $v53Group]);
}
$admin->get('index.php?p=admin.settings');
Checks::true('Company, Security & Closing Date: the item group and no-cost settings', $admin->status === 200 && str_contains($admin->body, 'Track Item Group Sales transactions')
    && str_contains($admin->body, 'Block sales of items with no unit cost'));

// ======================================================================================== v54
Checks::section('v54 Loan Due on the water cashier page, the Member type filter, Sales by Customer Detail Group by Customer/Member Type');
$v54Account = (int)$q('SELECT w.pkey FROM water_accounts w JOIN members m ON m.party_id = w.party_id ORDER BY w.pkey LIMIT 1');
$v54Member = (int)$q('SELECT m.id FROM water_accounts w JOIN members m ON m.party_id = w.party_id WHERE w.pkey = :w ORDER BY m.id LIMIT 1', ['w' => $v54Account]);
$cas->get('water/views/water_bills_collection.php');
Checks::true('the cashier page has the Loan Due panel (shown once an account is chosen)', $cas->status === 200 && str_contains($cas->body, 'id="loanDueCard"') && str_contains($cas->body, 'loadLoanDue()'));
$cas->get('water/process/getMemberLoanDue.php?member_id=' . $v54Account . '&date=' . $today);
Checks::true('the cashier gets the loans due of a member\'s water-service account', $cas->status === 200 && (int)($cas->json['members'][0]['id'] ?? 0) === $v54Member
    && is_array($cas->json['loans'] ?? null) && ($cas->json['as_of'] ?? '') === $today, substr($cas->body, 0, 200));
$cas->get('water/process/getMemberLoanDue.php?member_id=' . $v54Account . '&date=not-a-date');
Checks::eq('a date that is no date is today', date('Y-m-d'), (string)($cas->json['as_of'] ?? ''));
$v54NonMember = (int)$q('SELECT w.pkey FROM water_accounts w WHERE NOT EXISTS (SELECT 1 FROM members m WHERE m.party_id = w.party_id) ORDER BY w.pkey LIMIT 1');
if ($v54NonMember) {
    $cas->get('water/process/getMemberLoanDue.php?member_id=' . $v54NonMember);
    Checks::true('a non-member\'s account: no member, no loans (the panel stays hidden)', $cas->status === 200 && ($cas->json['members'] ?? null) === [] && ($cas->json['loans'] ?? null) === []);
}
$v54Anon = new Browser($base, 'anon54');
$v54Anon->get('water/process/getMemberLoanDue.php?member_id=' . $v54Account);
Checks::true('not signed in: refused', $v54Anon->status !== 200 || !str_contains($v54Anon->body, '"members"'), (string)$v54Anon->status);
$admin->get('index.php?p=rpt.sales_customer_detail&dates=this_year');
Checks::true('Sales by Customer Detail: the Member type filter (All members, the member types, Non-members)', $admin->status === 200 && str_contains($admin->body, 'name="member_type"')
    && str_contains($admin->body, 'All members') && str_contains($admin->body, 'Non-members') && str_contains($admin->body, '>Regular<'));
$admin->get('index.php?p=rpt.sales_customer_detail&dates=this_year&member_type=members');
Checks::true('...run for All members: named in the heading', $admin->status === 200 && str_contains($admin->body, 'All members') && !preg_match('/SQLSTATE|Fatal error|Warning:/', $admin->body));
$admin->get('index.php?p=rpt.sales_customer_type_detail&dates=this_year');
Checks::true('Sales by Customer Detail Group by Customer/Member Type opens with its type groups', $admin->status === 200
    && str_contains($admin->body, 'Sales by Customer Detail Group by Customer/Member Type') && preg_match('/ members<\/td>|Walk-in sales|customers<\/td>|Customers with no type/', $admin->body)
    && !preg_match('/Something went wrong|SQLSTATE|Fatal error|Warning:/', $admin->body));
$admin->get('index.php?p=home.reports');
Checks::true('...listed in the Report Center', str_contains($admin->body, 'Sales by Customer Detail Group by Customer/Member Type'));

// ======================================================================================== v55
Checks::section('v55 Upload Bill Balances: recurring, installment, one-time and fixed share capital balances from a file, reviewed before they are recorded');
$v55Org = ['class_id' => $classId];
$admin->get('water/views/bill_balance_upload.php');
Checks::true('Water Billing > Billing > Upload Bill Balances opens', $admin->status === 200 && str_contains($admin->body, '<h1 class="page-title">Upload Bill Balances</h1>')
    && str_contains($admin->body, 'Recurring Billing') && str_contains($admin->body, 'Installment Billing') && str_contains($admin->body, 'One-Time Billing') && str_contains($admin->body, 'Fixed Share Capital Billing')
    && !preg_match('/(Fatal error|Warning:|Notice:|SQLSTATE)/', $admin->body), substr(strip_tags($admin->body), 0, 200));
Checks::true('...in the Billing menu, after Fixed Share Capital Billing', (bool)preg_match('/Fixed Share Capital Billing.{0,600}Upload Bill Balances/s', $admin->body));
foreach (['recurring_bill', 'installment_bill', 'one_time_billing', 'share_capital_billing'] as $v55Page) {
    $admin->get('water/views/' . $v55Page . '.php');
    Checks::true($v55Page . ': an Upload Balances button to the page', $admin->status === 200 && str_contains($admin->body, 'href="bill_balance_upload.php"'));
}
$tplWide = ltrim($admin->get('water/process/billBalanceUpload.php?action=template&layout=wide&format=csv')->body, "\xEF\xBB\xBF");
$tplLong = ltrim($admin->get('water/process/billBalanceUpload.php?action=template&layout=long&format=csv')->body, "\xEF\xBB\xBF");
Checks::true('the CSV templates: one row per member (a balance column for each billing type) and one row per balance (a Billing type column)',
    str_starts_with($tplWide, 'account_no,member_name,recurring_balance,recurring_code,installment_balance,installment_code,installments,payment_mode,one_time_balance,one_time_code,share_capital_balance')
    && str_starts_with($tplLong, 'account_no,member_name,billing_type,charge_code,balance,bill_date,due_date'), substr($tplWide, 0, 120));
Checks::true('...and the Excel templates', str_starts_with($admin->get('water/process/billBalanceUpload.php?action=template&layout=wide&format=xlsx')->body, 'PK')
    && str_starts_with($admin->get('water/process/billBalanceUpload.php?action=template&layout=long&format=xlsx')->body, 'PK'));
$v55Date = date('Y-m-d', strtotime($today . ' -3 days'));
if (date('j', strtotime($v55Date)) === '1') {
    $v55Date = date('Y-m-d', strtotime($v55Date . ' -1 day'));
}
$v55Due = date('Y-m-d', strtotime($v55Date . ' +15 days'));
$v55Rec = (string)$q('SELECT c.code FROM recurring_plans p JOIN bill_codes c ON c.code_id = p.bill_code_id WHERE p.plan_id = (SELECT plan_id FROM recurring_subscriptions WHERE member_id = :f ORDER BY subscription_id LIMIT 1)', ['f' => $F]);
$v55Meter = (string)$q('SELECT code FROM bill_codes WHERE code_id = :c', ['c' => $meterCode]);
$v55Fee = (string)$q('SELECT code FROM bill_codes WHERE code_id = :c', ['c' => $memCode]);
$v55Stock = (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = (SELECT item_id FROM bill_codes WHERE code_id = :c)', ['c' => $meterCode]);
$v55Csv = sys_get_temp_dir() . '/e2e_balances_' . bin2hex(random_bytes(4)) . '.csv';
file_put_contents($v55Csv, "Account No,Member Name,Recurring,Recurring Code,Installment Balance,Installment Code,Installments,Payment Mode,One-Time Balance,One-Time Code,Share Capital,Bill Date,Due Date\n"
    . $acctNo($A) . ",,40.00,$v55Rec,,,,,,,15.00,,$v55Due\n"
    . $acctNo($B) . ",,,,900.00,$v55Meter,3,monthly,,,20.00,,$v55Due\n"
    . $acctNo($D) . ",,,,,,,,250.00,$v55Fee,,,$v55Due\n"
    . $acctNo($E) . ",,,,,,,,,,35.00,,\n"
    . $acctNo($F) . ",,75.00,$v55Rec,,,,,,,,,\n"
    . "99999999,Nobody,10,$v55Rec,,,,,,,,,\n");
$v55Before = ['rb' => (int)$q('SELECT COUNT(*) FROM recurring_bills'), 'ib' => (int)$q('SELECT COUNT(*) FROM installment_bills'), 'ob' => (int)$q('SELECT COUNT(*) FROM one_time_bills'),
    'sb' => (int)$q('SELECT COUNT(*) FROM share_capital_bills'), 'tx' => (int)$q('SELECT COUNT(*) FROM transactions')];
$upload($admin, 'water/process/billBalanceUpload.php', ['action' => 'read', 'bill_date' => $v55Date, 'installments' => '1', 'payment_mode' => 'Monthly', 'class_id' => (string)$classId], $v55Csv);
$v55Lines = (array)($admin->json['rows'] ?? []);
$v55Bad = array_values(array_filter($v55Lines, fn($l) => $l['errors']));
Checks::true('the file read for review: 6 rows of 1 or 2 balances make 8 lines, each with its row; 2 in red (share capital of a non-member, no such account)',
    count($v55Lines) === 8 && ($admin->json['bad'] ?? -1) === 2 && array_column($v55Lines, 'ref') === ['Row 2', 'Row 2', 'Row 3', 'Row 3', 'Row 4', 'Row 5', 'Row 6', 'Row 7']
    && str_contains(implode(' ', $v55Bad[0]['errors'] ?? []), 'not a cooperative member') && str_contains(implode(' ', $v55Bad[1]['errors'] ?? []), 'No water-service account'),
    json_encode(array_map(fn($l) => [$l['ref'], $l['values']['billing_type'], $l['errors']], $v55Lines)));
Checks::eq('...each line with its billing type (the group added up on the page)', ['recurring', 'share_capital', 'installment', 'share_capital', 'one_time', 'share_capital', 'recurring', 'recurring'], array_column($v55Lines, 'group'));
Checks::eq('...the cells a line does not use (an installment uses the installments and the payment mode)', ['share_capital_account'], $v55Lines[2]['off'] ?? null);
$v55Keep = [];
foreach ($v55Lines as $l) {
    if (!$l['errors']) {
        $v55Keep[] = ['_line' => $l['line'], '_ref' => $l['ref']] + $l['values'];
    }
}
$v55Defaults = ['bill_date' => $v55Date, 'due_date' => '', 'recurring_code' => '', 'installment_code' => '', 'one_time_code' => '', 'installments' => '1', 'payment_mode' => 'Monthly'] + $v55Org;
$admin->postJson('water/process/billBalanceUpload.php', ['action' => 'check', 'rows' => $v55Keep, 'defaults' => $v55Defaults]);
Checks::eq('...the lines in red removed: checked again, none with a problem', 0, (int)($admin->json['bad'] ?? -1));
$v55Fix = $v55Keep;
$v55Fix[0]['balance'] = 'forty';
$admin->postJson('water/process/billBalanceUpload.php', ['action' => 'check', 'rows' => $v55Fix, 'defaults' => $v55Defaults]);
Checks::true('...a cell corrected wrongly is in red again (checked as it is typed)', (int)($admin->json['bad'] ?? -1) === 1 && in_array('balance', $admin->json['rows'][0]['cells'] ?? [], true));
$admin->postJson('water/process/billBalanceUpload.php', ['action' => 'check', 'rows' => $v55Keep, 'defaults' => ['class_id' => ''] + $v55Defaults]);
Checks::true('no class chosen: said above the lines', str_contains(implode(' ', (array)($admin->json['general'] ?? [])), 'class'));
$admin->postJson('water/process/billBalanceUpload.php', ['action' => 'post', 'rows' => $v55Keep, 'defaults' => $v55Defaults, 'operation_token' => 'stale', 'file' => 'balances.csv']);
Checks::true('recording with a stale form is refused', ($admin->json['success'] ?? true) === false && (int)$q('SELECT COUNT(*) FROM one_time_bills') === $v55Before['ob']);
$v55Token = preg_match('/token: "([0-9a-f]+)"/', $admin->get('water/views/bill_balance_upload.php')->body, $mm) ? $mm[1] : '';
$admin->postJson('water/process/billBalanceUpload.php', ['action' => 'post', 'rows' => $v55Keep, 'defaults' => $v55Defaults, 'operation_token' => $v55Token, 'file' => 'balances.csv']);
$v55Upload = (int)$q('SELECT MAX(upload_id) FROM water_balance_uploads');
Checks::true('Record balances: the six good lines recorded, back to the page with the upload', ($admin->json['success'] ?? false) === true && str_contains((string)($admin->json['redirect'] ?? ''), 'upload=' . $v55Upload),
    $admin->json['error'] ?? substr($admin->body, 0, 300));
Checks::eq('...two recurring bills, an installment contract, a one-time bill and two share capital bills',
    [2, 1, 1, 2], [(int)$q('SELECT COUNT(*) FROM recurring_bills') - $v55Before['rb'], (int)$q('SELECT COUNT(*) FROM installment_bills') - $v55Before['ib'],
        (int)$q('SELECT COUNT(*) FROM one_time_bills') - $v55Before['ob'], (int)$q('SELECT COUNT(*) FROM share_capital_bills') - $v55Before['sb']]);
$v55U = $row('SELECT * FROM water_balance_uploads WHERE upload_id = :u', ['u' => $v55Upload]);
Checks::true('...kept as an upload: its number, the file, 6 balances, 1,315.00', $v55U && preg_match('/^BAL-\d{5}$/', (string)$v55U['upload_no']) && $v55U['file_name'] === 'balances.csv'
    && (int)$v55U['line_count'] === 6 && $v55U['total_amount'] === '1315.00', json_encode($v55U));
$v55L = array_column(DB::all('SELECT * FROM water_balance_upload_lines WHERE upload_id = :u ORDER BY line_no', ['u' => $v55Upload]), null, 'billing_type');
$v55Posted = 0;
foreach (DB::all("SELECT * FROM water_balance_upload_lines WHERE upload_id = :u AND billing_type <> 'share_capital'", ['u' => $v55Upload]) as $l) {
    $src = ['recurring' => 'recurring_bill', 'installment' => 'installment_bill', 'one_time' => 'one_time_bill'][$l['billing_type']];
    $w = $row("SELECT w.*, t.total, t.txn_date FROM water_postings w JOIN transactions t ON t.id = w.txn_id WHERE w.source_type = :s AND w.source_id = :i AND w.status = 'posted'", ['s' => $src, 'i' => (string)$l['bill_id']]);
    $cr = $w ? (string)$q('SELECT a.code FROM journal_lines j JOIN accounts a ON a.id = j.account_id WHERE j.txn_id = :t AND j.credit > 0', ['t' => $w['txn_id']]) : '';
    $v55Posted += $w && $money($w['total']) === $money($l['amount']) && $w['txn_date'] === $v55Date && $txnBalanced((int)$w['txn_id']) && $cr === '39999' ? 1 : 0;
}
Checks::eq('...each recurring, installment and one-time balance with its invoice dated the bill date, Dr A/R, Cr 39999 Legacy Water Balances Clearing', 4, $v55Posted);
Checks::eq('...the share capital balances with no journal entry (four documents for six balances)', 4, (int)$q('SELECT COUNT(*) FROM transactions') - $v55Before['tx']);
Checks::eq('...a material\'s balance moves no stock', $v55Stock, (float)$q('SELECT COALESCE(SUM(qty_on_hand), 0) FROM item_site_stock WHERE item_id = (SELECT item_id FROM bill_codes WHERE code_id = :c)', ['c' => $meterCode]));
Checks::eq('...account A, not enrolled in the plan: its recurring balance on an ended subscription', 'ended',
    (string)$q("SELECT s.status FROM recurring_bills b JOIN recurring_subscriptions s ON s.subscription_id = b.subscription_id JOIN water_balance_upload_lines l ON l.bill_id = b.bill_id AND l.billing_type = 'recurring'
                 WHERE l.upload_id = :u AND l.water_account_id = :a", ['u' => $v55Upload, 'a' => $A]));
Checks::eq('...account F, enrolled: on its active subscription', 'active',
    (string)$q("SELECT s.status FROM recurring_bills b JOIN recurring_subscriptions s ON s.subscription_id = b.subscription_id JOIN water_balance_upload_lines l ON l.bill_id = b.bill_id AND l.billing_type = 'recurring'
                 WHERE l.upload_id = :u AND l.water_account_id = :a", ['u' => $v55Upload, 'a' => $F]));
// each installment on the due date's day of its month, or the month's last day when it is shorter (a due date on the
// 29th to the 31st: strtotime('+1 month') would run into the next month)
$v55Month = function (string $d, int $n): string {
    $first = date('Y-m-01', strtotime(substr($d, 0, 7) . '-01 +' . $n . ' month'));
    return substr($first, 0, 8) . sprintf('%02d', min((int)substr($d, 8, 2), (int)date('t', strtotime($first))));
};
Checks::eq('...account B: three monthly installments of 300.00 from the due date', [[$v55Due, '300.00'], [$v55Month($v55Due, 1), '300.00'], [$v55Month($v55Due, 2), '300.00']],
    array_map(fn($s) => [$s['due_date'], $s['amount']], DB::all('SELECT s.* FROM installment_schedules s JOIN water_balance_upload_lines l ON l.bill_id = s.installment_id AND l.billing_type = \'installment\' WHERE l.upload_id = :u ORDER BY s.due_date', ['u' => $v55Upload])));
$admin->get('water/views/bill_balance_upload.php?upload=' . $v55Upload);
Checks::true('the upload listed with its lines, the bill each made and what is still unpaid', $admin->status === 200 && str_contains($admin->body, (string)$v55U['upload_no']) && str_contains($admin->body, 'Unpaid now')
    && substr_count($admin->body, 'data-label="Line"') === 6 && !preg_match('/(Fatal error|Warning:|Notice:|SQLSTATE)/', $admin->body));
$upload($admin, 'water/process/billBalanceUpload.php', ['action' => 'read', 'bill_date' => $v55Date, 'installments' => '1', 'payment_mode' => 'Monthly', 'class_id' => (string)$classId], $v55Csv);
Checks::eq('the same file read again: every balance recorded is in red (uploaded already), with the two lines of before', 8, (int)($admin->json['bad'] ?? -1));
Checks::true('...naming the upload', str_contains(implode(' ', array_merge(...array_map(fn($l) => $l['errors'], (array)($admin->json['rows'] ?? [])))), 'Uploaded already: ' . $v55U['upload_no'])
    || str_contains(implode(' ', array_merge(...array_map(fn($l) => $l['errors'], (array)($admin->json['rows'] ?? [])))), 'already has'));
// the cashier collects the balances as any bill
$admin->get('water/process/getAllReceivables.php?member_id=' . $D);
$v55Otb = (int)$v55L['one_time']['bill_id'];
$v55Item = array_values(array_filter((array)$admin->json, fn($i) => ($i['db_type'] ?? '') === 'onetime' && (int)$i['db_id'] === $v55Otb));
Checks::true('the cashier lists account D\'s one-time balance', count($v55Item) === 1 && $money($v55Item[0]['balance']) === 250.0);
$admin->postJson('water/process/processUnifiedPayment.php', ['member_id' => $D, 'items' => [['type' => 'onetime', 'id' => $v55Otb]], 'tendered' => 250, 'transaction_date' => $today,
    'idempotency_key' => 'e2e' . bin2hex(random_bytes(10))] + $v55Org);
$v55Inv = (int)$q("SELECT txn_id FROM water_postings WHERE source_type = 'one_time_bill' AND source_id = :s AND status = 'posted' ORDER BY id LIMIT 1", ['s' => (string)$v55Otb]);
Checks::true('...collects it in full: the bill paid, its invoice settled', ($admin->json['success'] ?? false) === true && (string)$q('SELECT status FROM one_time_bills WHERE bill_id = :b', ['b' => $v55Otb]) === 'paid'
    && $openOf($v55Inv) < 0.005, $admin->json['error'] ?? substr($admin->body, 0, 200));
$v55Sched = $row('SELECT s.* FROM installment_schedules s WHERE s.installment_id = :i ORDER BY s.due_date LIMIT 1', ['i' => $v55L['installment']['bill_id']]);
$admin->postJson('water/process/processUnifiedPayment.php', ['member_id' => $B, 'items' => [['type' => 'installment', 'id' => (int)$v55Sched['schedule_id']]], 'tendered' => 300, 'transaction_date' => $today,
    'idempotency_key' => 'e2e' . bin2hex(random_bytes(10))] + $v55Org);
Checks::true('...and the first installment of account B\'s balance', ($admin->json['success'] ?? false) === true && (string)$q('SELECT status FROM installment_schedules WHERE schedule_id = :s', ['s' => $v55Sched['schedule_id']]) === 'paid',
    $admin->json['error'] ?? substr($admin->body, 0, 200));
$admin->get('water/process/getAllReceivables.php?member_id=' . $E);
Checks::true('...account E\'s share capital balance is an open item (collected as a deposit)', (bool)array_filter((array)$admin->json, fn($i) => ($i['db_type'] ?? '') === 'sharecap' && (int)$i['db_id'] === (int)$v55L['share_capital']['bill_id']));
$cas->get('water/views/bill_balance_upload.php');
$casBal = (int)$q("SELECT COUNT(*) FROM role_page_access r JOIN pages p ON p.id = r.page_id WHERE p.page_key = 'water.bill_balance_upload' AND r.role_id = :r AND r.allowed = 1", ['r' => $cashierRole]);
Checks::true('the page follows the rights of the roles (a cashier ' . ($casBal ? 'with' : 'without') . ' the page)', $casBal ? $cas->status === 200 : ($cas->status === 403 || !str_contains($cas->url, 'bill_balance_upload')), $cas->status . ' ' . $cas->url);
$v55Anon = new Browser($base, 'anon55');
$v55Anon->postJson('water/process/billBalanceUpload.php', ['action' => 'check', 'rows' => $v55Keep, 'defaults' => $v55Defaults]);
Checks::true('not signed in: refused', $v55Anon->status !== 200 || !str_contains($v55Anon->body, '"rows"'), (string)$v55Anon->status);
@unlink($v55Csv);
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v56
Checks::section('v56 Consolidated Import: members with their savings, loans and bill balances from one file, reviewed in the database, then saved');
$ci = 'index.php?p=coop.consolidated_import';
/** A request of the page (the form fields, a piece of a file); the answer as JSON */
$ciPost = function (Browser $b, array $fields, ?string $piece = null) use ($ci) {
    $ch = $b->handle('POST', $ci, [], false, ['Accept: application/json']);
    $post = $fields + ['_csrf' => $b->csrf()];
    if ($piece !== null) {
        $tmp = sys_get_temp_dir() . '/e2e_ci_' . bin2hex(random_bytes(4));
        file_put_contents($tmp, $piece);
        $post['data'] = new CURLFile($tmp, 'application/octet-stream', 'piece');
    }
    curl_setopt($ch, CURLOPT_POSTFIELDS, $post);
    $r = $b->finish($ch, curl_exec($ch));
    if (isset($tmp)) {
        @unlink($tmp);
    }
    return $r;
};
$admin->get($ci);
Checks::true('Members & Others > Consolidated Import opens: the file, the format, the templates', $admin->status === 200 && str_contains($admin->body, '<h1>Consolidated Import</h1>') && str_contains($admin->body, 'data-ci-pick')
    && str_contains($admin->body, 'Rows under the member') && !preg_match('/(Fatal error|Warning:|Notice:|SQLSTATE)/', $admin->body));
Checks::true('...in the menu after Opening Balances Import', (bool)preg_match('/Opening Balances Import<\/a>\s*<a class="menu-link[^"]*" href="[^"]*coop\.consolidated_import/', $admin->body));
foreach (['index.php?p=coop.members' => 'Member Center', 'index.php?p=coop.members&a=import' => 'Import members', 'index.php?p=sav.accounts&a=import' => 'Import savings',
          'index.php?p=loan.accounts&a=import' => 'Import loans', 'water/views/bill_balance_upload.php' => 'Upload Bill Balances'] as $path => $what) {
    $admin->get($path);
    Checks::true($what . ': a Consolidated Import button', $admin->status === 200 && str_contains($admin->body, 'p=coop.consolidated_import'));
}
$ciTpl = $admin->get($ci . '&t=template&layout=wide&format=csv')->body;
Checks::true('the CSV template of one row per member: the member, two savings accounts on the row', str_starts_with(ltrim($ciTpl, "\xEF\xBB\xBF"), 'member_no,last_name,first_name') && str_contains($ciTpl, 'savings2_code'));
Checks::true('...the Excel templates of both layouts', str_starts_with($admin->get($ci . '&t=template&layout=wide&format=xlsx')->body, 'PK') && str_starts_with($admin->get($ci . '&t=template&layout=long&format=xlsx')->body, 'PK'));
// two water-service accounts whose holders are not members yet
$ciW = DB::all("SELECT pkey, account_number, lastname, firstname FROM water_accounts w WHERE status = 'A' AND account_number <> '' AND lastname <> '' AND firstname <> ''
                 AND NOT EXISTS (SELECT 1 FROM members m WHERE m.party_id = w.party_id) AND pkey NOT IN (" . implode(',', array_merge([0], $accts)) . ") ORDER BY pkey DESC LIMIT 2");
// (the accounts used: in the water records = A/R subledger check at the end)
$accts = array_merge($accts, array_map(fn($w) => (int)$w['pkey'], $ciW));
$ciFee = (string)$q('SELECT code FROM bill_codes WHERE code_id = :c', ['c' => $memCode]);
$ciCsv = "Member No,Last Name,First Name,Middle Name,Birth Date,Member Type,Membership Date,Barangay,City,Province,Water Account,Savings Code,Savings Balance,Savings Account No,One-Time Balance,One-Time Code\n"
    . "E56-001,\"{$ciW[0]['lastname']}\",\"{$ciW[0]['firstname']}\",-,1980-02-03,REG,2019-01-10,Poblacion,San Isidro,Nueva Ecija,{$ciW[0]['account_number']},03,1500,E56-SC-1,320,$ciFee\n"
    . ",,,,,,,,,,,03,250,E56-SC-2,,\n"
    . "E56-002,\"{$ciW[1]['lastname']}\",\"{$ciW[1]['firstname']}\",-,1985-07-08,REG,2020-05-01,San Roque,San Isidro,Nueva Ecija,{$ciW[1]['account_number']},03,800,,,\n"
    . "E56-003,Ilagan,Corazon,-,31/31/1990,REG,2021-01-01,Tabon,San Isidro,Nueva Ecija,,03,abc,,,\n";
$ciPost($admin, ['a' => 'create', 'file_name' => 'members_e2e.csv', 'bytes' => (string)strlen($ciCsv)]);
$ciId = (int)($admin->json['id'] ?? 0);
$ciChunk = (int)($admin->json['chunk'] ?? 0);
Checks::true('a file started: its number, sent in pieces of ' . number_format($ciChunk) . ' bytes', $ciId > 0 && $ciChunk > 0, substr($admin->body, 0, 200));
$ciPost($admin, ['a' => 'chunk', 'id' => (string)$ciId, 'index' => '0'], substr($ciCsv, 0, 100));
$ciPost($admin, ['a' => 'chunk', 'id' => (string)$ciId, 'index' => '2'], substr($ciCsv, 100));
Checks::true('...a piece out of order refused', $admin->status === 422 && str_contains((string)($admin->json['error'] ?? ''), 'went missing'));
$ciPost($admin, ['a' => 'chunk', 'id' => (string)$ciId, 'index' => '0'], $ciCsv);
Checks::eq('...the whole file kept', strlen($ciCsv), (int)($admin->json['have'] ?? 0));
$ciPost($admin, ['a' => 'parse', 'id' => (string)$ciId]);
Checks::true('...read into the database, to the page of the file', str_contains((string)($admin->json['url'] ?? ''), 'id=' . $ciId), substr($admin->body, 0, 300));
Checks::eq('...its rows kept in the database, not in the browser', 4, (int)$q('SELECT COUNT(*) FROM coop_import_raw WHERE batch_id = :b', ['b' => $ciId]));
$admin->get($ci . '&id=' . $ciId);
Checks::true('the page of the file: the columns recognised, the values for the blank cells, the kinds of lines', $admin->status === 200 && str_contains($admin->body, '16 of 16 recognised')
    && str_contains($admin->body, 'Values for the blank cells') && substr_count($admin->body, 'data-ci-tile=') === 5 && !preg_match('/(Fatal error|Warning:|Notice:|SQLSTATE)/', $admin->body));
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'check', 'id' => (string)$ciId]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
$ciSum = (array)($admin->json['summary'] ?? []);
Checks::true('every line checked in steps: 3 members, 4 savings accounts, 1 bill balance; 2 lines in red', ($admin->json['done'] ?? false) === true
    && [$ciSum['kinds']['member']['lines'] ?? 0, $ciSum['kinds']['savings']['lines'] ?? 0, $ciSum['kinds']['bill']['lines'] ?? 0, $ciSum['bad'] ?? 0] === [3, 4, 1, 2], json_encode($ciSum));
$admin->get($ci . '&a=lines&id=' . $ciId . '&kind=member&bad=1');
$ciBad = $admin->json['lines'][0] ?? [];
Checks::true('...the member in red: its date of birth (red cell)', ($admin->json['total'] ?? 0) === 1 && in_array('birth_date', $ciBad['cells'] ?? [], true) && str_contains(implode(' ', $ciBad['errors'] ?? []), 'not a date'));
$ciPost($admin, ['a' => 'edit', 'id' => (string)$ciId, 'line' => (string)$ciBad['id'], 'field' => 'birth_date', 'value' => '1990-03-31']);
$ciNow = array_values(array_filter((array)($admin->json['lines'] ?? []), fn($l) => $l['id'] === $ciBad['id']));
Checks::true('...corrected in the review: checked again at once, good', ($ciNow[0]['errors'] ?? ['x']) === [] && ($admin->json['summary']['bad'] ?? -1) === 1);
$admin->get($ci . '&a=lines&id=' . $ciId . '&kind=savings&bad=1');
$ciSav = $admin->json['lines'][0] ?? [];
Checks::true('...the savings balance "abc" in red', in_array('savings_balance', $ciSav['cells'] ?? [], true));
$ciPost($admin, ['a' => 'remove', 'id' => (string)$ciId, 'line' => (string)$ciBad['id']]);
Checks::true('a member removed with its savings account', count((array)($admin->json['removed'] ?? [])) === 2 && ($admin->json['summary']['bad'] ?? -1) === 0);
$ciPost($admin, ['a' => 'restore', 'id' => (string)$ciId, 'lines' => implode(',', (array)$admin->json['removed'])]);
Checks::eq('...put back', 2, count((array)($admin->json['restored'] ?? [])));
$ciPost($admin, ['a' => 'edit', 'id' => (string)$ciId, 'line' => (string)$ciSav['id'], 'field' => 'savings_balance', 'value' => '600']);
Checks::eq('...its balance corrected: no line in red', 0, (int)($admin->json['summary']['bad'] ?? -1));
Checks::true('...the class of the bill balance asked above the lines', str_contains(implode(' ', (array)($admin->json['summary']['general'] ?? [])), 'class'));
$admin->post($ci . '&id=' . $ciId, ['_csrf' => $admin->csrf(), 'action' => 'options', 'id' => (string)$ciId, 'cut_off_date' => $today, 'savings_txn_code' => 'INI', 'balancing_account' => '3900',
    'class_id' => (string)$classId, 'installments' => '1', 'payment_mode' => 'Monthly']);
Checks::true('the values for the blank cells kept (every line to be checked again)', str_contains($admin->url, 'id=' . $ciId) && str_contains($admin->body, 'every line is checked again'));
$cas->get($ci);
$casCi = (int)$q("SELECT COUNT(*) FROM role_page_access r JOIN pages p ON p.id = r.page_id WHERE p.page_key = 'coop.consolidated_import' AND r.role_id = :r AND r.allowed = 1 AND r.can_create = 1", ['r' => $cashierRole]);
$ciPost($cas, ['a' => 'save', 'id' => (string)$ciId]);
Checks::true('a user without the right may not save (a cashier ' . ($casCi ? 'with' : 'without') . ' Create)', $cas->status !== 200 && (int)$q("SELECT COUNT(*) FROM members WHERE member_no LIKE 'E56-%'") === 0, $cas->status . ' ' . substr($cas->body, 0, 120));
$ciPost($admin, ['a' => 'save', 'id' => (string)$ciId]);
Checks::true('saving refused until the lines are checked again', $admin->status === 422 && str_contains((string)($admin->json['error'] ?? ''), 'not checked yet'));
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'check', 'id' => (string)$ciId]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
Checks::true('...checked again: ready', ($admin->json['summary']['ready'] ?? false) === true, json_encode($admin->json['summary']['general'] ?? $admin->json));
$ciTx = (int)$q('SELECT COALESCE(MAX(id), 0) FROM transactions');
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'save', 'id' => (string)$ciId]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
Checks::true('Save: every member saved, in steps', ($admin->json['done'] ?? false) === true && ($admin->json['saved'] ?? 0) === 3, substr($admin->body, 0, 300));
$ciM = DB::all("SELECT member_no, status, party_id, water_account_id FROM members WHERE member_no LIKE 'E56-%' ORDER BY member_no");
Checks::eq('...three Active members', [['E56-001', 'active'], ['E56-002', 'active'], ['E56-003', 'active']], array_map(fn($m) => [$m['member_no'], $m['status']], $ciM));
Checks::true('...the first two the same persons as the holders of their water-service accounts', (int)$ciM[0]['water_account_id'] === (int)$ciW[0]['pkey'] && (int)$ciM[0]['party_id'] === (int)$q('SELECT party_id FROM water_accounts WHERE pkey = :p', ['p' => $ciW[0]['pkey']])
    && (int)$ciM[1]['party_id'] === (int)$q('SELECT party_id FROM water_accounts WHERE pkey = :p', ['p' => $ciW[1]['pkey']]));
Checks::eq('...their share capital accounts with their balances (two for the first member, one on the row under it)', [['E56-001', '1500.00'], ['E56-001', '250.00'], ['E56-002', '800.00'], ['E56-003', '600.00']],
    array_map(fn($r) => [$r['member_no'], $r['balance']], DB::all("SELECT m.member_no, a.balance FROM sav_accounts a JOIN members m ON m.id = a.member_id WHERE m.member_no LIKE 'E56-%' ORDER BY m.member_no, a.balance DESC")));
Checks::eq('...the first member\'s one-time balance on its water account', 320.0, $money($q("SELECT SUM(total_amount) FROM one_time_bills WHERE member_id = :m AND status = 'unpaid'", ['m' => $ciW[0]['pkey']])));
Checks::true('...every voucher balanced', !(int)$q('SELECT COUNT(*) FROM (SELECT txn_id FROM journal_lines WHERE txn_id > :t GROUP BY txn_id HAVING ABS(SUM(debit - credit)) >= 0.005) x', ['t' => $ciTx]));
$admin->get($ci . '&id=' . $ciId);
Checks::true('the page of the file: Saved, what each line became', str_contains($admin->body, 'class="ci-done') && str_contains($admin->body, '3 member(s), 4 savings account(s), 0 time deposit(s), 0 loan(s) and 1 bill balance(s)'));
$admin->get($ci . '&a=lines&id=' . $ciId . '&kind=savings&status=saved');
Checks::true('...each savings line with its account no.', ($admin->json['total'] ?? 0) === 4 && !array_filter((array)$admin->json['lines'], fn($l) => !str_starts_with($l['saved_ref'], 'Account ')));
$ciPost($admin, ['a' => 'save', 'id' => (string)$ciId]);
Checks::true('...saved once', $admin->status === 422 && str_contains((string)($admin->json['error'] ?? ''), 'saved already'));
$admin->get($ci);
Checks::true('the files read: listed with their state', str_contains($admin->body, (string)$q('SELECT batch_no FROM coop_import_batches WHERE id = :b', ['b' => $ciId])) && str_contains($admin->body, 'is-saved'));
$ciAnon = new Browser($base, 'anon56');
$ciAnon->get($ci . '&a=lines&id=' . $ciId . '&kind=member');
Checks::true('not signed in: refused', !str_contains($ciAnon->body, '"lines"'), (string)$ciAnon->status);
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v57
Checks::section('v57 Bill Accounts Center, the import of the chart of accounts, the address sub-group on the member form, the water bill receipt on Letter paper');
require_once __DIR__ . '/../../water/common/individualSoaHelpers.php';
$ba = 'index.php?p=bill.accounts';
$admin->get($ba);
Checks::true('Water Billing > Billing > Bill Accounts Center opens on the open bills: Account No., Name, Description, Bill Date, Invoice No., Due Date, Amount, Paid, Balance, Status',
    $admin->status === 200 && str_contains($admin->body, '<h1>Bill Accounts Center</h1>') && str_contains($admin->body, 'class="table sv-grid ba-grid"')
    && (bool)preg_match('/Account No\.<\/th><th>Name<\/th>.*Description<\/th>.*Bill Date<\/th>.*Invoice No\.<\/th>.*Due Date<\/th>.*Amount<\/th>.*Paid<\/th>.*Balance<\/th>.*Status<\/th>/s', $admin->body)
    && !preg_match('/(Fatal error|Warning:|Notice:|SQLSTATE)/', $admin->body), substr(strip_tags($admin->body), 0, 200));
Checks::true('...in the menu after Billing Management', (bool)preg_match('/Billing Management<\/a>\s*<a class="menu-link[^"]*" href="[^"]*p=bill\.accounts"/', $admin->body));
Checks::true('...the filters: bill status, bill code, zone, address sub-group, members or customers, bill type, bill dates, sort',
    str_contains($admin->body, 'name="status"') && str_contains($admin->body, 'name="code"') && str_contains($admin->body, 'name="zone"') && str_contains($admin->body, 'name="subgroup"')
    && str_contains($admin->body, 'name="holder"') && str_contains($admin->body, 'name="type"') && str_contains($admin->body, 'name="from"') && str_contains($admin->body, 'name="sort"')
    && str_contains($admin->body, 'Closed (fully paid)'));
// an account with open bills: the center's balance is the Statement of Account's
$baAcct = 0;
foreach ($accts as $a) {
    if (isoa_open_invoices(DB::pdo(), [$a], '2099-12-31')) {
        $baAcct = $a;
        break;
    }
}
$baNo = (string)$q('SELECT account_number FROM water_accounts WHERE pkey = :p', ['p' => $baAcct]);
$soaOpen = 0;
foreach (isoa_open_invoices(DB::pdo(), [$baAcct], '2099-12-31') as $i) {
    $soaOpen += (int)$i['balance_cents'];
}
$baTot = BillAccounts::totals(BillAccounts::filters(['q' => $baNo]));
Checks::eq('the open bills of an account: the same invoices and balance as its Statement of Account', [count(isoa_open_invoices(DB::pdo(), [$baAcct], '2099-12-31')), number_format($soaOpen / 100, 2, '.', '')],
    [$baTot['n'], number_format((float)$baTot['balance'], 2, '.', '')]);
$admin->get($ba . '&q=' . rawurlencode($baNo) . '&partial=1');
Checks::true('...the search as you type answers the lines and their totals', $admin->status === 200 && !str_contains($admin->body, '<html') && str_contains($admin->body, 'data-no="' . $baNo . '"')
    && str_contains($admin->body, 'Balance <strong>' . number_format((float)$baTot['balance'], 2) . '</strong>'));
$admin->get($ba . '&status=all&q=' . rawurlencode($baNo) . '&export=csv');
$baCsv = array_map(fn($l) => str_getcsv($l, ',', '"', ''), array_values(array_filter(explode("\n", preg_replace('/^\xEF\xBB\xBF/', '', $admin->body)))));
Checks::true('Export to CSV: the columns of the center, a line per bill, the total', ($baCsv[0] ?? []) === ['Account No.', 'Name', 'Description', 'Bill Date', 'Invoice No.', 'Due Date', 'Amount', 'Paid', 'Balance', 'Status']
    && count($baCsv) === BillAccounts::totals(BillAccounts::filters(['status' => 'all', 'q' => $baNo]))['n'] + 2 && str_starts_with((string)end($baCsv)[0], 'Total: '), implode(' | ', $baCsv[0] ?? []));
$admin->get($ba . '&status=all&export=xlsx');
Checks::true('Export to Excel: a workbook', $admin->status === 200 && str_starts_with($admin->body, 'PK'));
$admin->get($ba . '&status=all&a=print');
Checks::true('Print / PDF: the bills found, landscape, with the totals', $admin->status === 200 && str_contains($admin->body, 'BILL ACCOUNTS') && str_contains($admin->body, 'Print or save as PDF')
    && str_contains($admin->body, '@page { size: landscape;') && str_contains($admin->body, 'class="table table-sm ba-print-table"'));
$admin->get('water/views/generate_soa.php?tab=individual&account=' . rawurlencode($baNo));
Checks::true('Statement (a line of the center): the Individual Statement of Account of the account', $admin->status === 200 && str_contains($admin->body, 'isoaPreset'));
$baAnon = new Browser($base, 'anon57');
$baAnon->get($ba . '&partial=1');
Checks::true('not signed in: no bills', !str_contains($baAnon->body, 'ba-grid'));

// the chart of accounts: Import beside New account; the file reviewed, a line in red corrected and one removed, then saved
$admin->get('index.php?p=coa.accounts');
Checks::true('Financial > Chart of Accounts: Import beside New account', (bool)preg_match('/New account<\/a>\s*<a class="btn btn-sm btn-outline-primary" href="[^"]*a=import"/', $admin->body));
$coa = 'index.php?p=coa.accounts&a=import';
$admin->get($coa . '&t=template');
Checks::true('...the CSV template', str_starts_with(preg_replace('/^\xEF\xBB\xBF/', '', $admin->body), 'code,name,type,parent,normal_balance,with_sl,is_active,description,bank_account_no'));
$coaCsv = "Account Code,Account Title,Account Type,Parent Code,Normal\nE5700,E57 Loans Receivable,Current Asset,,\nE5701,E57 Loans - Regular,Other Current Asset,E5700,\nE5702,E57 Odd,Assets Galore,,\nE5703,E57 Bad parent,Expense,E5799,\n";
$tmp = sys_get_temp_dir() . '/e2e_coa57.csv';
file_put_contents($tmp, $coaCsv);
$ch = $admin->handle('POST', $coa);
curl_setopt($ch, CURLOPT_POSTFIELDS, ['_csrf' => $admin->csrf(), 'step' => 'read', 'existing' => 'update', 'file' => new CURLFile($tmp, 'text/csv', 'e2e_coa57.csv')]);
$admin->finish($ch, curl_exec($ch));
@unlink($tmp);
Checks::true('...the file read for review: four lines, two in red with their reasons, nothing saved', substr_count($admin->body, 'data-csvr-row') === 4 && substr_count($admin->body, 'csvr-rec is-bad') === 2
    && str_contains($admin->body, 'is not an account type') && str_contains($admin->body, 'No account on the chart or in the file has the code') && !(int)$q("SELECT COUNT(*) FROM accounts WHERE code LIKE 'E57%'"));
preg_match('/name="_once" value="([0-9a-f]+)"/', $admin->body, $coaOnce);
$coaRows = [['_line' => 2, 'code' => 'E5700', 'name' => 'E57 Loans Receivable', 'type' => 'Other Current Asset'], ['_line' => 3, 'code' => 'E5701', 'name' => 'E57 Loans - Regular', 'type' => 'Other Current Asset', 'parent' => 'E5700'],
    ['_line' => 4, 'code' => 'E5702', 'name' => 'E57 Odd', 'type' => 'Assets Galore']];
$admin->post($coa, ['_csrf' => $admin->csrf(), 'step' => 'check', 'existing' => 'update', 'rows_json' => json_encode($coaRows)], ['X-CSVR-CHECK: 1']);
Checks::true('...checked again as the cells change (the line removed is gone, the bad type still red)', ($admin->json['rows'][2]['bad'] ?? null) === true && ($admin->json['rows'][0]['bad'] ?? null) === false && count($admin->json['rows'] ?? []) === 3);
$coaRows[2]['type'] = 'Other Asset';
$admin->post($coa, ['_csrf' => $admin->csrf(), '_once' => $coaOnce[1] ?? '', 'step' => 'post', 'existing' => 'update', 'file_name' => 'e2e_coa57.csv', 'rows_json' => json_encode($coaRows)]);
Checks::true('...saved: the accounts on the chart, the sub-account under its main account', str_contains($admin->body, 'Chart of accounts imported: 3 added')
    && (string)$q("SELECT p.code FROM accounts a JOIN accounts p ON p.id = a.parent_id WHERE a.code = 'E5701'") === 'E5700' && (string)$q("SELECT account_type FROM accounts WHERE code = 'E5702'") === 'Other Asset', substr(strip_tags($admin->body), 0, 300));

// the address sub-group: added and renamed right on the member form
$sgMember = (int)$q("SELECT id FROM members WHERE water_account_id IS NOT NULL ORDER BY id LIMIT 1");
$admin->get('index.php?p=coop.member&id=' . $sgMember . '&dtab=water');
Checks::true('Member Information > Water Defaults: the address sub-group box with Rename and Add in it', $admin->status === 200 && str_contains($admin->body, 'data-subgroup-inline') && str_contains($admin->body, 'data-sgi="edit"')
    && str_contains($admin->body, 'data-sgi="new"') && str_contains($admin->body, 'All sub-groups: order, switch off, delete'));
$admin->postJson('water/process/addressSubgroups.php', ['action' => 'save', 'name' => 'E57 Purok Uno', 'sort_order' => 10, 'is_active' => true, 'page_key' => 'coop.member']);
$sgId = (int)$q("SELECT id FROM coop_lists WHERE list_key = 'address_subgroup' AND name = 'E57 Purok Uno'");
Checks::true('...a new sub-group added from the box', ($admin->json['success'] ?? false) === true && $sgId > 0);
$sgWater = (int)$q('SELECT water_account_id FROM members WHERE id = :m', ['m' => $sgMember]);
DB::run("UPDATE water_accounts SET address_subgroup = 'E57 Purok Uno' WHERE pkey = :w", ['w' => $sgWater]);
DB::run("UPDATE members SET address_subgroup = 'E57 Purok Uno' WHERE id = :m", ['m' => $sgMember]);
$admin->postJson('water/process/addressSubgroups.php', ['action' => 'save', 'id' => $sgId, 'name' => 'E57 Purok 1', 'sort_order' => 10, 'is_active' => true, 'page_key' => 'coop.member']);
Checks::true('...the chosen one renamed from the box: the member and its water-service account take the new name', ($admin->json['success'] ?? false) === true
    && (string)$q('SELECT address_subgroup FROM members WHERE id = :m', ['m' => $sgMember]) === 'E57 Purok 1' && (string)$q('SELECT address_subgroup FROM water_accounts WHERE pkey = :w', ['w' => $sgWater]) === 'E57 Purok 1');

// the water bill / collection receipt on plain paper (Printed): Letter, portrait, no header or footer, black
if ($rF !== '') {
    $admin->get('water/views/collection_receipt.php?receipt_no=' . rawurlencode($rF) . '&type=printed');
    Checks::true('the water bill / collection receipt on plain paper: Letter, portrait, the two copies one above the other', $admin->status === 200 && substr_count($admin->body, '<section class="wb-copy"') === 2
        && str_contains($admin->body, 'Letter 8.5 &times; 11 in, portrait, two copies') && str_contains($admin->body, 'Cooperative&#039;s Copy') && str_contains($admin->body, 'Consumer&#039;s Copy'));
    preg_match('/href="\.\.\/resources\/css\/(cowassco_measured_receipt\.css[^"]*)"/', $admin->body, $rcss);
    $admin->get('water/resources/css/' . html_entity_decode($rcss[1] ?? 'cowassco_measured_receipt.css'));
    Checks::true('...printed with no margins of the browser (no header or footer), black text, bold Courier New', str_contains($admin->body, '@page { size: 8.5in 11in; margin: 0; }') && str_contains($admin->body, '--wb-ink: #000')
        && str_contains($admin->body, '"Courier New"') && str_contains($admin->body, 'font-weight: 700'));
    $admin->get('water/views/collection_receipt.php?receipt_no=' . rawurlencode($rF) . '&type=preprinted');
    Checks::true('...on a pre-printed form (version 61): the water bill form 8.5 x 4 in, the entries in black Arial Bold', $admin->status === 200 && str_contains($admin->body, '@page{margin:0}')
        && str_contains($admin->body, 'wrl-sans wrl-bold') && substr_count($admin->body, 'data-f="account"') === 2 && str_contains($admin->body, 'on the water bill form, 8.5 &times; 4 in'));
}
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v58
Checks::section('v58 Consolidated Import: the cut-off date of each row, time deposits in the file');
$admin->get($ci);
Checks::true('Consolidated Import: five kinds, time deposits among them; the format explains the Cut-Off Date column and the time deposit columns', $admin->status === 200
    && substr_count($admin->body, 'class="ci-kind"') === 5 && str_contains($admin->body, '<strong>Time deposits</strong>') && str_contains($admin->body, '<code>Cut-Off Date</code> column dates what a row brings')
    && str_contains($admin->body, '<code>td_principal</code>') && !preg_match('/(Fatal error|Warning:|Notice:|SQLSTATE)/', $admin->body));
$admin->get('index.php?p=sav.td&a=import');
Checks::true('Import time deposits: a Consolidated Import button', $admin->status === 200 && str_contains($admin->body, 'p=coop.consolidated_import'));
$ciTpl = ltrim($admin->get($ci . '&t=template&layout=long&format=csv')->body, "\xEF\xBB\xBF");
$ciHead = str_getcsv(strtok($ciTpl, "\n"), ',', '"', '');
Checks::true('the template of rows under the member: a time deposit on its own row, the cut-off date in the last column', end($ciHead) === 'cut_off_date'
    && !array_diff(['td_principal', 'td_accrued_interest', 'td_date_deposited', 'td_term', 'td_rate', 'td_maturity_date'], $ciHead), implode(',', $ciHead));
// a time deposit product of the cooperative, with its rate
$e58Td = (int)($q("SELECT id FROM sav_products WHERE code = 'E58'") ?: DB::insert('sav_products', ['code' => 'E58', 'name' => 'E2E Time Deposit', 'product_type' => 'time_deposit', 'is_active' => 1,
    'calendar_days' => 365, 'opening_amount' => '1000']));
if (!$q('SELECT id FROM sav_product_rates WHERE product_id = :p', ['p' => $e58Td])) {
    DB::insert('sav_product_rates', ['product_id' => $e58Td, 'amount_from' => '0', 'amount_to' => '999999999999.99', 'term_from' => 0, 'term_to' => 0, 'effective_date' => '2020-01-01',
        'rate' => '4.0000', 'posting_method' => 'maturity']);
}
Savings::resetProducts();
$cutA = date('Y-m-d', strtotime($today . ' -20 days'));
$cutB = date('Y-m-d', strtotime($today . ' -12 days'));
$dep = date('Y-m-d', strtotime($today . ' -50 days'));
// the layout of the workbook v23 (rows under the member) with its Cut-Off Date column, and the time deposit columns
$ciCsv = "member_no,last_name,first_name,middle_name,birth_date,member_type,membership_date,barangay,city,province,savings_code,savings_balance,savings_account_no,td_principal,TD Accrued Interest,Date Deposit,TD Term,TD Interest Rate,Maturity Date,Cut-Off Date\n"
    . "E58-001,Saldivar,Teresita,-,1983-03-09,REG,2018-04-01,Poblacion,San Isidro,Nueva Ecija,03,1000,E58-SC-1,,,,,,,$cutA\n"
    . ",,,,,,,,,,,,,20000,55.25,$dep,180 days,4.5,,\n"
    . ",,,,,,,,,,03,500,E58-SC-2,,,,,,,$cutB\n"
    . "E58-002,Villaroman,Arnel,-,1979-12-01,REG,2017-08-15,San Roque,San Isidro,Nueva Ecija,03,300,,,,,,,,2026-13-40\n";
$ciPost($admin, ['a' => 'create', 'file_name' => 'cutoff_td_e2e.csv', 'bytes' => (string)strlen($ciCsv)]);
$c58 = (int)($admin->json['id'] ?? 0);
$ciPost($admin, ['a' => 'chunk', 'id' => (string)$c58, 'index' => '0'], $ciCsv);
$ciPost($admin, ['a' => 'parse', 'id' => (string)$c58]);
$admin->get($ci . '&id=' . $c58);
Checks::true('the file read: the columns Cut-Off Date and the time deposit columns recognised, a Time deposits tab', $admin->status === 200 && str_contains($admin->body, '20 of 20 recognised')
    && str_contains($admin->body, 'data-ci-tile="td"') && !preg_match('/(Fatal error|Warning:|Notice:|SQLSTATE)/', $admin->body));
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'check', 'id' => (string)$c58]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
$s58 = (array)($admin->json['summary'] ?? []);
Checks::true('every line checked: 2 members, 3 savings accounts, 1 time deposit (20,000.00); 1 line in red', [$s58['kinds']['member']['lines'] ?? 0, $s58['kinds']['savings']['lines'] ?? 0, $s58['kinds']['td']['lines'] ?? 0,
    $s58['kinds']['td']['total'] ?? '', $s58['bad'] ?? 0] === [2, 3, 1, '20000.00', 1], json_encode($s58));
$admin->get($ci . '&a=lines&id=' . $c58 . '&kind=member&bad=1');
$m58 = $admin->json['lines'][0] ?? [];
Checks::true('...the member whose cut-off date is not a date: in red, its cell', ($m58['cells'] ?? []) === ['cut_off_date'] && str_contains(implode(' ', $m58['errors'] ?? []), 'is not a date'));
$ciPost($admin, ['a' => 'edit', 'id' => (string)$c58, 'line' => (string)($m58['id'] ?? 0), 'field' => 'cut_off_date', 'value' => $cutB]);
Checks::eq('...corrected in the review: no line in red', 0, (int)($admin->json['summary']['bad'] ?? -1));
$admin->get($ci . '&a=lines&id=' . $c58 . '&kind=td');
$t58 = $admin->json['lines'][0] ?? [];
Checks::true('the time deposit line: its principal, accrued interest, date deposited, term and rate; dated by the member\'s cut-off date', ($t58['values']['td_principal'] ?? '') === '20000'
    && ($t58['values']['td_accrued_interest'] ?? '') === '55.25' && ($t58['values']['td_date_deposited'] ?? '') === $dep && str_contains((string)($t58['info'] ?? ''), '180 days at 4.5 %')
    && str_ends_with(strip_tags((string)($t58['info'] ?? '')), 'as of ' . fdate($cutA)), strip_tags((string)($t58['info'] ?? '')));
$admin->get($ci . '&a=lines&id=' . $c58 . '&kind=savings');
$sv58 = array_values((array)($admin->json['lines'] ?? []));
Checks::eq('...the savings line of the row under the member with a cut-off date of its own', [null, $cutB, null], array_map(fn($l) => $l['values']['savings_cut_off_date'] ?? null, $sv58));
$admin->post($ci . '&id=' . $c58, ['_csrf' => $admin->csrf(), 'action' => 'options', 'id' => (string)$c58, 'cut_off_date' => $today, 'savings_txn_code' => 'INI', 'balancing_account' => '3900',
    'class_id' => (string)$classId, 'installments' => '1', 'payment_mode' => 'Monthly']);
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'check', 'id' => (string)$c58]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
Checks::true('...checked again: ready', ($admin->json['summary']['ready'] ?? false) === true, json_encode($admin->json['summary']['general'] ?? $admin->json));
$ciTx = (int)$q('SELECT COALESCE(MAX(id), 0) FROM transactions');
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'save', 'id' => (string)$c58]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
Checks::true('Save: both members saved', ($admin->json['done'] ?? false) === true && ($admin->json['saved'] ?? 0) === 2, substr($admin->body, 0, 300));
$st58 = DB::all("SELECT m.member_no, p.product_type, t.txn_date, t.credit FROM sav_txns t JOIN sav_accounts a ON a.id = t.account_id JOIN sav_products p ON p.id = a.product_id
                  JOIN members m ON m.id = a.member_id WHERE m.member_no LIKE 'E58-%' ORDER BY m.member_no, t.credit DESC");
Checks::eq('the balances entered on their cut-off dates: the member\'s, the row\'s own, the date corrected', [['E58-001', 'time_deposit', $cutA, '20000.00'], ['E58-001', 'share_capital', $cutA, '1000.00'],
    ['E58-001', 'share_capital', $cutB, '500.00'], ['E58-002', 'share_capital', $cutB, '300.00']], array_map(fn($r) => [$r['member_no'], $r['product_type'], $r['txn_date'], $r['credit']], $st58));
$tp58 = DB::row("SELECT p.* FROM td_placements p JOIN sav_accounts a ON a.id = p.account_id JOIN members m ON m.id = a.member_id WHERE m.member_no = 'E58-001'");
Checks::eq('the time deposit placed Active: principal, rate, term, date deposited, maturity date, accrued interest', ['20000.00', '4.5000', 180, $dep, date('Y-m-d', strtotime($dep . ' +180 days')), 'active', '55.25'],
    [$tp58['principal'] ?? null, $tp58['rate'] ?? null, (int)($tp58['term_days'] ?? 0), $tp58['placement_date'] ?? null, $tp58['maturity_date'] ?? null, $tp58['status'] ?? null, $tp58['accrued_interest'] ?? null]);
Checks::eq('...its accrued interest booked on the cut-off date', [$cutA, '55.25'], array_values((array)DB::row('SELECT accrual_date, amount FROM td_accruals WHERE placement_id = :p', ['p' => $tp58['id'] ?? 0])));
Checks::true('...every voucher balanced', !(int)$q('SELECT COUNT(*) FROM (SELECT txn_id FROM journal_lines WHERE txn_id > :t GROUP BY txn_id HAVING ABS(SUM(debit - credit)) >= 0.005) x', ['t' => $ciTx]));
$admin->get($ci . '&id=' . $c58);
Checks::true('the page of the file: Saved, with its time deposit, a link to the Time Deposit Center', str_contains($admin->body, '2 member(s), 3 savings account(s), 1 time deposit(s), 0 loan(s) and 0 bill balance(s)')
    && str_contains($admin->body, 'p=sav.td'));
$admin->get($ci . '&a=lines&id=' . $c58 . '&kind=td&status=saved');
Checks::true('...the time deposit line with its certificate', str_starts_with((string)($admin->json['lines'][0]['saved_ref'] ?? ''), 'Time deposit ' . ($tp58['certificate_no'] ?? '?')));
$admin->get('index.php?p=sav.td');
Checks::true('the Time Deposit Center lists it', $admin->status === 200 && str_contains($admin->body, (string)($tp58['certificate_no'] ?? '?')));
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v59
Checks::section('v59 Account Types: the name of a built-in type can be changed');
$at59 = 'index.php?p=coa.account_types';
$fa59 = $row("SELECT * FROM account_types WHERE is_system = 1 AND base_type = 'Fixed Asset'");
$faId59 = (int)($fa59['id'] ?? 0);
$plain59 = fn() => html_entity_decode(strip_tags($admin->body), ENT_QUOTES);
$admin->get($at59 . '&a=edit&id=' . $faId59);
$nameIn59 = preg_match('/<input[^>]*id="atName"[^>]*>/', $admin->body, $m59) ? $m59[0] : '';
$baseIn59 = preg_match('/<input[^>]*id="atBase"[^>]*>/', $admin->body, $m59) ? $m59[0] : '';
Checks::true('the page of the built-in type Fixed Asset: its Name can be written in (not read-only), Behaves as stays Fixed Asset (read-only)',
    $admin->status === 200 && $nameIn59 !== '' && !str_contains($nameIn59, 'readonly') && str_contains($nameIn59, 'value="Fixed Asset"') && str_contains($nameIn59, 'required')
    && str_contains($baseIn59, 'readonly') && str_contains($baseIn59, 'value="Fixed Asset"') && !str_contains($admin->body, 'A built-in type keeps its name')
    && !preg_match('/(Fatal error|Warning:|Notice:|SQLSTATE)/', $admin->body), $nameIn59);
Checks::true('...the "Use the original name" button is hidden while the name is the original one', (bool)preg_match('/data-acty-orig="Fixed Asset"[^>]*hidden/', $admin->body));
$form59 = ['_csrf' => $admin->csrf(), 'action' => 'save', 'name' => 'Property and Equipment', 'base_type' => 'Expense', 'cash_flow' => (string)$fa59['cash_flow'],
    'sort_order' => (string)$fa59['sort_order'], 'description' => (string)$fa59['description']];
$admin->post($at59 . '&a=edit&id=' . $faId59, $form59);
$fa59b = $row('SELECT * FROM account_types WHERE id = :id', ['id' => $faId59]);
Checks::eq('saved from the page: the new name; it still behaves as Fixed Asset, built-in, active', ['Property and Equipment', 'Fixed Asset', 1, 1],
    [$fa59b['name'], $fa59b['base_type'], (int)$fa59b['is_system'], (int)$fa59b['is_active']]);
Checks::true('...the page says so, under its new name, with the button back to the original name',
    str_contains($admin->body, 'Account type saved.') && str_contains($admin->body, 'Account type: Property and Equipment') && (bool)preg_match('/data-acty-orig="Fixed Asset"(?![^>]*hidden)[^>]*>/', $admin->body));
Checks::true('...in the audit trail with the old name and the new one', (bool)$q("SELECT COUNT(*) FROM audit_trail WHERE record_type = 'account_type' AND record_id = :t AND action = 'edit'
    AND changes LIKE '%Fixed Asset%' AND changes LIKE '%Property and Equipment%'", ['t' => $faId59]));
$admin->get($at59);
Checks::true('Account Types lists it by its new name, built-in, behaving as itself, originally Fixed Asset', str_contains($plain59(), 'Property and Equipment built-in') && str_contains($plain59(), 'originally Fixed Asset'));
$admin->get('index.php?p=coa.accounts');
Checks::true('the Chart of Accounts shows its accounts as Property and Equipment', str_contains($admin->body, 'data-label="Type" class="small">Property and Equipment'));
$admin->get('index.php?p=coa.accounts&a=new');
Checks::true('the account form offers it by its new name', str_contains($admin->body, '>Property and Equipment</option>') && !str_contains($admin->body, '>Fixed Asset</option>'));
$fa59n = (int)$q("SELECT COUNT(*) FROM accounts a JOIN journal_lines j ON j.account_id = a.id WHERE a.account_type = 'Fixed Asset' AND j.txn_date <= :d", ['d' => $today]);
$admin->get('index.php?p=rpt.balance_sheet&asof=' . $today);
Checks::true('the Balance Sheet: its part is Property and Equipment' . ($fa59n ? '' : ' (no fixed asset entry: not shown)'), $admin->status === 200
    && ($fa59n === 0 || (str_contains($plain59(), 'Total Property and Equipment') && !str_contains($plain59(), 'Total Fixed Assets'))) && !preg_match('/(Fatal error|Warning:|Notice:|SQLSTATE)/', $admin->body));
// another type cannot take the original name
$admin->post($at59 . '&a=new', ['_csrf' => $admin->csrf(), 'action' => 'save', 'name' => 'Fixed Asset', 'base_type' => 'Fixed Asset', 'cash_flow' => 'investing', 'sort_order' => '0', 'description' => '', 'is_active' => '1']);
Checks::true('a type of your own named Fixed Asset is refused with the reason', str_contains($plain59(), 'original name of the built-in type now named Property and Equipment')
    && !(int)$q("SELECT COUNT(*) FROM account_types WHERE is_system = 0 AND name = 'Fixed Asset'"));
// back to the original name
$admin->post($at59 . '&a=edit&id=' . $faId59, ['name' => 'Fixed Asset'] + $form59);
Checks::eq('back to its original name from the page', 'Fixed Asset', (string)$q('SELECT name FROM account_types WHERE id = :id', ['id' => $faId59]));
$admin->get($at59);
Checks::true('...Account Types lists it as before', str_contains($plain59(), 'Fixed Asset built-in') && !str_contains($plain59(), 'originally Fixed Asset'));

// ======================================================================================== v60
Checks::section('v60 The accounting update (G-SMaRT Accounting versions 35 to 40)');
$noErr60 = fn() => !preg_match('/(Fatal error|Warning:|Notice:|Deprecated:|SQLSTATE)/', $admin->body);
// Print and Save as PDF
$admin->get('index.php?p=rpt.trial_balance&dates=this_month');
Checks::true('a report has Print and Save as PDF, side by side (no "Print / PDF")', $admin->status === 200 && str_contains($admin->body, '</i> Print</a>') && str_contains($admin->body, 'Save as PDF</a>')
    && !str_contains($admin->body, 'Print / PDF') && $noErr60());
$exp60 = (int)$q("SELECT COUNT(*) FROM audit_trail WHERE action = 'export' AND reason LIKE 'PDF:%'");
$admin->get('index.php?p=rpt.trial_balance&dates=this_month&pdf=1');
Checks::true('Save as PDF: a PDF file of the report, with its title and totals', $admin->status === 200 && str_starts_with($admin->body, '%PDF-') && str_contains($admin->body, '%%EOF')
    && str_contains($admin->body, 'Trial Balance'), substr($admin->body, 0, 40));
Checks::eq('...recorded in the audit trail', $exp60 + 1, (int)$q("SELECT COUNT(*) FROM audit_trail WHERE action = 'export' AND reason LIKE 'PDF:%'"));
$admin->get('index.php?p=rpt.general_ledger&dates=this_month&print=1');
Checks::true('the print page: Print, Save as PDF and Back', str_contains($admin->body, 'onclick="window.print()"') && str_contains($admin->body, 'pdf=1') && str_contains($admin->body, '>Back</a>'));
// the General Ledger's Cashier filter
$admin->get('index.php?p=rpt.general_ledger&dates=this_month&user_id=' . $adminId);
Checks::true('General Ledger: the Cashier filter, the heading naming the cashier', $admin->status === 200 && str_contains($admin->body, 'name="user_id"') && str_contains($admin->body, 'Only the transactions entered by the cashier') && $noErr60());
// "Add new": the customer form in the window, the record handed back
$admin->get('index.php?p=bank.write_checks&a=new');
Checks::true('Write Checks: the page knows what the user may add, the payee box and the Customer / Supplier column have "Add new"', str_contains($admin->body, 'data-quick-add=')
    && (bool)preg_match('/name="payee"[^>]*data-add="name"/', $admin->body) && str_contains($admin->body, 'Customer / Supplier') && $noErr60());
$admin->get('index.php?p=cust.center&a=new&popup=1&prefill=' . rawurlencode('V60 Window Customer'));
Checks::true('the customer form in the window: no menu, no top bar, the typed name filled in, Save and Cancel only', $admin->status === 200 && str_contains($admin->body, 'is-popup')
    && !str_contains($admin->body, 'app-bar') && str_contains($admin->body, 'value="V60 Window Customer"') && str_contains($admin->body, 'data-popup-close') && !str_contains($admin->body, 'name="save_new"'));
$admin->post('index.php?p=cust.center&a=new&popup=1', ['_csrf' => $admin->csrf(), 'save' => '1', 'name' => 'V60 Window Customer', 'is_active' => '1', 'distinct_party' => '1']);
$qaCust = (int)$q("SELECT id FROM customers WHERE name = 'V60 Window Customer'");
Checks::true('saved in the window: the customer is made and handed back to the transaction (postMessage)', $qaCust > 0 && str_contains($admin->body, 'gsQuickAdd') && str_contains($admin->body, '"id":' . $qaCust)
    && str_contains($admin->body, 'V60 Window Customer was saved.'), substr(strip_tags($admin->body), 0, 200));
$admin->get('index.php?p=coa.accounts&a=new&popup=1&types=Bank&prefill=' . rawurlencode('V60 Cash in Bank'));
Checks::true('an account added from a bank account box: the types that behave as Bank only', str_contains($admin->body, 'data-base="Bank"') && !str_contains($admin->body, 'data-base="Expense"')
    && str_contains($admin->body, 'value="V60 Cash in Bank"'));
$admin->get('index.php?p=inv.items&a=new&type=service&popup=1&prefill=V60-SVC');
Checks::true('an item in the window', $admin->status === 200 && str_contains($admin->body, 'is-popup') && str_contains($admin->body, 'value="V60-SVC"') && $noErr60());
$admin->get('index.php?p=inv.center');
Checks::true('Inventory Center: one New item button with every kind of item', str_contains($admin->body, 'New item') && str_contains($admin->body, 'type=other_charge') && str_contains($admin->body, 'type=payment')
    && !str_contains($admin->body, 'New inventory item'));
// attachments on a journal entry
$exp60a = (int)$q("SELECT id FROM accounts WHERE account_type = 'Expense' AND is_active = 1 AND with_sl = 0 AND parent_id IS NULL ORDER BY code LIMIT 1");
$bank60 = (int)$q("SELECT id FROM accounts WHERE account_type = 'Bank' AND is_active = 1 AND with_sl = 0 ORDER BY code LIMIT 1");
$f1 = tempnam(sys_get_temp_dir(), 'v60');
file_put_contents($f1, "%PDF-1.4\n% the signed journal voucher\n" . str_repeat('x', 300000) . "\n%%EOF\n");
$f2 = tempnam(sys_get_temp_dir(), 'v60');
file_put_contents($f2, "OR 5543, supporting receipt\n");
$admin->get('index.php?p=coa.journal&a=new');
Checks::true('Make Journal Entries: the form sends files, the Attachments box', str_contains($admin->body, 'enctype="multipart/form-data"') && str_contains($admin->body, 'name="att_files[]"'));
$admin->postMultipart('index.php?p=coa.journal&a=new', ['_csrf' => $admin->csrf(), 'save' => '1', 'txn_date' => $today, 'memo' => 'V60 entry with files',
    'lines' => [['account_id' => $exp60a, 'debit' => '250.00', 'description' => 'V60'], ['account_id' => $bank60, 'credit' => '250.00', 'description' => 'V60']]],
    ['att_files[]' => [[$f1, 'signed JV.pdf', 'application/pdf'], [$f2, 'receipt.txt', 'text/plain']]]);
$je60 = (int)$q("SELECT id FROM transactions WHERE memo = 'V60 entry with files' ORDER BY id DESC LIMIT 1");
$att60 = DB::all('SELECT * FROM txn_attachments WHERE transaction_id = :t ORDER BY id', ['t' => $je60]);
Checks::eq('saved with its two files', ['signed JV.pdf', 'receipt.txt'], array_column($att60, 'file_name'));
Checks::true('...the message says so', str_contains($admin->body, '2 files attached.'));
Checks::true('the entry\'s page lists them with View and Download', str_contains($admin->body, 'signed JV.pdf') && str_contains($admin->body, 'p=file.attachment&amp;id=' . ($att60[0]['id'] ?? 0) . '&amp;view=1'));
$admin->get('index.php?p=file.attachment&id=' . ($att60[0]['id'] ?? 0));
Checks::true('Download: the file as it was attached, byte for byte', $admin->status === 200 && $admin->body === file_get_contents($f1));
$admin->get('index.php?p=coa.journal');
Checks::true('the list of journal entries: a paper clip with 2 beside it', (bool)preg_match('/bi-paperclip[^<]*<\/i>\s*2/', $admin->body) || str_contains($admin->body, 'att-clip'));
file_put_contents($f2, 'MZ');
$admin->postMultipart('index.php?p=file.attachment&a=add&txn=' . $je60, ['_csrf' => $admin->csrf()], ['att_files[]' => [[$f2, 'tool.exe', 'application/octet-stream']]]);
Checks::true('Add files on the saved entry: a program file is refused with the reason', str_contains(html_entity_decode($admin->body), 'program files cannot be attached') && count(DB::all('SELECT id FROM txn_attachments WHERE transaction_id = :t', ['t' => $je60])) === 2);
$admin->post('index.php?p=file.attachment&a=remove&id=' . ($att60[1]['id'] ?? 0), ['_csrf' => $admin->csrf()]);
Checks::eq('Remove: one file left, in the audit trail', [1, 1], [count(DB::all('SELECT id FROM txn_attachments WHERE transaction_id = :t', ['t' => $je60])),
    (int)$q("SELECT COUNT(*) FROM audit_trail WHERE action = 'remove_file' AND record_id = :t", ['t' => $je60])]);
@unlink($f1);
@unlink($f2);
// the supplier on an expense line of a check
$sup60 = (int)DB::insert('vendors', ['name' => 'V60 Expense Supplier', 'is_active' => 1]);
$admin->post('index.php?p=bank.write_checks&a=new', ['_csrf' => $admin->csrf(), 'save' => '1', 'txn_date' => $today, 'account_id' => $bank60, 'payee' => 'v' . $sup60,
    'expenses' => [['account_id' => $exp60a, 'amount' => '75.00', 'description' => 'V60 hardware', 'name' => 'v' . $sup60]]]);
$chk60 = (int)$q("SELECT t.id FROM transactions t JOIN transaction_lines l ON l.txn_id = t.id WHERE t.txn_type = 'check' AND l.description = 'V60 hardware' ORDER BY t.id DESC LIMIT 1");
Checks::eq('Write Checks: the supplier of the expense line on its general ledger line', $sup60, (int)$q('SELECT vendor_id FROM journal_lines WHERE txn_id = :t AND account_id = :a', ['t' => $chk60, 'a' => $exp60a]));
// the FB POS and its menu, the Cash Count Sheet, the POS receipts, processing orders, the settings
$admin->post('index.php?p=pos.fb_menu', ['_csrf' => $admin->csrf(), 'do' => 'group_save', 'name' => 'V60 Drinks', 'sort_order' => '1', 'is_active' => '1']);
Checks::true('FB POS Menu & Groups: a group added', (bool)$q("SELECT COUNT(*) FROM fb_pos_groups WHERE name = 'V60 Drinks'") && str_contains($admin->body, 'Group V60 Drinks added.'));
foreach (['pos.fb' => 'FB POS', 'pos.fb_menu' => 'FB POS Menu &amp; Groups', 'rpt.pos_cash_count' => 'Cash Count Sheet', 'pos.receipts' => 'POS Receipts', 'pos.shifts' => 'Shifts'] as $pk => $title) {
    $admin->get('index.php?p=' . $pk);
    Checks::true($pk . ' opens', $admin->status === 200 && str_contains($admin->body, $title) && $noErr60(), substr(strip_tags($admin->body), 0, 120));
}
$admin->get('index.php?p=pos.receipts&from=' . $today . 'T00:00&to=' . $today . 'T23:59');
Checks::true('POS Receipts: dates with times and the Cashier filter', str_contains($admin->body, 'type="datetime-local"') && str_contains($admin->body, 'name="cashier_id"'));
$admin->get('index.php?p=inv.process&a=new');
Checks::true('Disassemble / Process Items: the 2% rule on the form', str_contains($admin->body, 'data-tol="2"') && str_contains($admin->body, 'id="outAllocWarn"') && $noErr60());
$admin->get('index.php?p=admin.settings');
Checks::true('the three settings of the costs', str_contains($admin->body, 'name="processing_cost_tolerance"') && str_contains($admin->body, 'name="auto_recost_scope"') && str_contains($admin->body, 'name="auto_recost_limit"'));
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v61
Checks::section('v61 The water bill form (workbook v25)');
Checks::eq('a fresh install prints the water bill Pre-Printed, recorded once', ['preprinted', 1],
    [(string)$q("SELECT setting_value FROM settings WHERE setting_key = 'water_collection_receipt_type'"), (int)$q("SELECT COUNT(*) FROM settings WHERE setting_key = 'water_bill_form_since'")]);
if ($rF !== '') {
    $admin->get('water/views/collection_receipt.php?receipt_no=' . rawurlencode($rF) . '&autoprint=1');
    Checks::true('Print Receipt (Collections opens it with autoprint=1): the water bill form 8.5 x 4 in printed Portrait, printing at once, with no margins of the browser', $admin->status === 200
        && str_contains($admin->body, 'data-autoprint="1"') && str_contains($admin->body, '@page{margin:0}') && str_contains($admin->body, 'Portrait, Actual Size') && str_contains($admin->body, 'receipt-print.js'), $admin->url);
    Checks::true('...only the entries, in black Arial Bold: no frame, no title, no label of the form', str_contains($admin->body, 'wrl-page wrl-sans wrl-bold') && str_contains($admin->body, '.wrl-f{position:absolute;white-space:nowrap;color:#000}')
        && !str_contains($admin->body, 'Concessionaire') && !str_contains($admin->body, 'class="wb-copy"'));
    preg_match_all('/data-f="account"[^>]*data-copy="(\d)"[^>]*style="left:([0-9.]+)in;top:([0-9.]+)in/', $admin->body, $acc);
    Checks::true('...two copies side by side on one row: the COWASSCO\'s copy on the left, the Consumer\'s 4.18 in to its right, at the same height', count($acc[1]) === 2
        && $acc[1] === ['0', '1'] && abs(((float)$acc[2][1] - (float)$acc[2][0]) - 6026 / 1440) < 0.001 && $acc[3][0] === $acc[3][1], json_encode($acc));
    Checks::true('...WATER FEE, ARREARS, CASH TENDERED and CHANGE beside their amounts; the total on both copies', substr_count($admin->body, '>WATER FEE<') === 2 && substr_count($admin->body, '>CASH TENDERED<') === 2
        && substr_count($admin->body, 'data-f="amount_due"') === 2);
    Checks::true('...the whole receipt on plain paper one click away', str_contains($admin->body, 'type=printed') && str_contains($admin->body, 'Print on plain paper'));
}
$admin->get('water/views/receipt_layouts.php?kind=collection');
Checks::true('Receipt Layout Setup: the water bill form on Paper, Arial Bold on Font, the default layout', $admin->status === 200 && str_contains($admin->body, 'Water bill form 8.5 x 4 in')
    && str_contains($admin->body, '>Arial Bold</option>') && str_contains($admin->body, 'default layout') && str_contains($admin->body, 'receipt-designer.js'));
$admin->get('water/views/receipt_layouts.php?kind=collection&a=test');
Checks::true('...its test page: the sample on the water bill form', $admin->status === 200 && str_contains($admin->body, '@page{margin:0}') && substr_count($admin->body, 'data-f="account"') === 2);

// ======================================================================================== v63
Checks::section('v63 Consolidated Import: the water rate code and pipe size in the templates');
$admin->get($ci);
Checks::true('the format names the water columns: water_account_no, or water_rate_code and water_pipe_size to open an account', $admin->status === 200 && str_contains($admin->body, '<code>water_account_no</code>')
    && str_contains($admin->body, '<code>water_rate_code</code> and <code>water_pipe_size</code>') && !preg_match('/(Fatal error|Warning:|Notice:|SQLSTATE)/', $admin->body));
$t63 = [];
foreach (['wide', 'long'] as $lay) {
    $csv = ltrim($admin->get($ci . '&t=template&layout=' . $lay . '&format=csv')->body, "\xEF\xBB\xBF");
    $rows = array_map(fn($l) => str_getcsv($l, ',', '"', ''), preg_split('/\r?\n/', trim($csv)));
    $t63[$lay] = ['csv' => $csv, 'head' => $rows[0], 'rows' => array_slice($rows, 1)];
    $i = array_search('water_account_no', $rows[0], true);
    Checks::eq("the CSV template ($lay): water_rate_code and water_pipe_size right after water_account_no", ['water_account_no', 'water_rate_code', 'water_pipe_size'], array_slice($rows[0], (int)$i, 3));
}
$h63 = array_flip($t63['long']['head']);
$r63 = array_values(array_filter($t63['long']['rows'], fn($r) => ($r[$h63['last_name']] ?? '') === 'Reyes'))[0] ?? [];
$rc63 = (string)($r63[$h63['water_rate_code']] ?? '');
$ps63 = (string)($r63[$h63['water_pipe_size']] ?? '');
$rcId63 = $q('SELECT rc_id FROM rate_code WHERE LOWER(rc_code) = LOWER(:c) OR LOWER(rc_name) = LOWER(:c2) OR LOWER(CONCAT(rc_code, \' \', rc_name)) = LOWER(:c3)', ['c' => $rc63, 'c2' => $rc63, 'c3' => $rc63]);
$psId63 = $q('SELECT pipe_size_id FROM water_pipe_sizes WHERE is_active = 1 AND (LOWER(size_code) = LOWER(:c) OR LOWER(size_label) = LOWER(:c2))', ['c' => $ps63, 'c2' => $ps63]);
Checks::true('...the second example member (no water account no.) opens a water-service account: a rate code and an active pipe size of a complete tariff', ($r63[$h63['water_account_no']] ?? 'x') === ''
    && $rcId63 && $psId63 && (int)$q('SELECT COUNT(*) FROM water_meter_members WHERE rc_id = :r AND pipe_size_id = :p', ['r' => $rcId63, 'p' => $psId63]) > 0, "$rc63 / $ps63");
$x63 = sys_get_temp_dir() . '/e2e_v63_' . bin2hex(random_bytes(4)) . '.xlsx';
file_put_contents($x63, $admin->get($ci . '&t=template&layout=long&format=xlsx')->body);
$z63 = new ZipArchive();
$z63ok = $z63->open($x63) === true;
$s63 = $z63ok ? (string)$z63->getFromName('xl/worksheets/sheet1.xml') : '';
$c63 = $z63ok ? (string)$z63->getFromName('xl/worksheets/sheet2.xml') : '';
if ($z63ok) {
    $z63->close();
}
preg_match_all('/<col min="(\d+)"[^>]* style="4"\/>/', $s63, $st63);
Checks::eq('the Excel template: the two columns formatted as Text (1/2 typed in Excel stays 1/2)', [$h63['water_rate_code'] + 1, $h63['water_pipe_size'] + 1], array_map('intval', $st63[1]));
Checks::eq('...the same columns and examples as the CSV template', array_merge([$t63['long']['head']], $t63['long']['rows']),
    array_map(fn($r) => array_pad(array_map('strval', $r), count($t63['long']['head']), ''), XlsxReader::rows($x63)));
Checks::true('...the Columns sheet lists every rate code on file with the words to write and its pipe sizes', str_contains($c63, 'Write in water_rate_code')
    && !array_filter(DB::column('SELECT rc_name FROM rate_code'), fn($n) => !str_contains($c63, htmlspecialchars((string)$n, ENT_QUOTES | ENT_XML1))) && str_contains($c63, htmlspecialchars($ps63, ENT_QUOTES | ENT_XML1)));
@unlink($x63);
// the template sent back as it is: the second member opens its account
$ciPost($admin, ['a' => 'create', 'file_name' => 'consolidated_import_rows_under_the_member.csv', 'bytes' => (string)strlen($t63['long']['csv'])]);
$c63id = (int)($admin->json['id'] ?? 0);
$ciPost($admin, ['a' => 'chunk', 'id' => (string)$c63id, 'index' => '0'], $t63['long']['csv']);
$ciPost($admin, ['a' => 'parse', 'id' => (string)$c63id]);
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'check', 'id' => (string)$c63id]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
$admin->get($ci . '&a=lines&id=' . $c63id . '&kind=member');
$m63 = array_values(array_filter((array)($admin->json['lines'] ?? []), fn($l) => ($l['values']['last_name'] ?? '') === 'Reyes'))[0] ?? [];
Checks::true('...read back: the second member good, "A water-service account is opened for the member" with the rate code and pipe size of the template', $m63 && !($m63['errors'] ?? ['x'])
    && ($m63['values']['water_rate_code'] ?? '') === $rc63 && ($m63['values']['water_pipe_size'] ?? '') === $ps63 && str_contains(implode(' ', $m63['notes'] ?? []), 'A water-service account is opened for the member'), json_encode($m63));
$admin->post($ci . '&id=' . $c63id, ['_csrf' => $admin->csrf(), 'action' => 'cancel', 'id' => (string)$c63id]);
Checks::eq('...the file closed, nothing saved', 'cancelled', (string)$q('SELECT status FROM coop_import_batches WHERE id = :i', ['i' => $c63id]));

Checks::section('v64 Member Information: the balances by product and by transaction; the member lists and the statements by class');
$bad64 = fn(string $b) => (bool)preg_match('/(Fatal error|Warning:|Notice:|Deprecated:|SQLSTATE|Uncaught)/', $b);
$m64 = (int)$q('SELECT m.id FROM members m JOIN water_accounts w ON w.party_id = m.party_id JOIN bill_readings b ON b.member_id = w.pkey AND b.is_billed = 1 ORDER BY m.id LIMIT 1');
$mp64 = 'index.php?p=coop.member&id=' . $m64;
$admin->get($mp64);
preg_match_all('/data-bal-open="[^"]*drill=(\w+)"/', $admin->body, $k64);
Checks::eq('the member panel: Share capital, Savings, Time deposits, Loans and Water bills open by product', ['share', 'savings', 'td', 'loans', 'water'], $k64[1]);
Checks::true('...Water bills with the open balance of the member\'s bills, in a panel of five', str_contains($admin->body, 'member-card-figs has-5') && str_contains($admin->body, '<span>Water bills</span>')
    && str_contains($admin->body, 'js/member_balances.js') && !$bad64($admin->body));
$fetch64 = ['X-Requested-With: fetch'];
$ok64 = true;
$why64 = '';
foreach (['share', 'savings', 'td', 'loans', 'water'] as $kind) {
    $admin->get($mp64 . '&drill=' . $kind, $fetch64);
    if ($admin->status !== 200 || !str_contains($admin->body, 'data-bal-level="1"') || str_contains($admin->body, '<html') || $bad64($admin->body)) {
        $ok64 = false;
        $why64 .= "$kind ";
    }
}
Checks::true('each balance by product (the window\'s view: a part of a page, no layout)', $ok64, $why64);
$admin->get($mp64 . '&drill=water', $fetch64);
$wl64 = $admin->body;
preg_match('/data-bal-drill="(b[wior]\d+)"/', $wl64, $c64);
Checks::true('...the water bills one row per bill date (version 74): a line that opens its bill', (bool)$c64 && str_contains($wl64, '>Bill date</th>'), substr(strip_tags($wl64), 0, 200));
$admin->get($mp64 . '&drill=water&key=' . ($c64[1] ?? 'bw0'), $fetch64);
Checks::true('a bill opens its invoice and payments, with the balance after each', $admin->status === 200 && str_contains($admin->body, 'data-bal-level="2"') && str_contains($admin->body, 'Invoices and payments')
    && str_contains($admin->body, 'bal-c-invoice') && !$bad64($admin->body));
$admin->get($mp64 . '&drill=water&key=c999999', $fetch64);
Checks::true('a bill code the member has no bill of opens nothing', $admin->status === 200 && str_contains($admin->body, 'bal-empty') && !str_contains($admin->body, 'data-bal-level'));
$admin->get($mp64 . '&drill=share', $fetch64);
preg_match('/data-bal-drill="(p\d+)"/', $admin->body, $p64);
$admin->get($mp64 . '&drill=share&key=' . ($p64[1] ?? 'p0'), $fetch64);
Checks::true('share capital by product, then its deposits, dividends and withdrawals', $p64 && str_contains($admin->body, '>Dividend</th>') && str_contains($admin->body, '>Withdrawal</th>') && !$bad64($admin->body));
$admin->get($mp64 . '&drill=loans&print=1');
Checks::true('Print: the view on a page of its own, with the cooperative\'s heading, printed on load', $admin->status === 200 && str_contains($admin->body, 'coop-doc bal-print') && str_contains($admin->body, 'window.print()') && !$bad64($admin->body));
$admin->get($mp64 . '&drill=water&key=' . ($c64[1] ?? 'bw0'));
Checks::true('the link of a report: Member Information with the window opening on the view', $admin->status === 200 && str_contains($admin->body, 'data-bal-auto=') && str_contains($admin->body, 'data-bal-auto-key="' . ($c64[1] ?? '') . '"'));
$cas->get($mp64 . '&drill=water', $fetch64);
Checks::true('a user who does not open Member Information gets no balance', $cas->status === 403 || !str_contains($cas->body, 'data-bal-level'), (string)$cas->status);
// the reports
$admin->get('index.php?p=rpt.coop_members');
Checks::true('Member Master List: a Water bills column, the amounts opening the member\'s water bills', $admin->status === 200 && str_contains($admin->body, 'data-col="water">') && str_contains($admin->body, 'drill=water') && !$bad64($admin->body));
foreach (['rpt.coop_member_accounts' => 'Member Master List per Detailed Account', 'rpt.coop_sfc_class' => 'Statement of Financial Condition by Class',
          'rpt.coop_sop_class' => 'Statement of Operations by Class', 'rpt.coop_sce_class' => 'Statement of Changes in Equity by Class'] as $pk => $title) {
    $admin->get('index.php?p=' . $pk);
    Checks::true("$title opens", $admin->status === 200 && str_contains($admin->body, '<h1>' . $title . '</h1>') && str_contains($admin->body, 'id="rptTable"') && !$bad64($admin->body), (string)$admin->status);
}
$admin->get('index.php?p=rpt.coop_member_accounts');
Checks::true('...the detailed accounts in groups (paid-up capital, savings deposits ...)', str_contains($admin->body, 'class="rpt-band">Paid-up capital</th>') && str_contains($admin->body, 'class="rpt-band">Water bills</th>'));
$admin->get('index.php?p=rpt.coop_sfc_class');
Checks::true('...the Statement of Financial Condition by Class: a column for each class and the Total', str_contains($admin->body, '>Total</th>') && str_contains($admin->body, 'TOTAL LIABILITIES AND MEMBERS'));
$admin->get('index.php?p=home.reports');
$pos64 = array_map(fn($t) => strpos($admin->body, '>' . $t . '<'), ['Member Master List', 'Member Master List per Detailed Account', 'Statement of Financial Condition', 'Statement of Financial Condition by Class',
    'Statement of Operations', 'Statement of Operations by Class', 'Statement of Changes in Equity', 'Statement of Changes in Equity by Class']);
Checks::true('the Report Center lists each new report right after the report it comes from', !in_array(false, $pos64, true) && $pos64 === array_values(array_unique($pos64)) && $pos64 == (function ($a) { sort($a); return $a; })($pos64), json_encode($pos64));

// ======================================================================================== period close
Checks::section('7.4c Period close');
$admin->post('water/process/editBillPeriod.php', ['csrf_token' => $admin->csrf(), 'period_id' => $pid, 'action' => 'close', 'status' => 'closed']);
$st = (string)$q('SELECT status FROM bill_periods WHERE period_id = :p', ['p' => $pid]);
Checks::eq('the billing period is closed', 'closed', strtolower($st));
$admin->postJson('water/process/saveIndividualReading.php', ['period_id' => $pid, 'member_id' => $accts[5], 'pres_reading' => 99]);
Checks::true('a reading in a closed period is refused', ($admin->json['success'] ?? true) === false, $admin->json['message'] ?? '');

Checks::section('v65 Loan Products: import loan products (.xls, .xlsx, .csv), reviewed and corrected before the upload; delete a product made by mistake');
$lp = 'index.php?p=loan.products';
$admin->get($lp);
Checks::true('Loans > Setup > Loan Products: Import loan products beside New loan product', $admin->status === 200 && (bool)preg_match('/a=import"><i class="bi bi-box-arrow-in-down"><\/i> Import loan products<\/a>\s*<a class="btn btn-sm btn-primary" href="[^"]*a=new"/', $admin->body)
    && str_contains($admin->body, 'js/loan_products.js') && !$bad64($admin->body));
$admin->get($lp . '&a=import');
Checks::true('Import loan products: a CSV file or an Excel workbook (.csv, .xlsx, .xls), the Excel and the CSV templates', $admin->status === 200 && str_contains($admin->body, 'CSV file or Excel workbook (.csv, .xlsx, .xls)')
    && str_contains($admin->body, 'accept=".csv,.txt,.tsv,.xlsx,.xls,') && str_contains($admin->body, 'Download the Excel template') && str_contains($admin->body, 'CSV template') && !$bad64($admin->body));
Checks::true('...the columns explained, the details folded under the parts of the product\'s page', str_contains($admin->body, 'csvr-sec-cols') && str_contains($admin->body, '>Who may borrow <span') && str_contains($admin->body, '<strong>rate_default</strong>'));
$admin->get($lp . '&a=import&t=template&f=xlsx');
Checks::true('...the Excel template: a workbook', $admin->status === 200 && str_starts_with($admin->body, 'PK'));
$tpl65 = sys_get_temp_dir() . '/e2e_lp65.xlsx';
file_put_contents($tpl65, $admin->body);
$zip65 = new ZipArchive();
$wbx65 = $zip65->open($tpl65) === true ? (string)$zip65->getFromName('xl/workbook.xml') : '';
if ($wbx65 !== '') {
    $zip65->close();
}
@unlink($tpl65);
Checks::true('...with its Import, Columns and Lists sheets', str_contains($wbx65, 'name="Import"') && str_contains($wbx65, 'name="Columns"') && str_contains($wbx65, 'name="Lists"'));
$admin->get($lp . '&a=import&t=template');
Checks::true('...the CSV template', str_starts_with(preg_replace('/^\xEF\xBB\xBF/', '', $admin->body), 'code,name,interest_method,amort_type,rate_default,mode_of_payment,term_unit,term_min,term_max,amount_min,amount_max,'));
$before65 = (int)$q('SELECT COUNT(*) FROM loan_products');
$admin->postMultipart($lp . '&a=import', ['_csrf' => $admin->csrf(), 'step' => 'read'], ['file' => [APP_ROOT . '/tests/coop/fixtures/v65_loan_products.xls', 'loan_products.xls', 'application/vnd.ms-excel']]);
Checks::true('an Excel 97-2003 workbook (.xls) read for review: three products, the one with a zero rate not said to be meant in red, nothing saved', $admin->status === 200 && substr_count($admin->body, 'data-csvr-row') === 3
    && substr_count($admin->body, 'csvr-rec is-bad') === 1 && str_contains($admin->body, 'The default rate is zero') && (int)$q('SELECT COUNT(*) FROM loan_products') === $before65 && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
Checks::true('...each product\'s details as a form under its row (Details), in the parts of the product\'s page; the rate typed 12% read as 12', str_contains($admin->body, '<span>Details</span>') && str_contains($admin->body, '<div class="csvr-more-sec">Interest and penalty</div>')
    && (bool)preg_match('/value="12"[^>]*data-k="rate_default"/', $admin->body) && str_contains($admin->body, 'bi-file-earmark-excel'));
preg_match('/name="_once" value="([0-9a-f]+)"/', $admin->body, $once65);
$rows65 = [
    ['_line' => 2, 'code' => 'V65A', 'name' => 'Salary Loan V65', 'interest_method' => 'diminishing', 'rate_default' => '12', 'mode_of_payment' => 'monthly', 'term_unit' => 'months', 'term_min' => '1', 'term_max' => '24', 'amount_min' => '5000', 'amount_max' => '100000', 'requirements' => 'Valid ID; Payslip', 'is_active' => 'yes'],
    ['_line' => 3, 'code' => 'V65B', 'name' => 'Calamity Loan V65', 'interest_method' => 'straight', 'rate_default' => '6', 'mode_of_payment' => 'semi_monthly', 'term_unit' => 'months', 'term_min' => '1', 'term_max' => '12', 'amount_min' => '1000', 'amount_max' => '0', 'is_active' => 'no'],
    ['_line' => 4, 'code' => 'V65C', 'name' => 'Zero Loan V65', 'interest_method' => 'diminishing', 'rate_default' => '0', 'mode_of_payment' => 'monthly', 'term_unit' => 'months', 'term_min' => '1', 'term_max' => '6'],
];
$admin->post($lp . '&a=import', ['_csrf' => $admin->csrf(), 'step' => 'check', 'rows_json' => json_encode($rows65)], ['X-CSVR-CHECK: 1']);
Checks::true('...checked again as the cells change: the zero rate still in red', ($admin->json['rows'][2]['bad'] ?? null) === true && ($admin->json['rows'][0]['bad'] ?? null) === false && in_array('zero_interest', $admin->json['rows'][2]['named'] ?? [], true));
$rows65[2]['zero_interest'] = 'yes';
$admin->post($lp . '&a=import', ['_csrf' => $admin->csrf(), 'step' => 'check', 'rows_json' => json_encode($rows65)], ['X-CSVR-CHECK: 1']);
Checks::true('...corrected in its details (Zero-interest product: Yes): every row ready', count($admin->json['rows'] ?? []) === 3 && !array_filter($admin->json['rows'] ?? [], fn($r) => $r['bad']));
$admin->post($lp . '&a=import', ['_csrf' => $admin->csrf(), '_once' => $once65[1] ?? '', 'step' => 'post', 'file_name' => 'loan_products.xls', 'rows_json' => json_encode($rows65)]);
Checks::true('Upload: the three products on Loan Products, as reviewed', str_contains($admin->body, '3 loan products imported: V65A, V65B, V65C') && (int)$q('SELECT COUNT(*) FROM loan_products') === $before65 + 3
    && (string)$q("SELECT rate_default FROM loan_products WHERE code = 'V65A'") === '12.0000' && (int)$q("SELECT is_active FROM loan_products WHERE code = 'V65B'") === 0, substr(strip_tags($admin->body), 0, 300));
$admin->post($lp . '&a=import', ['_csrf' => $admin->csrf(), '_once' => $once65[1] ?? '', 'step' => 'post', 'file_name' => 'loan_products.xls', 'rows_json' => json_encode($rows65)]);
Checks::true('...the same upload sent again (Back, refresh) uploads nothing', (int)$q('SELECT COUNT(*) FROM loan_products') === $before65 + 3);
// a loan released with V65A (a closed one): that product can no longer be deleted
$idA = (int)$q("SELECT id FROM loan_products WHERE code = 'V65A'");
$idB = (int)$q("SELECT id FROM loan_products WHERE code = 'V65B'");
$idC = (int)$q("SELECT id FROM loan_products WHERE code = 'V65C'");
$anyAcct = (int)$q('SELECT id FROM accounts ORDER BY id LIMIT 1');
DB::insert('loan_accounts', ['loan_no' => 'E2E65-0001', 'member_id' => (int)$q('SELECT id FROM members ORDER BY id LIMIT 1'), 'product_id' => $idA, 'principal' => '5000', 'rate' => '12', 'interest_method' => 'diminishing',
    'amort_type' => 'equal_amortization', 'term' => '6', 'term_unit' => 'months', 'mode_of_payment' => 'monthly', 'release_date' => '2026-01-05', 'start_date' => '2026-02-05', 'due_date' => '2026-07-05',
    'receivable_account_id' => $anyAcct, 'interest_account_id' => $anyAcct, 'status' => 'paid']);
$admin->get($lp);
Checks::true('the list: Delete and a box for the products with no loan released, none for the one with a loan', (bool)preg_match('/data-lp-del\s+data-lp-id="' . $idB . '"/', $admin->body) && str_contains($admin->body, 'data-lp-pick data-lp-id="' . $idC . '"')
    && !str_contains($admin->body, 'data-lp-id="' . $idA . '"') && str_contains($admin->body, 'id="lpDelete"') && str_contains($admin->body, 'Delete the selected') && !$bad64($admin->body));
$admin->get($lp . '&id=' . $idA);
Checks::true('...the product\'s page of the one with a loan: no Delete, the reason why', str_contains($admin->body, 'This product cannot be deleted.') && str_contains($admin->body, 'E2E65-0001') && !str_contains($admin->body, 'data-bs-target="#lpDelete"'));
$admin->post($lp, ['_csrf' => $admin->csrf(), 'action' => 'delete', 'ids' => [$idA], 'reason' => 'Try']);
Checks::true('...deleting it is refused all the same', str_contains($admin->body, 'a loan product with loan releases cannot be deleted') && (int)$q('SELECT COUNT(*) FROM loan_products WHERE id = :p', ['p' => $idA]) === 1);
$admin->get($lp . '&id=' . $idB);
Checks::true('the product\'s page of one with no loan: Delete, with the window that asks the reason', str_contains($admin->body, 'data-bs-target="#lpDelete"') && str_contains($admin->body, 'name="ids[]" value="' . $idB . '"') && str_contains($admin->body, 'name="reason"'));
$admin->post($lp, ['_csrf' => $admin->csrf(), 'action' => 'delete', 'ids' => [$idB, $idC], 'reason' => '', 'back' => $idB]);
Checks::true('...without a reason: refused, back on the product', str_contains($admin->body, 'Enter the reason for deleting') && (int)$q('SELECT COUNT(*) FROM loan_products WHERE id IN (:a, :b)', ['a' => $idB, 'b' => $idC]) === 2);
$cas->post($lp, ['_csrf' => $cas->csrf(), 'action' => 'delete', 'ids' => [$idB], 'reason' => 'Not mine']);
Checks::true('...a user without the Delete right of Loan Products cannot delete', (int)$q('SELECT COUNT(*) FROM loan_products WHERE id = :p', ['p' => $idB]) === 1);
$cas->get($lp . '&a=import');
Checks::true('...nor import', $cas->status === 403 || str_contains($cas->body, 'denied'));
$admin->post($lp, ['_csrf' => $admin->csrf(), 'action' => 'delete', 'ids' => [$idB, $idC], 'reason' => 'Imported by mistake']);
Checks::true('Delete the selected (two products, one reason): both deleted, in the audit trail with the reason', str_contains($admin->body, '2 loan products deleted: V65B Calamity Loan V65, V65C Zero Loan V65')
    && (int)$q('SELECT COUNT(*) FROM loan_products WHERE id IN (:a, :b)', ['a' => $idB, 'b' => $idC]) === 0
    && (int)$q("SELECT COUNT(*) FROM audit_trail WHERE action = 'delete' AND record_type = 'loan_product' AND reason = 'Imported by mistake'") === 2);

// ======================================================================================== v66 (workbook v28)
Checks::section('v66 Collections (Cashier): Installment Billing, One-Time Billing and Fixed Share Capital Billing for the member under collection');
require_once APP_ROOT . '/water/common/waterBillCodeExclusionHelpers.php';
$xhr = ['X-Requested-With: XMLHttpRequest'];
$cls66 = ['class_id' => $classId];   // $org is another account by now (7.8)
$admin->get('water/views/water_bills_collection.php');
Checks::true('the Receivables card offers Installment Billing, One-Time Billing and Fixed Share Capital Billing, with their window', $admin->status === 200 && str_contains($admin->body, 'data-qb="installment"')
    && str_contains($admin->body, 'data-qb="onetime"') && str_contains($admin->body, 'data-qb="sharecap"') && str_contains($admin->body, 'id="qbModal"') && str_contains($admin->body, 'collection-billing.js')
    && str_contains($admin->body, 'Bill this member now') && !$bad64($admin->body));
$cas->get('water/views/water_bills_collection.php');
Checks::true('...not for a cashier without the Create right of those billing pages (the collection works as before)', $cas->status === 200 && !str_contains($cas->body, 'data-qb="') && !str_contains($cas->body, 'id="qbModal"') && !$bad64($cas->body));

// an account with nothing open: found by a user who may bill it, so the unbilled transaction is billed and collected
$none66 = 0;
foreach (DB::column("SELECT pkey FROM water_accounts WHERE status = 'A' AND pkey NOT IN (" . implode(',', $accts) . ") ORDER BY pkey DESC LIMIT 80") as $k) {
    $admin->get('water/process/getAllReceivables.php?member_id=' . $k);
    if ($admin->status === 200 && $admin->json === [] && trim($admin->body) === '[]') {
        $none66 = (int)$k;
        break;
    }
}
$noneName66 = (string)$q("SELECT CONCAT_WS(', ', NULLIF(lastname, ''), NULLIF(firstname, '')) FROM water_accounts WHERE pkey = :p", ['p' => $none66]);
$admin->get('water/process/searchAllReceivables.php?q=' . rawurlencode((string)$q('SELECT COALESCE(NULLIF(account_number, \'\'), pkey) FROM water_accounts WHERE pkey = :p', ['p' => $none66])));
$hit66 = array_values(array_filter((array)$admin->json, fn($r) => (int)($r['pkey'] ?? 0) === $none66));
Checks::true('the cashier\'s search finds an account with nothing open yet, to bill it (' . $noneName66 . ')', $none66 > 0 && $hit66 && (int)$hit66[0]['unpaid_count'] === 0, json_encode($admin->json));
$cas->get('water/process/searchAllReceivables.php?q=' . rawurlencode((string)$q('SELECT COALESCE(NULLIF(account_number, \'\'), pkey) FROM water_accounts WHERE pkey = :p', ['p' => $none66])));
Checks::true('...a cashier who may not bill finds only the accounts with open items, as before', $cas->status === 200 && !array_filter((array)$cas->json, fn($r) => (int)($r['pkey'] ?? 0) === $none66));

// the window's options
$admin->get('water/process/getCollectionBillingOptions.php?type=onetime&member_id=' . $E, $xhr);
$opt66 = $admin->json;
$reserved66 = water_billing_reserved_bill_code_id(DB::pdo());
Checks::true('One-Time Billing window: the account under collection filled in, the bill codes (not the water bill\'s)', ($opt66['success'] ?? false) === true && (int)($opt66['member']['pkey'] ?? 0) === $E
    && count($opt66['bill_codes'] ?? []) > 1 && !in_array($reserved66, array_map('intval', array_column($opt66['bill_codes'] ?? [], 'id')), true), substr($admin->body, 0, 300));
$admin->get('water/process/getCollectionBillingOptions.php?type=other&member_id=' . $E, $xhr);
Checks::eq('...an unknown billing is refused', 400, $admin->status);
$admin->get('water/process/getCollectionBillingOptions.php?type=onetime&member_id=999999999', $xhr);
Checks::eq('...an account not found is refused', 404, $admin->status);
$cas->get('water/process/getCollectionBillingOptions.php?type=onetime&member_id=' . $E, $xhr);
Checks::true('...a cashier without the Create right of One-Time Billing is refused (403)', $cas->status === 403 && str_contains((string)($cas->json['error'] ?? ''), 'Create right'), $cas->body);

// One-Time Billing from the cashier: two charges, answered in JSON (a second service charge set up as on Bill Codes,
// with the accounts of the first)
if (count(array_filter($opt66['bill_codes'] ?? [], fn($c) => !$c['inventory'])) < 2) {
    $tpl66 = $row("SELECT * FROM bill_codes WHERE type <> 'Inventory' AND code_id <> :r AND ar_account IS NOT NULL AND income_account IS NOT NULL ORDER BY code_id LIMIT 1", ['r' => $reserved66]);
    DB::insert('bill_codes', ['code' => 'INSPECTION FEE', 'description' => 'Service inspection (e2e v66)', 'type' => 'Service', 'ar_account' => $tpl66['ar_account'], 'income_account' => $tpl66['income_account'],
        'cost_price' => '0.00', 'sales_price' => '120.00', 'allow_member_discount' => 0, 'modified_by' => $adminId, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
    $admin->get('water/process/getCollectionBillingOptions.php?type=onetime&member_id=' . $E, $xhr);
    $opt66 = $admin->json;
}
$plain66 = array_values(array_filter($opt66['bill_codes'] ?? [], fn($c) => !$c['inventory']));
[$c66a, $c66b] = [$plain66[0], $plain66[1]];
$otForm66 = ['csrf_token' => $admin->csrf(), 'member_id' => $E, 'bill_date' => $today, 'term_days' => 7, 'due_date' => date('Y-m-d', strtotime($today . ' +7 days')),
    'charges' => [$c66a['id'] => ['on' => 1, 'amount' => '150.00'], $c66b['id'] => ['on' => 1, 'amount' => '75.50']]];
$otBefore66 = (int)$q('SELECT COUNT(*) FROM one_time_bills');
$admin->post('water/process/addOneTimeBill.php', $otForm66, $xhr);
Checks::true('a bill without its class is refused in JSON (422), nothing saved', $admin->status === 422 && ($admin->json['success'] ?? true) === false
    && str_contains((string)($admin->json['error'] ?? ''), 'class') && (int)$q('SELECT COUNT(*) FROM one_time_bills') === $otBefore66, substr($admin->body, 0, 200));
$admin->post('water/process/addOneTimeBill.php', $otForm66 + $cls66, $xhr);
$ids66 = array_map('intval', (array)($admin->json['bill_ids'] ?? []));
$gross66 = $ids66 ? (string)$q('SELECT SUM(gross_amount) FROM one_time_bills WHERE bill_id IN (' . implode(',', $ids66) . ') AND member_id = :m AND status = \'unpaid\'', ['m' => $E]) : '';
Checks::true('One-Time Billing from the cashier: the two charges saved, answered in JSON with their bills', $admin->status === 200 && ($admin->json['success'] ?? false) === true && count($ids66) === 2 && $gross66 === '225.50',
    substr($admin->body, 0, 300));
Checks::true('...each with its journal entry (an invoice of the class chosen), as on the One-Time Billing page', count(array_filter($ids66, function ($id) use ($q, $classId) {
    $p = WaterPosting::byEvent(WaterPosting::eventKey('one_time', $id));
    return $p && (int)$p['txn_id'] > 0 && (int)$q('SELECT COUNT(*) FROM journal_lines WHERE txn_id = :t AND class_id = :c', ['t' => $p['txn_id'], 'c' => $classId]) > 0;
})) === 2);
$admin->get('water/process/getAllReceivables.php?member_id=' . $E);
$rec66 = array_values(array_filter((array)$admin->json, fn($i) => ($i['db_type'] ?? '') === 'onetime' && in_array((int)$i['db_id'], $ids66, true)));
Checks::eq('...listed at the cashier at once, each found by its bill (the collection form ticks them)', 2, count($rec66));
$admin->post('water/process/addOneTimeBill.php', ['csrf_token' => $admin->csrf(), 'member_id' => $E, 'bill_date' => $today, 'no_due_date' => 1] + $cls66);
Checks::true('...the One-Time Billing page\'s own form is answered as before (back to its page with the reason)', str_contains($admin->url, 'one_time_billing.php') && str_contains($admin->body, 'Tick at least one charge'), $admin->url);
$cas->post('water/process/addOneTimeBill.php', array_merge($otForm66, ['csrf_token' => $cas->csrf()]) + $cls66, $xhr);
Checks::true('...a cashier without the right cannot save one by the endpoint either (JSON 403)', $cas->status === 403 && ($cas->json['success'] ?? true) === false && (int)$q('SELECT COUNT(*) FROM one_time_bills') === $otBefore66 + 2, $cas->body);

// Installment Billing from the cashier: a flexible schedule
$instForm66 = ['csrf_token' => $admin->csrf(), 'member_id' => $E, 'bill_code_id' => $c66a['id'], 'quantity' => 1, 'total_amount' => '300.00', 'term' => 3, 'payment_mode' => 'monthly',
    'amortization_type' => 'flexible', 'start_date' => $today, 'schedule_amounts' => ['100.00', '100.00', '99.00']] + $cls66;
$instBefore66 = (int)$q('SELECT COUNT(*) FROM installment_bills');
$admin->post('water/process/addInstallmentBill.php', $instForm66, $xhr);
Checks::true('Installment Billing from the cashier: payments that do not add up to the total are refused in JSON, nothing saved', $admin->status === 422 && str_contains((string)($admin->json['error'] ?? ''), 'add up exactly')
    && (int)$q('SELECT COUNT(*) FROM installment_bills') === $instBefore66, substr($admin->body, 0, 200));
$instForm66['schedule_amounts'] = ['150.00', '100.00', '50.00'];
$admin->post('water/process/addInstallmentBill.php', $instForm66, $xhr);
$inst66 = (int)($admin->json['installment_id'] ?? 0);
Checks::true('...saved with its three payments, answered in JSON with the contract', ($admin->json['success'] ?? false) === true && $inst66 > 0 && (int)($admin->json['schedules'] ?? 0) === 3
    && (int)$q('SELECT COUNT(*) FROM installment_schedules WHERE installment_id = :i', ['i' => $inst66]) === 3 && (int)$q('SELECT member_id FROM installment_bills WHERE installment_id = :i', ['i' => $inst66]) === $E
    && (bool)WaterPosting::byEvent(WaterPosting::eventKey('installment', $inst66)), substr($admin->body, 0, 300));
$admin->get('water/process/getAllReceivables.php?member_id=' . $E);
$sch66 = array_values(array_filter((array)$admin->json, fn($i) => ($i['db_type'] ?? '') === 'installment' && (int)($i['group_id'] ?? 0) === $inst66));
Checks::eq('...its payments listed at the cashier, found by their contract (the first is ticked)', ['150.00', '100.00', '50.00'], array_map(fn($i) => number_format((float)$i['balance'], 2, '.', ''), $sch66));

// Fixed Share Capital Billing from the cashier: a member with an open share capital account, the same person as account B
$m66 = $mkScMember('Ewing', 'Patrick', $B);
$admin->get('water/process/getCollectionBillingOptions.php?type=sharecap&member_id=' . $B, $xhr);
$sc66 = $admin->json;
$acct66 = [];
foreach ((array)($sc66['members'] ?? []) as $mm) {
    foreach ($mm['accounts'] as $aa) {
        if ((int)$aa['id'] === (int)$m66['acct']) {
            $acct66 = $aa;
        }
    }
}
Checks::true('Fixed Share Capital Billing window: the member of the account with its open share capital account, not yet on fixed billing, and the form token', ($sc66['success'] ?? false) === true
    && $acct66 && $acct66['plan'] === null && strlen((string)($sc66['operation_token'] ?? '')) === 64, substr($admin->body, 0, 300));
$scForm66 = ['csrf_token' => $admin->csrf(), 'operation_token' => $sc66['operation_token'] ?? '', 'action' => 'save', 'plan_id' => '', 'member_id' => $m66['member'], 'sav_account_id' => $m66['acct'],
    'frequency' => 'monthly', 'amount' => '60.00', 'start_date' => date('Y-m-01', strtotime($today)), 'posting_day' => 1, 'term_days' => ''];
$admin->post('water/process/saveShareCapitalBilling.php', $scForm66, $xhr);
$plan66 = (int)($admin->json['plan_id'] ?? 0);
Checks::true('...saved in JSON: on fixed billing, the bill of this month posted at once (no journal entry), a new form token', ($admin->json['success'] ?? false) === true && $plan66 > 0
    && (int)$q("SELECT COUNT(*) FROM share_capital_bills WHERE plan_id = :p AND status = 'unpaid'", ['p' => $plan66]) === 1 && strlen((string)($admin->json['operation_token'] ?? '')) === 64
    && $admin->json['operation_token'] !== $scForm66['operation_token'], substr($admin->body, 0, 300));
$admin->get('water/process/getAllReceivables.php?member_id=' . $B);
$scRec66 = array_values(array_filter((array)$admin->json, fn($i) => ($i['db_type'] ?? '') === 'sharecap' && (int)($i['group_id'] ?? 0) === $plan66));
Checks::eq('...its bill listed at the cashier, found by its billing', 1, count($scRec66));
$admin->post('water/process/saveShareCapitalBilling.php', $scForm66, $xhr);
Checks::true('...the same form sent again is refused (its token was used)', $admin->status === 422 && str_contains((string)($admin->json['error'] ?? ''), 'already submitted')
    && (int)$q("SELECT COUNT(*) FROM share_capital_plans WHERE sav_account_id = :a AND status <> 'deleted'", ['a' => $m66['acct']]) === 1, substr($admin->body, 0, 200));
$admin->get('water/process/getCollectionBillingOptions.php?type=sharecap&member_id=' . $B, $xhr);
$scAgain66 = [];
foreach ((array)($admin->json['members'] ?? []) as $mm) {
    foreach ($mm['accounts'] as $aa) {
        if ((int)$aa['id'] === (int)$m66['acct']) {
            $scAgain66 = $aa;
        }
    }
}
$admin->post('water/process/saveShareCapitalBilling.php', array_merge($scForm66, ['operation_token' => (string)($admin->json['operation_token'] ?? '')]), $xhr);
Checks::true('...the window shows the account already on fixed billing, and a second billing of it is refused', ($scAgain66['plan']['id'] ?? 0) === $plan66 && $admin->status === 422
    && str_contains((string)($admin->json['error'] ?? ''), 'already on fixed billing'), substr($admin->body, 0, 200));
$admin->get('water/process/getCollectionBillingOptions.php?type=sharecap&member_id=' . $none66, $xhr);
Checks::true('...an account that is no member of the cooperative: no member to bill', ($admin->json['success'] ?? false) === true && ($admin->json['members'] ?? null) === [] , substr($admin->body, 0, 200));

// the new bills collected at once, on one receipt each
$admin->postJson('water/process/processUnifiedPayment.php', ['member_id' => $E, 'items' => [['db_type' => 'onetime', 'db_id' => $ids66[0], 'payment_amount' => (float)$rec66[0]['balance']],
    ['db_type' => 'onetime', 'db_id' => $ids66[1], 'payment_amount' => (float)$rec66[1]['balance']], ['db_type' => 'installment', 'db_id' => (int)$sch66[0]['db_id'], 'payment_amount' => 150]],
    'tendered' => 1000, 'transaction_date' => $today, 'idempotency_key' => 'e2e66' . bin2hex(random_bytes(8))] + $cls66);
Checks::true('the cashier then collects the two charges and the first payment of the contract on one receipt', ($admin->json['success'] ?? false) === true
    && (int)$q("SELECT COUNT(*) FROM one_time_bills WHERE bill_id IN (" . implode(',', $ids66) . ") AND status = 'paid'") === 2, $admin->json['error'] ?? substr($admin->body, 0, 200));
$admin->postJson('water/process/processUnifiedPayment.php', ['member_id' => $B, 'items' => [['db_type' => 'sharecap', 'db_id' => (int)$scRec66[0]['db_id'], 'payment_amount' => 60]], 'tendered' => 60,
    'transaction_date' => $today, 'idempotency_key' => 'e2e66' . bin2hex(random_bytes(8))] + $cls66);
Checks::true('...and the share capital bill of account B', ($admin->json['success'] ?? false) === true && (string)$q('SELECT status FROM share_capital_bills WHERE bill_id = :b', ['b' => (int)$scRec66[0]['db_id']]) === 'paid',
    $admin->json['error'] ?? substr($admin->body, 0, 200));

// ======================================================================================== v67
Checks::section('v67 Imported Records: the savings, loans, time deposits and water bill balances of the imports corrected or deleted');
$ir = 'index.php?p=coop.imported_records';
$irPost = function (Browser $b, array $fields) use ($ir) {
    return $b->post($ir, $fields + ['_csrf' => $b->csrf()], ['Accept: application/json']);
};
$admin->get($ir);
Checks::true('Members & Others > Imported Records opens: the four kinds, the list, the window', $admin->status === 200 && str_contains($admin->body, '<h1>Imported Records</h1>')
    && substr_count($admin->body, '<a class="imr-tile') === 4 && str_contains($admin->body, 'id="imrModal"') && str_contains($admin->body, 'imported_records.js') && !$bad64($admin->body));
Checks::true('...in the menu after Consolidated Import', (bool)preg_match('/Consolidated Import<\/a>\s*<a class="menu-link[^"]*" href="[^"]*coop\.imported_records/', $admin->body));
foreach (['loans', 'td', 'water'] as $k) {
    $admin->get($ir . '&kind=' . $k);
    Checks::true('...its ' . $k . ' tab', $admin->status === 200 && str_contains($admin->body, 'imr-tile is-on') && !$bad64($admin->body));
}
foreach (['index.php?p=coop.import' => 'Opening Balances Import', 'index.php?p=coop.consolidated_import' => 'Consolidated Import', 'index.php?p=sav.accounts&a=import' => 'Import savings',
          'index.php?p=loan.accounts&a=import' => 'Import loans', 'index.php?p=sav.td&a=import' => 'Import time deposits', 'water/views/bill_balance_upload.php' => 'Upload Bill Balances'] as $path => $what) {
    $admin->get($path);
    Checks::true($what . ': an Imported Records button', $admin->status === 200 && str_contains($admin->body, 'p=coop.imported_records'));
}
// a savings balance of the Consolidated Import of v56
$sav67 = 0;
foreach (DB::column("SELECT id FROM sav_txns WHERE ref_type = 'import' AND is_voided = 0 ORDER BY id") as $sid) {
    if (ImportedRecords::savings((int)$sid)['lock'] === null) {
        $sav67 = (int)$sid;
        break;
    }
}
$admin->get($ir . '&a=record&kind=savings&id=' . $sav67);
$rec67 = (array)($admin->json['record'] ?? []);
Checks::true('a savings balance of the Consolidated Import (v56) read for the window: its account, cut-off date and import', $sav67 > 0 && ($rec67['kind'] ?? '') === 'savings' && ($rec67['source'] ?? '') === 'Consolidated Import'
    && array_key_exists('lock', $rec67) && $rec67['lock'] === null, substr($admin->body, 0, 300));
$old67 = (string)$q('SELECT credit FROM sav_txns WHERE id = :i', ['i' => $sav67]);
$new67 = number_format((float)$old67 + 125, 2, '.', '');
$irPost($admin, ['a' => 'save', 'kind' => 'savings', 'id' => $sav67, 'f' => ['amount' => $new67], 'reason' => '']);
Checks::true('...a correction without its reason is refused (422), nothing changed', $admin->status === 422 && str_contains((string)($admin->json['error'] ?? ''), 'reason')
    && (string)$q('SELECT credit FROM sav_txns WHERE id = :i', ['i' => $sav67]) === $old67, substr($admin->body, 0, 200));
$casEdit67 = (int)$q("SELECT COUNT(*) FROM role_page_access r JOIN pages p ON p.id = r.page_id JOIN user_roles ur ON ur.role_id = r.role_id JOIN users u ON u.id = ur.user_id
                        WHERE p.page_key = 'coop.imported_records' AND u.username = 'cashier' AND r.allowed = 1 AND r.can_edit = 1");
$irPost($cas, ['a' => 'save', 'kind' => 'savings', 'id' => $sav67, 'f' => ['amount' => $new67], 'reason' => 'The cashier tries']);
$casPage67 = Access::can('coop.imported_records', 'view', (int)$q("SELECT id FROM users WHERE username = 'cashier'"));
Checks::true('...a user without the Edit right on Imported Records is refused (' . ($casPage67 ? 'the cashier opens the page: in words' : 'the cashier does not have the page: access denied') . ')',
    ($casEdit67 ? true : ($casPage67 ? $cas->status === 422 && str_contains((string)($cas->json['error'] ?? ''), 'Edit right') : $cas->status === 403))
    && (string)$q('SELECT credit FROM sav_txns WHERE id = :i', ['i' => $sav67]) === $old67, substr($cas->body, 0, 200));
$irPost($admin, ['a' => 'save', 'kind' => 'savings', 'id' => $sav67, 'f' => ['amount' => $new67], 'reason' => 'The former ledger had 125.00 more']);
$c67 = $row('SELECT * FROM import_corrections WHERE kind = \'savings\' AND record_id = :r ORDER BY id DESC LIMIT 1', ['r' => $sav67]);
$t67 = $c67 ? $row('SELECT * FROM transactions WHERE id = :t', ['t' => $c67['txn_id']]) : null;
Checks::true('...corrected: the entry ' . $new67 . ', an adjusting voucher on the cut-off date, kept with its reason', $admin->status === 200 && (string)$q('SELECT credit FROM sav_txns WHERE id = :i', ['i' => $sav67]) === $new67
    && $t67 && $t67['txn_type'] === 'coop_jv' && $t67['txn_date'] === (string)$q('SELECT txn_date FROM sav_txns WHERE id = :i', ['i' => $sav67]) && $c67['reason'] === 'The former ledger had 125.00 more', substr($admin->body, 0, 300));
$admin->get($ir);
Checks::true('...the page lists the correction with its voucher', str_contains($admin->body, 'The former ledger had 125.00 more') && str_contains($admin->body, (string)($t67['txn_no'] ?? '#')));
// a time deposit of the Consolidated Import of v58: the term
$td67 = 0;
foreach (DB::column("SELECT t.id FROM td_placements t JOIN coop_imports c ON c.txn_id = t.placement_txn_id WHERE t.status = 'active' ORDER BY t.id") as $tid) {
    if (ImportedRecords::td((int)$tid)['lock'] === null) {
        $td67 = (int)$tid;
        break;
    }
}
$tdRow67 = $row('SELECT * FROM td_placements WHERE id = :i', ['i' => $td67]);
$tdIn67 = ['principal' => (string)($tdRow67['principal'] ?? ''), 'accrued_interest' => (string)$q('SELECT COALESCE(SUM(amount),0) FROM td_accruals WHERE placement_id = :p', ['p' => $td67]), 'term' => '9 months', 'rate' => ''];
$irPost($admin, ['a' => 'preview', 'kind' => 'td', 'id' => $td67, 'f' => $tdIn67]);
$days67 = Coop::daysBetween((string)($tdRow67['placement_date'] ?? today()), Coop::addMonths((string)($tdRow67['placement_date'] ?? today()), 9));
Checks::true('a time deposit of the Consolidated Import (v58): a term of 9 months worked out in the window', $td67 > 0 && (int)($admin->json['days'] ?? 0) === $days67, substr($admin->body, 0, 300));
$irPost($admin, ['a' => 'save', 'kind' => 'td', 'id' => $td67, 'f' => $tdIn67, 'reason' => 'Nine months on the certificate']);
Checks::true('...saved: its term, maturity date and value', $admin->status === 200 && (int)$q('SELECT term_days FROM td_placements WHERE id = :i', ['i' => $td67]) === $days67
    && (string)$q('SELECT maturity_date FROM td_placements WHERE id = :i', ['i' => $td67]) === Coop::addMonths((string)$tdRow67['placement_date'], 9), substr($admin->body, 0, 300));
// a loan of Import Loans: its mode of payment and term corrected, past due interest added, then deleted
$m67 = $row("SELECT * FROM members WHERE status = 'active' AND hold_flag = 0 AND member_no <> '' ORDER BY id DESC LIMIT 1");
$p67 = (string)$q("SELECT code FROM loan_products WHERE is_active = 1 ORDER BY sort_order, id LIMIT 1");
$eq67 = (string)$q('SELECT code FROM accounts WHERE id = :a', ['a' => Accts::get('opening_equity')]);
$lr67 = ['_line' => 2];
foreach (array_keys(LoanImport::cols()) as $k) {
    $lr67[$k] = '';
}
$lr67 = array_merge($lr67, ['member_code' => $m67['member_no'], 'member_name' => $m67['full_name'], 'loan_name' => $p67, 'principal' => '24000', 'term' => '12 months', 'mode' => 'Monthly',
    'amort_type' => 'Diminishing, equal amortization', 'rate' => '18', 'release_date' => Coop::addMonths($today, -4), 'principal_paid' => '6000', 'interest_paid' => '1000', 'penalties_paid' => '0', 'cut_off_date' => $today]);
$loan67 = Loans::byNo(LoanImport::post([$lr67], ['cut_off_date' => $today, 'balancing_account' => $eq67], 'e2e67 loans.csv', 'loan.accounts')['refs'][0]);
$admin->get($ir . '&a=record&kind=loans&id=' . $loan67['id']);
$lt67 = (array)($admin->json['record']['terms'] ?? []);
Checks::true('a loan of Import Loans read for the window: what the import was given', ($admin->json['record']['origin'] ?? '') === 'former' && ($lt67['principal_paid'] ?? '') === '6000.00' && ($lt67['term'] ?? '') === '12 months',
    substr($admin->body, 0, 300));
$irPost($admin, ['a' => 'preview', 'kind' => 'loans', 'id' => $loan67['id'], 'f' => ['mode' => 'semi_monthly', 'term' => '15 months'] + $lt67]);
Checks::true('...semi-monthly for 15 months worked out in the window: 30 amortizations', count((array)($admin->json['rows'] ?? [])) >= 30 && ($admin->json['errors'] ?? ['x']) === [], substr($admin->body, 0, 300));
$irPost($admin, ['a' => 'save', 'kind' => 'loans', 'id' => $loan67['id'], 'f' => ['mode' => 'semi_monthly', 'term' => '15 months'] + $lt67, 'reason' => 'Semi-monthly in the promissory note']);
Checks::true('...made again: the schedule of the corrected mode and term, the same principal balance', $admin->status === 200 && (string)$q('SELECT mode_of_payment FROM loan_accounts WHERE id = :l', ['l' => $loan67['id']]) === 'semi_monthly'
    && (int)$q('SELECT COUNT(*) FROM loan_schedule WHERE loan_id = :l AND principal > 0', ['l' => $loan67['id']]) === 30 && (string)$q('SELECT principal_balance FROM loan_accounts WHERE id = :l', ['l' => $loan67['id']]) === '18000.00',
    substr($admin->body, 0, 300));
$ib67 = (string)$q('SELECT interest_balance FROM loan_accounts WHERE id = :l', ['l' => $loan67['id']]);
$irPost($admin, ['a' => 'charge', 'kind' => 'loans', 'id' => $loan67['id'], 'date' => $today, 'pdi' => '150', 'pen' => '40', 'reason' => 'Charged by the former system']);
Checks::true('...past due interest 150.00 and penalties 40.00 added', $admin->status === 200 && (string)$q('SELECT interest_balance FROM loan_accounts WHERE id = :l', ['l' => $loan67['id']]) === number_format((float)$ib67 + 150, 2, '.', '')
    && (string)$q('SELECT penalty_balance FROM loan_accounts WHERE id = :l', ['l' => $loan67['id']]) === '40.00', substr($admin->body, 0, 300));
$irPost($admin, ['a' => 'delete', 'kind' => 'loans', 'id' => $loan67['id'], 'reason' => 'Imported twice']);
Checks::true('...deleted: cancelled, its principal balance taken back from Loans Receivable', $admin->status === 200 && (string)$q('SELECT status FROM loan_accounts WHERE id = :l', ['l' => $loan67['id']]) === 'cancelled'
    && abs((float)$q('SELECT COALESCE(SUM(jl.debit - jl.credit),0) FROM journal_lines jl JOIN members m ON m.other_name_id = jl.other_name_id WHERE m.id = :m AND jl.account_id = :a', ['m' => $m67['id'], 'a' => (int)$loan67['receivable_account_id']])) < 0.005,
    substr($admin->body, 0, 300));
// a water bill balance uploaded (v55): the amount, then deleted
$wl67 = 0;
foreach (DB::column('SELECT line_id FROM water_balance_upload_lines ORDER BY line_id') as $lid) {
    $b67 = ImportedRecords::bill((int)$lid);
    if ($b67 && !$b67['deleted'] && $b67['lock'] === null && $b67['billing_type'] === 'one_time') {
        $wl67 = (int)$lid;
        break;
    }
}
$wb67 = ImportedRecords::bill($wl67);
$irPost($admin, ['a' => 'save', 'kind' => 'water', 'id' => $wl67, 'f' => ['amount' => number_format((float)$wb67['amount_now'] + 50, 2, '.', ''), 'account_no' => $wb67['account']], 'reason' => 'The fee was 50.00 more']);
$live67 = WaterPosting::billPostings('one_time', (int)$wb67['bill_id']);
Checks::true('an uploaded one-time balance: 50.00 more, its invoice voided and the corrected one "-R" posted', $wl67 > 0 && $admin->status === 200 && count($live67) === 1
    && abs((float)$live67[0]['total'] - ((float)$wb67['amount_now'] + 50)) < 0.005 && str_contains((string)$live67[0]['txn_no'], '-R'), substr($admin->body, 0, 300));
$irPost($admin, ['a' => 'delete', 'kind' => 'water', 'id' => $wl67, 'reason' => 'Paid before the cut-off']);
Checks::true('...deleted: the bill marked deleted, no invoice left', $admin->status === 200 && (string)$q('SELECT status FROM one_time_bills WHERE bill_id = :b', ['b' => $wb67['bill_id']]) === 'deleted'
    && !WaterPosting::billPostings('one_time', (int)$wb67['bill_id']), substr($admin->body, 0, 300));
$admin->get($ir . '&kind=water&status=deleted');
Checks::true('...listed with the deleted ones', $admin->status === 200 && str_contains($admin->body, 'imr-state is-gone'));
Checks::true('the correction vouchers balance and are not voided on their own', (int)$q("SELECT COUNT(*) FROM import_corrections c JOIN transactions t ON t.id = c.txn_id WHERE t.is_voided = 1") === 0);

// ======================================================================================== v68
Checks::section('v68 Imported Records by import and by product; Teller > Water Bill Collection');
// a Consolidated Import over HTTP of two members, each with a loan (two loan products) and a one-time bill balance
$ciW68 = DB::all("SELECT pkey, account_number, lastname, firstname FROM water_accounts w WHERE status = 'A' AND account_number <> '' AND lastname <> '' AND firstname <> ''
                   AND NOT EXISTS (SELECT 1 FROM members m WHERE m.party_id = w.party_id) AND pkey NOT IN (" . implode(',', array_merge([0], $accts)) . ") ORDER BY pkey DESC LIMIT 2");
$accts = array_merge($accts, array_map(fn($w) => (int)$w['pkey'], $ciW68));
$lpc68 = DB::column('SELECT code FROM loan_products WHERE is_active = 1 ORDER BY sort_order, id LIMIT 2');
$rel68 = Coop::addMonths($today, -4);
$ciCsv68 = "Member No,Last Name,First Name,Middle Name,Birth Date,Member Type,Membership Date,Barangay,City,Province,Water Account,Savings Code,Savings Balance,Loan Name,Principal,Term,Mode,Amortization Type,Interest Rate,Release Date,Principal Paid,Interest Paid,Penalties Paid,Loan No,One-Time Balance,One-Time Code\n"
    . "E68-001,\"{$ciW68[0]['lastname']}\",\"{$ciW68[0]['firstname']}\",-,1981-04-05,REG,2018-03-01,Poblacion,San Isidro,Nueva Ecija,{$ciW68[0]['account_number']},03,700,{$lpc68[0]},24000,12 months,Monthly,\"Diminishing, equal amortization\",18,$rel68,6000,1000,0,E68-LN-1,410,$ciFee\n"
    . "E68-002,\"{$ciW68[1]['lastname']}\",\"{$ciW68[1]['firstname']}\",-,1984-09-10,REG,2019-06-01,San Roque,San Isidro,Nueva Ecija,{$ciW68[1]['account_number']},03,500," . ($lpc68[1] ?? $lpc68[0]) . ",12000,12 months,Monthly,\"Diminishing, equal amortization\",18,$rel68,3000,500,0,E68-LN-2,275,$ciFee\n";
$ciPost($admin, ['a' => 'create', 'file_name' => 'Consolidated_Import_e2e68.csv', 'bytes' => (string)strlen($ciCsv68)]);
$ciId68 = (int)($admin->json['id'] ?? 0);
$ciPost($admin, ['a' => 'chunk', 'id' => (string)$ciId68, 'index' => '0'], $ciCsv68);
$ciPost($admin, ['a' => 'parse', 'id' => (string)$ciId68]);
$admin->post($ci . '&id=' . $ciId68, ['_csrf' => $admin->csrf(), 'action' => 'options', 'id' => (string)$ciId68, 'cut_off_date' => $today, 'savings_txn_code' => 'INI', 'balancing_account' => '3900',
    'class_id' => (string)$classId, 'installments' => '1', 'payment_mode' => 'Monthly']);
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'check', 'id' => (string)$ciId68]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'save', 'id' => (string)$ciId68]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
Checks::true('a Consolidated Import of two members, each with a loan and a one-time bill balance, saved', ($admin->json['done'] ?? false) === true && ($admin->json['saved'] ?? 0) === 2
    && (int)$q("SELECT COUNT(*) FROM loan_accounts WHERE loan_no IN ('E68-LN-1', 'E68-LN-2')") === 2, substr($admin->body, 0, 300));
// the records of the Consolidated Import shown in a tab of each kind, with how many
$ciLoans68 = ImportedRecords::list('loans', ImportedRecords::filters('loans', ['src' => 'ci']), 1);
$ownLoans68 = ImportedRecords::list('loans', ImportedRecords::filters('loans', ['src' => 'own']), 1);
$admin->get($ir . '&kind=loans&src=ci');
$list68 = substr($admin->body, 0, (int)strpos($admin->body, 'imr-history') ?: strlen($admin->body));
Checks::true('Loans, tab Consolidated Import: its ' . $ciLoans68['total'] . ' loan(s), the tab on, its product shown, no loan of Import Loans', $admin->status === 200 && !$bad64($admin->body)
    && (bool)preg_match('/class="imr-src is-on"[^>]*>Consolidated Import <span class="imr-src-n">' . preg_quote(number_format($ciLoans68['total']), '/') . '<\/span>/', $admin->body)
    && $ciLoans68['total'] > 0 && !array_filter($ciLoans68['rows'], fn($r) => !str_contains($list68, '>' . h($r['loan_no']) . '<') || !str_contains($list68, h($r['product_name'])))
    && !array_filter($ownLoans68['rows'], fn($r) => str_contains($list68, '>' . h($r['loan_no']) . '<')), substr(strip_tags($admin->body), 0, 200));
Checks::true('...the two loans of the file among them', str_contains($list68, '>E68-LN-1<') && str_contains($list68, '>E68-LN-2<'));
$lc68 = ImportedRecords::sourceCounts('loans', ImportedRecords::filters('loans', []));
$admin->get($ir . '&kind=loans');
Checks::true('...the tabs: All imports (' . array_sum($lc68) . ') and each import that brought loans (' . json_encode($lc68) . ')', str_contains($admin->body, '>All imports <span class="imr-src-n">' . number_format(array_sum($lc68)) . '</span>')
    && str_contains($admin->body, 'aria-label="Imports"') && (bool)preg_match('/<a class="imr-src is-on" href="[^"]*index\.php\?p=coop\.imported_records&amp;kind=loans"/', $admin->body)
    && !array_filter($lc68, fn($n, $k) => ($n > 0) !== str_contains($admin->body, 'index.php?p=coop.imported_records&amp;kind=loans&amp;src=' . $k . '"'), ARRAY_FILTER_USE_BOTH));
// filtered by the loan product
$lp68 = ImportedRecords::productOptions('loans', ImportedRecords::filters('loans', ['src' => 'ci']));
$lpId68 = (string)array_key_first($lp68);
$admin->get($ir . '&kind=loans&src=ci&product=' . rawurlencode($lpId68));
Checks::true('...filtered by the loan product "' . ($lp68[$lpId68][0] ?? '') . '": its ' . ($lp68[$lpId68][1] ?? 0) . ' loan(s), the choice made',
    $admin->status === 200 && $lpId68 !== '' && substr_count($admin->body, 'data-imr="edit" data-kind="loans"') === min(ImportedRecords::PAGE_ROWS, (int)($lp68[$lpId68][1] ?? -1))
    && str_contains($admin->body, '<option value="' . h($lpId68) . '" selected>' . h($lp68[$lpId68][0]) . ' (' . number_format($lp68[$lpId68][1]) . ')</option>') && str_contains($admin->body, '>Loan product</label>'));
// water bills of the Consolidated Import, by bill code (its code and name) and found by the bill's name
$wo68 = ImportedRecords::productOptions('water', ImportedRecords::filters('water', []));
$wc68 = '';
foreach ($wo68 as $v => [$label, $n]) {
    if ($v !== ImportedRecords::NO_BILL_CODE) {
        $wc68 = (string)$v;
        break;
    }
}
$admin->get($ir . '&kind=water');
Checks::true('Water Bills: the Bill code filter with each bill code by its code and its name, and how many', $admin->status === 200 && $wc68 !== '' && str_contains($admin->body, '>Bill code</label>')
    && str_contains($admin->body, '<option value="' . h($wc68) . '">' . h($wo68[$wc68][0]) . ' (' . number_format($wo68[$wc68][1]) . ')</option>') && str_contains($admin->body, 'data-combo-placeholder="All bill codes"'));
$admin->get($ir . '&kind=water&product=' . rawurlencode($wc68));
$wcRows68 = ImportedRecords::list('water', ImportedRecords::filters('water', ['product' => $wc68]), 1);
Checks::true('...one bill code chosen: only its bills (' . $wcRows68['total'] . ')', $admin->status === 200 && $wcRows68['total'] === (int)$wo68[$wc68][1]
    && substr_count($admin->body, 'data-imr="edit" data-kind="water"') === min(ImportedRecords::PAGE_ROWS, $wcRows68['total']));
$wcName68 = trim((string)$q('SELECT description FROM bill_codes WHERE code_id = :c', ['c' => (int)$wc68]));
$admin->get($ir . '&kind=water&q=' . rawurlencode($wcName68));
Checks::true('...found by the bill\'s name ("' . $wcName68 . '")', $admin->status === 200 && $wcName68 !== '' && str_contains($admin->body, h($wcName68)) && str_contains($admin->body, 'imr-prod'));
$ciWater68 = ImportedRecords::sourceCounts('water', ImportedRecords::filters('water', []));
$admin->get($ir . '&kind=water&src=ci');
Checks::true('...tab Consolidated Import: ' . $ciWater68['ci'] . ' bill balance(s), Upload Bill Balances ' . $ciWater68['own'], $admin->status === 200
    && str_contains($admin->body, '>Consolidated Import <span class="imr-src-n">' . number_format($ciWater68['ci']) . '</span>') && str_contains($admin->body, '>Upload Bill Balances <span class="imr-src-n">' . number_format($ciWater68['own']) . '</span>'));
$feeId68 = (int)$q('SELECT code_id FROM bill_codes WHERE code = :c', ['c' => $ciFee]);
$admin->get($ir . '&kind=water&src=ci&product=' . $feeId68);
Checks::true('...tab Consolidated Import with bill code ' . $ciFee . ': the two bill balances of the file', $admin->status === 200 && substr_count($admin->body, 'data-imr="edit" data-kind="water"') === 2
    && str_contains($admin->body, h($ciW68[0]['lastname'])) && str_contains($admin->body, h($ciW68[1]['lastname'])) && str_contains($admin->body, '>' . h($ciFee) . '</span>'));
$sp68 = ImportedRecords::productOptions('savings', ImportedRecords::filters('savings', []));
$admin->get($ir . '&kind=savings&product=' . rawurlencode((string)array_key_first($sp68)) . '&src=nonsense&status=deleted');
Checks::true('Savings: the Savings product filter; an import it does not know is no filter', $admin->status === 200 && str_contains($admin->body, '>Savings product</label>') && !str_contains($admin->body, 'name="src"')
    && str_contains($admin->body, 'class="imr-src is-on" href="') && !$bad64($admin->body));
$admin->get($ir . '&kind=td');
Checks::true('Time Deposits: the Time deposit product filter', $admin->status === 200 && str_contains($admin->body, '>Time deposit product</label>'));
// the menu: Teller > Water Bill Collection, out of Water Billing
$menuOf68 = function (string $body, string $module): string {
    $at = strpos($body, 'id="m-' . $module . '"');
    if ($at === false) {
        return '';
    }
    $next = strpos($body, 'class="accordion-item', $at);
    return substr($body, $at, ($next === false ? strlen($body) : $next) - $at);
};
$admin->get('index.php?p=teller.receipts');
$tm68 = $menuOf68($admin->body, 'teller');
$wm68 = $menuOf68($admin->body, 'water');
Checks::true('the menu: Teller > Water Bill Collection with Collection Management, Collections (Cashier), Payment History and Disconnection Management, before its reports',
    $admin->status === 200 && (bool)preg_match('/Official Receipt List<\/a>\s*<div class="menu-group">Water Bill Collection<\/div>\s*<a[^>]*collection_management\.php[^>]*>Collection Management<\/a>\s*<a[^>]*water_bills_collection\.php[^>]*>Collections \(Cashier\)<\/a>\s*<a[^>]*payment_history\.php[^>]*>Payment History<\/a>\s*<a[^>]*disconnection_management\.php[^>]*>Disconnection Management<\/a>\s*<details class="menu-reports"/', $tm68));
Checks::true('...Water Billing without them, its other pages there', $wm68 !== '' && !str_contains($wm68, 'water_bills_collection.php') && !str_contains($wm68, 'payment_history.php') && !str_contains($wm68, '>Collection<')
    && str_contains($wm68, 'bill_balance_upload.php'));
$admin->get('water/views/water_bills_collection.php');
Checks::true('Collections (Cashier) opens with the Teller menu open on it', $admin->status === 200 && (bool)preg_match('/<div class="wsh-mod open" data-module="teller">/', $admin->body)
    && (bool)preg_match('/class="wsh-link active" href="[^"]*water_bills_collection\.php" aria-current="page">Collections \(Cashier\)/', $admin->body) && str_contains($admin->body, '<div class="wsh-group">Water Bill Collection</div>'));
$admin->get('water/views/bill_codes.php');
Checks::true('...a page of Water Billing still opens the Water Billing menu', $admin->status === 200 && str_contains($admin->body, '<div class="wsh-mod open" data-module="water">'));
$cas->get('water/views/water_bills_collection.php');
Checks::true('the cashier: Collections (Cashier) as before, under Teller > Water Bill Collection', $cas->status === 200 && str_contains($cas->body, '<div class="wsh-mod open" data-module="teller">')
    && str_contains($cas->body, '<div class="wsh-group">Water Bill Collection</div>'));
$casRole68 = (int)$q("SELECT id FROM roles WHERE name = 'Cashier'");
$wbcId68 = (int)$q("SELECT id FROM pages WHERE page_key = 'water.water_bills_collection'");
$admin->get('index.php?p=admin.page_access&mode=role&role_id=' . $casRole68);
Checks::true('Page Access Configuration lists Collections (Cashier) under Teller', $admin->status === 200 && str_contains($admin->body, 'name="access[' . $wbcId68 . ']" data-module="teller"'));

// ======================================================================================== v69 (workbook v30)
Checks::section('v69 Financial > Reporting; Imported Records: View Amortization, View Ledger, Print (Save as PDF), Export to Excel; Import Fixed Assets');
// Report Center, Memorized Reports and Saved Report Layouts: the first section of the Financial menu
$admin->get('index.php?p=home.reports');
$fm69 = $menuOf68($admin->body, 'coa');
$hm69 = $menuOf68($admin->body, 'home');
Checks::true('the menu: Financial > Reporting (Report Center, Memorized Reports, Saved Report Layouts) before Lists, open on the Report Center',
    $admin->status === 200 && (bool)preg_match('/<div class="menu-group">Reporting<\/div>\s*<a class="menu-link active" href="[^"]*p=home\.reports">Report Center<\/a>\s*<a class="menu-link[^"]*" href="[^"]*p=home\.memorized">Memorized Reports<\/a>\s*<a class="menu-link[^"]*" href="[^"]*p=home\.report_layouts">Saved Report Layouts<\/a>\s*<div class="menu-group">Lists<\/div>/', $fm69)
    && str_contains($admin->body, 'id="m-coa" class="accordion-collapse collapse show"'), substr($fm69, 0, 400));
Checks::true('...the Home menu without them (Home Dashboard, Find)', $hm69 !== '' && !str_contains($hm69, 'p=home.reports') && !str_contains($hm69, 'p=home.memorized') && !str_contains($hm69, 'p=home.report_layouts')
    && str_contains($hm69, 'p=home.dashboard') && str_contains($hm69, 'p=home.find'));
$admin->get('index.php?p=home.memorized');
Checks::true('Memorized Reports and Saved Report Layouts open as before', $admin->status === 200 && str_contains($admin->body, '<h1>Memorized Reports</h1>') && !$bad64($admin->body)
    && $admin->get('index.php?p=home.report_layouts')->status === 200 && str_contains($admin->body, '<h1>Saved Report Layouts</h1>'));
$admin->get('water/views/bill_codes.php');
Checks::true('...and the water pages\' menu shows Financial > Reporting too', $admin->status === 200 && (bool)preg_match('/<div class="wsh-group">Reporting<\/div>\s*<a[^>]*p=home\.reports[^>]*>Report Center<\/a>/', $admin->body));
$rcId69 = (int)$q("SELECT id FROM pages WHERE page_key = 'home.reports'");
$admin->get('index.php?p=admin.page_access&mode=role&role_id=' . $casRole68);
Checks::true('Page Access Configuration lists the Report Center under Financial', $admin->status === 200 && str_contains($admin->body, 'name="access[' . $rcId69 . ']" data-module="coa"'));

// Imported Records > Loans: View Amortization and View Ledger, from the row and from the window that corrects the loan
$admin->get($ir . '&kind=loans&src=ci');
$l69 = (int)$q("SELECT id FROM loan_accounts WHERE loan_no = 'E68-LN-1'");
Checks::true('Imported Records > Loans: each loan with View Amortization and View Ledger', $admin->status === 200 && str_contains($admin->body, 'data-imr-view="amort" data-id="' . $l69 . '"')
    && str_contains($admin->body, 'data-imr-view="ledger" data-id="' . $l69 . '"') && str_contains($admin->body, 'id="imrView"') && !$bad64($admin->body));
Checks::true('...and the window that corrects a loan has them in its footer', str_contains($admin->body, 'data-imr-goview="amort"') && str_contains($admin->body, 'data-imr-goview="ledger"')
    && (bool)preg_match('/data-imr-goview="amort"><i class="bi bi-calendar3" aria-hidden="true"><\/i> View Amortization<\/button>/', $admin->body));
$admin->get($ir . '&a=loan_view&what=amort&id=' . $l69, ['X-Requested-With: fetch']);
$sch69 = Loans::scheduleRows($l69);
Checks::true('View Amortization: the amortization schedule of loan E68-LN-1, its ' . count($sch69) . ' amortizations', $admin->status === 200 && str_contains($admin->body, '>E68-LN-1<')
    && substr_count($admin->body, '<tr class="') === count($sch69) && str_contains($admin->body, Dec::money($sch69[0]['principal'])) && !str_contains($admin->body, '<html'));
$admin->get($ir . '&a=loan_view&what=ledger&id=' . $l69, ['X-Requested-With: fetch']);
$pb69 = $admin->body;
$admin->get($ir . '&a=loan_view&what=ledger&view=all&id=' . $l69, ['X-Requested-With: fetch']);
Checks::true('View Ledger: the loan ledger, Passbook View and View All', str_contains($pb69, 'la-ledger') && str_contains($pb69, 'Passbook View:') && str_contains($admin->body, 'View All:') && str_contains($admin->body, '>E68-LN-1<'));
$admin->get($ir . '&a=loan_view&what=amort&id=' . $l69 . '&print=1');
Checks::true('...printed on a page of its own', $admin->status === 200 && str_contains($admin->body, 'la-print-title">Amortization Schedule<') && str_contains($admin->body, 'window.print()'));
$notImp69 = (int)$q("SELECT id FROM loan_accounts WHERE release_mode <> 'opening' ORDER BY id LIMIT 1");
$admin->get($ir . '&a=loan_view&what=amort&id=' . ($notImp69 ?: 999999999), ['X-Requested-With: fetch']);
Checks::true('...only an imported loan', str_contains($admin->body, 'That imported loan is not on file.'));

// Print (with Save as PDF) and Export to Excel: every record the filters find
$s69 = ImportedRecords::sheet('loans', ['src' => 'ci']);
$admin->get($ir . '&kind=loans&src=ci');
Checks::true('Print and Export to Excel beside the tabs, with the filters of the list', str_contains($admin->body, 'class="imr-tools"')
    && str_contains($admin->body, 'kind=loans&amp;src=ci&amp;a=print"') && str_contains($admin->body, 'kind=loans&amp;src=ci&amp;a=xlsx"')
    && (bool)preg_match('/<i class="bi bi-printer" aria-hidden="true"><\/i> Print<\/a>\s*<a[^>]*><i class="bi bi-file-earmark-excel" aria-hidden="true"><\/i> Export to Excel<\/a>/', $admin->body));
$admin->get($ir . '&kind=loans&src=ci&a=print');
Checks::true('Print: a print preview of the ' . $s69['count'] . ' loans of the Consolidated Import (every page), with Save as PDF and Print', $admin->status === 200 && str_contains($admin->body, '<strong>Print preview</strong>')
    && substr_count(substr($admin->body, (int)strpos($admin->body, '<tbody>'), (int)strpos($admin->body, '</tbody>') - (int)strpos($admin->body, '<tbody>')), '<tr>') === $s69['count']
    && str_contains($admin->body, 'kind=loans&amp;src=ci&amp;a=pdf"><i class="bi bi-file-earmark-pdf" aria-hidden="true"></i> Save as PDF</a>') && str_contains($admin->body, 'onclick="window.print()"')
    && str_contains($admin->body, 'Showing: Import: Consolidated Import; Show: On file') && str_contains($admin->body, 'IMPORTED LOANS') && str_contains($admin->body, '>E68-LN-1<') && !$bad64($admin->body),
    substr(strip_tags($admin->body), 0, 300));
Checks::true('...the total line: how many, the balances added up', str_contains($admin->body, '>Total, ' . number_format($s69['count']) . ' loan' . ($s69['count'] === 1 ? '' : 's') . '<')
    && str_contains($admin->body, '>' . Dec::money($s69['totals']['principal']) . '<'));
$admin->get($ir . '&kind=loans&src=ci&a=pdf');
Checks::true('Save as PDF: a PDF file of the same records', $admin->status === 200 && str_starts_with($admin->body, '%PDF-') && str_contains($admin->body, '%%EOF'));
$admin->get($ir . '&kind=loans&src=ci&a=xlsx');
$x69 = sys_get_temp_dir() . '/e2e_imr69.xlsx';
file_put_contents($x69, $admin->body);
$xr69 = str_starts_with($admin->body, 'PK') ? XlsxReader::numbered($x69) : [];
@unlink($x69);
$xh69 = $xr69[5] ?? [];
Checks::true('Export to Excel: a workbook with the title, the filters, the columns and a row for each loan, the total last', ($xr69[1][0] ?? '') === 'Imported Loans'
    && ($xr69[3][0] ?? '') === 'Import: Consolidated Import; Show: On file' && $xh69 === array_column($s69['cols'], 'label')
    && count($xr69) === 4 + $s69['count'] + 1 && str_starts_with((string)(end($xr69)[0] ?? ''), 'Total, '), json_encode(array_slice($xr69, 0, 6)));
$pc69 = array_search('Principal balance', $xh69, true);
Checks::true('...the amounts as numbers (the principal balances add up to ' . Dec::money($s69['totals']['principal']) . ')', $pc69 !== false
    && Dec::cmp(Dec::sum(array_map(fn($r) => (string)($r[$pc69] ?? '0'), array_slice($xr69, 4, $s69['count']))), $s69['totals']['principal']) === 0);
$wF69 = ImportedRecords::filters('water', ['src' => 'ci', 'product' => (string)$feeId68]);
$ws69 = ImportedRecords::sheet('water', $wF69);
$admin->get($ir . '&kind=water&src=ci&product=' . $feeId68 . '&a=print');
Checks::true('Water Bills printed by bill code: the ' . $ws69['count'] . ' bills of ' . $ciFee . ' of the Consolidated Import, each with its bill code and name', $admin->status === 200 && $ws69['count'] >= 2
    && str_contains($admin->body, 'Bill code: ' . h(ImportedRecords::productText('water', (string)$feeId68))) && substr_count($admin->body, '<td>' . h($ciFee) . '</td>') === $ws69['count']);
$admin->get($ir . '&kind=water&src=ci&product=' . $feeId68 . '&a=xlsx');
Checks::true('...exported to Excel too', $admin->status === 200 && str_starts_with($admin->body, 'PK'));
foreach (['savings' => 'Imported Savings', 'td' => 'Imported Time Deposits'] as $k69 => $t69) {
    $admin->get($ir . '&kind=' . $k69 . '&a=print');
    Checks::true($t69 . ': the print preview of the ' . ImportedRecords::total($k69, ImportedRecords::filters($k69, [])) . ' records', $admin->status === 200 && str_contains($admin->body, '<strong>Print preview</strong>')
        && str_contains($admin->body, h(mb_strtoupper($t69))) && !$bad64($admin->body));
}
// a user who may look at the imported records but not print them
$vr69 = (int)($q("SELECT id FROM roles WHERE name = 'E2E69 Records Viewer'") ?: DB::insert('roles', ['name' => 'E2E69 Records Viewer', 'description' => 'Looks at the imported records']));
DB::run('INSERT IGNORE INTO role_page_access (role_id, page_id, allowed, can_create, can_edit, can_delete, can_print, can_approve) SELECT :r, id, 1, 0, 0, 0, 0, 0 FROM pages WHERE page_key = :k',
    ['r' => $vr69, 'k' => 'coop.imported_records']);
$vu69 = (int)($q("SELECT id FROM users WHERE username = 'e2e69viewer'") ?: DB::insert('users', ['username' => 'e2e69viewer', 'full_name' => 'E2E Records Viewer', 'email' => 'e2e69@example.test',
    'password_hash' => Auth::hash($PASS2), 'status' => 'active', 'must_change_password' => 0, 'password_changed_at' => date('Y-m-d H:i:s')]));
DB::run('INSERT IGNORE INTO user_roles (user_id, role_id) VALUES (:u, :r)', ['u' => $vu69, 'r' => $vr69]);
$vw69 = new Browser($base, 'viewer69');
Checks::true('a user without the Print/Export right signs in', $vw69->login('e2e69viewer', $PASS2));
$vw69->get($ir . '&kind=loans');
$vwList69 = $vw69->status === 200 && !str_contains($vw69->body, 'class="imr-tools"') && str_contains($vw69->body, 'data-imr-view="amort"');
$vw69->get($ir . '&kind=loans&a=xlsx');
Checks::true('...sees the loans and their schedule and ledger, but no Print or Export to Excel, and cannot export by the address', $vwList69 && !str_starts_with($vw69->body, 'PK') && ($vw69->status === 403 || str_contains($vw69->body, 'denied')));

// Fixed Asset Register > Import Fixed Assets: read for review, corrected, a row removed, uploaded
$fa69 = 'index.php?p=fa.register';
$admin->get($fa69);
Checks::true('Fixed Asset Register: Import Fixed Assets before New asset', $admin->status === 200
    && (bool)preg_match('/a=import"><i class="bi bi-box-arrow-in-down"><\/i> Import Fixed Assets<\/a>\s*<a class="btn btn-sm btn-primary" href="[^"]*a=new"><i class="bi bi-plus-lg"><\/i> New asset<\/a>/', $admin->body) && !$bad64($admin->body));
$admin->get($fa69 . '&a=import');
Checks::true('Import Fixed Assets: a CSV file or an Excel workbook, the Excel and CSV templates, how the general ledger records them', $admin->status === 200 && str_contains($admin->body, 'CSV file or Excel workbook (.csv, .xlsx, .xls)')
    && str_contains($admin->body, 'Download the Excel template') && str_contains($admin->body, 'name="entry"') && str_contains($admin->body, 'Post an opening balance for each asset (against Opening Balance Equity)')
    && str_contains($admin->body, 'name="through"') && !$bad64($admin->body));
$admin->get($fa69 . '&a=import&t=template&f=xlsx');
Checks::true('...the Excel template: a workbook', $admin->status === 200 && str_starts_with($admin->body, 'PK'));
$admin->get($fa69 . '&a=import&t=template');
Checks::true('...the CSV template', str_starts_with(preg_replace('/^\xEF\xBB\xBF/', '', $admin->body), 'asset_no,description,category,location,acquisition_date,cost,salvage_value,useful_life_years,method,opening_accum_dep,opening_through,'));
$faCsv69 = sys_get_temp_dir() . '/e2e_fa69.csv';
file_put_contents($faCsv69, "Asset No,Description,Category,Location,Date Acquired,Cost,Salvage Value,Useful Life,Depreciation Method,Accumulated Depreciation,Depreciated Through\n"
    . ",E2E69 Pump house,Buildings,E2E69 Pump Station,2019-06-01,\"2,400,000.00\",0,25,Straight line,\"672,000.00\",2025-12-31\n"
    . ",E2E69 Pickup,Transportation Equipment,,2023-03-15,\"1,150,000.00\",\"115,000.00\",,,\"500,000.00\",\n"
    . ",E2E69 Laptops,Computer Gear,,2025-07-01,\"150,000.00\",0,3,SYD,,\n"
    . ",E2E69 Bad row,Buildings,,not a date,0,,5,,,\n");
$faBefore69 = (int)$q('SELECT COUNT(*) FROM fixed_assets');
$admin->postMultipart($fa69 . '&a=import', ['_csrf' => $admin->csrf(), 'step' => 'read', 'entry' => 'opening', 'through' => '2026-11-30'], ['file' => [$faCsv69, 'register.csv', 'text/csv']]);
@unlink($faCsv69);
Checks::true('the file read for review: four assets, two in red with their reasons, nothing saved', $admin->status === 200 && substr_count($admin->body, '<tbody class="csvr-rec') === 4
    && substr_count($admin->body, 'csvr-rec is-bad') === 2 && str_contains($admin->body, '&quot;Computer Gear&quot; is not an asset category') && str_contains($admin->body, 'is not a date')
    && (int)$q('SELECT COUNT(*) FROM fixed_assets') === $faBefore69 && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
Checks::true('...each asset\'s other details as a form under its row (Details); the life and method of the category, the date chosen for the file', str_contains($admin->body, '<span>Details</span>')
    && str_contains($admin->body, 'Life: 5 years, the category&#039;s.') && str_contains($admin->body, 'Depreciated through 11/30/2026, the date chosen for the file.')
    && str_contains($admin->body, 'Net book value <strong>1,728,000.00</strong>') && str_contains($admin->body, 'data-fai-sum'));
preg_match('/name="_once" value="([0-9a-f]+)"/', $admin->body, $once69);
$fr69 = [
    ['_line' => 2, 'description' => 'E2E69 Pump house', 'category' => 'Buildings', 'location' => 'E2E69 Pump Station', 'acquisition_date' => '2019-06-01', 'cost' => '2,400,000.00', 'salvage_value' => '0',
        'useful_life_years' => '25', 'method' => 'Straight-line', 'opening_accum_dep' => '672,000.00', 'opening_through' => '2025-12-31'],
    ['_line' => 3, 'description' => 'E2E69 Pickup', 'category' => 'Transportation Equipment', 'acquisition_date' => '2023-03-15', 'cost' => '1,150,000.00', 'salvage_value' => '115,000.00',
        'useful_life_years' => '', 'method' => '', 'opening_accum_dep' => '500,000.00', 'opening_through' => ''],
    ['_line' => 4, 'description' => 'E2E69 Laptops', 'category' => 'Computer Gear', 'acquisition_date' => '2025-07-01', 'cost' => '150,000.00', 'salvage_value' => '0', 'useful_life_years' => '3', 'method' => 'SYD'],
];
$admin->post($fa69 . '&a=import', ['_csrf' => $admin->csrf(), 'step' => 'check', 'entry' => 'opening', 'through' => '2026-11-30', 'rows_json' => json_encode($fr69)], ['X-CSVR-CHECK: 1']);
Checks::true('...the bad row removed; checked as the cells change: the category still in red', count($admin->json['rows'] ?? []) === 3 && ($admin->json['rows'][2]['bad'] ?? null) === true
    && in_array('category', $admin->json['rows'][2]['named'] ?? [], true) && ($admin->json['rows'][0]['bad'] ?? null) === false);
$fr69[2]['category'] = 'Computer and POS Equipment';
$admin->post($fa69 . '&a=import', ['_csrf' => $admin->csrf(), 'step' => 'check', 'entry' => 'opening', 'through' => '2026-11-30', 'rows_json' => json_encode($fr69)], ['X-CSVR-CHECK: 1']);
Checks::true('...the category chosen: every row ready', count($admin->json['rows'] ?? []) === 3 && !array_filter($admin->json['rows'] ?? [], fn($r) => $r['bad']));
$admin->post($fa69 . '&a=import', ['_csrf' => $admin->csrf(), '_once' => $once69[1] ?? '', 'step' => 'post', 'entry' => 'opening', 'through' => '2026-11-30', 'file_name' => 'register.csv', 'rows_json' => json_encode($fr69)]);
$up69 = DB::all("SELECT fa.*, t.txn_type FROM fixed_assets fa LEFT JOIN transactions t ON t.id = fa.acquisition_txn_id WHERE fa.description LIKE 'E2E69 %' ORDER BY fa.id");
Checks::true('Upload: the three assets on the Fixed Asset Register, as reviewed, each with its opening balance', str_contains($admin->body, '3 fixed assets added to the register:') && count($up69) === 3
    && $up69[1]['opening_through'] === '2026-11-30' && $up69[1]['method'] === 'declining_balance' && $up69[2]['method'] === 'syd' && array_unique(array_column($up69, 'txn_type')) === ['opening_balance']
    && str_contains($admin->url, 'fa.register') && str_contains($admin->body, 'E2E69 Pump house'), substr(strip_tags($admin->body), 0, 300));
$admin->post($fa69 . '&a=import', ['_csrf' => $admin->csrf(), '_once' => $once69[1] ?? '', 'step' => 'post', 'entry' => 'opening', 'through' => '2026-11-30', 'file_name' => 'register.csv', 'rows_json' => json_encode($fr69)]);
Checks::true('...the same upload sent again (Back, refresh) uploads nothing', (int)$q("SELECT COUNT(*) FROM fixed_assets WHERE description LIKE 'E2E69 %'") === 3);
$cas->get($fa69 . '&a=import');
Checks::true('...a user without the Create right of the Fixed Asset Register cannot import', $cas->status === 403 || str_contains($cas->body, 'denied'));

// ======================================================================================== v70 (workbook v31)
Checks::section('v70 Consolidated Import: a water account no. not on file recorded, then its bill balances; savings, time deposits and loans with the numbers of the file; no date of birth for joint and institutional members');
$admin->get($ci);
Checks::true('the format: a number not on file recorded first, then its bill balances; the numbers of the file; the date of birth of joint and institutional members', $admin->status === 200 && !$bad64($admin->body)
    && str_contains($admin->body, 'the account is recorded for the member with that number first, then its bill balances are posted to it')
    && str_contains($admin->body, '<strong>Savings, time deposits and loans</strong> are opened for the member with the numbers of the file')
    && (bool)preg_match('/<strong>Date of birth:<\/strong> needed for every member except a joint or institutional member type \([^)]*Regular - Joint[^)]*\)/', $admin->body));
$no70 = 'E70-' . substr((string)time(), -5);
$lp70 = (string)$q('SELECT code FROM loan_products WHERE is_active = 1 ORDER BY sort_order, id LIMIT 1');
$rel70 = Coop::addMonths($today, -5);
$dep70 = date('Y-m-d', strtotime($today . ' -40 days'));
$ciCsv70 = "Member No,Last Name,First Name,Middle Name,Birth Date,Member Type,Membership Date,Barangay,City,Province,Water Account No.,Savings Code,Savings Balance,Savings Account No,"
    . "td_principal,td_date_deposited,td_term,td_rate,td_product,td_certificate_no,Loan Name,Principal,Term,Mode,Amortization Type,Interest Rate,Release Date,Principal Paid,Interest Paid,Penalties Paid,Loan No,One-Time Balance,One-Time Code\n"
    . "E70-001,Cruz-Santos,Pedro and Ana,-,,Associate - Joint,2026-01-01,Canbanua,Argao,Cebu,{$no70}A,03,1000,E70-SA-1,20000,$dep70,180 days,4.5,E58,E70-TD-1,$lp70,30000,12 months,Monthly,\"Diminishing, equal amortization\",18,$rel70,10000,1500,0,E70-LN-1,640,$ciFee\n"
    . "E70-002,Argao Water Users,Association,-,,ASN,2026-01-01,Poblacion,Argao,Cebu,{$no70}B,03,500,,,,,,,,,,,,,,,,,,,180,$ciFee\n"
    . "E70-003,Tan,Rosa,-,,REG,2026-01-01,Poblacion,Argao,Cebu,,03,100,,,,,,,,,,,,,,,,,,,,\n";
$ciPost($admin, ['a' => 'create', 'file_name' => 'transition_e2e70.csv', 'bytes' => (string)strlen($ciCsv70)]);
$c70 = (int)($admin->json['id'] ?? 0);
$ciPost($admin, ['a' => 'chunk', 'id' => (string)$c70, 'index' => '0'], $ciCsv70);
$ciPost($admin, ['a' => 'parse', 'id' => (string)$c70]);
$admin->get($ci . '&id=' . $c70);
Checks::true('the file read: Values for the blank cells with the water rate code and pipe size of the accounts to record', $admin->status === 200 && !$bad64($admin->body)
    && str_contains($admin->body, 'Water-service accounts to record') && str_contains($admin->body, 'name="water_rate_code"') && str_contains($admin->body, '<option value="">None yet (set on Water Service Accounts)</option>')
    && str_contains($admin->body, 'name="water_pipe_size"') && str_contains($admin->body, 'A water account no. that is not on file is recorded for its member with that number, then its bill balances are posted to it'));
$admin->post($ci . '&id=' . $c70, ['_csrf' => $admin->csrf(), 'action' => 'options', 'id' => (string)$c70, 'cut_off_date' => $today, 'savings_txn_code' => 'INI', 'balancing_account' => '3900',
    'class_id' => (string)$classId, 'installments' => '1', 'payment_mode' => 'Monthly', 'water_rate_code' => '', 'water_pipe_size' => '']);
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'check', 'id' => (string)$c70]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
$admin->get($ci . '&a=lines&id=' . $c70 . '&kind=member');
$l70 = [];
foreach ((array)($admin->json['lines'] ?? []) as $l) {
    $l70[$l['values']['member_no'] ?? ''] = $l;
}
Checks::true('Members: the joint member with no date of birth and a water account no. not on file good: "it is recorded for the member with this number ... then its bill balances are posted to it"',
    ($l70['E70-001']['errors'] ?? ['x']) === [] && str_contains(implode(' ', $l70['E70-001']['notes'] ?? []), 'Water account no. ' . $no70 . 'A is not on file: it is recorded for the member with this number (no rate code yet')
    && str_contains(implode(' ', $l70['E70-001']['notes'] ?? []), 'set its rate code and pipe size on Water Service Accounts before its first reading'), json_encode($l70['E70-001'] ?? null));
Checks::true('...the institution (ASN) with no date of birth good', ($l70['E70-002']['errors'] ?? ['x']) === []);
Checks::true('...the regular member with no date of birth in red, the date of birth cell named', str_contains(implode(' ', $l70['E70-003']['errors'] ?? []), 'Enter the date of birth. It may be left blank only for')
    && in_array('birth_date', $l70['E70-003']['cells'] ?? [], true));
$admin->get($ci . '&a=lines&id=' . $c70 . '&kind=bill');
Checks::true('Bill balances: the two balances of the accounts to record good', ($admin->json['total'] ?? 0) === 2 && !array_filter((array)($admin->json['lines'] ?? []), fn($l) => $l['errors']), substr($admin->body, 0, 300));
$ciPost($admin, ['a' => 'edit', 'id' => (string)$c70, 'line' => (string)($l70['E70-003']['id'] ?? 0), 'field' => 'birth_date', 'value' => '1990-02-14']);
Checks::eq('...the date of birth entered in the review: no line in red', 0, (int)($admin->json['summary']['bad'] ?? -1));
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'save', 'id' => (string)$c70]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
Checks::true('Save: the three members saved', ($admin->json['done'] ?? false) === true && ($admin->json['saved'] ?? 0) === 3, substr($admin->body, 0, 300));
$w70 = DB::all('SELECT w.*, m.member_no FROM water_accounts w JOIN members m ON m.party_id = w.party_id WHERE w.account_number IN (:a, :b) ORDER BY w.account_number', ['a' => $no70 . 'A', 'b' => $no70 . 'B']);
$accts = array_merge($accts, array_map(fn($w) => (int)$w['pkey'], $w70));
Checks::true('...water accounts ' . $no70 . 'A and ' . $no70 . 'B recorded with the numbers of the file, the members\' (the same party), active, no rate code yet',
    count($w70) === 2 && $w70[0]['member_no'] === 'E70-001' && $w70[1]['member_no'] === 'E70-002' && $w70[0]['rc_id'] === null && $w70[1]['rc_id'] === null && $w70[0]['status'] === 'A'
    && (int)$q("SELECT water_account_id FROM members WHERE member_no = 'E70-001'") === (int)$w70[0]['pkey'], json_encode($w70));
Checks::eq('...their bill balances posted to them', [640.0, 180.0], array_map(fn($w) => $money($q("SELECT SUM(total_amount) FROM one_time_bills WHERE member_id = :m AND status = 'unpaid'", ['m' => $w['pkey']])), $w70));
Checks::eq('...no date of birth for the joint and institutional members, the regular member\'s as entered', [null, null, '1990-02-14'],
    DB::column("SELECT birth_date FROM members WHERE member_no IN ('E70-001', 'E70-002', 'E70-003') ORDER BY member_no"));
Checks::eq('...the savings account, time deposit and loan made with the numbers of the file', [1, 1, 1], [(int)$q("SELECT COUNT(*) FROM sav_accounts WHERE account_no = 'E70-SA-1'"),
    (int)$q("SELECT COUNT(*) FROM td_placements WHERE certificate_no = 'E70-TD-1'"), (int)$q("SELECT COUNT(*) FROM loan_accounts WHERE loan_no = 'E70-LN-1'")]);
$admin->get('water/views/member_list.php?search=' . rawurlencode($no70 . 'A'));
Checks::true('Water Service Accounts lists the account recorded, with No Rate Code', $admin->status === 200 && str_contains($admin->body, $no70 . 'A') && str_contains($admin->body, 'No Rate Code') && !$bad64($admin->body));
$admin->get('index.php?p=coop.members&a=import');
Checks::true('Import Members: the date of birth may be left blank for a joint or institutional member type', $admin->status === 200 && !$bad64($admin->body)
    && str_contains($admin->body, 'The date of birth may be left blank for a joint or institutional member type (') && str_contains($admin->body, 'of any member type'));
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v71 (workbook v32)
Checks::section('v71 Importation: an overpayment of interest and penalties accepted; a savings account opened for any member type with its balance; a blank time deposit rate filled in from the product');
$admin->get($ci);
Checks::true('the format: savings and time deposits of any product for any member type, the loans\' overpayment of interest and penalties, a blank td_rate filled in', $admin->status === 200 && !$bad64($admin->body)
    && str_contains($admin->body, 'is opened with its balance even when the product is not open to the member\'s type on Savings &amp; Deposit Products')
    && str_contains($admin->body, '<strong>Loans:</strong> the interest and penalties paid may be more than the schedule and the penalties worked out')
    && str_contains($admin->body, 'a blank <code>td_rate</code> the interest rate set up on the product for the principal and term, each filled in.'));
// a preferred share capital open to another member type, and a time deposit product whose rate was set up today (after the deposits were placed)
$t71 = (int)$q("SELECT id FROM member_types WHERE code <> 'REG' AND is_active = 1 ORDER BY id LIMIT 1");
$p71 = (int)($q("SELECT id FROM sav_products WHERE code = 'E71P'") ?: DB::insert('sav_products', ['code' => 'E71P', 'name' => 'E2E Preferred Share Capital', 'product_type' => 'share_capital',
    'is_active' => 1, 'calendar_days' => 365, 'share_class' => 'preferred', 'par_value' => '100', 'eligible_types' => (string)$t71]));
$td71 = (int)($q("SELECT id FROM sav_products WHERE code = 'E71T'") ?: DB::insert('sav_products', ['code' => 'E71T', 'name' => 'E2E Time Deposit 365 Days', 'product_type' => 'time_deposit',
    'is_active' => 1, 'calendar_days' => 365, 'maturity_value' => 365, 'maturity_unit' => 'days', 'opening_amount' => '150000', 'eligible_types' => (string)$t71]));
if (!$q('SELECT id FROM sav_product_rates WHERE product_id = :p', ['p' => $td71])) {
    DB::insert('sav_product_rates', ['product_id' => $td71, 'amount_from' => '0', 'amount_to' => '999999999999.99', 'term_from' => 0, 'term_to' => 0, 'effective_date' => $today,
        'rate' => '5.2500', 'posting_method' => 'maturity']);
}
Savings::resetProducts();
$dep71 = date('Y-m-d', strtotime($today . ' -150 days'));
$mat71 = date('Y-m-d', strtotime($dep71 . ' +365 days'));
$rel71 = Coop::addMonths($today, -4);
$lp71 = (string)$q("SELECT code FROM loan_products WHERE is_active = 1 AND interest_method = 'diminishing' ORDER BY sort_order, id LIMIT 1") ?: $lp70;
$ciCsv71 = "Member No,Last Name,First Name,Middle Name,Birth Date,Member Type,Membership Date,Barangay,City,Province,Savings Code,Savings Balance,"
    . "td_principal,td_date_deposited,td_term,td_rate,td_maturity_date,td_product,Loan Name,Principal,Term,Mode,Amortization Type,Interest Rate,Release Date,Principal Paid,Interest Paid,Penalties Paid\n"
    . "E71-001,Alviola,Artemia,-,1975-02-02,REG,2016-01-01,Poblacion,Argao,Cebu,03,7705.56,100000,$dep71,,,$mat71,E71T,$lp71,6000,12 months,Monthly,\"Diminishing, equal amortization\",18,$rel71,1000,1301.05,0\n"
    . ",,,,,,,,,,E71P,550,,,,,,,,,,,,,,,,\n";
$ciPost($admin, ['a' => 'create', 'file_name' => 'transition_e2e71.csv', 'bytes' => (string)strlen($ciCsv71)]);
$c71 = (int)($admin->json['id'] ?? 0);
$ciPost($admin, ['a' => 'chunk', 'id' => (string)$c71, 'index' => '0'], $ciCsv71);
$ciPost($admin, ['a' => 'parse', 'id' => (string)$c71]);
$admin->post($ci . '&id=' . $c71, ['_csrf' => $admin->csrf(), 'action' => 'options', 'id' => (string)$c71, 'cut_off_date' => $today, 'savings_txn_code' => 'INI', 'balancing_account' => '3900',
    'class_id' => (string)$classId, 'installments' => '1', 'payment_mode' => 'Monthly', 'water_rate_code' => '', 'water_pipe_size' => '']);
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'check', 'id' => (string)$c71]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
$admin->get($ci . '&id=' . $c71);
Checks::true('the review: the legend of the cells filled in', $admin->status === 200 && str_contains($admin->body, 'data-ci-filllegend') && str_contains($admin->body, 'A cell in blue is blank in the file: the import fills it in'));
$lines71 = function (string $kind) use ($admin, $ci, $c71) {
    $admin->get($ci . '&a=lines&id=' . $c71 . '&kind=' . $kind);
    return array_values((array)($admin->json['lines'] ?? []));
};
$sv71 = $lines71('savings');
$pref71 = array_values(array_filter($sv71, fn($l) => ($l['values']['savings_code'] ?? '') === 'E71P'))[0] ?? [];
Checks::true('Savings (picture 2): the preferred share capital not open to the member type good, "the account is opened all the same"', ($pref71['errors'] ?? ['x']) === []
    && str_contains(implode(' ', $pref71['notes'] ?? []), 'E2E Preferred Share Capital is not open to the member type of E71-001') && str_contains((string)($pref71['info'] ?? ''), 'a new account, Active'), json_encode($pref71));
$td71l = $lines71('td')[0] ?? [];
Checks::true('Time deposits (picture 3): no rate given, good; the rate of the product 5.25 and the term 365 filled in (the file\'s cells blank)', ($td71l['errors'] ?? ['x']) === []
    && ($td71l['filled']['td_rate'] ?? '') === '5.25' && ($td71l['filled']['td_term'] ?? '') === '365 days' && ($td71l['values']['td_rate'] ?? '') === ''
    && str_contains(implode(' ', $td71l['notes'] ?? []), 'No rate given: the interest rate set up on E2E Time Deposit 365 Days (Savings & Deposit Products), 5.25 % a year, in effect from') && str_contains((string)($td71l['info'] ?? ''), '365 days at 5.25 %'), json_encode($td71l));
Checks::true('...under the product\'s minimum placement and not open to the member type: taken, said', str_contains(implode(' ', $td71l['notes'] ?? []), 'The principal is under the minimum placement of E2E Time Deposit 365 Days')
    && str_contains(implode(' ', $td71l['notes'] ?? []), 'is not open to the member type of E71-001'));
$ln71 = $lines71('loan')[0] ?? [];
Checks::true('Loans (picture 1): the interest paid (1,301.05) above the schedule accepted, "Overpayment of interest accepted"', ($ln71['errors'] ?? ['x']) === []
    && str_contains(implode(' ', $ln71['notes'] ?? []), 'Overpayment of interest accepted: the interest paid (1,301.05)') && str_contains((string)($ln71['info'] ?? ''), 'interest 0.00'), json_encode($ln71));
Checks::eq('no line in red', 0, (int)($admin->json['summary']['bad'] ?? ConsolidatedImport::summary(ConsolidatedImport::batch($c71))['bad']));
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'save', 'id' => (string)$c71]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
Checks::true('Save: the member saved', ($admin->json['done'] ?? false) === true && ($admin->json['saved'] ?? 0) === 1, substr($admin->body, 0, 300));
$m71 = (int)$q("SELECT id FROM members WHERE member_no = 'E71-001'");
Checks::eq('...the preferred share capital opened Active with its 550.00', ['active', 550.0], [(string)$q('SELECT status FROM sav_accounts WHERE member_id = :m AND product_id = :p', ['m' => $m71, 'p' => $p71]),
    $money($q('SELECT balance FROM sav_accounts WHERE member_id = :m AND product_id = :p', ['m' => $m71, 'p' => $p71]))]);
Checks::eq('...the time deposit placed at the product\'s rate, 365 days', [100000.0, 5.25, 365], array_map(fn($v) => is_numeric($v) && str_contains((string)$v, '.') ? (float)$v : (int)$v,
    array_values((array)DB::row('SELECT p.principal, p.rate, p.term_days FROM td_placements p JOIN sav_accounts a ON a.id = p.account_id WHERE a.member_id = :m', ['m' => $m71]))));
Checks::eq('...the loan: 5,000.00 of principal left, no interest', [5000.0, 0.0], array_map(fn($v) => $money($v), array_values((array)DB::row('SELECT principal_balance, interest_balance FROM loan_accounts WHERE member_id = :m', ['m' => $m71]))));
$admin->get('index.php?p=sav.td&a=import');
Checks::true('Import Time Deposit: a blank rate filled in with the rate set up on the product; any member type and principal taken', $admin->status === 200 && !$bad64($admin->body)
    && str_contains($admin->body, 'A blank rate is filled in with the interest rate set up on the time deposit product') && str_contains($admin->body, 'the principal is outside its minimum or maximum placement'));
$admin->get('index.php?p=sav.accounts&a=import');
Checks::true('Import Savings: opened also when the product is not open to the member\'s type', $admin->status === 200 && !$bad64($admin->body)
    && (str_contains($admin->body, 'also when the product is not open to the member&#039;s type') || str_contains($admin->body, 'also when the product is not open to the member\'s type')));
$admin->get('index.php?p=loan.accounts&a=import');
Checks::true('Import Loans: an overpayment of interest or penalties accepted, of the principal not', $admin->status === 200 && !$bad64($admin->body)
    && str_contains($admin->body, 'More interest or penalties paid than that is accepted (an overpayment, kept as paid); only the principal paid may not be more than the principal loan.'));
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v72 (the importer changes)
Checks::section('v72 Consolidated Import: blank or zero bill balances left out; the billing type from the bill code (the water bill\'s code a water bill of Post Billing, saved and collectible); codes in any capitals and spacing; a blank time deposit term the product\'s; a line dated after the cut-off refused');
$admin->get($ci);
Checks::true('the format: blank or zero bill balances make no line, the billing type from the charge category, the product\'s term', $admin->status === 200 && !$bad64($admin->body)
    && str_contains($admin->body, '<strong>Bill balances:</strong> a blank or zero balance makes no line.') && str_contains($admin->body, 'the water bill\'s code is a <em>Water Bill</em>')
    && str_contains($admin->body, 'A blank <code>td_term</code> takes the term of the time deposit product') && str_contains($admin->body, 'A cut-off date of the file later than the page'));
$wcode72 = (string)$q('SELECT code FROM bill_codes WHERE code_id = :c', ['c' => water_billing_reserved_bill_code_id(DB::pdo())]);
// a charge code no active recurring plan bills: One-Time
$one72 = (string)$q("SELECT code FROM bill_codes WHERE code_id <> :r AND type <> 'Inventory' AND ar_account IS NOT NULL AND income_account IS NOT NULL
                      AND code_id NOT IN (SELECT bill_code_id FROM recurring_plans WHERE status = 'active') ORDER BY code_id LIMIT 1", ['r' => water_billing_reserved_bill_code_id(DB::pdo())]);
$cut72 = date('Y-m-d', strtotime($today . ' -3 days'));
$late72 = date('Y-m-d', strtotime($today . ' -1 day'));
$ciCsv72 = "Member No,Last Name,First Name,Middle Name,Birth Date,Member Type,Membership Date,Barangay,City,Province,water_account_no,Savings Code,Savings Balance,One-Time Balance,One-Time Code,"
    . "bill_charge_code,bill_balance,bill_date,td_principal,td_date_deposited,td_maturity_date,td_product\n"
    // the water bill's code in small letters with spaces doubled; a one-time balance of 0; a time deposit of 06/01/2023 to 06/01/2024 (366 days) with no term
    . "E72-001,Ebdane,Lorna,-,1979-03-03,REG,2015-01-01,Poblacion,Argao,Cebu,E72-W001,03,300,0,$one72,\" " . str_replace(' ', '  ', strtolower($wcode72)) . " \",512.40,,100000,2023-06-01,2024-06-01,E71T\n"
    . ",,,,,,,,,,,,,,," . strtolower($one72) . ",250,,,,,\n"
    . ",,,,,,,,,,,,,,,,0.00,,,,,\n"
    . ",,,,,,,,,,,,,,,$one72,80,$late72,,,,\n";
$ciPost($admin, ['a' => 'create', 'file_name' => 'transition_e2e72.csv', 'bytes' => (string)strlen($ciCsv72)]);
$c72 = (int)($admin->json['id'] ?? 0);
$ciPost($admin, ['a' => 'chunk', 'id' => (string)$c72, 'index' => '0'], $ciCsv72);
$ciPost($admin, ['a' => 'parse', 'id' => (string)$c72]);
$admin->post($ci . '&id=' . $c72, ['_csrf' => $admin->csrf(), 'action' => 'options', 'id' => (string)$c72, 'cut_off_date' => $cut72, 'savings_txn_code' => 'INI', 'balancing_account' => '3900',
    'class_id' => (string)$classId, 'installments' => '1', 'payment_mode' => 'Monthly', 'water_rate_code' => '', 'water_pipe_size' => '']);
$check72 = function () use ($ciPost, $admin, $c72) {
    for ($i = 0; $i < 50; $i++) {
        $ciPost($admin, ['a' => 'check', 'id' => (string)$c72]);
        if (!empty($admin->json['done']) || $admin->status !== 200) {
            break;
        }
    }
};
$check72();
$lines72 = function (string $kind) use ($admin, $ci, $c72) {
    $admin->get($ci . '&a=lines&id=' . $c72 . '&kind=' . $kind);
    return array_values((array)($admin->json['lines'] ?? []));
};
$b72 = $lines72('bill');
Checks::eq('a line for each bill balance that is not blank or zero (the one-time balance of 0 and the 0.00 left out)', 3, count($b72));
Checks::eq('...the review counts the 2 left out', 2, (int)ConsolidatedImport::summary(ConsolidatedImport::batch($c72))['skipped_bills']);
$w72 = $b72[0] ?? [];
Checks::true('the water bill\'s code (in other capitals and spacing): good, its billing type Water Bill filled in, in the billing period of the former system', ($w72['errors'] ?? ['x']) === []
    && ($w72['filled']['bill_type'] ?? '') === 'Water Bill' && ($w72['values']['bill_type'] ?? '') === ''
    && str_contains(implode(' ', $w72['notes'] ?? []), 'Billing type Water Bill, worked out from the charge category ' . $wcode72)
    && str_contains(implode(' ', $w72['notes'] ?? []), 'in the billing period FORMER-' . str_replace('-', '', $cut72)), json_encode($w72));
Checks::true('a code no recurring plan bills, in small letters: One-Time, filled in', ($b72[1]['errors'] ?? ['x']) === [] && ($b72[1]['filled']['bill_type'] ?? '') === 'One-Time', json_encode($b72[1] ?? []));
Checks::eq('a bill dated after the cut-off date: in red', ['The bill date ' . fdate($late72) . ' is after the cut-off date (' . fdate($cut72) . '): a balance of the former system is of a bill made by then.'], $b72[2]['errors'] ?? []);
$td72 = $lines72('td')[0] ?? [];
Checks::true('the time deposit with no term: the product\'s term (365 days, not the 366 days between the dates) and its rate, filled in', ($td72['errors'] ?? ['x']) === []
    && ($td72['filled']['td_term'] ?? '') === '365 days' && ($td72['filled']['td_rate'] ?? '') === '5.25', json_encode($td72));
$admin->get($ci . '&id=' . $c72);
Checks::true('the review: the legend names the billing type worked out', $admin->status === 200
    && (str_contains($admin->body, 'a bill&#039;s billing type worked out from its charge category') || str_contains($admin->body, "a bill's billing type worked out from its charge category")));
$ciPost($admin, ['a' => 'remove', 'id' => (string)$c72, 'line' => (string)($b72[2]['id'] ?? 0)]);
$check72();
Checks::eq('the late bill removed: no line in red', 0, (int)ConsolidatedImport::summary(ConsolidatedImport::batch($c72))['bad']);
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'save', 'id' => (string)$c72]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
Checks::true('Save: the member saved', ($admin->json['done'] ?? false) === true && ($admin->json['saved'] ?? 0) === 1, substr($admin->body, 0, 300));
$a72 = (int)$q("SELECT pkey FROM water_accounts WHERE account_number = 'E72-W001'");
$accts[] = $a72;
$wb72 = DB::row("SELECT br.*, bp.bp_code, bp.status AS pstatus FROM bill_readings br JOIN bill_periods bp ON bp.period_id = br.period_id WHERE br.member_id = :a", ['a' => $a72]);
Checks::eq('...the water bill of the former system: posted, unpaid, 512.40, in the closed period FORMER-' . str_replace('-', '', $cut72),
    [1, 0, 512.4, 'FORMER-' . str_replace('-', '', $cut72), 'closed'], [(int)($wb72['is_billed'] ?? 0), (int)($wb72['is_paid'] ?? 1), $money($wb72['amount_due'] ?? 0), $wb72['bp_code'] ?? '', $wb72['pstatus'] ?? '']);
Checks::true('...its invoice posted (collectible at the cashier)', (int)WaterPosting::billArAccount('water', (int)($wb72['reading_id'] ?? 0)) > 0);
$admin->get('water/process/getAllReceivables.php?member_id=' . $a72);
$rcv72 = array_values(array_filter((array)($admin->json ?? []), fn($r) => ($r['db_type'] ?? '') === 'water'));
Checks::eq('Collections (Cashier): the account\'s receivables list it as a water bill of the former system', ['Water Bill of the former system (FORMER-' . str_replace('-', '', $cut72) . ')', 512.4],
    [$rcv72[0]['description'] ?? '', (float)($rcv72[0]['balance'] ?? 0)]);
$admin->get($ba . '&status=all&type=water&q=E72-W001');
Checks::true('the Bill Accounts Center: "Water bill of the former system", its period', $admin->status === 200 && !$bad64($admin->body) && str_contains($admin->body, 'Water bill of the former system')
    && str_contains($admin->body, 'FORMER-' . str_replace('-', '', $cut72)));
$admin->get('index.php?p=sav.td&a=import');
Checks::true('Import Time Deposit: a blank term is the product\'s term', $admin->status === 200 && !$bad64($admin->body)
    && (str_contains($admin->body, 'blank, the term of the time deposit product (Savings &amp; Deposit Products)') || str_contains($admin->body, 'blank, the term of the time deposit product (Savings & Deposit Products)')));
$admin->get('water/views/bill_balance_upload.php');
Checks::true('Upload Bill Balances: its uploads show the water bills (a Water Bill column)', $admin->status === 200 && !$bad64($admin->body) && str_contains($admin->body, '<th class="num">Water Bill</th>'));
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v73 (file 10 as it is)
Checks::section('v73 Consolidated Import: the file as the former system has it ("Associate", an institution with no first name, the Class column, a member with several water accounts, two water bills of one day)');
$cut73 = date('Y-m-d', strtotime($today . ' -3 days'));
$bd73 = date('Y-m-d', strtotime($today . ' -10 days'));
$due73 = date('Y-m-d', strtotime($today . ' -3 days'));
$ciCsv73 = "member_no,last_name,first_name,middle_name,birth_date,member_type,membership_date,barangay,city,province,Class,water_account_no,water_zone,savings_code,savings_balance,bill_type,bill_charge_code,bill_balance,bill_date,bill_due_date,cut_off_date\n"
    . "E73-001,Abadiano,Justino,-,2000-01-01,Associate,2026-01-01,Langtad,Argao,Cebu,MAIN73,,,03,3400.00,,,,,,$cut73\n"
    . ",,,,,,,,,,MAIN73,E73-W011,7,,,Post Billing,$wcode72,441.70,$bd73,$due73,\n"
    . ",,,,,,,,,,MAIN73,E73-W012,7,,,Post Billing,$wcode72,145.50,$bd73,$due73,\n"
    . ",,,,,,,,,,MAIN73,E73-W012,,,,Post Billing,$wcode72,120.00,$bd73,$due73,\n"
    . ",E73 AQUA SOFT REFILLING,,-,,Associate - Institutional,2026-01-01,Poblacion,Argao,Cebu,CREDIT73,,,03,500.00,,,,,,$cut73\n";
$ciPost($admin, ['a' => 'create', 'file_name' => 'transition_e2e73.csv', 'bytes' => (string)strlen($ciCsv73)]);
$c73 = (int)($admin->json['id'] ?? 0);
$ciPost($admin, ['a' => 'chunk', 'id' => (string)$c73, 'index' => '0'], $ciCsv73);
$ciPost($admin, ['a' => 'parse', 'id' => (string)$c73]);
$admin->post($ci . '&id=' . $c73, ['_csrf' => $admin->csrf(), 'action' => 'options', 'id' => (string)$c73, 'cut_off_date' => $cut73, 'savings_txn_code' => 'INI', 'balancing_account' => '3900',
    'class_id' => '', 'installments' => '1', 'payment_mode' => 'Monthly', 'water_rate_code' => '', 'water_pipe_size' => '']);
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'check', 'id' => (string)$c73]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
$sum73 = ConsolidatedImport::summary(ConsolidatedImport::batch($c73));
Checks::eq('every line good with no class chosen on the page (the Class column gives them)', [0, [], true], [$sum73['bad'], $sum73['general'], $sum73['ready']]);
Checks::eq('the classes to add said once above Save', ['Classes MAIN73 and CREDIT73 (the Class column of the file) are not on Class List: they are added to it when the file is saved, and the journal entries of the lines carry them.'], $sum73['notices']);
$admin->get($ci . '&a=lines&id=' . $c73 . '&kind=member');
$m73 = array_values((array)($admin->json['lines'] ?? []));
Checks::true('"Associate" taken as Associate - Individual for the person; the institution with no first name good', ($m73[0]['errors'] ?? ['x']) === [] && ($m73[1]['errors'] ?? ['x']) === []
    && str_contains(implode(' ', $m73[0]['notes'] ?? []), 'Member type "Associate" is taken as Associate - Individual')
    && str_contains(strip_tags((string)($m73[0]['info'] ?? '')), 'water account E73-W011 to record, water account E73-W012 to record'), json_encode($m73[0] ?? []));
$admin->get($ci . '&a=lines&id=' . $c73 . '&kind=bill');
$bl73 = array_values((array)($admin->json['lines'] ?? []));
Checks::eq('each bill on its row\'s water account', ['E73-W011', 'E73-W012', 'E73-W012'], array_map(fn($l) => $l['values']['bill_account_no'] ?? '', $bl73));
Checks::true('the second bill of one account and day: another bill, in its own period FORMER-<date>-2', ($bl73[2]['errors'] ?? ['x']) === []
    && str_contains(implode(' ', $bl73[2]['notes'] ?? []), 'in the billing period FORMER-' . str_replace('-', '', $bd73) . '-2.'), json_encode($bl73[2] ?? []));
$admin->get($ci . '&id=' . $c73);
Checks::true('the review page shows (no PHP error)', $admin->status === 200 && !$bad64($admin->body));
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'save', 'id' => (string)$c73]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
Checks::true('Save: the two members saved', ($admin->json['done'] ?? false) === true && ($admin->json['saved'] ?? 0) === 2, substr($admin->body, 0, 300));
Checks::eq('...the classes added to Class List', 2, (int)$q("SELECT COUNT(*) FROM classes WHERE name IN ('MAIN73', 'CREDIT73')"));
$mem73 = DB::row("SELECT m.*, t.name AS tname FROM members m JOIN member_types t ON t.id = m.member_type_id WHERE m.member_no = 'E73-001'");
$inst73 = DB::row("SELECT m.*, t.name AS tname FROM members m JOIN member_types t ON t.id = m.member_type_id WHERE m.full_name = 'E73 AQUA SOFT REFILLING'");
Checks::eq('...the person an Associate - Individual, the institution an institutional member', ['Associate - Individual', 'Associate - Institutional', 'institutional'],
    [$mem73['tname'] ?? '', $inst73['tname'] ?? '', $inst73['member_kind'] ?? '']);
$w73 = DB::all('SELECT w.account_number, COUNT(b.reading_id) AS n, COALESCE(SUM(b.amount_due), 0) AS amt FROM water_accounts w LEFT JOIN bill_readings b ON b.member_id = w.pkey
                 WHERE w.party_id = :p GROUP BY w.account_number ORDER BY w.account_number', ['p' => $mem73['party_id'] ?? 0]);
Checks::eq('...the member\'s two water accounts, each with its bills', [['E73-W011', 1, 441.7], ['E73-W012', 2, 265.5]], array_map(fn($r) => [$r['account_number'], (int)$r['n'], $money($r['amt'])], $w73));
$cls73 = DB::column("SELECT DISTINCT c.name FROM journal_lines j JOIN classes c ON c.id = j.class_id WHERE j.txn_id IN (SELECT t.txn_id FROM sav_txns t JOIN sav_accounts a ON a.id = t.account_id WHERE a.member_id IN (:a, :b)) ORDER BY c.name",
    ['a' => $mem73['id'] ?? 0, 'b' => $inst73['id'] ?? 0]);
Checks::eq('...the savings balances posted under their rows\' classes', ['CREDIT73', 'MAIN73'], $cls73);
foreach (DB::column('SELECT pkey FROM water_accounts WHERE party_id = :p', ['p' => $mem73['party_id'] ?? 0]) as $pk) {
    $accts[] = (int)$pk;
}
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v74 (workbook v33; the water bills per bill date)
Checks::section('v74 Member Center: Per account and the Water Bill column; the water bills one row per bill date; Consolidated Import: Show only with problem; Batch Member Edit');
$m74 = DB::row("SELECT * FROM members WHERE member_no = 'E73-001'");
$admin->get('index.php?p=coop.members&acct=water_bill&q=E73-001');
Checks::true('Member Center, Per account Water Bill: the member with water-service accounts; the Water Bill column with the open balance of its bills (707.20), opening its bills',
    $admin->status === 200 && str_contains($admin->body, '>Water Bill</th>') && str_contains($admin->body, 'E73-001') && str_contains($admin->body, '>707.20</a>')
    && str_contains($admin->body, 'drill=water') && str_contains($admin->body, 'name="acct"') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
$admin->get('index.php?p=coop.members&acct=loans&q=E73-001');
Checks::true('...Per account Loans: not that member (no loan)', $admin->status === 200 && str_contains($admin->body, 'No member matches.') && !$bad64($admin->body));
$admin->get('index.php?p=coop.members');
Checks::true('...and a button to Batch Member Edit', str_contains($admin->body, 'p=coop.member_batch') && str_contains($admin->body, 'Batch Member Edit'));
$admin->get('index.php?p=coop.member&id=' . (int)$m74['id'] . '&drill=water', $fetch64);
preg_match_all('/data-bal-drill="(bw\d+)"/', $admin->body, $k74);
Checks::eq('Member Information > Water bills: one row per bill, never added up per account (three bills of two accounts, two of them on one date)', 3, count($k74[1]));
Checks::eq('...each with its bill date', 3, substr_count($admin->body, '>' . fdate($bd73) . '</td>'));
$admin->get('index.php?p=coop.member&id=' . (int)$m74['id'] . '&drill=water&key=' . ($k74[1][2] ?? 'bw0'), $fetch64);
Checks::true('...a row opens that bill alone: 120.00', $admin->status === 200 && str_contains($admin->body, 'data-bal-level="2"') && str_contains($admin->body, '120.00') && !str_contains($admin->body, '441.70'), substr(strip_tags($admin->body), 0, 300));

// Consolidated Import: Show only with problem
$ciCsv74 = "member_no,last_name,first_name,middle_name,birth_date,member_type,membership_date,barangay,city,province,cut_off_date\n"
    . "E74-001,Zamora,Zeny,A,1990-01-01,E74 NO TYPE,2026-01-01,Langtad,Argao,Cebu,$cut73\n"
    . "E74-002,Yap,Yolanda,B,1990-02-02,E74 NO TYPE,2026-01-01,Langtad,Argao,Cebu,$cut73\n"
    . "E74-003,Xavier,Xena,C,1990-03-03,REG,2026-01-01,Langtad,Argao,Cebu,$cut73\n";
$ciPost($admin, ['a' => 'create', 'file_name' => 'problems_e2e74.csv', 'bytes' => (string)strlen($ciCsv74)]);
$c74 = (int)($admin->json['id'] ?? 0);
$ciPost($admin, ['a' => 'chunk', 'id' => (string)$c74, 'index' => '0'], $ciCsv74);
$ciPost($admin, ['a' => 'parse', 'id' => (string)$c74]);
$admin->post($ci . '&id=' . $c74, ['_csrf' => $admin->csrf(), 'action' => 'options', 'id' => (string)$c74, 'cut_off_date' => $cut73, 'savings_txn_code' => 'INI', 'balancing_account' => '3900',
    'class_id' => '', 'installments' => '1', 'payment_mode' => 'Monthly', 'water_rate_code' => '', 'water_pipe_size' => '']);
for ($i = 0; $i < 50; $i++) {
    $ciPost($admin, ['a' => 'check', 'id' => (string)$c74]);
    if (!empty($admin->json['done']) || $admin->status !== 200) {
        break;
    }
}
$admin->get($ci . '&a=problems&id=' . $c74 . '&kind=member');
$p74 = (array)($admin->json['problems'] ?? []);
Checks::true('Show only with problem: the problems of the members, each once with its lines (the member type of two lines one problem), the lines in red counted once',
    count($p74) === 1 && ($p74[0]['lines'] ?? 0) === 2 && ($admin->json['lines'] ?? 0) === 2 && !str_contains((string)($p74[0]['text'] ?? ''), 'Zamora'), substr($admin->body, 0, 400));
$admin->get($ci . '&a=lines&id=' . $c74 . '&kind=member&status=pending&bad=1&problem=' . urlencode((string)($p74[0]['key'] ?? '')));
Checks::eq('...a problem chosen: its two lines alone', ['Zamora', 'Yap'], array_map(fn($l) => $l['values']['last_name'] ?? '', (array)($admin->json['lines'] ?? [])));
$admin->get($ci . '&id=' . $c74);
Checks::true('...the switch Show only with problem on the review, beside the tabs', $admin->status === 200 && str_contains($admin->body, 'id="ciOnlyBad"') && str_contains($admin->body, 'Show only with problem')
    && str_contains($admin->body, 'data-ci-problems') && !$bad64($admin->body));
$admin->post($ci . '&id=' . $c74, ['_csrf' => $admin->csrf(), 'action' => 'cancel', 'id' => (string)$c74]);

// Batch Member Edit
$mb = 'index.php?p=coop.member_batch';
$admin->get($mb . '&q=E73-001&fs=1&f[]=gender&f[]=civil_status&f[]=occupation&f[]=water_zone');
Checks::true('Batch Member Edit opens: the member found, the details chosen as columns', $admin->status === 200 && str_contains($admin->body, '<strong>1</strong> member found') && str_contains($admin->body, 'data-k="gender"')
    && str_contains($admin->body, 'data-k="water_zone"') && str_contains($admin->body, 'js/member_batch.js') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
$admin->get($mb);
Checks::true('...again with no choice: the details chosen before (kept for the session)', str_contains($admin->body, 'data-k="occupation"'));
$admin->post($mb, ['_csrf' => $admin->csrf(), 'a' => 'save', 'changes' => json_encode([(int)$m74['id'] => ['gender' => 'Female', 'occupation' => 'E74 Vendor']])]);
Checks::true('Save: the member saved', ($admin->json['saved'] ?? 0) === 1 && ($admin->json['rows'][(int)$m74['id']]['gender'] ?? '') === 'F', substr($admin->body, 0, 300));
Checks::eq('...as kept', ['F', 'E74 Vendor'], array_values(DB::row('SELECT gender, occupation FROM members WHERE id = :id', ['id' => $m74['id']])));
$admin->post($mb, ['_csrf' => $admin->csrf(), 'a' => 'save', 'changes' => json_encode([(int)$m74['id'] => ['occupation' => 'E74 Other', 'civil_status' => 'Engaged']])]);
Checks::true('...a wrong value: said on its cell, nothing saved', ($admin->json['errors'][(int)$m74['id']]['civil_status'] ?? '') === '"Engaged" is not one of the choices of civil status.'
    && DB::value('SELECT occupation FROM members WHERE id = :id', ['id' => $m74['id']]) === 'E74 Vendor', substr($admin->body, 0, 300));
$admin->post($mb, ['_csrf' => $admin->csrf(), 'a' => 'apply_all', 'filters' => json_encode(['q' => 'E73-001']), 'field' => 'civil_status', 'value' => 'married', 'after' => '0']);
Checks::true('Set for all, every member found: done in steps, the member changed', ($admin->json['done'] ?? false) === true && ($admin->json['saved'] ?? 0) === 1
    && DB::value('SELECT civil_status FROM members WHERE id = :id', ['id' => $m74['id']]) === 'married', substr($admin->body, 0, 300));
$admin->post($mb, ['_csrf' => $admin->csrf(), 'a' => 'apply_all', 'filters' => json_encode(['q' => 'E73-001']), 'field' => 'last_name', 'value' => 'X', 'after' => '0']);
Checks::true('...a member\'s own detail (a name): refused', $admin->status === 422 && str_contains((string)($admin->json['error'] ?? ''), 'each member\'s own'), substr($admin->body, 0, 200));
$cas->post($mb, ['_csrf' => $cas->csrf(), 'a' => 'save', 'changes' => json_encode([(int)$m74['id'] => ['occupation' => 'E74 Cashier']])]);
Checks::true('a user without Batch Member Edit cannot save there', $cas->status !== 200 && DB::value('SELECT occupation FROM members WHERE id = :id', ['id' => $m74['id']]) === 'E74 Vendor', (string)$cas->status);
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());

// ======================================================================================== v75 (workbook v34)
Checks::section('v75 Collections (Cashier): the Water Account No. being paid, over the receivables and with each name found');
// the member of v73 has two water-service accounts of one name: E73-W011 and E73-W012
$want75 = [];
foreach (DB::all('SELECT pkey, account_number FROM water_accounts WHERE party_id = :p', ['p' => $mem73['party_id'] ?? 0]) as $r) {
    $want75[(int)$r['pkey']] = (string)$r['account_number'];
}
ksort($want75);
$admin->get('water/process/searchAllReceivables.php?q=' . rawurlencode('Abadiano Justino'));
$got75 = [];
foreach ((array)$admin->json as $r) {
    if (isset($want75[(int)($r['pkey'] ?? 0)])) {
        $got75[(int)$r['pkey']] = (string)($r['account_number'] ?? '(none)');
    }
}
ksort($got75);
Checks::eq('the search by name: the member\'s two water-service accounts of one name, each with its Water Account No.', array_values($want75), array_values($got75));
Checks::eq('...those two', ['E73-W011', 'E73-W012'], array_values($want75));
$pk75 = (int)array_search('E73-W012', $want75, true);
$admin->get('water/process/searchAllReceivables.php?q=' . rawurlencode('E73-W012'));
Checks::eq('the search by the Water Account No.: that account alone', [[$pk75, 'E73-W012']], array_map(fn($r) => [(int)($r['pkey'] ?? 0), (string)($r['account_number'] ?? '')], (array)$admin->json));
$cas->get('water/process/searchAllReceivables.php?q=' . rawurlencode('E73-W011'));
Checks::eq('...for the cashier too (an account with open items)', ['E73-W011'], array_map(fn($r) => (string)($r['account_number'] ?? ''), (array)$cas->json));
$cas->get('water/views/water_bills_collection.php?member_id=' . $pk75);
Checks::true('the page opened on an account (as from the Bill Accounts Center): Receivables for, then Water Account No. E73-W012; the search by water account no.',
    $cas->status === 200 && str_contains($cas->body, 'id="dispAcctNo"') && str_contains($cas->body, 'Water Account No.:') && str_contains($cas->body, '"account_number":"E73-W012"')
    && str_contains($cas->body, 'placeholder="Search member name, water account no. or account ID..."') && !$bad64($cas->body), substr(strip_tags($cas->body), 0, 300));
$admin->get('water/common/collection-billing.js');
Checks::true('...the billing window over it names the Water Account No. too', $admin->status === 200 && str_contains($admin->body, "'Water Account No. ' + m.account_number"));
$admin->get('water/views/help_center.php');
Checks::true('the Help Center explains it (Collect a full or partial customer payment)', $admin->status === 200 && str_contains($admin->body, 'Water Account No. being paid') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));

// ======================================================================================== v76 (workbook v35)
Checks::section('v76 User Accounts: the user\'s Default Class; every new transaction the user opens starts on it (Cash and Check Vouchers, Journal Voucher, savings, loans, water billing ...); none, no class is chosen');
$cls76 = DB::pairs('SELECT id, name FROM classes WHERE is_active = 1 ORDER BY sort_order, name');
$c76 = (int)(array_keys($cls76)[1] ?? array_key_first($cls76));
$adminRole76 = (int)$q('SELECT id FROM roles WHERE is_admin = 1 ORDER BY id LIMIT 1');
$sel76 = function (string $html, string $name = 'class_id', string $id = ''): string {
    $re = $id !== '' ? '/<select[^>]*id="' . preg_quote($id, '/') . '"[^>]*>(.*?)<\/select>/s' : '/<select[^>]*name="' . preg_quote($name, '/') . '"[^>]*>(.*?)<\/select>/s';
    if (!preg_match($re, $html, $m)) {
        return 'no box';
    }
    return preg_match('/<option value="([^"]*)" selected/', $m[1], $s) ? $s[1] : '';
};
$admin->get('index.php?p=admin.users&a=new');
Checks::true('New user: the Default Class box under the inventory sites, as drawn (label, the Class List, "No default class")', $admin->status === 200 && str_contains($admin->body, '<label class="form-label" for="defaultClassId">Default Class</label>')
    && str_contains($admin->body, '<option value="">No default class</option>') && str_contains($admin->body, '>' . h($cls76[$c76]) . '</option>')
    && strpos($admin->body, 'None ticked = all sites the roles allow.') < strpos($admin->body, 'id="defaultClassId"') && strpos($admin->body, 'id="defaultClassId"') < strpos($admin->body, 'POS terminals</div>') && !$bad64($admin->body));
$admin->post('index.php?p=admin.users&a=new', ['_csrf' => $admin->csrf(), 'save' => '1', 'username' => 'e2eclerk76', 'full_name' => 'E2E Clerk 76', 'email' => '', 'employee_no' => '',
    'password' => 'Clerk#Temp2026', 'roles' => [$adminRole76], 'default_class_id' => (string)$c76]);
$u76 = (int)$q("SELECT id FROM users WHERE username = 'e2eclerk76'");
Checks::eq('saved with the user (the Default Class chosen)', $c76, (int)$q('SELECT pos_default_class_id FROM users WHERE id = :u', ['u' => $u76]));
$aud76 = (string)$q("SELECT changes FROM audit_trail WHERE action = 'user_create' AND record_id = :u ORDER BY id DESC LIMIT 1", ['u' => $u76]);
Checks::true('...the audit trail records it by its name', str_contains($aud76, 'default_class') && str_contains($aud76, $cls76[$c76]), $aud76);
$admin->get('index.php?p=admin.users&a=edit&id=' . $u76);
Checks::eq('the user\'s page shows it', (string)$c76, $sel76($admin->body, 'default_class_id'));
$admin->get('index.php?p=admin.users');
Checks::true('the list of users shows each one\'s Default class', str_contains($admin->body, '<th>Default class</th>') && str_contains($admin->body, h($cls76[$c76])));
$admin->get('index.php?p=admin.settings');
Checks::eq('Settings > Point of Sale shows the same Default class for the user', (string)$c76, $sel76($admin->body, 'pos_class[' . $u76 . ']'));
$clk = new Browser($base, 'clerk76');
Checks::true('the user signs in (and sets their own password)', $clk->login('e2eclerk76', 'Clerk#Temp2026', $PASS2) || $clk->login('e2eclerk76', $PASS2));
$forms76 = [
    ['Cash Voucher', 'index.php?p=bank.cash_voucher', 'class_id', ''],
    ['Check Voucher (Write Checks)', 'index.php?p=bank.write_checks&a=new', 'class_id', ''],
    ['Journal Voucher (Make Journal Entries)', 'index.php?p=coa.journal&a=new', 'class_id', ''],
    ['Invoice', 'index.php?p=cust.invoices&a=new', 'class_id', ''],
    ['Receive Payments', 'index.php?p=cust.payments', 'class_id', ''],
    ['Make Deposits', 'index.php?p=bank.deposits', 'class_id', ''],
    ['Savings Account Transaction', 'index.php?p=sav.transact', 'class_id', ''],
    ['Official Receipt (Member Collection)', 'index.php?p=teller.or', 'class_id', ''],
    ['Loan Collection', 'index.php?p=loan.collection', 'class_id', 'lcClass'],
    ['Water Billing: Collections (Cashier)', 'water/views/water_bills_collection.php', 'class_id', 'classId'],
    ['Water Billing: One-Time Billing', 'water/views/one_time_billing.php', 'class_id', 'addClassId'],
    ['Water Billing: Recurring Billing', 'water/views/recurring_bill.php', 'class_id', 'generateClassId'],
    ['Water Billing: Post Billing', 'water/views/generate_soa.php', 'class_id', 'classId'],
];
$got76 = [];
foreach ($forms76 as [$label, $url, $name, $id]) {
    $clk->get($url);
    $got76[$label] = $clk->status === 200 && !$bad64($clk->body) ? $sel76($clk->body, $name, $id) : 'HTTP ' . $clk->status;
}
Checks::eq('every new transaction the user opens starts on their Default Class', array_fill_keys(array_keys($got76), (string)$c76), $got76);
$je76 = (int)$q("SELECT id FROM transactions WHERE txn_type = 'journal' AND class_id IS NULL AND is_voided = 0 ORDER BY id DESC LIMIT 1");
$clk->get('index.php?p=coa.journal&a=edit&id=' . $je76);
Checks::eq('a saved journal entry with no class, opened again: it keeps none (only new ones start on the Default Class)', '', !$je76 ? 'no such entry' : ($clk->status === 200 && str_contains($clk->url, 'id=' . $je76) ? $sel76($clk->body) : 'HTTP ' . $clk->status . ' ' . $clk->url));
// the user changes the class on the form: the transaction is saved with their choice
$other76 = (int)(array_keys($cls76)[0] === $c76 ? (array_keys($cls76)[1] ?? 0) : array_keys($cls76)[0]);
$bank76 = (int)$q("SELECT id FROM accounts WHERE account_type = 'Bank' AND is_active = 1 AND with_sl = 0 ORDER BY code LIMIT 1");
$exp76 = (int)$q("SELECT id FROM accounts WHERE category = 'Expense' AND is_active = 1 AND with_sl = 0 ORDER BY code LIMIT 1");
$clk->post('index.php?p=coa.journal&a=new', ['_csrf' => $clk->csrf(), 'save' => '1', 'txn_date' => $today, 'memo' => 'V76 entry, class changed', 'class_id' => (string)$other76,
    'lines' => [['account_id' => $exp76, 'debit' => '76.00', 'description' => 'V76'], ['account_id' => $bank76, 'credit' => '76.00', 'description' => 'V76']]]);
Checks::eq('the user changed the class on the form: the entry is saved with the class they chose', $other76, (int)$q("SELECT class_id FROM transactions WHERE memo = 'V76 entry, class changed' ORDER BY id DESC LIMIT 1"));
// no Default Class: the system chooses none
$admin->post('index.php?p=admin.users&a=edit&id=' . $u76, ['_csrf' => $admin->csrf(), 'save' => '1', 'username' => 'e2eclerk76', 'full_name' => 'E2E Clerk 76', 'email' => '', 'employee_no' => '',
    'password' => '', 'roles' => [$adminRole76], 'default_class_id' => '']);
Checks::eq('the Default Class cleared on the user\'s page', null, $q('SELECT pos_default_class_id FROM users WHERE id = :u', ['u' => $u76]));
$got76 = [];
foreach ($forms76 as [$label, $url, $name, $id]) {
    $clk->get($url);
    $got76[$label] = $clk->status === 200 && !$bad64($clk->body) ? $sel76($clk->body, $name, $id) : 'HTTP ' . $clk->status;
}
Checks::eq('with none, the system chooses no class on any transaction (the user picks it)', array_fill_keys(array_keys($got76), ''), $got76);
$admin->get('manual.php?c=administration');
Checks::true('the User\'s Manual explains the Default Class (User Accounts)', $admin->status === 200 && str_contains($admin->body, 'Default Class') && str_contains($admin->body, 'starts on'), substr(strip_tags($admin->body), 0, 200));

// ======================================================================================== v77 (the system as an app)
Checks::section('v77 The system as an app (PWA): manifest.php, sw.js and offline.html next to index.php, the icons, the head tags, Install app in the top bars and Install the app on the log-in page');
$fetch77 = function (string $path) use ($base): array {
    $ch = curl_init($base . '/' . ltrim($path, '/'));
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30]);
    $body = (string)curl_exec($ch);
    $r = [(int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE), (string)curl_getinfo($ch, CURLINFO_CONTENT_TYPE), $body];
    curl_close($ch);
    return $r;
};
[$st77, $ct77, $body77] = $fetch77('manifest.php');
$man77 = json_decode($body77, true);
Checks::true('manifest.php answers valid JSON (application/manifest+json), with no log-in and nothing else in it', $st77 === 200 && str_starts_with($ct77, 'application/manifest+json') && is_array($man77) && str_starts_with(ltrim($body77), '{'), $ct77 . ' ' . substr($body77, 0, 160));
Checks::eq('the system\'s name, its short name, opens on index.php in this folder, full screen (standalone), the bar colours',
    [app_name(), app_short_name(), './index.php', './', 'standalone', '#212529', '#f7f8fa'],
    [$man77['name'] ?? null, $man77['short_name'] ?? null, $man77['start_url'] ?? null, $man77['scope'] ?? null, $man77['display'] ?? null, $man77['theme_color'] ?? null, $man77['background_color'] ?? null]);
$icons77 = [];
foreach ((array)($man77['icons'] ?? []) as $ic) {
    [$s, , $b] = $fetch77((string)$ic['src']);
    $sz = @getimagesizefromstring($b);
    $icons77[] = $ic['purpose'] . ' ' . ($sz ? $sz[0] . 'x' . $sz[1] : 'none') . ($s === 200 && $sz && $ic['sizes'] === $sz[0] . 'x' . $sz[1] && $sz['mime'] === 'image/png' ? '' : ' (wrong)');
}
Checks::eq('icons 192 and 512, "any" and "maskable", each the size it says', ['any 192x192', 'any 512x512', 'maskable 192x192', 'maskable 512x512'], $icons77);
$other77 = [];
foreach (['assets/icons/apple-touch-icon.png' => 180, 'assets/icons/favicon-32.png' => 32] as $f => $px) {
    [$s, , $b] = $fetch77($f);
    $sz = @getimagesizefromstring($b);
    $other77[$f] = $s === 200 && $sz && $sz[0] === $px && $sz[1] === $px;
}
Checks::eq('apple-touch-icon (180) and favicon (32)', ['assets/icons/apple-touch-icon.png' => true, 'assets/icons/favicon-32.png' => true], $other77);
[$st, $ct, $sw77] = $fetch77('sw.js');
Checks::true('sw.js next to index.php: pages are never kept, offline.html when there is no connection, only assets/ kept, forms sent and downloads left to the browser',
    $st === 200 && str_contains($ct, 'javascript') && str_contains($sw77, "new URL('offline.html', SCOPE)") && str_contains($sw77, "if (req.method !== 'GET') return;")
    && str_contains($sw77, "new URL('assets/', SCOPE)") && str_contains($sw77, 'if (!isDownload(url)) event.respondWith(page(event));') && substr_count($sw77, 'cache.put(') === 1);
[$st, , $off77] = $fetch77('offline.html');
Checks::true('offline.html: No internet connection, a Try again button, and nothing it needs from elsewhere', $st === 200 && str_contains($off77, '<h1>No internet connection</h1>') && str_contains($off77, 'Try again')
    && !preg_match('/\s(?:src|href)="/', $off77));
$head77 = function (string $html): array {
    $h = preg_match('/<head>(.*?)<\/head>/s', $html, $m) ? $m[1] : '';
    return [
        'manifest' => (bool)preg_match('/<link rel="manifest" href="[^"]*\/manifest\.php">/', $h), 'theme' => str_contains($h, '<meta name="theme-color" content="#212529">'),
        'apple' => str_contains($h, 'rel="apple-touch-icon" sizes="180x180"') && str_contains($h, '<meta name="apple-mobile-web-app-capable" content="yes">'),
        'pwa.js' => (bool)preg_match('/<script src="[^"]*\/assets\/js\/pwa\.js\?v=\d+" defer><\/script>/', $h),
    ];
};
$all77 = ['manifest' => true, 'theme' => true, 'apple' => true, 'pwa.js' => true];
$anon77 = new Browser($base, 'anon77');
$anon77->get('login.php');
Checks::eq('log-in page: the manifest, apple-touch-icon, theme-color and iPhone tags in the head', $all77, $head77($anon77->body));
Checks::true('log-in page: the Install the app box (hidden inside the installed app)', (bool)preg_match('/<div class="login-install pwa-browser-only">.*?Install the app.*?data-pwa-install/s', $anon77->body));
$admin->get('index.php?p=home.dashboard');
Checks::eq('a page of the system: the same tags in the head', $all77, $head77($admin->body));
Checks::true('...and Install app in the top bar', (bool)preg_match('/<nav class="navbar[^"]*app-bar.*?class="bell-btn find-btn pwa-install-btn pwa-browser-only" data-pwa-install[^>]*>.*?Install app.*?<\/nav>/s', $admin->body));
$admin->get('manual.php');
Checks::eq('the User\'s Manual: the same tags in the head', $all77, $head77($admin->body));
$admin->get('water/views/dashboard.php');
Checks::true('a water page: the tags put in its head from the shared frame, and Install app in its top bar', $admin->status === 200 && (bool)preg_match('/<template id="pwaHeadTags"><link rel="manifest" href="[^"]*\/manifest\.php">/', $admin->body)
    && str_contains($admin->body, 'document.head.appendChild(t.content)') && str_contains($admin->body, 'class="wsh-iconbtn wsh-install pwa-browser-only" data-pwa-install'));
[$st, , $js77] = $fetch77('assets/js/pwa.js');
Checks::true('pwa.js: sw.js registered on https or localhost only; the browser\'s install window, or the steps for Chrome, Edge, Android, iPhone, with "needs https or localhost"',
    $st === 200 && str_contains($js77, "var isSecure = location.protocol === 'https:' || isLocal;") && str_contains($js77, "if (isSecure && 'serviceWorker' in navigator)")
    && str_contains($js77, 'Add to Home Screen') && str_contains($js77, 'Chrome on Android') && str_contains($js77, 'Microsoft Edge on a computer') && str_contains($js77, 'Installing needs https or localhost'));

// ======================================================================================== v78 (workbook v35, second file)
Checks::section('v78 Reading Entry: the Previous Reading typed at most twice an account; Collections (Cashier) > Reading Entry billed at once; Imported Records > Delete selected; New member says why it cannot be saved');
require_once APP_ROOT . '/water/common/waterReadingWorkflowHelpers.php';
// an open billing period that has ended, after the bills of the former system on file (a reading in it is the latest)
$p78 = (int)$q("SELECT period_id FROM bill_periods WHERE bp_code = 'E2E78'");
if (!$p78) {
    $last78 = (string)$q('SELECT MAX(end_date) FROM bill_periods');
    $s78 = date('Y-m-d 00:00:00', strtotime($last78 . ' +1 day'));
    $e78 = date('Y-m-d 23:59:00', min(strtotime($s78 . ' +1 day'), strtotime('-1 day')));
    if ($e78 <= $s78) {
        $s78 = date('Y-m-d 00:00:00', strtotime('-1 day'));
        $e78 = date('Y-m-d 00:01:00', strtotime('-1 day'));
    }
    $p78 = DB::insert('bill_periods', ['bp_code' => 'E2E78', 'start_date' => $s78, 'end_date' => $e78, 'status' => 'open', 'opened_by' => $adminId, 'created_at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]);
}
$per78 = $row('SELECT * FROM bill_periods WHERE period_id = :p', ['p' => $p78]);
$fresh78 = fn(int $skip = 0) => (int)$q("SELECT w.pkey FROM water_accounts w WHERE w.status = 'A' AND w.rc_id > 0 AND w.pipe_size_id > 0
    AND NOT EXISTS (SELECT 1 FROM bill_readings b JOIN bill_periods bp ON bp.period_id = b.period_id WHERE b.member_id = w.pkey AND bp.start_date >= :s)
    ORDER BY w.pkey DESC LIMIT 1 OFFSET " . $skip, ['s' => $per78['start_date']]);
$acct78 = $fresh78();
$admin->get('water/views/reading_entry.php');
Checks::true('Reading Entry: the Previous Reading box can be opened for typing, with its note and Use the last reading; the batch column and its note', $admin->status === 200
    && str_contains($admin->body, 'id="prevReading"') && str_contains($admin->body, 'id="prevNote"') && str_contains($admin->body, 'id="prevReset"') && str_contains($admin->body, 'id="batchPrevLegend"')
    && str_contains($admin->body, "payload.prev_reading = Number(rawPrev)") && str_contains($admin->body, 'item.prev_reading = Number(prevRaw)'));
$admin->get('water/process/getMemberReadingData.php?member_id=' . $acct78 . '&period_id=' . $p78);
$d78 = (array)$admin->json;
Checks::true('an account of the new system read for the first time: its box can be typed, 2 times left', ($d78['prev_editable'] ?? null) === true && (int)($d78['prev_typed_left'] ?? -1) === 2
    && ($d78['prev_typed'] ?? null) === false && str_contains((string)($d78['prev_note'] ?? ''), '2 more times'), substr($admin->body, 0, 300));
$admin->postJson('water/process/saveIndividualReading.php', ['period_id' => $p78, 'member_id' => $acct78, 'pres_reading' => 2018, 'prev_reading' => 2000]);
$r78 = $row('SELECT * FROM bill_readings WHERE member_id = :m AND period_id = :p', ['m' => $acct78, 'p' => $p78]);
Checks::true('saved with the previous reading typed (2,000): 18 m3, marked typed', ($admin->json['success'] ?? false) === true && ($admin->json['prev_reading_typed'] ?? null) === true
    && $r78 && (int)$r78['prev_reading'] === 2000 && (int)$r78['consumption'] === 18 && (int)$r78['prev_reading_typed'] === 1, substr($admin->body, 0, 300));
$admin->get('water/process/getPeriodReadings.php?period_id=' . $p78);
$pr78 = array_values(array_filter((array)($admin->json['readings'] ?? []), fn($x) => (int)$x['member_id'] === $acct78));
Checks::true('...Recorded Readings carries the mark (typed)', $pr78 && (int)$pr78[0]['prev_reading_typed'] === 1);
// two times used by the account (one more typed in an earlier reading), then locked
DB::run('UPDATE bill_readings SET prev_reading_typed = 1 WHERE reading_id = (SELECT x.reading_id FROM (SELECT reading_id FROM bill_readings WHERE member_id = :m AND period_id <> :p ORDER BY reading_id LIMIT 1) x)', ['m' => $acct78, 'p' => $p78]);
$used78 = wr_typed_previous_used(DB::pdo(), $acct78);
$admin->get('water/process/getMemberReadingData.php?member_id=' . $acct78 . '&period_id=' . $p78);
Checks::true('the unposted typed reading can still be changed (the same time), whatever is left', ($admin->json['prev_editable'] ?? null) === true && ($admin->json['prev_typed'] ?? null) === true);
if ($used78 >= 2) {
    $admin->postJson('water/process/saveIndividualReading.php', ['period_id' => $p78, 'member_id' => $acct78, 'pres_reading' => 2018, 'prev_reading' => 2001, 'reading_id' => (int)$r78['reading_id']]);
    Checks::true('...changed to 2,001: allowed', ($admin->json['success'] ?? false) === true && (int)$q('SELECT prev_reading FROM bill_readings WHERE reading_id = :r', ['r' => $r78['reading_id']]) === 2001, substr($admin->body, 0, 200));
}
$acct78b = $fresh78(1);
DB::run('UPDATE bill_readings SET prev_reading_typed = 1 WHERE member_id = :m', ['m' => $acct78b]);
$n78 = (int)$q('SELECT COUNT(*) FROM bill_readings WHERE member_id = :m', ['m' => $acct78b]);
if ($n78 < 2) {
    // an account without two readings on file: two typed readings of an earlier period made for it
    foreach (DB::column('SELECT period_id FROM bill_periods WHERE period_id <> :p AND bp_code NOT LIKE \'FORMER-%\' ORDER BY start_date LIMIT ' . (2 - $n78), ['p' => $p78]) as $i => $pp) {
        DB::run('INSERT INTO bill_readings (global_ref_number, period_id, member_id, prev_reading, prev_reading_typed, pres_reading, consumption, is_billed, is_paid, amount_due, created_at, updated_at)
                 VALUES (NULL, :p, :m, 0, 1, 0, 0, 1, 1, 0, NOW(), NOW())', ['p' => $pp, 'm' => $acct78b]);
    }
}
$admin->get('water/process/getMemberReadingData.php?member_id=' . $acct78b . '&period_id=' . $p78);
Checks::true('an account whose previous reading was typed twice: the box is locked, Locked said', ($admin->json['prev_editable'] ?? null) === false && (int)($admin->json['prev_typed_left'] ?? -1) === 0
    && str_starts_with((string)($admin->json['prev_note'] ?? ''), 'Locked'), substr($admin->body, 0, 300));
$admin->postJson('water/process/saveIndividualReading.php', ['period_id' => $p78, 'member_id' => $acct78b, 'pres_reading' => 999999, 'prev_reading' => 999990]);
Checks::true('...a typed previous reading sent anyway is refused by the server (422), nothing saved', $admin->status === 422 && str_contains((string)($admin->json['message'] ?? ''), 'already typed twice')
    && (int)$q('SELECT COUNT(*) FROM bill_readings WHERE member_id = :m AND period_id = :p', ['m' => $acct78b, 'p' => $p78]) === 0, substr($admin->body, 0, 300));
DB::run("UPDATE water_accounts SET zone = 1 WHERE pkey = :m AND (zone IS NULL OR TRIM(CAST(zone AS CHAR)) IN ('', '0'))", ['m' => $acct78]);
$zone78 = (string)$q('SELECT zone FROM water_accounts WHERE pkey = :m', ['m' => $acct78]);
$admin->get('water/process/getBatchMembers.php?period_id=' . $p78 . '&zone=' . urlencode($zone78));
$bm78 = array_values(array_filter((array)($admin->json['members'] ?? []), fn($x) => (int)$x['pkey'] === $acct78));
Checks::true('Batch Reading: each row says whether its Prev Reading can be typed (the typed one marked)', $bm78 && ($bm78[0]['prev_typed'] ?? null) === true && array_key_exists('prev_editable', $bm78[0])
    && array_key_exists('prev_note', $bm78[0]), substr($admin->body, 0, 200));
foreach (['water/views/reading_history.php', 'water/views/billing_history.php'] as $page78) {
    $admin->get($page78);
    Checks::true(basename($page78) . ': a typed previous reading is marked "typed"', $admin->status === 200 && str_contains($admin->body, "Number(r.prev_reading_typed) === 1") && !$bad64($admin->body));
}

// Collections (Cashier) > Bill this member now > Reading Entry
$cashAcct78 = $fresh78(2);
$admin->get('water/views/water_bills_collection.php?member_id=' . $cashAcct78);
Checks::true('Collections (Cashier): Reading Entry in Bill this member now, first, with its window', $admin->status === 200 && (bool)preg_match('/<div class="qb-bar-btns">\s*(?:<\?php[^>]*>)?\s*<button type="button" class="qb-btn" data-qb="reading">/', $admin->body)
    && str_contains($admin->body, 'data-qb-pane="reading"') && str_contains($admin->body, 'id="qbrPeriod"') && str_contains($admin->body, 'id="qbrPrev"') && str_contains($admin->body, 'id="qbrPres"') && !$bad64($admin->body));
$admin->get('water/process/collectionReadingBill.php?action=form&member_id=' . $cashAcct78, $xhr);
$f78 = (array)$admin->json;
$fp78 = array_values(array_filter((array)($f78['periods'] ?? []), fn($x) => (int)$x['period_id'] === $p78));
Checks::true('its form: the open periods, the one ended without a reading of the account chosen first, its previous reading typeable', ($f78['success'] ?? false) === true && (int)($f78['first'] ?? 0) === $p78
    && $fp78 && $fp78[0]['can_bill'] === true && $fp78[0]['state'] === 'none' && $fp78[0]['prev_editable'] === true && (int)$fp78[0]['term_days'] >= 1, substr($admin->body, 0, 400));
$open78 = array_values(array_filter((array)($f78['periods'] ?? []), fn($x) => $x['state'] === 'not_ended'));
Checks::true('...a period not ended yet is listed but cannot be billed', !$open78 || ($open78[0]['can_bill'] === false && str_contains($open78[0]['why'], 'posted after the period ends')));
$admin->get('water/process/collectionReadingBill.php?action=preview&member_id=' . $cashAcct78 . '&prev=3000&pres=3021', $xhr);
$exp78 = compute_water_billing_details(DB::pdo(), $cashAcct78, 21, false, false)['amount_due'];
Checks::true('the bill worked out as the reading is typed (21 m3: the account\'s tariff)', ($admin->json['success'] ?? false) === true && (int)$admin->json['consumption'] === 21 && round((float)$admin->json['amount_due'], 2) === round((float)$exp78, 2), substr($admin->body, 0, 200));
$cls78 = (int)$q('SELECT id FROM classes WHERE is_active = 1 ORDER BY id LIMIT 1');
$body78 = ['action' => 'save', 'member_id' => $cashAcct78, 'period_id' => $p78, 'reading_id' => '', 'prev_reading' => '3000', 'pres_reading' => '3021', 'billing_date' => $today,
    'term_days' => '15', 'class_id' => (string)$cls78];
$admin->post('water/process/collectionReadingBill.php', $body78, $xhr);
Checks::true('...saved without the form token: refused, nothing saved', $admin->status === 403 && (int)$q('SELECT COUNT(*) FROM bill_readings WHERE member_id = :m AND period_id = :p', ['m' => $cashAcct78, 'p' => $p78]) === 0, substr($admin->body, 0, 200));
$admin->post('water/process/collectionReadingBill.php', array_merge($body78, ['billing_date' => '2001-01-01', 'csrf_token' => $admin->csrf()]), $xhr);
Checks::true('...a bill date before the end of the period: refused in words, nothing saved (one transaction)', $admin->status === 422 && str_contains((string)($admin->json['error'] ?? ''), 'earlier than the period end')
    && (int)$q('SELECT COUNT(*) FROM bill_readings WHERE member_id = :m AND period_id = :p', ['m' => $cashAcct78, 'p' => $p78]) === 0, substr($admin->body, 0, 200));
$admin->post('water/process/collectionReadingBill.php', $body78 + ['csrf_token' => $admin->csrf()], $xhr);
$b78 = $row('SELECT * FROM bill_readings WHERE member_id = :m AND period_id = :p', ['m' => $cashAcct78, 'p' => $p78]);
Checks::true('saved: the reading (previous typed 3,000, present 3,021) posted at once as the water bill, the period end + 15 days, the class', ($admin->json['success'] ?? false) === true && $b78
    && (int)$b78['is_billed'] === 1 && (int)$b78['prev_reading_typed'] === 1 && (int)$b78['consumption'] === 21 && $b78['due_date'] === date('Y-m-d', strtotime(substr($per78['end_date'], 0, 10) . ' +15 days'))
    && (int)$b78['term_days'] === 15 && (int)$b78['class_id'] === $cls78 && round((float)$b78['amount_due'], 2) === round((float)$exp78, 2) && (int)($admin->json['reading_id'] ?? 0) === (int)$b78['reading_id'], substr($admin->body, 0, 400));
$inv78 = WaterPosting::billPostings('water', (int)($b78['reading_id'] ?? 0));
Checks::true('...its invoice posted, balanced', count($inv78) === 1 && $txnBalanced((int)$inv78[0]['txn_id']) && round((float)$inv78[0]['total'], 2) === round((float)$exp78, 2));
$admin->get('water/process/getAllReceivables.php?member_id=' . $cashAcct78, $xhr);
$rc78 = array_values(array_filter((array)($admin->json['items'] ?? $admin->json ?? []), fn($x) => is_array($x) && ($x['db_type'] ?? '') === 'water' && (int)($x['db_id'] ?? 0) === (int)($b78['reading_id'] ?? -1)));
Checks::true('...listed in the receivables of the collection, ready to be paid', (bool)$rc78, substr($admin->body, 0, 300));
$admin->get('water/process/collectionReadingBill.php?action=form&member_id=' . $cashAcct78, $xhr);
$fp78 = array_values(array_filter((array)($admin->json['periods'] ?? []), fn($x) => (int)$x['period_id'] === $p78));
Checks::true('...the period is billed now: not offered again', $fp78 && $fp78[0]['state'] === 'posted' && $fp78[0]['can_bill'] === false);
$admin->post('water/process/collectionReadingBill.php', $body78 + ['csrf_token' => $admin->csrf()], $xhr);
Checks::true('...saved again: refused (already billed)', $admin->status >= 400 && str_contains((string)($admin->json['error'] ?? ''), 'already billed'), substr($admin->body, 0, 200));
$casId78 = (int)$q("SELECT id FROM users WHERE username = 'cashier'");
$casMay78 = Access::can('water.reading_entry', 'create', $casId78) && Access::can('water.generate_soa', 'view', $casId78)
    && (Access::can('water.generate_soa', 'create', $casId78) || Access::can('water.generate_soa', 'edit', $casId78));
$cas->get('water/process/collectionReadingBill.php?action=form&member_id=' . $cashAcct78, $xhr);
Checks::true('the cashier ' . ($casMay78 ? 'with' : 'without') . ' the rights of Reading Entry and Post Billing: ' . ($casMay78 ? 'may bill a reading' : 'refused, and no button'),
    $casMay78 ? $cas->status === 200 : ($cas->status === 403 || $cas->status === 302), $cas->status . ' ' . substr($cas->body, 0, 200));

// Imported Records > Delete selected
$admin->get($ir . '&kind=water');
Checks::true('Imported Records: a box to tick on each record, the box of the page, the bar and the window of Delete selected', $admin->status === 200 && str_contains($admin->body, 'class="form-check-input imr-sel"')
    && str_contains($admin->body, 'data-imr-selpage') && str_contains($admin->body, 'data-bulk-delete') && str_contains($admin->body, 'id="imrBulk"') && str_contains($admin->body, 'imported_records_bulk.js') && !$bad64($admin->body));
$admin->get($ir . '&kind=water&a=bulk_ids', ['Accept: application/json']);
$ids78 = array_map('intval', (array)($admin->json['ids'] ?? []));
Checks::true('Choose all found: the ids of the records on file the filters find', $admin->status === 200 && count($ids78) === (int)($admin->json['total'] ?? -1) && (int)($admin->json['chunk'] ?? 0) === ImportedRecords::BULK_CHUNK, substr($admin->body, 0, 200));
$del78 = [];
foreach ($ids78 as $lid) {
    if (ImportedRecords::bill($lid)['lock'] === null) {
        $del78[] = $lid;
    }
    if (count($del78) === 2) {
        break;
    }
}
$irPost($cas, ['a' => 'bulk_delete', 'kind' => 'water', 'ids' => implode(',', $del78), 'reason' => 'The cashier tries to delete']);
$casDel78 = Access::can('coop.imported_records', 'delete', $casId78);
Checks::true('...a user without the Delete right is refused', $casDel78 || in_array($cas->status, [403, 422], true), $cas->status . ' ' . substr($cas->body, 0, 200));
$irPost($admin, ['a' => 'bulk_delete', 'kind' => 'water', 'ids' => implode(',', $del78), 'reason' => 'no']);
Checks::true('...without a reason: refused', $admin->status === 422 && str_contains((string)($admin->json['error'] ?? ''), 'reason'));
$irPost($admin, ['a' => 'bulk_delete', 'kind' => 'water', 'ids' => implode(',', $del78) . ',999999999', 'reason' => 'Uploaded twice by mistake', 'last' => '1', 'total_deleted' => '0', 'total_failed' => '0']);
Checks::true('...the two deleted at once (each with its reason), one not on file listed with why', $admin->status === 200 && count((array)($admin->json['deleted'] ?? [])) === count($del78)
    && count((array)($admin->json['failed'] ?? [])) === 1 && (int)$admin->json['failed'][0]['id'] === 999999999
    && (int)$q("SELECT COUNT(*) FROM import_corrections WHERE kind = 'water' AND action = 'delete' AND reason = 'Uploaded twice by mistake'") === count($del78), substr($admin->body, 0, 300));
$admin->get($ir . '&kind=water');
Checks::true('...the page says so when shown again', str_contains($admin->body, count($del78) . ' imported bill balances were deleted; 1 could not be deleted.'));

// New member: why it cannot be saved
$admin->get('index.php?p=coop.member');
Checks::true('New member: the form names why it cannot be saved (the window of the boxes missing, on whichever tab)', $admin->status === 200 && str_contains($admin->body, 'data-save-problems data-save-problems-check="memberSaveCheck"')
    && str_contains($admin->body, 'data-save-title="The member cannot be added yet"') && str_contains($admin->body, 'window.memberSaveCheck = function'));
$used78no = (string)$q('SELECT member_no FROM members ORDER BY id LIMIT 1');
$admin->post('index.php?p=coop.member', ['_csrf' => $admin->csrf(), 'action' => 'save', 'save' => '1', 'member_kind' => 'individual', 'member_no' => $used78no, 'last_name' => 'Prompt', 'first_name' => 'Seventyeight',
    'member_type_id' => (string)$q('SELECT id FROM member_types WHERE is_active = 1 ORDER BY id LIMIT 1'), 'branch_id' => (string)Coop::defaultBranchId(), 'allow_duplicate' => '1']);
Checks::true('...a refusal of the server comes back in the window, with the box it is about (Member no.)', $admin->status === 200 && str_contains($admin->body, 'data-save-error="Member number ' . h($used78no) . ' is already used."')
    && str_contains($admin->body, 'data-save-error-field="member_no"'), substr(strip_tags($admin->body), 0, 200));
[$st78, , $app78] = $fetch77('assets/js/app.js');
Checks::true('...the window itself (app.js): the boxes missing on a hidden tab no longer stop the save without a word', $st78 === 200 && str_contains($app78, 'window.SaveProblems') && str_contains($app78, "document.addEventListener('invalid'"));

// ======================================================================================== v79 (workbook v36)
Checks::section('v79 Loans: the Loan Releases report without deleted releases; Loan Release > Delete and its filters; Loan Purposes; Advance Interest; the Certificate of Time Deposit; incremental member search; Export to Excel; Display Account Details');
// incremental member search: every word narrows, the names that begin with what is typed first
$m79 = $row("SELECT id, member_no, full_name, last_name, first_name FROM members WHERE last_name <> '' AND first_name <> '' AND status = 'active' ORDER BY id LIMIT 1");
$pre79 = mb_strtolower(mb_substr((string)$m79['last_name'], 0, 3));
$admin->get('index.php?p=api.coop&a=members&limit=30&q=' . rawurlencode($pre79));
$names79 = array_column((array)($admin->json['members'] ?? []), 'name');
Checks::true('Member search: the names that begin with "' . $pre79 . '" come first, up to the 30 asked for', $admin->status === 200 && $names79 && str_starts_with(mb_strtolower($names79[0]), $pre79) && count($names79) <= 30, implode('; ', array_slice($names79, 0, 5)));
$admin->get('index.php?p=api.coop&a=members&q=' . rawurlencode(mb_strtolower($m79['last_name'] . ' ' . mb_substr((string)$m79['first_name'], 0, 3))));
Checks::true('...the last name and the start of the first name, as words, find the member', in_array((int)$m79['id'], array_column((array)($admin->json['members'] ?? []), 'id'), true), substr($admin->body, 0, 300));
$admin->get('index.php?p=loan.application');
Checks::true('New loan application: the co-makers search every member (data-combo-remote); the Purpose box has New and Edit', $admin->status === 200 && str_contains($admin->body, 'data-combo-remote=')
    && str_contains($admin->body, 'data-lp-new') && str_contains($admin->body, 'data-lp-edit') && str_contains($admin->body, 'js/loan_purposes.js') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
// Loan Purposes: the page, and the window beside the Purpose box (format=json)
$admin->get('index.php?p=loan.purposes');
Checks::true('Loans > Setup > Loan Purposes opens, with Add purpose', $admin->status === 200 && str_contains($admin->body, 'Add purpose') && str_contains($admin->body, 'lp-table') && !$bad64($admin->body));
$admin->post('index.php?p=loan.purposes', ['_csrf' => $admin->csrf(), 'format' => 'json', 'name' => 'E2E79 purpose'], $fetch64);
$lp79 = (int)($admin->json['saved']['id'] ?? 0);
Checks::true('New beside the Purpose box: added, the list sent back', ($admin->json['ok'] ?? false) === true && $lp79 > 0 && in_array('E2E79 purpose', array_column((array)$admin->json['rows'], 'name'), true), substr($admin->body, 0, 300));
$admin->post('index.php?p=loan.purposes', ['_csrf' => $admin->csrf(), 'format' => 'json', 'name' => 'e2e79 PURPOSE'], $fetch64);
Checks::true('...the same name again: refused in words', ($admin->json['ok'] ?? null) === false && str_contains((string)($admin->json['error'] ?? ''), 'already on the list'));
$admin->post('index.php?p=loan.purposes', ['_csrf' => $admin->csrf(), 'format' => 'json', 'id' => (string)$lp79, 'name' => 'E2E79 purpose renamed'], $fetch64);
Checks::true('Edit beside the Purpose box: renamed', ($admin->json['ok'] ?? false) === true && (string)$q('SELECT name FROM coop_lists WHERE id = :i', ['i' => $lp79]) === 'E2E79 purpose renamed');
// Advance Interest on the Loan Release Form, then Delete on the list of releases
$prod79 = (int)$q("SELECT id FROM loan_products WHERE is_active = 1 AND interest_method = 'diminishing' ORDER BY id LIMIT 1");
$p79 = Loans::product($prod79);
$app79 = Loans::saveApplication(['member_id' => (int)$m79['id'], 'product_id' => $prod79, 'application_date' => $today, 'purpose' => 'E2E79 purpose renamed', 'term' => '6', 'term_unit' => 'months',
    'mode_of_payment' => 'monthly', 'applied_amount' => '12000'], [], [], null, 'loan.application');
DB::update('loan_applications', ['status' => 'approved', 'approved_amount' => '12000.00'], 'id = :id', ['id' => $app79]);
// the product's pre-release requirements, marked complete
foreach ((array)json_decode((string)($p79['requirements_json'] ?? ''), true) as $req79) {
    if (!$q('SELECT id FROM loan_application_docs WHERE application_id = :a AND requirement = :r', ['a' => $app79, 'r' => $req79])) {
        DB::insert('loan_application_docs', ['application_id' => $app79, 'requirement' => $req79, 'is_complete' => 1]);
    } else {
        DB::run('UPDATE loan_application_docs SET is_complete = 1 WHERE application_id = :a AND requirement = :r', ['a' => $app79, 'r' => $req79]);
    }
}
$admin->get('index.php?p=loan.release&app=' . $app79);
preg_match('/name="_once" value="([^"]+)"/', $admin->body, $once79);
preg_match('/<select[^>]*name="class_id"[^>]*>.*?<option value="(\d+)"/s', $admin->body, $cls79);
preg_match('/data-cash=\'\[\[(\d+),/', html_entity_decode($admin->body), $cash79);
Checks::true('Loan Release Form: Advance Interest among the deductions it can add', $admin->status === 200 && str_contains($admin->body, '<option value="adv">Advance Interest</option>') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
$admin->get('index.php?p=api.coop&a=release_plan&app=' . $app79 . '&term=6&term_unit=months&mode=monthly&rate=' . $p79['rate_default'] . '&amort=' . $p79['amort_type'] . '&release=' . $today
    . '&start=' . date('Y-m-d', strtotime($today . ' +1 month')) . '&charges=' . rawurlencode(json_encode([['charge_id' => 'adv', 'rate' => '1', 'amount' => '']])));
$plan79 = (array)$admin->json;
Checks::true('...the plan: the interest of the first amortization, in Total Charges, taken from the net proceeds', Dec::isPos($plan79['advance'] ?? '0') && ($plan79['rows'][0]['is_adv'] ?? false) === true
    && Dec::cmp((string)$plan79['net_proceeds'], Dec::sub(Dec::sub('12000', (string)$plan79['charges_only'], 2), (string)$plan79['advance'], 2)) === 0, substr($admin->body, 0, 400));
$admin->post('index.php?p=loan.release&app=' . $app79, ['_csrf' => $admin->csrf(), '_once' => $once79[1] ?? '', 'release_date' => $today, 'start_date' => date('Y-m-d', strtotime($today . ' +1 month')),
    'term' => '6', 'term_unit' => 'months', 'mode_of_payment' => 'monthly', 'rate' => (string)$p79['rate_default'], 'amort_type' => (string)$p79['amort_type'], 'release_mode' => 'cash',
    'cash_account_id' => $cash79[1] ?? '', 'class_id' => $cls79[1] ?? '', 'ch' => [['charge_id' => 'adv', 'rate' => '1', 'amount' => '']]]);
$l79 = $row('SELECT * FROM loan_accounts WHERE application_id = :a ORDER BY id DESC LIMIT 1', ['a' => $app79]);
Checks::true('Release Loan with Advance Interest: the loan has it, its proceeds are less by it, its voucher balanced', $l79 && Dec::cmp((string)$l79['advance_interest'], (string)$plan79['advance']) === 0
    && Dec::cmp((string)$l79['net_proceeds'], (string)$plan79['net_proceeds']) === 0 && $txnBalanced((int)$l79['release_txn_id']), substr(strip_tags($admin->body), 0, 300));
Checks::true('...applied to the interest of the first amortization', $l79 && Dec::cmp((string)$q('SELECT interest_paid FROM loan_schedule WHERE loan_id = :l ORDER BY inst_no LIMIT 1', ['l' => $l79['id']]), (string)$l79['advance_interest']) === 0);
$admin->get('index.php?p=loan.release&from=' . $today . '&to=' . $today . '&product=' . $prod79 . '&q=' . rawurlencode((string)$m79['last_name']));
Checks::true('Loan Release: the releases by loan product and member name, each with Delete', $admin->status === 200 && str_contains($admin->body, 'id="lrlFilters"') && str_contains($admin->body, (string)$l79['loan_no'])
    && str_contains($admin->body, 'data-loan="' . (int)$l79['id'] . '"') && str_contains($admin->body, 'id="lrlDelete"') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
$admin->get('index.php?p=loan.release&from=' . $today . '&to=' . $today . '&product=' . $prod79 . '&q=zzzz-no-such-member');
Checks::true('...a name no release has: none listed', !str_contains($admin->body, 'data-loan="' . (int)$l79['id'] . '"'));
$admin->post('index.php?p=loan.release', ['_csrf' => $admin->csrf(), 'action' => 'delete_release', 'loan_id' => (string)$l79['id'], 'reason' => 'E2E: released by mistake', 'from' => $today, 'to' => $today]);
Checks::true('Delete: the release made in error is deleted (its voucher voided, the loan cancelled, the application waiting again)', (string)$q('SELECT status FROM loan_accounts WHERE id = :l', ['l' => $l79['id']]) === 'cancelled'
    && (int)$q('SELECT is_voided FROM transactions WHERE id = :t', ['t' => $l79['release_txn_id']]) === 1 && (string)$q('SELECT status FROM loan_applications WHERE id = :a', ['a' => $app79]) === 'approved'
    && str_contains($admin->body, 'is deleted'), substr(strip_tags($admin->body), 0, 400));
$admin->get('index.php?p=loan.release&from=' . $today . '&to=' . $today);
Checks::true('...no longer listed; a link shows the deleted releases', !str_contains($admin->body, 'data-loan="' . (int)$l79['id'] . '"') && str_contains($admin->body, 'deleted release'));
$admin->get('index.php?p=rpt.loan_releases&from=' . $today . '&to=' . $today);
Checks::true('Reports > Loan Releases: the deleted release is not listed, and the report says so', $admin->status === 200 && !str_contains($admin->body, (string)$l79['loan_no']) && str_contains($admin->body, 'deleted or cancelled') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
// Loan Accounts Center: Export to Excel
$admin->get('index.php?p=loan.accounts');
Checks::true('Loan Accounts Center: Export to Excel next to Import Loans and in the toolbar', substr_count($admin->body, 'data-export-link') === 2 && str_contains($admin->body, 'Export to Excel'));
$admin->get('index.php?p=loan.accounts&a=export&status=all');
Checks::true('...the file: an Excel workbook of every loan found', $admin->status === 200 && str_starts_with($admin->body, 'PK') && str_contains($admin->body, 'xl/worksheets/sheet1.xml'), substr($admin->body, 0, 80));
// Member Center: Display Account Details
$admin->get('index.php?p=coop.members&acct=share_capital&details=1');
Checks::true('Member Center: Per account Share Capital with Display Account Details: the products of share capital as columns under one heading, with their total and the totals of the members found',
    $admin->status === 200 && str_contains($admin->body, 'mc-band-h') && str_contains($admin->body, 'mc-bd-total') && str_contains($admin->body, 'id="mcDetails" checked') && str_contains($admin->body, 'Total of the') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
$admin->get('index.php?p=coop.members&details=1');
Checks::true('...without a Per account: the box cannot be ticked, nothing broken down', str_contains($admin->body, 'id="mcDetails" disabled') && !str_contains($admin->body, 'mc-band-h'));
// the Certificate of Time Deposit
$td79 = (int)$q("SELECT id FROM td_placements WHERE status = 'active' ORDER BY id LIMIT 1");
if ($td79) {
    $admin->get('index.php?p=sav.td&id=' . $td79 . '&a=certificate&reason=' . rawurlencode('E2E check of the design'));
    Checks::true('Time Deposit > Certificate: the design of the workbook (one SVG page, its fonts with the program, the coop mark)', $admin->status === 200 && str_contains($admin->body, '<svg class="tdc-svg"')
        && str_contains($admin->body, 'Certificate of Time Deposit') && str_contains($admin->body, 'fonts/certificate/cinzel') && str_contains($admin->body, 'img/certificate/coop-mark.png') && str_contains($admin->body, '@page{size:11in 8.5in')
        && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
}

// ======================================================================================== v80
Checks::section('v80 Installment invoices: the form, its terms in months with New and Edit, the downpayment received, the amortization schedule, the dues at Receive Payments and the POS, aging per amortization; New and Edit beside the Terms box');
// the ordinary invoice: New and Edit beside its Terms box; the installment terms are not on it
$admin->get('index.php?p=cust.invoices&a=new');
Checks::true('Create Invoices: the Terms box has New and Edit (terms in days), no installment term on it', $admin->status === 200 && str_contains($admin->body, 'data-terms-pick') && str_contains($admin->body, 'data-kind="days"')
    && str_contains($admin->body, 'js/terms_pick.js') && !preg_match('/<option[^>]*>\s*12 Months\s*</', $admin->body) && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
$admin->post('index.php?p=cust.invoices&a=terms&kind=days', ['_csrf' => $admin->csrf(), 'name' => 'E2E80 Net 21', 'net_days' => '21'], $fetch64);
$t80d = (int)($admin->json['saved']['id'] ?? 0);
Checks::true('...New: the term is added and sent back', ($admin->json['ok'] ?? false) === true && $t80d > 0 && (int)$q('SELECT net_days FROM terms WHERE id = :i', ['i' => $t80d]) === 21, substr($admin->body, 0, 300));
$admin->post('index.php?p=cust.invoices&a=terms&kind=days', ['_csrf' => $admin->csrf(), 'id' => (string)$t80d, 'name' => 'E2E80 Net 28', 'net_days' => '28'], $fetch64);
Checks::true('...Edit: renamed and changed', ($admin->json['ok'] ?? false) === true && (string)$q('SELECT name FROM terms WHERE id = :i', ['i' => $t80d]) === 'E2E80 Net 28' && (int)$q('SELECT net_days FROM terms WHERE id = :i', ['i' => $t80d]) === 28);
$admin->post('index.php?p=cust.invoices&a=terms&kind=days', ['_csrf' => $admin->csrf(), 'name' => 'e2e80 net 28', 'net_days' => '28'], $fetch64);
Checks::true('...the same name again: refused in words', ($admin->json['ok'] ?? null) === false && str_contains((string)($admin->json['error'] ?? ''), 'already'), substr($admin->body, 0, 300));
// the installment form
$admin->get('index.php?p=cust.installments&a=new');
Checks::true('Customers > Create Installment Invoices: "New Invoice - Installment", numbered INS-, its Terms in months with New and Edit, the figures and View Amortization', $admin->status === 200
    && str_contains($admin->body, 'New Invoice - Installment') && str_contains($admin->body, 'INS-') && str_contains($admin->body, 'data-kind="months"') && str_contains($admin->body, 'id="insView"')
    && str_contains($admin->body, 'Net Amount for Installment') && str_contains($admin->body, 'Monthly Payment Due') && str_contains($admin->body, 'js/installments.js') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
$admin->get('index.php?p=cust.installments&a=terms&kind=months');
$m80 = array_column((array)($admin->json['rows'] ?? []), 'id', 'name');
Checks::true('...its terms: 3, 6, 12 and 24 Months', isset($m80['3 Months'], $m80['6 Months'], $m80['12 Months'], $m80['24 Months']), substr($admin->body, 0, 300));
$admin->post('index.php?p=cust.installments&a=terms&kind=months', ['_csrf' => $admin->csrf(), 'name' => '', 'months' => '18'], $fetch64);
$t80m = (int)($admin->json['saved']['id'] ?? 0);
Checks::true('...New: 18 months, named "18 Months" by itself', ($admin->json['ok'] ?? false) === true && (string)$q('SELECT name FROM terms WHERE id = :i', ['i' => $t80m]) === '18 Months'
    && (int)$q('SELECT installment_months FROM terms WHERE id = :i', ['i' => $t80m]) === 18, substr($admin->body, 0, 300));
$admin->post('index.php?p=cust.installments&a=terms&kind=months', ['_csrf' => $admin->csrf(), 'id' => (string)$t80m, 'name' => '', 'months' => '0'], $fetch64);
Checks::true('...Edit with 0 months: refused in words', ($admin->json['ok'] ?? null) === false && (string)($admin->json['error'] ?? '') !== '', substr($admin->body, 0, 300));
$admin->get('index.php?p=cust.installments&a=terms&kind=months');
$m80b = array_column((array)($admin->json['rows'] ?? []), 'id', 'name');
Checks::true('...the terms in days are not among them', isset($m80b['18 Months']) && !isset($m80b['E2E80 Net 28']) && !isset($m80b['Net 30']), implode('; ', array_keys($m80b)));
$admin->post('index.php?p=cust.installments&a=terms&kind=months', ['_csrf' => $admin->csrf(), 'id' => (string)$t80d, 'name' => 'E2E80 Net 28', 'months' => '6'], $fetch64);
Checks::true('...a term in days cannot be changed from the installment Terms box', ($admin->json['ok'] ?? null) === false && str_contains((string)($admin->json['error'] ?? ''), 'term in days'), substr($admin->body, 0, 300));
// preview: the logic of the workbook
$admin->get('index.php?p=cust.installments&a=preview&txn_date=' . $today . '&terms_id=' . (int)$m80['12 Months'] . '&pay_mode=monthly&total=60000&down=12000&first_due=' . date('Y-m-d', strtotime($today . ' +1 month')));
Checks::true('Preview: 60,000.00 less 12,000.00 = 48,000.00 in 12 monthly amortizations of 4,000.00', ($admin->json['ok'] ?? false) === true && (int)$admin->json['count'] === 12
    && str_replace(',', '', (string)$admin->json['net']) === '48000.00' && str_replace(',', '', (string)$admin->json['each']) === '4000.00', substr($admin->body, 0, 300));
$admin->get('index.php?p=cust.installments&a=preview&txn_date=' . $today . '&terms_id=' . (int)$m80['12 Months'] . '&pay_mode=semi_monthly&total=60000&down=12000&first_due=' . $today);
Checks::true('...Semi-Monthly: 24 amortizations of 2,000.00', ($admin->json['ok'] ?? false) === true && (int)$admin->json['count'] === 24 && str_replace(',', '', (string)$admin->json['each']) === '2000.00');
$admin->get('index.php?p=cust.installments&a=preview&txn_date=' . $today . '&terms_id=' . (int)$m80['12 Months'] . '&pay_mode=monthly&total=60000&down=60000&first_due=' . $today);
Checks::true('...a downpayment of the whole amount: refused in words', ($admin->json['ok'] ?? null) === false && (string)($admin->json['error'] ?? '') !== '');
// save one: a service sold in 12 monthly amortizations, its downpayment received in cash
$c80 = (int)$q("SELECT id FROM customers WHERE is_active = 1 AND parent_id IS NULL ORDER BY id LIMIT 1");
$i80 = (int)$q("SELECT id FROM items WHERE item_type IN ('service', 'non_inventory', 'other_charge') AND is_active = 1 AND income_account_id IS NOT NULL ORDER BY item_type = 'service' DESC, id LIMIT 1");
$cash80 = (int)$q("SELECT id FROM payment_methods WHERE name = 'Cash'");
$first80 = date('Y-m-d', strtotime($today . ' +1 month'));
$admin->get('index.php?p=cust.installments&a=new');
preg_match('/<select[^>]*name="class_id"[^>]*>.*?<option value="(\d+)"/s', $admin->body, $cls80);
$admin->post('index.php?p=cust.installments&a=new', ['_csrf' => $admin->csrf(), 'save' => 1, 'txn_date' => $today, 'customer_id' => $c80, 'class_id' => $cls80[1] ?? '', 'site_id' => $site,
    'lines' => [['item_id' => $i80, 'description' => 'E2E80 installment sale', 'qty' => 1, 'rate' => 60000, 'amount' => 60000, 'site_id' => $site]],
    'terms_id' => (int)$m80['12 Months'], 'pay_mode' => 'monthly', 'first_due' => $first80, 'down_how' => 'receive', 'down_amount' => '12000', 'down_method_id' => $cash80, 'down_ref_no' => 'OR-E2E80',
    'penalty_rate' => '2', 'penalty_grace_days' => '5']);
$ins80 = $row("SELECT t.* FROM transactions t JOIN installment_plans p ON p.txn_id = t.id WHERE t.customer_id = :c ORDER BY t.id DESC LIMIT 1", ['c' => $c80]);
$plan80 = $ins80 ? $row('SELECT * FROM installment_plans WHERE txn_id = :t', ['t' => $ins80['id']]) : null;
Checks::true('Save: the installment invoice is numbered INS-, with its plan (12 monthly amortizations of 4,000.00 from the first due date, penalty 2% a month after 5 days)', $ins80 && str_starts_with((string)$ins80['txn_no'], 'INS-')
    && (int)$plan80['installments'] === 12 && Dec::cmp((string)$plan80['installment_amount'], '4000') === 0 && (string)$plan80['first_due'] === $first80 && Dec::cmp((string)$plan80['penalty_rate'], '2') === 0
    && (int)$plan80['penalty_grace_days'] === 5, preg_match('/alert-danger[^>]*>(.*?)<\/div>/s', $admin->body, $mm80) ? trim(strip_tags($mm80[1])) : substr(strip_tags($admin->body), 0, 300));
if ($ins80) {
    $iid80 = (int)$ins80['id'];
    $dp80 = (int)$plan80['downpayment_txn_id'];
    Checks::eq('...its schedule: the downpayment and 12 amortizations', 13, (int)$q('SELECT COUNT(*) FROM installment_schedule WHERE txn_id = :t', ['t' => $iid80]));
    Checks::eq('...the last amortization due 12 months after the first; the invoice due then', date('Y-m-d', strtotime($first80 . ' +11 months')), (string)$q('SELECT due_date FROM transactions WHERE id = :t', ['t' => $iid80]));
    Checks::true('...the downpayment received as a Customer Payment of 12,000.00 applied to the invoice, both balanced', $dp80 > 0 && (string)$q('SELECT txn_type FROM transactions WHERE id = :t', ['t' => $dp80]) === 'payment'
        && Dec::cmp((string)$q('SELECT COALESCE(SUM(amount), 0) FROM payment_applications WHERE payment_txn_id = :p AND target_txn_id = :t', ['p' => $dp80, 't' => $iid80]), '12000') === 0
        && $txnBalanced($iid80) && $txnBalanced($dp80));
    Checks::eq('...only the balance is left on the invoice: 48,000.00', 48000.0, $openOf($iid80));
    // the invoice, its card and the schedule
    $admin->get('index.php?p=cust.installments&a=view&id=' . $iid80);
    Checks::true('View: the installment card with its figures and its downpayment payment', $admin->status === 200 && str_contains($admin->body, 'Installment') && str_contains($admin->body, 'Net Amount for Installment')
        && str_contains($admin->body, 'View Amortization') && str_contains($admin->body, '4,000.00') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
    $admin->get('index.php?p=cust.invoices&a=view&id=' . $iid80);
    Checks::true('...opened from Create Invoices: sent to Create Installment Invoices', str_contains($admin->url, 'cust.installments'), $admin->url);
    $admin->get('index.php?p=cust.installments&a=schedule&id=' . $iid80);
    Checks::true('Amortization Schedule: the downpayment and the 12 amortizations, with Print, Export to Excel and Save as PDF', $admin->status === 200 && substr_count($admin->body, 'class="ins-no"') >= 13
        && str_contains($admin->body, 'Export to Excel') && str_contains($admin->body, 'Save as PDF') && str_contains($admin->body, 'format=print') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
    $admin->get('index.php?p=cust.installments&a=schedule&id=' . $iid80 . '&format=xlsx');
    Checks::true('...Export to Excel: a workbook', $admin->status === 200 && str_starts_with($admin->body, 'PK') && str_contains($admin->body, 'xl/worksheets/sheet1.xml'), substr($admin->body, 0, 80));
    $admin->get('index.php?p=cust.installments&a=schedule&id=' . $iid80 . '&format=pdf');
    Checks::true('...Save as PDF: a PDF', $admin->status === 200 && str_starts_with($admin->body, '%PDF'), substr($admin->body, 0, 80));
    $admin->get('index.php?p=cust.installments&a=schedule&id=' . $iid80 . '&format=print');
    Checks::true('...Print: the page to print', $admin->status === 200 && str_contains($admin->body, 'window.print') && !$bad64($admin->body));
    $admin->get('index.php?p=cust.center&id=' . $c80);
    Checks::true('Customer Center: Installment invoice among the new forms of the customer', $admin->status === 200 && str_contains($admin->body, 'p=cust.installments&amp;a=new&amp;customer_id=' . $c80) && !$bad64($admin->body));
    // the list
    $admin->get('index.php?p=cust.installments');
    Checks::true('Create Installment Invoices: the list of installment invoices with their balance', $admin->status === 200 && str_contains($admin->body, (string)$ins80['txn_no']) && str_contains($admin->body, 'ins-list') && !$bad64($admin->body));
    // the dues where it is collected
    $admin->get('index.php?p=cust.payments&customer_id=' . $c80);
    Checks::true('Receive Payments: the invoice shows what is due on its amortizations', $admin->status === 200 && str_contains($admin->body, 'ins-pay-note') && str_contains($admin->body, (string)$ins80['txn_no']) && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
    $admin->get('index.php?p=pos.register&a=dues&customer_id=' . $c80);
    Checks::true('POS > customer payment: the amortizations due are sent with the balance', ($admin->json['ok'] ?? false) === true && count((array)($admin->json['installments'] ?? [])) >= 1, substr($admin->body, 0, 300));
    // aging per amortization
    $admin->get('index.php?p=rpt.ar_aging_detail');
    Checks::true('A/R Aging Detail: the invoice aged per amortization', $admin->status === 200 && str_contains($admin->body, $ins80['txn_no'] . ' (1 of 12)') && str_contains($admin->body, $ins80['txn_no'] . ' (12 of 12)') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
    $admin->get('index.php?p=cust.finance_charges');
    Checks::true('Assess Finance Charges opens (the penalty of unpaid amortizations is assessed there)', $admin->status === 200 && !$bad64($admin->body));
    // a payment received on Receive Payments goes to the oldest amortization
    $admin->post('index.php?p=cust.payments', ['_csrf' => $admin->csrf(), 'customer_id' => $c80, 'txn_date' => $today, 'amount' => '4000', 'payment_method_id' => $cash80, 'ref_no' => 'OR-E2E80-2',
        'apply' => [$iid80 => ['selected' => '1', 'amount' => '4000']]]);
    $paid80 = Installments::status(Txn::load($iid80), $first80);
    Checks::true('...a payment of 4,000.00 applied there pays the first amortization; the second is next', abs($openOf($iid80) - 44000) < 0.005 && (int)($paid80['paid_count'] ?? 0) === 1 && (int)($paid80['next']['seq_no'] ?? 0) === 2,
        json_encode(['open' => $openOf($iid80), 'paid_count' => $paid80['paid_count'] ?? null, 'next' => $paid80['next'] ?? null]));
    $admin->get('index.php?p=cust.payments&customer_id=' . $c80);
    Checks::true('...Receive Payments then shows the next amortization due', str_contains($admin->body, fdate(date('Y-m-d', strtotime($first80 . ' +1 month')))), substr(strip_tags($admin->body), 0, 300));
}

// ======================================================================================== v81
Checks::section('v81 Editing an installment invoice: the Tax of an item group line on all its items (ZR saves no tax, the amortizations follow); the downpayment edited again once its payment is deleted');
require_once APP_ROOT . '/modules/txn/_common.php';
$g81 = (int)$q("SELECT id FROM items WHERE code = 'GRP-WFH' AND item_type = 'group'");
$vat81 = (int)$q("SELECT id FROM tax_codes WHERE code = 'VAT12'");
$zr81 = (int)$q("SELECT id FROM tax_codes WHERE code = 'ZR'");
$c81 = (int)$q("SELECT id FROM customers WHERE is_active = 1 AND parent_id IS NULL ORDER BY id DESC LIMIT 1");
$cash81 = (int)$q("SELECT id FROM payment_methods WHERE name = 'Cash'");
$m81 = (int)$q('SELECT id FROM terms WHERE installment_months = 12 AND is_active = 1 ORDER BY id LIMIT 1');
$first81 = date('Y-m-d', strtotime($today . ' +1 month'));
if ($g81 && $vat81 && $zr81 && $c81 && $m81) {
    // stock for the items of the group
    $v81 = (int)$q('SELECT id FROM vendors WHERE is_active = 1 ORDER BY id LIMIT 1');
    $mem81 = DB::all('SELECT i.id, i.cost FROM item_components ic JOIN items i ON i.id = ic.component_item_id WHERE ic.parent_item_id = :g', ['g' => $g81]);
    Txn::save('bill', ['txn_date' => $today, 'vendor_id' => $v81, 'account_id' => Accts::get('ap'), 'site_id' => $site, 'due_date' => $today],
        parse_item_lines(array_map(fn($m) => ['item_id' => (int)$m['id'], 'qty' => 5, 'rate' => max(1, (float)$m['cost']), 'site_id' => $site], $mem81), 'purchase'));
    $admin->get('index.php?p=cust.installments&a=new');
    preg_match('/<select[^>]*name="class_id"[^>]*>.*?<option value="(\d+)"/s', $admin->body, $cls81);
    $form81 = fn(array $line, array $down) => ['_csrf' => $admin->csrf(), 'save' => 1, 'txn_date' => $today, 'customer_id' => $c81, 'class_id' => $cls81[1] ?? '', 'site_id' => $site,
        'memo' => 'E2E81', 'lines' => [$line + ['item_id' => $g81, 'description' => 'Laptop + mouse + backpack', 'qty' => 1, 'rate' => 41488, 'amount' => 41488, 'site_id' => $site]],
        'terms_id' => $m81, 'pay_mode' => 'monthly', 'first_due' => $first81, 'penalty_rate' => '2', 'penalty_grace_days' => '15', 'posted_change_reason' => 'E2E81 edit'] + $down;
    $admin->post('index.php?p=cust.installments&a=new', $form81(['tax_code_id' => $vat81], ['down_how' => 'receive', 'down_amount' => '5488', 'down_method_id' => $cash81]));
    $ins81 = $row("SELECT t.* FROM transactions t JOIN installment_plans p ON p.txn_id = t.id WHERE t.customer_id = :c AND t.memo = 'E2E81' ORDER BY t.id DESC LIMIT 1", ['c' => $c81]);
    $plan81 = $ins81 ? $row('SELECT * FROM installment_plans WHERE txn_id = :t', ['t' => $ins81['id']]) : null;
    Checks::true('An installment invoice of the item group GRP-WFH at 41,488.00 + VAT12: 46,466.56, less 5,488.00 received, 12 of 3,414.88 (as on the workbook)', $ins81
        && Dec::cmp((string)$ins81['total'], '46466.56') === 0 && Dec::cmp((string)$plan81['installment_amount'], '3414.88') === 0 && (int)$plan81['downpayment_txn_id'] > 0,
        preg_match('/alert-danger[^>]*>(.*?)<\/div>/s', $admin->body, $mm81) ? trim(strip_tags($mm81[1])) : substr(strip_tags($admin->body), 0, 300));
}
if (!empty($ins81)) {
    $iid81 = (int)$ins81['id'];
    $dp81 = (int)$plan81['downpayment_txn_id'];
    $admin->get('index.php?p=cust.installments&a=edit&id=' . $iid81);
    Checks::true('Edit: the downpayment is fixed while its payment is applied, named with its payment (no ", .")', $admin->status === 200 && str_contains($admin->body, 'paid by')
        && str_contains($admin->body, 'name="down_how" value="keep"') && !str_contains($admin->body, 'id="insDownHow"') && !preg_match('/<strong>5,488\.00<\/strong>\s*,\s*\./', $admin->body) && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
    // the downpayment payment deleted in Receive Payments
    $admin->post('index.php?p=cust.payments&a=delete&id=' . $dp81, ['_csrf' => $admin->csrf(), 'reason' => 'E2E81 wrong amount']);
    Checks::true('Receive Payments: the downpayment payment deleted; the invoice lets go of it', !$q('SELECT id FROM transactions WHERE id = :t', ['t' => $dp81])
        && $q('SELECT downpayment_txn_id FROM installment_plans WHERE txn_id = :t', ['t' => $iid81]) === null, substr(strip_tags($admin->body), 0, 300));
    $admin->get('index.php?p=cust.installments&a=edit&id=' . $iid81);
    Checks::true('...Edit: the downpayment can be edited again: not paid, "Not received yet" chosen with its 5,488.00, the other ways offered', $admin->status === 200 && str_contains($admin->body, 'id="insDownHow"')
        && str_contains($admin->body, 'is not paid') && (bool)preg_match('/<option value="later"[^>]*selected/', $admin->body) && str_contains($admin->body, 'value="5488.00"')
        && str_contains($admin->body, '<option value="receive"') && str_contains($admin->body, '<option value="none"') && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
    $admin->get('index.php?p=cust.installments&a=view&id=' . $iid81);
    Checks::true('...View: the downpayment "Not yet received", due now', str_contains($admin->body, 'Not yet received') && !$bad64($admin->body));
    // the workbook's edit: Tax ZR (0%) on the group line, the downpayment kept
    $ids81 = (string)(array_values(array_filter(ItemGroups::collapse(Txn::lines($iid81)), fn($l) => !empty($l['_group'])))[0]['group_line_ids'] ?? '');
    $admin->post('index.php?p=cust.installments&a=edit&id=' . $iid81, $form81(['tax_code_id' => $zr81, 'group_ref' => 1, 'group_line_ids' => $ids81], ['down_how' => 'later', 'down_amount' => '5488.00']));
    Installments::reset();
    $t81 = Txn::load($iid81);
    $p81 = $row('SELECT * FROM installment_plans WHERE txn_id = :t', ['t' => $iid81]);
    Checks::true('...saved with ZR (0%): no tax, 41,488.00 less 5,488.00 = 36,000.00 in 12 of 3,000.00', Dec::cmp((string)$t81['tax_total'], '0') === 0 && Dec::cmp((string)$t81['total'], '41488') === 0
        && Dec::cmp((string)$p81['downpayment'], '5488') === 0 && Dec::cmp((string)$p81['installment_amount'], '3000') === 0 && $txnBalanced($iid81),
        json_encode(['tax' => $t81['tax_total'] ?? null, 'total' => $t81['total'] ?? null, 'each' => $p81['installment_amount'] ?? null, 'err' => preg_match('/alert-danger[^>]*>(.*?)<\/div>/s', $admin->body, $mm81b) ? trim(strip_tags($mm81b[1])) : '']));
    Checks::eq('...every item of the group saved ZR', [$zr81], array_values(array_unique(array_map('intval', DB::column('SELECT tax_code_id FROM transaction_lines WHERE txn_id = :t AND group_ref IS NOT NULL', ['t' => $iid81])))));
    $admin->get('index.php?p=cust.installments&a=edit&id=' . $iid81);
    Checks::true('...Edit again: the group line shows ZR', (bool)preg_match('/name="lines\[\d+\]\[tax_code_id\]"[^>]*>.*?<option value="' . $zr81 . '"[^>]*selected/s', $admin->body), substr(strip_tags($admin->body), 0, 200));
    // received now: a new payment, fixed again
    $admin->post('index.php?p=cust.installments&a=edit&id=' . $iid81, $form81(['tax_code_id' => $zr81, 'group_ref' => 1, 'group_line_ids' => $ids81],
        ['down_how' => 'receive', 'down_amount' => '6000', 'down_method_id' => $cash81]));
    $p81b = $row('SELECT * FROM installment_plans WHERE txn_id = :t', ['t' => $iid81]);
    Checks::true('...the downpayment received again (6,000.00): a new payment applied, fixed on the form again', (int)$p81b['downpayment_txn_id'] > 0 && (int)$p81b['downpayment_txn_id'] !== $dp81
        && Dec::cmp((string)$p81b['downpayment'], '6000') === 0 && abs($openOf($iid81) - 35488) < 0.005);
}

// ======================================================================================== v82
Checks::section('v82 Loan Accounts Center: the Filter beside the title, Open Loans (not yet fully paid) and Closed Loans (fully paid, their ledgers still opened)');
$la82 = 'index.php?p=loan.accounts';
$count82 = fn(array $st) => (int)$q("SELECT COUNT(*) FROM loan_accounts WHERE status IN ('" . implode("','", $st) . "')");
$foot82 = fn(string $b) => preg_match('/<div class="sv-grid-foot"><span>([\d,]+) loan\(s\)/', $b, $m82) ? (int)str_replace(',', '', $m82[1]) : -1;
$rowsOf82 = fn(string $b) => preg_match_all('/<tr data-row [^>]*data-id="(\d+)"[^>]*data-open="(yes|no)"/', $b, $m82) ? array_combine(array_map('intval', $m82[1]), $m82[2]) : [];
$on82 = fn(string $b) => preg_match_all('/<a class="la-scope-btn( is-on)?" role="radio" aria-checked="(true|false)" data-scope="(\w+)"/', $b, $m82, PREG_SET_ORDER) ? array_map(fn($x) => [$x[3], $x[1] !== '' && $x[2] === 'true'], $m82) : [];
$admin->get($la82);
Checks::true('beside the title: "Filter:" with Open Loans and Closed Loans, Open Loans chosen', $admin->status === 200
    && (bool)preg_match('/<div class="page-title-group"><h1>Loan Accounts Center<\/h1><div class="la-scope no-print"[^>]*><span class="la-scope-label"[^>]*>Filter:<\/span><div class="la-scope-set" role="radiogroup"/', $admin->body)
    && $on82($admin->body) === [['open', true], ['closed', false]] && !$bad64($admin->body), substr(strip_tags($admin->body), 0, 300));
Checks::true('...the Status box of the Filter panel in three groups: Open loans (not yet fully paid), Closed loans (fully paid), Other', (bool)preg_match('/<select class="form-select form-select-sm" name="status" id="laStatus" data-no-combo>\s*<optgroup label="Open loans \(not yet fully paid\)"><option value="open" selected>All open loans<\/option><option value="due_week">.*?<\/optgroup>\s*<optgroup label="Closed loans \(fully paid\)"><option value="closed">All closed loans<\/option><option value="paid">Fully paid<\/option><option value="renewed">Renewed \(paid by a new loan\)<\/option><\/optgroup>\s*<optgroup label="Other"><option value="written_off">Written off<\/option><option value="cancelled">Cancelled<\/option><option value="all">Every loan<\/option><\/optgroup>/s', $admin->body)
    && str_contains($admin->body, 'class="collapse w-100 " id="laFilter"'));
$open82 = $count82(Loans::OPEN_STATUSES);
Checks::eq('...Open Loans lists the loans not yet fully paid, every one of them', [$open82, $open82, 'yes'], [$foot82($admin->body), count($rowsOf82($admin->body)), implode(',', array_unique($rowsOf82($admin->body)))]);
// a loan paid off at the counter: closed (Fully paid, the date)
$l82 = $row("SELECT * FROM loan_accounts WHERE status IN ('current','past_due') ORDER BY id DESC LIMIT 1");
$shift82 = Settings::get('coop_or_require_shift', '');
Settings::set('coop_or_require_shift', '0');
try {
    $rc82 = Teller::receipt((int)$l82['member_id'], $today, [['kind' => 'loan', 'loan_id' => (int)$l82['id'], 'payoff' => true, 'amount' => '0']], ['mode' => 'cash'], [], 'loan.collection');
} finally {
    Settings::set('coop_or_require_shift', $shift82);
}
$l82b = $row('SELECT * FROM loan_accounts WHERE id = :l', ['l' => $l82['id']]);
Checks::true('a loan paid off at the counter (' . $l82['loan_no'] . '): Fully paid, closed today, nothing left', $l82b['status'] === 'paid' && $l82b['closed_on'] === $today
    && Dec::isZero((string)$l82b['principal_balance']) && Dec::isZero((string)$l82b['interest_balance']) && $txnBalanced((int)$rc82['txn_id']), json_encode($l82b));
$admin->get($la82);
Checks::true('...no longer among the Open Loans', !isset($rowsOf82($admin->body)[(int)$l82['id']]) && $foot82($admin->body) === $open82 - 1);
$admin->get($la82 . '&status=closed');
$closed82 = $count82(Loans::PAID_STATUSES);
$r82 = $rowsOf82($admin->body);
Checks::true('Closed Loans: chosen beside the title, the Filter panel closed, the fully paid loans only (' . $closed82 . ')', $admin->status === 200 && $on82($admin->body) === [['open', false], ['closed', true]]
    && str_contains($admin->body, 'class="collapse w-100 " id="laFilter"') && $foot82($admin->body) === $closed82 && count($r82) === $closed82 && array_values(array_unique($r82)) === ['no'] && !$bad64($admin->body),
    json_encode([$foot82($admin->body), $closed82, $r82]));
Checks::true('...the loan paid off among them: "Fully paid" and the date it was closed, Current Balance 0.00', isset($r82[(int)$l82['id']])
    && (bool)preg_match('/data-id="' . (int)$l82['id'] . '".*?' . preg_quote(h($l82['loan_no']), '/') . '.*?Fully paid<\/span> <span class="text-muted">' . preg_quote(fdate($today), '/') . '<\/span>.*?<td class="num fw-semibold">0\.00<\/td>/s', $admin->body));
Checks::true('...no loan still open among them, none cancelled or written off', !array_intersect(array_keys($r82), array_map('intval', DB::column("SELECT id FROM loan_accounts WHERE status NOT IN ('paid','renewed')"))));
Checks::true('...the toolbar: Collection only for an open loan; Ledger, Internal Ledger and View Schedule for any', (bool)preg_match('/data-when="open:yes"[^>]*>[^<]*<i class="bi bi-cash-stack"><\/i> Collection/', $admin->body)
    && (bool)preg_match('/<button type="button" class="sv-tool" data-need-row data-modal="#laLedger"/', $admin->body) && (bool)preg_match('/data-need-row data-modal="#laInternal"/', $admin->body));
$admin->get($la82 . '&status=closed&q=' . rawurlencode($l82['loan_no']) . '&partial=1', ['X-Requested-With: fetch']);
Checks::true('...searched as you type (the rows only): the loan found', $admin->status === 200 && isset($rowsOf82($admin->body)[(int)$l82['id']]) && !str_contains($admin->body, '<html') && $foot82($admin->body) === 1);
// its ledgers, as the toolbar opens them
$admin->get($la82 . '&a=ledger&id=' . (int)$l82['id'], ['X-Requested-With: fetch']);
$led82 = $admin->body;
$admin->get($la82 . '&a=internal&id=' . (int)$l82['id'] . '&asof=' . $today, ['X-Requested-With: fetch']);
$int82 = $admin->body;
$admin->get($la82 . '&a=schedule&id=' . (int)$l82['id'], ['X-Requested-With: fetch']);
$sch82 = $admin->body;
Checks::true('Ledger of the closed loan: the Loan Ledger Form, the payoff, the principal balance 0.00', str_contains($led82, h($l82['loan_no'])) && str_contains($led82, 'Prin. Balance') && str_contains($led82, 'Principal balance <strong>0.00</strong>') && !$bad64($led82), substr(strip_tags($led82), 0, 300));
Checks::true('...Internal Ledger: nothing computed after the payoff, balances 0.00; View Schedule: every amortization', str_contains($int82, h($l82['loan_no'])) && !str_contains($int82, 'is-computed') && !$bad64($int82)
    && str_contains($sch82, h($l82['loan_no'])) && !$bad64($sch82), substr(strip_tags($int82), 0, 300));
$admin->get($la82 . '&a=ledger&id=' . (int)$l82['id'] . '&print=1');
Checks::true('...printed', $admin->status === 200 && str_contains($admin->body, 'Loan Ledger') && str_contains($admin->body, 'window.print()') && !$bad64($admin->body));
$admin->get($la82 . '&id=' . (int)$l82['id']);
Checks::true('the loan opened: its Loans button goes back to the Closed Loans', $admin->status === 200 && (bool)preg_match('/href="[^"]*index\.php\?p=loan\.accounts&amp;status=closed"[^>]*>(?:<i[^>]*><\/i>\s*)?Loans</', $admin->body) && !$bad64($admin->body),
    preg_match('/<a[^>]*>(?:<i[^>]*><\/i>\s*)?Loans<\/a>/', $admin->body, $mm82) ? $mm82[0] : '');
// print and Export to Excel follow the filter
$admin->get($la82 . '&status=closed&a=print');
Checks::true('Print of the Closed Loans: "Closed loans (fully paid)", the loan listed', $admin->status === 200 && str_contains($admin->body, 'Closed loans (fully paid)') && str_contains($admin->body, h($l82['loan_no'])) && !str_contains($admin->body, 'la-scope') && !$bad64($admin->body));
$admin->get($la82 . '&status=closed&a=export');
$x82 = tempnam(sys_get_temp_dir(), 'x82');
file_put_contents($x82, $admin->body);
$z82 = new ZipArchive();
$xs82 = $z82->open($x82) === true ? (string)$z82->getFromName('xl/sharedStrings.xml') . (string)$z82->getFromName('xl/worksheets/sheet1.xml') : '';
$z82->close();
@unlink($x82);
Checks::true('Export to Excel of the Closed Loans: the filter named, a Closed on column, the loan with the date it was closed', str_starts_with($admin->body, 'PK') && str_contains($xs82, 'Closed loans (fully paid)')
    && str_contains($xs82, 'Closed on') && str_contains($xs82, $l82['loan_no']) && str_contains($xs82, fdate($today)), substr($xs82, 0, 200));
// the Status box: under Open Loans, under Closed Loans, or neither
$scopes82 = [];
foreach (['past_due', 'matured', 'renewed', 'paid', 'written_off', 'cancelled', 'all'] as $st82) {
    $admin->get($la82 . '&status=' . $st82);
    $on = array_column(array_filter($on82($admin->body), fn($x) => $x[1]), 0);
    $scopes82[$st82] = ($on[0] ?? '-') . (str_contains($admin->body, 'class="collapse w-100 show" id="laFilter"') ? '+panel' : '');
}
Checks::eq('the Status box: Past due and Matured under Open Loans, Renewed and Fully paid under Closed Loans, the others under neither (the Filter panel open for each)',
    ['past_due' => 'open+panel', 'matured' => 'open+panel', 'renewed' => 'closed+panel', 'paid' => 'closed+panel', 'written_off' => '-+panel', 'cancelled' => '-+panel', 'all' => '-+panel'], $scopes82);
$admin->get($la82 . '&status=all');
Checks::eq('...Every loan: open, closed, written off and cancelled', (int)$q('SELECT COUNT(*) FROM loan_accounts'), $foot82($admin->body));
$admin->get($la82 . '&status=closed&q=' . rawurlencode('no such member 82'));
Checks::true('...a search finding nothing says so', str_contains($admin->body, 'No loan matches.'));

// ======================================================================================== final ledger integrity
Checks::section('Ledger integrity at the end');
Checks::eq('trial balance: debits = credits', 0.0, $tbDiff());
$unbalanced = (int)$q('SELECT COUNT(*) FROM (SELECT txn_id FROM journal_lines GROUP BY txn_id HAVING ABS(SUM(debit - credit)) >= 0.005) x');
Checks::eq('every document balances', 0, $unbalanced);
$dupEvents = (int)$q('SELECT COUNT(*) FROM (SELECT txn_id FROM water_postings WHERE txn_id IS NOT NULL AND txn_type <> \'void\' GROUP BY txn_id HAVING COUNT(*) > 1) x');
Checks::eq('no ledger document belongs to two water events', 0, $dupEvents);
$arCtl = $money($q("SELECT COALESCE(SUM(j.debit - j.credit), 0) FROM journal_lines j JOIN accounts a ON a.id = j.account_id WHERE a.code = '11784'"));
$arSub = 0.0;
foreach (DB::column("SELECT DISTINCT w.txn_id FROM water_postings w JOIN transactions t ON t.id = w.txn_id WHERE t.txn_type IN ('invoice', 'finance_charge') AND t.is_voided = 0 AND t.account_id = (SELECT id FROM accounts WHERE code = '11784')") as $tid) {
    $arSub += $openOf((int)$tid);
}
Checks::eq('A/R control account = open water invoices (subledger)', $money($arSub), $arCtl);
$waterOpen = 0.0;
foreach (DB::column('SELECT DISTINCT pkey FROM water_accounts WHERE pkey IN (' . implode(',', $accts) . ')') as $a) {
    $waterOpen += WaterAccounts::openBalance((int)$a)['total'];
}
Checks::eq('water records open balance = A/R subledger for the accounts used', $money($waterOpen), $money($arSub));

// ======================================================================================== report
$secs = round(microtime(true) - $started, 1);
$md = Checks::markdown('Water module end-to-end acceptance tests (HTTP)', [
    'Run' => date('Y-m-d H:i:s') . " ($secs s)", 'Server' => $base, 'Database' => DB::databaseName() . ' (fresh install + the former water database migrated with tools/migrate_water.php)',
    'Environment' => 'PHP ' . PHP_VERSION . ', ' . DB::value('SELECT VERSION()'),
]);
$out = $opts['out'] ?? (__DIR__ . '/RESULTS_E2E.md');
file_put_contents($out, $md);
$total = count(Checks::$rows);
echo "\n" . ($total - Checks::$fail) . " passed, " . Checks::$fail . " failed, $total checks ({$secs}s). Written to $out\n";
exit(Checks::$fail ? 1 : 0);
