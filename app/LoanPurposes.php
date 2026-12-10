<?php
declare(strict_types=1);

/**
 * The loan purposes (version 79, workbook v36): the list the Purpose box of the loan application offers, kept with
 * the cooperative's other lists (coop_lists, list "loan_purpose") and maintained on Loans > Setup > Loan Purposes and
 * from the New / Edit buttons beside the Purpose box. A purpose renamed is renamed on the loan applications that
 * have it, so each purpose is counted under one name; a purpose in use is switched off (no longer offered), not
 * deleted.
 */
final class LoanPurposes
{
    public const PAGE = 'loan.purposes';
    public const KEY = 'loan_purpose';
    public const MAX = 80;

    /** Every purpose (active or not) with how many loan applications have it, in the order of the list */
    public static function rows(): array
    {
        $used = [];
        foreach (DB::all("SELECT purpose AS n, COUNT(*) AS c FROM loan_applications WHERE purpose IS NOT NULL AND purpose <> '' GROUP BY purpose") as $r) {
            $used[mb_strtolower((string)$r['n'])] = ($used[mb_strtolower((string)$r['n'])] ?? 0) + (int)$r['c'];
        }
        $out = [];
        foreach (DB::all('SELECT id, name, sort_order, is_active FROM coop_lists WHERE list_key = :k ORDER BY sort_order, name', ['k' => self::KEY]) as $r) {
            $out[] = ['id' => (int)$r['id'], 'name' => (string)$r['name'], 'sort_order' => (int)$r['sort_order'], 'is_active' => (int)$r['is_active'] === 1,
                'used' => $used[mb_strtolower((string)$r['name'])] ?? 0];
        }
        return $out;
    }

    /** The names offered on the application (active), in order */
    public static function names(): array
    {
        return Members::listNames(self::KEY);
    }

    private static function cleanName(string $name): string
    {
        $name = mb_substr(trim(preg_replace('/\s+/u', ' ', $name)), 0, self::MAX);
        if ($name === '') {
            fail('Enter the name of the loan purpose.');
        }
        return $name;
    }

    /**
     * Adds a purpose (no $id) or changes one: its name, its place in the list and whether it is offered. Returns
     * ['id', 'name', 'old' (the name before), 'moved' (applications renamed), 'message'].
     */
    public static function save(?int $id, string $name, ?int $sort = null, ?bool $active = null, string $pageKey = self::PAGE): array
    {
        self::need($pageKey, $id ? 'edit' : 'create');
        $name = self::cleanName($name);
        return DB::tx(function () use ($id, $name, $sort, $active, $pageKey) {
            $dup = DB::row('SELECT id, name, is_active FROM coop_lists WHERE list_key = :k AND LOWER(name) = LOWER(:n) AND id <> :id', ['k' => self::KEY, 'n' => $name, 'id' => $id ?? 0]);
            if ($dup) {
                fail('"' . $dup['name'] . '" is already on the list of loan purposes' . ((int)$dup['is_active'] ? '.' : ' (switched off: switch it on instead).'));
            }
            if (!$id) {
                $sort ??= (int)DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM coop_lists WHERE list_key = :k', ['k' => self::KEY]);
                $d = ['list_key' => self::KEY, 'name' => $name, 'extra' => null, 'sort_order' => $sort, 'is_active' => $active === false ? 0 : 1];
                $newId = DB::insert('coop_lists', $d);
                Audit::log('create', 'loan', 'coop_lists', $newId, $name, ['page_key' => $pageKey, 'snapshot' => $d]);
                return ['id' => $newId, 'name' => $name, 'old' => null, 'moved' => 0, 'message' => '"' . $name . '" was added to the loan purposes.'];
            }
            $old = DB::row('SELECT * FROM coop_lists WHERE id = :id AND list_key = :k FOR UPDATE', ['id' => $id, 'k' => self::KEY]);
            if (!$old) {
                fail('That loan purpose is no longer on file.');
            }
            $d = ['name' => $name, 'sort_order' => $sort ?? (int)$old['sort_order'], 'is_active' => $active === null ? (int)$old['is_active'] : ($active ? 1 : 0)];
            DB::update('coop_lists', $d, 'id = :id', ['id' => $id]);
            // the applications that have the old name take the new one, so the purpose is counted under one name
            $moved = $old['name'] !== $name ? DB::run('UPDATE loan_applications SET purpose = :new WHERE purpose = :old', ['new' => $name, 'old' => $old['name']])->rowCount() : 0;
            Audit::log('edit', 'loan', 'coop_lists', $id, $name, ['page_key' => $pageKey, 'before' => ['name' => $old['name'], 'sort_order' => (int)$old['sort_order'], 'is_active' => (int)$old['is_active']],
                'after' => $d] + ($moved ? ['reason' => 'Renamed on ' . $moved . ' loan application(s)'] : []));
            $msg = $old['name'] !== $name ? '"' . $old['name'] . '" is now "' . $name . '"' . ($moved ? ', on ' . $moved . ' loan application(s) too.' : '.') : '"' . $name . '" was saved.';
            if ((int)$old['is_active'] !== $d['is_active']) {
                $msg = '"' . $name . '" is ' . ($d['is_active'] ? 'offered again on the loan application.' : 'switched off: it is no longer offered on a new loan application.');
            }
            return ['id' => $id, 'name' => $name, 'old' => (string)$old['name'], 'moved' => $moved, 'message' => $msg];
        });
    }

