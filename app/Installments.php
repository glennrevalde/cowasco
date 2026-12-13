<?php
declare(strict_types=1);

/**
 * Installment invoices (version 80, workbook v37): an invoice paid in equal amortizations, monthly or semi-monthly
 * over a number of months, with no interest: like a loan, without the interest.
 *
 *   Amount (the invoice total)
 *   Less: Downpayment            a customer payment (Receive Payments) applied to the invoice
 *   Net Amount for Installment   what the amortizations pay
 *   Terms                        an installment term: a number of months (terms.installment_months)
 *   Monthly Payment Due          the net amount over the number of amortizations (the last takes the centavos left)
 *
 * The invoice stays an ordinary invoice (txn_type 'invoice') for the ledger, Receive Payments, the customer's balance
 * and statements; its plan and schedule are in installment_plans and installment_schedule (no. 0 = the downpayment).
 * What has been paid on it (payments and credits applied, as Receive Payments and the POS apply them) is taken by the
 * amortizations oldest first: so the dues, the A/R aging and the penalties follow the schedule.
 */
final class Installments
{
    public const PAGE = 'cust.installments';
    public const SEQ = 'installment_invoice';
    public const MODES = ['monthly' => 'Monthly', 'semi_monthly' => 'Semi-Monthly'];
    public const MAX_MONTHS = 360;

    private static ?bool $ready = null;
    private static ?array $ids = null;
    private static array $schedules = [];

    /** The migration 2027_07_11 is in */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            try {
                DB::value('SELECT COUNT(*) FROM installment_plans WHERE 1 = 0');
                DB::value('SELECT COUNT(installment_months) FROM terms WHERE 1 = 0');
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
        self::$ids = null;
        self::$schedules = [];
    }

    /** Is this transaction an installment invoice (one query for the whole request) */
    public static function isPlan(int $txnId): bool
    {
        if (!self::ready()) {
            return false;
        }
        self::$ids ??= array_flip(array_map('intval', DB::column('SELECT txn_id FROM installment_plans')));
        return isset(self::$ids[$txnId]);
    }

    public static function modeLabel(string $mode): string
    {
        return self::MODES[$mode] ?? ucfirst(str_replace('_', ' ', $mode));
    }

    /** "Monthly Payment Due" / "Semi-Monthly Payment Due" */
    public static function dueLabel(string $mode): string
    {
        return self::modeLabel($mode) . ' Payment Due';
    }

    // ------------------------------------------------------------------ terms in months

    /** The installment terms: id => name (active ones, unless $withId is one that is not) */
    public static function terms(?int $withId = null): array
    {
        if (!self::ready()) {
            return [];
        }
        return DB::pairs('SELECT id, name FROM terms WHERE installment_months > 0 AND (is_active = 1 OR id = :w) ORDER BY installment_months, name',
            ['w' => (int)$withId]);
    }

    /** The number of months of an installment term (0 when it is not one) */
    public static function termMonths(?int $termsId): int
    {
        return $termsId ? (int)DB::value('SELECT installment_months FROM terms WHERE id = :id', ['id' => $termsId]) : 0;
    }

    // ------------------------------------------------------------------ the schedule

    /** The number of amortizations: one a month, or two (semi-monthly) */
    public static function count(int $months, string $mode): int
    {
        return $mode === 'semi_monthly' ? $months * 2 : $months;
    }

    /** The first due date proposed: one period after the invoice date (as a loan's first amortization) */
    public static function firstDue(string $txnDate, string $mode): string
    {
        return Coop::nthDue($txnDate, $mode, 1);
    }

