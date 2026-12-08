<?php
declare(strict_types=1);

/**
 * Platform > Company > Products and classes: copies into a company the cooperative's products and the classes of
 * another company of the platform. A company the platform sets up is given the set-up lists of its template
 * (Provision::COPY), never its products or classes; this brings them in afterwards, so a new company can take the
 * balances of a former system (Members & Others > Consolidated Import) with the products of a company already set up.
 *
 * Only what the company does not have yet is copied; nothing it has is changed:
 *  - classes (Financial > Class List), by name;
 *  - savings, share capital and time deposit products (Savings & Deposit Products), by code, with their interest rates;
 *  - loan charges, by code, with their ranges;
 *  - loan products (Loan Products), by code, with their interest rates and charges.
 * What a product names is found in the company by its code: its GL accounts (an account the company lacks is copied
 * first, with the accounts above it), the member types it is open to, its passbook type (by name) and the member segment
 * a loan product requires (by name; blank when the company has none of that name).
 */
final class SetupCopy
{
    private const SAV_ACCOUNTS = ['liability_account_id', 'expense_account_id', 'accrued_account_id', 'preterm_fee_account_id', 'dormancy_fee_account_id', 'tax_account_id'];
    private const LOAN_ACCOUNTS = ['receivable_account_id', 'past_due_account_id', 'interest_account_id', 'accrued_int_account_id', 'penalty_account_id'];

    /**
     * What a copy from $from would bring into $to: ['classes' => [name], 'savings' => [code name], 'loans' => [...],
     * 'charges' => [...], 'accounts' => [code name of the GL accounts copied with them], 'have' => [what $to has already: count]]
     */
    public static function plan(Sql $from, Sql $to): array
    {
        $out = ['classes' => [], 'savings' => [], 'loans' => [], 'charges' => [], 'accounts' => [], 'have' => ['classes' => 0, 'savings' => 0, 'loans' => 0, 'charges' => 0]];
        $hasClass = self::keys($to, 'SELECT name FROM classes');
        foreach ($from->all('SELECT name FROM classes ORDER BY sort_order, name') as $r) {
            if (isset($hasClass[self::key((string)$r['name'])])) {
                $out['have']['classes']++;
            } else {
                $out['classes'][] = (string)$r['name'];
            }
        }
        $need = [];
        foreach ([['sav_products', 'savings', self::SAV_ACCOUNTS], ['loan_products', 'loans', self::LOAN_ACCOUNTS], ['loan_charges', 'charges', ['account_id']]] as [$t, $k, $accts]) {
            $has = self::keys($to, "SELECT code FROM `$t`");
            foreach ($from->all("SELECT * FROM `$t` ORDER BY code") as $r) {
                if (isset($has[self::key((string)$r['code'])])) {
                    $out['have'][$k]++;
                    continue;
                }
                $out[$k][] = trim($r['code'] . ' ' . $r['name']);
                foreach ($accts as $c) {
                    if (!empty($r[$c])) {
                        $need[(int)$r[$c]] = true;
                    }
                }
            }
        }
        // the GL accounts the products name that the company does not have (copied with them, with the accounts above)
        if ($need) {
            $src = self::accounts($from);
            $have = self::keys($to, 'SELECT code FROM accounts');
            $add = [];
            $walk = function (int $id) use (&$walk, &$add, $src, $have) {
                $a = $src[$id] ?? null;
                if (!$a || isset($have[self::key((string)$a['code'])]) || isset($add[$id])) {
                    return;
                }
                if (!empty($a['parent_id'])) {
                    $walk((int)$a['parent_id']);
                }
                $add[$id] = trim($a['code'] . ' ' . $a['name']);
            };
            foreach (array_keys($need) as $id) {
                $walk($id);
            }
            $out['accounts'] = array_values($add);
        }
        // in the order of their codes (2 before 10)
        foreach (['savings', 'loans', 'charges', 'accounts'] as $k) {
            natcasesort($out[$k]);
            $out[$k] = array_values($out[$k]);
        }
        return $out;
    }

