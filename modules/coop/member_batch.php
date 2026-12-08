<?php
declare(strict_types=1);

/**
 * Members & Others > Batch Member Edit (workbook v33): the details of many members edited at once.
 *
 * The members are found by filters (member type, sex, per account, account class, address sub-group, and more). The
 * user chooses which of the membership details the grid shows, any of them, and edits the cells; Save saves every
 * member changed (all or none: a wrong value is shown on its cell and nothing is saved). A column's "Set for all"
 * fills the cells of the page, or gives the value to every member found, a step at a time (app/MemberBatch.php).
 */
require_once __DIR__ . '/_coop.php';
$pageKey = MemberBatch::PAGE;
$canEdit = Access::can($pageKey, 'edit');

// ------------------------------------------------------------------ the actions of the page (JSON)
$a = (string)p('a');
if ($a !== '' && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
    try {
        if (!$canEdit) {
            fail('You may look at the members here; changing them needs the Edit right on Batch Member Edit.');
        }
        @set_time_limit(300);
        if ($a === 'save') {
            $changes = json_decode((string)p('changes'), true);
            json_out(MemberBatch::save(is_array($changes) ? $changes : [], $pageKey));
        }
        if ($a === 'apply_all') {
            $f = json_decode((string)p('filters'), true);
            json_out(MemberBatch::setAll(MemberBatch::filters(is_array($f) ? $f : []), (string)p('field'), (string)p('value'), (int)p('after'), $pageKey));
        }
        fail('Unknown action.');
    } catch (UserError $e) {
        if (DB::inTransaction()) {
            DB::rollBack();
        }
        json_out(['error' => $e->getMessage()], 422);
    }
}

// ------------------------------------------------------------------ the members found and the details shown
$fields = MemberBatch::fields();
// the details chosen are kept for the session: the next visit shows the same columns
if (g('fs') !== null && g('fs') !== '') {
    $chosen = MemberBatch::chosen($_GET['f'] ?? []);
    $_SESSION['member_batch_fields'] = $chosen;
} else {
    $chosen = MemberBatch::chosen($_SESSION['member_batch_fields'] ?? []);
}
$f = MemberBatch::filters($_GET);
$per = in_array(gint('per'), MemberBatch::PER_PAGE, true) ? gint('per') : 50;
$total = MemberBatch::count($f);
$pages = max(1, (int)ceil($total / $per));
$page = min(max(1, gint('pg') ?: 1), $pages);
$rows = $total ? MemberBatch::page($f, $chosen, $page, $per) : [];
$types = Members::typeOptions(false);

// the filter choices
$grouping = [];
foreach (Members::GROUPING_LISTS as $gk => $_) {
    // the names on the list, and those the members have that are not on it (typed before the list, or imported)
    $names = array_values(array_unique(array_merge(Members::listNames($gk),
        array_map('strval', DB::column("SELECT DISTINCT `$gk` FROM members WHERE `$gk` IS NOT NULL AND `$gk` <> '' ORDER BY `$gk` LIMIT 500")))));
    $grouping[$gk] = ($names ? array_combine($names, $names) : []) + ['(none)' => 'None given'];
}
$sexes = ['F' => 'Female', 'M' => 'Male', 'none' => 'Not given'];
$civil = Members::CIVIL + ['none' => 'Not given'];
$clusters = Members::clusters();
$segments = Members::segments();
$branches = Coop::userBranchId() === null && count(Coop::branches()) > 1 ? Coop::branchOptions(false) : [];
$more = ['kind', 'civil', 'account_group', 'savings_group', 'cluster', 'segment', 'barangay', 'city', 'since_from', 'since_to'];
$moreOn = count(array_filter($more, fn($k) => !empty($f[$k])));

// the details by group, for the chooser
$byGroup = [];
foreach ($fields as $k => $def) {
    $byGroup[$def['group']][$k] = $def;
}