    /**
     * The schedule: the downpayment (no. 0, due on the invoice date, when there is one) and the amortizations, equal,
     * the last one taking the centavos left. Refuses what cannot make a schedule.
     * @return array{rows: array<int, array{seq_no: int, due_date: string, amount: string}>, net: string, each: string, count: int, last_due: string}
     */
    public static function build($total, $down, int $months, string $mode, string $firstDue, string $txnDate): array
    {
        if (!isset(self::MODES[$mode])) {
            fail('Choose the mode of payment: Monthly or Semi-Monthly.');
        }
        if ($months < 1 || $months > self::MAX_MONTHS) {
            fail('Choose the terms: the number of months of the installment (1 to ' . self::MAX_MONTHS . ').');
        }
        if (!valid_date($firstDue)) {
            fail('Enter the first due date.');
        }
        if ($firstDue < $txnDate) {
            fail('The first due date (' . fdate($firstDue) . ') cannot be before the invoice date (' . fdate($txnDate) . ').');
        }
        $totalC = self::cents($total);
        $downC = self::cents($down);
        if ($totalC <= 0) {
            fail('Add the items of the invoice: its amount is what the installment pays.');
        }
        if ($downC < 0) {
            fail('The downpayment cannot be less than zero.');
        }
        if ($downC >= $totalC) {
            fail('The downpayment (' . money($downC / 100) . ') must be less than the amount of the invoice (' . money($totalC / 100) . '): the rest is what the amortizations pay.');
        }
        $n = self::count($months, $mode);
        $netC = $totalC - $downC;
        if ($netC < $n) {
            fail('The net amount for installment (' . money($netC / 100) . ') is too small for ' . $n . ' amortizations.');
        }
        $eachC = (int)round($netC / $n);
        if ($netC - $eachC * ($n - 1) < 1) {
            $eachC = intdiv($netC, $n);
        }
        $rows = [];
        if ($downC > 0) {
            $rows[] = ['seq_no' => 0, 'due_date' => $txnDate, 'amount' => self::fromCents($downC)];
        }
        $due = $firstDue;
        for ($k = 1; $k <= $n; $k++) {
            $due = Coop::nthDue($firstDue, $mode, $k - 1);
            $rows[] = ['seq_no' => $k, 'due_date' => $due, 'amount' => self::fromCents($k === $n ? $netC - $eachC * ($n - 1) : $eachC)];
        }
        return ['rows' => $rows, 'net' => self::fromCents($netC), 'each' => self::fromCents($eachC), 'count' => $n, 'last_due' => $due];
    }

    private static function cents($v): int
    {
        return (int)round((float)Dec::fix((string)$v, 2) * 100);
    }

    private static function fromCents(int $c): string
    {
        return number_format($c / 100, 2, '.', '');
    }

    // ------------------------------------------------------------------ reading a plan

    public static function plan(int $txnId): ?array
    {
        if (!self::ready()) {
            return null;
        }
        return DB::row('SELECT p.*, tm.name AS terms_name FROM installment_plans p LEFT JOIN terms tm ON tm.id = p.terms_id WHERE p.txn_id = :t', ['t' => $txnId]);
    }

    /**
     * Where the downpayment of a plan stands (version 81, workbook v38). While its payment is applied to the invoice it
     * is changed in Receive Payments, so the form shows it fixed ('locked'). Once that payment is deleted, voided or no
     * longer applied to the invoice, or when it was never received, the downpayment is not paid: the form lets it be
     * edited again ('why' says what happened to it).
     * @return array{locked: bool, unpaid: bool, txn: ?array, applied: float, why: string}
     */
    public static function downState(?array $plan): array
    {
        $out = ['locked' => false, 'unpaid' => false, 'txn' => null, 'applied' => 0.0, 'why' => ''];
        if (!$plan || Dec::cmp((string)$plan['downpayment'], '0') <= 0) {
            return $out;
        }
        $out['unpaid'] = true;
        $id = (int)($plan['downpayment_txn_id'] ?? 0);
        $p = $id ? Txn::load($id) : null;
        if (!$id) {
            // never received, or its payment deleted (Txn::delete lets go of it)
            return $out;
        }
        if (!$p || !in_array($p['txn_type'], Balances::CUSTOMER_CREDITS, true)) {
            $out['why'] = 'Its payment was deleted.';
            return $out;
        }
        $out['txn'] = $p;
        if ((int)$p['is_voided'] === 1) {
            $out['why'] = 'Its payment ' . Txn::ref($p) . ' is void.';
            return $out;
        }
        $out['applied'] = r2(DB::value('SELECT COALESCE(SUM(amount + discount + withholding), 0) FROM payment_applications WHERE payment_txn_id = :p AND target_txn_id = :t',
            ['p' => $id, 't' => (int)$plan['txn_id']]));
        if ($out['applied'] < 0.005) {
            $out['why'] = 'Its payment ' . Txn::ref($p) . ' is no longer applied to this invoice.';
            return $out;
        }
        $out['locked'] = true;
        $out['unpaid'] = false;
        return $out;
    }

