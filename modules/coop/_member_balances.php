<?php
declare(strict_types=1);

/**
 * The member's balances, opened from the amounts of the member panel (version 64, workbook v26): a window over the
 * page shows a balance by product or bill code (level 1); a row opens its transactions (level 2). The same views
 * print (print=1). The figures come from app/MemberBalances.php.
 *
 *   index.php?p=coop.member&id=<member>&drill=<share|savings|td|loans|water>[&key=<p1|a7|c3|bw12>]
 *     asked by the window (X-Requested-With: fetch): the view alone
 *     print=1: the view on a page of its own, printed
 *     anything else: Member Information, which opens the window on that view (a report links here)
 */

/** The URL of a view of a member's balance */
function bal_url(int $memberId, string $kind, string $key = ''): string
{
    return url('coop.member', ['id' => $memberId, 'drill' => $kind] + ($key !== '' ? ['key' => $key] : []));
}

/** Answers a request for a view (the window's, or a print) and stops; returns when the request is for the page */
function bal_respond(array $m, string $kind, string $key): void
{
    $isFetch = ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'fetch';
    $print = g('print') === '1';
    if (!$isFetch && !$print) {
        return;
    }
    if ($kind === 'water' && !MemberBalances::waterReady()) {
        echo '<div class="bal-empty">The water billing module is not installed.</div>';
        exit;
    }
    $data = $key === '' ? MemberBalances::level1($m, $kind) : MemberBalances::level2($m, $kind, $key);
    if ($print) {
        Access::require('coop.member', 'print');
        Audit::log('print', 'coop', 'member', (int)$m['id'], $m['full_name'] . ': ' . MemberBalances::KINDS[$kind] . ($data && !empty($data['name']) ? ', ' . $data['name'] : ''), ['page_key' => 'coop.member']);
        layout_start(MemberBalances::KINDS[$kind] . ' of ' . $m['full_name'], ['bare' => true, 'no_title' => true]);
        $extra = ['Member' => $m['full_name'] . ' (' . $m['member_no'] . ')'];
        if ($key !== '' && $data && !empty($data['name'])) {
            $extra[['share' => 'Product', 'savings' => 'Account', 'td' => 'Product', 'loans' => 'Loan code', 'water' => 'Bill code'][$kind]] = (string)$data['name'];
        }
        echo '<div class="doc coop-doc bal-print">' . coop_print_head(MemberBalances::KINDS[$kind], '', today(), $extra);
        echo $data ? bal_view($m, $kind, $key, $data, true) : '<div class="bal-empty">Nothing to show.</div>';
        echo '</div><script>window.addEventListener("load", function () { window.print(); });</script>';
        layout_end();
        exit;
    }
    header('Cache-Control: no-store');
    echo $data ? bal_view($m, $kind, $key, $data, false) : '<div class="bal-empty">That is not one of the member\'s ' . h(mb_strtolower(MemberBalances::KINDS[$kind])) . ' any more. Go back and choose again.</div>';
    exit;
}

/** A view: level 1 (no key) or level 2 */
function bal_view(array $m, string $kind, string $key, array $d, bool $print): string
{
    $who = $m['full_name'] . ', member no. ' . $m['member_no'];
    if ($key === '') {
        $attrs = ' data-bal-level="1" data-bal-title="' . h($d['title']) . '" data-bal-sub="' . h($who) . '"';
        return '<div class="bal-view"' . $attrs . '>' . bal_level1($m, $kind, $d, $print) . '</div>';
    }
    $attrs = ' data-bal-level="2" data-bal-title="' . h((string)$d['name']) . '" data-bal-sub="' . h($d['title'] . ' of ' . $who) . '"';
    return '<div class="bal-view"' . $attrs . '>' . bal_level2($d, $print) . '</div>';
}

/** Label / value pairs */
function bal_facts(array $facts): string
{
    if (!$facts) {
        return '';
    }
    $html = '<dl class="bal-facts">';
    foreach ($facts as $k => $v) {
        $html .= '<div><dt>' . h((string)$k) . '</dt><dd>' . h((string)$v) . '</dd></div>';
    }
    return $html . '</dl>';
}

/** One cell of a balance table */
function bal_cell(array $c, array $r, bool $print): string
{
    $k = $c['key'];
    $v = $r[$k] ?? '';
    $type = $c['type'] ?? 'text';
    switch ($type) {
        case 'money':
            if ($v === '' || $v === null) {
                return '';
            }
            return '<span class="' . (Dec::isNeg((string)$v) ? 'bal-neg' : '') . '">' . h(Dec::money((string)$v)) . '</span>';
        case 'date':
            return h(fdate($v));
        case 'status':
            return coop_status((string)$v);
        case 'ref':
            $text = trim((string)$v);
            if ($text === '') {
                return '';
            }
            return !$print && !empty($r['href']) ? '<a href="' . h((string)$r['href']) . '" target="_blank" rel="noopener">' . h($text) . '</a>' : h($text);
        default:
            $html = '<span class="bal-what">' . h((string)$v) . '</span>';
            if (in_array($k, ['name', 'what'], true) && !empty($r['sub'])) {
                $html .= '<span class="bal-sub">' . h((string)$r['sub']) . '</span>';
            }
            return $html;
    }
}

/**
 * A table of a view. On a phone each row is a block: the description on top, then each figure with its label
 * (data-label). $drill: the rows open level 2 (data-bal-drill).
 */