/** A cell of the grid: the box of a detail with the member's value ($disabled: not for this member, or no Edit right) */
$cell = function (string $k, array $def, string $v, bool $disabled) {
    $attr = ' data-k="' . h($k) . '" data-orig="' . h($v) . '" aria-label="' . h($def['label']) . '"' . ($disabled ? ' disabled' : '');
    switch ($def['type']) {
        case 'select':
            $opts = $def['options'];
            $html = '';
            $blank = !in_array($def['required'] ?? '', ['all'], true) && empty($def['blankless']);
            if ($blank || $v === '') {
                $html .= '<option value=""></option>';
            }
            if ($v !== '' && !array_key_exists($v, $opts)) {
                // a value on the record that is no longer one of the choices is kept until changed
                $html .= '<option value="' . h($v) . '" selected>' . h($v) . ' (not on the list)</option>';
            }
            $html .= options($opts, $v);
            return '<select class="form-select form-select-sm" data-no-combo' . $attr . '>' . $html . '</select>';
        case 'textarea':
            return '<textarea class="form-control form-control-sm" rows="1" maxlength="' . (int)$def['len'] . '"' . $attr . '>' . h($v) . '</textarea>';
        case 'date':
            return '<input class="form-control form-control-sm" type="date" value="' . h($v) . '"' . $attr . '>';
        case 'int':
            return '<input class="form-control form-control-sm text-end" type="text" inputmode="numeric" maxlength="9" value="' . h($v) . '"' . $attr . '>';
        case 'money':
            return '<input class="form-control form-control-sm text-end" type="text" inputmode="decimal" value="' . h($v) . '"' . $attr . '>';
        case 'email':
            return '<input class="form-control form-control-sm" type="email" maxlength="' . (int)$def['len'] . '" value="' . h($v) . '"' . $attr . '>';
        default:
            return '<input class="form-control form-control-sm" type="text" maxlength="' . (int)$def['len'] . '" value="' . h($v) . '"' . $attr . '>';
    }
};
/** The width class of a column */
$width = function (array $def): string {
    return match ($def['type']) {
        'int', 'money' => 'mbe-w-xs',
        'date' => 'mbe-w-sm',
        'textarea' => 'mbe-w-lg',
        'select' => 'mbe-w-md',
        default => ($def['len'] ?? 60) <= 20 ? 'mbe-w-sm' : (($def['len'] ?? 60) <= 80 ? 'mbe-w-md' : 'mbe-w-lg'),
    };
};

$cfg = [
    'total' => $total, 'onPage' => count($rows), 'canEdit' => $canEdit, 'filters' => $f,
    'fields' => array_map(fn($k) => ['k' => $k, 'label' => $fields[$k]['label'], 'type' => $fields[$k]['type'], 'len' => $fields[$k]['len'] ?? null,
        'options' => isset($fields[$k]['options']) ? array_map(fn($ok, $ov) => [(string)$ok, (string)$ov], array_keys($fields[$k]['options']), $fields[$k]['options']) : null,
        'blank' => $fields[$k]['type'] === 'select' && ($fields[$k]['required'] ?? '') !== 'all' && empty($fields[$k]['blankless']),
        'own' => in_array($k, MemberBatch::OWN, true)], $chosen),
    'perUrl' => current_url(['per' => '__PER__', 'pg' => null]),
];
$setable = array_values(array_filter($chosen, fn($k) => !in_array($k, MemberBatch::OWN, true)));

