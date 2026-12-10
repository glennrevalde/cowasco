<?php
declare(strict_types=1);

/**
 * Loans > Loan Release, version 79 (workbook v36): the released loans of a period, found by the loan product and the
 * member's name, and the deletion of a release made in error.
 *
 * A release is deleted by voiding its voucher (the Cash Voucher, the check of Write Checks or the loan release
 * voucher) with the reason, as the voucher's own Void does (Txn::void, CoopLedger::onVoid): the journal entry is
 * reversed, the loan is cancelled, the charges credited to savings or share capital are taken back, a loan it paid
 * off by renewal is open again, and the application goes back to Approved, waiting for release, so it can be released
 * again correctly (or cancelled on the Application Center). Only a loan with nothing recorded after its release can be
 * deleted: no payment, adjustment, waiver, penalty or interest accrual. A deleted (cancelled) loan is no longer listed
 * as a release, on this page or on Reports > Loan Releases.
 */
final class LoanReleases
{
    public const PAGE = 'loan.release';

    /** What a row of the loan's ledger is, in words (the kinds of loan_txns) */
    private const KIND_WORDS = [
        'payment' => ['payment', 'payments'], 'adjustment' => ['adjustment', 'adjustments'], 'waiver' => ['waiver', 'waivers'],
        'penalty' => ['penalty', 'penalties'], 'accrual' => ['interest accrual', 'interest accruals'], 'restructure' => ['renewal payoff', 'renewal payoffs'],
        'writeoff' => ['write-off', 'write-offs'], 'rebate' => ['interest rebate', 'interest rebates'], 'correction' => ['error correction', 'error corrections'],
        'recovery' => ['recovery', 'recoveries'],
    ];

