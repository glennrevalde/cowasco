<?php
declare(strict_types=1);

/**
 * Deleting a loan product made by mistake (Loans > Setup > Loan Products).
 *
 * A product with a loan released with it (a loan of the Loan Accounts Center, whatever its state now: open, paid,
 * written off, voided; a loan imported from the former system too) cannot be deleted: the loan keeps its product.
 * Make it inactive instead (untick Active), so no new loan is applied for with it.
 * A product with loan applications not released is not deleted either: the applications name it. They are deleted
 * first on the Loan Application Center (each with its reason), or kept and the product made inactive.
 * A product deleted takes its charges, its rates by term and amount and its lines of the Loan Approval Matrix with
 * it; the product as it was stays in the audit trail with the reason.
 */
final class LoanProducts
{
    /** What uses each product: [product id => ['loans' => n, 'applications' => n]] */
    public static function usage(array $ids = []): array
    {
        $where = '';
        $p = [];
        if ($ids) {
            [$in, $p] = DB::in('p', array_map('intval', $ids));
            $where = " WHERE product_id IN $in";
        }
        $out = [];
        foreach (DB::all("SELECT product_id, COUNT(*) AS n FROM loan_accounts$where GROUP BY product_id", $p) as $r) {
            $out[(int)$r['product_id']]['loans'] = (int)$r['n'];
        }
        foreach (DB::all("SELECT product_id, COUNT(*) AS n FROM loan_applications$where GROUP BY product_id", $p) as $r) {
            $out[(int)$r['product_id']]['applications'] = (int)$r['n'];
        }
        foreach ($out as &$u) {
            $u += ['loans' => 0, 'applications' => 0];
        }
        unset($u);
        return $out;
    }

    /** Why the product cannot be deleted; null when it can */
    public static function deleteBlocker(array $product): ?string
    {
        $id = (int)$product['id'];
        $loans = (int)DB::value('SELECT COUNT(*) FROM loan_accounts WHERE product_id = :p', ['p' => $id]);
        if ($loans) {
            $nos = DB::column('SELECT loan_no FROM loan_accounts WHERE product_id = :p ORDER BY id LIMIT 3', ['p' => $id]);
            return $product['code'] . ' ' . $product['name'] . ' has ' . ($loans === 1 ? 'a loan' : $loans . ' loans') . ' released with it (' . implode(', ', $nos) . ($loans > 3 ? ' ...' : '')
                . '): a loan product with loan releases cannot be deleted. Untick Active on its page so no new loan is made with it.';
        }
        $apps = (int)DB::value('SELECT COUNT(*) FROM loan_applications WHERE product_id = :p', ['p' => $id]);
        if ($apps) {
            $nos = DB::column('SELECT application_no FROM loan_applications WHERE product_id = :p ORDER BY id LIMIT 3', ['p' => $id]);
            return $product['code'] . ' ' . $product['name'] . ' has ' . ($apps === 1 ? 'a loan application' : $apps . ' loan applications') . ' (' . implode(', ', $nos) . ($apps > 3 ? ' ...' : '')
                . '), none released. Delete ' . ($apps === 1 ? 'it' : 'them') . ' first on the Loan Application Center, or untick Active on the product\'s page.';
        }
        return null;
    }

    /**
     * Deletes the products (all of them or none), with their charges, rates and lines of the Loan Approval Matrix.
     * Returns the products deleted ("code name").
     */
    public static function delete(array $ids, string $reason, string $pageKey): array
    {
        $reason = trim($reason);
        if ($reason === '') {
            fail('Enter the reason for deleting.');
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (!$ids) {
            fail('Choose the loan products to delete.');
        }
        $done = DB::tx(function () use ($ids, $reason, $pageKey) {
            $done = [];
            foreach ($ids as $id) {
                $p = DB::row('SELECT * FROM loan_products WHERE id = :id FOR UPDATE', ['id' => $id]);
                if (!$p) {
                    fail('A loan product chosen is no longer on file. Open Loan Products again.');
                }
                $why = self::deleteBlocker($p);
                if ($why !== null) {
                    fail($why);
                }
                $charges = DB::column('SELECT c.code FROM loan_product_charges pc JOIN loan_charges c ON c.id = pc.charge_id WHERE pc.product_id = :p ORDER BY pc.sort_order', ['p' => $id]);
                $rates = DB::all('SELECT term_from, term_to, amount_from, amount_to, effective_date, rate FROM loan_product_rates WHERE product_id = :p ORDER BY effective_date, term_from, amount_from', ['p' => $id]);
                $matrix = (int)DB::value('SELECT COUNT(*) FROM loan_approval_matrix WHERE product_id = :p', ['p' => $id]);
                DB::run('DELETE FROM loan_product_charges WHERE product_id = :p', ['p' => $id]);
                DB::run('DELETE FROM loan_product_rates WHERE product_id = :p', ['p' => $id]);
                DB::run('DELETE FROM loan_approval_matrix WHERE product_id = :p', ['p' => $id]);
                DB::run('DELETE FROM loan_products WHERE id = :id', ['id' => $id]);
                Audit::log('delete', 'loan', 'loan_product', $id, $p['code'] . ' ' . $p['name'], ['page_key' => $pageKey, 'reason' => $reason,
                    'snapshot' => $p + ['charges' => implode(', ', $charges), 'rates' => json_encode($rates), 'approval_matrix_lines' => $matrix]]);
                $done[] = $p['code'] . ' ' . $p['name'];
            }
            return $done;
        });
        Loans::resetProducts();
        return $done;
    }
}