coop_layout('Batch Member Edit', ['actions' => btn_link(url('coop.members'), 'Member Center', 'btn-outline-secondary', 'people'), 'js' => ['js/member_batch.js']]);
?>
<form class="mbe-find no-print" method="get" data-mbe-find>
  <input type="hidden" name="p" value="<?= h($pageKey) ?>">
  <input type="hidden" name="fs" value="1">
  <input type="hidden" name="per" value="<?= $per ?>">
  <div class="mbe-find-body">
    <div class="mbe-filters">
      <?= input_field('q', 'Find', $f['q'], ['class' => 'mbe-f mbe-f-wide', 'type' => 'search', 'extra' => 'placeholder="Name, member no., passbook no., mobile, TIN"']) ?>
      <?= select_field('status', 'Status', Coop::MEMBER_STATUSES, $f['status'], ['class' => 'mbe-f', 'blank' => 'Any status', 'extra' => 'data-no-combo']) ?>
      <?= select_field('type', 'Member type', $types, $f['type'] ?: '', ['class' => 'mbe-f', 'blank' => 'Any type', 'extra' => 'data-no-combo']) ?>
      <?= select_field('gender', 'Sex', $sexes, $f['gender'], ['class' => 'mbe-f', 'blank' => 'Any', 'extra' => 'data-no-combo']) ?>
      <?= select_field('acct', 'Per account', Members::accountKindOptions(), $f['acct'], ['class' => 'mbe-f', 'blank' => 'Any account', 'extra' => 'data-no-combo title="The members with an open account of this kind (a water-service account for Water Bill)"']) ?>
      <?= select_field('account_class', 'Account class', $grouping['account_class'], $f['account_class'], ['class' => 'mbe-f', 'blank' => 'Any class', 'no_add' => true]) ?>
      <?= select_field('address_subgroup', 'Address sub-group', $grouping['address_subgroup'], $f['address_subgroup'], ['class' => 'mbe-f', 'blank' => 'Any sub-group', 'no_add' => true]) ?>
      <?php if ($branches): ?><?= select_field('branch', 'Branch', $branches, $f['branch'] ?: '', ['class' => 'mbe-f', 'blank' => 'All branches', 'no_add' => true]) ?><?php endif; ?>
    </div>
    <div class="mbe-filters mbe-more" id="mbeMore"<?= $moreOn ? '' : ' hidden' ?>>
      <?= select_field('kind', 'Kind of member', Members::KINDS, $f['kind'], ['class' => 'mbe-f', 'blank' => 'Any kind', 'extra' => 'data-no-combo']) ?>
      <?= select_field('civil', 'Civil status', $civil, $f['civil'], ['class' => 'mbe-f', 'blank' => 'Any', 'extra' => 'data-no-combo']) ?>
      <?= select_field('account_group', 'Account group', $grouping['account_group'], $f['account_group'], ['class' => 'mbe-f', 'blank' => 'Any group', 'no_add' => true]) ?>
      <?= select_field('savings_group', 'Savings group', $grouping['savings_group'], $f['savings_group'], ['class' => 'mbe-f', 'blank' => 'Any group', 'no_add' => true]) ?>
      <?php if ($clusters): ?><?= select_field('cluster', 'Cluster', $clusters, $f['cluster'] ?: '', ['class' => 'mbe-f', 'blank' => 'Any cluster', 'no_add' => true]) ?><?php endif; ?>
      <?php if ($segments): ?><?= select_field('segment', 'Segment', $segments, $f['segment'] ?: '', ['class' => 'mbe-f', 'blank' => 'Any segment', 'no_add' => true]) ?><?php endif; ?>
      <?= input_field('barangay', 'Barangay (residence)', $f['barangay'], ['class' => 'mbe-f', 'extra' => 'placeholder="Begins with"']) ?>
      <?= input_field('city', 'Municipality / city', $f['city'], ['class' => 'mbe-f', 'extra' => 'placeholder="Begins with"']) ?>
      <?= input_field('since_from', 'Member since, from', $f['since_from'], ['class' => 'mbe-f', 'type' => 'date']) ?>
      <?= input_field('since_to', 'Member since, to', $f['since_to'], ['class' => 'mbe-f', 'type' => 'date']) ?>
    </div>
    <div class="mbe-find-foot">
      <div class="mbe-find-toggles">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-mbe-toggle="mbeMore" aria-controls="mbeMore" aria-expanded="<?= $moreOn ? 'true' : 'false' ?>"><i class="bi bi-sliders"></i> More filters<?= $moreOn ? ' (' . $moreOn . ' on)' : '' ?></button>
        <button type="button" class="btn btn-sm btn-outline-primary" data-mbe-toggle="mbeFields" aria-controls="mbeFields" aria-expanded="false"><i class="bi bi-layout-three-columns"></i> Details to edit (<span data-mbe-nchosen><?= count($chosen) ?></span>)</button>
      </div>
      <div class="mbe-find-go">
        <a class="btn btn-sm btn-outline-secondary" href="<?= h(url($pageKey)) ?>">Clear</a>
        <button class="btn btn-sm btn-primary"><i class="bi bi-search"></i> Show</button>
      </div>
    </div>
  </div>
  <div class="mbe-fields" id="mbeFields" hidden>
    <div class="mbe-fields-head">
      <div>
        <div class="mbe-fields-title">Details to edit</div>
        <div class="mbe-fields-help">Tick the details of the membership to show as columns of the grid. The member's name and number are always shown.</div>
      </div>
      <div class="mbe-fields-tools">
        <input class="form-control form-control-sm" type="search" placeholder="Find a detail" aria-label="Find a detail" data-mbe-fsearch>
        <div class="btn-group btn-group-sm" role="group" aria-label="Choose at once">
          <button type="button" class="btn btn-outline-secondary" data-mbe-pick="all">All</button>
          <button type="button" class="btn btn-outline-secondary" data-mbe-pick="none">None</button>
          <button type="button" class="btn btn-outline-secondary" data-mbe-pick="default" data-default="<?= h(implode(',', MemberBatch::DEFAULT_FIELDS)) ?>">First choice</button>
        </div>
      </div>
    </div>
    <div class="mbe-groups">
      <?php foreach (MemberBatch::GROUPS as $gk => $gname): if (empty($byGroup[$gk])) { continue; } ?>
      <fieldset class="mbe-group" data-mbe-group>
        <legend><label class="mbe-group-all"><input class="form-check-input" type="checkbox" data-mbe-gall> <?= h($gname) ?></label><span class="mbe-group-n" data-mbe-gn></span></legend>
        <div class="mbe-group-list">
          <?php foreach ($byGroup[$gk] as $k => $def): ?>
          <label class="mbe-pick" data-mbe-text="<?= h(mb_strtolower($def['label'] . ' ' . $gname)) ?>"><input class="form-check-input" type="checkbox" name="f[]" value="<?= h($k) ?>"<?= in_array($k, $chosen, true) ? ' checked' : '' ?>> <span><?= h($def['label']) ?></span></label>
          <?php endforeach; ?>
        </div>
      </fieldset>
      <?php endforeach; ?>
    </div>
    <div class="mbe-fields-foot">
      <span class="mbe-fields-count"><strong data-mbe-nchosen-live><?= count($chosen) ?></strong> chosen</span>
      <button class="btn btn-sm btn-primary"><i class="bi bi-check2"></i> Show these details</button>
    </div>
  </div>
