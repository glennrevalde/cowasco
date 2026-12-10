<?php
require_once __DIR__ . '/waterPipeSizeHelpers.php';
/**
 * Server-authoritative meter-reading workflow.
 *
 * Previous readings, record ownership, period state, and bill immutability are
 * enforced here under database locks. Browser-supplied previous readings and
 * override flags are never trusted.
 */

require_once __DIR__ . '/billingHelpers.php';
require_once __DIR__ . '/billingPeriodHelpers.php';
require_once __DIR__ . '/waterRateBillingHelpers.php';
require_once __DIR__ . '/waterBillingSnapshotHelpers.php';
require_once __DIR__ . '/memberAddressHelpers.php';

if (!function_exists('wr_parse_whole_reading')) {
    function wr_parse_whole_reading($value, string $label = 'Present reading'): int
    {
        if ($value === null || $value === '') {
            throw new InvalidArgumentException("{$label} is required.");
        }
        $raw = trim((string)$value);
        if (!preg_match('/^\d+$/', $raw)) {
            throw new InvalidArgumentException("{$label} must be a non-negative whole number.");
        }
        if (strlen($raw) > 10 || (float)$raw > 2147483647) {
            throw new InvalidArgumentException("{$label} is too large.");
        }
        return (int)$raw;
    }
}

if (!function_exists('wr_lock_open_period')) {
    function wr_lock_open_period(PDO $pdo, int $periodId): array
    {
        if ($periodId <= 0) {
            throw new InvalidArgumentException('A valid billing period is required.');
        }
        $period = bp_fetch_for_update($pdo, $periodId);
        bp_assert_open($period, 'accept meter readings');
        return $period;
    }
}

if (!function_exists('wr_lock_active_member')) {
    function wr_lock_active_member(PDO $pdo, int $memberId): array
    {
        if ($memberId <= 0) {
            throw new InvalidArgumentException('A valid member is required.');
        }
        $stmt = $pdo->prepare('SELECT pkey, account_number, rc_id, pipe_size_id, status, zone FROM water_accounts WHERE pkey = ? FOR UPDATE');
        $stmt->execute([$memberId]);
        $member = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$member || strtoupper((string)($member['status'] ?? '')) !== 'A') {
            throw new RuntimeException("Member #{$memberId} was not found or is inactive.");
        }
        if ((int)($member['rc_id'] ?? 0) <= 0) {
            throw new RuntimeException("Member #{$memberId} has no assigned water rate code.");
        }
        if ((int)($member['pipe_size_id'] ?? 0) <= 0) {
            throw new RuntimeException("Member #{$memberId} has no assigned pipe size.");
        }
        water_pipe_size_require_active($pdo, (int)$member['pipe_size_id'], true);
        return $member;
    }
}

if (!function_exists('wr_member_matches_filter')) {
    function wr_member_matches_filter(PDO $pdo, int $memberId, ?array $filter): bool
    {
        if (!$filter) {
            return true;
        }
        $type = strtolower(trim((string)($filter['type'] ?? '')));
        $value = trim((string)($filter['value'] ?? ''));
        if ($value === '' || !in_array($type, ['street', 'zone'], true)) {
            return false;
        }

        if ($type === 'zone') {
            $stmt = $pdo->prepare("SELECT COUNT(*) FROM water_accounts WHERE pkey = ? AND status = 'A' AND TRIM(CAST(zone AS CHAR)) = ?");
            $stmt->execute([$memberId, $value]);
            return (int)$stmt->fetchColumn() === 1;
        }

        $primaryAddressTypeId = member_primary_address_type_id($pdo);
        $stmt = $pdo->prepare("
            SELECT COUNT(*)
            FROM memberaddress ma
            JOIN addresses a ON a.pkey = ma.address_key
            WHERE ma.member_key = ?
              AND ma.address_type_key = ?
              AND ma.status = 'A'
              AND LOWER(TRIM(a.street)) = LOWER(TRIM(?))
        ");
        $stmt->execute([$memberId, $primaryAddressTypeId, $value]);
        return (int)$stmt->fetchColumn() > 0;
    }
}

if (!function_exists('wr_assert_no_future_reading')) {
    function wr_assert_no_future_reading(PDO $pdo, int $memberId, array $period): void
    {
        $stmt = $pdo->prepare("
            SELECT br.reading_id, bp.bp_code, bp.start_date
            FROM bill_readings br
            JOIN bill_periods bp ON bp.period_id = br.period_id
            WHERE br.member_id = ?
              AND bp.start_date > ?
              AND COALESCE(br.bill_lifecycle_status, 'active') <> 'deleted'
            ORDER BY bp.start_date ASC, bp.period_id ASC
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$memberId, $period['start_date']]);
        $future = $stmt->fetch(PDO::FETCH_ASSOC);
        if ($future) {
            throw new RuntimeException(
                "A later reading already exists in period {$future['bp_code']} ({$future['start_date']}). " .
                'Earlier readings cannot be inserted or changed after the chain has advanced.'
            );
        }
    }
}

