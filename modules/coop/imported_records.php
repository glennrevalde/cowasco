<?php
declare(strict_types=1);

/**
 * Members & Others > Imported Records (version 67): the savings balances, loans, time deposits and water bill balances
 * the imports brought over (Opening Balances Import, Import Savings, Import Loans, Import Time Deposits, Upload Bill
 * Balances, Consolidated Import), and only those, listed by kind with what can still be corrected, corrected or deleted
 * in a window, each correction kept with its reason (app/ImportedRecords.php). Correcting takes the Edit right on the
 * page (adding past due interest or penalties to a loan too), deleting the Delete right.
 * Version 68: each kind's list by the import that brought it (a tab for each: Consolidated Import, the kind's own import
 * page, Opening Balances Import) and by its product: the savings, loan or time deposit product, or the bill code of a
 * water bill (found by its code or its name).
 */
require_once __DIR__ . '/_coop.php';
$pageKey = ImportedRecords::PAGE;
$ready = ImportedRecords::ready();
$canEdit = Access::can($pageKey, 'edit');
$canDelete = Access::can($pageKey, 'delete');
$kinds = ImportedRecords::KINDS;

/** The JSON answer of an action; a problem the user can correct comes back as its message */
$json = function (callable $fn): never {
    try {
        json_out($fn());
    } catch (UserError $e) {
        if (DB::inTransaction()) {
            DB::rollBack();
        }
        json_out(['error' => $e->getMessage()], 422);
    }
};

/** A record as the window shows it */
$recordOf = function (string $kind, int $id): array {
    $money = fn($v) => Dec::money($v ?? '0');
    switch ($kind) {
        case 'savings':
            $s = ImportedRecords::savings($id);
            if (!$s || (int)$s['is_voided'] === 1) {
                fail('That imported savings balance is no longer on file.');
            }
            return ['kind' => 'savings', 'id' => $id, 'title' => 'Savings balance of account ' . $s['account_no'], 'member' => $s['full_name'], 'member_no' => $s['member_no'],
                'account_no' => $s['account_no'], 'product' => $s['product_name'], 'cut_off' => fdate($s['cut_off']), 'source' => $s['source'], 'file' => $s['file'], 'batch' => $s['batch'],
                'amount' => Dec::fix($s['amount']), 'amount_text' => $money($s['amount']), 'balance' => $money($s['account_balance']), 'lock' => $s['lock']];
        case 'td':
            $t = ImportedRecords::td($id);
            if (!$t || $t['status'] === 'cancelled') {
                fail('That imported time deposit is no longer on file.');
            }
            return ['kind' => 'td', 'id' => $id, 'title' => 'Time deposit ' . $t['certificate_no'], 'member' => $t['full_name'], 'member_no' => $t['member_no'], 'member_id' => (int)$t['member_id'],
                'certificate' => $t['certificate_no'], 'account_no' => $t['account_no'], 'product' => $t['product_name'], 'cut_off' => fdate($t['cut_off']), 'placed' => fdate($t['placement_date']),
                'source' => $t['source'], 'file' => $t['file'], 'batch' => $t['batch'], 'principal' => Dec::fix($t['principal']), 'accrued' => $t['import_accrued'],
                'term' => (string)($t['term_label'] ?: $t['term_days'] . ' days'), 'term_days' => (int)$t['term_days'], 'rate' => rtrim(rtrim(Dec::fix($t['rate'], 4), '0'), '.'),
                'maturity' => fdate($t['maturity_date']), 'maturity_value' => $money($t['maturity_value']), 'lock' => $t['lock']];
        case 'loans':
            $l = ImportedRecords::loan($id);
            if (!$l || $l['status'] === 'cancelled') {
                fail('That imported loan is no longer on file.');
            }
            $sched = array_map(fn($s) => ['no' => (int)$s['inst_no'], 'due' => fdate($s['due_date']), 'principal' => $money($s['principal']), 'interest' => $money($s['interest']),
                'paid' => Dec::isPos(Dec::add($s['principal_paid'], $s['interest_paid'], 2)) ? $money(Dec::add($s['principal_paid'], $s['interest_paid'], 2)) : '', 'is_paid' => (int)$s['is_paid'] === 1],
                Loans::scheduleRows($id));
            $charges = array_map(fn($c) => ['id' => (int)$c['id'], 'kind' => $c['kind'] === 'pastdue' ? 'Past due interest' : 'Penalties', 'date' => fdate($c['txn_date']),
                'amount' => $money($c['kind'] === 'pastdue' ? $c['interest_dr'] : $c['penalty_dr']), 'reason' => (string)$c['reason'], 'by' => (string)$c['added_by']], ImportedRecords::loanCharges($id));
            return ['kind' => 'loans', 'id' => $id, 'title' => 'Loan ' . $l['loan_no'], 'member' => $l['full_name'], 'member_no' => $l['member_no'], 'loan_no' => $l['loan_no'], 'product' => $l['product_name'],
                'origin' => $l['origin'], 'cut_off' => fdate($l['cut_off']), 'cut_off_iso' => $l['cut_off'], 'today' => today(), 'source' => $l['source'], 'file' => $l['file'], 'batch' => $l['batch'],
                'terms' => ImportedRecords::loanTerms($l), 'balances' => ['principal' => $money($l['principal_balance']), 'interest' => $money($l['interest_balance']), 'penalty' => $money($l['penalty_balance'])],
                'status' => $l['status'], 'maturity' => fdate($l['due_date']), 'schedule' => $sched, 'charges' => $charges, 'lock' => $l['lock'], 'charge_lock' => ImportedRecords::chargeLock($l),
                'modes' => array_map(fn($m) => $m[0], Coop::MODES), 'amorts' => LoanImport::AMORT];
        case 'water':
            $b = ImportedRecords::bill($id);
            if (!$b || $b['deleted']) {
                fail('That uploaded bill balance is no longer on file.');
            }
            return ['kind' => 'water', 'id' => $id, 'title' => $b['type_label'] . ' bill ' . $b['bill_no'], 'type' => $b['billing_type'], 'type_label' => $b['type_label'], 'code' => (string)$b['bill_code'],
                'code_name' => trim((string)($b['bill_name'] ?? '')),
                'bill_no' => $b['bill_no'], 'member' => $b['name'], 'account' => $b['account'], 'bill_date' => fdate($b['bill_date']), 'upload' => $b['upload_no'] . ', line ' . $b['line_no'],
                'source' => $b['source'], 'file' => $b['file'], 'batch' => $b['batch'], 'amount' => $b['amount_now'], 'amount_text' => $money($b['amount_now']),
                'schedule' => array_map(fn($s) => ['due' => fdate($s['due_date']), 'amount' => $money($s['amount'])], $b['schedule'] ?? []), 'sc_account' => (string)($b['sc_account_no'] ?? ''),
                'lock' => $b['lock']];
    }
    fail('Unknown kind of record.');
};

