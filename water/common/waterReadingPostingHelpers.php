<?php
/**
 * Posting a water bill from its reading (version 78).
 *
 * Used by Generate SOA / Post Billing (every unposted reading of a period, process/postBilling.php) and by Collections
 * (Cashier) > Bill this member now > Reading Entry (the reading of the member under collection, typed and billed at
 * once, process/collectionReadingBill.php). The rules are the same for both:
 *   - the billing period is open and has ended (its end date and time have passed);
 *   - the bill date is not before the period end date and not in the future;
 *   - the due date is the period end date plus the term in days (never typed);
 *   - the amount comes from the reading's immutable snapshot, never worked out again from today's tariff;
 *   - a bill above zero posts its invoice (the account's customer) with the class of the posting.
 */
require_once __DIR__ . '/billingHelpers.php';
require_once __DIR__ . '/billingPeriodHelpers.php';
require_once __DIR__ . '/waterRateBillingHelpers.php';
require_once __DIR__ . '/waterBillingSnapshotHelpers.php';
require_once __DIR__ . '/../process/collectionAccountingHelpers.php';

if (!function_exists('wr_posting_valid_date')) {
    function wr_posting_valid_date(string $date): bool
    {
        $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        $errors = DateTimeImmutable::getLastErrors();
        return $parsed instanceof DateTimeImmutable
            && ($errors === false || (($errors['warning_count'] ?? 0) === 0 && ($errors['error_count'] ?? 0) === 0))
            && $parsed->format('Y-m-d') === $date;
    }
}

if (!function_exists('wr_period_has_ended')) {
    /** The period's end date and time have passed: its water bills can be posted */
    function wr_period_has_ended(array $period): bool
    {
        return new DateTimeImmutable('now') >= new DateTimeImmutable((string)$period['end_date']);
    }
}

if (!function_exists('wr_posting_dates')) {
    /**
     * Checks the bill date and the term of a posting for the period (locked open by the caller) and works out the due
     * date: the period end date plus the term. A late posting (after that due date) is allowed: the bill is due at once.
     *
     * @return array{due_date:string, late:bool}
     */
    function wr_posting_dates(array $period, string $billingDate, int $termDays): array
    {
        if (!wr_posting_valid_date($billingDate)) {
            throw new InvalidArgumentException('Invalid billing date.');
        }
        if ($termDays < 1 || $termDays > 3650) {
            throw new InvalidArgumentException('Term days must be between 1 and 3650.');
        }
        $periodEndAt = new DateTimeImmutable((string)$period['end_date']);
        if (!wr_period_has_ended($period)) {
            throw new InvalidArgumentException('This billing period has not ended yet. Water bills can be posted only after the configured period end date and time.');
        }
        $billingDay = DateTimeImmutable::createFromFormat('!Y-m-d', $billingDate);
        if ($billingDay > new DateTimeImmutable('today')) {
            throw new InvalidArgumentException('Future billing dates are not allowed.');
        }
        if ($billingDate < $periodEndAt->format('Y-m-d')) {
            throw new InvalidArgumentException('Billing date cannot be earlier than the period end date.');
        }
        $dueDate = $periodEndAt->modify('+' . $termDays . ' days')->format('Y-m-d');
        return ['due_date' => $dueDate, 'late' => $billingDate > $dueDate];
    }
}

