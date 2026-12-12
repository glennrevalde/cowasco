<?php
declare(strict_types=1);

/**
 * The Terms box of the invoices and bills with New and Edit beside it (version 80, workbook v37: "a facility that the
 * user can add or edit the terms"). Two kinds of terms share the table:
 *   days    the ordinary terms: due in a number of days (Net 30), with an early-payment discount (2% 10 Net 30)
 *   months  the installment terms: a number of months (12 Months), offered on the installment invoices only
 * A term is added from the box by a user who may create on its page (or on Terms, Tax Codes & Other Lists), and
 * changed by one who may edit there. The window (assets/js/terms_pick.js) talks to the page itself with a=terms.
 */
final class TermsList
{
    public const MAX_NAME = 40;

    /** Installment terms are in (the migration 2027_07_11) */
    public static function monthsReady(): bool
    {
        return Installments::ready();
    }

    /** May add / change terms from this page */
    public static function rights(string $pageKey): array
    {
        return [
            'create' => Access::can('coa.lists', 'create') || Access::can($pageKey, 'create'),
            'edit' => Access::can('coa.lists', 'edit') || Access::can($pageKey, 'edit'),
        ];
    }

    /** The terms of one kind, with how many customers, vendors and documents have each */
    public static function rows(string $kind): array
    {
        $months = self::monthsReady();
        $where = $months ? ($kind === 'months' ? 'installment_months > 0' : 'installment_months = 0') : '1 = 1';
        $rows = DB::all('SELECT id, name, net_days, discount_pct, discount_days, ' . ($months ? 'installment_months' : '0 AS installment_months') . ', is_active
                           FROM terms WHERE ' . $where . ' ORDER BY ' . ($kind === 'months' ? 'installment_months' : 'net_days') . ', name');
        $used = DB::pairs("SELECT terms_id, COUNT(*) FROM (SELECT terms_id FROM customers WHERE terms_id IS NOT NULL
                             UNION ALL SELECT terms_id FROM vendors WHERE terms_id IS NOT NULL
                             UNION ALL SELECT terms_id FROM transactions WHERE terms_id IS NOT NULL) u GROUP BY terms_id");
        foreach ($rows as &$r) {
            $r['id'] = (int)$r['id'];
            $r['net_days'] = (int)$r['net_days'];
            $r['discount_pct'] = (float)$r['discount_pct'];
            $r['discount_days'] = (int)$r['discount_days'];
            $r['installment_months'] = (int)$r['installment_months'];
            $r['is_active'] = (int)$r['is_active'] === 1;
            $r['used'] = (int)($used[$r['id']] ?? 0);
        }
        return $rows;
    }

    /**
     * Adds ($id null) or changes a term. $d: name, and net_days, discount_pct, discount_days (days) or months (months).
     * @return array{id: int, name: string, message: string}
     */
    public static function save(?int $id, array $d, string $kind, string $pageKey): array
    {
        $can = self::rights($pageKey);
        if (!$id && !$can['create']) {
            fail('You are not allowed to add terms: it takes the Create right on this page (or on Company > Terms, Tax Codes & Other Lists).');
        }
        if ($id && !$can['edit']) {
            fail('You are not allowed to change terms: it takes the Edit right on this page (or on Company > Terms, Tax Codes & Other Lists).');
        }
        if ($kind === 'months' && !self::monthsReady()) {
            fail('Installment terms need the database update 2027_07_11.');
        }
        $old = $id ? DB::row('SELECT * FROM terms WHERE id = :id', ['id' => $id]) : null;
        if ($id && !$old) {
            fail('That term is no longer on the list.');
        }
        if ($old && self::monthsReady() && ((int)$old['installment_months'] > 0) !== ($kind === 'months')) {
            fail('"' . $old['name'] . '" is ' . ((int)$old['installment_months'] > 0 ? 'an installment term' : 'a term in days') . ': it is changed from its own Terms box.');
        }
        $name = trim(preg_replace('/\s+/u', ' ', (string)($d['name'] ?? '')) ?? '');
        $row = [];
        if ($kind === 'months') {
            $months = (int)($d['months'] ?? 0);
            if ($months < 1 || $months > Installments::MAX_MONTHS) {
                fail('Enter the number of months of the installment term (1 to ' . Installments::MAX_MONTHS . ').');
            }
            if ($name === '') {
                $name = $months . ($months === 1 ? ' Month' : ' Months');
            }
            $row = ['net_days' => 0, 'discount_pct' => 0, 'discount_days' => 0, 'installment_months' => $months];
        } else {
            $net = (int)($d['net_days'] ?? 0);
            $pct = (string)Dec::fix((string)($d['discount_pct'] ?? '0'), 2);
            $dd = (int)($d['discount_days'] ?? 0);
            if ($net < 0 || $net > 3650) {
                fail('Net days is 0 (due on receipt) to 3,650 days.');
            }
            if (Dec::cmp($pct, '0') < 0 || Dec::cmp($pct, '100') >= 0) {
                fail('The early-payment discount is 0 to 99.99 %.');
            }
            if ($dd < 0 || $dd > $net) {
                fail('The discount applies when paid within 0 to ' . $net . ' days (the net days).');
            }
            if (Dec::cmp($pct, '0') > 0 && $dd === 0) {
                fail('Enter within how many days the early-payment discount applies.');
            }
            if ($name === '') {
                $name = $net === 0 ? 'Due on receipt' : (Dec::cmp($pct, '0') > 0 ? rtrim(rtrim($pct, '0'), '.') . '% ' . $dd . ' Net ' . $net : 'Net ' . $net);
            }
            $row = ['net_days' => $net, 'discount_pct' => $pct, 'discount_days' => $dd];
            if (self::monthsReady()) {
                $row['installment_months'] = 0;
            }
        }
        if (mb_strlen($name) > self::MAX_NAME) {
            fail('The name of a term is up to ' . self::MAX_NAME . ' characters.');
        }
        $dup = DB::value('SELECT name FROM terms WHERE LOWER(name) = LOWER(:n) AND id <> :id', ['n' => $name, 'id' => (int)$id]);
        if ($dup !== null && $dup !== false) {
            fail('"' . $dup . '" is already on the list of terms.');
        }
        $row['name'] = $name;
        return DB::tx(function () use ($id, $old, $row, $pageKey, $kind) {
            if ($old) {
                DB::update('terms', $row, 'id = :id', ['id' => $id]);
                Audit::log('edit', 'coa', 'terms', (int)$id, $row['name'], ['before' => $old, 'after' => $row, 'page_key' => $pageKey]);
                $msg = 'The term "' . $old['name'] . '" is changed' . ($old['name'] !== $row['name'] ? ' to "' . $row['name'] . '"' : '') . '.'
                    . ($kind === 'months' ? ' The installment invoices already saved keep their own schedule.' : ' The documents already saved keep their due dates.');
            } else {
                $id = DB::insert('terms', $row + ['is_active' => 1]);
                Audit::log('create', 'coa', 'terms', (int)$id, $row['name'], ['snapshot' => $row, 'page_key' => $pageKey]);
                $msg = 'The term "' . $row['name'] . '" is added and chosen.';
            }
            return ['id' => (int)$id, 'name' => $row['name'], 'message' => $msg];
        });
    }

    /** The window's requests (a=terms on the page of the form): the list, or a term saved */
    public static function api(string $pageKey): never
    {
        $kind = (p('kind') ?: g('kind')) === 'months' ? 'months' : 'days';
        $out = fn(array $extra = []) => json_out(['ok' => true, 'rows' => self::rows($kind), 'rights' => self::rights($pageKey)] + $extra);
        if (!is_post()) {
            $out();
        }
        // the token was checked for every POST already (index.php)
        try {
            $r = self::save(pint('id') ?: null, ['name' => p('name'), 'net_days' => p('net_days'), 'discount_pct' => p('discount_pct'),
                'discount_days' => p('discount_days'), 'months' => p('months')], $kind, $pageKey);
            $out(['saved' => $r, 'message' => $r['message']]);
        } catch (UserError $e) {
            json_out(['ok' => false, 'error' => $e->getMessage()]);       // said in the window (not a failed request)
        }
    }

    /**
     * The Terms box: the list, and New / Edit beside it when the user may.
     * $options: id => name of the terms offered (Lookup::terms() or Installments::terms()).
     */
    public static function field(string $pageKey, string $kind, array $options, $value, string $label, string $class, string $selectId, bool $required = false): string
    {
        $can = self::rights($pageKey);
        $api = url($pageKey, ['a' => 'terms', 'kind' => $kind]);
        $what = $kind === 'months' ? 'installment term' : 'term';
        $html = '<div class="' . h($class) . ' tp-pick" data-terms-pick data-kind="' . h($kind) . '" data-api="' . h($api) . '">'
            . '<label class="form-label" for="' . h($selectId) . '">' . h($label) . '</label>'
            . '<div class="input-group input-group-sm">'
            . '<select class="form-select form-select-sm" name="terms_id" id="' . h($selectId) . '"' . ($required ? ' required' : '') . '>'
            . '<option value=""></option>';
        foreach ($options as $id => $name) {
            $html .= '<option value="' . (int)$id . '"' . ((string)$value === (string)$id ? ' selected' : '') . '>' . h($name) . '</option>';
        }
        $html .= '</select>';
        if ($can['create']) {
            $html .= '<button type="button" class="btn btn-outline-secondary" data-tp-new title="Add a ' . $what . '" aria-label="Add a ' . $what . '"><i class="bi bi-plus-lg"></i></button>';
        }
        if ($can['edit']) {
            $html .= '<button type="button" class="btn btn-outline-secondary" data-tp-edit title="Change the ' . $what . ' chosen" aria-label="Change the ' . $what . ' chosen"><i class="bi bi-pencil"></i></button>';
        }
        return $html . '</div><div class="tp-msg" data-tp-msg role="status" hidden></div></div>';
    }
}