// ------------------------------------------------------------------ the actions of the window (JSON)
$a = (string)(p('a') ?: g('a'));
if ($ready && in_array($a, ['record', 'preview', 'save', 'delete', 'charge', 'uncharge', 'water_accounts'], true)) {
    $json(function () use ($a, $pageKey, $recordOf, $kinds) {
        // the rights of the page: refused in words the window shows
        $need = function (string $right) use ($pageKey): void {
            if (!Access::can($pageKey, $right)) {
                Audit::log('access_denied', 'security', 'page', null, 'Imported Records (' . $right . ')', ['page_key' => $pageKey]);
                fail($right === 'delete' ? 'Deleting imported records takes the Delete right on Imported Records (Page Access Configuration).'
                    : 'Correcting imported records takes the Edit right on Imported Records (Page Access Configuration).');
            }
        };
        $kind = (string)(p('kind') ?: g('kind'));
        $id = (int)(p('id') ?: g('id'));
        if ($a !== 'water_accounts' && $a !== 'uncharge' && !isset($kinds[$kind])) {
            fail('Unknown kind of record.');
        }
        switch ($a) {
            case 'record':
                return ['record' => $recordOf($kind, $id)];
            case 'water_accounts':
                return ['accounts' => ImportedRecords::waterAccounts((string)g('q'))];
            case 'preview':
                $need('edit');
                $in = (array)($_POST['f'] ?? []);
                if ($kind === 'loans') {
                    $l = ImportedRecords::loan($id);
                    if (!$l) {
                        fail('That imported loan is no longer on file.');
                    }
                    $b = ImportedRecords::loanRebuild($l, $in);
                    if ($b['errors']) {
                        return ['errors' => array_map(fn($e) => ['fields' => array_values(array_filter(explode(',', $e[0]))), 'message' => $e[1]], $b['errors'])];
                    }
                    $m = fn($v) => Dec::money($v);
                    return ['errors' => [], 'notes' => array_values($b['notes']), 'maturity' => fdate($b['maturity']), 'start' => fdate($b['start']),
                        'balances' => ['principal' => $m($b['balances']['principal']), 'interest' => $m($b['balances']['interest']), 'penalty' => $m($b['balances']['penalty'])],
                        'was' => ['principal' => $m($l['principal_balance']), 'interest' => $m($l['interest_balance']), 'penalty' => $m($l['penalty_balance'])],
                        'gl' => $m(Dec::sub($b['balances']['principal'], $l['principal_balance'], 2)),
                        'rows' => array_map(fn($r) => ['no' => (int)$r['inst_no'], 'due' => fdate($r['due_date']), 'principal' => $m($r['principal']), 'interest' => $m($r['interest']),
                            'paid' => Dec::isPos(Dec::add($r['principal_paid'] ?? '0', $r['interest_paid'] ?? '0', 2)) ? $m(Dec::add($r['principal_paid'] ?? '0', $r['interest_paid'] ?? '0', 2)) : ''], $b['rows'])];
                }
                if ($kind === 'td') {
                    $t = ImportedRecords::td($id);
                    if (!$t) {
                        fail('That imported time deposit is no longer on file.');
                    }
                    $n = ImportedRecords::tdTerms($t, $in);
                    return ['days' => $n['days'], 'rate' => rtrim(rtrim($n['rate'], '0'), '.'), 'rate_note' => $n['rate_note'], 'maturity' => fdate($n['maturity_date']),
                        'maturity_value' => Dec::money($n['maturity_value']), 'interest' => Dec::money($n['interest'])];
                }
                fail('Nothing to work out.');
            case 'save':
                $need('edit');
                $in = (array)($_POST['f'] ?? []);
                $reason = (string)p('reason');
                $r = match ($kind) {
                    'savings' => ImportedRecords::saveSavings($id, (string)($in['amount'] ?? ''), $reason),
                    'td' => ImportedRecords::saveTd($id, $in, $reason),
                    'loans' => ImportedRecords::saveLoan($id, $in, $reason),
                    'water' => ImportedRecords::saveBill($id, (string)($in['amount'] ?? ''), (string)($in['account_no'] ?? ''), (string)($in['sc_account'] ?? ''), $reason),
                };
                flash('success', $r['message']);
                return $r;
            case 'delete':
                $need('delete');
                $reason = (string)p('reason');
                $r = match ($kind) {
                    'savings' => ImportedRecords::deleteSavings($id, $reason),
                    'td' => ImportedRecords::deleteTd($id, $reason),
                    'loans' => ImportedRecords::deleteLoan($id, $reason),
                    'water' => ImportedRecords::deleteBill($id, $reason),
                };
                flash('success', $r['message']);
                return $r;
            case 'charge':
                $need('edit');
                $r = ImportedRecords::addCharges($id, (string)p('date'), (string)p('pdi'), (string)p('pen'), (string)p('reason'));
                flash('success', $r['message']);
                return $r;
            case 'uncharge':
                $need('edit');
                $r = ImportedRecords::removeCharge((int)p('charge'), (string)p('reason'));
                flash('success', $r['message']);
                return $r;
        }
        fail('Unknown action.');
    });
}