    /**
     * Copies them (one transaction in $to). $target: the company copied into (for its audit trail); $source: the one
     * copied from. Returns the plan that was carried out, with 'rates' and 'links' (interest rates and product charges)
     * counted.
     */
    public static function run(Sql $from, Sql $to, array $source, array $target): array
    {
        if ((string)$source['db_name'] === (string)$target['db_name']) {
            fail('Choose another company to copy from.');
        }
        $plan = self::plan($from, $to);
        if (!$plan['classes'] && !$plan['savings'] && !$plan['loans'] && !$plan['charges']) {
            fail($target['name'] . ' already has every class and product of ' . $source['name'] . ': nothing to copy.');
        }
        $done = $to->tx(function (Sql $to) use ($from, $source) {
            $n = ['classes' => 0, 'savings' => 0, 'loans' => 0, 'charges' => 0, 'accounts' => 0, 'rates' => 0, 'links' => 0];
            // classes
            $hasClass = self::keys($to, 'SELECT name FROM classes');
            $sort = (int)$to->value('SELECT COALESCE(MAX(sort_order), 0) FROM classes');
            foreach ($from->all('SELECT * FROM classes ORDER BY sort_order, name') as $c) {
                if (isset($hasClass[self::key((string)$c['name'])])) {
                    continue;
                }
                $to->insert('classes', ['name' => $c['name'], 'description' => $c['description'] ?: 'Copied from ' . mb_substr((string)$source['name'], 0, 200),
                    'is_active' => (int)$c['is_active'], 'sort_order' => ++$sort]);
                $n['classes']++;
            }

            // the GL accounts, by code (one the company lacks copied, with the accounts above it)
            $src = self::accounts($from);
            $toAcc = [];
            foreach ($to->all('SELECT id, code FROM accounts') as $a) {
                $toAcc[self::key((string)$a['code'])] = (int)$a['id'];
            }
            $types = self::pairsBy($from, $to, 'account_types', 'name');
            $accCols = self::cols($to, 'accounts');
            $account = function (?int $id) use (&$account, &$toAcc, &$n, $src, $types, $accCols, $to): ?int {
                if (!$id || !isset($src[$id])) {
                    return null;
                }
                $a = $src[$id];
                $k = self::key((string)$a['code']);
                if (isset($toAcc[$k])) {
                    return $toAcc[$k];
                }
                $row = array_intersect_key($a, $accCols);
                unset($row['id'], $row['created_at'], $row['updated_at']);
                $row['parent_id'] = !empty($a['parent_id']) ? $account((int)$a['parent_id']) : null;
                if (array_key_exists('type_id', $row)) {
                    $row['type_id'] = !empty($a['type_id']) ? ($types[(int)$a['type_id']] ?? null) : null;
                }
                if (array_key_exists('bank_account_no', $row)) {
                    $row['bank_account_no'] = null;
                }
                $toAcc[$k] = $to->insert('accounts', $row);
                $n['accounts']++;
                return $toAcc[$k];
            };

            $passbooks = self::pairsBy($from, $to, 'passbook_types', 'name');
            $memberTypes = self::pairsBy($from, $to, 'member_types', 'code');
            $segments = self::pairsBy($from, $to, 'member_segments', 'name');

            // savings, share capital and time deposit products, with their rates
            $savMap = [];   // product id there => id here
            $hasSav = [];
            foreach ($to->all('SELECT id, code FROM sav_products') as $p) {
                $hasSav[self::key((string)$p['code'])] = (int)$p['id'];
            }
            $savCols = self::cols($to, 'sav_products');
            $rateCols = self::cols($to, 'sav_product_rates');
            foreach ($from->all('SELECT * FROM sav_products ORDER BY id') as $p) {
                $k = self::key((string)$p['code']);
                if (isset($hasSav[$k])) {
                    $savMap[(int)$p['id']] = $hasSav[$k];
                    continue;
                }
                $row = array_intersect_key($p, $savCols);
                unset($row['id'], $row['created_at'], $row['updated_at']);
                foreach (self::SAV_ACCOUNTS as $c) {
                    if (array_key_exists($c, $row)) {
                        $row[$c] = $account(!empty($p[$c]) ? (int)$p[$c] : null);
                    }
                }
                $row['passbook_type_id'] = !empty($p['passbook_type_id']) ? ($passbooks[(int)$p['passbook_type_id']] ?? null) : null;
                if (array_key_exists('eligible_types', $row)) {
                    $row['eligible_types'] = self::typeList((string)$p['eligible_types'], $memberTypes);
                }
                $id = $to->insert('sav_products', $row);
                $savMap[(int)$p['id']] = $id;
                foreach ($from->all('SELECT * FROM sav_product_rates WHERE product_id = :p ORDER BY id', ['p' => $p['id']]) as $r) {
                    $rr = array_intersect_key($r, $rateCols);
                    unset($rr['id']);
                    $rr['product_id'] = $id;
                    $to->insert('sav_product_rates', $rr);
                    $n['rates']++;
                }
                $n['savings']++;
            }

            // loan charges, with their ranges
            $chargeMap = [];
            $hasCharge = [];
            foreach ($to->all('SELECT id, code FROM loan_charges') as $c) {
                $hasCharge[self::key((string)$c['code'])] = (int)$c['id'];
            }
            $chargeCols = self::cols($to, 'loan_charges');
            $rangeCols = self::cols($to, 'loan_charge_ranges');
            foreach ($from->all('SELECT * FROM loan_charges ORDER BY id') as $c) {
                $k = self::key((string)$c['code']);
                if (isset($hasCharge[$k])) {
                    $chargeMap[(int)$c['id']] = $hasCharge[$k];
                    continue;
                }
                $row = array_intersect_key($c, $chargeCols);
                unset($row['id']);
                $row['account_id'] = $account(!empty($c['account_id']) ? (int)$c['account_id'] : null);
                if (array_key_exists('sav_product_id', $row)) {
                    $row['sav_product_id'] = !empty($c['sav_product_id']) ? ($savMap[(int)$c['sav_product_id']] ?? null) : null;
                }
                $id = $to->insert('loan_charges', $row);
                $chargeMap[(int)$c['id']] = $id;
                foreach ($from->all('SELECT * FROM loan_charge_ranges WHERE charge_id = :c ORDER BY id', ['c' => $c['id']]) as $r) {
                    $rr = array_intersect_key($r, $rangeCols);
                    unset($rr['id']);
                    $rr['charge_id'] = $id;
                    $to->insert('loan_charge_ranges', $rr);
                }
                $n['charges']++;
            }

            // loan products, with their rates and charges
            $hasLoan = self::keys($to, 'SELECT code FROM loan_products');
            $loanCols = self::cols($to, 'loan_products');
            $loanRateCols = self::cols($to, 'loan_product_rates');
            foreach ($from->all('SELECT * FROM loan_products ORDER BY id') as $p) {
                if (isset($hasLoan[self::key((string)$p['code'])])) {
                    continue;
                }
                $row = array_intersect_key($p, $loanCols);
                unset($row['id'], $row['created_at'], $row['updated_at']);
                foreach (self::LOAN_ACCOUNTS as $c) {
                    if (array_key_exists($c, $row)) {
                        $row[$c] = $account(!empty($p[$c]) ? (int)$p[$c] : null);
                    }
                }
                $row['passbook_type_id'] = !empty($p['passbook_type_id']) ? ($passbooks[(int)$p['passbook_type_id']] ?? null) : null;
                if (array_key_exists('req_segment_id', $row)) {
                    $row['req_segment_id'] = !empty($p['req_segment_id']) ? ($segments[(int)$p['req_segment_id']] ?? null) : null;
                }
                $id = $to->insert('loan_products', $row);
                foreach ($from->all('SELECT * FROM loan_product_rates WHERE product_id = :p ORDER BY id', ['p' => $p['id']]) as $r) {
                    $rr = array_intersect_key($r, $loanRateCols);
                    unset($rr['id']);
                    $rr['product_id'] = $id;
                    $to->insert('loan_product_rates', $rr);
                    $n['rates']++;
                }
                foreach ($from->all('SELECT * FROM loan_product_charges WHERE product_id = :p ORDER BY sort_order', ['p' => $p['id']]) as $pc) {
                    if (isset($chargeMap[(int)$pc['charge_id']])) {
                        $to->insert('loan_product_charges', ['product_id' => $id, 'charge_id' => $chargeMap[(int)$pc['charge_id']], 'sort_order' => (int)$pc['sort_order']]);
                        $n['links']++;
                    }
                }
                $n['loans']++;
            }
            return $n;
        });
        $what = self::summary($done);
        Provision::audit($to, 'setup_copied', 'company', (int)$target['id'], (string)$target['name'], mb_substr('Products and classes copied from ' . $source['name'] . ' by the Super Admin: ' . $what, 0, 255),
            [['field' => 'copied_from', 'old' => null, 'new' => $source['name']], ['field' => 'copied', 'old' => null, 'new' => $what]]);
        Master::log('company_setup_copied', (int)$target['id'], 'From ' . $source['name'] . ': ' . $what);
        return $plan + ['done' => $done, 'text' => $what];
    }

