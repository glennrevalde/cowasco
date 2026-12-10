<?php
/**
 * Collections (Cashier): billing the member under collection (version 66, workbook v28).
 *
 * Installment Billing, One-Time Billing and Fixed Share Capital Billing open over the collection form with the member
 * under collection filled in, to bill at once what was not billed yet. Each window saves through its own billing
 * page's endpoint (addInstallmentBill.php, addOneTimeBill.php, saveShareCapitalBilling.php), so the rules, the journal
 * entries and the rights are those of the billing page; the collection form then lists the new bill, ticked.
 * Version 78 (workbook v35): Reading Entry, the member's reading not recorded yet typed for an open billing period that
 * has ended and posted at once as the member's water bill (collectionReadingBill.php: the reading saved as Reading Entry
 * saves it, the previous reading typed at most twice an account, then posted as Generate SOA / Post Billing posts it).
 */
require_once __DIR__ . '/../database/config.php';
require_once __DIR__ . '/../process/accessControlHelpers.php';
require_once __DIR__ . '/waterBillCodeExclusionHelpers.php';

if (!function_exists('collection_billing_kinds')) {
    /** kind => [title, the billing page, what one is called] */
    function collection_billing_kinds(): array
    {
        return [
            'installment' => ['Installment Billing', 'installment_bill', 'installment contracts'],
            'onetime' => ['One-Time Billing', 'one_time_billing', 'one-time bills'],
            'sharecap' => ['Fixed Share Capital Billing', 'share_capital_billing', 'fixed share capital billings'],
            'reading' => ['Reading Entry', 'reading_entry', 'water bills from a meter reading'],
        ];
    }
}

if (!function_exists('collection_billing_rights')) {
    /**
     * The billings this user may make from the cashier: the billing page opens for the user and its Create right is
     * given (Page Access Configuration). Fixed Share Capital Billing needs its database update too.
     */
    function collection_billing_rights(PDO $pdo): array
    {
        $out = [];
        foreach (collection_billing_kinds() as $kind => [, $page]) {
            $ok = userCanAccessPage($pdo, $page);
            if ($ok) {
                $key = access_resolve_key($page);
                $ok = $key === '' || ($key !== null && Access::can($key, 'create'));
            }
            if ($kind === 'sharecap') {
                $ok = $ok && ShareCapitalBilling::ready();
            }
            if ($kind === 'reading') {
                // the reading is posted as a water bill at once: Generate SOA / Post Billing with its Create or Edit
                // right too (the right postBilling.php takes)
                $ok = $ok && userCanAccessPage($pdo, 'generate_soa');
                if ($ok) {
                    $key = access_resolve_key('generate_soa');
                    $ok = $key === '' || ($key !== null && (Access::can($key, 'create') || Access::can($key, 'edit')));
                }
            }
            $out[$kind] = $ok;
        }
        return $out;
    }
}