</form>

<div class="mbe" id="mbe" data-url="<?= h(url($pageKey)) ?>" data-csrf="<?= h(csrf_token()) ?>" data-cfg="<?= h(json_encode($cfg, JSON_UNESCAPED_UNICODE)) ?>">
  <div class="mbe-head">
    <div class="mbe-found">
      <strong><?= number_format($total) ?></strong> <?= $total === 1 ? 'member found' : 'members found' ?>
      <?php if ($total > count($rows) && $rows): ?><span class="mbe-range">showing <?= number_format(($page - 1) * $per + 1) ?> to <?= number_format(($page - 1) * $per + count($rows)) ?></span><?php endif; ?>
    </div>
    <div class="mbe-head-tools">
      <?php if ($canEdit && $setable && $rows): ?>
      <div class="dropdown">
        <button type="button" class="btn btn-sm btn-outline-primary dropdown-toggle" data-bs-toggle="dropdown" aria-expanded="false"><i class="bi bi-arrow-down-square"></i> Set for all</button>
        <ul class="dropdown-menu dropdown-menu-end">
          <li><h6 class="dropdown-header">One value for every member</h6></li>
          <?php foreach ($setable as $k): ?><li><button type="button" class="dropdown-item" data-mbe-set="<?= h($k) ?>"><?= h($fields[$k]['label']) ?></button></li><?php endforeach; ?>
        </ul>
      </div>
      <?php endif; ?>
      <label class="mbe-per"><span>Members a page</span>
        <select class="form-select form-select-sm" data-no-combo data-mbe-per aria-label="Members a page"><?= options(array_combine(MemberBatch::PER_PAGE, MemberBatch::PER_PAGE), $per) ?></select>
      </label>
    </div>
  </div>
  <?php if (!$canEdit): ?>
  <div class="mbe-readonly"><i class="bi bi-lock"></i> You may look at the members here; changing them needs the Edit right on Batch Member Edit.</div>
  <?php endif; ?>
  <?php if ($rows): ?>
  <div class="mbe-scroll" data-mbe-scroll>
    <table class="mbe-table">
      <thead><tr>
        <th class="mbe-who" scope="col">Member</th>
        <?php foreach ($chosen as $k): $def = $fields[$k]; ?>
        <th class="<?= $width($def) ?>" scope="col"><div class="mbe-th"><span><?= h($def['label']) ?><?= !empty($def['required']) ? '<span class="mbe-req" title="Needed' . ($def['required'] === 'individual' ? ' for a person' : ($def['required'] === 'group' ? ' for a joint account or an institution' : '')) . '"> *</span>' : '' ?></span>
          <?php if ($canEdit && !in_array($k, MemberBatch::OWN, true)): ?><button type="button" class="mbe-th-btn" data-mbe-set="<?= h($k) ?>" title="Set <?= h(lcfirst($def['label'])) ?> for all" aria-label="Set <?= h(lcfirst($def['label'])) ?> for all"><i class="bi bi-arrow-down-square"></i></button><?php endif; ?></div></th>
        <?php endforeach; ?>
      </tr></thead>
      <tbody>
      <?php foreach ($rows as $id => $r): ?>
        <tr data-id="<?= (int)$id ?>" data-kind="<?= h($r['member_kind']) ?>">
          <th class="mbe-who" scope="row">
            <a href="<?= h(url('coop.member', ['id' => $id])) ?>" data-mbe-name><?= h($r['full_name']) ?></a>
            <div class="mbe-who-sub"><?= h($r['member_no']) ?><?= $r['member_kind'] !== 'individual' ? ', ' . h(Members::KINDS[$r['member_kind']] ?? '') : '' ?><?= $r['status'] !== 'active' ? ', <span class="mbe-st">' . h(Coop::MEMBER_STATUSES[$r['status']] ?? $r['status']) . '</span>' : '' ?></div>
          </th>
          <?php foreach ($chosen as $k): $def = $fields[$k];
              // the name of a joint account or institution is not a person's: no box for a person
              $na = $k === 'institution_name' && $r['member_kind'] === 'individual'; ?>
          <td class="<?= $width($def) ?>" data-label="<?= h($def['label']) ?>"><?= $na ? '<span class="mbe-na" title="Only for a joint account or an institution">Not for a person</span>' : $cell($k, $def, (string)$r[$k], !$canEdit) ?></td>
          <?php endforeach; ?>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <?php else: ?>
  <div class="mbe-empty">
    <i class="bi bi-people"></i>
    <div><strong>No member matches the filters.</strong></div>
    <div class="text-muted">Change or clear the filters to find the members to edit.</div>
  </div>
  <?php endif; ?>
