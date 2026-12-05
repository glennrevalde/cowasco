<?php
/**
 * Collections (Cashier), version 66: what a billing window needs for the member under collection. Read only; the
 * window saves through the billing page's own endpoint.
 *   ?type=installment|onetime  the bill codes (sales price, a material's stock) and the account's discount privileges
 *   ?type=sharecap             the cooperative members of the account (the same person) with their open share capital
 *                              accounts, the fixed billing an account is already on, and the form token of the save
 */
require_once __DIR__ . '/../database/config.php';
require_once __DIR__ . '/accessControlHelpers.php';
require_once __DIR__ . '/../common/collectionBillingHelpers.php';
require_once __DIR__ . '/../common/operationTokenHelpers.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$reply = static function (array $data, int $status = 200): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE);
    exit;
};

try {
    $pdo = getDB();
    requireProcessAccess($pdo, 'water_bills_collection');
    $type = (string)($_GET['type'] ?? '');
    $kinds = collection_billing_kinds();
    if (!isset($kinds[$type])) {
        $reply(['success' => false, 'error' => 'Choose Installment Billing, One-Time Billing or Fixed Share Capital Billing.'], 400);
    }
    [$title, , $noun] = $kinds[$type];
    if (empty(collection_billing_rights($pdo)[$type])) {
        $reply(['success' => false, 'error' => $type === 'sharecap' && !ShareCapitalBilling::ready()
            ? 'Fixed Share Capital Billing needs its database update first.'
            : 'Your role may not add ' . $noun . ' (' . $title . ': the Create right, Page Access Configuration).'], 403);
    }
    $member = collection_billing_member($pdo, (int)($_GET['member_id'] ?? 0));
    if (!$member) {
        $reply(['success' => false, 'error' => 'Choose an active water-service account first.'], 404);
    }
    $data = ['success' => true, 'type' => $type, 'title' => $title, 'member' => $member, 'today' => date('Y-m-d')];
    if ($type === 'sharecap') {
        // the bills of posting days already come are posted first, as the cashier and the billing page do
        try {
            ShareCapitalBilling::postDueForWaterAccount((int)$member['pkey']);
        } catch (Throwable $e) {
            error_log('[getCollectionBillingOptions] share capital posting: ' . $e->getMessage());
        }
        $data += collection_billing_share_capital((int)$member['pkey']);
        $data['operation_token'] = operationToken('share_capital_billing');
    } else {
        $data['bill_codes'] = collection_billing_codes($pdo);
        $data['discounts'] = collection_billing_discounts($pdo, (int)$member['pkey']);
    }
    $reply($data);
} catch (Throwable $e) {
    error_log('[getCollectionBillingOptions] ' . $e->getMessage());
    $reply(['success' => false, 'error' => 'The billing could not be opened. Try again.'], 500);
}