function bal_table(array $cols, array $rows, ?array $foot, string $empty, bool $drill, bool $print, string $caption = ''): string
{
    $html = '<div class="bal-table-wrap"><table class="table table-sm bal-table' . ($drill && !$print ? ' is-drill' : '') . '">'
        . ($caption !== '' ? '<caption>' . h($caption) . '</caption>' : '') . '<thead><tr>';
    foreach ($cols as $c) {
        $num = ($c['type'] ?? '') === 'money';
        $html .= '<th scope="col" class="' . ($num ? 'num' : '') . ' bal-c-' . h($c['key']) . '">' . h($c['label']) . '</th>';
    }
    if ($drill && !$print) {
        $html .= '<th class="bal-go" aria-hidden="true"></th>';
    }
    $html .= '</tr></thead><tbody>';
    if (!$rows) {
        $html .= '<tr class="bal-none"><td colspan="' . (count($cols) + ($drill && !$print ? 1 : 0)) . '">' . h($empty) . '</td></tr>';
    }
    foreach ($rows as $r) {
        $open = $drill && !$print && !empty($r['drill']);
        $html .= '<tr' . ($open ? ' data-bal-drill="' . h((string)$r['drill']) . '" tabindex="0" role="button" aria-label="' . h('Show the transactions of ' . ($r['name'] ?? '')) . '"' : '') . '>';
        foreach ($cols as $c) {
            $num = ($c['type'] ?? '') === 'money';
            $cell = bal_cell($c, $r, $print);
            $html .= '<td class="' . ($num ? 'num' : '') . ' bal-c-' . h($c['key']) . ($cell === '' ? ' is-blank' : '') . '" data-label="' . h($c['label']) . '">' . $cell . '</td>';
        }
        if ($open) {
            $html .= '<td class="bal-go" aria-hidden="true"><i class="bi bi-chevron-right"></i></td>';
        }
        $html .= '</tr>';
    }
    $html .= '</tbody>';
    if ($foot && $rows) {
        $html .= '<tfoot><tr>';
        foreach ($cols as $c) {
            $num = ($c['type'] ?? '') === 'money';
            $v = $foot[$c['key']] ?? '';
            $cell = $num ? ($v === '' ? '' : h(Dec::money((string)$v))) : h((string)$v);
            $html .= '<td class="' . ($num ? 'num' : '') . ' bal-c-' . h($c['key']) . ($cell === '' ? ' is-blank' : '') . '" data-label="' . h($c['label']) . '">' . $cell . '</td>';
        }
        if ($drill && !$print) {
            $html .= '<td class="bal-go"></td>';
        }
        $html .= '</tr></tfoot>';
    }
    return $html . '</table></div>';
}

/** Level 1: the balance by product, account or bill code */
function bal_level1(array $m, string $kind, array $d, bool $print): string
{
    $totalLabel = ['share' => 'Paid-up share capital', 'savings' => 'Savings', 'td' => 'Time deposits, principal', 'loans' => 'Loans still owed', 'water' => 'Water bills still owed'][$kind];
    $html = '<div class="bal-total"><div class="bal-total-fig"><span>' . h($totalLabel) . '</span><strong>' . h(Dec::money($d['total'])) . '</strong></div>'
        . bal_facts($d['facts']) . '</div>';
    $foot = null;
    if (count($d['rows']) > 1) {
        $foot = ['name' => 'Total'];
        foreach ($d['columns'] as $c) {
            if (($c['type'] ?? '') === 'money') {
                $foot[$c['key']] = Dec::sum(array_map(fn($r) => (string)($r[$c['key']] ?? '0'), $d['rows']));
            }
        }
    }
    $html .= bal_table($d['columns'], $d['rows'], $foot, $d['empty'], true, $print);
    if ($d['rows'] && !$print) {
        $html .= '<p class="bal-hint"><i class="bi bi-hand-index" aria-hidden="true"></i> Choose a line to see its transactions.</p>';
    }
    if ($d['note'] !== '') {
        $html .= '<p class="bal-note">' . h($d['note']) . '</p>';
    }
    return $html;
}

/** Level 2: the transactions of a product, account, loan code or bill code */
function bal_level2(array $d, bool $print): string
{
    $html = '<div class="bal-sums">';
    foreach ($d['sums'] as $label => $v) {
        $last = $label === array_key_last($d['sums']);
        $html .= '<div class="bal-sum' . ($last ? ' is-end' : '') . '"><span>' . h((string)$label) . '</span><strong class="' . (Dec::isNeg((string)$v) ? 'bal-neg' : '') . '">' . h(Dec::money((string)$v)) . '</strong></div>';
    }
    $html .= '</div>';
    foreach ($d['sections'] as $s) {
        $link = '';
        if (!$print && !empty($s['link']) && Access::page($s['link']['page'])) {
            $link = '<a class="bal-open" href="' . h(url($s['link']['page'], $s['link']['params'])) . '" target="_blank" rel="noopener">' . h($s['link']['label'])
                . ' <i class="bi bi-box-arrow-up-right" aria-hidden="true"></i></a>';
        }
        $html .= '<section class="bal-sec"><div class="bal-sec-head"><h3>' . h($s['heading']) . '</h3>' . $link . '</div>' . bal_facts($s['facts']);
        if (($s['note'] ?? '') !== '') {
            $html .= '<p class="bal-note is-warn"><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> ' . h($s['note']) . '</p>';
        }
        foreach ($s['tables'] as $t) {
            $html .= '<h4 class="bal-cap">' . h($t['caption']) . '</h4>' . bal_table($t['columns'], $t['rows'], $t['foot'] ?? null, $t['empty'], false, $print);
        }
        $html .= '</section>';
    }
    return $html;
}
