<?php
declare(strict_types=1);

/**
 * Installment invoices (version 80): what the invoice view, the form and the schedule page show of a plan.
 * See app/Installments.php.
 */

/** The figures of the plan as the workbook lays them out: Amount, Less: Downpayment, Net Amount for Installment, Terms, Payment Due */
function installment_figures(array $t, array $plan): array
{
    $net = r2((float)$t['total'] - (float)$plan['downpayment']);
    return [
        'Amount' => money($t['total']),
        'Less: Downpayment' => money($plan['downpayment']),
        'Net Amount for Installment' => money($net),
        'Terms' => h(($plan['terms_name'] ?: $plan['months'] . ' Months') . ', ' . Installments::modeLabel((string)$plan['pay_mode'])),
        Installments::dueLabel((string)$plan['pay_mode']) => money($plan['installment_amount']),
    ];
}

/** The card on the invoice: the plan, where it stands, and the amortization schedule */
function installment_card(array $t): string
{
    $plan = Installments::plan((int)$t['id']);
    if (!$plan) {
        return '';
    }
    $st = Installments::status($t);
    $pageKey = Installments::PAGE;
    $ds = Installments::downState($plan);
    $down = $ds['locked'] ? '<div class="small text-muted fw-normal">' . Txn::link($ds['txn'], Txn::ref($ds['txn'])) . '</div>'
        : ($ds['unpaid'] ? '<div class="small text-danger fw-normal">Not yet received</div>' : '');
    ob_start();
    ?>
    <div class="card mb-3 ins-card"><div class="card-header d-flex flex-wrap align-items-center justify-content-between gap-2">
      <span class="fw-semibold"><i class="bi bi-calendar2-week"></i> Installment</span>
      <span class="d-flex flex-wrap gap-2">
        <a class="btn btn-sm btn-primary" href="<?= h(url($pageKey, ['a' => 'schedule', 'id' => $t['id']])) ?>"><i class="bi bi-table"></i> View Amortization</a>
        <?php if (Access::can($pageKey, 'print')): ?>
        <a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey, ['a' => 'schedule', 'id' => $t['id'], 'format' => 'xlsx'])) ?>"><i class="bi bi-file-earmark-spreadsheet"></i> Excel</a>
        <a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey, ['a' => 'schedule', 'id' => $t['id'], 'format' => 'pdf'])) ?>"><i class="bi bi-file-earmark-pdf"></i> PDF</a>
        <?php endif; ?>
      </span></div>
      <div class="card-body">
        <div class="row g-3">
          <div class="col-xxl-6">
            <table class="table table-sm ins-figures mb-0">
            <?php $i = 0; foreach (installment_figures($t, $plan) as $k => $v): $i++; ?>
              <tr class="<?= $k === 'Net Amount for Installment' ? 'ins-net' : '' ?>"><td><?= h($k) ?></td><td class="num"><?= $v ?><?= $k === 'Less: Downpayment' ? $down : '' ?></td></tr>
            <?php endforeach; ?>
            </table>
          </div>
          <div class="col-xxl-6">
            <div class="ins-standing">
              <div><span>Paid</span><strong><?= money($st['paid']) ?></strong></div>
              <div><span>Balance</span><strong><?= money($st['balance']) ?></strong></div>
              <div class="<?= $st['overdue'] > 0 ? 'is-late' : '' ?>"><span>Due now</span><strong><?= money($st['due_now']) ?></strong></div>
              <div><span>Amortizations paid</span><strong><?= (int)$st['paid_count'] ?> of <?= (int)$st['count'] ?></strong></div>
            </div>
            <p class="small text-muted mt-2 mb-0"><?= h(Installments::duesText($st)) ?>
              <?= (float)$plan['penalty_rate'] > 0 ? ' A late amortization is charged a penalty of ' . h(rtrim(rtrim(number_format((float)$plan['penalty_rate'], 4, '.', ''), '0'), '.')) . '% a month' . ((int)$plan['penalty_grace_days'] > 0 ? ' after ' . (int)$plan['penalty_grace_days'] . ' days of grace' : '') . ' (Assess Finance Charges).' : ' No penalty on late amortizations.' ?></p>
          </div>
        </div>
      </div>
    </div>
    <?php
    return (string)ob_get_clean();
}