if (!function_exists('wr_derive_previous_reading')) {
    function wr_derive_previous_reading(PDO $pdo, int $memberId, array $period): array
    {
        // a water bill of the former system (billing period FORMER-<date>, the Consolidated Import) has no reading
        $stmt = $pdo->prepare("
            SELECT br.reading_id, br.period_id, br.pres_reading, bp.bp_code, bp.start_date, bp.end_date
            FROM bill_readings br
            JOIN bill_periods bp ON bp.period_id = br.period_id
            WHERE br.member_id = ?
              AND bp.start_date < ?
              AND bp.bp_code NOT LIKE 'FORMER-%'
              AND COALESCE(br.bill_lifecycle_status, 'active') <> 'deleted'
            ORDER BY bp.start_date DESC, bp.end_date DESC, bp.period_id DESC, br.reading_id DESC
            LIMIT 1
            FOR UPDATE
        ");
        $stmt->execute([$memberId, $period['start_date']]);
        $previous = $stmt->fetch(PDO::FETCH_ASSOC);
        return [
            'reading' => $previous ? (int)$previous['pres_reading'] : 0,
            'source' => $previous ?: null,
        ];
    }
}

/*
 * The Previous Reading typed by the user (version 78, workbook v35): for the migration from the former system, where
 * the meter already shows a reading the new system does not know, the previous reading of a reading can be typed
 * instead of taken from the account's last reading. An account allows it at most WR_TYPED_PREVIOUS_MAX times (its
 * readings with bill_readings.prev_reading_typed = 1, a deleted bill not counted); after that the previous reading is
 * locked to the last reading and only the present reading is typed. Changing the typed previous reading of an unposted
 * reading that is already one of them is not another time. Typing the reading the account would take anyway is not a
 * time either.
 */
if (!defined('WR_TYPED_PREVIOUS_MAX')) {
    define('WR_TYPED_PREVIOUS_MAX', 2);
}

if (!function_exists('wr_typed_previous_ready')) {
    /** False until database/migrations/2027_06_27_typed_previous_reading.sql has been run */
    function wr_typed_previous_ready(PDO $pdo): bool
    {
        static $ready = [];
        $key = spl_object_hash($pdo);
        if (!isset($ready[$key])) {
            try {
                $pdo->query('SELECT COUNT(prev_reading_typed) FROM bill_readings WHERE 1 = 0');
                $ready[$key] = true;
            } catch (Throwable $e) {
                $ready[$key] = false;
            }
        }
        return $ready[$key];
    }
}

if (!function_exists('wr_typed_previous_used')) {
    /** How many readings of the account had their previous reading typed (a deleted bill and $exceptReadingId left out) */
    function wr_typed_previous_used(PDO $pdo, int $memberId, ?int $exceptReadingId = null): int
    {
        if (!wr_typed_previous_ready($pdo)) {
            return 0;
        }
        $sql = "SELECT COUNT(*) FROM bill_readings
                 WHERE member_id = ? AND prev_reading_typed = 1
                   AND COALESCE(bill_lifecycle_status, 'active') <> 'deleted'";
        $args = [$memberId];
        if ($exceptReadingId) {
            $sql .= ' AND reading_id <> ?';
            $args[] = $exceptReadingId;
        }
        $st = $pdo->prepare($sql);
        $st->execute($args);
        return (int)$st->fetchColumn();
    }
}

if (!function_exists('wr_typed_previous_used_map')) {
    /** member id => readings with the previous reading typed, the reading of $periodId left out (for a batch) */
    function wr_typed_previous_used_map(PDO $pdo, array $memberIds, int $periodId): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $memberIds))));
        if (!$ids || !wr_typed_previous_ready($pdo)) {
            return [];
        }
        $out = [];
        foreach (array_chunk($ids, 500) as $chunk) {
            $st = $pdo->prepare("SELECT member_id, COUNT(*) FROM bill_readings
                                  WHERE member_id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")
                                    AND prev_reading_typed = 1 AND period_id <> ?
                                    AND COALESCE(bill_lifecycle_status, 'active') <> 'deleted'
                                  GROUP BY member_id");
            $st->execute(array_merge($chunk, [$periodId]));
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$member, $n]) {
                $out[(int)$member] = (int)$n;
            }
        }
        return $out;
    }
}