    public static function schedule(int $txnId): array
    {
        return self::$schedules[$txnId] ??= DB::all('SELECT seq_no, due_date, amount FROM installment_schedule WHERE txn_id = :t ORDER BY seq_no', ['t' => $txnId]);
    }

    /**
     * Each amortization as of a date: what was paid on it (the payments and credits applied to the invoice, oldest
     * amortization first) and what is left, with its status; and the dues.
     * @return array{rows: array, paid: float, balance: float, due_now: float, overdue: float, overdue_count: int, next: ?array, paid_count: int, count: int}
     */
    public static function status(array $t, ?string $asOf = null): array
    {
        $asOf ??= today();
        $sched = self::schedule((int)$t['id']);
        $live = (int)$t['is_voided'] === 0 && (int)$t['is_pending'] === 0 && $t['txn_date'] <= $asOf;
        $applied = $live ? Balances::applied((int)$t['id'], $asOf) : 0.0;
        $open = $live ? Balances::open($t, $asOf) : 0.0;
        $left = $applied;
        $rows = [];
        $sumOpen = 0.0;
        foreach ($sched as $s) {
            $amt = (float)$s['amount'];
            $paid = r2(min($amt, max(0.0, $left)));
            $left = r2($left - $paid);
            $rows[] = ['seq_no' => (int)$s['seq_no'], 'due_date' => $s['due_date'], 'amount' => $amt, 'paid' => $paid, 'open' => r2($amt - $paid)];
            $sumOpen += r2($amt - $paid);
        }
        // the invoice changed since its schedule (it should not): the difference goes on the last amortization
        $diff = r2($open - $sumOpen);
        if ($live && $rows && abs($diff) >= 0.005) {
            $last = count($rows) - 1;
            $rows[$last]['open'] = max(0.0, r2($rows[$last]['open'] + $diff));
        }
        $dueNow = $overdue = 0.0;
        $overdueCount = $paidCount = $count = 0;
        $next = null;
        foreach ($rows as &$r) {
            if ($r['seq_no'] > 0) {
                $count++;
            }
            if (!$live) {
                $r['status'] = (int)$t['is_voided'] === 1 ? 'void' : 'pending';
                continue;
            }
            if ($r['open'] < 0.005) {
                $r['status'] = 'paid';
                $paidCount += $r['seq_no'] > 0 ? 1 : 0;
                continue;
            }
            if ($r['due_date'] < $asOf) {
                $r['status'] = 'overdue';
                $overdue += $r['open'];
                $overdueCount++;
                $dueNow += $r['open'];
            } elseif ($r['due_date'] === $asOf) {
                $r['status'] = 'due';
                $dueNow += $r['open'];
            } else {
                $r['status'] = $r['paid'] > 0 ? 'partial' : 'upcoming';
                $next ??= $r;
            }
        }
        unset($r);
        return ['rows' => $rows, 'paid' => r2($applied), 'balance' => r2($open), 'due_now' => r2($dueNow), 'overdue' => r2($overdue),
            'overdue_count' => $overdueCount, 'next' => $next, 'paid_count' => $paidCount, 'count' => $count];
    }

    public static function statusLabel(string $s): string
    {
        return ['paid' => 'Paid', 'overdue' => 'Overdue', 'due' => 'Due today', 'partial' => 'Partly paid', 'upcoming' => 'Not yet due',
            'void' => 'Void', 'pending' => 'Pending'][$s] ?? $s;
    }

    /** "Downpayment" / "3 of 12" */
    public static function partLabel(int $seq, int $count): string
    {
        return $seq === 0 ? 'Downpayment' : $seq . ' of ' . $count;
    }

    /**
     * The A/R aging of an installment invoice: one piece for each amortization not fully paid, with its own due date
     * (the downpayment not received is due on the invoice date).
     */
    public static function agingPieces(array $t, string $asOf): array
    {
        $st = self::status($t, $asOf);
        $out = [];
        foreach ($st['rows'] as $r) {
            if ($r['open'] >= 0.005) {
                $out[] = ['seq_no' => $r['seq_no'], 'due_date' => $r['due_date'], 'open' => $r['open'], 'part' => self::partLabel($r['seq_no'], $st['count'])];
            }
        }
        return $out;
    }