    /** "2 classes, 5 savings & deposit products, ..." */
    public static function summary(array $n): string
    {
        $parts = [];
        foreach (['classes' => ['class', 'classes'], 'savings' => ['savings & deposit product', 'savings & deposit products'], 'loans' => ['loan product', 'loan products'],
                  'charges' => ['loan charge', 'loan charges'], 'rates' => ['interest rate', 'interest rates'], 'links' => ['product charge', 'product charges'],
                  'accounts' => ['GL account', 'GL accounts']] as $k => [$one, $many]) {
            if (!empty($n[$k])) {
                $parts[] = $n[$k] . ' ' . ($n[$k] === 1 ? $one : $many);
            }
        }
        return $parts ? implode(', ', $parts) : 'nothing';
    }

    /** The companies a company may copy from: the others that are set up, by name */
    public static function sources(int $companyId): array
    {
        $out = [];
        foreach (Master::companies() as $c) {
            if ((int)$c['id'] !== $companyId && in_array($c['status'], ['active', 'inactive'], true) && (string)$c['db_name'] !== '') {
                $out[(int)$c['id']] = (string)$c['name'];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ helpers

    private static function key(string $v): string
    {
        return mb_strtoupper(trim((string)preg_replace('/\s+/u', ' ', $v)));
    }

    /** The values of a query's first column, by key() */
    private static function keys(Sql $db, string $sql): array
    {
        $out = [];
        foreach ($db->column($sql) as $v) {
            $out[self::key((string)$v)] = true;
        }
        return $out;
    }

    /** The accounts of a database by id */
    private static function accounts(Sql $db): array
    {
        $out = [];
        foreach ($db->all('SELECT * FROM accounts') as $a) {
            $out[(int)$a['id']] = $a;
        }
        return $out;
    }

    /** The columns of a table: name => true */
    private static function cols(Sql $db, string $table): array
    {
        return array_fill_keys($db->column('SELECT column_name FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = :t', ['t' => $table]), true);
    }

    /** The ids of a list there => the ids of the same names (or codes) here; [] when either has no such table */
    private static function pairsBy(Sql $from, Sql $to, string $table, string $col): array
    {
        if (!self::cols($from, $table) || !self::cols($to, $table)) {
            return [];
        }
        $here = [];
        foreach ($to->all("SELECT id, `$col` AS v FROM `$table`") as $r) {
            $here[self::key((string)$r['v'])] = (int)$r['id'];
        }
        $out = [];
        foreach ($from->all("SELECT id, `$col` AS v FROM `$table`") as $r) {
            if (isset($here[self::key((string)$r['v'])])) {
                $out[(int)$r['id']] = $here[self::key((string)$r['v'])];
            }
        }
        return $out;
    }

    /** "2,3" (member type ids there) => the ids of the same member types here; a type it lacks is left out */
    private static function typeList(string $ids, array $map): ?string
    {
        $out = [];
        foreach (array_filter(array_map('trim', explode(',', $ids)), fn($v) => $v !== '') as $id) {
            if (isset($map[(int)$id])) {
                $out[] = (string)$map[(int)$id];
            }
        }
        return $out ? implode(',', $out) : null;
    }
}
