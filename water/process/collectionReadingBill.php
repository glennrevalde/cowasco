<?php
/**
 * Collections (Cashier) > Bill this member now > Reading Entry (version 78, workbook v35).
 *
 * The member's meter reading that was not recorded is typed on the collection form and billed at once: the window
 * (common/collection-billing.js) opens with the member under collection and lists the open billing periods.
 *
 *   GET  ?action=form&member_id=        the open billing periods with the member's reading in each (none, an unposted
 *                                       one, posted, a later period read already, the period not ended yet), the one to
 *                                       bill first, the Previous Reading of each (from the last reading, or typed for the
 *                                       migration from the former system, at most twice an account), and the term the
 *                                       period's bills were posted with
 *   GET  ?action=preview&member_id=&prev=&pres=   the bill the reading makes (the account's tariff and discounts)
 *   POST action=save  member_id, period_id, reading_id (an unposted reading being billed), prev_reading,
 *                     pres_reading, billing_date, term_days, class_id, csrf_token
 *        the reading is saved as Reading Entry saves it (wr_save_draft_reading) and posted as Generate SOA / Post
 *        Billing posts it (wr_post_reading) in ONE transaction: when either is refused nothing is kept.
 *
 * It takes Collections (Cashier), the Create right on Reading Entry and the Create (or Edit) right on Generate SOA /
 * Post Billing (collection_billing_rights).
 */
require_once __DIR__ . '/../database/config.php';
require_once __DIR__ . '/accessControlHelpers.php';
require_once __DIR__ . '/organizationUnitHelpers.php';
require_once __DIR__ . '/../common/businessRequestGuard.php';
require_once __DIR__ . '/../common/collectionBillingHelpers.php';
require_once __DIR__ . '/../common/waterReadingWorkflowHelpers.php';
require_once __DIR__ . '/../common/waterReadingPostingHelpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$reply = static function (array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};

/** MM/DD/YYYY of a date or date-time */
$mdy = static fn(string $d): string => ($t = strtotime($d)) ? date('m/d/Y', $t) : $d;

/** The account's tariff is complete (a rate code, an active pipe size, valid tiers): null, or what is missing */
$setupProblem = static function (PDO $pdo, int $memberId): ?string {
    $st = $pdo->prepare('SELECT w.rc_id, w.pipe_size_id, ps.is_active FROM water_accounts w LEFT JOIN water_pipe_sizes ps ON ps.pipe_size_id = w.pipe_size_id WHERE w.pkey = ?');
    $st->execute([$memberId]);
    $a = $st->fetch(PDO::FETCH_ASSOC);
    if (!$a || (int)$a['rc_id'] <= 0) {
        return 'This account has no water rate code. Set it on Water Service Accounts first.';
    }
    if ((int)$a['pipe_size_id'] <= 0 || (int)$a['is_active'] !== 1) {
        return 'This account has no active pipe size. Set it on Water Service Accounts first.';
    }
    try {
        water_rate_validate_tiers(water_rate_get_rates_for_configuration($pdo, (int)$a['rc_id'], (int)$a['pipe_size_id']), true, false);
    } catch (Throwable $e) {
        return 'The tariff of this account cannot bill yet: ' . $e->getMessage();
    }
    return null;
};