    /** Deletes a purpose no loan application has (one in use is switched off instead) */
    public static function delete(int $id, string $pageKey = self::PAGE): string
    {
        self::need($pageKey, 'delete');
        return DB::tx(function () use ($id, $pageKey) {
            $row = DB::row('SELECT * FROM coop_lists WHERE id = :id AND list_key = :k FOR UPDATE', ['id' => $id, 'k' => self::KEY]);
            if (!$row) {
                fail('That loan purpose is no longer on file.');
            }
            $n = (int)DB::value('SELECT COUNT(*) FROM loan_applications WHERE purpose = :n', ['n' => $row['name']]);
            if ($n) {
                fail('"' . $row['name'] . '" cannot be deleted: ' . $n . ' loan application(s) have it. Switch it off instead, so it is no longer offered.');
            }
            DB::run('DELETE FROM coop_lists WHERE id = :id', ['id' => $id]);
            Audit::log('delete', 'loan', 'coop_lists', $id, $row['name'], ['page_key' => $pageKey, 'snapshot' => $row]);
            return '"' . $row['name'] . '" was deleted from the loan purposes.';
        });
    }

    /** Puts the purposes in the order given (ids, first to last) */
    public static function reorder(array $ids, string $pageKey = self::PAGE): void
    {
        self::need($pageKey, 'edit');
        DB::tx(function () use ($ids) {
            $n = 0;
            foreach ($ids as $id) {
                DB::run('UPDATE coop_lists SET sort_order = :s WHERE id = :id AND list_key = :k', ['s' => ++$n, 'id' => (int)$id, 'k' => self::KEY]);
            }
        });
        Audit::log('edit', 'loan', 'coop_lists', null, 'Loan purposes put in order', ['page_key' => $pageKey]);
    }

    /** Stops a user without the right on Loans > Loan Purposes (said in words, for the window beside the Purpose box too) */
    private static function need(string $pageKey, string $right): void
    {
        if (!Access::can($pageKey, $right)) {
            $what = ['create' => 'add a loan purpose', 'edit' => 'change a loan purpose', 'delete' => 'delete a loan purpose'][$right] ?? $right;
            fail('You are not allowed to ' . $what . ': it takes the ' . ucfirst($right) . ' right on Loans > Loan Purposes.');
        }
    }

    /** What the user may do with the list (the buttons beside the Purpose box and on the page) */
    public static function rights(): array
    {
        return ['view' => Access::page(self::PAGE), 'create' => Access::can(self::PAGE, 'create'), 'edit' => Access::can(self::PAGE, 'edit'), 'delete' => Access::can(self::PAGE, 'delete')];
    }
}