    /** The kinds of rows recorded on each loan after its release (loan id => kind => count), for a list of loans */
    public static function recordedAfter(array $loanIds): array
    {
        $loanIds = array_values(array_unique(array_filter(array_map('intval', $loanIds))));
        if (!$loanIds) {
            return [];
        }
        $out = [];
        foreach (DB::all("SELECT x.loan_id, x.kind, COUNT(*) AS n FROM loan_txns x JOIN loan_accounts l ON l.id = x.loan_id
                           WHERE x.loan_id IN (" . implode(',', $loanIds) . ") AND x.is_voided = 0 AND x.kind <> 'release'
                             AND (l.release_txn_id IS NULL OR x.txn_id IS NULL OR x.txn_id <> l.release_txn_id)
                           GROUP BY x.loan_id, x.kind") as $r) {
            $out[(int)$r['loan_id']][(string)$r['kind']] = (int)$r['n'];
        }
        return $out;
    }

    /** "2 payments and 1 interest accrual" */
    public static function kindsText(array $kinds): string
    {
        $parts = [];
        foreach ($kinds as $k => $n) {
            $w = self::KIND_WORDS[$k] ?? [str_replace('_', ' ', $k) . ' entry', str_replace('_', ' ', $k) . ' entries'];
            $parts[] = $n . ' ' . ($n === 1 ? $w[0] : $w[1]);
        }
        if (count($parts) > 1) {
            $last = array_pop($parts);
            return implode(', ', $parts) . ' and ' . $last;
        }
        return $parts[0] ?? '';
    }

    /**
     * Why the release of a loan cannot be deleted (empty: it can). $after: the loan's kinds recorded after the release
     * (recordedAfter()), worked out here when not given. $full = false (a list of releases): the loan's own entries,
     * its status and the closing date only; what else stops the void of the voucher (a cleared cheque, a closed teller
     * shift ...) is said when the deletion is tried.
     */
    public static function deleteBlockers(array $loan, ?array $after = null, bool $full = true): array
    {
        if ($loan['status'] === 'cancelled') {
            return ['Loan ' . $loan['loan_no'] . ' is already deleted (cancelled).'];
        }
        if ($loan['release_mode'] === 'opening' || !$loan['release_txn_id']) {
            return ['Loan ' . $loan['loan_no'] . ' was brought over from the former system: delete it on Members & Others > Imported Records.'];
        }
        $out = [];
        if (!$full) {
            $after ??= self::recordedAfter([(int)$loan['id']])[(int)$loan['id']] ?? [];
            if ($after) {
                $out[] = 'Loan ' . $loan['loan_no'] . ' already has ' . self::kindsText($after) . ' recorded after its release. Only a loan with no payment (or any other entry) after the release can be deleted: void those first.';
            }
            if (in_array($loan['status'], ['paid', 'written_off', 'renewed'], true)) {
                $out[] = 'Loan ' . $loan['loan_no'] . ' is ' . mb_strtolower(Loans::LOAN_STATUSES[$loan['status']] ?? $loan['status']) . '.';
            }
            $closing = Settings::closingDate();
            if ($closing && $loan['release_date'] <= $closing && !Access::special('closed_period_changes')) {
                $out[] = 'It was released on or before the closing date (' . fdate($closing) . '): the books of that date are closed.';
            }
            return $out;
        }
        $t = Txn::load((int)$loan['release_txn_id']);
        if (!$t) {
            return ['The release voucher of loan ' . $loan['loan_no'] . ' is no longer on file.'];
        }
        if ((int)$t['is_voided'] === 1) {
            return ['The release voucher of loan ' . $loan['loan_no'] . ' is already void.'];
        }
        $after ??= self::recordedAfter([(int)$loan['id']])[(int)$loan['id']] ?? [];
        if ($after) {
            $out[] = 'Loan ' . $loan['loan_no'] . ' already has ' . self::kindsText($after) . ' recorded after its release. Only a loan with no payment (or any other entry) after the release can be deleted: void those first.';
        }
        if (in_array($loan['status'], ['paid', 'written_off', 'renewed'], true)) {
            $out[] = 'Loan ' . $loan['loan_no'] . ' is ' . mb_strtolower(Loans::LOAN_STATUSES[$loan['status']] ?? $loan['status']) . '.';
        }
        // what stops the void of the voucher itself (a cleared cheque, a closed teller shift, the closing date ...);
        // the loan's own entries are said above already
        try {
            Txn::assertPeriod(null, $t);
        } catch (UserError $e) {
            $out[] = $e->getMessage();
        }
        foreach (Txn::blockers($t, false) as $b) {
            if (!str_contains($b, 'already has payments or adjustments') && !str_contains($b, 'its release can no longer be voided')) {
                $out[] = $b;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * Deletes the release of a loan made in error: its voucher is voided with the reason (see the class comment).
     * Needs the Delete right on Loan Release; a user without the Approve right there needs a supervisor's approval, as
     * the void of a voucher does. Returns the message for the user.
     */
    public static function delete(int $loanId, string $reason, string $pageKey = self::PAGE): string
    {
        if (!Access::can($pageKey, 'delete')) {
            fail('You are not allowed to delete a loan release: it takes the Delete right on Loans > Loan Release (System Administration > User Role Configuration).');
        }
        $reason = trim(preg_replace('/\s+/', ' ', $reason));
        if (mb_strlen($reason) < 5) {
            fail('Enter the reason for deleting the release (at least 5 characters): it is kept with the voided voucher and in the audit trail.');
        }
        $loan = Loans::loan($loanId);
        if (!$loan) {
            fail('Loan not found.');
        }
        if (!Coop::branchAllowed($loan['branch_id'] ? (int)$loan['branch_id'] : null)) {
            fail('Loan ' . $loan['loan_no'] . ' is of another branch.');
        }
        if ($b = self::deleteBlockers($loan)) {
            fail(implode(' ', $b));
        }
        $t = Txn::load((int)$loan['release_txn_id']);
        $approver = Approval::check($pageKey, !Access::can($pageKey, 'approve'), 'deletion of the release of loan ' . $loan['loan_no']);
        $app = $loan['application_id'] ? DB::row('SELECT application_no FROM loan_applications WHERE id = :a', ['a' => $loan['application_id']]) : null;
        Txn::void((int)$t['id'], mb_substr('Loan release deleted: ' . $reason, 0, 255), $approver);
        Audit::log('delete', 'loan', 'loan_account', (int)$loan['id'], $loan['loan_no'] . ' ' . $loan['member_name'], ['page_key' => $pageKey, 'reason' => $reason,
            'amount' => (float)$loan['principal'], 'approved_by' => $approver['username'] ?? null,
            'snapshot' => ['principal' => $loan['principal'], 'net_proceeds' => $loan['net_proceeds'], 'release_date' => $loan['release_date'], 'voucher' => LoanVouchers::label($t['txn_type']) . ' ' . $t['txn_no']]]);
        return 'The release of loan ' . $loan['loan_no'] . ' (' . $loan['member_name'] . ', ' . Dec::money($loan['principal']) . ') is deleted: ' . LoanVouchers::label($t['txn_type']) . ' ' . $t['txn_no']
            . ' is voided and the loan is cancelled.' . ($app ? ' Application ' . $app['application_no'] . ' is back under "Approved, waiting for release".' : '');
    }
}
