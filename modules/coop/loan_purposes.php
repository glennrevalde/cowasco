<?php
declare(strict_types=1);

/**
 * Loans > Setup > Loan Purposes (version 79, workbook v36): the purposes offered on the loan application. A purpose
 * is added, renamed (the loan applications that have it take the new name), put in order, switched off (no longer
 * offered) or, when no application has it, deleted. The same list is kept from the New and Edit buttons beside the
 * Purpose box of the loan application (assets/js/loan_purposes.js), which talk to this page with format=json.
 */
require_once __DIR__ . '/_coop.php';
$pageKey = LoanPurposes::PAGE;
$json = p('format') === 'json' || g('format') === 'json';

// ------------------------------------------------------------------ the window beside the Purpose box (JSON)
if ($json) {
    if (!Access::page($pageKey)) {
        json_out(['ok' => false, 'error' => 'You may not open Loans > Loan Purposes.'], 403);
    }
    $out = fn(array $extra = []) => json_out(['ok' => true, 'rows' => LoanPurposes::rows(), 'rights' => LoanPurposes::rights()] + $extra);
    if (!is_post()) {
        $out();
    }
    try {
        $id = pint('id') ?: null;
        $r = LoanPurposes::save($id, (string)p('name'), null, null, $pageKey);
        $out(['saved' => $r, 'message' => $r['message']]);
    } catch (UserError $e) {
        json_out(['ok' => false, 'error' => $e->getMessage()]);       // said in the window (not a failed request)
    }
}

