<?php
declare(strict_types=1);

/**
 * Members & Others > Imported Records: what the imports brought over from the former system, and only that, corrected
 * or deleted after the import.
 *
 *  Savings        the savings and share capital balances of Opening Balances Import, Import Savings and Consolidated
 *                 Import (their entries on the member's account, ref_type "import"). The amount is changed or deleted
 *                 while that entry is not printed on the passbook (nor a later line of the account).
 *  Loans          the loans of Opening Balances Import, Import Loans and Consolidated Import (release mode "opening").
 *                 While nothing of the loan is printed on its passbook and nothing has happened on it since the import
 *                 (a collection, an adjustment, an interest accrual ...), its amounts and its terms are corrected (the
 *                 schedule is made again, as the import makes it: a mode of payment or a term corrected gives a new
 *                 amortization schedule) or it is deleted. Past due interest and penalties are added to an open
 *                 imported loan at any time (and an added one taken off while nothing was collected on it).
 *  Time deposits  the time deposits of Opening Balances Import, Import Time Deposits and Consolidated Import, while
 *                 still active with nothing accrued or withdrawn since the import: the principal and the accrued interest
 *                 at the cut-off date, the member, the term (the maturity date and value follow) and the rate; or deleted.
 *  Water bills    the bill balances of Upload Bill Balances and Consolidated Import, while nothing is collected on them:
 *                 the amount and the member or customer (the water-service account); or deleted.
 *
 * The ledgers stay in agreement. An import posted one journal voucher for many members: a correction never changes it,
 * it posts its own adjusting voucher on the date of the import (the cut-off date, so the balances at that date are
 * right): the member's account against the offset account of the import. A water bill balance has its own invoice:
 * it is voided and the corrected invoice "<no>-Rn" posted, on the bill date, against the Legacy Water Balances Clearing
 * account (an opening balance), as the upload made it. A period closed refuses either. Every correction is kept in
 * import_corrections with what it was, what it became, the voucher or invoices and the reason, and in the audit trail.
 *
 * Version 78 (workbook v35): many records of a kind deleted at once (Delete selected): the records ticked, or every one
 * the filters find, with one reason. Each record is deleted on its own as Delete deletes it (its own voucher or voided
 * invoice, its line in import_corrections and in the audit trail); a record that can no longer be deleted is left as it
 * is and listed with why (deleteMany).
 */
final class ImportedRecords
{
    public const PAGE = 'coop.imported_records';

    /** kind => [title, one record, icon] */
    public const KINDS = [
        'savings' => ['Savings', 'savings balance', 'piggy-bank'],
        'loans'   => ['Loans', 'loan', 'cash-coin'],
        'td'      => ['Time Deposits', 'time deposit', 'safe2'],
        'water'   => ['Water Bills', 'bill balance', 'droplet-half'],
    ];

    public const PAGE_ROWS = 50;

    /** The most records one Delete selected takes (every record the filters find), and how many go in one request */
    public const BULK_MAX = 20000;
    public const BULK_CHUNK = 50;

    /** a reason shorter than this is not a reason */
    public const MIN_REASON = 5;

    /** The loan ledger entries a correction of the loan keeps or rebuilds; any other entry means the loan has moved on */
    private const LOAN_CHARGE_KINDS = ['pastdue', 'penalty'];

    private static ?bool $ready = null;

    /** False until the update script 2027_05_30_imported_records.sql has been run */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                DB::value('SELECT COUNT(*) FROM import_corrections WHERE 1 = 0');
                self::$ready = true;
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function reset(): void
    {
        self::$ready = null;
    }

    // ================================================================== shared

    /** The import that posted a voucher (coop_imports), null when none did */
    public static function importOf(?int $txnId): ?array
    {
        if (!$txnId) {
            return null;
        }
        return DB::row('SELECT * FROM coop_imports WHERE txn_id = :t ORDER BY id LIMIT 1', ['t' => $txnId]);
    }

    /** Which import page made a coop_imports row */
    public static function sourceLabel(?array $ci): string
    {
        if (!$ci) {
            return 'Import';
        }
        $s = json_decode((string)($ci['summary_json'] ?? ''), true) ?: [];
        if (isset($s['gl'])) {
            return 'Opening Balances Import';
        }
        if (preg_match('/^CI-\d+/', trim((string)($ci['file_name'] ?? '')))) {
            return 'Consolidated Import';
        }
        return ['savings' => 'Import Savings', 'time_deposits' => 'Import Time Deposits', 'loans' => 'Import Loans'][$ci['kind']] ?? 'Import';
    }

    /** The file of an import without the batch no. a Consolidated Import puts before it */
    public static function fileOf(?string $file): string
    {
        return trim((string)preg_replace('/^CI-\d+\s+/', '', trim((string)$file)));
    }

    /** The batch no. of a Consolidated Import file (CI-00001), '' for another import */
    public static function batchOf(?string $file): string
    {
        return preg_match('/^(CI-\d+)/', trim((string)$file), $m) ? $m[1] : '';
    }

    /** Why a date cannot take a correction (a period closed), null when it can */
    public static function closedProblem(string $date): ?string
    {
        $closing = Settings::closingDate();
        if ($closing && $date <= $closing && !Access::special('closed_period_changes')) {
            return 'Its date, ' . fdate($date) . ', is in a closed period (the books are closed through ' . fdate($closing) . '): a correction is dated on the date of the import.';
        }
        return null;
    }

    private static function reason(string $reason): string
    {
        $reason = trim(preg_replace('/\s+/', ' ', $reason));
        if (mb_strlen($reason) < self::MIN_REASON) {
            fail('Write the reason for the correction (it is kept with it).');
        }
        return mb_substr($reason, 0, 255);
    }

    private static function amount($v, string $what, bool $zeroOk = false): string
    {
        $raw = trim(str_replace([',', '₱', ' '], '', (string)$v));
        if ($raw === '' && $zeroOk) {
            return '0.00';
        }
        if (!preg_match('/^-?\d+(\.\d+)?$/', $raw)) {
            fail('The ' . $what . ' "' . trim((string)$v) . '" is not an amount.');
        }
        $n = Dec::round($raw, 2);
        if (Dec::isNeg($n)) {
            fail('The ' . $what . ' cannot be negative.');
        }
        if (!$zeroOk && !Dec::isPos($n)) {
            fail('The ' . $what . ' must be more than zero.');
        }
        if (Dec::cmp($n, '999999999.99') > 0) {
            fail('The ' . $what . ' is too large.');
        }
        return Dec::fix($n);
    }

    /** The class of the member's line on the import voucher (the correction goes in the same class) */
    private static function classOf(?int $txnId, int $accountId, ?int $memberId): ?int
    {
        if (!$txnId) {
            return null;
        }
        $on = $memberId ? (int)DB::value('SELECT other_name_id FROM members WHERE id = :m', ['m' => $memberId]) : 0;
        $c = $on ? DB::value('SELECT class_id FROM journal_lines WHERE txn_id = :t AND account_id = :a AND other_name_id = :o AND class_id IS NOT NULL LIMIT 1', ['t' => $txnId, 'a' => $accountId, 'o' => $on]) : null;
        $c = $c ?: DB::value('SELECT class_id FROM journal_lines WHERE txn_id = :t AND account_id = :a AND class_id IS NOT NULL LIMIT 1', ['t' => $txnId, 'a' => $accountId]);
        $c = $c ?: DB::value('SELECT class_id FROM transactions WHERE id = :t', ['t' => $txnId]);
        return $c ? (int)$c : null;
    }

    /**
     * Posts the adjusting voucher of a correction (a cooperative journal voucher on the date of the import) from signed
     * amounts by account: [account_id, member_id|null, signed amount (+ debit, - credit), memo]. The offset account takes
     * what is left. Returns the voucher id, null when nothing moves.
     */
    private static function postCorrection(string $date, string $memo, array $moves, int $offsetAccountId, ?int $classId, string $reason): ?int
    {
        $lines = [];
        $net = '0';
        foreach ($moves as [$accountId, $memberId, $amount, $lineMemo]) {
            $amount = Dec::round($amount, 2);
            if (Dec::isZero($amount)) {
                continue;
            }
            $lines[] = ['account_id' => (int)$accountId, Dec::isPos($amount) ? 'debit' : 'credit' => Dec::abs($amount), 'memo' => mb_substr($lineMemo, 0, 255), 'member_id' => $memberId];
            $net = Dec::add($net, $amount, 2);
        }
        if (!$lines) {
            return null;
        }
        if (!Dec::isZero($net)) {
            $lines[] = ['account_id' => $offsetAccountId, Dec::isPos($net) ? 'credit' : 'debit' => Dec::abs($net), 'memo' => mb_substr('Offset of the import: ' . $memo, 0, 255)];
        }
        if ($p = self::closedProblem($date)) {
            fail($p);
        }
        return CoopLedger::withClass($classId, fn() => CoopLedger::post('coop_jv', ['txn_date' => $date, 'memo' => mb_substr($memo, 0, 255), 'reason' => $reason], $lines));
    }

    /** Keeps a correction (import_corrections) and returns its id */
    private static function log(string $kind, string $action, int $recordId, string $ref, string $who, string $summary, array $before, array $after, ?string $amtBefore, ?string $amtAfter,
                                ?int $txnId, string $reason, ?int $subId = null, ?string $docs = null): int
    {
        return DB::insert('import_corrections', [
            'kind' => $kind, 'action' => $action, 'record_id' => $recordId, 'sub_id' => $subId, 'ref' => mb_substr($ref, 0, 60), 'member_name' => mb_substr($who, 0, 190) ?: null,
            'summary' => mb_substr($summary, 0, 255), 'before_json' => json_encode($before, JSON_UNESCAPED_UNICODE), 'after_json' => json_encode($after, JSON_UNESCAPED_UNICODE),
            'amount_before' => $amtBefore !== null ? Dec::fix($amtBefore) : null, 'amount_after' => $amtAfter !== null ? Dec::fix($amtAfter) : null,
            'txn_id' => $txnId, 'doc_refs' => $docs !== null ? mb_substr($docs, 0, 255) : null, 'reason' => $reason, 'created_by' => Auth::id(), 'created_at' => date('Y-m-d H:i:s'),
        ]);
    }

    /** The correction that posted a voucher (CoopLedger::voidBlockers: such a voucher is not voided on its own) */
    public static function correctionOf(int $txnId): ?array
    {
        if (!self::ready()) {
            return null;
        }
        return DB::row('SELECT * FROM import_corrections WHERE txn_id = :t ORDER BY id LIMIT 1', ['t' => $txnId]);
    }