/** The amortization schedule: no., due date, amount, paid, balance, status */
function installment_schedule_table(array $st, bool $withStatus = true): string
{
    ob_start();
    ?>
    <div class="table-responsive ins-sched-wrap"><table class="table table-sm table-hover mb-0 ins-sched">
      <thead><tr><th>No.</th><th>Due date</th><th class="num">Amount due</th><th class="num">Paid</th><th class="num">Balance</th><?php if ($withStatus): ?><th>Status</th><?php endif; ?></tr></thead>
      <tbody>
      <?php $tot = ['amount' => 0.0, 'paid' => 0.0, 'open' => 0.0]; foreach ($st['rows'] as $r): foreach ($tot as $k => $v) { $tot[$k] += $r[$k]; } ?>
        <tr class="ins-<?= h($r['status'] ?? '') ?>">
          <td data-label="No." class="ins-no"><?= h(Installments::partLabel((int)$r['seq_no'], (int)$st['count'])) ?></td>
          <td data-label="Due date"><?= h(fdate($r['due_date'])) ?></td>
          <td class="num" data-label="Amount due"><?= money($r['amount']) ?></td>
          <td class="num" data-label="Paid"><?= $r['paid'] > 0 ? money($r['paid']) : '' ?></td>
          <td class="num fw-semibold" data-label="Balance"><?= $r['open'] > 0 ? money($r['open']) : '' ?></td>
          <?php if ($withStatus): ?><td data-label="Status" class="ins-st"><?= h(Installments::statusLabel((string)($r['status'] ?? ''))) ?></td><?php endif; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
      <tfoot><tr class="fw-semibold"><td colspan="2" class="ins-tot">Total</td><td class="num" data-label="Amount due"><?= money($tot['amount']) ?></td><td class="num" data-label="Paid"><?= money($tot['paid']) ?></td><td class="num" data-label="Balance"><?= money($tot['open']) ?></td><?php if ($withStatus): ?><td></td><?php endif; ?></tr></tfoot>
    </table></div>
    <?php
    return (string)ob_get_clean();
}

/**
 * The installment part of the invoice form: terms (months), mode of payment, first due date, the downpayment (none,
 * received now, or a payment already received) and the penalty; the figures update as the items are entered, and
 * View Amortization shows the schedule before saving.
 */