if (!function_exists('wr_typed_previous_state')) {
    /**
     * What the Previous Reading box of an account shows for a period: the reading it takes from the last reading
     * ($derived), the one of the unposted reading of the period when that was typed, and whether it can be typed.
     *   $current   the account's reading of the period (or null): reading_id, prev_reading, prev_reading_typed, and
     *              whether it can still be changed ($currentMutable)
     *   $used      the account's typed readings, that one left out
     */
    function wr_typed_previous_state(bool $ready, int $derived, ?array $current, bool $currentMutable, int $used): array
    {
        $typed = $ready && $current && (int)($current['prev_reading_typed'] ?? 0) === 1;
        $max = WR_TYPED_PREVIOUS_MAX;
        $left = max(0, $max - $used);
        $editable = $ready && (!$current || $currentMutable) && ($typed || $left > 0);
        if (!$ready) {
            $note = 'Typing the previous reading needs the database update 2027_06_27_typed_previous_reading.sql.';
        } elseif ($current && !$currentMutable) {
            $note = $typed ? 'Typed for this reading (posted, so it stays).' : 'From the account\'s last reading.';
        } elseif ($typed) {
            $note = 'Typed for this reading. It can be changed while the reading is not posted.'
                . ($left > 0 ? '' : ' The account has no other time left.');
        } elseif ($left > 0) {
            $note = 'From the account\'s last reading. For the migration from the former system it can be typed '
                . ($left === 1 ? 'one more time' : $left . ' more times') . ' for this account.';
        } else {
            $note = 'Locked: it was already typed ' . ($max === 2 ? 'twice' : $max . ' times') . ' for this account, so it comes from the last reading.';
        }
        return [
            'derived' => $derived,
            'previous' => $typed ? (int)$current['prev_reading'] : $derived,
            'typed' => $typed,
            'used' => $used,
            'left' => $left,
            'max' => $max,
            'editable' => $editable,
            'ready' => $ready,
            'note' => $note,
        ];
    }
}

