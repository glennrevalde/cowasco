<?php
declare(strict_types=1);

/**
 * A member's balances and what makes them (version 64, workbook v26). The member panel shows five balances: share
 * capital, savings, time deposits, loans and, for a member with a water-service account, water bills. Each one opens
 * by product (or bill code), and each product by its transactions:
 *
 *   share    share capital accounts, by product               deposits, dividends (interest on share capital and
 *                                                              patronage refund) and withdrawals
 *   savings  savings accounts (ordinary, special), by account  deposits, interest and withdrawals
 *   td       time deposit accounts, by product                 each placement: its deposits and withdrawals, and the
 *                                                              accruals of its interest
 *   loans    open loans, by loan code (product)                releases and payments (and the charges between them)
 *   water    the bills of the member's water-service accounts, by bill code     invoices and payments
 *
 * The figures are those of the member panel (Coop::memberSummary): accounts that are not closed, loans that are
 * current, past due or restructured, water bills that are not cancelled. The Fixed Share Capital bills are not water
 * bill codes: what they collect is in the share capital.
 *
 * level1() and level2() return plain data (what the page shows: titles, figures, tables); the page renders it
 * (modules/coop/_member_balances.php). A key names the row clicked: p<product id>, a<account id>, c<bill code id>.
 */
final class MemberBalances
{
    public const KINDS = ['share' => 'Share capital', 'savings' => 'Savings', 'td' => 'Time deposits', 'loans' => 'Loans', 'water' => 'Water bills'];

    /** Loans the balance counts (as the member panel) */
    private const LOAN_OPEN = "('current','past_due','restructured')";

    /** Savings transaction codes that are interest, dividends, or the tax withheld on them */
    private const INTEREST_CODES = ['INT', 'TDI', 'WTX'];
    private const DIVIDEND_CODES = ['ISC', 'PR'];

    // ================================================================================== water

    /** Whether the water-billing tables are there (the water bills balance needs them) */
    public static function waterReady(): bool
    {
        return Party::waterReady() && BillAccounts::ready();
    }