function installment_form_card(?array $t, ?array $rec, ?int $customerId, string $pageKey): string
{
    $plan = $t ? Installments::plan((int)$t['id']) : null;
    $mode = (string)fv('pay_mode', $plan, 'monthly');
    $txnDate = (string)fv('txn_date', $rec, today());
    $firstDue = (string)fv('first_due', $plan, Installments::firstDue($txnDate, $mode));
    $termsId = fv('terms_id', $plan, $plan['terms_id'] ?? '');
    $credits = $customerId ? Installments::creditsFor($customerId) : [];
    // the downpayment is fixed while its payment is applied to the invoice; once that payment is deleted, voided or
    // no longer applied, it is edited here again (version 81), kept as it is unless something else is chosen
    $down = Installments::downState($plan);
    $downDone = $down['locked'];
    $howOptions = ['none' => 'No downpayment', 'receive' => 'Received now'] + ($credits ? ['apply' => 'From a payment already received'] : [])
        + ($down['unpaid'] ? ['later' => 'Not received yet'] : []);
    $howDefault = $down['unpaid'] ? 'later' : 'none';
    $amountDefault = $down['unpaid'] ? number_format((float)$plan['downpayment'], 2, '.', '') : '';
    $creditOptions = [];
    $creditLeft = [];
    foreach ($credits as $id => $c) {
        $creditOptions[$id] = $c['ref'] . ', ' . fdate($c['date']) . ', not applied ' . money($c['left']);
        $creditLeft[$id] = number_format($c['left'], 2, '.', '');
    }
    ob_start();
    ?>
    <div class="card mb-3 ins-form" id="insForm" data-preview="<?= h(url($pageKey, ['a' => 'preview'])) ?>" data-edit="<?= $plan || is_post() ? '1' : '0' ?>">
      <div class="card-header fw-semibold"><i class="bi bi-calendar2-week"></i> Installment</div>
      <div class="card-body">
        <div class="row g-3">
          <div class="col-lg-7">
            <div class="row g-2">
              <?= TermsList::field($pageKey, 'months', Installments::terms($termsId ? (int)$termsId : null), $termsId, 'Terms (in months)', 'col-sm-6 col-md-4', 'insTerms', true) ?>
              <?= select_field('pay_mode', 'Mode of Payment', Installments::MODES, $mode, ['class' => 'col-sm-6 col-md-4', 'extra' => 'id="insMode" required']) ?>
              <?= input_field('first_due', 'First due date', $firstDue, ['type' => 'date', 'class' => 'col-sm-6 col-md-4', 'required' => true, 'extra' => 'id="insFirst"']) ?>
              <div class="col-12 ins-down">
                <div class="ins-sub">Downpayment</div>
                <?php if ($downDone): ?>
                  <div class="small ins-down-fixed">
                    <strong><?= money($plan['downpayment']) ?></strong>, paid by <?= Txn::link($down['txn']) ?>.
                    It is a payment applied to this invoice: it is changed in Receive Payments. When that payment is deleted, the downpayment is edited here again.
                  </div>
                  <input type="hidden" id="insDownFixed" value="<?= h(number_format((float)$plan['downpayment'], 2, '.', '')) ?>">
                  <input type="hidden" name="down_how" value="keep">
                <?php else: ?>
                <?php if ($down['unpaid']): ?>
                  <div class="alert alert-warning small py-2 mb-2 ins-down-open"><i class="bi bi-exclamation-triangle"></i>
                    The downpayment of <strong><?= money($plan['downpayment']) ?></strong> is not paid. <?= h($down['why']) ?>
                    Enter it again below, or choose "No downpayment".</div>
                <?php endif; ?>
                <div class="row g-2">
                  <?= select_field('down_how', 'How', $howOptions, fv('down_how', null, $howDefault), ['class' => 'col-sm-6 col-md-4', 'extra' => 'id="insDownHow"']) ?>
                  <?= input_field('down_amount', 'Amount', fv('down_amount', null, $amountDefault), ['class' => 'col-sm-6 col-md-3', 'extra' => 'id="insDown" inputmode="decimal" autocomplete="off" data-ins-down']) ?>
                  <div class="col-12" data-ins-show="receive"><div class="row g-2">
                    <?= select_field('down_method_id', 'Payment method', Lookup::paymentMethods(), fv('down_method_id', null, ''), ['blank' => '', 'class' => 'col-sm-6 col-md-4']) ?>
                    <?= input_field('down_ref_no', 'Check / reference no.', fv('down_ref_no', null, ''), ['class' => 'col-sm-6 col-md-3']) ?>
                    <?= select_field('down_account_id', 'Deposit to', Accts::depositTo(), fv('down_account_id', null, Accts::get('undeposited_funds')), ['class' => 'col-sm-12 col-md-5']) ?>
                    <div class="col-12 small text-muted">Saved as a customer payment (Receive Payments), dated the invoice date, applied to this invoice.</div>
                  </div></div>
                  <div class="col-12 small text-muted" data-ins-show="later">It stays on the schedule, due on the invoice date. What the customer pays in Receive Payments or at the Point of Sale goes to it first.</div>
                  <div class="col-12" data-ins-show="apply"><div class="row g-2">
                    <?= select_field('down_payment_id', 'Payment received', $creditOptions, fv('down_payment_id', null, ''), ['blank' => '— choose —', 'class' => 'col-md-8', 'extra' => 'id="insDownPay" data-left="' . h(json_encode((object)$creditLeft)) . '"']) ?>
                    <div class="col-12 small text-muted">A payment of this customer received through Receive Payments and not yet applied: the amount is applied to this invoice as its downpayment.</div>
                  </div></div>
                </div>
                <?php endif; ?>
              </div>
              <div class="col-12 ins-pen">
                <div class="ins-sub">Penalty on late amortizations <span class="fw-normal text-muted">(optional)</span></div>
                <div class="row g-2">
                  <?= input_field('penalty_rate', 'Penalty % a month', fv('penalty_rate', $plan ? ['penalty_rate' => rtrim(rtrim((string)$plan['penalty_rate'], '0'), '.')] : null, '0'), ['class' => 'col-6 col-md-4', 'extra' => 'inputmode="decimal"']) ?>
                  <?= input_field('penalty_grace_days', 'Grace days', fv('penalty_grace_days', $plan, '0'), ['class' => 'col-6 col-md-3', 'extra' => 'inputmode="numeric"']) ?>
                  <div class="col-md-5 small text-muted d-flex align-items-end">On what is left of a late amortization, counted from its due date once it is more than the grace days late. Charged with Assess Finance Charges.</div>
                </div>
              </div>
            </div>
          </div>
          <div class="col-lg-5">
            <table class="table table-sm ins-figures mb-2" aria-live="polite">
              <tr><td>Amount</td><td class="num" data-ins="total">0.00</td></tr>
              <tr><td>Less: Downpayment</td><td class="num" data-ins="down">0.00</td></tr>
              <tr class="ins-net"><td>Net Amount for Installment</td><td class="num" data-ins="net">0.00</td></tr>
              <tr><td>Terms</td><td class="num" data-ins="terms"></td></tr>
              <tr class="ins-pay"><td data-ins="due-label">Monthly Payment Due</td><td class="num" data-ins="each">0.00</td></tr>
            </table>
            <div class="small text-muted mb-2" data-ins="note"></div>
            <button type="button" class="btn btn-sm btn-outline-primary w-100" id="insView"><i class="bi bi-table"></i> View Amortization</button>
          </div>
        </div>
      </div>
    </div>
    <div class="modal fade" id="insModal" tabindex="-1" aria-labelledby="insModalT"><div class="modal-dialog modal-lg modal-dialog-scrollable modal-fullscreen-sm-down"><div class="modal-content">
      <div class="modal-header"><h5 class="modal-title" id="insModalT">Amortization schedule</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body" id="insModalBody"></div>
      <div class="modal-footer"><span class="small text-muted me-auto">As it will be saved. After saving, the schedule prints, and goes to Excel or PDF, from the invoice.</span><button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal">Close</button></div>
    </div></div></div>
    <?php
    return (string)ob_get_clean();
}