try {
    $pdo = getDB();
    requireProcessAccess($pdo, 'water_bills_collection');
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($method === 'POST') {
        business_require_mutation($pdo, '../views/water_bills_collection.php', ['action' => 'billing', 'json' => true]);
    }
    if (empty(collection_billing_rights($pdo)['reading'])) {
        $reply(['success' => false, 'error' => 'Your role may not bill a meter reading from the cashier: it takes the Create right on Reading Entry and on Generate SOA / Post Billing (Page Access Configuration).'], 403);
    }
    $action = (string)($method === 'POST' ? ($_POST['action'] ?? 'save') : ($_GET['action'] ?? 'form'));
    $member = collection_billing_member($pdo, (int)($method === 'POST' ? ($_POST['member_id'] ?? 0) : ($_GET['member_id'] ?? 0)));
    if (!$member) {
        $reply(['success' => false, 'error' => 'Choose an active water-service account first.'], 404);
    }
    $memberId = (int)$member['pkey'];

    // ------------------------------------------------------------------ the form: the periods and the reading of each
    if ($method === 'GET' && $action === 'form') {
        $typedReady = wr_typed_previous_ready($pdo);
        $periods = $pdo->query("SELECT period_id, bp_code, start_date, end_date, status FROM bill_periods
                                 WHERE status = 'open' AND bp_code NOT LIKE 'FORMER-%'
                                 ORDER BY start_date DESC, period_id DESC LIMIT 24")->fetchAll(PDO::FETCH_ASSOC);
        $readingOf = $pdo->prepare('SELECT reading_id, prev_reading, pres_reading, consumption, amount_due, amount_paid, is_billed, is_paid, bill_lifecycle_status'
            . ($typedReady ? ', prev_reading_typed' : '') . ' FROM bill_readings WHERE member_id = ? AND period_id = ? LIMIT 1');
        $laterOf = $pdo->prepare("SELECT bp.bp_code FROM bill_readings br JOIN bill_periods bp ON bp.period_id = br.period_id
                                   WHERE br.member_id = ? AND bp.start_date > ? AND COALESCE(br.bill_lifecycle_status, 'active') <> 'deleted'
                                   ORDER BY bp.start_date LIMIT 1");
        $termOf = $pdo->prepare("SELECT term_days FROM bill_readings WHERE period_id = ? AND is_billed = 1 AND term_days > 0
                                  AND COALESCE(bill_lifecycle_status, 'active') <> 'deleted'
                                  ORDER BY billing_date DESC, reading_id DESC LIMIT 1");
        $out = [];
        $first = null;
        foreach ($periods as $p) {
            $pid = (int)$p['period_id'];
            $readingOf->execute([$memberId, $pid]);
            $r = $readingOf->fetch(PDO::FETCH_ASSOC) ?: null;
            $laterOf->execute([$memberId, $p['start_date']]);
            $later = $laterOf->fetchColumn();
            $ended = wr_period_has_ended($p);
            $mutable = $r && (int)$r['is_billed'] === 0 && (int)$r['is_paid'] === 0 && strtolower((string)($r['bill_lifecycle_status'] ?? 'active')) === 'active';
            $label = $p['bp_code'] . ' (' . date('M j', strtotime($p['start_date'])) . ' to ' . date('M j, Y', strtotime($p['end_date'])) . ')';
            if ($r && !$mutable) {
                $state = 'posted';
                $why = (float)$r['amount_due'] - (float)($r['amount_paid'] ?? 0) > 0.004
                    ? 'Already billed: its bill is in the receivables of this collection.'
                    : 'Already billed and paid.';
            } elseif ($later !== false) {
                $state = 'later';
                $why = 'A later period (' . $later . ') already has the reading of this account.';
            } elseif (!$ended) {
                $state = 'not_ended';
                $why = 'Ends on ' . $mdy((string)$p['end_date']) . ': its water bills are posted after the period ends.';
            } else {
                $state = $r ? 'draft' : 'none';
                $why = $r ? 'A reading not billed yet is on file: correct it if needed, then bill it.' : 'No reading of this account yet.';
            }
            $row = ['period_id' => $pid, 'code' => $p['bp_code'], 'label' => $label, 'end_date' => substr((string)$p['end_date'], 0, 10),
                'end_text' => $mdy((string)$p['end_date']), 'state' => $state, 'why' => $why, 'can_bill' => in_array($state, ['none', 'draft'], true)];
            if ($row['can_bill']) {
                $derived = wr_derive_previous_reading($pdo, $memberId, $p);
                $prev = wr_typed_previous_state($typedReady, (int)$derived['reading'], $r, $mutable,
                    wr_typed_previous_used($pdo, $memberId, $r ? (int)$r['reading_id'] : null));
                $termOf->execute([$pid]);
                $term = (int)($termOf->fetchColumn() ?: 0);
                $row += [
                    'reading_id' => $r ? (int)$r['reading_id'] : null,
                    'present' => $r ? (int)$r['pres_reading'] : null,
                    'prev' => $prev['previous'], 'prev_derived' => $prev['derived'], 'prev_typed' => $prev['typed'], 'prev_left' => $prev['left'],
                    'prev_editable' => $prev['editable'], 'prev_note' => $prev['note'],
                    'term_days' => $term > 0 ? $term : 15,
                    'term_note' => $term > 0 ? 'The term the bills of this period were posted with.' : 'The term Generate SOA / Post Billing starts with.',
                ];
                $first ??= $pid;
            }
            $out[] = $row;
        }
        $reply(['success' => true, 'member' => $member, 'periods' => $out, 'first' => $first, 'today' => date('Y-m-d'),
            'setup_error' => $setupProblem($pdo, $memberId)]);
    }

    // ------------------------------------------------------------------ the bill a reading makes (read only)
    if ($method === 'GET' && $action === 'preview') {
        $prev = wr_parse_whole_reading($_GET['prev'] ?? null, 'Previous reading');
        $pres = wr_parse_whole_reading($_GET['pres'] ?? null, 'Present reading');
        if ($pres < $prev) {
            $reply(['success' => false, 'error' => "The present reading ({$pres}) cannot be lower than the previous reading ({$prev})."], 422);
        }
        $d = compute_water_billing_details($pdo, $memberId, (float)($pres - $prev), false, false);
        $reply(['success' => true, 'consumption' => $pres - $prev, 'billable_m3' => (int)($d['billable_m3'] ?? 0), 'free_m3' => (int)($d['free_m3'] ?? 0),
            'base_charge' => (float)$d['base_charge'], 'discount_amount' => (float)$d['discount_amount'], 'amount_due' => (float)$d['amount_due'],
            'method' => (string)($d['billing_method_label'] ?? '')]);
    }

    // ------------------------------------------------------------------ save the reading and post it, in one transaction
    if ($method === 'POST' && $action === 'save') {
        $userId = (int)($_SESSION['user_id'] ?? 0);
        $username = (string)($_SESSION['username'] ?? $_SESSION['user_name'] ?? 'system');
        if ($userId <= 0) {
            throw new RuntimeException('Your session is missing a valid operator identifier.');
        }
        $periodId = (int)($_POST['period_id'] ?? 0);
        $readingId = isset($_POST['reading_id']) && $_POST['reading_id'] !== '' ? (int)$_POST['reading_id'] : null;
        $previous = isset($_POST['prev_reading']) && trim((string)$_POST['prev_reading']) !== '' ? (string)$_POST['prev_reading'] : null;
        $present = $_POST['pres_reading'] ?? null;
        $billingDate = trim((string)($_POST['billing_date'] ?? ''));
        $termDays = (int)($_POST['term_days'] ?? 0);
        $classId = water_required_class($_POST['class_id'] ?? null, 'the water bill');
        if ($problem = $setupProblem($pdo, $memberId)) {
            throw new InvalidArgumentException($problem);
        }

        $pdo->beginTransaction();
        $period = wr_lock_open_period($pdo, $periodId);
        $dates = wr_posting_dates($period, $billingDate, $termDays);
        $saved = wr_save_draft_reading($pdo, $period, $memberId, $present, 'INDIVIDUAL', $username, $userId, $readingId, null, $previous);
        $st = $pdo->prepare('SELECT br.*, m.status AS member_status FROM bill_readings br JOIN water_accounts m ON m.pkey = br.member_id WHERE br.reading_id = ? FOR UPDATE');
        $st->execute([(int)$saved['reading_id']]);
        $draft = $st->fetch(PDO::FETCH_ASSOC);
        if (!$draft) {
            throw new RuntimeException('The reading was not found after it was saved. Nothing was billed.');
        }
        $posted = wr_post_reading($pdo, $period, $draft, $billingDate, $termDays, $dates['due_date'], $classId, $userId,
            ['source' => 'Collections (Cashier) > Bill this member now > Reading Entry']);
        $pdo->commit();

        $reply([
            'success' => true,
            'reading_id' => (int)$saved['reading_id'],
            'period_id' => $periodId,
            'period_code' => (string)$period['bp_code'],
            'prev_reading' => (int)$saved['prev_reading'],
            'prev_reading_typed' => (bool)$saved['prev_reading_typed'],
            'pres_reading' => (int)$saved['pres_reading'],
            'consumption' => (int)$saved['consumption'],
            'amount_due' => $posted['amount_due'],
            'due_date' => $dates['due_date'],
            'message' => 'Water bill of period ' . $period['bp_code'] . ' posted: ' . number_format((int)$saved['consumption']) . ' m³ consumed'
                . ($saved['prev_reading_typed'] ? ' (the previous reading ' . (int)$saved['prev_reading'] . ' typed)' : '')
                . ', ₱' . number_format((float)$posted['amount_due'], 2) . ' due ' . $mdy($dates['due_date']) . '.'
                . ($dates['late'] ? ' The due date has passed, so the bill is due at once.' : ''),
        ]);
    }

    $reply(['success' => false, 'error' => 'Unknown action.'], 400);
} catch (Throwable $e) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    $user = $e instanceof InvalidArgumentException || $e instanceof RuntimeException || $e instanceof UserError;
    if (!$user) {
        error_log('[collectionReadingBill] ' . $e->getMessage());
    }
    $reply(['success' => false, 'error' => $user ? $e->getMessage() : 'The reading could not be billed. Try again.'], $e instanceof InvalidArgumentException ? 422 : ($user ? 409 : 500));
}