    /** What a customer owes on installment invoices now (Receive Payments, POS): txn id => status summary + plan */
    public static function duesOf(int $customerId, bool $withJobs = true, ?string $asOf = null): array
    {
        if (!self::ready()) {
            return [];
        }
        $ids = [$customerId];
        if ($withJobs) {
            $ids = array_merge($ids, array_map('intval', DB::column('SELECT id FROM customers WHERE parent_id = :c', ['c' => $customerId])));
        }
        [$in, $p] = DB::in('c', $ids);
        $out = [];
        foreach (DB::all("SELECT t.*, ip.pay_mode, ip.installment_amount FROM transactions t JOIN installment_plans ip ON ip.txn_id = t.id
                           WHERE t.customer_id IN $in AND t.is_voided = 0 AND t.is_pending = 0 AND t.status IN ('open','partial')
                           ORDER BY t.txn_date, t.id", $p) as $t) {
            $st = self::status($t, $asOf);
            if ($st['balance'] < 0.005) {
                continue;
            }
            $out[(int)$t['id']] = $st + ['txn_no' => $t['txn_no'], 'pay_mode' => $t['pay_mode'], 'installment_amount' => (float)$t['installment_amount']];
        }
        return $out;
    }

    /** One line about the dues of an installment invoice: "Due now: P1,000.00 (2 overdue). Next: 3 of 12, P500.00 on Jan 15, 2027." */
    public static function duesText(array $st): string
    {
        $parts = [];
        if ($st['due_now'] > 0) {
            $parts[] = 'Due now: ' . money($st['due_now']) . ($st['overdue_count'] > 0 ? ' (' . $st['overdue_count'] . ' overdue)' : '') . '.';
        } else {
            $parts[] = 'Nothing due now.';
        }
        if ($st['next']) {
            $parts[] = 'Next: ' . self::partLabel($st['next']['seq_no'], $st['count']) . ', ' . money($st['next']['open']) . ' on ' . fdate($st['next']['due_date']) . '.';
        }
        return implode(' ', $parts);
    }

    /** The amount to collect now: what is due, or else the next amortization */
    public static function collectNow(array $st): float
    {
        return $st['due_now'] > 0 ? $st['due_now'] : ($st['next']['open'] ?? 0.0);
    }

    // ------------------------------------------------------------------ saving a plan

    /**
     * Saves the plan and the schedule of an invoice just saved (in the same database transaction), with its
     * downpayment: received now (a customer payment, as Receive Payments records it, applied to this invoice), or a
     * payment or credit already received applied to it.
     *
     * $in: terms_id, pay_mode, first_due, penalty_rate, penalty_grace_days,
     *      down_how ('none' | 'receive' | 'apply' | 'later': not received yet | 'keep': as it is), down_amount,
     *      down_method_id, down_account_id, down_ref_no, down_payment_id
     */
    public static function savePlan(int $txnId, array $in, string $pageKey): array
    {
        return DB::tx(function () use ($txnId, $in, $pageKey) {
            $t = Txn::load($txnId);
            if (!$t || $t['txn_type'] !== 'invoice') {
                fail('The installment invoice was not found.');
            }
            $old = self::plan($txnId);
            $termsId = (int)($in['terms_id'] ?? 0) ?: null;
            $months = self::termMonths($termsId);
            if ($months < 1) {
                fail('Choose the terms of the installment (the number of months).');
            }
            $mode = (string)($in['pay_mode'] ?? '');
            $penalty = (string)Dec::fix((string)($in['penalty_rate'] ?? '0'), 4);
            if (Dec::cmp($penalty, '0') < 0 || Dec::cmp($penalty, '100') > 0) {
                fail('The penalty is a rate a month from 0 to 100 %.');
            }
            $grace = (int)($in['penalty_grace_days'] ?? 0);
            if ($grace < 0 || $grace > 365) {
                fail('The grace period of the penalty is 0 to 365 days.');
            }

            // the downpayment: while its payment is applied to the invoice it stays as it is (it is changed in Receive
            // Payments). Otherwise (none yet, or its payment deleted, voided or no longer applied: version 81) it is what
            // the form says: none, received now, applied from a payment already received, or not received yet (it stays
            // on the schedule, due on the invoice date, and what the customer pays goes to it first)
            $state = self::downState($old);
            $how = (string)($in['down_how'] ?? 'none');
            $made = null;
            if ($state['locked'] || ($how === 'keep' && $old)) {
                $down = (string)$old['downpayment'];
                $downTxn = $state['locked'] ? (int)$old['downpayment_txn_id'] : null;
            } elseif ($how === 'none') {
                $down = '0.00';
                $downTxn = null;
            } else {
                $amt = (string)Dec::fix((string)($in['down_amount'] ?? '0'), 2);
                if (Dec::cmp($amt, '0') <= 0) {
                    fail('Enter the amount of the downpayment, or choose "No downpayment".');
                }
                if (Dec::cmp($amt, (string)$t['total']) >= 0) {
                    fail('The downpayment (' . money($amt) . ') must be less than the amount of the invoice (' . money($t['total']) . ').');
                }
                if ($how === 'receive') {
                    $made = self::receiveDown($t, $amt, $in);
                    $downTxn = $made;
                } elseif ($how === 'apply') {
                    $downTxn = self::applyDown($t, $amt, (int)($in['down_payment_id'] ?? 0), $pageKey);
                } elseif ($how === 'later' && $state['unpaid']) {
                    $downTxn = null;
                } else {
                    fail('Choose how the downpayment was received.');
                }
                $down = $amt;
            }

            $sch = self::build($t['total'], $down, $months, $mode, (string)($in['first_due'] ?? ''), (string)$t['txn_date']);
            $row = [
                'terms_id' => $termsId, 'months' => $months, 'pay_mode' => $mode, 'first_due' => (string)$in['first_due'],
                'downpayment' => $down, 'downpayment_txn_id' => $downTxn, 'installments' => $sch['count'], 'installment_amount' => $sch['each'],
                'penalty_rate' => $penalty, 'penalty_grace_days' => $grace,
            ];
            if ($old) {
                DB::update('installment_plans', $row + ['updated_at' => date('Y-m-d H:i:s')], 'txn_id = :t', ['t' => $txnId]);
            } else {
                DB::insert('installment_plans', $row + ['txn_id' => $txnId, 'created_by' => Auth::id()]);
            }
            DB::run('DELETE FROM installment_schedule WHERE txn_id = :t', ['t' => $txnId]);
            foreach ($sch['rows'] as $r) {
                DB::insert('installment_schedule', $r + ['txn_id' => $txnId]);
            }
            // the invoice is due in full on its last amortization, on the installment terms
            DB::update('transactions', ['due_date' => $sch['last_due'], 'terms_id' => $termsId], 'id = :id', ['id' => $txnId]);
            self::$ids = null;
            unset(self::$schedules[$txnId]);
            Audit::log($old ? 'edit' : 'create', 'cust', 'installment_plan', $txnId, Txn::ref($t), [
                'page_key' => $pageKey, 'before' => $old, 'after' => $row,
                'reason' => self::summary($row, (string)$t['total'], $sch),
            ]);
            return ['schedule' => $sch, 'down_payment_id' => $made];
        });
    }

    /** "P120,000.00 less P20,000.00 downpayment = P100,000.00 in 12 Monthly amortizations of P8,333.33 from Jan 15, 2027" */
    public static function summary(array $plan, string $total, array $sch): string
    {
        return money($total) . (Dec::cmp((string)$plan['downpayment'], '0') > 0 ? ' less ' . money($plan['downpayment']) . ' downpayment' : '')
            . ' = ' . money($sch['net']) . ' in ' . $sch['count'] . ' ' . strtolower(self::modeLabel((string)$plan['pay_mode'])) . ' amortizations of '
            . money($sch['each']) . ' from ' . fdate((string)$plan['first_due']);
    }

    /** The downpayment received now: a customer payment (as Receive Payments records it) applied to the invoice */
    private static function receiveDown(array $t, string $amt, array $in): int
    {
        $method = (int)($in['down_method_id'] ?? 0) ?: null;
        $acct = (int)($in['down_account_id'] ?? 0) ?: Accts::get('undeposited_funds');
        if (!in_array($acct, array_map('intval', array_keys(Accts::depositTo())), true)) {
            fail('Choose where the downpayment is deposited.');
        }
        $h = [
            'txn_date' => $t['txn_date'], 'customer_id' => (int)$t['customer_id'],
            'ref_no' => trim((string)($in['down_ref_no'] ?? '')) !== '' ? mb_substr(trim((string)$in['down_ref_no']), 0, 30) : null,
            'payment_method_id' => $method, 'account_id' => $acct, 'account2_id' => Accts::get('ar'),
            'memo' => 'Downpayment on ' . Txn::ref($t), 'total' => $amt, 'discount_amount' => 0, 'withholding_amount' => 0,
        ];
        if (Classes::ready()) {
            $h['class_id'] = $t['class_id'] ?? null;
        }
        return Txn::save('payment', $h, [], null, ['keep_totals' => true, 'applications' => [['target_txn_id' => (int)$t['id'], 'amount' => $amt]]]);
    }

    /** The downpayment from a payment (or credit memo) of the customer already received: applied to the invoice */
    private static function applyDown(array $t, string $amt, int $paymentId, string $pageKey): int
    {
        $c = $paymentId ? Txn::load($paymentId) : null;
        $top = (int)DB::value('SELECT COALESCE(parent_id, id) FROM customers WHERE id = :id', ['id' => $t['customer_id']]);
        $ctop = $c ? (int)DB::value('SELECT COALESCE(parent_id, id) FROM customers WHERE id = :id', ['id' => (int)$c['customer_id']]) : 0;
        if (!$c || !in_array($c['txn_type'], Balances::CUSTOMER_CREDITS, true) || (int)$c['is_voided'] === 1 || $ctop !== $top) {
            fail('Choose a payment of this customer received through Receive Payments.');
        }
        $avail = Balances::creditRemaining($c);
        if (Dec::cmp((string)$avail, $amt) < 0) {
            fail('Only ' . money($avail) . ' of ' . Txn::ref($c) . ' is not yet applied: the downpayment cannot be ' . money($amt) . '.');
        }
        DB::insert('payment_applications', ['payment_txn_id' => (int)$c['id'], 'target_txn_id' => (int)$t['id'], 'amount' => $amt]);
        Balances::refreshApplications((int)$c['id'], [(int)$t['id']]);
        Audit::log('apply_credit', 'cust', 'transaction', (int)$c['id'], Txn::ref($c), ['page_key' => $pageKey, 'amount' => $amt, 'reason' => 'Downpayment on ' . Txn::ref($t)]);
        return (int)$c['id'];
    }

    /** The payments and credits of a customer (and its jobs) not fully applied: for "Apply a payment already received" */
    public static function creditsFor(int $customerId): array
    {
        $top = (int)DB::value('SELECT COALESCE(parent_id, id) FROM customers WHERE id = :id', ['id' => $customerId]) ?: $customerId;
        $out = [];
        foreach (array_merge([$top], array_map('intval', DB::column('SELECT id FROM customers WHERE parent_id = :c', ['c' => $top]))) as $cid) {
            foreach (Balances::customerCredits($cid) as $c) {
                $out[(int)$c['id']] = ['ref' => Txn::ref($c), 'date' => $c['txn_date'], 'left' => (float)$c['remaining']];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ penalties

    /**
     * The penalty of an overdue amortization as of a date: its rate a month on what is left of it, for the days past
     * its due date and grace period (or since the last assessment). 0 when the invoice charges no penalty.
     */
    public static function penalty(array $plan, float $open, string $dueDate, string $asOf, ?string $lastCharged): array
    {
        $rate = (float)$plan['penalty_rate'];
        if ($rate <= 0 || $open <= 0) {
            return ['charge' => 0.0, 'days' => 0];
        }
        $from = date('Y-m-d', strtotime($dueDate . ' +' . (int)$plan['penalty_grace_days'] . ' days'));
        if ($from >= $asOf) {
            return ['charge' => 0.0, 'days' => 0];
        }
        $start = max($dueDate, (string)$lastCharged);
        $days = max(0, (int)floor((strtotime($asOf) - strtotime($start)) / 86400));
        return ['charge' => $days > 0 ? $open * $rate / 100 * $days / 30 : 0.0, 'days' => $days];
    }
}