$kind = isset($kinds[(string)g('kind')]) ? (string)g('kind') : 'savings';
// the filters (version 68): the import (src), the product or bill code, the words to find, on file or deleted
$f = ImportedRecords::filters($kind, ['q' => g('q'), 'status' => g('status'), 'src' => g('src'), 'product' => g('product')]);
['q' => $q, 'status' => $status, 'src' => $src, 'product' => $product] = $f;
$list = $ready ? ImportedRecords::list($kind, $f, max(1, (int)g('page', '1'))) : ['rows' => [], 'total' => 0, 'page' => 1];
$counts = $ready ? ImportedRecords::counts() : array_fill_keys(array_keys($kinds), 0);
$srcCounts = $ready ? ImportedRecords::sourceCounts($kind, $f) : [];
$prodOptions = $ready ? ImportedRecords::productOptions($kind, $f) : [];
$hist = $ready ? ImportedRecords::history(['kind' => $kind], max(1, (int)g('hpage', '1'))) : ['rows' => [], 'total' => 0, 'page' => 1];
// the address of the list with some of its filters changed ($over wins; null leaves one out)
$params = fn(array $over = []) => array_filter(array_merge(['kind' => $kind, 'src' => $src, 'product' => $product, 'q' => $q, 'status' => $status === 'deleted' ? 'deleted' : null], $over), fn($v) => $v !== null && $v !== '');
$filtered = $q !== '' || $status === 'deleted' || $src !== '' || $product !== '';