$editId = gint('id');
handle_post(function () use ($pageKey) {
    $action = (string)p('action');
    if ($action === 'delete') {
        flash('success', LoanPurposes::delete((int)pint('id'), $pageKey));
    } elseif ($action === 'toggle') {
        $row = DB::row('SELECT * FROM coop_lists WHERE id = :id AND list_key = :k', ['id' => pint('id'), 'k' => LoanPurposes::KEY]) ?? fail('That loan purpose is no longer on file.');
        flash('success', LoanPurposes::save((int)$row['id'], (string)$row['name'], null, (int)$row['is_active'] !== 1, $pageKey)['message']);
    } elseif ($action === 'move') {
        // one place up or down: the list is numbered again in its order
        $ids = array_column(LoanPurposes::rows(), 'id');
        $at = array_search((int)pint('id'), $ids, true);
        $to = $at === false ? false : $at + (p('dir') === 'up' ? -1 : 1);
        if ($at !== false && $to >= 0 && $to < count($ids)) {
            [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
            LoanPurposes::reorder($ids, $pageKey);
        }
    } else {
        $id = pint('id') ?: null;
        $r = LoanPurposes::save($id, (string)p('name'), null, $id ? null : true, $pageKey);
        flash('success', $r['message']);
    }
    redirect(url($pageKey));
});

$rows = LoanPurposes::rows();
$can = LoanPurposes::rights();
$edit = null;
foreach ($rows as $r) {
    if ($r['id'] === (int)$editId) {
        $edit = $r;
    }
}
coop_layout('Loan Purposes', ['actions' => page_link('loan.products', [], 'Loan Products', 'btn-outline-secondary', 'box-seam') . ' ' . page_link('loan.applications', [], 'Application Center', 'btn-outline-secondary', 'inbox')]);
$offered = count(array_filter($rows, fn($r) => $r['is_active']));
?>
<div class="lp-wrap">
  <?php if ($can['create'] && !$edit): ?>
  <form method="post" class="lp-add card" data-once autocomplete="off">
    <?= csrf_field() ?>
    <div class="lp-add-body">
      <div class="lp-add-name"><label class="form-label" for="lpName">New loan purpose</label>
        <input class="form-control form-control-sm" id="lpName" name="name" maxlength="<?= LoanPurposes::MAX ?>" required placeholder="e.g. Tuition and school fees"<?= is_post() && !pint('id') ? ' value="' . h((string)p('name')) . '"' : '' ?>></div>
      <button class="btn btn-sm btn-primary lp-add-go"><i class="bi bi-plus-lg"></i> Add purpose</button>
    </div>
    <div class="lp-add-help">It is offered at once in the Purpose box of the loan application, at the end of the list.</div>
  </form>
  <?php endif; ?>
  <?php if ($edit): ?>
  <form method="post" class="lp-add lp-edit card" data-once autocomplete="off">
    <?= csrf_field() ?><input type="hidden" name="id" value="<?= (int)$edit['id'] ?>">
    <div class="lp-add-body">
      <div class="lp-add-name"><label class="form-label" for="lpEdit">Rename "<?= h($edit['name']) ?>"</label>
        <input class="form-control form-control-sm" id="lpEdit" name="name" maxlength="<?= LoanPurposes::MAX ?>" required value="<?= h(is_post() ? (string)p('name') : $edit['name']) ?>" autofocus></div>
      <div class="lp-edit-go"><button class="btn btn-sm btn-primary"><i class="bi bi-check-lg"></i> Save</button> <a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey)) ?>">Cancel</a></div>
    </div>
    <div class="lp-add-help"><?= $edit['used'] ? 'The ' . number_format($edit['used']) . ' loan application(s) that have it take the new name.' : 'No loan application has it yet.' ?></div>
  </form>
  <?php endif; ?>

  <div class="card lp-card">
    <div class="card-header d-flex flex-wrap align-items-center gap-2"><span>Purposes</span><span class="ms-auto small text-muted"><?= number_format($offered) ?> offered<?= count($rows) - $offered ? ', ' . (count($rows) - $offered) . ' switched off' : '' ?></span></div>
    <div class="table-responsive"><table class="table table-sm table-hover mb-0 lp-table">
      <thead><tr><th class="lp-ord">Order</th><th>Purpose</th><th>Offered</th><th class="num">Loan applications</th><th class="text-end"><span class="visually-hidden">Actions</span></th></tr></thead>
      <tbody>
      <?php foreach ($rows as $i => $r): ?>
        <tr class="<?= $r['is_active'] ? '' : 'is-off' ?><?= $edit && $edit['id'] === $r['id'] ? ' table-active' : '' ?>">
          <td class="lp-ord" data-label="Order"><?php if ($can['edit']): ?><span class="lp-moves">
            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="move"><input type="hidden" name="dir" value="up"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm lp-move" <?= $i === 0 ? 'disabled' : '' ?> title="Move up" aria-label="Move <?= h($r['name']) ?> up"><i class="bi bi-arrow-up"></i></button></form>
            <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="move"><input type="hidden" name="dir" value="down"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm lp-move" <?= $i === count($rows) - 1 ? 'disabled' : '' ?> title="Move down" aria-label="Move <?= h($r['name']) ?> down"><i class="bi bi-arrow-down"></i></button></form>
          </span><?php else: ?><?= $i + 1 ?><?php endif; ?></td>
          <td class="lp-name"><strong><?= h($r['name']) ?></strong></td>
          <td data-label="Offered"><span class="lp-state <?= $r['is_active'] ? 'is-on' : 'is-off' ?>"><?= $r['is_active'] ? 'Yes' : 'Switched off' ?></span></td>
          <td class="num" data-label="Loan applications"><?= $r['used'] ? number_format($r['used']) : '<span class="text-muted">none</span>' ?></td>
          <td class="text-end lp-acts">
            <?php if ($can['edit']): ?><a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey, ['id' => $r['id']])) ?>"><i class="bi bi-pencil"></i> Rename</a>
              <form method="post" class="d-inline"><?= csrf_field() ?><input type="hidden" name="action" value="toggle"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-outline-secondary"><?= $r['is_active'] ? '<i class="bi bi-toggle-off"></i> Switch off' : '<i class="bi bi-toggle-on"></i> Switch on' ?></button></form><?php endif; ?>
            <?php if ($can['delete'] && !$r['used']): ?><form method="post" class="d-inline" data-confirm="Delete the loan purpose &quot;<?= h($r['name']) ?>&quot;?" data-confirm-ok="Delete" data-confirm-tone="danger"><?= csrf_field() ?><input type="hidden" name="action" value="delete"><input type="hidden" name="id" value="<?= $r['id'] ?>"><button class="btn btn-sm btn-outline-danger"><i class="bi bi-trash3"></i> Delete</button></form><?php endif; ?>
          </td>
        </tr>
      <?php endforeach; ?>
      <?php if (!$rows): ?><tr><td colspan="5" class="text-muted p-3">No loan purpose yet. Add the first one above.</td></tr><?php endif; ?>
      </tbody>
    </table></div>
  </div>
  <p class="small text-muted mt-2 mb-0">A purpose switched off is no longer offered on a new application; the applications that have it keep it. A purpose no application has can be deleted. The Purpose box of the loan application has New and Edit buttons for the same list.</p>
</div>
<?php
layout_end();