if (!function_exists('wr_fetch_current_for_update')) {
    function wr_fetch_current_for_update(PDO $pdo, int $memberId, int $periodId): ?array
    {
        $stmt = $pdo->prepare('SELECT * FROM bill_readings WHERE member_id = ? AND period_id = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$memberId, $periodId]);
        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }
}

if (!function_exists('wr_assert_draft_mutable')) {
    function wr_assert_draft_mutable(array $reading): void
    {
        if ((int)($reading['is_billed'] ?? 0) === 1) {
            throw new RuntimeException('This reading is already billed and is immutable. Use the controlled billing-adjustment workflow instead.');
        }
        if ((int)($reading['is_paid'] ?? 0) === 1) {
            throw new RuntimeException('This reading is already paid and cannot be edited.');
        }
        if (strtolower((string)($reading['bill_lifecycle_status'] ?? 'active')) !== 'active' || !empty($reading['deleted_at'])) {
            throw new RuntimeException('This reading is not active and cannot be edited.');
        }
    }
}

if (!function_exists('wr_delete_draft_reading')) {
    /**
     * Deletes an unposted reading (a draft) inside an already-open caller transaction, the period locked open by the
     * caller (version 46: Reading Entry > Recorded Readings > Delete). A posted (billed) or paid reading stays: it is
     * corrected through Billing Adjustments. A reading followed by a later reading of the same member stays too: the
     * later one's previous reading was taken from it. Returns the row as it was.
     */
    function wr_delete_draft_reading(PDO $pdo, array $period, int $readingId, string $reason, int $userId): array
    {
        $reason = trim(preg_replace('/\s+/u', ' ', $reason));
        if (mb_strlen($reason) < 5) {
            throw new InvalidArgumentException('Give a reason of at least 5 characters for deleting the reading.');
        }
        if ($readingId <= 0) {
            throw new InvalidArgumentException('Choose the reading to delete.');
        }
        $stmt = $pdo->prepare('SELECT * FROM bill_readings WHERE reading_id = ? AND period_id = ? LIMIT 1');
        $stmt->execute([$readingId, (int)$period['period_id']]);
        $probe = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$probe) {
            throw new RuntimeException('The reading is no longer on file for this period. Refresh the list.');
        }
        $memberId = (int)$probe['member_id'];
        // the member first, then the reading: the order the save of a reading locks them in
        $pdo->prepare('SELECT pkey FROM water_accounts WHERE pkey = ? FOR UPDATE')->execute([$memberId]);
        $stmt = $pdo->prepare('SELECT * FROM bill_readings WHERE reading_id = ? AND period_id = ? LIMIT 1 FOR UPDATE');
        $stmt->execute([$readingId, (int)$period['period_id']]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row || (int)$row['member_id'] !== $memberId) {
            throw new RuntimeException('The reading changed before it could be deleted. Refresh the list.');
        }
        wr_assert_draft_mutable($row);
        wr_assert_no_future_reading($pdo, $memberId, $period);

        $del = $pdo->prepare("DELETE FROM bill_readings
                               WHERE reading_id = ? AND period_id = ? AND is_billed = 0 AND is_paid = 0
                                 AND COALESCE(bill_lifecycle_status, 'active') = 'active'");
        $del->execute([$readingId, (int)$period['period_id']]);
        if ($del->rowCount() !== 1) {
            throw new RuntimeException('The reading was posted or changed before it could be deleted. Refresh the list.');
        }
        logAudit($pdo, $userId, 'DELETE_METER_READING', 'bill_readings', (string)$readingId, water_snapshot_json([
            'reason' => $reason,
            'period_id' => (int)$period['period_id'],
            'period_code' => (string)($period['bp_code'] ?? ''),
            'member_id' => $memberId,
            'global_ref_number' => (int)($row['global_ref_number'] ?? 0),
            'previous_reading' => (int)$row['prev_reading'],
            'present_reading' => (int)$row['pres_reading'],
            'consumption' => (int)$row['consumption'],
            'amount_due' => (float)($row['amount_due'] ?? 0),
            'entry_mode' => (string)($row['entry_mode'] ?? ''),
            'encoded_by' => (string)($row['encoded_by'] ?? ''),
            'snapshot_hash' => (string)($row['snapshot_hash'] ?? ''),
        ]));
        return $row;
    }
}

if (!function_exists('wr_existing_snapshot_details')) {
    function wr_existing_snapshot_details(array $reading): ?array
    {
        if ((int)($reading['snapshot_version'] ?? 0) !== 1 || empty($reading['snapshot_hash'])) {
            return null;
        }
        return water_snapshot_details(water_snapshot_from_reading($reading));
    }
}

if (!function_exists('wr_save_draft_reading')) {
    /**
     * Save one reading inside an already-open caller transaction.
     *
     * $previousInput (version 78): the Previous Reading typed by the user, or null to take it from the account's last
     * reading (an unposted reading whose previous reading was typed keeps it). A typed reading other than the last one
     * is allowed WR_TYPED_PREVIOUS_MAX times an account (wr_typed_previous_state).
     */
    function wr_save_draft_reading(
        PDO $pdo,
        array $period,
        int $memberId,
        $presentInput,
        string $entryMode,
        string $encodedBy,
        int $userId,
        ?int $expectedReadingId = null,
        ?array $batchFilter = null,
        $previousInput = null
    ): array {
        $entryMode = strtoupper($entryMode);
        if (!in_array($entryMode, ['INDIVIDUAL', 'BATCH'], true)) {
            throw new InvalidArgumentException('Invalid meter-reading entry mode.');
        }

        wr_lock_active_member($pdo, $memberId);
        if (!wr_member_matches_filter($pdo, $memberId, $batchFilter)) {
            throw new RuntimeException("Member #{$memberId} does not belong to the selected batch filter.");
        }
        wr_assert_no_future_reading($pdo, $memberId, $period);

        $existing = wr_fetch_current_for_update($pdo, $memberId, (int)$period['period_id']);
        if ($expectedReadingId !== null) {
            if (!$existing || (int)$existing['reading_id'] !== $expectedReadingId) {
                throw new RuntimeException("Reading ownership check failed for member #{$memberId}.");
            }
        }
        if ($existing) {
            wr_assert_draft_mutable($existing);
        }

        $previousInfo = wr_derive_previous_reading($pdo, $memberId, $period);
        $derived = (int)$previousInfo['reading'];
        $previous = $derived;
        // the previous reading typed by the user (version 78): the member row is locked above, so two saves of the
        // account count its typed readings one after the other
        $typedReady = wr_typed_previous_ready($pdo);
        $existingTyped = $existing && $typedReady && (int)($existing['prev_reading_typed'] ?? 0) === 1;
        $typed = false;
        if ($previousInput !== null && trim((string)$previousInput) !== '') {
            $wanted = wr_parse_whole_reading($previousInput, 'Previous reading');
            if ($wanted !== $derived) {
                if (!$typedReady) {
                    throw new InvalidArgumentException('Typing the previous reading needs the database update 2027_06_27_typed_previous_reading.sql first.');
                }
                if (!$existingTyped && wr_typed_previous_used($pdo, $memberId, $existing ? (int)$existing['reading_id'] : null) >= WR_TYPED_PREVIOUS_MAX) {
                    throw new InvalidArgumentException(
                        "The previous reading of this account was already typed " . (WR_TYPED_PREVIOUS_MAX === 2 ? 'twice' : WR_TYPED_PREVIOUS_MAX . ' times')
                        . ", the most allowed: it is locked to the last reading ({$derived}). Only the present reading can be typed."
                    );
                }
                $previous = $wanted;
                $typed = true;
            }
        } elseif ($existingTyped) {
            // saved again without the box (the batch of an older page, say): the typed previous reading stays
            $previous = (int)$existing['prev_reading'];
            $typed = true;
        }
        $present = wr_parse_whole_reading($presentInput);
        if ($present < $previous) {
            throw new InvalidArgumentException($typed
                ? "Present reading {$present} cannot be lower than the previous reading typed, {$previous}."
                : "Present reading {$present} cannot be lower than the server-derived previous reading {$previous}.");
        }
        $consumption = $present - $previous;
        $changed = !$existing
            || (int)$existing['prev_reading'] !== $previous
            || (int)$existing['pres_reading'] !== $present
            || (int)$existing['consumption'] !== $consumption
            || $existingTyped !== $typed;

        $globalRef = $existing ? (int)($existing['global_ref_number'] ?? 0) : 0;
        if ($globalRef <= 0) {
            $globalRef = generateGlobalRef($pdo);
        }

        if ($existing) {
            if ($typedReady) {
                $pdo->prepare('UPDATE bill_readings SET prev_reading_typed = ? WHERE reading_id = ? AND is_billed = 0 AND is_paid = 0')
                    ->execute([$typed ? 1 : 0, (int)$existing['reading_id']]);
            }
            $stmt = $pdo->prepare("
                UPDATE bill_readings
                SET prev_reading = ?,
                    pres_reading = ?,
                    consumption = ?,
                    global_ref_number = ?,
                    is_edited_override = ?,
                    entry_mode = ?,
                    encoded_by = ?,
                    updated_at = NOW()
                WHERE reading_id = ?
                  AND period_id = ?
                  AND member_id = ?
                  AND is_billed = 0
                  AND is_paid = 0
                  AND COALESCE(bill_lifecycle_status, 'active') = 'active'
            ");
            $stmt->execute([
                $previous,
                $present,
                $consumption,
                $globalRef,
                $changed ? 1 : (int)($existing['is_edited_override'] ?? 0),
                $entryMode,
                $encodedBy,
                (int)$existing['reading_id'],
                (int)$period['period_id'],
                $memberId,
            ]);
            if ($stmt->rowCount() !== 1 && $changed) {
                throw new RuntimeException('The reading changed state before it could be updated.');
            }
            $readingId = (int)$existing['reading_id'];
        } else {
            $stmt = $pdo->prepare("
                INSERT INTO bill_readings
                    (global_ref_number, period_id, member_id, prev_reading, pres_reading, consumption,
                     is_billed, is_paid, amount_due, is_edited_override, entry_mode, encoded_by, created_at, updated_at)
                VALUES
                    (?, ?, ?, ?, ?, ?, 0, 0, 0.00, 0, ?, ?, NOW(), NOW())
            ");
            $stmt->execute([
                $globalRef,
                (int)$period['period_id'],
                $memberId,
                $previous,
                $present,
                $consumption,
                $entryMode,
                $encodedBy,
            ]);
            $readingId = (int)$pdo->lastInsertId();
            if ($typedReady && $typed) {
                $pdo->prepare('UPDATE bill_readings SET prev_reading_typed = 1 WHERE reading_id = ?')->execute([$readingId]);
            }
        }

        $details = null;
        if (!$changed && $existing) {
            $details = wr_existing_snapshot_details($existing);
        }
        if (!$details) {
            $details = compute_water_billing_details($pdo, $memberId, $consumption, true);
            $snapshot = water_snapshot_build($details);
            water_snapshot_persist($pdo, $readingId, $snapshot);
        } else {
            $snapshot = water_snapshot_from_reading($existing);
        }

        $action = $existing ? 'UPDATE_METER_READING' : 'CREATE_METER_READING';
        logAudit($pdo, $userId, $action, 'bill_readings', (string)$readingId, water_snapshot_json([
            'global_ref_number' => $globalRef,
            'period_id' => (int)$period['period_id'],
            'member_id' => $memberId,
            'previous_reading_server_derived' => $derived,
            'previous_source' => $previousInfo['source'],
            'previous_reading' => $previous,
            'previous_reading_typed' => $typed,
            'present_reading' => $present,
            'consumption' => $consumption,
            'base_charge' => (float)($details['base_charge'] ?? 0),
            'discount_amount' => (float)($details['discount_amount'] ?? 0),
            'amount_due' => (float)($details['amount_due'] ?? 0),
            'snapshot_hash' => (string)($snapshot['snapshot_hash'] ?? ''),
            'entry_mode' => $entryMode,
            'encoded_by' => $encodedBy,
        ]));

        return [
            'reading_id' => $readingId,
            'global_ref_number' => $globalRef,
            'member_id' => $memberId,
            'prev_reading' => $previous,
            'prev_reading_typed' => $typed,
            'prev_reading_derived' => $derived,
            'pres_reading' => $present,
            'consumption' => $consumption,
            'base_charge' => (float)($details['base_charge'] ?? 0),
            'discount_amount' => (float)($details['discount_amount'] ?? 0),
            'amount_due' => (float)($details['amount_due'] ?? 0),
            'snapshot_hash' => (string)($snapshot['snapshot_hash'] ?? ''),
            'created' => !$existing,
            'changed' => $changed,
        ];
    }
}