$actions = [];
if (Access::can('coop.consolidated_import', 'create')) {
    $actions[] = btn_link(url('coop.consolidated_import'), 'Consolidated Import', 'btn-outline-primary', 'files');
}
if (Access::can('coop.import', 'view')) {
    $actions[] = btn_link(url('coop.import'), 'Opening Balances Import', 'btn-outline-secondary', 'box-arrow-in-down');
}
coop_layout('Imported Records', ['actions' => implode(' ', $actions), 'js' => ['js/imported_records.js']]);

if (!$ready): ?>
  <div class="alert alert-warning">Run the database update <code>database/migrations/2027_05_30_imported_records.sql</code> first (see UPGRADE_v67.txt).</div>
<?php layout_end(); return; endif;

$rules = [
    'savings' => 'The savings and share capital balances of Opening Balances Import, Import Savings and Consolidated Import. The amount is changed or deleted while it is not printed on the passbook.',
    'loans' => 'The loans of Opening Balances Import, Import Loans and Consolidated Import. While nothing of the loan is printed on its passbook and nothing was collected or adjusted on it, its amounts and terms are corrected (a mode of payment or a term corrected makes the amortization schedule again) or it is deleted. Past due interest and penalties are added to an open loan.',
    'td' => 'The time deposits of Opening Balances Import, Import Time Deposits and Consolidated Import, while active with nothing accrued or withdrawn since the import: the principal, the accrued interest, the member and the term corrected, or deleted.',
    'water' => 'The bill balances of Upload Bill Balances and Consolidated Import, while nothing is collected on them: the amount and the member or customer corrected, or deleted.',
];
$money = fn($v) => cm($v);
$state = function (?string $lock): string {
    if ($lock === null) {
        return '<span class="imr-state is-ok">Can be corrected</span>';
    }
    return '<span class="imr-state' . ($lock === 'Deleted.' ? ' is-gone' : ' is-locked') . '">' . h($lock) . '</span>';
};
$importCell = function (array $r): string {
    return '<span class="imr-date">' . h(fdate($r['cut_off'])) . '</span><span class="imr-sub">' . h($r['source']) . ($r['batch'] ? ' ' . h($r['batch']) : '') . '</span>'
        . ($r['file'] !== '' ? '<span class="imr-sub imr-file" title="' . h($r['file']) . '">' . h($r['file']) . '</span>' : '');
};
$buttons = function (string $kind, array $r, bool $locked) use ($canEdit, $canDelete, $status): string {
    if ($status === 'deleted') {
        return '';
    }
    $id = (int)($kind === 'water' ? $r['line_id'] : $r['id']);
    $o = '<div class="imr-acts">';
    if ($canEdit) {
        $o .= '<button type="button" class="btn btn-sm btn-outline-primary" data-imr="edit" data-kind="' . h($kind) . '" data-id="' . $id . '"' . ($locked ? ' disabled' : '') . '><i class="bi bi-pencil-square" aria-hidden="true"></i> '
            . ($kind === 'loans' ? 'Correct' : 'Edit') . '</button>';
        if ($kind === 'loans') {
            $o .= '<button type="button" class="btn btn-sm btn-outline-secondary" data-imr="charges" data-kind="loans" data-id="' . $id . '"' . (ImportedRecords::chargeLock($r) !== null ? ' disabled' : '') . '><i class="bi bi-plus-slash-minus" aria-hidden="true"></i> Charges</button>';
        }
    }
    if ($canDelete) {
        $o .= '<button type="button" class="btn btn-sm btn-outline-danger" data-imr="delete" data-kind="' . h($kind) . '" data-id="' . $id . '"' . ($locked ? ' disabled' : '') . ' aria-label="Delete"><i class="bi bi-trash3" aria-hidden="true"></i><span class="imr-btn-text"> Delete</span></button>';
    }
    return $o . '</div>';
};
$cfg = ['url' => url($pageKey), 'csrf' => csrf_token(), 'canEdit' => $canEdit, 'canDelete' => $canDelete, 'today' => today(), 'water' => url($pageKey, ['a' => 'water_accounts'])];
?>
<div class="imr" id="imr" data-cfg="<?= h(json_encode($cfg, JSON_UNESCAPED_UNICODE)) ?>">

  <nav class="imr-tiles" aria-label="Kinds of imported records">
    <?php foreach ($kinds as $k => [$title, , $icon]): ?>
      <a class="imr-tile<?= $k === $kind ? ' is-on' : '' ?>" href="<?= h(url($pageKey, ['kind' => $k])) ?>"<?= $k === $kind ? ' aria-current="page"' : '' ?>>
        <span class="imr-tile-ico"><i class="bi bi-<?= h($icon) ?>" aria-hidden="true"></i></span>
        <span class="imr-tile-body"><span class="imr-tile-title"><?= h($title) ?></span><span class="imr-tile-n"><?= number_format($counts[$k]) ?></span><span class="imr-tile-sub">on file</span></span>
      </a>
    <?php endforeach; ?>
  </nav>

  <div class="card imr-list">
    <div class="imr-bar">
      <div class="imr-bar-text">
        <strong><?= h($kinds[$kind][0]) ?> imported</strong>
        <span><?= h($rules[$kind]) ?></span>
      </div>
    </div>

    <?php // the imports: a tab for each import that brought records of the kind (and the one chosen), with how many
    $srcAll = array_sum($srcCounts);
    $srcTabs = array_filter(ImportedRecords::SOURCES[$kind], fn($label, $key) => ($srcCounts[$key] ?? 0) > 0 || $key === $src, ARRAY_FILTER_USE_BOTH); ?>
    <nav class="imr-srcs" aria-label="Imports">
      <a class="imr-src<?= $src === '' ? ' is-on' : '' ?>" href="<?= h(url($pageKey, $params(['src' => null]))) ?>"<?= $src === '' ? ' aria-current="page"' : '' ?>>All imports <span class="imr-src-n"><?= number_format($srcAll) ?></span></a>
      <?php foreach ($srcTabs as $key => $label): ?>
        <a class="imr-src<?= $src === $key ? ' is-on' : '' ?>" href="<?= h(url($pageKey, $params(['src' => $key]))) ?>"<?= $src === $key ? ' aria-current="page"' : '' ?>><?= h($label) ?> <span class="imr-src-n"><?= number_format($srcCounts[$key] ?? 0) ?></span></a>
      <?php endforeach; ?>
    </nav>

    <form class="imr-filters" method="get" role="search" data-imr-filters>
      <input type="hidden" name="p" value="<?= h($pageKey) ?>"><input type="hidden" name="kind" value="<?= h($kind) ?>">
      <?php if ($src !== ''): ?><input type="hidden" name="src" value="<?= h($src) ?>"><?php endif; ?>
      <div class="imr-f imr-f-product">
        <label class="form-label" for="imrProduct"><?= h(ImportedRecords::PRODUCT_FILTER[$kind][0]) ?></label>
        <select class="form-select form-select-sm" id="imrProduct" name="product" data-imr-auto data-combo-placeholder="<?= h(ImportedRecords::PRODUCT_FILTER[$kind][1]) ?>">
          <option value=""><?= h(ImportedRecords::PRODUCT_FILTER[$kind][1]) ?></option>
          <?php foreach ($prodOptions as $v => [$label, $n]): ?>
            <option value="<?= h((string)$v) ?>"<?= (string)$v === $product ? ' selected' : '' ?>><?= h($label) ?> (<?= number_format($n) ?>)</option>
          <?php endforeach; ?>
        </select>
      </div>
      <div class="imr-f imr-f-q">
        <label class="form-label" for="imrQ">Find</label>
        <div class="imr-find-box"><i class="bi bi-search" aria-hidden="true"></i>
          <input class="form-control form-control-sm" id="imrQ" type="search" name="q" value="<?= h($q) ?>" placeholder="<?= h(['savings' => 'Name, member no., account no. or product', 'loans' => 'Name, member no., loan no. or product', 'td' => 'Name, member no., certificate no. or product', 'water' => 'Name, account no., bill code or name, upload no.'][$kind]) ?>"></div>
      </div>
      <div class="imr-f imr-f-status">
        <label class="form-label" for="imrStatus">Show</label>
        <select class="form-select form-select-sm" id="imrStatus" name="status" data-no-combo data-imr-auto>
          <option value="">On file</option><option value="deleted"<?= $status === 'deleted' ? ' selected' : '' ?>>Deleted</option>
        </select>
      </div>
      <div class="imr-f imr-f-btns">
        <button class="btn btn-sm btn-primary"><i class="bi bi-funnel" aria-hidden="true"></i> Filter</button>
        <?php if ($filtered): ?><a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey, ['kind' => $kind])) ?>">Clear</a><?php endif; ?>
      </div>
    </form>

    <?php if (!$list['rows']): ?>
      <div class="imr-empty"><i class="bi bi-inbox" aria-hidden="true"></i>
        <div><strong><?= $filtered && ($q !== '' || $src !== '' || $product !== '') ? 'No imported ' . h(strtolower($kinds[$kind][1])) . ($status === 'deleted' ? ' deleted' : '') . ' matches these filters.' : ($status === 'deleted' ? 'No imported ' . h(strtolower($kinds[$kind][1])) . ' was deleted.' : 'No imported ' . h(strtolower($kinds[$kind][1])) . ' is on file.') ?></strong>
          <span>Only what the imports brought over is listed here; a record made on the other pages is corrected there.</span></div></div>
    <?php else: ?>
    <div class="table-responsive">
      <table class="table table-sm align-middle mb-0 stack-sm imr-table imr-t-<?= h($kind) ?>">
        <?php if ($kind === 'savings'): ?>
          <thead><tr><th>Member</th><th>Account</th><th>Imported</th><th class="text-end">Imported balance</th><th class="text-end">Balance now</th><th>Correction</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($list['rows'] as $r): ?>
            <tr>
              <td data-label="Member"><strong><?= h($r['full_name']) ?></strong><span class="imr-sub"><?= h($r['member_no']) ?></span></td>
              <td data-label="Account"><span class="imr-no"><?= h($r['account_no']) ?></span><span class="imr-prod"><?= h($r['product_name']) ?></span></td>
              <td data-label="Imported"><?= $importCell($r) ?></td>
              <td data-label="Imported balance" class="text-end imr-num"><?= $money($r['amount']) ?></td>
              <td data-label="Balance now" class="text-end imr-num"><?= $money($r['account_balance']) ?></td>
              <td data-label="Correction"><?= $state($r['lock']) ?></td>
              <td class="text-end"><?= $buttons('savings', $r, $r['lock'] !== null) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        <?php elseif ($kind === 'loans'): ?>
          <thead><tr><th>Member</th><th>Loan</th><th>Imported</th><th class="text-end">Balances</th><th>Terms</th><th>Correction</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($list['rows'] as $r): ?>
            <tr>
              <td data-label="Member"><strong><?= h($r['full_name']) ?></strong><span class="imr-sub"><?= h($r['member_no']) ?></span></td>
              <td data-label="Loan"><span class="imr-no"><?= h($r['loan_no']) ?></span><span class="imr-prod"><?= h($r['product_name']) ?></span></td>
              <td data-label="Imported"><?= $importCell($r) ?></td>
              <td data-label="Balances" class="text-end imr-num"><span class="imr-bal"><span>Principal</span> <?= $money($r['principal_balance']) ?></span><span class="imr-sub"><span>Interest</span> <?= $money($r['interest_balance']) ?></span><span class="imr-sub"><span>Penalties</span> <?= $money($r['penalty_balance']) ?></span></td>
              <td data-label="Terms"><?= h(rtrim(rtrim(Dec::fix($r['term']), '0'), '.') . ' ' . $r['term_unit']) ?><span class="imr-sub"><?= h(Coop::MODES[$r['mode_of_payment']][0] ?? $r['mode_of_payment']) ?>, <?= h(rtrim(rtrim(Dec::fix($r['rate'], 4), '0'), '.')) ?> %</span></td>
              <td data-label="Correction"><?= $state($r['lock']) ?></td>
              <td class="text-end"><?= $buttons('loans', $r, $r['lock'] !== null) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        <?php elseif ($kind === 'td'): ?>
          <thead><tr><th>Member</th><th>Certificate</th><th>Imported</th><th class="text-end">Principal</th><th class="text-end">Accrued interest</th><th>Term</th><th>Correction</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($list['rows'] as $r): ?>
            <tr>
              <td data-label="Member"><strong><?= h($r['full_name']) ?></strong><span class="imr-sub"><?= h($r['member_no']) ?></span></td>
              <td data-label="Certificate"><span class="imr-no"><?= h($r['certificate_no']) ?></span><span class="imr-prod"><?= h($r['product_name']) ?></span><span class="imr-sub"><?= h($r['account_no']) ?></span></td>
              <td data-label="Imported"><?= $importCell($r) ?></td>
              <td data-label="Principal" class="text-end imr-num"><?= $money($r['principal']) ?></td>
              <td data-label="Accrued interest" class="text-end imr-num"><?= $money($r['import_accrued']) ?></td>
              <td data-label="Term"><?= h($r['term_label'] ?: $r['term_days'] . ' days') ?><span class="imr-sub"><?= h(rtrim(rtrim(Dec::fix($r['rate'], 4), '0'), '.')) ?> %, matures <?= h(fdate($r['maturity_date'])) ?></span></td>
              <td data-label="Correction"><?= $state($r['lock']) ?></td>
              <td class="text-end"><?= $buttons('td', $r, $r['lock'] !== null) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        <?php else: ?>
          <thead><tr><th>Member / customer</th><th>Bill</th><th>Uploaded</th><th class="text-end">Amount</th><th>Correction</th><th></th></tr></thead>
          <tbody>
          <?php foreach ($list['rows'] as $r): ?>
            <tr>
              <td data-label="Member / customer"><strong><?= h($r['name'] ?: '(account ' . $r['account'] . ')') ?></strong><span class="imr-sub">Account <?= h($r['account']) ?></span></td>
              <td data-label="Bill"><span class="imr-code"><?= h($r['bill_code'] ? (string)$r['bill_code'] : $r['type_label']) ?></span><?php if (trim((string)($r['bill_name'] ?? '')) !== ''): ?><span class="imr-prod"><?= h(trim((string)$r['bill_name'])) ?></span><?php endif; ?>
                <span class="imr-sub"><?= h($r['type_label']) ?> bill <?= h($r['bill_no']) ?>, dated <?= h(fdate($r['bill_date'])) ?></span></td>
              <td data-label="Uploaded"><span class="imr-date"><?= h($r['upload_no']) ?>, line <?= (int)$r['line_no'] ?></span><span class="imr-sub"><?= h($r['source']) ?><?= $r['batch'] ? ' ' . h($r['batch']) : '' ?></span><?= $r['file'] !== '' ? '<span class="imr-sub imr-file" title="' . h($r['file']) . '">' . h($r['file']) . '</span>' : '' ?></td>
              <td data-label="Amount" class="text-end imr-num"><?= $money($r['amount_now']) ?></td>
              <td data-label="Correction"><?= $state($r['lock']) ?></td>
              <td class="text-end"><?= $buttons('water', $r, $r['lock'] !== null) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        <?php endif; ?>
      </table>
    </div>
    <?php endif; ?>
    <?php $pages = (int)ceil(max(1, $list['total']) / ImportedRecords::PAGE_ROWS); ?>
    <div class="imr-pager">
      <span><?= $list['total'] ? number_format(($list['page'] - 1) * ImportedRecords::PAGE_ROWS + 1) . ' to ' . number_format(min($list['total'], $list['page'] * ImportedRecords::PAGE_ROWS)) . ' of ' . number_format($list['total']) : 'None' ?></span>
      <?php if ($pages > 1): ?>
        <span class="imr-pager-btns">
          <a class="btn btn-sm btn-outline-secondary<?= $list['page'] <= 1 ? ' disabled' : '' ?>" href="<?= h(url($pageKey, $params(['page' => $list['page'] - 1]))) ?>" aria-label="Previous page"><i class="bi bi-chevron-left"></i></a>
          <span>Page <?= (int)$list['page'] ?> of <?= $pages ?></span>
          <a class="btn btn-sm btn-outline-secondary<?= $list['page'] >= $pages ? ' disabled' : '' ?>" href="<?= h(url($pageKey, $params(['page' => $list['page'] + 1]))) ?>" aria-label="Next page"><i class="bi bi-chevron-right"></i></a>
        </span>
      <?php endif; ?>
    </div>
  </div>

  <?php if (!$canEdit && !$canDelete): ?>
    <div class="alert alert-light border small mt-3 mb-0"><i class="bi bi-lock" aria-hidden="true"></i> You may look at the imported records. Correcting them takes the Edit right on Imported Records, deleting them the Delete right (Page Access Configuration).</div>
  <?php endif; ?>

  <div class="card imr-history mt-3">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2"><span>Corrections of the imported <?= h(strtolower($kinds[$kind][0])) ?></span><span class="small text-muted"><?= number_format($hist['total']) ?> in all</span></div>
    <?php if (!$hist['rows']): ?>
      <div class="card-body small text-muted">None yet. Each correction is listed here with what it was, what it became, its voucher and its reason.</div>
    <?php else: ?>
      <div class="table-responsive"><table class="table table-sm align-middle mb-0 stack-sm imr-hist">
        <thead><tr><th>When</th><th>Record</th><th>What was done</th><th>Voucher</th><th>Reason</th><th>By</th></tr></thead>
        <tbody>
        <?php foreach ($hist['rows'] as $c): ?>
          <tr>
            <td data-label="When" class="text-nowrap"><?= h(fdatetime($c['created_at'])) ?></td>
            <td data-label="Record"><span class="imr-no"><?= h((string)$c['ref']) ?></span><span class="imr-sub"><?= h((string)$c['member_name']) ?></span></td>
            <td data-label="What was done"><span class="imr-act is-<?= h($c['action']) ?>"><?= h(['edit' => 'Corrected', 'delete' => 'Deleted', 'charge' => 'Charge added', 'uncharge' => 'Charge taken off'][$c['action']] ?? $c['action']) ?></span><span class="imr-sub imr-what"><?= h((string)$c['summary']) ?></span></td>
            <td data-label="Voucher"><?php if ($c['txn_id'] && $c['txn_no']): ?><?= Txn::link(['id' => $c['txn_id'], 'txn_type' => $c['txn_type'], 'txn_no' => $c['txn_no']], (string)$c['txn_no']) ?><?php elseif ($c['doc_refs']): ?><span class="imr-sub"><?= h((string)$c['doc_refs']) ?></span><?php else: ?><span class="text-muted">None</span><?php endif; ?></td>
            <td data-label="Reason" class="imr-reason"><?= h((string)$c['reason']) ?></td>
            <td data-label="By"><?= h((string)($c['full_name'] ?: $c['username'])) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table></div>
      <?php $hp = (int)ceil(max(1, $hist['total']) / ImportedRecords::PAGE_ROWS); if ($hp > 1): ?>
        <div class="imr-pager"><span>Page <?= (int)$hist['page'] ?> of <?= $hp ?></span><span class="imr-pager-btns">
          <a class="btn btn-sm btn-outline-secondary<?= $hist['page'] <= 1 ? ' disabled' : '' ?>" href="<?= h(url($pageKey, $params(['hpage' => $hist['page'] - 1]))) ?>" aria-label="Previous page"><i class="bi bi-chevron-left"></i></a>
          <a class="btn btn-sm btn-outline-secondary<?= $hist['page'] >= $hp ? ' disabled' : '' ?>" href="<?= h(url($pageKey, $params(['hpage' => $hist['page'] + 1]))) ?>" aria-label="Next page"><i class="bi bi-chevron-right"></i></a></span></div>
      <?php endif; ?>
    <?php endif; ?>
  </div>