if (!function_exists('wr_post_reading')) {
    /**
     * Posts one unposted reading as a water bill, inside the caller's transaction (the period locked open by it).
     * $draft is the bill_readings row read FOR UPDATE with the account's status as member_status.
     *
     * @return array{amount_due:string, amount_cents:int, journal_voucher_id:?int, global_ref_number:int}
     */
    function wr_post_reading(PDO $pdo, array $period, array $draft, string $billingDate, int $termDays, string $dueDate, int $classId, int $userId, array $auditExtra = []): array
    {
        $periodId = (int)$period['period_id'];
        if (strtoupper((string)($draft['member_status'] ?? '')) !== 'A') {
            throw new RuntimeException("Member #{$draft['member_id']} is inactive. Resolve the account before posting.");
        }
        if ((int)($draft['snapshot_version'] ?? 0) !== 1 || empty($draft['snapshot_hash'])) {
            throw new RuntimeException(
                "Reading #{$draft['reading_id']} is a legacy draft without an immutable snapshot. " .
                'Run the supplied snapshot backfill in maintenance mode or re-save and review the draft before posting.'
            );
        }

        $snapshot = water_snapshot_from_reading($draft);
        $details = water_snapshot_details($snapshot);
        if ((int)$details['consumption'] !== (int)$draft['consumption']) {
            throw new RuntimeException("Reading #{$draft['reading_id']} consumption no longer matches its immutable snapshot.");
        }
        $amountDueCents = water_rate_decimal_to_scaled_int($details['amount_due'], 2);
        $amountDue = water_rate_scaled_to_decimal($amountDueCents, 2);
        if (water_rate_decimal_to_scaled_int($draft['amount_due'], 2) !== $amountDueCents) {
            throw new RuntimeException("Reading #{$draft['reading_id']} amount does not match its immutable snapshot.");
        }

        $globalRef = (int)($draft['global_ref_number'] ?? 0);
        if ($globalRef <= 0) {
            $globalRef = generateGlobalRef($pdo);
            $assignRef = $pdo->prepare('UPDATE bill_readings SET global_ref_number = ? WHERE reading_id = ? AND (global_ref_number IS NULL OR global_ref_number = 0)');
            $assignRef->execute([$globalRef, (int)$draft['reading_id']]);
            if ($assignRef->rowCount() !== 1) throw new RuntimeException('Could not assign a stable global reference number.');
        }

        // the class of the posting (Chart of Accounts > Class List) replaces the former branch / segment / division
        $branchId = 0;
        $segmentId = 0;
        $divisionId = 0;
        $journalVoucherId = null;
        if ($amountDueCents > 0) {
            if (wc_journal_exists($pdo, 'WBILL-' . (int)$draft['reading_id'])) {
                throw new RuntimeException("Reading #{$draft['reading_id']} already has a billing journal but is still marked draft.");
            }
            $journal = WaterPosting::withClass($classId, fn() => wc_create_water_billing_journal_from_breakdown(
                $pdo,
                (int)$draft['reading_id'],
                (int)$draft['member_id'],
                $details,
                $billingDate,
                $branchId,
                $segmentId,
                $divisionId
            ));
            $journalVoucherId = $journal['journal_head_id'] ?? null;
            if (!$journalVoucherId) throw new RuntimeException("Billing journal was not created for reading #{$draft['reading_id']}.");
        }

        $stmtUpdate = $pdo->prepare("
            UPDATE bill_readings
            SET is_billed = 1,
                billing_date = ?,
                due_date = ?,
                term_days = ?,
                amount_due = ?,
                billing_journal_voucher_id = ?,
                branch_id = ?, segment_id = ?, division_id = ?,
                updated_at = NOW()
            WHERE reading_id = ?
              AND period_id = ?
              AND is_billed = 0
              AND is_paid = 0
              AND snapshot_hash = ?
              AND COALESCE(bill_lifecycle_status, 'active') = 'active'
        ");
        $stmtUpdate->execute([
            $billingDate,
            $dueDate,
            $termDays,
            $amountDue,
            $journalVoucherId,
            $branchId,
            $segmentId,
            $divisionId,
            (int)$draft['reading_id'],
            $periodId,
            (string)$draft['snapshot_hash'],
        ]);
        if ($stmtUpdate->rowCount() !== 1) {
            throw new RuntimeException("Reading #{$draft['reading_id']} changed state before posting completed.");
        }
        if (water_class_columns()) {
            $pdo->prepare('UPDATE bill_readings SET class_id = ? WHERE reading_id = ?')->execute([$classId, (int)$draft['reading_id']]);
        }

        logAudit($pdo, $userId, 'POST_WATER_BILL', 'bill_readings', (string)$draft['reading_id'], json_encode([
            'global_ref_number' => $globalRef,
            'period_id' => $periodId,
            'billing_date' => $billingDate,
            'due_date' => $dueDate,
            'term_days' => $termDays,
            'amount_due' => $amountDue,
            'snapshot_hash' => $draft['snapshot_hash'],
            'zero_amount_bill' => $amountDueCents <= 0,
            'journal_voucher_id' => $journalVoucherId,
            'class_id' => $classId,
        ] + $auditExtra, JSON_UNESCAPED_SLASHES));

        return [
            'amount_due' => $amountDue,
            'amount_cents' => $amountDueCents,
            'journal_voucher_id' => $journalVoucherId ? (int)$journalVoucherId : null,
            'global_ref_number' => $globalRef,
        ];
    }
}