    /** The member's water-service accounts (those of the member's party): pkey => row */
    public static function waterAccounts(array $m): array
    {
        if (empty($m['party_id']) || !self::waterReady()) {
            return [];
        }
        $out = [];
        foreach (DB::all("SELECT pkey, account_number, status, connection_status FROM water_accounts WHERE party_id = :p
                           ORDER BY CASE WHEN COALESCE(status, 'A') = 'A' THEN 0 ELSE 1 END, account_number", ['p' => (int)$m['party_id']]) as $r) {
            $out[(int)$r['pkey']] = $r;
        }
        return $out;
    }

    /** The open balance of the member's water bills, every bill code; null when the member has no water-service account */
    public static function waterBalance(array $m): ?string
    {
        $accts = self::waterAccounts($m);
        if (!$accts) {
            return null;
        }
        return Dec::fix(Dec::sum(array_values(BillAccounts::balancesByAccount(array_keys($accts)))));
    }

    /**
     * The water bills balance of every member with a water-service account (member id => balance), for a report: the
     * open bills of the accounts of each member's party.
     */
    public static function waterBalancesOfMembers(): array
    {
        if (!self::waterReady()) {
            return [];
        }
        $byAcct = BillAccounts::balancesByAccount(null);
        $out = [];
        foreach (DB::all('SELECT m.id AS mid, w.pkey FROM members m JOIN water_accounts w ON w.party_id = m.party_id WHERE m.party_id IS NOT NULL') as $r) {
            $mid = (int)$r['mid'];
            $out[$mid] = Dec::add($out[$mid] ?? '0', $byAcct[(int)$r['pkey']] ?? '0', 2);
        }
        return $out;
    }

    /** The water-service account numbers of every member that has one (member id => "001-0001, 001-0002") */
    public static function waterAccountNosOfMembers(): array
    {
        if (!self::waterReady()) {
            return [];
        }
        $out = [];
        foreach (DB::all('SELECT m.id AS mid, w.account_number FROM members m JOIN water_accounts w ON w.party_id = m.party_id WHERE m.party_id IS NOT NULL ORDER BY w.account_number') as $r) {
            $out[(int)$r['mid']][] = trim((string)$r['account_number']);
        }
        return array_map(fn($a) => implode(', ', array_filter($a, fn($x) => $x !== '')), $out);
    }

    /** The payment source type of a bill line (water/common/paymentService.php) */
    private static function paySource(string $type): string
    {
        return ['water' => 'water', 'one_time' => 'onetime', 'installment' => 'installment', 'recurring' => 'recurring'][$type] ?? $type;
    }

    /**
     * The collections applied to some bills: "type:id" => [[date, receipt, amount, penalty, description, txn]], the
     * official receipts that are active, oldest first.
     */
    private static function waterPayments(array $bills): array
    {
        $by = [];
        foreach ($bills as $b) {
            $by[self::paySource($b['type'])][] = (int)$b['id'];
        }
        $out = [];
        try {
            foreach ($by as $src => $ids) {
                foreach (array_chunk(array_values(array_unique($ids)), 500) as $chunk) {
                    foreach (DB::all("SELECT i.source_id, i.principal_amount, i.penalty_amount, pt.receipt_no, COALESCE(pt.business_date, DATE(pt.payment_date)) AS d, pt.transaction_id
                                        FROM payment_transaction_items i JOIN payment_transactions pt ON pt.transaction_id = i.transaction_id
                                       WHERE i.source_type = :s AND i.source_id IN (" . implode(',', $chunk) . ")
                                         AND pt.transaction_status = 'active' AND i.allocation_status = 'active'
                                       ORDER BY d, pt.transaction_id", ['s' => $src]) as $r) {
                        $out[$src . ':' . (int)$r['source_id']][] = ['date' => substr((string)$r['d'], 0, 10), 'receipt' => (string)$r['receipt_no'],
                            'amount' => Dec::fix($r['principal_amount']), 'penalty' => Dec::fix($r['penalty_amount'])];
                    }
                }
            }
        } catch (Throwable $e) {
            return [];      // a water database without the collection tables: the bills' Paid amounts stand alone
        }
        return $out;
    }

    // ================================================================================== level 1: by product / code

    /**
     * A balance by product (or account, or bill code): title, total, columns, rows (each with 'drill', the key of
     * level 2), facts (label => value shown above the table), note, empty (what to say when there is no row).
     */
    public static function level1(array $m, string $kind): array
    {
        $mid = (int)$m['id'];
        return match ($kind) {
            'share' => self::productAccounts($m, 'share'),
            'savings' => self::savingsAccounts($mid),
            'td' => self::productAccounts($m, 'td'),
            'loans' => self::loanCodes($mid),
            'water' => self::waterBills($m),
            default => throw new InvalidArgumentException('Unknown balance.'),
        };
    }

    /** The open accounts of a member of some product types, with their product */
    private static function accounts(int $mid, array $types, ?int $productId = null, ?int $accountId = null): array
    {
        [$in, $p] = DB::in('mbt', $types);
        $sql = "SELECT a.id, a.account_no, a.status, a.balance, a.opened_on, a.product_id, p.code, p.name, p.product_type
                  FROM sav_accounts a JOIN sav_products p ON p.id = a.product_id
                 WHERE a.member_id = :m AND p.product_type IN $in AND a.status <> 'closed'";
        $p['m'] = $mid;
        if ($productId !== null) {
            $sql .= ' AND a.product_id = :pid';
            $p['pid'] = $productId;
        }
        if ($accountId !== null) {
            $sql .= ' AND a.id = :aid';
            $p['aid'] = $accountId;
        }
        return DB::all($sql . ' ORDER BY p.sort_order, p.name, a.account_no', $p);
    }

    private static function productName(array $a): string
    {
        $code = trim((string)$a['code']);
        $name = trim((string)$a['name']);
        return $code !== '' && strcasecmp($code, $name) !== 0 ? $name . ' (' . $code . ')' : $name;
    }

    /** Share capital and time deposits: one row per product */
    private static function productAccounts(array $m, string $kind): array
    {
        $mid = (int)$m['id'];
        $isTd = $kind === 'td';
        $accts = self::accounts($mid, $isTd ? ['time_deposit'] : ['share_capital']);
        $accrued = [];
        if ($isTd && $accts) {
            [$in, $p] = DB::in('mba', array_map(fn($a) => (int)$a['id'], $accts));
            foreach (DB::all("SELECT account_id, COUNT(*) AS n, COALESCE(SUM(accrued_interest), 0) AS acc FROM td_placements WHERE account_id IN $in AND status = 'active' GROUP BY account_id", $p) as $r) {
                $accrued[(int)$r['account_id']] = $r;
            }
        }
        $rows = [];
        foreach ($accts as $a) {
            $k = 'p' . (int)$a['product_id'];
            $rows[$k] ??= ['drill' => $k, 'name' => self::productName($a), 'accounts' => [], 'opened' => $a['opened_on'], 'balance' => '0', 'accrued' => '0', 'n' => 0];
            $rows[$k]['accounts'][] = (string)$a['account_no'];
            $rows[$k]['balance'] = Dec::add($rows[$k]['balance'], $a['balance'], 2);
            $rows[$k]['n']++;
            if ($a['opened_on'] && (!$rows[$k]['opened'] || $a['opened_on'] < $rows[$k]['opened'])) {
                $rows[$k]['opened'] = $a['opened_on'];
            }
            if (isset($accrued[(int)$a['id']])) {
                $rows[$k]['accrued'] = Dec::add($rows[$k]['accrued'], $accrued[(int)$a['id']]['acc'], 2);
            }
        }
        $total = '0';
        $out = [];
        foreach ($rows as $r) {
            $total = Dec::add($total, $r['balance'], 2);
            $row = ['drill' => $r['drill'], 'name' => $r['name'], 'sub' => ($r['n'] > 1 ? $r['n'] . ' accounts: ' : 'Account ') . implode(', ', $r['accounts']),
                'opened' => $r['opened'], 'balance' => Dec::fix($r['balance'])];
            if ($isTd) {
                $row['accrued'] = Dec::fix($r['accrued']);
            }
            $out[] = $row;
        }
        $cols = [['key' => 'name', 'label' => $isTd ? 'Time deposit product' : 'Share capital product'], ['key' => 'opened', 'label' => 'Opened', 'type' => 'date']];
        if ($isTd) {
            $cols[] = ['key' => 'accrued', 'label' => 'Accrued interest', 'type' => 'money'];
        }
        $cols[] = ['key' => 'balance', 'label' => $isTd ? 'Principal' : 'Paid-up', 'type' => 'money'];
        $facts = [];
        if (!$isTd && Dec::isPos($m['subscribed_capital'] ?? '0')) {
            $facts['Subscribed capital'] = Dec::money($m['subscribed_capital']);
            $facts['Paid-up'] = Dec::money($total);
            $facts['Unpaid subscription'] = Dec::money(Dec::max('0', Dec::sub($m['subscribed_capital'], $total, 2)));
        }
        return ['kind' => $kind, 'title' => self::KINDS[$kind], 'total' => Dec::fix($total), 'columns' => $cols, 'rows' => $out, 'facts' => $facts,
            'note' => $isTd ? 'The principal of the placements that are not closed; the accrued interest is the interest earned to date, not yet paid out.' : '',
            'empty' => $isTd ? 'No time deposit.' : 'No share capital account.'];
    }

    /** Savings: one row per account (ordinary and special savings) */
    private static function savingsAccounts(int $mid): array
    {
        $rows = [];
        $total = '0';
        foreach (self::accounts($mid, ['ordinary', 'special']) as $a) {
            $rows[] = ['drill' => 'a' . (int)$a['id'], 'name' => (string)$a['account_no'], 'sub' => self::productName($a), 'opened' => $a['opened_on'],
                'status' => (string)$a['status'], 'balance' => Dec::fix($a['balance'])];
            $total = Dec::add($total, $a['balance'], 2);
        }
        return ['kind' => 'savings', 'title' => self::KINDS['savings'], 'total' => Dec::fix($total),
            'columns' => [['key' => 'name', 'label' => 'Account'], ['key' => 'opened', 'label' => 'Opened', 'type' => 'date'], ['key' => 'status', 'label' => 'Status', 'type' => 'status'],
                ['key' => 'balance', 'label' => 'Balance', 'type' => 'money']],
            'rows' => $rows, 'facts' => [], 'note' => '', 'empty' => 'No savings account.'];
    }

    /** Loans: one row per loan code (the loan product), its open loans */
    private static function loanCodes(int $mid): array
    {
        $rows = [];
        foreach (DB::all('SELECT l.id, l.loan_no, l.principal_balance, l.interest_balance, l.penalty_balance, l.product_id, p.code, p.name AS product_name
                            FROM loan_accounts l JOIN loan_products p ON p.id = l.product_id
                           WHERE l.member_id = :m AND l.status IN ' . self::LOAN_OPEN . ' ORDER BY p.code, l.release_date, l.id', ['m' => $mid]) as $l) {
            $k = 'p' . (int)$l['product_id'];
            $rows[$k] ??= ['drill' => $k, 'name' => self::loanCode($l), 'sub' => '', 'loans' => [], 'principal' => '0', 'interest' => '0', 'penalty' => '0', 'balance' => '0'];
            $r = &$rows[$k];
            $r['loans'][] = (string)$l['loan_no'];
            $r['principal'] = Dec::add($r['principal'], $l['principal_balance'], 2);
            $r['interest'] = Dec::add($r['interest'], $l['interest_balance'], 2);
            $r['penalty'] = Dec::add($r['penalty'], $l['penalty_balance'], 2);
            $r['balance'] = Dec::sum([$r['balance'], $l['principal_balance'], $l['interest_balance'], $l['penalty_balance']]);
            unset($r);
        }
        $out = [];
        $total = '0';
        foreach ($rows as $r) {
            $total = Dec::add($total, $r['balance'], 2);
            $out[] = ['drill' => $r['drill'], 'name' => $r['name'], 'sub' => (count($r['loans']) > 1 ? count($r['loans']) . ' loans: ' : 'Loan ') . implode(', ', $r['loans']),
                'principal' => Dec::fix($r['principal']), 'interest' => Dec::fix($r['interest']), 'penalty' => Dec::fix($r['penalty']), 'balance' => Dec::fix($r['balance'])];
        }
        return ['kind' => 'loans', 'title' => self::KINDS['loans'], 'total' => Dec::fix($total),
            'columns' => [['key' => 'name', 'label' => 'Loan code'], ['key' => 'principal', 'label' => 'Principal', 'type' => 'money'], ['key' => 'interest', 'label' => 'Interest', 'type' => 'money'],
                ['key' => 'penalty', 'label' => 'Penalty', 'type' => 'money'], ['key' => 'balance', 'label' => 'Balance', 'type' => 'money']],
            'rows' => $out, 'facts' => [], 'note' => 'The loans that are current, past due or restructured; the balance is the principal, interest and penalty still owed.',
            'empty' => 'No open loan.'];
    }

    /** A loan code as the balances name it: its code and the product's name ("RL Regular Loan"), or one of them */
    private static function loanCode(array $l): string
    {
        $code = trim((string)$l['code']);
        $name = trim((string)($l['product_name'] ?? $l['name'] ?? ''));
        if ($code === '' || strcasecmp($code, $name) === 0) {
            return $name !== '' ? $name : $code;
        }
        return $name !== '' ? $code . ' ' . $name : $code;
    }

    /** The letter of a bill type in the key of one bill (level 2 of a bill: "bw123", the water bill 123) */
    private const BILL_TAGS = ['water' => 'w', 'one_time' => 'o', 'installment' => 'i', 'recurring' => 'r'];

    /** The key of one bill for level 2 ("" for a kind of bill with none) */
    private static function billKey(array $b): string
    {
        $tag = self::BILL_TAGS[$b['type']] ?? '';
        return $tag !== '' ? 'b' . $tag . (int)$b['id'] : '';
    }

    /**
     * Water bills: one row per bill, by its bill date (oldest first), never added up per account or bill code; the
     * bills of every water-service account of the member that are not cancelled (version 74: "the water bill should be
     * displayed per bill date, do not lump")
     */
    private static function waterBills(array $m): array
    {
        $accts = self::waterAccounts($m);
        $many = count($accts) > 1;
        $out = [];
        $total = '0';
        $open = 0;
        foreach (BillAccounts::billsOf(array_keys($accts)) as $b) {
            if ($b['state'] === 'cancelled') {
                continue;
            }
            $total = Dec::add($total, $b['balance'], 2);
            $open += $b['open'] ? 1 : 0;
            $out[] = ['drill' => self::billKey($b), 'date' => $b['bill_date'], 'name' => BillAccounts::codeLabel((int)($b['code_id'] ?? 0), $b['code'], $b['code_desc'] ?? ''),
                'sub' => implode(', ', array_filter([$b['invoice_no'] !== '' ? 'invoice ' . $b['invoice_no'] : '', $b['due_date'] ? 'due ' . fdate($b['due_date']) : '',
                    mb_strtolower($b['status']), $many && $b['account_no'] !== '' ? 'account ' . $b['account_no'] : ''])),
                'amount' => Dec::fix($b['amount']), 'paid' => Dec::fix($b['paid']), 'balance' => Dec::fix($b['balance'])];
        }
        $facts = [];
        if ($out) {
            $facts['Bills'] = count($out) . ($open ? ', ' . $open . ' open' : ', all paid');
        }
        foreach ($accts as $a) {
            $facts['Water-service account ' . trim((string)$a['account_number'])] = self::waterAccountState($a);
        }
        return ['kind' => 'water', 'title' => self::KINDS['water'], 'total' => Dec::fix($total),
            'columns' => [['key' => 'date', 'label' => 'Bill date', 'type' => 'date'], ['key' => 'name', 'label' => 'Bill'], ['key' => 'amount', 'label' => 'Billed', 'type' => 'money'],
                ['key' => 'paid', 'label' => 'Paid', 'type' => 'money'], ['key' => 'balance', 'label' => 'Balance', 'type' => 'money']],
            'rows' => $out, 'facts' => $facts,
            'note' => 'Every bill of the member\'s water-service accounts that is not cancelled, one row per bill date: water bills, one-time, installment and recurring bills (the Fixed Share Capital bills are in the share capital). A row opens the bill with its payments.',
            'empty' => $accts ? 'No bill yet.' : 'No water-service account.'];
    }

    private static function waterAccountState(array $a): string
    {
        if (strtoupper(trim((string)($a['status'] ?? 'A'))) !== 'A') {
            return 'Inactive';
        }
        return (string)($a['connection_status'] ?? 'active') === 'disconnected' ? 'Active, disconnected' : 'Active, connected';
    }

    // ================================================================================== level 2: the transactions

    /**
     * What makes one row of level 1: title, sub (the row's name), sums (label => amount: the totals by kind of
     * transaction), sections (one per account, loan or bill code: heading, facts, tables [caption, columns, rows,
     * foot]). Null when the key is not one of the member's.
     */
    public static function level2(array $m, string $kind, string $key): ?array
    {
        $mid = (int)$m['id'];
        $id = (int)substr($key, 1);
        $tag = $key[0] ?? '';
        return match (true) {
            $kind === 'share' && $tag === 'p' => self::savingsDetail($mid, 'share', $id, null),
            $kind === 'savings' && $tag === 'a' => self::savingsDetail($mid, 'savings', null, $id),
            $kind === 'td' && $tag === 'p' => self::tdDetail($mid, $id),
            $kind === 'loans' && $tag === 'p' => self::loanDetail($mid, $id),
            $kind === 'water' && $tag === 'c' => self::waterDetail($m, $id),
            $kind === 'water' && $tag === 'b' => self::waterDetail($m, null, substr($key, 1)),
            default => null,
        };
    }

    /** The kind of a savings transaction for its column: deposit, interest, dividend or withdrawal; and its amount there */
    private static function savingsKind(array $t, string $kind): array
    {
        $code = (string)$t['txn_code'];
        $side = null;
        if ((int)($t['is_error_correct'] ?? 0) === 1 && (string)($t['related_code'] ?? '') !== '') {
            // an error correction goes with what it corrects: a correction of a deposit is a deposit taken back
            $code = (string)$t['related_code'];
            $side = (string)($t['related_side'] ?? '');
        }
        $net = Dec::sub($t['credit'], $t['debit'], 2);
        if (in_array($code, self::DIVIDEND_CODES, true) || ($kind === 'share' && in_array($code, self::INTEREST_CODES, true))) {
            return [$kind === 'share' ? 'dividend' : 'deposit', $net];
        }
        if (in_array($code, self::INTEREST_CODES, true)) {
            return ['interest', $net];
        }
        $credit = $side !== null && $side !== '' ? $side === 'credit' : Dec::isPos($net);
        return $credit ? ['deposit', $net] : ['withdrawal', Dec::neg($net)];
    }

    /** The transactions of one savings / share capital / time deposit account, oldest first, voided ones left out */
    private static function savingsTxns(int $accountId): array
    {
        return DB::all("SELECT t.id, t.txn_date, t.txn_code, t.description, t.debit, t.credit, t.or_no, t.trans_no, t.txn_id, t.is_cleared,
                               c.description AS code_desc, c.is_error_correct, c.related_code, rc.entry_side AS related_side, x.txn_no, x.txn_type
                          FROM sav_txns t
                          LEFT JOIN sav_txn_codes c ON c.code = t.txn_code
                          LEFT JOIN sav_txn_codes rc ON rc.code = c.related_code
                          LEFT JOIN transactions x ON x.id = t.txn_id
                         WHERE t.account_id = :a AND t.is_voided = 0
                         ORDER BY t.txn_date, t.id", ['a' => $accountId]);
    }

    /** A document reference and, when the user may open it, its page */
    private static function ref(?string $no, $txnId, ?string $txnType): array
    {
        $no = trim((string)$no);
        $href = null;
        if ($txnId && $txnType) {
            try {
                if (Access::page(Txn::page((string)$txnType))) {
                    $href = Txn::url(['id' => (int)$txnId, 'txn_type' => (string)$txnType]);
                }
            } catch (Throwable $e) {
                $href = null;
            }
        }
        return ['ref' => $no, 'href' => $href];
    }

    /** Share capital (by product) and savings (one account): the transactions of each account by kind */
    private static function savingsDetail(int $mid, string $kind, ?int $productId, ?int $accountId): ?array
    {
        $accts = self::accounts($mid, $kind === 'share' ? ['share_capital'] : ['ordinary', 'special'], $productId, $accountId);
        if (!$accts) {
            return null;
        }
        $kinds = $kind === 'share' ? ['deposit' => 'Deposits', 'dividend' => 'Dividends', 'withdrawal' => 'Withdrawals'] : ['deposit' => 'Deposits', 'interest' => 'Interest', 'withdrawal' => 'Withdrawals'];
        $sums = array_fill_keys(array_keys($kinds), '0');
        $sections = [];
        $total = '0';
        foreach ($accts as $a) {
            $rows = [];
            $bal = '0';
            $sec = array_fill_keys(array_keys($kinds), '0');
            foreach (self::savingsTxns((int)$a['id']) as $t) {
                [$k, $amt] = self::savingsKind($t, $kind);
                $bal = Dec::add($bal, Dec::sub($t['credit'], $t['debit'], 2), 2);
                $sec[$k] = Dec::add($sec[$k], $amt, 2);
                $ref = self::ref($t['or_no'] ?: ($t['trans_no'] ?: $t['txn_no']), $t['txn_id'], $t['txn_type']);
                $desc = trim((string)$t['code_desc']) !== '' ? (string)$t['code_desc'] : (string)$t['txn_code'];
                $row = ['date' => $t['txn_date'], 'ref' => $ref['ref'], 'href' => $ref['href'], 'what' => $desc,
                    'sub' => trim((string)$t['description']) !== '' && strcasecmp(trim((string)$t['description']), $desc) !== 0 ? trim((string)$t['description']) : '',
                    'balance' => Dec::fix($bal)];
                foreach ($kinds as $kk => $_) {
                    $row[$kk] = $kk === $k ? Dec::fix($amt) : '';
                }
                if ((int)$t['is_cleared'] === 0) {
                    $row['sub'] = trim($row['sub'] . ' (check not yet cleared)');
                }
                $rows[] = $row;
            }
            foreach ($sec as $kk => $v) {
                $sums[$kk] = Dec::add($sums[$kk], $v, 2);
            }
            $total = Dec::add($total, $a['balance'], 2);
            $cols = [['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'ref', 'label' => 'Reference', 'type' => 'ref'], ['key' => 'what', 'label' => 'Transaction']];
            foreach ($kinds as $kk => $_) {
                $cols[] = ['key' => $kk, 'label' => ['deposit' => 'Deposit', 'dividend' => 'Dividend', 'interest' => 'Interest', 'withdrawal' => 'Withdrawal'][$kk], 'type' => 'money'];
            }
            $cols[] = ['key' => 'balance', 'label' => 'Balance', 'type' => 'money'];
            $foot = ['date' => '', 'ref' => '', 'what' => 'Total', 'balance' => Dec::fix($bal)] + array_map(fn($v) => Dec::fix($v), $sec);
            $facts = ['Product' => self::productName($a), 'Opened' => $a['opened_on'] ? fdate($a['opened_on']) : '', 'Status' => ucfirst((string)$a['status']), 'Balance' => Dec::money($a['balance'])];
            $note = Dec::cmp($bal, Dec::of($a['balance'])) !== 0 ? 'The transactions add up to ' . Dec::money($bal) . '; the account shows ' . Dec::money($a['balance']) . '.' : '';
            $sections[] = ['heading' => 'Account ' . $a['account_no'], 'link' => ['page' => 'sav.accounts', 'params' => ['id' => (int)$a['id']], 'label' => 'Open the account'],
                'facts' => $facts, 'note' => $note,
                'tables' => [['caption' => $kind === 'share' ? 'Deposits, dividends and withdrawals' : 'Deposits, interest and withdrawals', 'columns' => $cols, 'rows' => $rows, 'foot' => $foot,
                    'empty' => 'No transaction yet.']]];
        }
        $first = $accts[0];
        $sumOut = [];
        foreach ($kinds as $kk => $label) {
            $sumOut[$label] = Dec::fix($sums[$kk]);
        }
        $sumOut['Balance'] = Dec::fix($total);
        return ['kind' => $kind, 'title' => self::KINDS[$kind], 'name' => $kind === 'share' ? self::productName($first) : $first['account_no'] . ', ' . self::productName($first),
            'total' => Dec::fix($total), 'sums' => $sumOut, 'sections' => $sections];
    }

    /** Time deposits of a product: each placement's deposits and withdrawals, and the accruals of its interest */
    private static function tdDetail(int $mid, int $productId): ?array
    {
        $accts = self::accounts($mid, ['time_deposit'], $productId);
        if (!$accts) {
            return null;
        }
        $sections = [];
        $sumDep = '0';
        $sumWd = '0';
        $sumAcc = '0';
        $total = '0';
        foreach ($accts as $a) {
            $rows = [];
            $bal = '0';
            $dep = '0';
            $wd = '0';
            foreach (self::savingsTxns((int)$a['id']) as $t) {
                [$k, $amt] = self::savingsKind($t, 'savings');
                $bal = Dec::add($bal, Dec::sub($t['credit'], $t['debit'], 2), 2);
                $ref = self::ref($t['or_no'] ?: ($t['trans_no'] ?: $t['txn_no']), $t['txn_id'], $t['txn_type']);
                $desc = trim((string)$t['code_desc']) !== '' ? (string)$t['code_desc'] : (string)$t['txn_code'];
                // interest credited to the placement (renewed with it) is a deposit of the principal
                $isWd = $k === 'withdrawal';
                $v = $isWd ? $amt : Dec::sub($t['credit'], $t['debit'], 2);
                if ($isWd) {
                    $wd = Dec::add($wd, $v, 2);
                } else {
                    $dep = Dec::add($dep, $v, 2);
                }
                $rows[] = ['date' => $t['txn_date'], 'ref' => $ref['ref'], 'href' => $ref['href'], 'what' => $desc,
                    'sub' => trim((string)$t['description']) !== '' && strcasecmp(trim((string)$t['description']), $desc) !== 0 ? trim((string)$t['description']) : '',
                    'deposit' => $isWd ? '' : Dec::fix($v), 'withdrawal' => $isWd ? Dec::fix($v) : '', 'balance' => Dec::fix($bal)];
            }
            $places = DB::all('SELECT * FROM td_placements WHERE account_id = :a ORDER BY placement_date, id', ['a' => $a['id']]);
            $accRows = [];
            $accTotal = '0';
            foreach ($places as $pl) {
                $accruals = DB::all('SELECT a.*, x.txn_no, x.txn_type FROM td_accruals a LEFT JOIN transactions x ON x.id = a.txn_id WHERE a.placement_id = :p ORDER BY a.period_to, a.id', ['p' => $pl['id']]);
                $run = '0';
                // interest earned before the accruals on file (brought in by an import, or a placement older than them):
                // the accrued interest of the placement less its accruals
                $before = Dec::sub($pl['accrued_interest'], Dec::sum(array_column($accruals, 'amount')), 2);
                if ($pl['status'] === 'active' && Dec::isPos($before)) {
                    $run = $before;
                    $accRows[] = ['date' => $pl['placement_date'], 'ref' => '', 'href' => null, 'what' => 'Interest accrued before the accruals on file, certificate ' . $pl['certificate_no'],
                        'sub' => 'brought in with the placement', 'amount' => Dec::fix($before), 'accrued' => ''];
                }
                foreach ($accruals as $ac) {
                    $run = Dec::add($run, $ac['amount'], 2);
                    $ref = self::ref($ac['txn_no'], $ac['txn_id'], $ac['txn_type']);
                    $accRows[] = ['date' => $ac['accrual_date'], 'ref' => $ref['ref'], 'href' => $ref['href'], 'what' => 'Interest accrued, certificate ' . $pl['certificate_no'],
                        'sub' => fdate($ac['period_from']) . ' to ' . fdate($ac['period_to']), 'amount' => Dec::fix($ac['amount']), 'accrued' => Dec::fix($run)];
                }
                if ($pl['status'] === 'active') {
                    $accTotal = Dec::add($accTotal, $pl['accrued_interest'], 2);
                }
            }
            $sumDep = Dec::add($sumDep, $dep, 2);
            $sumWd = Dec::add($sumWd, $wd, 2);
            $sumAcc = Dec::add($sumAcc, $accTotal, 2);
            $total = Dec::add($total, $a['balance'], 2);
            $cur = $places ? $places[count($places) - 1] : null;
            $facts = ['Product' => self::productName($a), 'Status' => ucfirst((string)$a['status']), 'Principal' => Dec::money($a['balance'])];
            if ($cur) {
                $facts = ['Certificate' => (string)$cur['certificate_no'], 'Placed' => fdate($cur['placement_date']), 'Matures' => fdate($cur['maturity_date']),
                    'Term' => trim((string)$cur['term_label']) !== '' ? (string)$cur['term_label'] : (int)$cur['term_days'] . ' days',
                    'Rate' => rtrim(rtrim(Dec::fix($cur['rate'], 4), '0'), '.') . '% a year', 'Maturity value' => Dec::money($cur['maturity_value']),
                    'Accrued interest' => Dec::money($accTotal), 'Status' => ucfirst(str_replace('_', ' ', (string)$cur['status']))] + $facts;
            }
            $sections[] = ['heading' => 'Time deposit ' . $a['account_no'], 'link' => ['page' => 'sav.td', 'params' => [], 'label' => 'Open the Time Deposit Center'], 'facts' => $facts,
                'note' => Dec::cmp($bal, Dec::of($a['balance'])) !== 0 ? 'The transactions add up to ' . Dec::money($bal) . '; the account shows ' . Dec::money($a['balance']) . '.' : '',
                'tables' => [
                    ['caption' => 'Deposits and withdrawals', 'columns' => [['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'ref', 'label' => 'Reference', 'type' => 'ref'],
                        ['key' => 'what', 'label' => 'Transaction'], ['key' => 'deposit', 'label' => 'Deposit', 'type' => 'money'], ['key' => 'withdrawal', 'label' => 'Withdrawal', 'type' => 'money'],
                        ['key' => 'balance', 'label' => 'Principal', 'type' => 'money']],
                        'rows' => $rows, 'foot' => ['what' => 'Total', 'deposit' => Dec::fix($dep), 'withdrawal' => Dec::fix($wd), 'balance' => Dec::fix($bal)], 'empty' => 'No transaction yet.'],
                    ['caption' => 'Interest accruals', 'columns' => [['key' => 'date', 'label' => 'Accrued on', 'type' => 'date'], ['key' => 'ref', 'label' => 'Reference', 'type' => 'ref'],
                        ['key' => 'what', 'label' => 'Accrual'], ['key' => 'amount', 'label' => 'Amount', 'type' => 'money'], ['key' => 'accrued', 'label' => 'Accrued to date', 'type' => 'money']],
                        'rows' => $accRows, 'foot' => $accRows ? ['what' => 'Accrued interest of the placement' . (count($places) > 1 ? 's' : '') . ' still running', 'amount' => Dec::fix($accTotal)] : null,
                        'empty' => 'No accrual yet: the interest is accrued at the month-end run (Time Deposit Center).'],
                ]];
        }
        return ['kind' => 'td', 'title' => self::KINDS['td'], 'name' => self::productName($accts[0]), 'total' => Dec::fix($total),
            'sums' => ['Deposits' => Dec::fix($sumDep), 'Withdrawals' => Dec::fix($sumWd), 'Principal' => Dec::fix($total), 'Accrued interest' => Dec::fix($sumAcc)], 'sections' => $sections];
    }

    /** Loans of a loan code: each loan's releases and payments, with the charges between them */
    private static function loanDetail(int $mid, int $productId): ?array
    {
        $loans = DB::all('SELECT l.*, p.code, p.name AS product_name FROM loan_accounts l JOIN loan_products p ON p.id = l.product_id
                           WHERE l.member_id = :m AND l.product_id = :p AND l.status IN ' . self::LOAN_OPEN . ' ORDER BY l.release_date, l.id', ['m' => $mid, 'p' => $productId]);
        if (!$loans) {
            return null;
        }
        $sumRel = '0';
        $sumPay = '0';
        $sumOther = '0';
        $total = '0';
        $sections = [];
        foreach ($loans as $l) {
            $rows = [];
            $bal = '0';
            $rel = '0';
            $pay = '0';
            $oth = '0';
            foreach (DB::all("SELECT x.*, t.txn_no, t.txn_type FROM loan_txns x LEFT JOIN transactions t ON t.id = x.txn_id
                               WHERE x.loan_id = :l AND x.is_voided = 0 AND x.kind <> 'accrual' ORDER BY x.txn_date, x.id", ['l' => $l['id']]) as $x) {
                $dr = Dec::sum([$x['principal_dr'], $x['interest_dr'], $x['penalty_dr']]);
                $cr = Dec::sum([$x['principal_cr'], $x['interest_cr'], $x['penalty_cr']]);
                $bal = Dec::add($bal, Dec::sub($dr, $cr, 2), 2);
                $kind = (string)$x['kind'];
                $row = ['date' => $x['txn_date'], 'what' => Loans::ledgerKind($x), 'sub' => '', 'release' => '', 'payment' => '', 'other' => '', 'balance' => Dec::fix($bal)];
                $split = [];
                foreach (['principal' => 'principal', 'interest' => 'interest', 'penalty' => 'penalty'] as $c => $lbl) {
                    $v = Dec::sub($x[$c . '_cr'], $x[$c . '_dr'], 2);
                    if (!Dec::isZero($v)) {
                        $split[] = $lbl . ' ' . Dec::money(Dec::abs($v));
                    }
                }
                if ($kind === 'release') {
                    $row['release'] = Dec::fix($dr);
                    $rel = Dec::add($rel, $dr, 2);
                    if (Dec::isPos($x['interest_dr']) || Dec::isPos($x['penalty_dr'])) {
                        $row['sub'] = 'Principal ' . Dec::money($x['principal_dr']) . (Dec::isPos($x['interest_dr']) ? ', interest ' . Dec::money($x['interest_dr']) : '')
                            . (Dec::isPos($x['penalty_dr']) ? ', penalty ' . Dec::money($x['penalty_dr']) : '');
                    }
                } elseif (in_array($kind, ['payment', 'recovery', 'restructure', 'correction'], true)) {
                    $v = Dec::sub($cr, $dr, 2);
                    $row['payment'] = Dec::fix($v);
                    $pay = Dec::add($pay, $v, 2);
                    $row['sub'] = $split ? ucfirst(implode(', ', $split)) : '';
                } else {
                    $v = Dec::sub($dr, $cr, 2);
                    $row['other'] = Dec::fix($v);
                    $oth = Dec::add($oth, $v, 2);
                }
                $memo = trim((string)$x['memo']);
                // the memo when it says more than the entry ("Payment OR 000113" says what the entry and the reference say)
                if ($memo !== '' && stripos($memo, (string)$row['what']) !== 0 && !in_array($memo, ['Payment', 'Release'], true)) {
                    $row['sub'] = trim($memo . ($row['sub'] !== '' ? '; ' . mb_strtolower(mb_substr($row['sub'], 0, 1)) . mb_substr($row['sub'], 1) : ''));
                }
                $ref = self::ref($x['or_no'] ?: $x['txn_no'], $x['txn_id'], $x['txn_type']);
                $row['ref'] = $ref['ref'];
                $row['href'] = $kind === 'release' && $x['txn_id'] && Access::page('loan.release') ? url('loan.release', ['loan' => (int)$l['id']]) : $ref['href'];
                $rows[] = $row;
            }
            $owed = Dec::sum([$l['principal_balance'], $l['interest_balance'], $l['penalty_balance']]);
            $sumRel = Dec::add($sumRel, $rel, 2);
            $sumPay = Dec::add($sumPay, $pay, 2);
            $sumOther = Dec::add($sumOther, $oth, 2);
            $total = Dec::add($total, $owed, 2);
            $facts = ['Loan code' => self::loanCode($l),
                'Released' => fdate($l['release_date']), 'Maturity' => fdate($l['due_date']), 'Amount granted' => Dec::money($l['principal']),
                'Status' => ucwords(str_replace('_', ' ', (string)$l['status'])), 'Principal balance' => Dec::money($l['principal_balance']),
                'Interest balance' => Dec::money($l['interest_balance']), 'Penalty balance' => Dec::money($l['penalty_balance'])];
            $cols = [['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'ref', 'label' => 'Reference', 'type' => 'ref'], ['key' => 'what', 'label' => 'Entry'],
                ['key' => 'release', 'label' => 'Release', 'type' => 'money'], ['key' => 'payment', 'label' => 'Payment', 'type' => 'money']];
            if (array_filter($rows, fn($r) => $r['other'] !== '')) {
                // penalties, waivers, rebates, adjustments: shown when the loan has any
                $cols[] = ['key' => 'other', 'label' => 'Charges and credits', 'type' => 'money'];
            }
            $cols[] = ['key' => 'balance', 'label' => 'Balance', 'type' => 'money'];
            $sections[] = ['heading' => 'Loan ' . $l['loan_no'], 'link' => ['page' => 'loan.accounts', 'params' => ['id' => (int)$l['id']], 'label' => 'Open the loan'], 'facts' => $facts,
                'note' => Dec::cmp($bal, $owed) !== 0 ? 'The ledger adds up to ' . Dec::money($bal) . '; the loan shows ' . Dec::money($owed) . '.' : '',
                'tables' => [['caption' => 'Releases and payments', 'columns' => $cols,
                    'rows' => $rows, 'foot' => ['what' => 'Total', 'release' => Dec::fix($rel), 'payment' => Dec::fix($pay), 'other' => Dec::fix($oth), 'balance' => Dec::fix($bal)],
                    'empty' => 'No entry yet.']]];
        }
        $first = $loans[0];
        return ['kind' => 'loans', 'title' => self::KINDS['loans'], 'name' => self::loanCode($first),
            'total' => Dec::fix($total), 'sums' => ['Released' => Dec::fix($sumRel), 'Paid' => Dec::fix($sumPay)] + (Dec::isZero($sumOther) ? [] : ['Charges and credits' => Dec::fix($sumOther)]) + ['Balance' => Dec::fix($total)],
            'sections' => $sections];
    }

    /**
     * Water bills of a bill code ($codeId), or one bill ($bill: its key without the "b", as level 1 gives it): every
     * invoice and the payments applied to it, in date order with the running balance
     */
    private static function waterDetail(array $m, ?int $codeId, string $bill = ''): ?array
    {
        $accts = self::waterAccounts($m);
        $bills = array_values(array_filter(BillAccounts::billsOf(array_keys($accts)),
            fn($b) => $bill !== '' ? self::billKey($b) === 'b' . $bill : (int)($b['code_id'] ?? 0) === $codeId));
        if (!$bills) {
            return null;
        }
        $codeId ??= (int)($bills[0]['code_id'] ?? 0);
        $pays = self::waterPayments($bills);
        $events = [];
        $many = count($accts) > 1;
        foreach ($bills as $i => $b) {
            $date = $b['bill_date'] ?? '';
            $events[] = ['d' => $date, 'o' => 0, 'i' => $i, 'row' => ['date' => $date, 'ref' => $b['invoice_no'], 'href' => Access::page(BillAccounts::PAGE) ? url(BillAccounts::PAGE, ['status' => 'all', 'q' => $b['invoice_no']]) : null,
                'what' => $b['description'], 'sub' => trim(($b['due_date'] ? 'due ' . fdate($b['due_date']) . ', ' : '') . mb_strtolower($b['status']) . ($many ? ', account ' . $b['account_no'] : '')),
                'invoice' => $b['amount'], 'payment' => '']];
            $applied = '0';
            foreach ($pays[self::paySource($b['type']) . ':' . $b['id']] ?? [] as $p) {
                $applied = Dec::add($applied, $p['amount'], 2);
                $events[] = ['d' => $p['date'], 'o' => 1, 'i' => $i, 'row' => ['date' => $p['date'], 'ref' => $p['receipt'], 'href' => null, 'what' => 'Payment of ' . $b['invoice_no'],
                    'sub' => Dec::isPos($p['penalty']) ? 'penalty / compromise ' . Dec::money($p['penalty']) . ' collected with it' : '', 'invoice' => '', 'payment' => $p['amount']]];
            }
            // paid before the official receipts on file (a balance brought in from the former program, or settled
            // there): the bill's Paid amount stands for it
            $rest = Dec::sub($b['paid'], $applied, 2);
            if (Dec::isPos($rest)) {
                $events[] = ['d' => $date, 'o' => 1, 'i' => $i, 'row' => ['date' => $date, 'ref' => '', 'href' => null, 'what' => 'Paid on ' . $b['invoice_no'] . ' before the receipts on file',
                    'sub' => 'the amount paid the bill carries', 'invoice' => '', 'payment' => $rest]];
            }
        }
        usort($events, fn($x, $y) => [$x['d'], $x['i'], $x['o']] <=> [$y['d'], $y['i'], $y['o']]);
        $rows = [];
        $bal = '0';
        $inv = '0';
        $paid = '0';
        foreach ($events as $e) {
            $r = $e['row'];
            if ($r['invoice'] !== '') {
                $bal = Dec::add($bal, $r['invoice'], 2);
                $inv = Dec::add($inv, $r['invoice'], 2);
                $r['invoice'] = Dec::fix($r['invoice']);
            }
            if ($r['payment'] !== '') {
                $bal = Dec::sub($bal, $r['payment'], 2);
                $paid = Dec::add($paid, $r['payment'], 2);
                $r['payment'] = Dec::fix($r['payment']);
            }
            $r['balance'] = Dec::fix($bal);
            $rows[] = $r;
        }
        $open = count(array_filter($bills, fn($b) => $b['open']));
        $name = BillAccounts::codeLabel($codeId, $bills[0]['code'], $bills[0]['code_desc'] ?? '');
        $facts = ['Bills' => (string)count($bills), 'Open bills' => (string)$open, 'Billed' => Dec::money($inv), 'Paid' => Dec::money($paid)];
        if ($bill !== '') {
            // one bill: its date in the name, its own facts
            $b = $bills[0];
            $name .= ' dated ' . fdate($b['bill_date']);
            $facts = ['Bill date' => fdate($b['bill_date']), 'Due date' => fdate($b['due_date']), 'Invoice' => $b['invoice_no'], 'Status' => $b['status'], 'Billed' => Dec::money($inv), 'Paid' => Dec::money($paid)];
        }
        foreach ($accts as $a) {
            $facts['Account ' . trim((string)$a['account_number'])] = self::waterAccountState($a);
        }
        $nos = array_map(fn($a) => trim((string)$a['account_number']), $accts);
        return ['kind' => 'water', 'title' => self::KINDS['water'], 'name' => $name, 'total' => Dec::fix($bal),
            'sums' => ['Invoices' => Dec::fix($inv), 'Payments' => Dec::fix($paid), 'Balance' => Dec::fix($bal)],
            'sections' => [['heading' => $bill !== '' && $bills[0]['account_no'] !== '' ? 'Water-service account ' . $bills[0]['account_no'] : (count($nos) > 1 ? 'Water-service accounts ' : 'Water-service account ') . implode(', ', $nos),
                'link' => Access::page(BillAccounts::PAGE) ? ['page' => BillAccounts::PAGE, 'params' => $bill !== '' ? ['status' => 'all', 'q' => $bills[0]['invoice_no']] : ['status' => 'all', 'code' => $codeId > 0 ? (string)$codeId : ''], 'label' => 'Open the Bill Accounts Center'] : null,
                'facts' => $facts, 'note' => '',
                'tables' => [['caption' => 'Invoices and payments', 'columns' => [['key' => 'date', 'label' => 'Date', 'type' => 'date'], ['key' => 'ref', 'label' => 'Reference', 'type' => 'ref'],
                    ['key' => 'what', 'label' => 'Description'], ['key' => 'invoice', 'label' => 'Invoice', 'type' => 'money'], ['key' => 'payment', 'label' => 'Payment', 'type' => 'money'],
                    ['key' => 'balance', 'label' => 'Balance', 'type' => 'money']],
                    'rows' => $rows, 'foot' => ['what' => 'Total', 'invoice' => Dec::fix($inv), 'payment' => Dec::fix($paid), 'balance' => Dec::fix($bal)], 'empty' => 'No bill.']]]]];
    }
}
