<?php
declare(strict_types=1);

/**
 * Customers > Create Installment Invoices (version 80, workbook v37): invoices paid in equal amortizations, monthly
 * or semi-monthly over a number of months, less a downpayment, with no interest (app/Installments.php).
 *   list      the installment invoices with what is paid, the balance and what is due now
 *   new/edit  the invoice form (modules/txn/page.php) titled "New Invoice - Installment", with its installment part
 *   view      the invoice, with its plan and where it stands
 *   schedule  the amortization schedule: on the screen, printed, to Excel or saved as PDF
 *   preview   the schedule as it would be saved (View Amortization on the form), as JSON
 *   terms     the window of the Terms box (installment terms in months), as JSON
 */
require_once APP_ROOT . '/modules/txn/_common.php';
require_once __DIR__ . '/_installments.php';

$pageKey = Installments::PAGE;
$a = g('a', 'list');

if (!Installments::ready()) {
    layout_start('Installment Invoices');
    echo '<div class="alert alert-warning">Installment invoices need the database update <code>database/migrations/2027_07_11_installment_invoices.sql</code>. Back up the database, run it, then reload this page.</div>';
    layout_end();
    return;
}

// ---------------------------------------------------------------- the window of the Terms box
if ($a === 'terms') {
    TermsList::api($pageKey);
}

// ---------------------------------------------------------------- View Amortization on the form (before saving)
if ($a === 'preview') {
    $txnDate = valid_date((string)g('txn_date')) ? (string)g('txn_date') : today();
    $proposed = Installments::firstDue($txnDate, isset(Installments::MODES[(string)g('pay_mode')]) ? (string)g('pay_mode') : 'monthly');
    try {
        $months = Installments::termMonths(gint('terms_id') ?: null);
        if ($months < 1) {
            fail('Choose the terms of the installment (the number of months).');
        }
        $sch = Installments::build(to_num(g('total', '0')), to_num(g('down', '0')), $months, (string)g('pay_mode'), (string)g('first_due'), $txnDate);
        $count = $sch['count'];
        json_out(['ok' => true, 'proposed' => $proposed, 'net' => $sch['net'], 'each' => $sch['each'], 'count' => $count, 'first_due' => fdate((string)g('first_due')), 'last_due' => fdate($sch['last_due']),
            'rows' => array_map(fn($r) => ['no' => Installments::partLabel((int)$r['seq_no'], $count), 'due' => fdate($r['due_date']), 'amount' => money($r['amount'])], $sch['rows']),
            'total' => money((float)$sch['net'] + to_num(g('down', '0')))]);
    } catch (UserError $e) {
        json_out(['ok' => false, 'proposed' => $proposed, 'error' => $e->getMessage()]);
    }
}

// ---------------------------------------------------------------- view, print, void, delete... (installment invoices only)
if (in_array($a, ['view', 'print', 'void', 'delete', 'email', 'close', 'reopen', 'reissue'], true)) {
    if (!Installments::isPlan(gint('id'))) {
        // an ordinary invoice: on its own page
        redirect(url('cust.invoices', ['a' => $a, 'id' => gint('id')]));
    }
    if (txn_common_actions($pageKey, ['invoice'])) {
        return;
    }
}

// ---------------------------------------------------------------- the form
if ($a === 'new' || $a === 'edit') {
    if ($a === 'edit' && !Installments::isPlan(gint('id'))) {
        redirect(url('cust.invoices', ['a' => 'edit', 'id' => gint('id')]));
    }
    $PARAMS = ['type' => 'invoice', 'installment' => 1];
    require APP_ROOT . '/modules/txn/page.php';
    return;
}