if (!function_exists('collection_billing_member')) {
    /** The water-service account under collection (active only): pkey, account_number, full_name */
    function collection_billing_member(PDO $pdo, int $waterAccountId): ?array
    {
        if ($waterAccountId <= 0) {
            return null;
        }
        $st = $pdo->prepare("SELECT pkey, account_number, CONCAT_WS(', ', NULLIF(lastname, ''), NULLIF(firstname, '')) AS full_name
                               FROM water_accounts WHERE pkey = ? AND status = 'A' LIMIT 1");
        $st->execute([$waterAccountId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            return null;
        }
        return ['pkey' => (int)$row['pkey'], 'account_number' => (string)($row['account_number'] ?? ''), 'full_name' => (string)$row['full_name']];
    }
}

if (!function_exists('collection_billing_codes')) {
    /**
     * The bill codes Installment Billing and One-Time Billing bill by, as their pages list them (the bill code of the
     * water bill is left out): the sales price, and for a material its item and the quantity in stock
     */
    function collection_billing_codes(PDO $pdo): array
    {
        $exclude = water_billing_excluded_bill_code_where($pdo, 'bc');
        $rows = $pdo->query("SELECT bc.code_id, bc.code, bc.description, bc.type, bc.sales_price, bc.item_id,
                                    COALESCE((SELECT SUM(s.qty_on_hand) FROM item_site_stock s WHERE s.item_id = it.id), 0) AS current_qty
                               FROM bill_codes bc
                               LEFT JOIN items it ON it.id = bc.item_id
                              WHERE 1 = 1 {$exclude}
                              ORDER BY bc.code ASC")->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $r) {
            $inventory = ($r['type'] ?? '') === 'Inventory';
            $out[] = [
                'id' => (int)$r['code_id'],
                'code' => (string)$r['code'],
                'description' => (string)($r['description'] ?? ''),
                'inventory' => $inventory,
                // a material is billed only when its bill code names an item of the Item List
                'linked' => !$inventory || !empty($r['item_id']),
                'price' => number_format((float)($r['sales_price'] ?? 0), 2, '.', ''),
                'stock' => $inventory ? round((float)$r['current_qty'], 2) : null,
            ];
        }
        return $out;
    }
}

if (!function_exists('collection_billing_discounts')) {
    /** The discount privileges of the account (Discounted Accounts): applied when the bill is saved, as on the pages */
    function collection_billing_discounts(PDO $pdo, int $waterAccountId): array
    {
        try {
            $st = $pdo->prepare('SELECT DISTINCT d.discount_type FROM discounted_members dm JOIN discounts d ON d.discount_id = dm.discount_id
                                  WHERE dm.member_id = ? AND COALESCE(d.is_active, 1) = 1 ORDER BY d.discount_type');
            $st->execute([$waterAccountId]);
            return array_values(array_filter(array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN))));
        } catch (Throwable $e) {
            return [];
        }
    }
}

if (!function_exists('collection_billing_share_capital')) {
    /**
     * Fixed Share Capital Billing for a water-service account: the cooperative members of its party (the same person),
     * each with its open share capital accounts and the fixed billing an account is already on (one per account)
     */
    function collection_billing_share_capital(int $waterAccountId): array
    {
        $members = [];
        $rows = DB::all("SELECT DISTINCT m.id, m.member_no, m.full_name, m.status
                           FROM members m JOIN water_accounts w ON w.party_id = m.party_id
                          WHERE w.pkey = :w AND m.party_id IS NOT NULL
                          ORDER BY m.full_name, m.id", ['w' => $waterAccountId]);
        foreach ($rows as $m) {
            $accounts = [];
            foreach (ShareCapitalBilling::openAccounts((int)$m['id']) as $a) {
                $plan = DB::row("SELECT plan_id, amount, frequency, status, next_bill_date, last_bill_date, term_days FROM share_capital_plans
                                  WHERE sav_account_id = :a AND status <> 'deleted' ORDER BY plan_id DESC LIMIT 1", ['a' => $a['id']]);
                $accounts[] = [
                    'id' => (int)$a['id'], 'no' => (string)$a['account_no'], 'product' => (string)$a['product_name'],
                    'balance' => number_format((float)$a['balance'], 2),
                    'plan' => $plan ? [
                        'id' => (int)$plan['plan_id'],
                        'amount' => number_format((float)$plan['amount'], 2),
                        'frequency' => ShareCapitalBilling::FREQUENCIES[$plan['frequency']][0] ?? (string)$plan['frequency'],
                        'status' => ShareCapitalBilling::STATUSES[$plan['status']] ?? (string)$plan['status'],
                        'next' => (string)($plan['next_bill_date'] ?? ''),
                    ] : null,
                ];
            }
            $members[] = ['id' => (int)$m['id'], 'no' => (string)$m['member_no'], 'name' => (string)$m['full_name'],
                'status' => (string)$m['status'], 'accounts' => $accounts];
        }
        return [
            'members' => $members,
            'frequencies' => array_map(fn($f) => ['label' => $f[0], 'months' => $f[1]], ShareCapitalBilling::FREQUENCIES),
            'max_amount' => ShareCapitalBilling::MAX_AMOUNT,
        ];
    }
}