</div>

<!-- the window of a correction (filled by assets/js/imported_records.js) -->
<div class="modal fade imr-modal" id="imrModal" tabindex="-1" aria-labelledby="imrTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg modal-fullscreen-sm-down"><div class="modal-content">
    <div class="modal-header"><div class="imr-mhead"><span class="imr-mico" data-imr-ico><i class="bi bi-pencil-square" aria-hidden="true"></i></span>
      <div><h2 class="modal-title" id="imrTitle" data-imr-title>Imported record</h2><div class="imr-msub" data-imr-sub></div></div></div>
      <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
    <div class="modal-body" data-imr-body><div class="imr-loading"><span class="spinner-border spinner-border-sm" aria-hidden="true"></span> Loading the record</div></div>
    <div class="modal-footer"><div class="imr-mfoot-note" data-imr-note></div>
      <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">Cancel</button>
      <button type="button" class="btn btn-primary" data-imr-save hidden>Save</button></div>
  </div></div>
</div>
<!-- the member picker of a time deposit's member (moved into the window when needed, and back when it closes) -->
<div id="imrMemberPickHome" hidden><?= member_pick('f[member_id]', null, ['label' => 'Member', 'class' => 'col-12 imr-mp', 'status' => 'active', 'placeholder' => 'Name or member no.']) ?></div>
<?php layout_end();