// ---------------------------------------------------------------- the amortization schedule
if ($a === 'schedule') {
    $t = Txn::load(gint('id'));
    $plan = $t ? Installments::plan((int)$t['id']) : null;
    if (!$t || !$plan) {
        flash('warning', 'Installment invoice not found.');
        redirect(url($pageKey));
    }
    if (!Access::siteAllowed($t['site_id'] ? (int)$t['site_id'] : null)) {
        Access::denyPage($pageKey, 'open an invoice of another site on');
    }
    $asOf = gdate('asof', today());
    $st = Installments::status($t, $asOf);
    $customer = entity_name($t);
    $format = (string)g('format');
    $title = 'Amortization Schedule';
    $sub = Txn::ref($t) . ', ' . $customer;
    $figs = [
        'Customer' => $customer, 'Invoice' => $t['txn_no'] . ', ' . fdate($t['txn_date']),
        'Amount' => money($t['total']), 'Less: Downpayment' => money($plan['downpayment']) . (Installments::downState($plan)['unpaid'] ? ' (not yet received)' : ''),
        'Net Amount for Installment' => money(r2((float)$t['total'] - (float)$plan['downpayment'])),
        'Terms' => ($plan['terms_name'] ?: $plan['months'] . ' Months') . ', ' . Installments::modeLabel((string)$plan['pay_mode']),
        Installments::dueLabel((string)$plan['pay_mode']) => money($plan['installment_amount']),
        'First / last due' => fdate($plan['first_due']) . ' to ' . fdate((string)$t['due_date']),
        'Penalty' => (float)$plan['penalty_rate'] > 0 ? rtrim(rtrim(number_format((float)$plan['penalty_rate'], 4, '.', ''), '0'), '.') . '% a month' . ((int)$plan['penalty_grace_days'] > 0 ? ' after ' . (int)$plan['penalty_grace_days'] . ' days' : '') : 'None',
        'As of' => fdate($asOf) . ': paid ' . money($st['paid']) . ', balance ' . money($st['balance']) . ', due now ' . money($st['due_now']),
    ];
    if (in_array($format, ['xlsx', 'pdf'], true)) {
        Access::require($pageKey, 'print');
        Audit::log('export', 'cust', 'transaction', (int)$t['id'], Txn::ref($t), ['page_key' => $pageKey, 'reason' => 'Amortization schedule (' . strtoupper($format) . ')']);
        $company = (string)Settings::get('company_name');
        if ($format === 'xlsx') {
            $sheet = [[$company], [$title . ': ' . $sub]];
            foreach ($figs as $k => $v) {
                $sheet[] = [$k, html_entity_decode(strip_tags((string)$v), ENT_QUOTES | ENT_HTML5, 'UTF-8')];
            }
            $sheet[] = [];
            $head = count($sheet);
            $sheet[] = ['No.', 'Due date', 'Amount due', 'Paid', 'Balance', 'Status'];
            $tot = [0.0, 0.0, 0.0];
            foreach ($st['rows'] as $r) {
                $sheet[] = [Installments::partLabel((int)$r['seq_no'], $st['count']), $r['due_date'], r2($r['amount']), r2($r['paid']), r2($r['open']), Installments::statusLabel((string)$r['status'])];
                $tot[0] += $r['amount'];
                $tot[1] += $r['paid'];
                $tot[2] += $r['open'];
            }
            $sheet[] = ['Total', '', r2($tot[0]), r2($tot[1]), r2($tot[2]), ''];
            (new Xlsx())->sheet('Amortization', $sheet, [0, 1, $head, count($sheet) - 1], [2, 3, 4], [0])
                ->download('amortization_' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$t['txn_no']));
        }
        $rows = [];
        $tot = ['amount' => 0.0, 'paid' => 0.0, 'open' => 0.0];
        foreach ($st['rows'] as $r) {
            $rows[] = ['no' => Installments::partLabel((int)$r['seq_no'], $st['count']), 'due' => fdate($r['due_date']), 'amount' => $r['amount'],
                'paid' => $r['paid'] > 0 ? $r['paid'] : '', 'open' => $r['open'] > 0 ? $r['open'] : '', 'status' => Installments::statusLabel((string)$r['status'])];
            foreach ($tot as $k => $v) {
                $tot[$k] += $r[$k];
            }
        }
        $lines = [];
        foreach ($figs as $k => $v) {
            $lines[] = $k . ': ' . html_entity_decode(strip_tags((string)$v), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        ReportPdf::send('amortization_' . preg_replace('/[^A-Za-z0-9_-]/', '_', (string)$t['txn_no']) . '.pdf',
            ['company' => $company, 'title' => $title, 'subtitle' => $sub, 'lines' => $lines, 'printed' => 'Printed ' . date('M j, Y g:i A') . ' by ' . (Auth::user()['username'] ?? '')],
            [['key' => 'no', 'label' => 'No.'], ['key' => 'due', 'label' => 'Due date'], ['key' => 'amount', 'label' => 'Amount due', 'type' => 'money'],
             ['key' => 'paid', 'label' => 'Paid', 'type' => 'money'], ['key' => 'open', 'label' => 'Balance', 'type' => 'money'], ['key' => 'status', 'label' => 'Status']],
            $rows, ['no' => 'Total', 'due' => '', 'amount' => r2($tot['amount']), 'paid' => r2($tot['paid']), 'open' => r2($tot['open']), 'status' => ''],
            ['paper' => 'letter', 'orientation' => 'portrait']);
    }
    $print = $format === 'print';
    if ($print) {
        Access::require($pageKey, 'print');
        Audit::log('print', 'cust', 'transaction', (int)$t['id'], Txn::ref($t), ['page_key' => $pageKey, 'reason' => 'Amortization schedule']);
    }
    $actions = $print ? '' : implode(' ', array_filter([
        btn_link(Txn::url($t), 'Back to the invoice', 'btn-outline-secondary', 'arrow-left'),
        Access::can($pageKey, 'print') ? btn_link(url($pageKey, ['a' => 'schedule', 'id' => $t['id'], 'format' => 'print', 'asof' => $asOf]), 'Print', 'btn-outline-secondary', 'printer') : '',
        Access::can($pageKey, 'print') ? btn_link(url($pageKey, ['a' => 'schedule', 'id' => $t['id'], 'format' => 'xlsx', 'asof' => $asOf]), 'Export to Excel', 'btn-outline-success', 'file-earmark-spreadsheet') : '',
        Access::can($pageKey, 'print') ? btn_link(url($pageKey, ['a' => 'schedule', 'id' => $t['id'], 'format' => 'pdf', 'asof' => $asOf]), 'Save as PDF', 'btn-outline-danger', 'file-earmark-pdf') : '',
    ]));
    layout_start($title . ' ' . $t['txn_no'], $print ? ['bare' => true, 'no_title' => true] : ['actions' => $actions]);
    ?>
    <div class="ins-schedule<?= $print ? ' is-print' : '' ?>">
      <?php if ($print): ?>
        <div class="ins-print-head">
          <div class="fw-bold"><?= h((string)Settings::get('company_name')) ?></div>
          <div class="small"><?= h((string)Settings::get('company_address')) ?></div>
          <h1><?= h($title) ?></h1>
          <div><?= h($sub) ?></div>
        </div>
      <?php else: ?>
        <form method="get" class="row g-2 align-items-end mb-3 filters">
          <input type="hidden" name="p" value="<?= h($pageKey) ?>"><input type="hidden" name="a" value="schedule"><input type="hidden" name="id" value="<?= (int)$t['id'] ?>">
          <div class="col-auto"><label class="form-label" for="insAsOf">Where it stands as of</label><input class="form-control form-control-sm" type="date" id="insAsOf" name="asof" value="<?= h($asOf) ?>"></div>
          <div class="col-auto"><button class="btn btn-sm btn-secondary">Show</button></div>
        </form>
      <?php endif; ?>
      <div class="card mb-3"><div class="card-body">
        <div class="ins-facts">
          <?php foreach ($figs as $k => $v): ?>
            <div class="<?= in_array($k, ['Net Amount for Installment', Installments::dueLabel((string)$plan['pay_mode'])], true) ? 'is-key' : ($k === 'As of' ? 'is-wide' : '') ?>"><span><?= h($k) ?></span><strong><?= h((string)$v) ?></strong></div>
          <?php endforeach; ?>
        </div>
      </div></div>
      <div class="card"><?= installment_schedule_table($st) ?></div>
      <?php if ($print): ?>
        <div class="ins-print-foot small">Printed <?= h(date('M j, Y g:i A')) ?> by <?= h((string)(Auth::user()['username'] ?? '')) ?></div>
        <script>window.addEventListener('load', () => setTimeout(() => window.print(), 150));</script>
      <?php endif; ?>
    </div>
    <?php
    layout_end();
    return;
}

// ---------------------------------------------------------------- the list
$status = in_array(g('status'), ['open', 'overdue', 'paid', 'void', 'all'], true) ? g('status') : 'open';
$q = trim((string)g('q'));
$cust = gint('customer_id');
$where = ['1 = 1'];
$params = [];
if ($cust) {
    $where[] = '(t.customer_id = :c OR c.parent_id = :c)';
    $params['c'] = $cust;
}
if ($q !== '') {
    $where[] = '(t.txn_no LIKE :q OR c.name LIKE :q OR t.memo LIKE :q OR t.ref_no LIKE :q)';
    $params['q'] = '%' . $q . '%';
}
if ($status === 'void') {
    $where[] = 't.is_voided = 1';
} elseif ($status !== 'all') {
    $where[] = 't.is_voided = 0';
    $where[] = $status === 'paid' ? "t.status = 'paid'" : "t.status IN ('open','partial')";
}
$limit = 500;
$docs = DB::all('SELECT t.*, c.name AS customer, p.name AS parent, ip.downpayment, ip.months, ip.pay_mode, ip.installment_amount, ip.installments, tm.name AS terms_name
                   FROM transactions t JOIN installment_plans ip ON ip.txn_id = t.id JOIN customers c ON c.id = t.customer_id
                   LEFT JOIN customers p ON p.id = c.parent_id LEFT JOIN terms tm ON tm.id = ip.terms_id
                  WHERE ' . implode(' AND ', $where) . " ORDER BY t.txn_date DESC, t.id DESC LIMIT $limit", $params);
$rows = [];
$tot = ['total' => 0.0, 'down' => 0.0, 'paid' => 0.0, 'balance' => 0.0, 'due' => 0.0];
foreach ($docs as $d) {
    $st = Installments::status($d);
    if ($status === 'overdue' && $st['overdue'] <= 0) {
        continue;
    }
    $rows[] = [$d, $st];
    $tot['total'] += (float)$d['total'];
    $tot['down'] += (float)$d['downpayment'];
    $tot['paid'] += $st['paid'];
    $tot['balance'] += $st['balance'];
    $tot['due'] += $st['due_now'];
}
$new = Access::can($pageKey, 'create') ? btn_link(url($pageKey, ['a' => 'new']), 'New installment invoice', 'btn-primary', 'plus-lg') : '';
$aging = Access::page('rpt.ar_aging_detail') ? btn_link(url('rpt.ar_aging_detail'), 'A/R Aging', 'btn-outline-secondary', 'hourglass-split') : '';
layout_start('Installment Invoices', ['actions' => trim($new . ' ' . $aging)]);
?>
<form method="get" class="row g-2 align-items-end mb-3 filters ins-filters">
  <input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <div class="col-6 col-md-auto"><label class="form-label" for="insSt">Show</label>
    <select class="form-select form-select-sm" id="insSt" name="status" onchange="this.form.submit()">
      <?= options(['open' => 'With a balance', 'overdue' => 'With amortizations overdue', 'paid' => 'Fully paid', 'void' => 'Void', 'all' => 'All'], $status) ?>
    </select></div>
  <div class="col-6 col-md-3"><label class="form-label" for="insCust">Customer</label>
    <select class="form-select form-select-sm" id="insCust" name="customer_id" data-combo onchange="this.form.submit()"><?= options(Lookup::customerOptions(), $cust ?: null, 'All customers') ?></select></div>
  <div class="col-8 col-md-3"><label class="form-label" for="insQ">Search</label><input class="form-control form-control-sm" id="insQ" name="q" value="<?= h($q) ?>" placeholder="Number, customer, memo"></div>
  <div class="col-4 col-md-auto d-flex gap-2"><button class="btn btn-sm btn-secondary">Show</button><?php if ($q !== '' || $cust || $status !== 'open'): ?><a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey)) ?>">Clear</a><?php endif; ?></div>