</div>

<?php if ($total > $per): ?>
<nav class="mt-2 no-print" aria-label="Pages of members"><ul class="pagination pagination-sm">
  <?php if ($page > 1): ?><li class="page-item"><a class="page-link" href="<?= h(current_url(['pg' => $page - 1])) ?>" aria-label="Previous page"><i class="bi bi-chevron-left"></i></a></li><?php endif; ?>
  <?php for ($i = max(1, $page - 3); $i <= min($pages, $page + 3); $i++): ?><li class="page-item<?= $i === $page ? ' active' : '' ?>"><a class="page-link" href="<?= h(current_url(['pg' => $i])) ?>"><?= $i ?></a></li><?php endfor; ?>
  <?php if ($page < $pages): ?><li class="page-item"><a class="page-link" href="<?= h(current_url(['pg' => $page + 1])) ?>" aria-label="Next page"><i class="bi bi-chevron-right"></i></a></li><?php endif; ?>
  <li class="page-item disabled"><span class="page-link">Page <?= $page ?> of <?= number_format($pages) ?></span></li>
</ul></nav>
<?php endif; ?>

<?php if ($canEdit && $rows): ?>
<div class="mbe-actions no-print" data-mbe-actions>
  <div class="mbe-actions-msg" data-mbe-msg>Change the cells, then save. Nothing is saved until you press Save changes.</div>
  <div class="mbe-actions-btns">
    <button type="button" class="btn btn-sm btn-outline-secondary" data-mbe-undo disabled><i class="bi bi-arrow-counterclockwise"></i> Undo changes</button>
    <button type="button" class="btn btn-sm btn-primary" data-mbe-save disabled><i class="bi bi-check2-circle"></i> Save changes</button>
  </div>
</div>

<div class="modal fade" id="mbeSet" tabindex="-1" aria-labelledby="mbeSetTitle" aria-hidden="true">
  <div class="modal-dialog modal-dialog-centered modal-fullscreen-sm-down">
    <div class="modal-content">
      <div class="modal-header"><h2 class="modal-title fs-6" id="mbeSetTitle">Set for all</h2><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
      <div class="modal-body">
        <label class="form-label" for="mbeSetValue" data-mbe-set-label>Value</label>
        <div data-mbe-set-box></div>
        <div class="mbe-scope" role="radiogroup" aria-label="Which members">
          <label class="mbe-scope-opt"><input class="form-check-input" type="radio" name="mbe_scope" value="page" checked>
            <span><strong>The <?= count($rows) ?> member(s) on this page</strong><small>The cells are filled; nothing is saved until you press Save changes.</small></span></label>
          <label class="mbe-scope-opt" data-mbe-scope-all><input class="form-check-input" type="radio" name="mbe_scope" value="all">
            <span><strong>Every one of the <?= number_format($total) ?> member(s) found</strong><small>Every page. Each member is saved at once, on its own, with the audit trail; a member that cannot take the value is left as it is and listed.</small></span></label>
        </div>
        <div class="mbe-run" data-mbe-run hidden>
          <div class="progress" role="progressbar" aria-label="Members done" aria-valuemin="0" aria-valuemax="100"><div class="progress-bar" style="width:0%"></div></div>
          <div class="mbe-run-text" data-mbe-run-text></div>
          <div class="mbe-run-skipped" data-mbe-run-skipped hidden></div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-dismiss="modal" data-mbe-set-cancel>Cancel</button>
        <button type="button" class="btn btn-sm btn-primary" data-mbe-set-go><i class="bi bi-check2"></i> Set</button>
      </div>
    </div>
  </div>
</div>
<?php endif; ?>
<?php
layout_end();