    /** The corrections made, newest first (the history of the page) */
    public static function history(array $f, int $page): array
    {
        $where = ['1 = 1'];
        $params = [];
        if (!empty($f['kind']) && isset(self::KINDS[$f['kind']])) {
            $where[] = 'c.kind = :k';
            $params['k'] = $f['kind'];
        }
        if (trim((string)($f['q'] ?? '')) !== '') {
            $where[] = '(c.ref LIKE :q1 OR c.member_name LIKE :q2 OR c.summary LIKE :q3)';
            $params += ['q1' => '%' . trim($f['q']) . '%', 'q2' => '%' . trim($f['q']) . '%', 'q3' => '%' . trim($f['q']) . '%'];
        }
        $w = implode(' AND ', $where);
        $total = (int)DB::value("SELECT COUNT(*) FROM import_corrections c WHERE $w", $params);
        $page = max(1, min($page, (int)ceil(max(1, $total) / self::PAGE_ROWS)));
        $rows = DB::all("SELECT c.*, u.full_name, u.username, t.txn_no, t.txn_type, t.is_voided AS txn_voided
                           FROM import_corrections c LEFT JOIN users u ON u.id = c.created_by LEFT JOIN transactions t ON t.id = c.txn_id
                          WHERE $w ORDER BY c.id DESC LIMIT " . self::PAGE_ROWS . ' OFFSET ' . (($page - 1) * self::PAGE_ROWS), $params);
        return ['rows' => $rows, 'total' => $total, 'page' => $page];
    }

    /**
     * The imports a kind of record comes from (version 68: the tabs of the list), key => label. "ci" is Consolidated
     * Import, "own" the import page of the kind itself, "obi" Opening Balances Import; ImportedRecords::sourceLabel()
     * names a record's import the same way.
     */
    public const SOURCES = [
        'savings' => ['ci' => 'Consolidated Import', 'own' => 'Import Savings', 'obi' => 'Opening Balances Import'],
        'loans'   => ['ci' => 'Consolidated Import', 'own' => 'Import Loans', 'obi' => 'Opening Balances Import'],
        'td'      => ['ci' => 'Consolidated Import', 'own' => 'Import Time Deposits', 'obi' => 'Opening Balances Import'],
        'water'   => ['ci' => 'Consolidated Import', 'own' => 'Upload Bill Balances'],
    ];

    /** The product filter of each kind (version 68): [label, the choice of all] */
    public const PRODUCT_FILTER = [
        'savings' => ['Savings product', 'All savings products'],
        'loans'   => ['Loan product', 'All loan products'],
        'td'      => ['Time deposit product', 'All time deposit products'],
        'water'   => ['Bill code', 'All bill codes'],
    ];

    /** The water filter's choice of the bills without a bill code (a fixed share capital balance) */
    public const NO_BILL_CODE = 'none';

    /** How many records each kind has on file */
    public static function counts(): array
    {
        $out = [];
        foreach (array_keys(self::KINDS) as $k) {
            $x = self::query($k, ['status' => 'open']);
            $out[$k] = $x ? (int)DB::value('SELECT COUNT(*) ' . $x['from'], $x['params']) : 0;
        }
        return $out;
    }

    /** The filters of the list, cleaned: q, status (open | deleted), src (a key of SOURCES or ''), product ('' | an id | 'none') */
    public static function filters(string $kind, array $in): array
    {
        $src = (string)($in['src'] ?? '');
        $product = trim((string)($in['product'] ?? ''));
        if ($product !== '' && !ctype_digit($product) && !($kind === 'water' && $product === self::NO_BILL_CODE)) {
            $product = '';
        }
        return [
            'q' => trim((string)($in['q'] ?? '')),
            'status' => ($in['status'] ?? 'open') === 'deleted' ? 'deleted' : 'open',
            'src' => isset(self::SOURCES[$kind][$src]) ? $src : '',
            'product' => $product === '0' ? '' : $product,
        ];
    }

    /**
     * The records of a kind, a page at a time. $f: q (a name, member no., account / loan / certificate / bill no.,
     * product or bill code), status (open: still on file; deleted), src (the import: a key of SOURCES), product (the
     * savings, loan or time deposit product id, or the bill code id of a water bill; "none": the bills without one).
     * Each row carries 'lock' (why it can no longer be corrected, null when it can).
     */
    public static function list(string $kind, array $f, int $page): array
    {
        if (!isset(self::KINDS[$kind])) {
            fail('Unknown kind of record.');
        }
        $x = self::query($kind, $f);
        if (!$x) {
            return ['rows' => [], 'total' => 0, 'page' => 1];
        }
        $total = (int)DB::value('SELECT COUNT(*) ' . $x['from'], $x['params']);
        $page = max(1, min($page, (int)ceil(max(1, $total) / self::PAGE_ROWS)));
        $rows = DB::all('SELECT ' . $x['select'] . ' ' . $x['from'] . ' ORDER BY ' . $x['order'] . ' LIMIT ' . self::PAGE_ROWS . ' OFFSET ' . (($page - 1) * self::PAGE_ROWS), $x['params']);
        foreach ($rows as &$r) {
            $r = match ($kind) {
                'savings' => self::savingsRow($r),
                'loans' => self::loanRow($r),
                'td' => self::tdRow($r),
                'water' => self::waterRow($r),
            };
        }
        unset($r);
        return ['rows' => $rows, 'total' => $total, 'page' => $page];
    }

    /** How many records of a kind each import brought (the tabs of the list): src => count, the other filters kept */
    public static function sourceCounts(string $kind, array $f): array
    {
        $out = array_fill_keys(array_keys(self::SOURCES[$kind] ?? []), 0);
        $x = self::query($kind, $f, ['src']);
        if (!$x) {
            return $out;
        }
        // grouped outside (the expression holds subqueries, which a GROUP BY of its own would not match on MySQL 8)
        foreach (DB::all('SELECT x.src, COUNT(*) AS n FROM (SELECT ' . $x['src'] . ' AS src ' . $x['from'] . ') x GROUP BY x.src', $x['params']) as $r) {
            if (isset($out[$r['src']])) {
                $out[$r['src']] += (int)$r['n'];
            }
        }
        return $out;
    }

    /**
     * The choices of the product filter: the products (or bill codes) the records of a kind have, as filtered by the
     * status and the import, value => [label, count]. The choice made stays a choice when no record has it.
     */
    public static function productOptions(string $kind, array $f): array
    {
        $x = self::query($kind, $f, ['product', 'q']);
        $out = [];
        if ($x) {
            foreach (DB::all('SELECT ' . $x['product'] . ' AS v, ' . $x['product_code'] . ' AS code, ' . $x['product_name'] . ' AS name, COUNT(*) AS n ' . $x['from']
                    . ' GROUP BY ' . $x['product'] . ', ' . $x['product_code'] . ', ' . $x['product_name'], $x['params']) as $r) {
                $v = $r['v'] === null ? self::NO_BILL_CODE : (string)$r['v'];
                $out[$v] = [$r['v'] !== null && trim((string)$r['code']) === '' ? self::productName($kind, $v)
                    : self::productLabel($kind, $r['v'] === null ? null : (string)$r['code'], (string)$r['name']), (int)$r['n']];
            }
        }
        $chosen = (string)($f['product'] ?? '');
        if ($chosen !== '' && !isset($out[$chosen])) {
            $out[$chosen] = [self::productName($kind, $chosen), 0];
        }
        uasort($out, fn($a, $b) => strnatcasecmp($a[0], $b[0]));
        if (isset($out[self::NO_BILL_CODE])) {
            // the bills without a bill code last
            $none = $out[self::NO_BILL_CODE];
            unset($out[self::NO_BILL_CODE]);
            $out[self::NO_BILL_CODE] = $none;
        }
        return $out;
    }

    /** A product as the filter names it: "code name" ("CODE: name" for a bill code; its name alone when it has no code) */
    private static function productLabel(string $kind, ?string $code, string $name): string
    {
        $code = trim((string)$code);
        $name = trim(preg_replace('/\s+/', ' ', $name));
        if ($kind === 'water') {
            if ($code === '') {
                return 'No bill code (fixed share capital)';
            }
            return $name !== '' && strcasecmp($name, $code) !== 0 ? $code . ': ' . $name : $code;
        }
        return $code !== '' && strcasecmp($code, $name) !== 0 ? $code . ' ' . $name : ($name ?: $code);
    }

    /** The label of a product (or bill code) by its id, for a choice that no record has */
    private static function productName(string $kind, string $v): string
    {
        if ($kind === 'water') {
            if ($v === self::NO_BILL_CODE) {
                return self::productLabel('water', null, '');
            }
            $c = self::waterReady() ? DB::row('SELECT code, description FROM bill_codes WHERE code_id = :i', ['i' => (int)$v]) : null;
            return $c && trim((string)$c['code']) !== '' ? self::productLabel('water', (string)$c['code'], (string)$c['description']) : 'Bill code #' . (int)$v;
        }
        $p = DB::row('SELECT code, name FROM ' . ($kind === 'loans' ? 'loan_products' : 'sav_products') . ' WHERE id = :i', ['i' => (int)$v]);
        return $p && trim($p['code'] . $p['name']) !== '' ? self::productLabel($kind, (string)$p['code'], (string)$p['name']) : 'Product #' . (int)$v;
    }

    // ================================================================== Print, Save as PDF, Export to Excel (version 69)

    /** The most records one printout or export holds */
    public const EXPORT_MAX = 20000;

    /** How many records of a kind the filters find */
    public static function total(string $kind, array $f): int
    {
        $x = isset(self::KINDS[$kind]) ? self::query($kind, $f) : null;
        return $x ? (int)DB::value('SELECT COUNT(*) ' . $x['from'], $x['params']) : 0;
    }

    /** Every record of a kind the filters find, as list() gives them a page at a time (at most EXPORT_MAX) */
    public static function allRows(string $kind, array $f): array
    {
        $x = isset(self::KINDS[$kind]) ? self::query($kind, $f) : null;
        if (!$x) {
            return [];
        }
        $out = [];
        foreach (DB::all('SELECT ' . $x['select'] . ' ' . $x['from'] . ' ORDER BY ' . $x['order'] . ' LIMIT ' . self::EXPORT_MAX, $x['params']) as $r) {
            $out[] = match ($kind) {
                'savings' => self::savingsRow($r),
                'loans' => self::loanRow($r),
                'td' => self::tdRow($r),
                'water' => self::waterRow($r),
            };
        }
        return $out;
    }

    /** The product (or bill code) of the filter in words, as its choice reads: "02 Salary Loan", "CONNECTION FEE: New connection" */
    public static function productText(string $kind, string $v): string
    {
        return $v === '' ? self::PRODUCT_FILTER[$kind][1] : self::productName($kind, $v);
    }

    /** The filters in words, for the heading of a printout or an export: "Import: Consolidated Import; Loan product: 02 Salary Loan; Show: On file" */
    public static function showing(string $kind, array $f): string
    {
        $f = self::filters($kind, $f);
        $parts = ['Import: ' . ($f['src'] !== '' ? self::SOURCES[$kind][$f['src']] : 'All imports')];
        if ($f['product'] !== '') {
            $parts[] = self::PRODUCT_FILTER[$kind][0] . ': ' . self::productText($kind, $f['product']);
        }
        if ($f['q'] !== '') {
            $parts[] = 'Find: ' . $f['q'];
        }
        $parts[] = 'Show: ' . ($f['status'] === 'deleted' ? 'Deleted' : 'On file');
        return implode('; ', $parts);
    }

    // ================================================================== Delete selected (version 78, workbook v35)

    /**
     * The records still on file that the filters find, in the order of the list (at most BULK_MAX): the ids Delete
     * selected takes when every record found is chosen. Whether each one can still be deleted is checked as it is deleted.
     *
     * @return array{ids:int[], total:int}
     */
    public static function ids(string $kind, array $f): array
    {
        if (!isset(self::KINDS[$kind])) {
            fail('Unknown kind of record.');
        }
        $f = ['status' => 'open'] + self::filters($kind, $f);
        $f['status'] = 'open';
        $x = self::query($kind, $f);
        if (!$x) {
            return ['ids' => [], 'total' => 0];
        }
        $total = (int)DB::value('SELECT COUNT(*) ' . $x['from'], $x['params']);
        $ids = array_map('intval', DB::column('SELECT ' . $x['id'] . ' ' . $x['from'] . ' ORDER BY ' . $x['order'] . ' LIMIT ' . self::BULK_MAX, $x['params']));
        return ['ids' => $ids, 'total' => $total];
    }

    /**
     * Deletes many records of a kind with one reason, each on its own as its Delete does (deleteSavings, deleteTd,
     * deleteLoan, deleteBill): its voucher, its line in import_corrections and the audit trail. A record that cannot be
     * deleted (corrected since, collected on, printed on its passbook, a closed period ...) stays as it is and is listed
     * with why; the others are deleted all the same.
     *
     * @return array{deleted: array<int, array{id:int, message:string}>, failed: array<int, array{id:int, ref:string, error:string}>}
     */
    public static function deleteMany(string $kind, array $ids, string $reason): array
    {
        if (!isset(self::KINDS[$kind])) {
            fail('Unknown kind of record.');
        }
        $reason = self::reason($reason);
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0)));
        if (!$ids) {
            fail('Tick the records to delete first.');
        }
        if (count($ids) > self::BULK_CHUNK) {
            fail('At most ' . self::BULK_CHUNK . ' records are deleted in one request.');
        }
        @set_time_limit(300);
        $out = ['deleted' => [], 'failed' => []];
        foreach ($ids as $id) {
            try {
                $r = match ($kind) {
                    'savings' => self::deleteSavings($id, $reason),
                    'td' => self::deleteTd($id, $reason),
                    'loans' => self::deleteLoan($id, $reason),
                    'water' => self::deleteBill($id, $reason),
                };
                $out['deleted'][] = ['id' => $id, 'message' => (string)$r['message']];
            } catch (UserError $e) {
                if (DB::inTransaction()) {
                    DB::rollBack();
                }
                $out['failed'][] = ['id' => $id, 'ref' => self::refOf($kind, $id), 'error' => $e->getMessage()];
            } catch (Throwable $e) {
                if (DB::inTransaction()) {
                    DB::rollBack();
                }
                error_log('[ImportedRecords::deleteMany] ' . $kind . ' ' . $id . ': ' . $e->getMessage());
                $out['failed'][] = ['id' => $id, 'ref' => self::refOf($kind, $id), 'error' => 'It could not be deleted (an error of the server; it is noted in the error log).'];
            }
        }
        return $out;
    }

    /** A record in a few words (its number and member), for the list of the records that were not deleted */
    public static function refOf(string $kind, int $id): string
    {
        try {
            switch ($kind) {
                case 'savings':
                    $r = DB::row('SELECT a.account_no, m.full_name FROM sav_txns s JOIN sav_accounts a ON a.id = s.account_id JOIN members m ON m.id = a.member_id WHERE s.id = :i', ['i' => $id]);
                    return $r ? 'Account ' . $r['account_no'] . ', ' . $r['full_name'] : 'Savings balance #' . $id;
                case 'td':
                    $r = DB::row('SELECT t.certificate_no, m.full_name FROM td_placements t JOIN sav_accounts a ON a.id = t.account_id JOIN members m ON m.id = a.member_id WHERE t.id = :i', ['i' => $id]);
                    return $r ? 'Time deposit ' . $r['certificate_no'] . ', ' . $r['full_name'] : 'Time deposit #' . $id;
                case 'loans':
                    $r = DB::row('SELECT l.loan_no, m.full_name FROM loan_accounts l JOIN members m ON m.id = l.member_id WHERE l.id = :i', ['i' => $id]);
                    return $r ? 'Loan ' . $r['loan_no'] . ', ' . $r['full_name'] : 'Loan #' . $id;
                default:
                    if (!self::waterReady()) {
                        return 'Bill balance #' . $id;
                    }
                    $r = DB::row("SELECT u.upload_no, l.line_no, w.account_number, CONCAT_WS(', ', NULLIF(w.lastname, ''), NULLIF(w.firstname, '')) AS name
                                    FROM water_balance_upload_lines l JOIN water_balance_uploads u ON u.upload_id = l.upload_id
                                    LEFT JOIN water_accounts w ON w.pkey = l.water_account_id WHERE l.line_id = :i", ['i' => $id]);
                    return $r ? trim(($r['name'] ?: 'Account ' . $r['account_number']) . ' (' . $r['upload_no'] . ', line ' . $r['line_no'] . ')') : 'Bill balance #' . $id;
            }
        } catch (Throwable $e) {
            return '#' . $id;
        }
    }

    /**
     * The records the filters find as a table, for Print (its print preview offers Save as PDF) and Export to Excel:
     * title, showing (the filters in words), cols (key => [label, type: text | money | date, print: false for a column of
     * the Excel file only]), rows (plain values: an amount as a decimal string, a date as YYYY-MM-DD), totals (the money
     * columns added up, the first column saying how many records), count.
     */
    public static function sheet(string $kind, array $f): array
    {
        if (!isset(self::KINDS[$kind])) {
            fail('Unknown kind of record.');
        }
        $f = self::filters($kind, $f);
        $c = fn(string $label, string $type = 'text', bool $print = true) => ['label' => $label, 'type' => $type, 'print' => $print];
        $import = fn(array $r) => trim($r['source'] . ($r['batch'] ? ' ' . $r['batch'] : ''));
        $state = fn(array $r) => $r['lock'] === null ? 'Can be corrected' : rtrim((string)$r['lock'], '.');
        $num = fn($v, int $scale = 4) => rtrim(rtrim(Dec::fix($v ?? '0', $scale), '0'), '.');
        $cols = match ($kind) {
            'savings' => ['member_no' => $c('Member no.'), 'member' => $c('Member'), 'account_no' => $c('Account no.'), 'product' => $c('Savings product'),
                'cut_off' => $c('Imported', 'date'), 'import' => $c('Import'), 'file' => $c('File', 'text', false),
                'amount' => $c('Imported balance', 'money'), 'balance' => $c('Balance now', 'money'), 'state' => $c('Correction')],
            'loans' => ['member_no' => $c('Member no.'), 'member' => $c('Member'), 'loan_no' => $c('Loan no.'), 'product' => $c('Loan product'),
                'cut_off' => $c('Imported', 'date'), 'import' => $c('Import'), 'file' => $c('File', 'text', false),
                'principal' => $c('Principal balance', 'money'), 'interest' => $c('Interest balance', 'money'), 'penalty' => $c('Penalties', 'money'),
                'term' => $c('Terms'), 'maturity' => $c('Maturity', 'date'), 'state' => $c('Correction')],
            'td' => ['member_no' => $c('Member no.'), 'member' => $c('Member'), 'certificate' => $c('Certificate no.'), 'account_no' => $c('Account no.', 'text', false),
                'product' => $c('Time deposit product'), 'cut_off' => $c('Imported', 'date'), 'import' => $c('Import'), 'file' => $c('File', 'text', false),
                'principal' => $c('Principal', 'money'), 'accrued' => $c('Accrued interest', 'money'), 'term' => $c('Term'), 'maturity' => $c('Maturity', 'date'),
                'state' => $c('Correction')],
            default => ['account' => $c('Account no.'), 'name' => $c('Member / customer'), 'code' => $c('Bill code'), 'bill_name' => $c('Bill name'),
                'type' => $c('Type'), 'bill_no' => $c('Bill no.'), 'bill_date' => $c('Bill date', 'date'), 'upload' => $c('Upload'), 'import' => $c('Import'),
                'file' => $c('File', 'text', false), 'amount' => $c('Amount', 'money'), 'state' => $c('Correction')],
        };
        $rows = [];
        foreach (self::allRows($kind, $f) as $r) {
            $rows[] = match ($kind) {
                'savings' => ['member_no' => (string)$r['member_no'], 'member' => (string)$r['full_name'], 'account_no' => (string)$r['account_no'],
                    'product' => self::productLabel('savings', (string)$r['product_code'], (string)$r['product_name']), 'cut_off' => $r['cut_off'], 'import' => $import($r),
                    'file' => $r['file'], 'amount' => Dec::fix($r['amount']), 'balance' => Dec::fix($r['account_balance']), 'state' => $state($r)],
                'loans' => ['member_no' => (string)$r['member_no'], 'member' => (string)$r['full_name'], 'loan_no' => (string)$r['loan_no'],
                    'product' => self::productLabel('loans', (string)$r['product_code'], (string)$r['product_name']), 'cut_off' => $r['cut_off'], 'import' => $import($r),
                    'file' => $r['file'], 'principal' => Dec::fix($r['principal_balance']), 'interest' => Dec::fix($r['interest_balance']), 'penalty' => Dec::fix($r['penalty_balance']),
                    'term' => $num($r['term'], 2) . ' ' . $r['term_unit'] . ', ' . (Coop::MODES[$r['mode_of_payment']][0] ?? $r['mode_of_payment']) . ', ' . $num($r['rate']) . ' %',
                    'maturity' => (string)$r['due_date'], 'state' => $state($r)],
                'td' => ['member_no' => (string)$r['member_no'], 'member' => (string)$r['full_name'], 'certificate' => (string)$r['certificate_no'], 'account_no' => (string)$r['account_no'],
                    'product' => self::productLabel('td', (string)$r['product_code'], (string)$r['product_name']), 'cut_off' => $r['cut_off'], 'import' => $import($r),
                    'file' => $r['file'], 'principal' => Dec::fix($r['principal']), 'accrued' => Dec::fix($r['import_accrued']),
                    'term' => ($r['term_label'] ?: $r['term_days'] . ' days') . ', ' . $num($r['rate']) . ' %', 'maturity' => (string)$r['maturity_date'], 'state' => $state($r)],
                default => ['account' => $r['account'], 'name' => $r['name'] ?: '(account ' . $r['account'] . ')', 'code' => (string)($r['bill_code'] ?? ''),
                    'bill_name' => trim((string)($r['bill_name'] ?? '')), 'type' => $r['type_label'], 'bill_no' => $r['bill_no'], 'bill_date' => (string)$r['bill_date'],
                    'upload' => $r['upload_no'] . ', line ' . (int)$r['line_no'], 'import' => $import($r), 'file' => $r['file'], 'amount' => Dec::fix($r['amount_now']),
                    'state' => $state($r)],
            };
        }
        $totals = null;
        $money = array_keys(array_filter($cols, fn($x) => $x['type'] === 'money'));
        if ($rows) {
            $totals = array_fill_keys(array_keys($cols), '');
            $totals[array_key_first($cols)] = 'Total, ' . number_format(count($rows)) . ' ' . self::KINDS[$kind][1] . (count($rows) === 1 ? '' : 's');
            foreach ($money as $k) {
                $totals[$k] = Dec::fix(Dec::sum(array_column($rows, $k)));
            }
        }
        return ['title' => 'Imported ' . self::KINDS[$kind][0], 'showing' => self::showing($kind, $f), 'cols' => $cols, 'rows' => $rows, 'totals' => $totals, 'count' => count($rows)];
    }

    /**
     * The query of a kind's records as filtered by $f (ImportedRecords::filters; $skip leaves filters out): select
     * (the columns of a row), from (FROM ... WHERE ...), params, order, src (the import of a record: a key of SOURCES),
     * product, product_code and product_name (the product filter's value and words). Null when the kind is not installed.
     */
    private static function query(string $kind, array $f, array $skip = []): ?array
    {
        $q = in_array('q', $skip, true) ? '' : trim((string)($f['q'] ?? ''));
        $deleted = ($f['status'] ?? 'open') === 'deleted';
        $src = in_array('src', $skip, true) ? '' : (string)($f['src'] ?? '');
        $src = isset(self::SOURCES[$kind][$src]) ? $src : '';
        $product = in_array('product', $skip, true) ? '' : trim((string)($f['product'] ?? ''));
        $params = [];
        $like = function (array $cols) use ($q, &$params): string {
            $parts = [];
            foreach ($cols as $i => $c) {
                $params['q' . $i] = '%' . $q . '%';
                $parts[] = "$c LIKE :q$i";
            }
            return '(' . implode(' OR ', $parts) . ')';
        };
        // the import page of a coop_imports row, as sourceLabel() names it
        $srcOf = fn(string $ci) => "(CASE WHEN $ci.id IS NULL THEN 'own' WHEN $ci.summary_json LIKE '{\"gl\":%' THEN 'obi' WHEN $ci.file_name REGEXP '^CI-[0-9]+' THEN 'ci' ELSE 'own' END)";
        [$bf, $bp] = $kind === 'water' ? ['', []] : Coop::branchFilter($kind === 'loans' ? 'l.branch_id' : 'a.branch_id');
        $params += $bp;
        $where = [];
        switch ($kind) {
            case 'savings':
                $select = 's.*, a.account_no, a.status AS account_status, a.balance AS account_balance, a.hold_amount, a.member_id, a.product_id, p.code AS product_code, p.name AS product_name,
                       p.product_type, m.member_no, m.full_name';
                // the import of the entry: the first import that posted its voucher (ImportedRecords::importOf)
                $from = "FROM sav_txns s JOIN sav_accounts a ON a.id = s.account_id JOIN sav_products p ON p.id = a.product_id JOIN members m ON m.id = a.member_id
                         LEFT JOIN coop_imports ci ON ci.id = (SELECT MIN(c2.id) FROM coop_imports c2 WHERE c2.txn_id = s.txn_id)
                        WHERE s.ref_type = 'import' AND s.is_voided = " . ($deleted ? '1' : '0') . $bf;
                $srcExpr = $srcOf('ci');
                [$prod, $prodCode, $prodName] = ['a.product_id', 'p.code', 'p.name'];
                if ($q !== '') {
                    $where[] = $like(['m.full_name', 'm.member_no', 'a.account_no', 'p.name', 'p.code']);
                }
                $order = 'm.full_name, a.account_no, s.id';
                break;
            case 'td':
                $select = 't.*, a.account_no, a.status AS account_status, a.member_id, a.product_id, p.code AS product_code, p.name AS product_name, m.member_no, m.full_name,
                       ci.as_of, ci.file_name AS import_file, ci.summary_json, ci.kind AS import_kind, ci.created_at AS imported_at';
                $from = "FROM td_placements t JOIN coop_imports ci ON ci.txn_id = t.placement_txn_id AND ci.kind = 'time_deposits'
                          JOIN sav_accounts a ON a.id = t.account_id JOIN sav_products p ON p.id = a.product_id JOIN members m ON m.id = a.member_id
                         WHERE t.status " . ($deleted ? "= 'cancelled'" : "<> 'cancelled'") . $bf;
                $srcExpr = $srcOf('ci');
                [$prod, $prodCode, $prodName] = ['a.product_id', 'p.code', 'p.name'];
                if ($q !== '') {
                    $where[] = $like(['m.full_name', 'm.member_no', 't.certificate_no', 'a.account_no', 'p.name', 'p.code']);
                }
                $order = 'm.full_name, t.certificate_no';
                break;
            case 'loans':
                $select = 'l.*, m.member_no, m.full_name, p.code AS product_code, p.name AS product_name';
                // the import of the loan (ImportedRecords::loanRow): the voucher of its first release entry, or of the loan
                $from = "FROM loan_accounts l JOIN members m ON m.id = l.member_id JOIN loan_products p ON p.id = l.product_id
                          LEFT JOIN loan_txns rel ON rel.id = (SELECT MIN(x.id) FROM loan_txns x WHERE x.loan_id = l.id AND x.kind = 'release')
                          LEFT JOIN coop_imports ci ON ci.id = (SELECT MIN(c2.id) FROM coop_imports c2 WHERE c2.txn_id = COALESCE(NULLIF(rel.txn_id, 0), NULLIF(l.release_txn_id, 0)))
                         WHERE l.release_mode = 'opening' AND l.status " . ($deleted ? "= 'cancelled'" : "<> 'cancelled'") . $bf;
                // a loan of the former system without a voucher (nothing for the general ledger) is found in its import by its
                // number; an opening balance without one is of Opening Balances Import
                $srcExpr = "(CASE WHEN ci.id IS NOT NULL THEN " . $srcOf('ci') . "
                                  WHEN rel.memo LIKE 'Former system%' THEN COALESCE((SELECT " . $srcOf('c3') . " FROM coop_imports c3
                                       WHERE c3.kind = 'loans' AND c3.summary_json LIKE CONCAT('%\"', l.loan_no, '\"%') ORDER BY c3.id DESC LIMIT 1), 'own')
                                  ELSE 'obi' END)";
                [$prod, $prodCode, $prodName] = ['l.product_id', 'p.code', 'p.name'];
                if ($q !== '') {
                    $where[] = $like(['m.full_name', 'm.member_no', 'l.loan_no', 'l.pn_no', 'p.name', 'p.code']);
                }
                $order = 'm.full_name, l.loan_no';
                break;
            default:
                if (!self::waterReady()) {
                    return null;
                }
                $sc = self::scReady();
                $state = "CASE l.billing_type
                            WHEN 'water' THEN (CASE WHEN wb.reading_id IS NULL OR COALESCE(wb.bill_lifecycle_status, 'active') = 'deleted' THEN 'deleted' ELSE 'open' END)
                            WHEN 'one_time' THEN (CASE WHEN ob.status IN ('cancelled','deleted') OR COALESCE(ob.bill_lifecycle_status, 'active') = 'deleted' THEN 'deleted' ELSE 'open' END)
                            WHEN 'recurring' THEN (CASE WHEN rb.status IN ('cancelled','deleted') OR COALESCE(rb.bill_lifecycle_status, 'active') = 'deleted' THEN 'deleted' ELSE 'open' END)
                            WHEN 'installment' THEN (CASE WHEN ib.status IN ('cancelled','deleted') OR COALESCE(ib.bill_lifecycle_status, 'active') = 'deleted' THEN 'deleted' ELSE 'open' END)
                            " . ($sc ? "WHEN 'share_capital' THEN (CASE WHEN sb.status = 'cancelled' THEN 'deleted' ELSE 'open' END)" : '') . "
                            ELSE 'deleted' END";
                $select = 'l.*, u.upload_no, u.file_name AS upload_file, u.created_at AS uploaded_at, w.account_number, w.lastname, w.firstname, w.middlename, w.status AS account_status,
                       c.code AS bill_code, c.description AS bill_name';
                $from = "FROM water_balance_upload_lines l JOIN water_balance_uploads u ON u.upload_id = l.upload_id
                          LEFT JOIN water_accounts w ON w.pkey = l.water_account_id LEFT JOIN bill_codes c ON c.code_id = l.bill_code_id
                          LEFT JOIN one_time_bills ob ON l.billing_type = 'one_time' AND ob.bill_id = l.bill_id
                          LEFT JOIN recurring_bills rb ON l.billing_type = 'recurring' AND rb.bill_id = l.bill_id
                          LEFT JOIN installment_bills ib ON l.billing_type = 'installment' AND ib.installment_id = l.bill_id
                          LEFT JOIN bill_readings wb ON l.billing_type = 'water' AND wb.reading_id = l.bill_id
                          " . ($sc ? "LEFT JOIN share_capital_bills sb ON l.billing_type = 'share_capital' AND sb.bill_id = l.bill_id" : '') . "
                         WHERE ($state) = " . ($deleted ? "'deleted'" : "'open'");
                // an upload of the Consolidated Import carries its batch no. before the file's name (CI-00001 ...)
                $srcExpr = "(CASE WHEN u.file_name REGEXP '^CI-[0-9]+' THEN 'ci' ELSE 'own' END)";
                [$prod, $prodCode, $prodName] = ['l.bill_code_id', 'c.code', 'c.description'];
                if ($q !== '') {
                    $where[] = $like(['w.account_number', 'w.lastname', 'w.firstname', "CONCAT(w.lastname, ', ', w.firstname)", 'c.code', 'c.description', 'u.upload_no']);
                }
                $order = 'w.lastname, w.firstname, l.bill_date, l.line_id';
        }
        if ($src !== '') {
            $where[] = $srcExpr . ' = :src';
            $params['src'] = $src;
        }
        if ($product !== '') {
            if ($kind === 'water' && $product === self::NO_BILL_CODE) {
                $where[] = 'l.bill_code_id IS NULL';
            } else {
                $where[] = $prod . ' = :prod';
                $params['prod'] = (int)$product;
            }
        }
        return ['select' => $select, 'from' => $from . ($where ? ' AND ' . implode(' AND ', $where) : ''), 'params' => $params, 'order' => $order,
            'src' => $srcExpr, 'product' => $prod, 'product_code' => $prodCode, 'product_name' => $prodName,
            'id' => ['savings' => 's.id', 'td' => 't.id', 'loans' => 'l.id', 'water' => 'l.line_id'][$kind]];
    }

    // ================================================================== savings

    /** An imported savings balance: its entry, account, product, member and import */
    public static function savings(int $id, bool $lock = false): ?array
    {
        $s = DB::row("SELECT s.*, a.account_no, a.status AS account_status, a.balance AS account_balance, a.hold_amount, a.member_id, a.product_id, a.branch_id,
                             p.code AS product_code, p.name AS product_name, p.product_type, m.member_no, m.full_name
                        FROM sav_txns s JOIN sav_accounts a ON a.id = s.account_id JOIN sav_products p ON p.id = a.product_id JOIN members m ON m.id = a.member_id
                       WHERE s.id = :id AND s.ref_type = 'import'", ['id' => $id]);
        if (!$s || !Coop::branchAllowed($s['branch_id'] ? (int)$s['branch_id'] : null)) {
            return null;
        }
        if ($lock) {
            DB::row('SELECT id FROM sav_accounts WHERE id = :a FOR UPDATE', ['a' => $s['account_id']]);
            $s = array_merge($s, DB::row('SELECT credit, is_voided, pb_printed, pb_page, pb_line FROM sav_txns WHERE id = :id', ['id' => $id]));
        }
        return self::savingsRow($s);
    }

    private static function savingsRow(array $s): array
    {
        $ci = self::importOf($s['txn_id'] ? (int)$s['txn_id'] : null);
        $s['import'] = $ci;
        $s['source'] = self::sourceLabel($ci);
        $s['file'] = self::fileOf($ci['file_name'] ?? '');
        $s['batch'] = self::batchOf($ci['file_name'] ?? '');
        $s['cut_off'] = (string)$s['txn_date'];
        $s['amount'] = Dec::fix($s['credit']);
        $s['offset_account_id'] = (int)(($ci['offset_account_id'] ?? 0) ?: ($s['opposite_account_id'] ?? 0) ?: Accts::get('opening_equity'));
        $s['lock'] = (int)$s['is_voided'] === 1 ? 'Deleted.' : self::savingsLock($s);
        return $s;
    }

    /** Why an imported savings balance can no longer be changed (null when it can) */
    public static function savingsLock(array $s): ?string
    {
        if ($s['account_status'] === 'closed') {
            return 'Account ' . $s['account_no'] . ' is closed.';
        }
        if ((int)$s['pb_printed'] === 1) {
            return 'Printed on the passbook' . ($s['pb_page'] ? ' (page ' . (int)$s['pb_page'] . ', line ' . (int)$s['pb_line'] . ')' : '') . '.';
        }
        $later = DB::row('SELECT txn_date, pb_page, pb_line FROM sav_txns WHERE account_id = :a AND is_voided = 0 AND pb_printed = 1 AND (txn_date > :d OR (txn_date = :d2 AND id > :id)) ORDER BY txn_date, id LIMIT 1',
            ['a' => $s['account_id'], 'd' => $s['txn_date'], 'd2' => $s['txn_date'], 'id' => $s['id']]);
        if ($later) {
            return 'A later line of the account (' . fdate($later['txn_date']) . ') is printed on the passbook.';
        }
        return self::closedProblem((string)$s['txn_date']);
    }

    /** The lowest balance the account reaches with the imported entry at $amount ('0' leaves it out); null when never below zero */
    private static function savingsLowest(int $accountId, int $entryId, string $amount): ?string
    {
        $bal = '0';
        $min = '0';
        foreach (DB::all('SELECT id, debit, credit, is_voided FROM sav_txns WHERE account_id = :a ORDER BY txn_date, id', ['a' => $accountId]) as $r) {
            if ((int)$r['is_voided'] === 1) {
                continue;
            }
            $credit = (int)$r['id'] === $entryId ? $amount : $r['credit'];
            $bal = Dec::add(Dec::sub($bal, $r['debit']), $credit, 2);
            $min = Dec::min($min, $bal);
        }
        return Dec::isNeg($min) ? $min : null;
    }

    /** Changes an imported savings balance to $amount (more than zero) */
    public static function saveSavings(int $id, $amount, string $reason): array
    {
        $reason = self::reason($reason);
        return DB::tx(function () use ($id, $amount, $reason) {
            $s = self::savings($id, true);
            if (!$s || (int)$s['is_voided'] === 1) {
                fail('That imported savings balance is no longer on file.');
            }
            if ($s['lock']) {
                fail('Account ' . $s['account_no'] . ': ' . $s['lock']);
            }
            $new = self::amount($amount, 'amount');
            $old = Dec::fix($s['credit']);
            if (Dec::cmp($new, $old) === 0) {
                fail('The amount is the same as imported (' . Dec::money($old) . ').');
            }
            self::savingsAfford($s, $new);
            $diff = Dec::sub($new, $old, 2);
            $p = Savings::product((int)$s['product_id']);
            $memo = 'Imported savings balance corrected: account ' . $s['account_no'] . ' ' . $s['full_name'] . ', ' . Dec::money($old) . ' to ' . Dec::money($new);
            $liab = Savings::liabilityAccount($p);
            $txnId = self::postCorrection((string)$s['txn_date'], $memo, [[$liab, (int)$s['member_id'], Dec::neg($diff), $memo]], (int)$s['offset_account_id'],
                self::classOf($s['txn_id'] ? (int)$s['txn_id'] : null, $liab, (int)$s['member_id']), $reason);
            DB::update('sav_txns', ['credit' => $new], 'id = :id', ['id' => $id]);
            Savings::rebuild((int)$s['account_id']);
            $cid = self::log('savings', 'edit', $id, (string)$s['account_no'], (string)$s['full_name'], 'Savings balance ' . $s['product_name'] . ' ' . Dec::money($old) . ' to ' . Dec::money($new),
                ['amount' => $old, 'account_no' => $s['account_no'], 'cut_off' => $s['txn_date']], ['amount' => $new], $old, $new, $txnId, $reason);
            Audit::log('edit', 'sav', 'sav_txn', $id, $s['account_no'] . ' ' . $s['full_name'], ['page_key' => self::PAGE, 'reason' => $reason, 'amount' => (float)$new,
                'changes' => [['field' => 'imported balance', 'old' => $old, 'new' => $new]]]);
            return ['id' => $cid, 'txn_id' => $txnId, 'message' => 'The imported balance of account ' . $s['account_no'] . ' is now ' . Dec::money($new) . self::voucherWords($txnId) . '.'];
        });
    }

    /** Deletes an imported savings balance (the account stays, without it) */
    public static function deleteSavings(int $id, string $reason): array
    {
        $reason = self::reason($reason);
        return DB::tx(function () use ($id, $reason) {
            $s = self::savings($id, true);
            if (!$s || (int)$s['is_voided'] === 1) {
                fail('That imported savings balance is no longer on file.');
            }
            if ($s['lock']) {
                fail('Account ' . $s['account_no'] . ': ' . $s['lock']);
            }
            self::savingsAfford($s, '0');
            $old = Dec::fix($s['credit']);
            $p = Savings::product((int)$s['product_id']);
            $memo = 'Imported savings balance deleted: account ' . $s['account_no'] . ' ' . $s['full_name'] . ', ' . Dec::money($old);
            $liab = Savings::liabilityAccount($p);
            $txnId = self::postCorrection((string)$s['txn_date'], $memo, [[$liab, (int)$s['member_id'], $old, $memo]], (int)$s['offset_account_id'],
                self::classOf($s['txn_id'] ? (int)$s['txn_id'] : null, $liab, (int)$s['member_id']), $reason);
            DB::update('sav_txns', ['is_voided' => 1, 'voided_txn_id' => $txnId], 'id = :id', ['id' => $id]);
            Savings::rebuild((int)$s['account_id']);
            $cid = self::log('savings', 'delete', $id, (string)$s['account_no'], (string)$s['full_name'], 'Savings balance ' . $s['product_name'] . ' ' . Dec::money($old) . ' deleted',
                ['amount' => $old, 'account_no' => $s['account_no'], 'cut_off' => $s['txn_date']], ['amount' => '0.00', 'deleted' => true], $old, '0', $txnId, $reason);
            Audit::log('delete', 'sav', 'sav_txn', $id, $s['account_no'] . ' ' . $s['full_name'], ['page_key' => self::PAGE, 'reason' => $reason, 'amount' => (float)$old]);
            return ['id' => $cid, 'txn_id' => $txnId, 'message' => 'The imported balance of account ' . $s['account_no'] . ' (' . Dec::money($old) . ') is deleted' . self::voucherWords($txnId) . '. The account stays open.'];
        });
    }

    /** The account must not go below zero at any time, nor below what it holds, with the imported balance at $amount */
    private static function savingsAfford(array $s, string $amount): void
    {
        $low = self::savingsLowest((int)$s['account_id'], (int)$s['id'], $amount);
        if ($low !== null) {
            fail('Account ' . $s['account_no'] . ' has withdrawals since the import: with ' . Dec::money($amount) . ' imported its balance would fall to ' . Dec::money($low) . '.');
        }
        $after = Dec::add(Dec::sub($s['account_balance'], $s['credit'], 2), $amount, 2);
        if (Dec::isPos($s['hold_amount']) && Dec::cmp($after, $s['hold_amount']) < 0) {
            fail('Account ' . $s['account_no'] . ' holds ' . Dec::money($s['hold_amount']) . ' (a loan security or garnishment): its balance cannot go below it (' . Dec::money($after) . ').');
        }
    }

    private static function voucherWords(?int $txnId): string
    {
        if (!$txnId) {
            return '';
        }
        $t = Txn::load($txnId);
        return ' (adjusting voucher ' . ($t['txn_no'] ?? $txnId) . ' dated ' . fdate($t['txn_date'] ?? today()) . ')';
    }

    // ================================================================== time deposits

    /** An imported time deposit: its placement, account, product, member, import and the accrued interest of the import */
    public static function td(int $id, bool $lock = false): ?array
    {
        $t = DB::row("SELECT t.*, a.account_no, a.status AS account_status, a.member_id, a.product_id, a.branch_id, p.code AS product_code, p.name AS product_name, m.member_no, m.full_name,
                             ci.as_of, ci.file_name AS import_file, ci.summary_json, ci.kind AS import_kind, ci.created_at AS imported_at, ci.offset_account_id
                        FROM td_placements t JOIN coop_imports ci ON ci.txn_id = t.placement_txn_id AND ci.kind = 'time_deposits'
                        JOIN sav_accounts a ON a.id = t.account_id JOIN sav_products p ON p.id = a.product_id JOIN members m ON m.id = a.member_id
                       WHERE t.id = :id" . ($lock ? ' FOR UPDATE' : ''), ['id' => $id]);
        if (!$t || !Coop::branchAllowed($t['branch_id'] ? (int)$t['branch_id'] : null)) {
            return null;
        }
        if ($lock) {
            DB::row('SELECT id FROM sav_accounts WHERE id = :a FOR UPDATE', ['a' => $t['account_id']]);
        }
        return self::tdRow($t);
    }

    private static function tdRow(array $t): array
    {
        $t['import'] = ['kind' => 'time_deposits', 'file_name' => $t['import_file'], 'summary_json' => $t['summary_json']];
        $t['source'] = self::sourceLabel($t['import']);
        $t['file'] = self::fileOf($t['import_file']);
        $t['batch'] = self::batchOf($t['import_file']);
        $t['cut_off'] = (string)$t['as_of'];
        $t['offset_account_id'] = (int)(($t['offset_account_id'] ?? 0) ?: Accts::get('opening_equity'));
        // the accrued interest the import entered (on the import voucher, dated the cut-off date)
        $t['import_accrued'] = Dec::fix(DB::value('SELECT COALESCE(SUM(amount),0) FROM td_accruals WHERE placement_id = :p AND txn_id = :t', ['p' => $t['id'], 't' => $t['placement_txn_id']]));
        $t['lock'] = $t['status'] === 'cancelled' ? 'Deleted.' : self::tdLock($t);
        return $t;
    }

    /** Why an imported time deposit can no longer be changed (null when it can) */
    public static function tdLock(array $t): ?string
    {
        if ($t['status'] !== 'active') {
            return 'It is ' . (['matured' => 'matured', 'paid' => 'paid out', 'renewed' => 'renewed', 'preterminated' => 'pre-terminated'][$t['status']] ?? $t['status']) . '.';
        }
        if ((int)$t['renewed_from_id'] > 0) {
            return 'It is the renewal of another time deposit.';
        }
        $acc = DB::row('SELECT x.accrual_date, tx.txn_no FROM td_accruals x LEFT JOIN transactions tx ON tx.id = x.txn_id
                         WHERE x.placement_id = :p AND (x.txn_id IS NULL OR x.txn_id <> :t)' . (self::ready() ? ' AND NOT EXISTS (SELECT 1 FROM import_corrections c WHERE c.txn_id = x.txn_id)' : '') . '
                         ORDER BY x.accrual_date LIMIT 1', ['p' => $t['id'], 't' => $t['placement_txn_id']]);
        if ($acc) {
            return 'Interest was accrued on it since the import (' . fdate($acc['accrual_date']) . ($acc['txn_no'] ? ', voucher ' . $acc['txn_no'] : '') . ').';
        }
        try {
            if (DB::value('SELECT id FROM td_interest_payouts WHERE placement_id = :p LIMIT 1', ['p' => $t['id']])) {
                return 'Accrued interest was withdrawn from it.';
            }
        } catch (Throwable $e) {
            // the withdrawals of accrued interest are not installed
        }
        $other = DB::value('SELECT COUNT(*) FROM sav_txns WHERE account_id = :a AND is_voided = 0 AND (txn_id IS NULL OR txn_id <> :t)', ['a' => $t['account_id'], 't' => $t['placement_txn_id']]);
        if ((int)$other > 0) {
            return 'Its account ' . $t['account_no'] . ' has other entries since the import.';
        }
        return self::closedProblem((string)$t['as_of']);
    }

    /**
     * The corrected time deposit from the form ($in: member_id, principal, accrued_interest, term, rate) worked out and
     * checked: the term in days from the date deposited, the rate (blank: the product's for the principal and term), the
     * maturity date and value. Fails with the first problem.
     */
    public static function tdTerms(array $t, array $in): array
    {
        $p = Savings::product((int)$t['product_id']);
        $memberId = (int)($in['member_id'] ?? 0) ?: (int)$t['member_id'];
        $m = Coop::member($memberId);
        if (!$m) {
            fail('Choose the member.');
        }
        if ($memberId !== (int)$t['member_id']) {
            if (!Coop::branchAllowed($m['branch_id'] ? (int)$m['branch_id'] : null)) {
                fail('Member ' . $m['member_no'] . ' belongs to another branch.');
            }
            if ($m['status'] !== 'active') {
                fail('Member ' . $m['member_no'] . ' ' . $m['full_name'] . ' is ' . (Coop::MEMBER_STATUSES[$m['status']] ?? $m['status']) . ': a time deposit is an active member\'s.');
            }
            if ((int)$m['hold_flag'] === 1) {
                fail('Member ' . $m['member_no'] . ' is on hold: ' . $m['hold_reason']);
            }
            // (a time deposit of the former system: for any member type, as the import takes it)
        }
        // the principal as the former system has it (the import takes it under the minimum or above the maximum placement)
        $principal = self::amount($in['principal'] ?? '', 'principal');
        $termRaw = trim((string)($in['term'] ?? ''));
        $term = CsvImports::term($termRaw);
        if (!$term) {
            fail($termRaw === '' ? 'Enter the term.' : 'The term "' . $termRaw . '" is not a term: write days (180), months (6 months) or years (1 year).');
        }
        $opened = (string)$t['placement_date'];
        $maturity = match ($term[1]) {
            'months' => Coop::addMonths($opened, $term[0]),
            'years' => Coop::addMonths($opened, 12 * $term[0]),
            default => Coop::addDays($opened, $term[0]),
        };
        $days = Coop::daysBetween($opened, $maturity);
        if ($days <= 0) {
            fail('The term must be at least a day.');
        }
        $rateRaw = trim(str_replace(['%', ',', ' '], '', (string)($in['rate'] ?? '')));
        $rateNote = '';
        if ($rateRaw === '') {
            // the interest rate set up on the product, as the import fills it in
            $got = Savings::importRate($p, $principal, $opened, $days);
            if (!$got) {
                fail(Savings::importRateMissing($p, $principal, $days, $opened));
            }
            $rate = $got['rate'];
            $rateNote = 'the product\'s rate' . ($got['how'] !== '' ? ', ' . $got['how'] : '');
        } elseif (!preg_match('/^\d+(\.\d+)?$/', $rateRaw) || Dec::cmp($rateRaw, '100') > 0) {
            fail('The rate "' . trim((string)$in['rate']) . '" is not a rate in % a year.');
        } else {
            $rate = Dec::fix($rateRaw, 4);
        }
        $calc = TimeDeposits::compute($principal, $rate, $days, (string)$t['interest_method'], (string)$t['compounding'], (int)$t['calendar_days'] ?: 365);
        $accrued = self::amount($in['accrued_interest'] ?? '', 'accrued interest', true);
        if (Dec::cmp($accrued, $calc['interest']) > 0) {
            fail('The accrued interest (' . Dec::money($accrued) . ') is more than the interest of the whole term (' . Dec::money($calc['interest']) . ').');
        }
        return ['member' => $m, 'principal' => $principal, 'accrued' => $accrued, 'term' => $term, 'term_label' => CsvImports::termLabel($termRaw), 'days' => $days, 'rate' => $rate,
            'rate_note' => $rateNote, 'maturity_date' => $maturity, 'maturity_value' => Dec::fix($calc['maturity_value']), 'interest' => Dec::fix($calc['interest'])];
    }

    /** Corrects an imported time deposit: principal, accrued interest at the cut-off date, member, term and rate */
    public static function saveTd(int $id, array $in, string $reason): array
    {
        $reason = self::reason($reason);
        return DB::tx(function () use ($id, $in, $reason) {
            $t = self::td($id, true);
            if (!$t || $t['status'] === 'cancelled') {
                fail('That imported time deposit is no longer on file.');
            }
            if ($t['lock']) {
                fail('Time deposit ' . $t['certificate_no'] . ': ' . $t['lock']);
            }
            $n = self::tdTerms($t, $in);
            $oldP = Dec::fix($t['principal']);
            $oldA = Dec::fix($t['import_accrued']);
            $memberChanged = (int)$n['member']['id'] !== (int)$t['member_id'];
            $changes = [];
            if ($memberChanged) {
                $changes[] = ['member', $t['full_name'] . ' (' . $t['member_no'] . ')', $n['member']['full_name'] . ' (' . $n['member']['member_no'] . ')'];
            }
            if (Dec::cmp($oldP, $n['principal']) !== 0) {
                $changes[] = ['principal', Dec::money($oldP), Dec::money($n['principal'])];
            }
            if (Dec::cmp($oldA, $n['accrued']) !== 0) {
                $changes[] = ['accrued interest', Dec::money($oldA), Dec::money($n['accrued'])];
            }
            if ((int)$t['term_days'] !== $n['days']) {
                $changes[] = ['term', $t['term_label'] ?: $t['term_days'] . ' days', $n['term_label'] . ' (' . $n['days'] . ' days, matures ' . fdate($n['maturity_date']) . ')'];
            }
            if (Dec::cmp($t['rate'], $n['rate']) !== 0) {
                $changes[] = ['rate', rtrim(rtrim(Dec::fix($t['rate'], 4), '0'), '.') . ' %', rtrim(rtrim($n['rate'], '0'), '.') . ' %'];
            }
            if (!$changes) {
                fail('Nothing was changed.');
            }
            $p = Savings::product((int)$t['product_id']);
            $liab = Savings::liabilityAccount($p);
            $accAcct = (int)($p['accrued_account_id'] ?: Accts::get('deposit_interest_payable'));
            $words = implode('; ', array_map(fn($c) => $c[0] . ' ' . $c[1] . ' to ' . $c[2], $changes));
            $memo = 'Imported time deposit ' . $t['certificate_no'] . ' corrected: ' . $words;
            $moves = [];
            if ($memberChanged) {
                // the member's subsidiary lines move to the new member
                $moves[] = [$liab, (int)$t['member_id'], $oldP, 'Time deposit ' . $t['certificate_no'] . ' moved from ' . $t['member_no']];
                $moves[] = [$liab, (int)$n['member']['id'], Dec::neg($n['principal']), 'Time deposit ' . $t['certificate_no'] . ' of ' . $n['member']['member_no']];
                $moves[] = [$accAcct, (int)$t['member_id'], $oldA, 'Accrued interest ' . $t['certificate_no'] . ' moved from ' . $t['member_no']];
                $moves[] = [$accAcct, (int)$n['member']['id'], Dec::neg($n['accrued']), 'Accrued interest ' . $t['certificate_no'] . ' of ' . $n['member']['member_no']];
            } else {
                $moves[] = [$liab, (int)$t['member_id'], Dec::sub($oldP, $n['principal'], 2), 'Time deposit ' . $t['certificate_no'] . ' principal ' . Dec::money($oldP) . ' to ' . Dec::money($n['principal'])];
                $moves[] = [$accAcct, (int)$t['member_id'], Dec::sub($oldA, $n['accrued'], 2), 'Accrued interest ' . $t['certificate_no'] . ' ' . Dec::money($oldA) . ' to ' . Dec::money($n['accrued'])];
            }
            $txnId = self::postCorrection((string)$t['as_of'], $memo, $moves, (int)$t['offset_account_id'], self::classOf((int)$t['placement_txn_id'], $liab, (int)$t['member_id']), $reason);
            // the placement, its entry on the account and the accrual of the import
            DB::update('td_placements', ['principal' => $n['principal'], 'rate' => $n['rate'], 'term_days' => $n['days'], 'term_label' => mb_substr($n['term_label'], 0, 30),
                'maturity_date' => $n['maturity_date'], 'maturity_value' => $n['maturity_value']], 'id = :id', ['id' => $id]);
            DB::run("UPDATE sav_txns SET credit = :c WHERE account_id = :a AND txn_id = :t AND is_voided = 0 AND credit > 0", ['c' => $n['principal'], 'a' => $t['account_id'], 't' => $t['placement_txn_id']]);
            if ($memberChanged) {
                $acct = Savings::account((int)$t['account_id']);
                DB::update('sav_accounts', ['member_id' => (int)$n['member']['id'], 'account_no' => Coop::savAccountNo($n['member'], $p, $acct['branch_id'] ? (int)$acct['branch_id'] : null),
                    'updated_at' => date('Y-m-d H:i:s')], 'id = :id', ['id' => $t['account_id']]);
            }
            Savings::rebuild((int)$t['account_id']);
            if (Dec::isPos($n['accrued'])) {
                if (DB::value('SELECT id FROM td_accruals WHERE placement_id = :p AND txn_id = :t LIMIT 1', ['p' => $id, 't' => $t['placement_txn_id']])) {
                    DB::run('UPDATE td_accruals SET amount = :a WHERE placement_id = :p AND txn_id = :t', ['a' => $n['accrued'], 'p' => $id, 't' => $t['placement_txn_id']]);
                } else {
                    DB::insert('td_accruals', ['placement_id' => $id, 'accrual_date' => $t['as_of'], 'period_from' => $t['placement_date'], 'period_to' => $t['as_of'], 'amount' => $n['accrued'], 'txn_id' => $t['placement_txn_id']]);
                }
            } else {
                DB::run('DELETE FROM td_accruals WHERE placement_id = :p AND txn_id = :t', ['p' => $id, 't' => $t['placement_txn_id']]);
            }
            DB::run('UPDATE td_placements SET accrued_interest = (SELECT COALESCE(SUM(amount),0) FROM td_accruals WHERE placement_id = :p1) WHERE id = :p2', ['p1' => $id, 'p2' => $id]);
            $who = $memberChanged ? $n['member']['full_name'] : $t['full_name'];
            $cid = self::log('td', 'edit', $id, (string)$t['certificate_no'], $who, 'Time deposit: ' . $words,
                ['member' => $t['member_no'] . ' ' . $t['full_name'], 'principal' => $oldP, 'accrued_interest' => $oldA, 'term_days' => (int)$t['term_days'], 'term' => $t['term_label'],
                    'rate' => Dec::fix($t['rate'], 4), 'maturity_date' => $t['maturity_date'], 'maturity_value' => Dec::fix($t['maturity_value']), 'account_no' => $t['account_no']],
                ['member' => $n['member']['member_no'] . ' ' . $n['member']['full_name'], 'principal' => $n['principal'], 'accrued_interest' => $n['accrued'], 'term_days' => $n['days'],
                    'term' => $n['term_label'], 'rate' => $n['rate'], 'maturity_date' => $n['maturity_date'], 'maturity_value' => $n['maturity_value'],
                    'account_no' => (string)DB::value('SELECT account_no FROM sav_accounts WHERE id = :a', ['a' => $t['account_id']])], $oldP, $n['principal'], $txnId, $reason);
            Audit::log('edit', 'sav', 'td_placement', $id, $t['certificate_no'] . ' ' . $who, ['page_key' => self::PAGE, 'reason' => $reason, 'amount' => (float)$n['principal'],
                'changes' => array_map(fn($c) => ['field' => $c[0], 'old' => $c[1], 'new' => $c[2]], $changes)]);
            return ['id' => $cid, 'txn_id' => $txnId, 'message' => 'Time deposit ' . $t['certificate_no'] . ' corrected: ' . $words . self::voucherWords($txnId) . '.'];
        });
    }

    /** Deletes an imported time deposit: it is cancelled and its account closed, the import's entries taken back */
    public static function deleteTd(int $id, string $reason): array
    {
        $reason = self::reason($reason);
        return DB::tx(function () use ($id, $reason) {
            $t = self::td($id, true);
            if (!$t || $t['status'] === 'cancelled') {
                fail('That imported time deposit is no longer on file.');
            }
            if ($t['lock']) {
                fail('Time deposit ' . $t['certificate_no'] . ': ' . $t['lock']);
            }
            $p = Savings::product((int)$t['product_id']);
            $liab = Savings::liabilityAccount($p);
            $accAcct = (int)($p['accrued_account_id'] ?: Accts::get('deposit_interest_payable'));
            $oldP = Dec::fix($t['principal']);
            $oldA = Dec::fix($t['import_accrued']);
            $memo = 'Imported time deposit ' . $t['certificate_no'] . ' deleted: ' . $t['full_name'] . ', ' . Dec::money($oldP) . (Dec::isPos($oldA) ? ', accrued interest ' . Dec::money($oldA) : '');
            $txnId = self::postCorrection((string)$t['as_of'], $memo, [[$liab, (int)$t['member_id'], $oldP, $memo], [$accAcct, (int)$t['member_id'], $oldA, 'Accrued interest ' . $t['certificate_no'] . ' taken back']],
                (int)$t['offset_account_id'], self::classOf((int)$t['placement_txn_id'], $liab, (int)$t['member_id']), $reason);
            DB::run('UPDATE sav_txns SET is_voided = 1, voided_txn_id = :v WHERE account_id = :a AND txn_id = :t AND is_voided = 0', ['v' => $txnId, 'a' => $t['account_id'], 't' => $t['placement_txn_id']]);
            Savings::rebuild((int)$t['account_id']);
            DB::run('DELETE FROM td_accruals WHERE placement_id = :p AND txn_id = :t', ['p' => $id, 't' => $t['placement_txn_id']]);
            DB::update('td_placements', ['status' => 'cancelled', 'accrued_interest' => '0.00', 'notes' => mb_substr('Deleted on Imported Records: ' . $reason, 0, 255)], 'id = :id', ['id' => $id]);
            DB::update('sav_accounts', ['status' => 'closed', 'closed_on' => today(), 'close_reason' => mb_substr('Imported time deposit deleted: ' . $reason, 0, 255)], 'id = :id', ['id' => $t['account_id']]);
            $cid = self::log('td', 'delete', $id, (string)$t['certificate_no'], (string)$t['full_name'], 'Time deposit ' . Dec::money($oldP) . ' deleted',
                ['principal' => $oldP, 'accrued_interest' => $oldA, 'term_days' => (int)$t['term_days'], 'rate' => Dec::fix($t['rate'], 4), 'account_no' => $t['account_no']],
                ['deleted' => true], $oldP, '0', $txnId, $reason);
            Audit::log('delete', 'sav', 'td_placement', $id, $t['certificate_no'] . ' ' . $t['full_name'], ['page_key' => self::PAGE, 'reason' => $reason, 'amount' => (float)$oldP]);
            return ['id' => $cid, 'txn_id' => $txnId, 'message' => 'Time deposit ' . $t['certificate_no'] . ' (' . Dec::money($oldP) . ') is deleted' . self::voucherWords($txnId) . '; its account ' . $t['account_no'] . ' is closed.'];
        });
    }

    // ================================================================== loans

    /** An imported loan with what its import brought: the origin, the cut-off date, the voucher and its offset account */
    public static function loan(int $id, bool $lock = false): ?array
    {
        $l = DB::row("SELECT l.*, m.member_no, m.full_name, p.code AS product_code, p.name AS product_name FROM loan_accounts l JOIN members m ON m.id = l.member_id JOIN loan_products p ON p.id = l.product_id
                       WHERE l.id = :id AND l.release_mode = 'opening'" . ($lock ? ' FOR UPDATE' : ''), ['id' => $id]);
        // a record of another branch is not the user's to correct
        return $l && Coop::branchAllowed($l['branch_id'] ? (int)$l['branch_id'] : null) ? self::loanRow($l) : null;
    }

    private static function loanRow(array $l): array
    {
        $rel = DB::row("SELECT * FROM loan_txns WHERE loan_id = :l AND kind = 'release' ORDER BY id LIMIT 1", ['l' => $l['id']]);
        $l['release_entry'] = $rel;
        // Import Loans and Consolidated Import (the loan as released, what was paid on it) or Opening Balances Import (the balance at the cut-off)
        $l['origin'] = $rel && str_starts_with((string)$rel['memo'], 'Former system') ? 'former' : 'opening';
        $l['import_txn_id'] = $rel && $rel['txn_id'] ? (int)$rel['txn_id'] : ((int)$l['release_txn_id'] ?: null);
        $ci = self::importOf($l['import_txn_id']);
        if (!$ci && $l['origin'] === 'former') {
            // a loan whose import had nothing for the general ledger (no principal balance): its import by its number
            $needle = substr((string)json_encode((string)$l['loan_no']), 1, -1);
            $ci = DB::row("SELECT * FROM coop_imports WHERE kind = 'loans' AND summary_json LIKE :n ORDER BY id DESC LIMIT 1", ['n' => '%"' . $needle . '"%']);
        }
        $l['import'] = $ci;
        $l['source'] = self::sourceLabel($ci ?: ['kind' => 'loans', 'file_name' => '', 'summary_json' => $l['origin'] === 'opening' ? '{"gl":[]}' : '']);
        $l['file'] = self::fileOf($ci['file_name'] ?? '');
        $l['batch'] = self::batchOf($ci['file_name'] ?? '');
        $l['cut_off'] = (string)($ci['as_of'] ?? ($l['import_txn_id'] ? DB::value('SELECT txn_date FROM transactions WHERE id = :t', ['t' => $l['import_txn_id']]) : '') ?: $l['release_date']);
        $l['offset_account_id'] = (int)(($ci['offset_account_id'] ?? 0) ?: Accts::get('opening_equity'));
        $l['import_accrued'] = Dec::fix(DB::value("SELECT COALESCE(SUM(interest_dr),0) FROM loan_txns WHERE loan_id = :l AND kind = 'accrual' AND is_voided = 0 AND txn_id <=> :t",
            ['l' => $l['id'], 't' => $l['import_txn_id']]));
        $l['open'] = in_array($l['status'], Loans::OPEN_STATUSES, true);
        $l['lock'] = $l['status'] === 'cancelled' ? 'Deleted.' : self::loanLock($l);
        return $l;
    }

    /** The charges added on this page (past due interest, penalties) still on the loan: loan_txns rows */
    public static function loanCharges(int $loanId): array
    {
        if (!self::ready()) {
            return [];
        }
        return DB::all("SELECT x.*, c.reason, c.created_at AS added_at, u.full_name AS added_by FROM loan_txns x
                          JOIN import_corrections c ON c.kind = 'loans' AND c.action = 'charge' AND c.sub_id = x.id
                          LEFT JOIN users u ON u.id = c.created_by
                         WHERE x.loan_id = :l AND x.is_voided = 0 ORDER BY x.txn_date, x.id", ['l' => $loanId]);
    }

    /** Why the amounts and the terms of an imported loan can no longer be corrected (null when they can) */
    public static function loanLock(array $l): ?string
    {
        if (!in_array($l['status'], Loans::OPEN_STATUSES, true)) {
            return 'The loan is ' . (['paid' => 'fully paid', 'written_off' => 'written off', 'renewed' => 'renewed', 'cancelled' => 'deleted'][$l['status']] ?? $l['status']) . '.';
        }
        $printed = DB::row('SELECT txn_date, pb_page, pb_line FROM loan_txns WHERE loan_id = :l AND is_voided = 0 AND pb_printed = 1 AND pb_page IS NOT NULL ORDER BY pb_page, pb_line LIMIT 1', ['l' => $l['id']]);
        if ($printed) {
            return 'Printed on the passbook (page ' . (int)$printed['pb_page'] . ', line ' . (int)$printed['pb_line'] . ').';
        }
        if ($e = self::loanMovedOn($l)) {
            return $e;
        }
        return self::closedProblem((string)$l['cut_off']);
    }

    /** The first entry of the loan that is not the import's nor a charge: the loan has moved on since the import */
    private static function loanMovedOn(array $l): ?string
    {
        $e = DB::row("SELECT x.kind, x.txn_date, x.or_no, t.txn_no FROM loan_txns x LEFT JOIN transactions t ON t.id = x.txn_id
                       WHERE x.loan_id = :l AND x.is_voided = 0 AND x.kind <> 'release'
                         AND NOT (x.kind = 'payment' AND x.txn_id IS NULL)
                         AND NOT (x.kind IN ('pastdue', 'penalty') AND x.txn_id IS NULL)
                         AND NOT (x.kind = 'accrual' AND x.txn_id <=> :t)
                       ORDER BY x.txn_date, x.id LIMIT 1", ['l' => $l['id'], 't' => $l['import_txn_id']]);
        if (!$e) {
            return null;
        }
        $what = match ((string)$e['kind']) {
            'payment' => 'A payment was collected on it',
            'accrual' => 'Its interest was accrued',
            'correction' => 'An error correction was made on it',
            'adjustment' => 'It was adjusted (Loan Adjustments)',
            'waiver' => 'Interest or penalties were waived',
            'rebate' => 'An interest rebate was given',
            'restructure' => 'It was paid off by a new loan',
            'writeoff' => 'It was written off',
            default => Loans::ledgerKind($e) . ' was recorded on it',
        };
        $ref = $e['or_no'] ?: $e['txn_no'];
        return $what . ' on ' . fdate($e['txn_date']) . ($ref ? ' (' . $ref . ')' : '') . '.';
    }

    /** What an imported loan's import brought, as the form shows it (the values of the import page's columns) */
    public static function loanTerms(array $l): array
    {
        $rel = $l['release_entry'];
        $out = ['origin' => $l['origin'], 'cut_off' => $l['cut_off'], 'term' => rtrim(rtrim(Dec::fix($l['term']), '0'), '.') . ' ' . $l['term_unit'], 'mode' => $l['mode_of_payment'],
            'rate' => rtrim(rtrim(Dec::fix($l['rate'], 4), '0'), '.'), 'first_due' => (string)$l['start_date'], 'accrued_interest' => $l['import_accrued']];
        $p = Loans::product((int)$l['product_id']);
        if ($l['origin'] === 'opening') {
            $out += ['principal_balance' => Dec::fix($rel['principal_dr'] ?? '0'), 'interest_balance' => Dec::fix($rel['interest_dr'] ?? '0'), 'penalty_balance' => Dec::fix($rel['penalty_dr'] ?? '0')];
            // an interest balance equal to the schedule's was not given: blank, worked out again
            [, $worked] = CoopImport::openingSchedule($p, $out['principal_balance'], Dec::fix($l['rate'], 4), Dec::fix($l['term']), (string)$l['term_unit'], (string)$l['mode_of_payment'], (string)$l['start_date'], null);
            if (Dec::cmp($worked, $out['interest_balance']) === 0) {
                $out['interest_balance'] = '';
            }
            return $out;
        }
        $paid = DB::row("SELECT COALESCE(SUM(principal_cr),0) AS p, COALESCE(SUM(interest_cr),0) AS i, COALESCE(SUM(penalty_cr),0) AS pn FROM loan_txns
                          WHERE loan_id = :l AND kind = 'payment' AND txn_id IS NULL AND is_voided = 0", ['l' => $l['id']]);
        $charges = array_column(self::loanCharges((int)$l['id']), 'id');
        $notCharge = $charges ? ' AND id NOT IN (' . implode(',', array_map('intval', $charges)) . ')' : '';
        $pdiCharged = Dec::of(DB::value("SELECT COALESCE(SUM(interest_dr),0) FROM loan_txns WHERE loan_id = :l AND kind = 'pastdue' AND txn_id IS NULL AND is_voided = 0 AND txn_date = :d$notCharge",
            ['l' => $l['id'], 'd' => $l['cut_off']]));
        $penCharged = Dec::of(DB::value("SELECT COALESCE(SUM(penalty_dr),0) FROM loan_txns WHERE loan_id = :l AND kind = 'penalty' AND txn_id IS NULL AND is_voided = 0 AND txn_date = :d AND memo LIKE 'Former system%'$notCharge",
            ['l' => $l['id'], 'd' => $l['cut_off']]));
        $out += ['principal' => Dec::fix($l['principal']), 'release_date' => (string)$l['release_date'], 'amort_type' => $l['interest_method'] === 'straight' ? 'straight' : (string)$l['amort_type'],
            'principal_paid' => Dec::fix($paid['p']), 'interest_paid' => Dec::fix($paid['i']), 'penalties_paid' => Dec::fix($paid['pn'])];
        // a first due date one period after the release was not given (Import Loans works it out): blank, so a mode of
        // payment corrected gives the first due date of that mode
        if ($l['mode_of_payment'] === 'lump_sum') {
            // a lump sum: its one due date (the maturity)
            $out['first_due'] = (string)$l['due_date'];
        } elseif ($out['first_due'] === Coop::nthDue((string)$l['release_date'], (string)$l['mode_of_payment'], 1)) {
            $out['first_due'] = '';
        }
        $schedInterest = Dec::of($rel['interest_dr'] ?? '0');
        $excess = Dec::sub($out['interest_paid'], Dec::min($out['interest_paid'], $schedInterest), 2);
        $pdi = Dec::sub($pdiCharged, $excess, 2);
        $pen = Dec::sub($penCharged, $out['penalties_paid'], 2);
        // given in the file, or worked out by the program: a value the program would work out again is left blank
        $worked = self::loanRebuild($l, $out + ['past_due_interest' => '', 'overdue_penalties' => '']);
        $out['past_due_interest'] = isset($worked['res']) && Dec::cmp($worked['res']['pdi'], Dec::isNeg($pdi) ? '0' : $pdi) === 0 ? '' : Dec::fix(Dec::isNeg($pdi) ? '0' : $pdi);
        $out['overdue_penalties'] = isset($worked['res']) && Dec::cmp($worked['res']['penalty'], Dec::isNeg($pen) ? '0' : $pen) === 0 ? '' : Dec::fix(Dec::isNeg($pen) ? '0' : $pen);
        return $out;
    }

    /**
     * The loan made again from the form's values ($in, as loanTerms() gives them), not saved: ['errors' => [[field,
     * message]], 'res' (the rebuild), 'rows' (the schedule), 'balances', 'notes']. A loan of the former system is checked
     * and rebuilt by Import Loans itself (LoanImport::check), an opening balance by Opening Balances Import's schedule.
     */
    public static function loanRebuild(array $l, array $in): array
    {
        $p = Loans::product((int)$l['product_id']);
        $cut = (string)$l['cut_off'];
        $errors = [];
        if ($l['origin'] === 'former') {
            $offsetCode = (string)DB::value('SELECT code FROM accounts WHERE id = :a', ['a' => $l['offset_account_id']]);
            $amortWords = LoanImport::AMORT[(string)($in['amort_type'] ?? '')] ?? (string)($in['amort_type'] ?? '');
            $modeWords = Coop::MODES[(string)($in['mode'] ?? '')][0] ?? (string)($in['mode'] ?? '');
            $row = ['_line' => 1, 'member_code' => (string)$l['member_no'], 'member_name' => (string)$l['full_name'], 'loan_name' => (string)$p['code'],
                'principal' => (string)($in['principal'] ?? ''), 'term' => (string)($in['term'] ?? ''), 'mode' => $modeWords, 'amort_type' => $amortWords, 'rate' => (string)($in['rate'] ?? ''),
                'release_date' => (string)($in['release_date'] ?? ''), 'principal_paid' => (string)($in['principal_paid'] ?? ''), 'interest_paid' => (string)($in['interest_paid'] ?? ''),
                'penalties_paid' => (string)($in['penalties_paid'] ?? ''), 'cut_off_date' => $cut, 'past_due_interest' => (string)($in['past_due_interest'] ?? ''),
                'overdue_penalties' => (string)($in['overdue_penalties'] ?? ''), 'first_due' => (string)($in['first_due'] ?? ''), 'loan_no' => '', 'pn_no' => (string)$l['pn_no'],
                'accrued_interest' => (string)($in['accrued_interest'] ?? ''), 'balancing_account' => $offsetCode];
            $wasMemo = LoanImport::$memo;
            LoanImport::$memo = false;
            try {
                [$rows, , $general] = LoanImport::check([$row], ['cut_off_date' => $cut, 'balancing_account' => $offsetCode, 'except_loan_id' => (int)$l['id']]);
            } finally {
                LoanImport::$memo = $wasMemo;
            }
            $r = $rows[0];
            foreach ($general as $g) {
                $errors[] = ['', $g];
            }
            foreach ($r['_errors'] as $i => $msg) {
                $errors[] = [implode(',', (array)($r['_cells'][$i] ?? [])), $msg];
            }
            if ($errors || empty($r['_res'])) {
                return ['errors' => $errors ?: [['', 'The loan could not be worked out.']]];
            }
            $res = $r['_res'];
            return ['errors' => [], 'row' => $r, 'res' => $res, 'notes' => $r['_notes'], 'rows' => $res['rows'],
                'balances' => ['principal' => $res['principal_balance'], 'interest' => $res['interest_balance'], 'penalty' => $res['penalty_balance']],
                'accrued' => Dec::fix(($r['accrued_interest'] ?? '') !== '' ? $r['accrued_interest'] : '0'), 'maturity' => $res['maturity'], 'start' => $res['start']];
        }
        // an opening balance (Opening Balances Import)
        $num = function (string $k, string $what, bool $blankOk) use ($in, &$errors): ?string {
            $v = trim(str_replace([',', '₱', ' '], '', (string)($in[$k] ?? '')));
            if ($v === '') {
                if (!$blankOk) {
                    $errors[] = [$k, 'Enter the ' . $what . ' (0 when there is none).'];
                }
                return null;
            }
            if (!preg_match('/^\d+(\.\d+)?$/', $v)) {
                $errors[] = [$k, 'The ' . $what . ' "' . trim((string)$in[$k]) . '" is not an amount.'];
                return null;
            }
            return Dec::fix(Dec::round($v, 2));
        };
        $bal = $num('principal_balance', 'principal balance', false);
        $ib = $num('interest_balance', 'interest balance', true);
        $pen = $num('penalty_balance', 'penalty balance', false);
        $acc = $num('accrued_interest', 'accrued interest', true) ?? '0.00';
        if ($bal !== null && !Dec::isPos($bal)) {
            $errors[] = ['principal_balance', 'The principal balance must be more than zero (Delete takes the loan away).'];
        }
        $term = LoanImport::term((string)($in['term'] ?? ''));
        if (!$term) {
            $errors[] = ['term', trim((string)($in['term'] ?? '')) === '' ? 'Enter the remaining term.' : 'The term "' . $in['term'] . '" is not a term: months (12 months) or days (180 days).'];
        }
        $mode = isset(Coop::MODES[(string)($in['mode'] ?? '')]) ? (string)$in['mode'] : LoanImport::mode((string)($in['mode'] ?? ''));
        if (!$mode) {
            $errors[] = ['mode', 'Choose the mode of payment.'];
        }
        $rate = LoanImport::rate((string)($in['rate'] ?? ''));
        if ($rate === null || Dec::cmp($rate, '100') > 0) {
            $errors[] = ['rate', 'The interest rate "' . ($in['rate'] ?? '') . '" is not a rate (18 or 18% a year; 1.5% a month).'];
        }
        $first = CsvReview::date((string)($in['first_due'] ?? ''));
        if (!$first) {
            $errors[] = ['first_due', 'Enter the first due date of the remaining amortizations.'];
        }
        if ($errors) {
            return ['errors' => $errors];
        }
        [$sched, $interest] = CoopImport::openingSchedule($p, $bal, $rate, $term[0], $term[1], $mode, $first, $ib);
        if (Dec::cmp($acc, $interest) > 0) {
            return ['errors' => [['accrued_interest', 'The accrued interest (' . Dec::money($acc) . ') is more than the interest balance (' . Dec::money($interest) . ').']]];
        }
        $rows = array_map(fn($r) => $r + ['principal_paid' => '0', 'interest_paid' => '0'], $sched['rows']);
        $notes = [];
        if ($first < $cut) {
            $n = count(array_filter($rows, fn($r) => $r['due_date'] <= $cut));
            $notes[] = $n . ' amortization(s) fall due on or before the cut-off date ' . fdate($cut) . ': they are past due.';
        }
        return ['errors' => [], 'sched' => $sched, 'interest' => $interest, 'notes' => $notes, 'rows' => $rows, 'term' => $term, 'mode' => $mode, 'rate' => $rate, 'first' => $first,
            'balances' => ['principal' => $bal, 'interest' => Dec::fix($interest), 'penalty' => $pen], 'accrued' => $acc, 'maturity' => $sched['due_date'], 'start' => $first];
    }

    /** Corrects the amounts and terms of an imported loan: the loan is made again, as its import made it, with the charges added kept */
    public static function saveLoan(int $id, array $in, string $reason): array
    {
        $reason = self::reason($reason);
        return DB::tx(function () use ($id, $in, $reason) {
            $l = self::loan($id, true);
            if (!$l || $l['status'] === 'cancelled') {
                fail('That imported loan is no longer on file.');
            }
            if ($l['lock']) {
                fail('Loan ' . $l['loan_no'] . ': ' . $l['lock']);
            }
            $before = self::loanTerms($l);
            $b = self::loanRebuild($l, $in);
            if ($b['errors']) {
                fail($b['errors'][0][1]);
            }
            $changes = [];
            foreach ($before as $k => $v) {
                if (in_array($k, ['origin', 'cut_off'], true) || !array_key_exists($k, $in)) {
                    continue;
                }
                $nv = trim((string)$in[$k]);
                $same = is_numeric(str_replace(',', '', $nv)) && is_numeric((string)$v) ? Dec::cmp(str_replace(',', '', $nv), (string)$v) === 0 : $nv === trim((string)$v);
                if (!$same && !($nv === '' && (string)$v === '')) {
                    $changes[$k] = [(string)$v, $nv];
                }
            }
            if (!$changes) {
                fail('Nothing was changed.');
            }
            $oldBal = ['principal' => Dec::fix($l['principal_balance']), 'interest' => Dec::fix($l['interest_balance']), 'penalty' => Dec::fix($l['penalty_balance'])];
            $oldAcc = $l['import_accrued'];
            $p = Loans::product((int)$l['product_id']);
            $charges = self::loanCharges($id);
            $keep = array_map(fn($c) => (int)$c['id'], $charges);
            // the import's ledger goes (the entries of the former system, the penalties posted since from the old
            // schedule, the schedule itself); the charges added on this page stay
            $notKept = $keep ? ' AND id NOT IN (' . implode(',', $keep) . ')' : '';
            DB::run("DELETE FROM loan_payment_alloc WHERE loan_txn_id IN (SELECT id FROM (SELECT id FROM loan_txns WHERE loan_id = :l$notKept) x)", ['l' => $id]);
            DB::run("DELETE FROM loan_txns WHERE loan_id = :l$notKept", ['l' => $id]);
            DB::run('DELETE FROM loan_schedule WHERE loan_id = :l', ['l' => $id]);
            $cut = (string)$l['cut_off'];
            if ($l['origin'] === 'former') {
                $r = $b['row'];
                $res = $b['res'];
                [$term, $unit] = explode(' ', $r['term']);
                $am = $r['amort_type'];
                DB::update('loan_accounts', ['principal' => Dec::fix($r['principal']), 'rate' => Dec::fix((string)LoanImport::rate((string)$r['rate']), 4),
                    'interest_method' => $am === 'straight' ? 'straight' : 'diminishing', 'amort_type' => $am === 'straight' ? 'equal_amortization' : $am,
                    'term' => Dec::fix($term), 'term_unit' => $unit, 'mode_of_payment' => $r['mode'], 'release_date' => $r['release_date'], 'start_date' => $res['start'], 'due_date' => $res['maturity'],
                    'total_interest' => Dec::fix(Dec::add($res['total_interest'], $res['pdi_charged'], 2)), 'net_proceeds' => Dec::fix($r['principal']), 'last_penalty_date' => $cut,
                    'notes' => mb_substr(LoanImport::note($r), 0, 255), 'status' => 'current'], 'id = :id', ['id' => $id]);
                LoanImport::writeLedger($id, $r, $res, $l['import_txn_id']);
                $want = $b['balances'];
            } else {
                DB::update('loan_accounts', ['principal' => $b['balances']['principal'], 'rate' => Dec::fix($b['rate'], 4), 'term' => Dec::fix($b['term'][0]), 'term_unit' => $b['term'][1],
                    'mode_of_payment' => $b['mode'], 'start_date' => $b['first'], 'due_date' => $b['sched']['due_date'], 'total_interest' => Dec::fix($b['interest']), 'last_penalty_date' => $cut,
                    'status' => 'current'], 'id = :id', ['id' => $id]);
                CoopImport::openingLedger($id, $b['sched'], $cut, $b['balances']['principal'], $b['interest'], $b['balances']['penalty'], $b['accrued'], $l['import_txn_id']);
                $want = $b['balances'];
            }
            // the charges added on this page: the past due interest is an amortization again, due on its date
            $last = $cut;
            foreach ($charges as $c) {
                if ($c['kind'] === 'pastdue') {
                    self::chargeRow($id, (string)$c['txn_date'], Dec::fix($c['interest_dr']));
                    $want['interest'] = Dec::add($want['interest'], $c['interest_dr'], 2);
                    DB::run('UPDATE loan_accounts SET total_interest = total_interest + :i WHERE id = :id', ['i' => Dec::fix($c['interest_dr']), 'id' => $id]);
                } else {
                    $want['penalty'] = Dec::add($want['penalty'], $c['penalty_dr'], 2);
                    $last = max($last, (string)$c['txn_date']);
                }
            }
            DB::update('loan_accounts', ['last_penalty_date' => $last], 'id = :id', ['id' => $id]);
            self::renumber($id);
            self::rebalance($id, $cut);
            $now = Loans::loan($id);
            if (Dec::cmp($now['principal_balance'], $want['principal']) !== 0 || Dec::cmp($now['interest_balance'], $want['interest']) !== 0 || Dec::cmp($now['penalty_balance'], $want['penalty']) !== 0) {
                fail('Loan ' . $l['loan_no'] . ': the ledger made again does not give the balances worked out. Nothing was changed.');
            }
            // the general ledger: the receivable by the change of the principal balance, the interest receivable by the
            // change of the accrued interest, against the offset account of the import
            $recv = (int)$l['receivable_account_id'];
            $intRecv = Accts::get('loan_interest_receivable');
            $newAcc = $b['accrued'];
            $words = implode('; ', array_map(fn($k, $c) => self::loanFieldWord($k) . ' ' . self::loanValueWord($k, $c[0]) . ' to ' . self::loanValueWord($k, $c[1]), array_keys($changes), $changes));
            $memo = 'Imported loan ' . $l['loan_no'] . ' ' . $l['full_name'] . ' corrected: principal balance ' . Dec::money($oldBal['principal']) . ' to ' . Dec::money($want['principal']);
            $txnId = self::postCorrection($cut, $memo, [
                [$recv, (int)$l['member_id'], Dec::sub($want['principal'], $oldBal['principal'], 2), 'Loan ' . $l['loan_no'] . ' principal balance ' . Dec::money($oldBal['principal']) . ' to ' . Dec::money($want['principal'])],
                [$intRecv, (int)$l['member_id'], Dec::sub($newAcc, $oldAcc, 2), 'Loan ' . $l['loan_no'] . ' accrued interest ' . Dec::money($oldAcc) . ' to ' . Dec::money($newAcc)],
            ], (int)$l['offset_account_id'], self::classOf($l['import_txn_id'], $recv, (int)$l['member_id']) ?? Coop::branchClassId($l['branch_id'] ? (int)$l['branch_id'] : null), $reason);
            $after = self::loanTerms(self::loan($id));
            $schedNew = count(Loans::scheduleRows($id));
            $cid = self::log('loans', 'edit', $id, (string)$l['loan_no'], (string)$l['full_name'], 'Loan: ' . $words,
                $before + ['balances' => $oldBal], $after + ['balances' => $want, 'amortizations' => $schedNew], $oldBal['principal'], $want['principal'], $txnId, $reason);
            Audit::log('edit', 'loan', 'loan_account', $id, $l['loan_no'] . ' ' . $l['full_name'], ['page_key' => self::PAGE, 'reason' => $reason, 'amount' => (float)$want['principal'],
                'changes' => array_map(fn($k, $c) => ['field' => self::loanFieldWord($k), 'old' => self::loanValueWord($k, $c[0]), 'new' => self::loanValueWord($k, $c[1])], array_keys($changes), $changes)]);
            return ['id' => $cid, 'txn_id' => $txnId, 'message' => 'Loan ' . $l['loan_no'] . ' made again: ' . $schedNew . ' amortization(s) to ' . fdate($now['due_date']) . '; balances principal '
                . Dec::money($now['principal_balance']) . ', interest ' . Dec::money($now['interest_balance']) . ', penalties ' . Dec::money($now['penalty_balance']) . self::voucherWords($txnId) . '.'];
        });
    }

    /** A value of the loan's form in words (a mode, an amortization type, a date, an amount; blank: worked out) */
    public static function loanValueWord(string $k, string $v): string
    {
        $v = trim($v);
        if ($v === '') {
            return $k === 'first_due' ? '(one period after the release)' : ($k === 'interest_balance' ? '(by the schedule)' : '(worked out)');
        }
        return match ($k) {
            'mode' => Coop::MODES[$v][0] ?? (Coop::MODES[(string)LoanImport::mode($v)][0] ?? $v),
            'amort_type' => LoanImport::AMORT[$v] ?? (LoanImport::AMORT[(string)LoanImport::amort($v)] ?? $v),
            'release_date', 'first_due' => ($d = CsvReview::date($v)) ? fdate($d) : $v,
            'rate' => $v . ' %',
            'term' => $v,
            default => is_numeric(str_replace(',', '', $v)) ? Dec::money(str_replace(',', '', $v)) : $v,
        };
    }

    public static function loanFieldWord(string $k): string
    {
        return [
            'principal' => 'principal loan', 'release_date' => 'release date', 'term' => 'term', 'mode' => 'mode of payment', 'amort_type' => 'amortization type', 'rate' => 'interest rate',
            'first_due' => 'first due date', 'principal_paid' => 'principal paid', 'interest_paid' => 'interest paid', 'penalties_paid' => 'penalties paid',
            'past_due_interest' => 'past due interest', 'overdue_penalties' => 'overdue penalties', 'accrued_interest' => 'accrued interest', 'principal_balance' => 'principal balance',
            'interest_balance' => 'interest balance', 'penalty_balance' => 'penalty balance',
        ][$k] ?? str_replace('_', ' ', $k);
    }

    /** Deletes an imported loan: cancelled, its ledger voided, its balances taken back from the general ledger */
    public static function deleteLoan(int $id, string $reason): array
    {
        $reason = self::reason($reason);
        return DB::tx(function () use ($id, $reason) {
            $l = self::loan($id, true);
            if (!$l || $l['status'] === 'cancelled') {
                fail('That imported loan is no longer on file.');
            }
            if ($l['lock']) {
                fail('Loan ' . $l['loan_no'] . ': ' . $l['lock']);
            }
            $recv = (int)$l['receivable_account_id'];
            $oldP = Dec::fix($l['principal_balance']);
            $oldAcc = $l['import_accrued'];
            $memo = 'Imported loan ' . $l['loan_no'] . ' ' . $l['full_name'] . ' deleted: principal balance ' . Dec::money($oldP);
            $txnId = self::postCorrection((string)$l['cut_off'], $memo, [
                [$recv, (int)$l['member_id'], Dec::neg($oldP), 'Loan ' . $l['loan_no'] . ' principal balance taken back'],
                [Accts::get('loan_interest_receivable'), (int)$l['member_id'], Dec::neg($oldAcc), 'Loan ' . $l['loan_no'] . ' accrued interest taken back'],
            ], (int)$l['offset_account_id'], self::classOf($l['import_txn_id'], $recv, (int)$l['member_id']) ?? Coop::branchClassId($l['branch_id'] ? (int)$l['branch_id'] : null), $reason);
            $before = self::loanTerms($l) + ['balances' => ['principal' => $oldP, 'interest' => Dec::fix($l['interest_balance']), 'penalty' => Dec::fix($l['penalty_balance'])]];
            DB::run('DELETE FROM loan_payment_alloc WHERE loan_txn_id IN (SELECT id FROM (SELECT id FROM loan_txns WHERE loan_id = :l) x)', ['l' => $id]);
            DB::run('UPDATE loan_txns SET is_voided = 1 WHERE loan_id = :l', ['l' => $id]);
            DB::run('UPDATE loan_schedule SET principal_paid = 0, interest_paid = 0, is_paid = 0, paid_on = NULL WHERE loan_id = :l', ['l' => $id]);
            DB::update('loan_accounts', ['status' => 'cancelled', 'principal_balance' => '0.00', 'interest_balance' => '0.00', 'penalty_balance' => '0.00', 'interest_accrued' => '0.00',
                'closed_on' => today(), 'notes' => mb_substr('Deleted on Imported Records: ' . $reason, 0, 255)], 'id = :id', ['id' => $id]);
            DB::run('UPDATE sav_holds SET released_at = NOW(), released_by = :u WHERE loan_account_id = :l AND released_at IS NULL', ['u' => Auth::id(), 'l' => $id]);
            Savings::refreshHolds($id);
            $cid = self::log('loans', 'delete', $id, (string)$l['loan_no'], (string)$l['full_name'], 'Loan ' . $l['product_name'] . ', principal balance ' . Dec::money($oldP) . ', deleted',
                $before, ['deleted' => true], $oldP, '0', $txnId, $reason);
            Audit::log('delete', 'loan', 'loan_account', $id, $l['loan_no'] . ' ' . $l['full_name'], ['page_key' => self::PAGE, 'reason' => $reason, 'amount' => (float)$oldP]);
            return ['id' => $cid, 'txn_id' => $txnId, 'message' => 'Loan ' . $l['loan_no'] . ' (principal balance ' . Dec::money($oldP) . ') is deleted' . self::voucherWords($txnId) . '.'];
        });
    }

    /** Why past due interest or penalties cannot be added to an imported loan (null when they can) */
    public static function chargeLock(array $l): ?string
    {
        if (!in_array($l['status'], Loans::OPEN_STATUSES, true)) {
            return 'The loan is not open.';
        }
        return null;
    }

    /**
     * Adds past due interest and / or penalties to an imported loan on a date (from its cut-off date to today): the past
     * due interest an amortization due on that date (as the import makes it), the penalties on the penalty balance; in
     * the loan's ledger only (income when collected), as the import and Post Loan Penalties put them.
     */
    public static function addCharges(int $id, string $date, $pdi, $pen, string $reason): array
    {
        $reason = self::reason($reason);
        return DB::tx(function () use ($id, $date, $pdi, $pen, $reason) {
            $l = self::loan($id, true);
            if (!$l || $l['status'] === 'cancelled') {
                fail('That imported loan is no longer on file.');
            }
            if ($x = self::chargeLock($l)) {
                fail('Loan ' . $l['loan_no'] . ': ' . $x);
            }
            if (!valid_date($date)) {
                fail('Enter the date of the charges.');
            }
            if ($date < $l['cut_off']) {
                fail('The date is before the cut-off date of the import (' . fdate($l['cut_off']) . ').');
            }
            if ($date > today()) {
                fail('The date cannot be after today.');
            }
            if ($p = self::closedProblem($date)) {
                fail(str_replace('a correction is dated on the date of the import', 'choose a later date', $p));
            }
            $pdi = self::amount($pdi, 'past due interest', true);
            $pen = self::amount($pen, 'penalties', true);
            if (!Dec::isPos($pdi) && !Dec::isPos($pen)) {
                fail('Enter the past due interest, the penalties, or both.');
            }
            $done = [];
            $ids = [];
            if (Dec::isPos($pdi)) {
                $tid = DB::insert('loan_txns', ['loan_id' => $id, 'txn_date' => $date, 'kind' => 'pastdue', 'memo' => mb_substr('Past due interest added: ' . $reason, 0, 160), 'interest_dr' => $pdi,
                    'principal_bal' => $l['principal_balance'], 'interest_bal' => $l['interest_balance'], 'penalty_bal' => $l['penalty_balance'], 'created_by' => Auth::id()]);
                self::chargeRow($id, $date, $pdi);
                DB::run('UPDATE loan_accounts SET total_interest = total_interest + :i WHERE id = :id', ['i' => $pdi, 'id' => $id]);
                $ids[] = [$tid, 'past due interest', $pdi];
                $done[] = 'past due interest ' . Dec::money($pdi);
            }
            if (Dec::isPos($pen)) {
                $tid = DB::insert('loan_txns', ['loan_id' => $id, 'txn_date' => $date, 'kind' => 'penalty', 'memo' => mb_substr('Penalties added: ' . $reason, 0, 160), 'penalty_dr' => $pen,
                    'principal_bal' => $l['principal_balance'], 'interest_bal' => $l['interest_balance'], 'penalty_bal' => $l['penalty_balance'], 'created_by' => Auth::id()]);
                // penalties are counted through this date: Post Loan Penalties goes on from the day after
                if (!$l['last_penalty_date'] || $l['last_penalty_date'] < $date) {
                    DB::update('loan_accounts', ['last_penalty_date' => $date], 'id = :id', ['id' => $id]);
                }
                $ids[] = [$tid, 'penalties', $pen];
                $done[] = 'penalties ' . Dec::money($pen);
            }
            self::renumber($id);
            self::rebalance($id, (string)$l['cut_off']);
            $now = Loans::loan($id);
            foreach ($ids as [$tid, $what, $amt]) {
                self::log('loans', 'charge', $id, (string)$l['loan_no'], (string)$l['full_name'], ucfirst($what) . ' ' . Dec::money($amt) . ' added as of ' . fdate($date),
                    ['interest_balance' => Dec::fix($l['interest_balance']), 'penalty_balance' => Dec::fix($l['penalty_balance'])],
                    ['interest_balance' => Dec::fix($now['interest_balance']), 'penalty_balance' => Dec::fix($now['penalty_balance']), 'date' => $date], null, $amt, null, $reason, $tid);
            }
            Audit::log('adjust', 'loan', 'loan_account', $id, $l['loan_no'] . ' ' . $l['full_name'], ['page_key' => self::PAGE, 'reason' => $reason,
                'changes' => [['field' => 'charges added as of ' . $date, 'old' => '', 'new' => implode(', ', $done)]]]);
            return ['message' => 'Added to loan ' . $l['loan_no'] . ' as of ' . fdate($date) . ': ' . implode(' and ', $done) . '. Balances now: interest ' . Dec::money($now['interest_balance'])
                . ', penalties ' . Dec::money($now['penalty_balance']) . '.'];
        });
    }

    /** Takes off a charge added on this page, while nothing was collected on it */
    public static function removeCharge(int $loanTxnId, string $reason): array
    {
        $reason = self::reason($reason);
        return DB::tx(function () use ($loanTxnId, $reason) {
            $c = DB::row("SELECT x.* FROM loan_txns x JOIN import_corrections c ON c.kind = 'loans' AND c.action = 'charge' AND c.sub_id = x.id WHERE x.id = :id AND x.is_voided = 0", ['id' => $loanTxnId]);
            if (!$c) {
                fail('That charge is no longer on the loan.');
            }
            $l = self::loan((int)$c['loan_id'], true);
            if (!$l || !$l['open']) {
                fail('The loan is not open.');
            }
            if ($c['kind'] === 'pastdue') {
                $row = DB::row('SELECT * FROM loan_schedule WHERE loan_id = :l AND due_date = :d AND principal = 0 AND interest = :i AND interest_paid = 0 ORDER BY id DESC LIMIT 1',
                    ['l' => $l['id'], 'd' => $c['txn_date'], 'i' => $c['interest_dr']]);
                if (!$row) {
                    fail('Interest was collected on this past due interest: it can no longer be taken off.');
                }
                DB::run('DELETE FROM loan_schedule WHERE id = :id', ['id' => $row['id']]);
                DB::run('UPDATE loan_accounts SET total_interest = GREATEST(0, total_interest - :i) WHERE id = :id', ['i' => $c['interest_dr'], 'id' => $l['id']]);
                $what = 'Past due interest ' . Dec::money($c['interest_dr']);
                $amt = Dec::fix($c['interest_dr']);
            } else {
                if (Dec::cmp($l['penalty_balance'], $c['penalty_dr']) < 0) {
                    fail('Penalties were collected since: the penalty balance (' . Dec::money($l['penalty_balance']) . ') is less than this charge.');
                }
                $what = 'Penalties ' . Dec::money($c['penalty_dr']);
                $amt = Dec::fix($c['penalty_dr']);
            }
            DB::update('loan_txns', ['is_voided' => 1], 'id = :id', ['id' => $loanTxnId]);
            self::renumber((int)$l['id']);
            self::rebalance((int)$l['id'], (string)$l['cut_off']);
            $now = Loans::loan((int)$l['id']);
            self::log('loans', 'uncharge', (int)$l['id'], (string)$l['loan_no'], (string)$l['full_name'], $what . ' of ' . fdate($c['txn_date']) . ' taken off',
                ['interest_balance' => Dec::fix($l['interest_balance']), 'penalty_balance' => Dec::fix($l['penalty_balance'])],
                ['interest_balance' => Dec::fix($now['interest_balance']), 'penalty_balance' => Dec::fix($now['penalty_balance'])], $amt, '0', null, $reason, $loanTxnId);
            Audit::log('adjust', 'loan', 'loan_account', (int)$l['id'], $l['loan_no'] . ' ' . $l['full_name'], ['page_key' => self::PAGE, 'reason' => $reason,
                'changes' => [['field' => 'charge taken off', 'old' => $what, 'new' => '']]]);
            return ['message' => $what . ' of ' . fdate($c['txn_date']) . ' taken off loan ' . $l['loan_no'] . '.'];
        });
    }

    /** An amortization of past due interest due on a date (no principal), numbered by renumber() */
    private static function chargeRow(int $loanId, string $date, string $interest): void
    {
        $next = (int)DB::value('SELECT COALESCE(MAX(inst_no), 0) + 1 FROM loan_schedule WHERE loan_id = :l', ['l' => $loanId]);
        DB::insert('loan_schedule', ['loan_id' => $loanId, 'inst_no' => $next + 100000, 'due_date' => $date, 'principal' => '0.00', 'interest' => $interest, 'total' => $interest,
            'principal_paid' => '0.00', 'interest_paid' => '0.00', 'balance_after' => '0.00', 'is_paid' => 0]);
    }

    /**
     * The running balances of the loan's ledger in date order, then the balances and status of the loan as of today
     * (the amortizations paid are as their allocations made them: a charge added has none)
     */
    private static function rebalance(int $loanId, string $cutOff): void
    {
        $p = '0';
        $i = '0';
        $pn = '0';
        foreach (DB::all('SELECT id, principal_dr, principal_cr, interest_dr, interest_cr, penalty_dr, penalty_cr FROM loan_txns WHERE loan_id = :l AND is_voided = 0 ORDER BY txn_date, id', ['l' => $loanId]) as $t) {
            $p = Dec::add(Dec::sub($p, $t['principal_cr'], 2), $t['principal_dr'], 2);
            $i = Dec::add(Dec::sub($i, $t['interest_cr'], 2), $t['interest_dr'], 2);
            $pn = Dec::add(Dec::sub($pn, $t['penalty_cr'], 2), $t['penalty_dr'], 2);
            DB::run('UPDATE loan_txns SET principal_bal = :p, interest_bal = :i, penalty_bal = :pn WHERE id = :id', ['p' => Dec::fix($p), 'i' => Dec::fix($i), 'pn' => Dec::fix($pn), 'id' => $t['id']]);
        }
        DB::run("UPDATE loan_schedule SET is_paid = IF(principal_paid >= principal AND interest_paid >= interest, 1, 0) WHERE loan_id = :l", ['l' => $loanId]);
        Loans::refreshBalances($loanId, max($cutOff, today()));
    }

    /** The amortizations numbered again in date order (past due interest after the amortizations of its date) */
    private static function renumber(int $loanId): void
    {
        $rows = DB::all('SELECT id, due_date, principal FROM loan_schedule WHERE loan_id = :l', ['l' => $loanId]);
        usort($rows, fn($a, $b) => [$a['due_date'], Dec::isPos($a['principal']) ? 0 : 1, (int)$a['id']] <=> [$b['due_date'], Dec::isPos($b['principal']) ? 0 : 1, (int)$b['id']]);
        DB::run('UPDATE loan_schedule SET inst_no = inst_no + 200000 WHERE loan_id = :l', ['l' => $loanId]);
        foreach ($rows as $k => $r) {
            DB::run('UPDATE loan_schedule SET inst_no = :n WHERE id = :id', ['n' => $k + 1, 'id' => $r['id']]);
        }
    }

    // ================================================================== water bills

    public static function waterReady(): bool
    {
        static $ok = null;
        if ($ok === null) {
            try {
                DB::value('SELECT COUNT(*) FROM water_balance_upload_lines WHERE 1 = 0');
                $ok = true;
            } catch (Throwable $e) {
                $ok = false;
            }
        }
        return $ok;
    }

    private static function scReady(): bool
    {
        return class_exists('ShareCapitalBilling') && ShareCapitalBilling::ready();
    }

    /** The source of a bill type in WaterPosting, the table and its key */
    private const BILL_TABLES = [
        'one_time' => ['one_time_bills', 'bill_id'], 'recurring' => ['recurring_bills', 'bill_id'], 'installment' => ['installment_bills', 'installment_id'], 'share_capital' => ['share_capital_bills', 'bill_id'],
        // a water bill of the former system (the Consolidated Import): a posted water bill of the period FORMER-<date>
        'water' => ['bill_readings', 'reading_id'],
    ];

    public const BILL_TYPES = ['recurring' => 'Recurring', 'installment' => 'Installment', 'one_time' => 'One-Time', 'share_capital' => 'Fixed Share Capital', 'water' => 'Water'];

    /** An uploaded bill balance: the line of the upload, the bill it made as it is now, its account */
    public static function bill(int $lineId, bool $lock = false): ?array
    {
        if (!self::waterReady()) {
            return null;
        }
        $l = DB::row('SELECT l.*, u.upload_no, u.file_name AS upload_file, u.created_at AS uploaded_at, w.account_number, w.lastname, w.firstname, w.middlename, w.status AS account_status,
                             c.code AS bill_code, c.description AS bill_name
                        FROM water_balance_upload_lines l JOIN water_balance_uploads u ON u.upload_id = l.upload_id
                        LEFT JOIN water_accounts w ON w.pkey = l.water_account_id LEFT JOIN bill_codes c ON c.code_id = l.bill_code_id
                       WHERE l.line_id = :id' . ($lock ? ' FOR UPDATE' : ''), ['id' => $lineId]);
        return $l ? self::waterRow($l, $lock) : null;
    }

    private static function waterRow(array $l, bool $lock = false): array
    {
        $type = (string)$l['billing_type'];
        [$table, $key] = self::BILL_TABLES[$type] ?? [null, null];
        $b = $table && ($type !== 'share_capital' || self::scReady()) ? DB::row("SELECT * FROM `$table` WHERE `$key` = :id" . ($lock ? ' FOR UPDATE' : ''), ['id' => $l['bill_id']]) : null;
        $l['bill'] = $b;
        $l['type_label'] = self::BILL_TYPES[$type] ?? $type;
        $l['name'] = trim(($l['lastname'] ?? '') . ', ' . ($l['firstname'] ?? '') . (!empty($l['middlename']) ? ' ' . $l['middlename'] : ''), ', ');
        $l['account'] = (string)(($l['account_number'] ?? '') ?: $l['water_account_id']);
        $l['source'] = preg_match('/^CI-\d+/', trim((string)$l['upload_file'])) ? 'Consolidated Import' : 'Upload Bill Balances';
        $l['file'] = self::fileOf($l['upload_file']);
        $l['batch'] = self::batchOf($l['upload_file']);
        $paid = '0';
        $amount = '0';
        $deleted = !$b;
        if ($b) {
            if ($type === 'share_capital') {
                $amount = Dec::fix($b['amount']);
                $paid = Dec::fix($b['amount_paid']);
                $deleted = $b['status'] === 'cancelled';
            } elseif ($type === 'water') {
                $amount = Dec::fix($b['amount_due']);
                $paid = Dec::fix($b['amount_paid'] ?? '0');
                $deleted = ($b['bill_lifecycle_status'] ?? 'active') === 'deleted';
            } elseif ($type === 'installment') {
                $amount = Dec::fix($b['total_amount']);
                $paid = Dec::fix(DB::value('SELECT COALESCE(SUM(amount_paid),0) FROM installment_schedules WHERE installment_id = :i', ['i' => $b['installment_id']]));
                $deleted = in_array($b['status'], ['cancelled', 'deleted'], true) || ($b['bill_lifecycle_status'] ?? 'active') === 'deleted';
            } else {
                $amount = Dec::fix($b['total_amount']);
                $paid = Dec::fix($b['amount_paid'] ?? '0');
                $deleted = in_array($b['status'], ['cancelled', 'deleted'], true) || ($b['bill_lifecycle_status'] ?? 'active') === 'deleted';
            }
        }
        $l['amount_now'] = $amount;
        $l['paid'] = $paid;
        $l['deleted'] = $deleted;
        $l['bill_no'] = $b ? (string)(($b['global_ref_number'] ?? '') ?: ('#' . $l['bill_id'])) : '#' . $l['bill_id'];
        if ($type === 'installment' && $b) {
            $l['schedule'] = DB::all('SELECT due_date, amount, amount_paid FROM installment_schedules WHERE installment_id = :i ORDER BY due_date, schedule_id', ['i' => $b['installment_id']]);
        }
        if ($type === 'share_capital' && $b) {
            $l['sc_account_no'] = (string)DB::value('SELECT account_no FROM sav_accounts WHERE id = :a', ['a' => $b['sav_account_id']]);
        }
        $l['lock'] = $deleted ? 'Deleted.' : self::billLock($l);
        return $l;
    }

    /** Why an uploaded bill balance can no longer be changed (null when it can) */
    public static function billLock(array $l): ?string
    {
        if (!$l['bill']) {
            return 'Its bill is no longer on file.';
        }
        if (Dec::isPos($l['paid'])) {
            return 'Collected: ' . Dec::money($l['paid']) . ' is paid on it.';
        }
        $type = (string)$l['billing_type'];
        if (($type === 'recurring' && $l['bill']['status'] === 'paid') || ($type === 'water' && (int)$l['bill']['is_paid'] === 1)) {
            return 'It is paid.';
        }
        if ($type !== 'share_capital') {
            if (WaterPosting::billCollected($type, (int)$l['bill_id']) > 0.004) {
                return 'Collections are applied to its invoice.';
            }
            if ($p = self::closedProblem(self::billDate($l))) {
                return str_replace('a correction is dated on the date of the import', 'its invoice is dated on the bill date', $p);
            }
        }
        return null;
    }

    /** The date of an uploaded bill (an installment contract: its start date, the date of the balance) */
    private static function billDate(array $l): string
    {
        $b = $l['bill'] ?? [];
        return (string)(($l['billing_type'] === 'installment' ? ($b['start_date'] ?? '') : ($l['billing_type'] === 'water' ? ($b['billing_date'] ?? '') : ($b['bill_date'] ?? ''))) ?: $l['bill_date']);
    }

    /** The water-service accounts that match a search (the account to move a bill to) */
    public static function waterAccounts(string $q, int $limit = 12): array
    {
        $q = trim($q);
        if ($q === '' || !self::waterReady()) {
            return [];
        }
        $rows = DB::all("SELECT pkey, account_number, lastname, firstname, middlename, status FROM water_accounts
                          WHERE account_number LIKE :a OR lastname LIKE :b OR firstname LIKE :c OR CONCAT(lastname, ', ', firstname) LIKE :d OR CONCAT(firstname, ' ', lastname) LIKE :e
                          ORDER BY (account_number = :x) DESC, lastname, firstname LIMIT " . max(1, min(30, $limit)),
            ['a' => $q . '%', 'b' => $q . '%', 'c' => $q . '%', 'd' => $q . '%', 'e' => '%' . $q . '%', 'x' => $q]);
        return array_map(fn($w) => ['id' => (int)$w['pkey'], 'no' => (string)($w['account_number'] ?: $w['pkey']),
            'name' => trim($w['lastname'] . ', ' . $w['firstname'] . ($w['middlename'] ? ' ' . $w['middlename'] : ''), ', '), 'active' => strtoupper((string)$w['status']) === 'A'], $rows);
    }

    /**
     * Corrects an uploaded bill balance: its amount and / or its member or customer (the water-service account $accountNo;
     * a fixed share capital balance of a member with more than one account on fixed billing takes $scAccount).
     */
    public static function saveBill(int $lineId, $amount, string $accountNo, string $scAccount, string $reason): array
    {
        $reason = self::reason($reason);
        ConsolidatedImport::loadWater();
        return DB::withRelaxed(fn() => DB::tx(function () use ($lineId, $amount, $accountNo, $scAccount, $reason) {
            $l = self::bill($lineId, true);
            if (!$l || $l['deleted']) {
                fail('That uploaded bill balance is no longer on file.');
            }
            if ($l['lock']) {
                fail('Bill ' . $l['bill_no'] . ': ' . $l['lock']);
            }
            $type = (string)$l['billing_type'];
            $b = $l['bill'];
            $new = self::amount($amount, 'amount');
            if (Dec::cmp($new, '999999999.99') > 0) {
                fail('The amount is too large.');
            }
            $accountNo = trim($accountNo);
            $moving = $accountNo !== '' && $accountNo !== $l['account'] && $accountNo !== (string)$l['water_account_id'];
            $old = $l['amount_now'];
            if (!$moving && Dec::cmp($new, $old) === 0) {
                fail('Nothing was changed.');
            }
            $pdo = DB::pdo();
            $ok = null;
            if ($moving) {
                // the new account checked as Upload Bill Balances checks a line (active, its subscription or fixed billing ...)
                $due = $type === 'installment' ? (string)($l['schedule'][0]['due_date'] ?? $b['start_date']) : (string)($b['due_date'] ?? $l['due_date'] ?? self::billDate($l));
                $row = ['_line' => 1, '_ref' => '', 'account_no' => $accountNo, 'member_name' => '', 'billing_type' => self::BILL_TYPES[$type], 'charge_code' => (string)($l['bill_code_id'] ?? ''),
                    'balance' => $new, 'bill_date' => self::billDate($l), 'due_date' => $due, 'installments' => $type === 'installment' ? (string)count($l['schedule'] ?? []) : '',
                    'payment_mode' => $type === 'installment' ? (BBU_MODES[(string)$b['payment_mode']][0] ?? 'Monthly') : '', 'share_capital_account' => trim($scAccount)];
                // (a water bill of the former system: to the account's billing period of the former system, one a date)
                $checked = bbu_check($pdo, [$row], [], ['water' => $type === 'water']);
                $c = $checked[0];
                if ($c['_errors'] || !$c['_ok']) {
                    fail('Account ' . $accountNo . ': ' . ($c['_errors'][0] ?? 'it cannot take this bill.'));
                }
                $ok = $c['_ok'];
            }
            $toAccount = $ok ? (int)$ok['member_id'] : (int)$l['water_account_id'];
            $toName = $ok ? (string)$ok['name'] : $l['name'];
            $toNo = $ok ? (string)$ok['account'] : $l['account'];
            $changes = [];
            if (Dec::cmp($new, $old) !== 0) {
                $changes[] = ['amount', Dec::money($old), Dec::money($new)];
            }
            if ($moving) {
                $changes[] = ['account', $l['account'] . ' ' . $l['name'], $toNo . ' ' . $toName];
            }
            $words = implode('; ', array_map(fn($c) => $c[0] . ' ' . $c[1] . ' to ' . $c[2], $changes));
            $docs = '';
            if ($type === 'share_capital') {
                $upd = ['amount' => $new];
                if ($ok) {
                    $upd += ['plan_id' => (int)$ok['plan_id'], 'member_id' => (int)$ok['coop_member_id'], 'sav_account_id' => (int)$ok['sav_account_id']];
                }
                DB::update('share_capital_bills', $upd, 'bill_id = :b', ['b' => $l['bill_id']]);
            } else {
                $src = $type;
                $why = 'Uploaded bill balance corrected (' . $l['upload_no'] . ', line ' . $l['line_no'] . '): ' . $words;
                $voided = WaterPosting::voidBill($src, (int)$l['bill_id'], mb_substr($why . ' - ' . $reason, 0, 255), 'replaced');
                $now = date('Y-m-d H:i:s');
                $userId = (int)Auth::id();
                if ($type === 'one_time') {
                    DB::update('one_time_bills', ['total_amount' => $new, 'gross_amount' => $new, 'member_id' => $toAccount, 'bill_edit_count' => (int)($b['bill_edit_count'] ?? 0) + 1,
                        'last_bill_edited_at' => $now, 'last_bill_edited_by' => $userId, 'updated_at' => $now], 'bill_id = :b', ['b' => $l['bill_id']]);
                } elseif ($type === 'water') {
                    DB::update('bill_readings', ['amount_due' => $new, 'member_id' => $toAccount, 'bill_edit_count' => (int)($b['bill_edit_count'] ?? 0) + 1,
                        'last_bill_edited_at' => $now, 'last_bill_edited_by' => $userId, 'updated_at' => $now], 'reading_id = :b', ['b' => $l['bill_id']]);
                } elseif ($type === 'installment') {
                    DB::update('installment_bills', ['total_amount' => $new, 'gross_amount' => $new, 'member_id' => $toAccount, 'bill_edit_count' => (int)($b['bill_edit_count'] ?? 0) + 1,
                        'last_bill_edited_at' => $now, 'last_bill_edited_by' => $userId, 'updated_at' => $now], 'installment_id = :b', ['b' => $l['bill_id']]);
                    $ids = DB::column('SELECT schedule_id FROM installment_schedules WHERE installment_id = :i ORDER BY due_date, schedule_id', ['i' => $l['bill_id']]);
                    $parts = bc_split_cents((float)$new, count($ids));
                    foreach ($ids as $k => $sid) {
                        DB::update('installment_schedules', ['amount' => number_format((float)$parts[$k], 2, '.', '')], 'schedule_id = :s', ['s' => $sid]);
                    }
                } else {
                    $upd = ['total_amount' => $new, 'gross_amount' => $new, 'balance' => $new, 'member_id' => $toAccount, 'bill_edit_count' => (int)($b['bill_edit_count'] ?? 0) + 1,
                        'last_bill_edited_at' => $now, 'last_bill_edited_by' => $userId, 'updated_at' => $now];
                    if ($ok) {
                        $subId = $ok['subscription_id'];
                        if (!$subId) {
                            // not enrolled in the plan: an ended subscription holds the balance, as the upload makes it
                            $subId = (int)DB::insert('recurring_subscriptions', ['plan_id' => (int)$ok['plan_id'], 'member_id' => $toAccount, 'subscription_start_date' => $b['bill_date'],
                                'next_billing_date' => $b['bill_date'], 'last_billed_date' => $b['bill_date'], 'status' => 'ended', 'created_by' => $userId, 'created_at' => $now, 'updated_at' => $now]);
                        }
                        $upd += ['subscription_id' => (int)$subId, 'plan_id' => (int)$ok['plan_id']];
                    }
                    DB::update('recurring_bills', $upd, 'bill_id = :b', ['b' => $l['bill_id']]);
                }
                $fresh = DB::row('SELECT * FROM `' . self::BILL_TABLES[$type][0] . '` WHERE `' . self::BILL_TABLES[$type][1] . '` = :id', ['id' => $l['bill_id']]);
                if ($type === 'water') {
                    // a water bill carries no bill code or bill date of its own: those of its line, its billing date
                    $fresh += ['bill_code_id' => $l['bill_code_id'], 'bill_date' => $fresh['billing_date']];
                }
                $posted = self::postBillAgain($type, (int)$l['bill_id'], $fresh, $new, $l, $why . ' - ' . $reason);
                if ($type === 'recurring') {
                    DB::update('recurring_bills', ['journal_voucher_id' => $posted['journal_head_id'] ?? null], 'bill_id = :b', ['b' => $l['bill_id']]);
                } elseif ($type === 'water') {
                    DB::update('bill_readings', ['billing_journal_voucher_id' => $posted['journal_head_id'] ?? null], 'reading_id = :b', ['b' => $l['bill_id']]);
                }
                $docs = implode(', ', array_map(fn($v) => (string)$v['jv_entry_id'], array_slice($voided, 0, 1))) . ' voided, ' . ($posted['txn_no'] ?? '') . ' posted';
            }
            DB::update('water_balance_upload_lines', ['amount' => $new, 'water_account_id' => $toAccount] + ($ok && $type === 'share_capital' ? ['sav_account_id' => (int)$ok['sav_account_id']] : []),
                'line_id = :id', ['id' => $lineId]);
            $cid = self::log('water', 'edit', $lineId, $l['bill_no'], $toName, self::BILL_TYPES[$type] . ' bill: ' . $words,
                ['amount' => $old, 'account' => $l['account'], 'name' => $l['name']], ['amount' => $new, 'account' => $toNo, 'name' => $toName], $old, $new, null, $reason, (int)$l['bill_id'], $docs ?: null);
            Audit::log('edit', 'water', self::BILL_TABLES[$type][0], (int)$l['bill_id'], self::BILL_TYPES[$type] . ' bill ' . $l['bill_no'] . ' ' . $toName . ' (' . $l['upload_no'] . ', line ' . $l['line_no'] . ')',
                ['page_key' => self::PAGE, 'reason' => $reason, 'amount' => (float)$new, 'changes' => array_map(fn($c) => ['field' => $c[0], 'old' => $c[1], 'new' => $c[2]], $changes)]);
            return ['id' => $cid, 'message' => self::BILL_TYPES[$type] . ' bill ' . $l['bill_no'] . ' corrected: ' . $words . ($docs !== '' ? ' (invoice ' . $docs . ')' : '') . '.'];
        }));
    }

    /** The corrected invoice "<no>-Rn" of an uploaded balance, on its bill date, against the clearing account (an opening balance) */
    private static function postBillAgain(string $type, int $billId, array $bill, string $amount, array $l, string $reason): array
    {
        $bc = DB::row('SELECT * FROM bill_codes WHERE code_id = :c', ['c' => $bill['bill_code_id']]);
        $clearing = WaterPosting::legacyClearingAccount();
        $revision = WaterPosting::nextRevision($type, $billId);
        $what = self::BILL_TYPES[$type] . ' bill #' . $billId . ' (' . ($bc['code'] ?? '') . ')';
        $due = $type === 'installment' ? (string)(DB::value('SELECT MIN(due_date) FROM installment_schedules WHERE installment_id = :i', ['i' => $billId]) ?: $bill['start_date']) : (string)($bill['due_date'] ?? $bill['bill_date']);
        $billDate = $type === 'installment' ? (string)$bill['start_date'] : (string)$bill['bill_date'];
        $r = WaterPosting::withClass(WaterPosting::sourceClass($type, $billId), fn() => WaterPosting::postBill($type, $billId, [
            'water_account_id' => (int)$bill['member_id'], 'txn_date' => $billDate, 'due_date' => $due, 'doc_no' => $bill['global_ref_number'] ?? null,
            'ar_account_id' => (int)($bc['ar_account'] ?? 0) ?: null,
            'lines' => [['account_id' => $clearing, 'amount' => (float)$amount, 'description' => mb_substr('Balance uploaded ' . $l['upload_no'] . ', line ' . $l['line_no'] . ' (corrected): ' . $what, 0, 255)]],
            'opening' => true, 'memo' => mb_substr($what . ': open balance uploaded (' . $l['upload_no'] . '), corrected', 0, 255), 'reason' => mb_substr($reason, 0, 255),
            'revision' => $revision, 'replaces' => $revision === 1 ? WaterPosting::eventKey($type, $billId) : WaterPosting::eventKey($type, $billId, $revision - 1),
            'class_id' => WaterPosting::sourceClass($type, $billId),
        ]));
        if (!$r) {
            fail('The corrected invoice was not posted.');
        }
        return $r;
    }

    /** Deletes an uploaded bill balance: the bill marked deleted (a share capital bill cancelled), its invoice voided */
    public static function deleteBill(int $lineId, string $reason): array
    {
        $reason = self::reason($reason);
        ConsolidatedImport::loadWater();
        return DB::withRelaxed(fn() => DB::tx(function () use ($lineId, $reason) {
            $l = self::bill($lineId, true);
            if (!$l || $l['deleted']) {
                fail('That uploaded bill balance is no longer on file.');
            }
            if ($l['lock']) {
                fail('Bill ' . $l['bill_no'] . ': ' . $l['lock']);
            }
            $type = (string)$l['billing_type'];
            $old = $l['amount_now'];
            $docs = '';
            $now = date('Y-m-d H:i:s');
            $userId = (int)Auth::id();
            if ($type === 'share_capital') {
                DB::update('share_capital_bills', ['status' => 'cancelled', 'cancelled_at' => $now], 'bill_id = :b', ['b' => $l['bill_id']]);
            } else {
                $why = 'Uploaded bill balance deleted (' . $l['upload_no'] . ', line ' . $l['line_no'] . ') - ' . $reason;
                $voided = WaterPosting::voidBill($type, (int)$l['bill_id'], mb_substr($why, 0, 255), 'voided');
                [$table, $key] = self::BILL_TABLES[$type];
                // (a water bill has no status of its own: its lifecycle says it is deleted)
                DB::update($table, ($type === 'water' ? [] : ['status' => 'deleted']) + ['bill_lifecycle_status' => 'deleted', 'deleted_at' => $now, 'deleted_by' => $userId, 'delete_reason' => $why,
                    'bill_edit_count' => (int)($l['bill']['bill_edit_count'] ?? 0) + 1, 'last_bill_edited_at' => $now, 'last_bill_edited_by' => $userId, 'updated_at' => $now], "`$key` = :b", ['b' => $l['bill_id']]);
                $docs = implode(', ', array_map(fn($v) => (string)$v['jv_entry_id'], $voided)) . ' voided';
            }
            $cid = self::log('water', 'delete', $lineId, $l['bill_no'], $l['name'], self::BILL_TYPES[$type] . ' bill ' . Dec::money($old) . ' deleted',
                ['amount' => $old, 'account' => $l['account'], 'name' => $l['name']], ['deleted' => true], $old, '0', null, $reason, (int)$l['bill_id'], $docs ?: null);
            Audit::log('delete', 'water', self::BILL_TABLES[$type][0], (int)$l['bill_id'], self::BILL_TYPES[$type] . ' bill ' . $l['bill_no'] . ' ' . $l['name'] . ' (' . $l['upload_no'] . ', line ' . $l['line_no'] . ')',
                ['page_key' => self::PAGE, 'reason' => $reason, 'amount' => (float)$old]);
            return ['id' => $cid, 'message' => self::BILL_TYPES[$type] . ' bill ' . $l['bill_no'] . ' of ' . $l['name'] . ' (' . Dec::money($old) . ') is deleted' . ($docs !== '' ? ': invoice ' . $docs : '') . '.'];
        }));
    }
}