</form>

<div class="card">
  <div class="table-responsive"><table class="table table-sm table-hover mb-0 ins-list">
    <thead><tr><th>Number / date</th><th>Customer / terms</th><th class="num">Amount</th><th class="num">Downpayment</th><th class="num">Payment due</th><th class="num">Paid</th><th class="num">Balance</th><th class="num">Due now</th><th>Next due</th></tr></thead>
    <tbody>
    <?php if (!$rows): ?><tr><td colspan="9" class="text-center text-muted py-4">No installment invoices<?= $status === 'open' ? ' with a balance' : '' ?>.<?= Access::can($pageKey, 'create') ? ' ' . '<a href="' . h(url($pageKey, ['a' => 'new'])) . '">Create one</a>.' : '' ?></td></tr><?php endif; ?>
    <?php foreach ($rows as [$d, $st]): $void = (int)$d['is_voided'] === 1; ?>
      <tr class="<?= $void ? 'text-muted' : '' ?>">
        <td data-label="Number" class="ins-no"><?= Txn::link($d) ?><?= $void ? ' <span class="small">(void)</span>' : '' ?><span class="ins-meta"><?= h(fdate($d['txn_date'])) ?></span></td>
        <td data-label="Customer" class="ins-who"><?= h($d['parent'] ? $d['parent'] . ':' . $d['customer'] : $d['customer']) ?><span class="ins-meta"><?= h(($d['terms_name'] ?: $d['months'] . ' Months') . ', ' . Installments::modeLabel((string)$d['pay_mode'])) ?></span></td>
        <td class="num" data-label="Amount"><?= money($d['total']) ?></td>
        <td class="num" data-label="Downpayment"><?= (float)$d['downpayment'] > 0 ? money($d['downpayment']) : '' ?></td>
        <td class="num" data-label="Payment due"><?= money($d['installment_amount']) ?></td>
        <td class="num" data-label="Paid"><?= money($st['paid']) ?></td>
        <td class="num fw-semibold" data-label="Balance"><?= money($st['balance']) ?></td>
        <td class="num <?= $st['overdue'] > 0 ? 'text-danger fw-semibold' : '' ?>" data-label="Due now"><?php if ($st['due_now'] > 0): ?><span><?= money($st['due_now']) ?><?= $st['overdue_count'] > 0 ? '<span class="d-block small">' . (int)$st['overdue_count'] . ' overdue</span>' : '' ?></span><?php endif; ?></td>
        <td data-label="Next due"><span><?= $st['next'] ? h(fdate($st['next']['due_date'])) . '<span class="d-block small text-muted">' . money($st['next']['open']) . '</span>' : '' ?>
          <span class="d-block small"><a href="<?= h(url($pageKey, ['a' => 'schedule', 'id' => $d['id']])) ?>">Schedule</a></span></span></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
    <?php if ($rows): ?>
    <tfoot><tr class="fw-semibold"><td colspan="2"><?= count($rows) ?> invoice<?= count($rows) === 1 ? '' : 's' ?><?= count($docs) >= $limit ? ' (the latest ' . $limit . ')' : '' ?></td>
      <td class="num" data-label="Amount"><?= money($tot['total']) ?></td><td class="num" data-label="Downpayment"><?= money($tot['down']) ?></td><td></td>
      <td class="num" data-label="Paid"><?= money($tot['paid']) ?></td><td class="num" data-label="Balance"><?= money($tot['balance']) ?></td><td class="num" data-label="Due now"><?= money($tot['due']) ?></td><td></td></tr></tfoot>
    <?php endif; ?>
  </table></div>
</div>
<p class="small text-muted mt-2">An installment invoice is an invoice: it is collected in Receive Payments or at the Point of Sale, where its due shows, and it is on the customer's balance and statements. Its A/R aging follows the amortization schedule.</p>
<?php
layout_end();
