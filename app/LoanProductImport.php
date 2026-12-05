<?php
declare(strict_types=1);

/**
 * The import of loan products (Loans > Setup > Loan Products > Import loan products): a CSV file, an Excel workbook
 * (.xlsx) or an Excel 97-2003 workbook (.xls), one row per product with every detail of the product's page. The rows
 * are shown for review first (app/CsvReview.php): each product's details open as a form under the row, any cell can
 * be corrected and any row removed; nothing is saved until Upload, which saves every product or none.
 *
 * The import makes new products only: a code already on Loan Products, or twice in the file, is refused. A product
 * imported wrong is deleted on Loan Products (while no loan was released with it) and imported again.
 *
 * The checks are those of the product's page (modules/coop/loan_products.php): the code and name, the term and amount
 * ranges, a zero default rate only when meant, the accounts of the right kind, a loan passbook. The rates by term
 * and amount (with their effective dates) are not in the file: they are added on the product's page.
 */
final class LoanProductImport
{
    public const YES_NO = ['yes' => 'Yes', 'no' => 'No'];
    public const TERM_UNITS = ['months' => 'Months', 'days' => 'Days'];
    public const DIMINISHING_BY = ['same' => 'Same as the mode of payment', 'daily' => 'Actual days between amortizations'];
    public const CALENDAR_DAYS = ['365' => '365', '360' => '360'];
    public const POSTING = ['monthly' => 'Yes, monthly', 'none' => 'No (income when collected)'];
    public const REQ_MODES = ['min' => 'At least the amount', 'pct' => 'At least % of the loan'];

    /** The account types of each account column (as on the product's page) */
    private const ASSET_TYPES = ['Other Current Asset', 'Other Asset', 'Accounts Receivable'];
    private const INCOME_TYPES = ['Income', 'Other Income'];

    /** The lists read once a request */
    private static ?array $lists = null;

    public static function reset(): void
    {
        self::$lists = null;
    }

    /** The columns (see CsvReview): those of the grid, then the details in the order of the product's page; 'section' heads the row's form */
    public static function cols(): array
    {
        $l = self::lists();
        $acct = fn(array $list) => array_combine(array_column($list, 'code'), array_map(fn($a) => $a['code'] . ' - ' . $a['name'], $list)) ?: [];
        $cols = [
            'code' => ['label' => 'Code', 'req' => true, 'size' => 'xs', 'hint' => 'Up to 10 characters, written in capitals; a code not yet on Loan Products.'],
            'name' => ['label' => 'Name', 'req' => true, 'size' => 'lg', 'hint' => 'Up to 80 characters.'],
            'loan_type' => ['label' => 'Loan type / group', 'more' => true, 'section' => 'Product', 'hint' => 'Provident, Productive ... (up to 40 characters).'],
            'description' => ['label' => 'Description', 'more' => true, 'section' => 'Product', 'hint' => 'Up to 255 characters.'],
            'receivable_account' => ['label' => 'Loans receivable account', 'type' => 'select', 'options' => $acct($l['assets']), 'more' => true, 'section' => 'Product',
                'hint' => 'The account code (or its name) of an asset account: Accounts Receivable, Other Current Asset or Other Asset. Blank: the module default.'],
            'interest_account' => ['label' => 'Interest income account', 'type' => 'select', 'options' => $acct($l['income']), 'more' => true, 'section' => 'Product',
                'hint' => 'The account code (or its name) of an Income or Other Income account. Blank: the module default.'],
            'penalty_account' => ['label' => 'Penalty income account', 'type' => 'select', 'options' => $acct($l['income']), 'more' => true, 'section' => 'Product',
                'hint' => 'The account code (or its name) of an Income or Other Income account. Blank: the module default.'],
            'loan_passbook' => ['label' => 'Loan passbook', 'type' => 'select', 'options' => array_combine($l['passbooks'], $l['passbooks']) ?: [], 'more' => true, 'section' => 'Product',
                'hint' => 'The name of a loan passbook (Members & Others > Passbook Types). Blank: none.'],
            'sort_order' => ['label' => 'Order', 'type' => 'num', 'more' => true, 'section' => 'Product', 'hint' => 'The order on the lists (a whole number). Blank: 0.'],
            'is_active' => ['label' => 'Active', 'type' => 'select', 'options' => self::YES_NO, 'more' => true, 'section' => 'Product', 'hint' => 'Yes or No. Blank: Yes.'],
            'amount_min' => ['label' => 'Smallest loan', 'type' => 'money', 'size' => 'sm', 'hint' => 'Blank: 0.'],
            'amount_max' => ['label' => 'Largest loan', 'type' => 'money', 'size' => 'sm', 'hint' => '0 or blank: no limit.'],
            'max_loans' => ['label' => 'Open loans per member', 'type' => 'num', 'more' => true, 'section' => 'Amount, term and payment', 'hint' => 'At least 1. Blank: 1.'],
            'term_unit' => ['label' => 'Term in', 'type' => 'select', 'options' => self::TERM_UNITS, 'size' => 'sm', 'hint' => 'Months or Days. Blank: Months.'],
            'term_min' => ['label' => 'Shortest term', 'type' => 'num', 'size' => 'xs', 'hint' => 'In the unit of Term in. Blank: 1.'],
            'term_max' => ['label' => 'Longest term', 'req' => true, 'type' => 'num', 'size' => 'xs', 'hint' => 'In the unit of Term in; more than 0.'],
            'mode_of_payment' => ['label' => 'Mode of payment', 'req' => true, 'type' => 'select', 'options' => Coop::modeOptions(), 'size' => 'sm',
                'hint' => 'Daily, Weekly, Semi-monthly, Monthly, Quarterly, Semi-annual, Annual or Lump sum at maturity.'],
            'charge_method' => ['label' => 'Charges are', 'type' => 'select', 'options' => Loans::CHARGE_METHODS, 'more' => true, 'section' => 'Amount, term and payment',
                'hint' => 'Deducted from loan approved, Collected separately or Added to the loan (capitalized). Blank: deducted.'],
            'interest_method' => ['label' => 'Interest method', 'req' => true, 'type' => 'select', 'options' => Loans::INTEREST_METHODS, 'size' => 'lg', 'hint' => 'Diminishing balance or Straight (add-on).'],
            'amort_type' => ['label' => 'Amortization', 'type' => 'select', 'options' => Loans::AMORT_TYPES, 'size' => 'lg',
                'hint' => 'Of a diminishing balance loan: Equal loan (equal amortization) or Fixed principal (equal principal). Blank: Equal loan.'],
            'rate_default' => ['label' => 'Default rate (% a year)', 'req' => true, 'type' => 'num', 'size' => 'sm', 'hint' => 'The interest rate a year: 12, 12% or 1% a month. 0 for a zero-interest product (see zero_interest).'],
            'rate_opt1' => ['label' => 'Rate option 1', 'type' => 'num', 'more' => true, 'section' => 'Interest and penalty', 'hint' => 'Another rate a year the loan may take. Blank: none.'],
            'rate_opt2' => ['label' => 'Rate option 2', 'type' => 'num', 'more' => true, 'section' => 'Interest and penalty', 'hint' => 'Blank: none.'],
            'rate_opt3' => ['label' => 'Rate option 3', 'type' => 'num', 'more' => true, 'section' => 'Interest and penalty', 'hint' => 'Blank: none.'],
            'diminishing_by' => ['label' => 'Interest period', 'type' => 'select', 'options' => self::DIMINISHING_BY, 'more' => true, 'section' => 'Interest and penalty',
                'hint' => 'Same as the mode of payment, or Actual days between amortizations. Blank: same.'],
            'calendar_days' => ['label' => 'Days in a year', 'type' => 'select', 'options' => self::CALENDAR_DAYS, 'more' => true, 'section' => 'Interest and penalty', 'hint' => '365 or 360. Blank: 365.'],
            'interest_posting' => ['label' => 'Accrue interest monthly', 'type' => 'select', 'options' => self::POSTING, 'more' => true, 'section' => 'Interest and penalty',
                'hint' => 'Yes, or No (the interest is income when collected). Blank: Yes.'],
            'penalty_rate' => ['label' => 'Penalty (% a year)', 'type' => 'num', 'more' => true, 'section' => 'Interest and penalty', 'hint' => 'Blank: 0.'],
            'penalty_grace_days' => ['label' => 'Grace days', 'type' => 'num', 'more' => true, 'section' => 'Interest and penalty', 'hint' => 'Days after the due date before the penalty runs. Blank: 0.'],
            'penalty_base' => ['label' => 'Penalty on', 'type' => 'select', 'options' => Loans::PENALTY_BASES, 'more' => true, 'section' => 'Interest and penalty',
                'hint' => 'Loan arrears, Principal in arrears or Outstanding balance. Blank: loan arrears.'],
        ];
        if (Loans::addlInterestReady()) {
            $cols['addl_interest'] = ['label' => 'Additional interest when past due', 'type' => 'select', 'options' => ['auto' => 'By the interest method', 'arrears' => 'On each missed amortization', 'maturity' => 'After the maturity date', 'none' => 'None'],
                'more' => true, 'section' => 'Interest and penalty', 'hint' => 'By the interest method (auto), On each missed amortization (arrears), After the maturity date (maturity) or None. Blank: by the interest method.'];
        }
        $cols += [
            'zero_interest' => ['label' => 'Zero-interest product', 'type' => 'select', 'options' => self::YES_NO, 'more' => true, 'section' => 'Interest and penalty',
                'hint' => 'Yes when a default rate of 0 is meant (a diminishing balance product). Blank: No.'],
            'req_member_months' => ['label' => 'Member for at least (months)', 'type' => 'num', 'more' => true, 'section' => 'Who may borrow', 'hint' => 'Blank: 0.'],
            'req_comakers' => ['label' => 'Co-makers required', 'type' => 'num', 'more' => true, 'section' => 'Who may borrow', 'hint' => 'Blank: 0.'],
            'req_ndi' => ['label' => 'Net disposable income at least', 'type' => 'money', 'more' => true, 'section' => 'Who may borrow', 'hint' => 'Blank: 0.'],
            'req_capital_mode' => ['label' => 'Paid-up capital rule', 'type' => 'select', 'options' => self::REQ_MODES, 'more' => true, 'section' => 'Who may borrow', 'hint' => 'At least the amount, or At least % of the loan. Blank: the amount.'],
            'req_capital_value' => ['label' => 'Paid-up capital amount or %', 'type' => 'num', 'more' => true, 'section' => 'Who may borrow', 'hint' => 'Blank: 0.'],
            'req_savings_mode' => ['label' => 'Savings rule', 'type' => 'select', 'options' => self::REQ_MODES, 'more' => true, 'section' => 'Who may borrow', 'hint' => 'At least the amount, or At least % of the loan. Blank: the amount.'],
            'req_savings_value' => ['label' => 'Savings amount or %', 'type' => 'num', 'more' => true, 'section' => 'Who may borrow', 'hint' => 'Blank: 0.'],
            'req_age_min' => ['label' => 'Age from', 'type' => 'num', 'more' => true, 'section' => 'Who may borrow', 'hint' => 'Blank: 0.'],
            'req_age_max' => ['label' => 'Age to', 'type' => 'num', 'more' => true, 'section' => 'Who may borrow', 'hint' => '0 or blank: no limit.'],
            'segment' => ['label' => 'Only members of the segmentation', 'type' => 'select', 'options' => array_combine($l['segments'], $l['segments']) ?: [], 'more' => true, 'section' => 'Who may borrow',
                'hint' => 'The name of a member segmentation (Member Segmentation). Blank: any member.'],
            'needs_ci' => ['label' => 'Credit investigation before approval', 'type' => 'select', 'options' => self::YES_NO, 'more' => true, 'section' => 'Who may borrow', 'hint' => 'Yes or No. Blank: No.'],
            'needs_collateral' => ['label' => 'Collateral required', 'type' => 'select', 'options' => self::YES_NO, 'more' => true, 'section' => 'Who may borrow', 'hint' => 'Yes or No. Blank: No.'],
            'requirements' => ['label' => 'Documents to complete before release', 'size' => 'lg', 'more' => true, 'section' => 'Who may borrow',
                'hint' => 'The documents, separated by semicolons: Valid ID; Payslip; Barangay clearance.'],
            'charges' => ['label' => 'Charges on release', 'size' => 'lg', 'more' => true, 'section' => 'Charges on release',
                'hint' => 'The codes (or names) of the loan charges (Loans > Loan Charges), separated by commas: SF, INS, CBU.'],
        ];
        // the grid's columns first (what tells one product from another), then the details in the order of the page
        $first = ['code', 'name', 'interest_method', 'amort_type', 'rate_default', 'mode_of_payment', 'term_unit', 'term_min', 'term_max', 'amount_min', 'amount_max'];
        $ordered = [];
        foreach ($first as $k) {
            $ordered[$k] = $cols[$k];
        }
        return $ordered + $cols;
    }

    /** Header names people use for the columns, and the headings of the product's page */
    public static function aliases(): array
    {
        $out = [
            'product_code' => 'code', 'loan_code' => 'code', 'code_of_product' => 'code', 'loan_product_code' => 'code',
            'product_name' => 'name', 'loan_product' => 'name', 'loan_product_name' => 'name', 'product' => 'name', 'loan_name' => 'name',
            'type' => 'loan_type', 'group' => 'loan_type', 'loan_group' => 'loan_type', 'loan_type_group' => 'loan_type',
            'receivable' => 'receivable_account', 'loans_receivable' => 'receivable_account', 'receivable_account_code' => 'receivable_account', 'ar_account' => 'receivable_account',
            'interest_income' => 'interest_account', 'interest_income_account_code' => 'interest_account', 'penalty_income' => 'penalty_account', 'penalty_income_account_code' => 'penalty_account',
            'passbook' => 'loan_passbook', 'passbook_type' => 'loan_passbook', 'order' => 'sort_order', 'active' => 'is_active', 'status' => 'is_active',
            'min_amount' => 'amount_min', 'minimum_amount' => 'amount_min', 'minimum_loan' => 'amount_min', 'max_amount' => 'amount_max', 'maximum_amount' => 'amount_max',
            'maximum_loan' => 'amount_max', 'loanable_amount' => 'amount_max', 'largest_loan_0_no_limit' => 'amount_max',
            'open_loans' => 'max_loans', 'max_open_loans' => 'max_loans', 'term_unit_months_days' => 'term_unit', 'unit' => 'term_unit',
            'min_term' => 'term_min', 'minimum_term' => 'term_min', 'max_term' => 'term_max', 'maximum_term' => 'term_max', 'term' => 'term_max',
            'mode' => 'mode_of_payment', 'payment_mode' => 'mode_of_payment', 'payment' => 'mode_of_payment', 'frequency' => 'mode_of_payment', 'payment_frequency' => 'mode_of_payment',
            'charges_method' => 'charge_method', 'method' => 'interest_method', 'interest' => 'interest_method', 'amortization_type' => 'amort_type', 'amortization' => 'amort_type',
            'rate' => 'rate_default', 'interest_rate' => 'rate_default', 'annual_rate' => 'rate_default', 'default_rate' => 'rate_default', 'rate_a_year' => 'rate_default',
            'option_1' => 'rate_opt1', 'option_2' => 'rate_opt2', 'option_3' => 'rate_opt3', 'rate_1' => 'rate_opt1', 'rate_2' => 'rate_opt2', 'rate_3' => 'rate_opt3',
            'calendar' => 'calendar_days', 'year_days' => 'calendar_days', 'accrue_interest' => 'interest_posting', 'interest_accrual' => 'interest_posting',
            'penalty' => 'penalty_rate', 'penalty_rate_a_year' => 'penalty_rate', 'grace_days' => 'penalty_grace_days', 'grace_period' => 'penalty_grace_days', 'penalty_basis' => 'penalty_base',
            'additional_interest' => 'addl_interest', 'zero_rate_ok' => 'zero_interest', 'zero_interest_product_allowed_with_a_zero_default_rate' => 'zero_interest',
            'member_months' => 'req_member_months', 'membership_months' => 'req_member_months', 'comakers' => 'req_comakers', 'co_makers' => 'req_comakers', 'co_makers_required' => 'req_comakers',
            'ndi' => 'req_ndi', 'net_disposable_income' => 'req_ndi', 'capital_rule' => 'req_capital_mode', 'capital_value' => 'req_capital_value', 'savings_rule' => 'req_savings_mode',
            'savings_value' => 'req_savings_value', 'min_age' => 'req_age_min', 'age_min' => 'req_age_min', 'max_age' => 'req_age_max', 'age_max' => 'req_age_max', 'age_to_0_none' => 'req_age_max',
            'segmentation' => 'segment', 'member_segment' => 'segment', 'segment_name' => 'segment', 'credit_investigation' => 'needs_ci', 'ci' => 'needs_ci', 'ci_required' => 'needs_ci',
            'collateral' => 'needs_collateral', 'documents' => 'requirements', 'documentary_requirements' => 'requirements', 'requirement' => 'requirements',
            'documents_to_complete_before_release_one_per_line' => 'requirements', 'loan_charges' => 'charges', 'charge_codes' => 'charges', 'charges_on_release' => 'charges',
        ];
        // the headings of the grid and of the product's page ("Default rate (% a year)", "Largest loan (0 = no limit)")
        foreach (self::cols() as $k => $c) {
            $h = CsvReview::headerKey((string)$c['label']);
            if ($h !== '' && $h !== $k && !isset($out[$h])) {
                $out[$h] = $k;
            }
        }
        return $out;
    }

    /** Example rows of the template: what a cooperative's products look like, with this cooperative's accounts and charges */
    public static function samples(): array
    {
        $l = self::lists();
        // the module default accounts of the loans, when they are of the kind the column takes
        $code = function (string $key, string $list) use ($l): string {
            try {
                $id = Accts::get($key);
            } catch (UserError $e) {
                return '';
            }
            foreach ($l[$list] as $a) {
                if ((int)$a['id'] === $id) {
                    return (string)$a['code'];
                }
            }
            return '';
        };
        $asset = $code('loans_receivable', 'assets');
        $income = $code('loan_interest_income', 'income');
        $penalty = $code('loan_penalty_income', 'income');
        $charges = implode(', ', array_slice(array_column(array_filter($l['charges'], fn($c) => (int)$c['is_active'] === 1), 'code'), 0, 2));
        return [
            ['code' => 'REG', 'name' => 'Regular Loan', 'loan_type' => 'Productive', 'description' => 'For members with at least a year of membership', 'receivable_account' => $asset,
                'interest_account' => $income, 'penalty_account' => $penalty, 'loan_passbook' => self::usualPassbook(), 'sort_order' => '1', 'is_active' => 'Yes', 'amount_min' => '5000.00', 'amount_max' => '500000.00',
                'max_loans' => '1', 'term_unit' => 'Months', 'term_min' => '6', 'term_max' => '36', 'mode_of_payment' => 'Monthly', 'charge_method' => 'Deducted from loan approved',
                'interest_method' => 'Diminishing balance', 'amort_type' => 'Equal loan (equal amortization)', 'rate_default' => '12', 'rate_opt1' => '10', 'diminishing_by' => 'Same as the mode of payment',
                'calendar_days' => '365', 'interest_posting' => 'Yes', 'penalty_rate' => '36', 'penalty_grace_days' => '3', 'penalty_base' => 'Loan arrears (unpaid principal + interest)',
                'addl_interest' => 'By the interest method', 'zero_interest' => 'No', 'req_member_months' => '12', 'req_comakers' => '2', 'req_ndi' => '0.00', 'req_capital_mode' => 'At least % of the loan',
                'req_capital_value' => '10', 'req_savings_mode' => 'At least the amount', 'req_savings_value' => '1000.00', 'req_age_min' => '18', 'req_age_max' => '65', 'segment' => '',
                'needs_ci' => 'Yes', 'needs_collateral' => 'No', 'requirements' => 'Valid ID; Latest payslip; Barangay clearance', 'charges' => $charges],
            ['code' => 'EMR', 'name' => 'Emergency Loan', 'loan_type' => 'Provident', 'description' => '', 'receivable_account' => '', 'interest_account' => '', 'penalty_account' => '',
                'loan_passbook' => '', 'sort_order' => '2', 'is_active' => 'Yes', 'amount_min' => '1000.00', 'amount_max' => '20000.00', 'max_loans' => '1', 'term_unit' => 'Months', 'term_min' => '1',
                'term_max' => '6', 'mode_of_payment' => 'Semi-monthly', 'charge_method' => 'Deducted from loan approved', 'interest_method' => 'Straight (add-on)', 'amort_type' => '',
                'rate_default' => '1.5% a month', 'calendar_days' => '365', 'interest_posting' => 'No (income when collected)', 'penalty_rate' => '24', 'penalty_grace_days' => '0',
                'penalty_base' => 'Principal in arrears', 'zero_interest' => 'No', 'req_member_months' => '3', 'req_comakers' => '1', 'needs_ci' => 'No', 'needs_collateral' => 'No',
                'requirements' => 'Valid ID', 'charges' => ''],
        ];
    }

    /** The loan passbook of the example: the one most products have, else the first active one */
    private static function usualPassbook(): string
    {
        $used = DB::value("SELECT t.name FROM loan_products p JOIN passbook_types t ON t.id = p.passbook_type_id WHERE t.is_active = 1 AND t.ledger = 'loan'
                            GROUP BY t.name ORDER BY COUNT(*) DESC, t.name LIMIT 1");
        return $used ? (string)$used : (string)(self::lists()['passbooks'][0] ?? '');
    }

    /** The accounts, passbooks, segments, charges and the products on file */
    private static function lists(): array
    {
        if (self::$lists !== null) {
            return self::$lists;
        }
        $accts = function (array $types): array {
            [$in, $p] = DB::in('ty', $types);
            return DB::all("SELECT id, code, name FROM accounts WHERE is_active = 1 AND account_type IN $in ORDER BY code", $p);
        };
        return self::$lists = [
            'assets' => $accts(self::ASSET_TYPES),
            'income' => $accts(self::INCOME_TYPES),
            'passbooks' => array_map('strval', DB::column("SELECT name FROM passbook_types WHERE is_active = 1 AND ledger = 'loan' ORDER BY name")),
            'segments' => array_map('strval', array_values(Members::segments())),
            'segment_ids' => array_change_key_case(array_flip(array_map('strval', Members::segments())), CASE_LOWER),
            'charges' => DB::all('SELECT id, code, name, is_active FROM loan_charges ORDER BY code'),
            'products' => array_change_key_case(DB::pairs('SELECT code, id FROM loan_products'), CASE_UPPER),
            'product_names' => DB::all('SELECT code, name FROM loan_products'),
        ];
    }

    // ------------------------------------------------------------------ reading a cell

    /** The value of a choice as typed: its key, its label (case, spaces and a final period ignored), or one of $also */
    private static function choice(string $v, array $options, array $also = []): ?string
    {
        $n = fn(string $x) => preg_replace('/[^a-z0-9%]/', '', mb_strtolower($x));
        $v = $n($v);
        if ($v === '') {
            return null;
        }
        foreach ($also as $word => $k) {
            if ($v === $n((string)$word)) {
                return (string)$k;
            }
        }
        foreach ($options as $k => $label) {
            if ($v === $n((string)$k) || $v === $n((string)$label) || $v === $n((string)preg_replace('/\s*\([^)]*\)$/', '', (string)$label))) {
                return (string)$k;
            }
        }
        return null;
    }

    /** A number as typed ("50,000.00", "12%", "(250)"), rounded to $scale; null when it is not one */
    private static function number(string $v, int $scale = 2): ?string
    {
        $v = trim(str_replace([',', '₱', 'PHP', 'Php', ' ', "\u{00A0}"], '', $v));
        $v = rtrim($v, '%');
        if (preg_match('/^\((.+)\)$/', $v, $m)) {
            $v = '-' . $m[1];
        }
        if (!preg_match('/^-?(\d+(\.\d*)?|\.\d+)$/', $v)) {
            return null;
        }
        return Dec::round(str_starts_with($v, '.') ? '0' . $v : (str_starts_with($v, '-.') ? '-0' . substr($v, 1) : $v), $scale);
    }

    /** A whole number as typed ("3", "3.0"); null when it is not one */
    private static function whole(string $v): ?int
    {
        $n = self::number($v, 4);
        if ($n === null || !Dec::isZero(Dec::sub($n, Dec::round($n, 0), 4))) {
            return null;
        }
        return (int)Dec::round($n, 0);
    }

    /** An account of $list by its code, "code - name", or its name */
    private static function account(string $v, array $list): ?array
    {
        $v = trim($v);
        $lc = mb_strtolower($v);
        foreach ($list as $a) {
            if (mb_strtolower((string)$a['code']) === $lc) {
                return $a;
            }
        }
        foreach ($list as $a) {
            $c = mb_strtolower((string)$a['code']);
            $nm = mb_strtolower(trim((string)$a['name']));
            if (in_array($lc, [$c . ' - ' . $nm, $c . ' ' . $nm, $c . '-' . $nm, $nm . ' (' . $c . ')'], true)) {
                return $a;
            }
        }
        $byName = array_values(array_filter($list, fn($a) => mb_strtolower(trim((string)$a['name'])) === $lc));
        return count($byName) === 1 ? $byName[0] : null;
    }

    // ------------------------------------------------------------------ the check

    /**
     * Checks every row and saves nothing. Each row's cells are written as the program reads them (a choice as its
     * value on the list, the blanks as the values the product gets), so the review shows what Upload saves.
     * Returns [rows (with _errors, _notes, _cells, _info), summary, general messages].
     */
    public static function check(array $rows, array $opt = []): array
    {
        self::reset();
        $l = self::lists();
        $cols = self::cols();
        $codeLines = [];
        $bad = 0;
        foreach ($rows as $i => &$r) {
            $r['_errors'] = [];
            $r['_notes'] = [];
            $r['_cells'] = [];
            $r['_info'] = '';
            $err = function (string $msg, array $cells) use (&$r): void {
                $r['_errors'][] = $msg;
                $r['_cells'][count($r['_errors']) - 1] = $cells;
            };
            foreach ($cols as $k => $_) {
                $r[$k] = trim((string)preg_replace('/[ \t\x{00A0}]+/u', ' ', (string)($r[$k] ?? '')));
            }

            // the product
            $r['code'] = mb_strtoupper($r['code']);
            if ($r['code'] === '') {
                $err('Enter the code of the product.', ['code']);
            } elseif (mb_strlen($r['code']) > 10) {
                $err('The code ' . $r['code'] . ' is longer than 10 characters.', ['code']);
            } elseif (preg_match('/[\x00-\x1F\x7F]/u', $r['code'])) {
                $err('The code holds a character that cannot be typed.', ['code']);
            } elseif (($onFile = self::onFile($r['code'])) !== null) {
                $err('Product code ' . $r['code'] . ' is on Loan Products already' . ($onFile !== $r['code'] ? ' (as ' . $onFile . ')' : '') . '. Give this product another code, or remove the row (a product already on file is changed on its own page).', ['code']);
            } else {
                $codeLines[$r['code']][] = $i;
            }
            if ($r['name'] === '') {
                $err('Enter the name of the product.', ['name']);
            } elseif (mb_strlen($r['name']) > 80) {
                $err('The name is longer than 80 characters.', ['name']);
            } else {
                foreach ($l['product_names'] as $p) {
                    if (mb_strtolower(trim((string)$p['name'])) === mb_strtolower($r['name'])) {
                        $r['_notes'][] = 'A product named ' . $p['name'] . ' is on Loan Products already (code ' . $p['code'] . ').';
                        break;
                    }
                }
            }
            if (mb_strlen($r['loan_type']) > 40) {
                $err('The loan type / group is longer than 40 characters.', ['loan_type']);
            }
            if (mb_strlen($r['description']) > 255) {
                $err('The description is longer than 255 characters.', ['description']);
            }
            foreach (['receivable_account' => ['assets', 'loans receivable account', 'an asset account (Accounts Receivable, Other Current Asset or Other Asset)'],
                      'interest_account' => ['income', 'interest income account', 'an Income or Other Income account'],
                      'penalty_account' => ['income', 'penalty income account', 'an Income or Other Income account']] as $k => [$list, $what, $kind]) {
                if ($r[$k] === '') {
                    continue;
                }
                $a = self::account($r[$k], $l[$list]);
                if ($a) {
                    $r[$k] = (string)$a['code'];
                    continue;
                }
                $any = self::account($r[$k], DB::all('SELECT id, code, name FROM accounts'));
                $err($any ? 'Account ' . $any['code'] . ' ' . $any['name'] . ' cannot be the ' . $what . ': write the code of ' . $kind . ' that is active, or leave it blank for the module default.'
                    : 'No account ' . $r[$k] . ' on the Chart of Accounts for the ' . $what . ': write the code of ' . $kind . ', or leave it blank for the module default.', [$k]);
            }
            if ($r['loan_passbook'] !== '') {
                $pb = null;
                foreach ($l['passbooks'] as $name) {
                    if (mb_strtolower($name) === mb_strtolower($r['loan_passbook'])) {
                        $pb = $name;
                    }
                }
                if ($pb !== null) {
                    $r['loan_passbook'] = $pb;
                } else {
                    $other = DB::row('SELECT name, ledger, is_active FROM passbook_types WHERE name = :n', ['n' => $r['loan_passbook']]);
                    $err($other && $other['ledger'] !== 'loan' ? 'Passbook ' . $other['name'] . ' is a savings passbook: choose a loan passbook (Members & Others > Passbook Types).'
                        : ($other ? 'Passbook ' . $other['name'] . ' is inactive: choose an active loan passbook.' : 'No loan passbook ' . $r['loan_passbook'] . ' on Passbook Types.'), ['loan_passbook']);
                }
            }
            $r['sort_order'] = self::wholeCell($r, 'sort_order', 'The order', 0, null, $err);
            $r['is_active'] = self::yesNoCell($r, 'is_active', 'Active', 'yes', $err);

            // amount, term and payment
            foreach (['amount_min' => 'The smallest loan', 'amount_max' => 'The largest loan'] as $k => $what) {
                if ($r[$k] === '') {
                    $r[$k] = '0.00';
                    continue;
                }
                $n = self::number($r[$k], 2);
                if ($n === null || Dec::isNeg($n)) {
                    $err($what . ' (' . $r[$k] . ') is not an amount of 0 or more.', [$k]);
                } elseif (Dec::cmp($n, '9999999999999.99') > 0) {
                    $err($what . ' is too large.', [$k]);
                } else {
                    $r[$k] = Dec::fix($n, 2);
                }
            }
            if (Dec::isPos(self::number($r['amount_max']) ?? '0') && self::number($r['amount_min']) !== null && Dec::cmp(self::number($r['amount_min']), self::number($r['amount_max'])) > 0) {
                $err('Check the amount range: the smallest loan is more than the largest loan.', ['amount_min', 'amount_max']);
            }
            $r['max_loans'] = self::wholeCell($r, 'max_loans', 'Open loans per member', 1, 1, $err);
            $u = $r['term_unit'] === '' ? 'months' : self::choice($r['term_unit'], self::TERM_UNITS, ['month' => 'months', 'mo' => 'months', 'mos' => 'months', 'm' => 'months', 'day' => 'days', 'd' => 'days']);
            if ($u === null) {
                $err('Term in "' . $r['term_unit'] . '" is not Months or Days.', ['term_unit']);
            } else {
                $r['term_unit'] = $u;
            }
            foreach (['term_min' => 'The shortest term', 'term_max' => 'The longest term'] as $k => $what) {
                if ($r[$k] === '') {
                    if ($k === 'term_min') {
                        $r[$k] = '1';
                    } else {
                        $err('Enter the longest term.', [$k]);
                    }
                    continue;
                }
                $n = self::number((string)preg_replace('/\s*(months?|mos?\.?|days?)$/i', '', $r[$k]), 2);
                if ($n === null || Dec::isNeg($n)) {
                    $err($what . ' (' . $r[$k] . ') is not a number of 0 or more.', [$k]);
                } elseif (Dec::cmp($n, '9999999.99') > 0) {
                    $err($what . ' is too long.', [$k]);
                } else {
                    $r[$k] = self::plain($n);
                }
            }
            $tMin = self::number($r['term_min']);
            $tMax = self::number($r['term_max']);
            if ($tMax !== null && !Dec::isPos($tMax) && !self::hasError($r, 'term_max')) {
                $err('The longest term must be more than 0.', ['term_max']);
            } elseif ($tMin !== null && $tMax !== null && Dec::cmp($tMin, $tMax) > 0) {
                $err('Check the term range: the shortest term (' . $r['term_min'] . ') is longer than the longest (' . $r['term_max'] . ').', ['term_min', 'term_max']);
            }
            $mode = $r['mode_of_payment'] === '' ? null : LoanImport::mode($r['mode_of_payment']);
            if ($mode === null) {
                $err($r['mode_of_payment'] === '' ? 'Choose the mode of payment.' : 'Mode of payment "' . $r['mode_of_payment'] . '" is not one of ' . implode(', ', Coop::modeOptions()) . '.', ['mode_of_payment']);
            } else {
                $r['mode_of_payment'] = $mode;
            }
            $r['charge_method'] = self::choiceCell($r, 'charge_method', 'Charges are', Loans::CHARGE_METHODS, 'deducted', ['deduct' => 'deducted', 'deduction' => 'deducted', 'separately' => 'separate',
                'collected' => 'separate', 'capitalize' => 'capitalized', 'addedtotheloan' => 'capitalized', 'added' => 'capitalized'], $err);

            // interest and penalty
            $im = $r['interest_method'] === '' ? null : self::choice($r['interest_method'], Loans::INTEREST_METHODS, ['diminishingbalance' => 'diminishing', 'declining' => 'diminishing',
                'decliningbalance' => 'diminishing', 'addon' => 'straight', 'add' => 'straight', 'flat' => 'straight', 'straightaddon' => 'straight', 'straightline' => 'straight']);
            if ($im === null) {
                $err($r['interest_method'] === '' ? 'Choose the interest method: Diminishing balance or Straight (add-on).' : 'Interest method "' . $r['interest_method'] . '" is not Diminishing balance or Straight (add-on).', ['interest_method']);
            } else {
                $r['interest_method'] = $im;
            }
            if ($r['amort_type'] === '') {
                $r['amort_type'] = 'equal_amortization';
            } else {
                $am = self::choice($r['amort_type'], Loans::AMORT_TYPES) ?? LoanImport::amort($r['amort_type']);
                if ($am === 'straight') {
                    // "straight" here is the interest method of an add-on loan
                    $am = 'equal_amortization';
                }
                if ($am === null) {
                    $err('Amortization "' . $r['amort_type'] . '" is not Equal loan (equal amortization) or Fixed principal (equal principal).', ['amort_type']);
                } else {
                    $r['amort_type'] = $am;
                }
            }
            $rate = null;
            foreach (['rate_default' => 'The default rate', 'rate_opt1' => 'Rate option 1', 'rate_opt2' => 'Rate option 2', 'rate_opt3' => 'Rate option 3', 'penalty_rate' => 'The penalty'] as $k => $what) {
                if ($r[$k] === '') {
                    if ($k === 'rate_default') {
                        $err('Enter the default rate (% a year; 0 for a zero-interest product).', [$k]);
                    } elseif ($k === 'penalty_rate') {
                        $r[$k] = '0';
                    }
                    continue;
                }
                $n = LoanImport::rate($r[$k]);
                if ($n === null) {
                    $err($what . ' (' . $r[$k] . ') is not a rate a year: write 12, 12% or 1% a month.', [$k]);
                } elseif (Dec::cmp($n, '99999.9999') > 0) {
                    $err($what . ' (' . $r[$k] . ') is too large.', [$k]);
                } else {
                    if ($n !== Dec::fix(self::number($r[$k], 4) ?? '-1', 4)) {
                        $r['_notes'][] = $what . ' ' . $r[$k] . ' is ' . self::plain($n) . '% a year.';
                    }
                    $r[$k] = self::plain($n);
                    if ($k === 'rate_default') {
                        $rate = $n;
                    }
                }
            }
            $r['diminishing_by'] = self::choiceCell($r, 'diminishing_by', 'The interest period', self::DIMINISHING_BY, 'same', ['same' => 'same', 'mode' => 'same', 'modeofpayment' => 'same',
                'daily' => 'daily', 'actualdays' => 'daily', 'days' => 'daily'], $err);
            $r['calendar_days'] = self::choiceCell($r, 'calendar_days', 'Days in a year', self::CALENDAR_DAYS, '365', [], $err);
            $r['interest_posting'] = self::choiceCell($r, 'interest_posting', 'Accrue interest monthly', self::POSTING, 'monthly', ['yes' => 'monthly', 'y' => 'monthly', 'true' => 'monthly', '1' => 'monthly',
                'no' => 'none', 'n' => 'none', 'false' => 'none', '0' => 'none', 'whencollected' => 'none', 'incomewhencollected' => 'none'], $err);
            $r['penalty_grace_days'] = self::wholeCell($r, 'penalty_grace_days', 'The grace days', 0, 0, $err);
            $r['penalty_base'] = self::choiceCell($r, 'penalty_base', 'Penalty on', Loans::PENALTY_BASES, 'arrears', ['loanarrears' => 'arrears', 'arrears' => 'arrears', 'principalarrears' => 'principal_arrears',
                'principal' => 'principal_arrears', 'outstandingbalance' => 'balance', 'balance' => 'balance', 'outstanding' => 'balance'], $err);
            if (isset($cols['addl_interest'])) {
                $r['addl_interest'] = self::choiceCell($r, 'addl_interest', 'Additional interest when past due', $cols['addl_interest']['options'], 'auto', ['bytheinterestmethod' => 'auto', 'auto' => 'auto',
                    'oneachmissedamortization' => 'arrears', 'missed' => 'arrears', 'aftermaturity' => 'maturity', 'afterthematuritydate' => 'maturity', 'no' => 'none'] + array_combine(array_map(fn($x) => preg_replace('/[^a-z0-9]/', '', mb_strtolower($x)), Loans::ADDL_INTEREST), array_keys(Loans::ADDL_INTEREST)), $err);
            }
            $r['zero_interest'] = self::yesNoCell($r, 'zero_interest', 'Zero-interest product', 'no', $err);
            if ($rate !== null && !Dec::isPos($rate) && $im !== null && $im !== 'straight' && $r['zero_interest'] !== 'yes') {
                $err('The default rate is zero. Write Yes in Zero-interest product if a zero-interest product is meant, or enter the rate.', ['rate_default', 'zero_interest']);
            }

            // who may borrow
            $r['req_member_months'] = self::wholeCell($r, 'req_member_months', 'Member for at least (months)', 0, 0, $err);
            $r['req_comakers'] = self::wholeCell($r, 'req_comakers', 'Co-makers required', 0, 0, $err);
            $r['req_age_min'] = self::wholeCell($r, 'req_age_min', 'Age from', 0, 0, $err);
            $r['req_age_max'] = self::wholeCell($r, 'req_age_max', 'Age to', 0, 0, $err);
            if ((int)$r['req_age_max'] > 0 && (int)$r['req_age_min'] > (int)$r['req_age_max'] && !self::hasError($r, 'req_age_min') && !self::hasError($r, 'req_age_max')) {
                $err('Check the ages: Age from (' . $r['req_age_min'] . ') is above Age to (' . $r['req_age_max'] . ').', ['req_age_min', 'req_age_max']);
            }
            foreach (['req_ndi' => 'The net disposable income'] as $k => $what) {
                $r[$k] = self::moneyCell($r, $k, $what, $err);
            }
            foreach (['capital' => 'Paid-up capital', 'savings' => 'Savings'] as $w => $what) {
                $mk = 'req_' . $w . '_mode';
                $vk = 'req_' . $w . '_value';
                $r[$mk] = self::choiceCell($r, $mk, $what . ' rule', self::REQ_MODES, 'min', ['amount' => 'min', 'minimum' => 'min', 'min' => 'min', '%' => 'pct', 'percent' => 'pct',
                    'percentage' => 'pct', 'pct' => 'pct', '%oftheloan' => 'pct', 'percentoftheloan' => 'pct'], $err);
                $r[$vk] = self::moneyCell($r, $vk, $what . ' amount or %', $err);
                if ($r[$mk] === 'pct' && self::number($r[$vk]) !== null && Dec::cmp(self::number($r[$vk]), '100') > 0) {
                    $err($what . ' of ' . $r[$vk] . '% of the loan is more than 100%.', [$vk]);
                }
            }
            if ($r['segment'] !== '') {
                $name = null;
                foreach ($l['segments'] as $s) {
                    if (mb_strtolower($s) === mb_strtolower($r['segment'])) {
                        $name = $s;
                    }
                }
                if ($name === null) {
                    $err('No member segmentation ' . $r['segment'] . ' (Member Segmentation), or it is inactive.', ['segment']);
                } else {
                    $r['segment'] = $name;
                }
            }
            $r['needs_ci'] = self::yesNoCell($r, 'needs_ci', 'Credit investigation before approval', 'no', $err);
            $r['needs_collateral'] = self::yesNoCell($r, 'needs_collateral', 'Collateral required', 'no', $err);
            $reqs = self::listOf($r['requirements'], true);
            $r['requirements'] = implode('; ', $reqs);
            foreach ($reqs as $q) {
                if (mb_strlen($q) > 160) {
                    $err('A document to complete before release is longer than 160 characters: ' . mb_substr($q, 0, 40) . ' ...', ['requirements']);
                    break;
                }
            }

            // charges on release
            $codes = [];
            foreach (self::listOf($r['charges'], false) as $c) {
                $found = null;
                foreach ($l['charges'] as $ch) {
                    if (mb_strtolower((string)$ch['code']) === mb_strtolower($c)) {
                        $found = $ch;
                    }
                }
                if ($found === null) {
                    $byName = array_values(array_filter($l['charges'], fn($ch) => mb_strtolower(trim((string)$ch['name'])) === mb_strtolower($c)));
                    $found = count($byName) === 1 ? $byName[0] : null;
                }
                if ($found === null) {
                    $err('No loan charge ' . $c . ' on Loan Charges: write the code of a charge (Loans > Loan Charges).', ['charges']);
                    continue;
                }
                if (!(int)$found['is_active']) {
                    $r['_notes'][] = 'Charge ' . $found['code'] . ' ' . $found['name'] . ' is inactive.';
                }
                $codes[(string)$found['code']] = true;
            }
            $r['charges'] = implode(', ', array_keys($codes));
        }
        unset($r);

        // a code twice in the file
        foreach ($codeLines as $code => $lines) {
            if (count($lines) < 2) {
                continue;
            }
            $all = array_map(fn($i) => (int)$rows[$i]['_line'], $lines);
            foreach ($lines as $i) {
                $others = array_values(array_diff($all, [(int)$rows[$i]['_line']]));
                $rows[$i]['_errors'][] = 'Product code ' . $code . ' is on line ' . implode(', ', $others) . ' of the file too: each product needs a code of its own.';
                $rows[$i]['_cells'][count($rows[$i]['_errors']) - 1] = ['code'];
            }
        }
        foreach ($rows as &$r) {
            if ($r['_errors']) {
                $bad++;
            } else {
                $r['_info'] = h($r['code']) . ' <strong>' . h($r['name']) . '</strong>: ' . h(Loans::INTEREST_METHODS[$r['interest_method']] ?? '')
                    . ($r['interest_method'] === 'diminishing' ? ', ' . h(mb_strtolower(Loans::AMORT_TYPES[$r['amort_type']] ?? '')) : '') . ', ' . h($r['rate_default']) . '% a year, '
                    . h(mb_strtolower(Coop::modeLabel($r['mode_of_payment']))) . ', ' . h($r['term_min'] . ' to ' . $r['term_max'] . ' ' . $r['term_unit']) . ', '
                    . (Dec::isPos($r['amount_max']) ? h(Dec::money($r['amount_min']) . ' to ' . Dec::money($r['amount_max'])) : 'from ' . h(Dec::money($r['amount_min'])) . ', no limit')
                    . ($r['charges'] !== '' ? '; charges ' . h($r['charges']) : '');
            }
        }
        unset($r);
        return [$rows, ['rows' => count($rows), 'bad' => $bad], []];
    }

    /** The code of the product on file the code names (the database compares codes ignoring case and accents); null: none */
    private static function onFile(string $code): ?string
    {
        if (isset(self::lists()['products'][$code])) {
            return $code;
        }
        if (!preg_match('/[^\x21-\x7E]/', $code)) {
            // plain letters and digits: the list read once has them (in capitals)
            return null;
        }
        // a letter with an accent: the database's comparison ignores accents (Ñ = N)
        $c = DB::value('SELECT code FROM loan_products WHERE code = :c LIMIT 1', ['c' => $code]);
        return $c === null || $c === false ? null : (string)$c;
    }

    private static function hasError(array $r, string $k): bool
    {
        foreach ((array)$r['_cells'] as $cells) {
            if (in_array($k, (array)$cells, true)) {
                return true;
            }
        }
        return false;
    }

    /** "12.0000" => "12", "1.5000" => "1.5" */
    private static function plain(string $n): string
    {
        return str_contains($n, '.') ? rtrim(rtrim($n, '0'), '.') : $n;
    }

    private static function wholeCell(array $r, string $k, string $what, int $blank, ?int $min, Closure $err): string
    {
        if ($r[$k] === '') {
            return (string)$blank;
        }
        $n = self::whole($r[$k]);
        if ($n === null || ($min !== null && $n < $min) || abs($n) > 2000000000) {
            $err($what . ' (' . $r[$k] . ') is not a whole number' . ($min !== null ? ' of ' . $min . ' or more' : '') . '.', [$k]);
            return $r[$k];
        }
        return (string)$n;
    }

    private static function moneyCell(array $r, string $k, string $what, Closure $err): string
    {
        if ($r[$k] === '') {
            return '0.00';
        }
        $n = self::number($r[$k], 2);
        if ($n === null || Dec::isNeg($n) || Dec::cmp($n, '9999999999999.99') > 0) {
            $err($what . ' (' . $r[$k] . ') is not an amount of 0 or more.', [$k]);
            return $r[$k];
        }
        return Dec::fix($n, 2);
    }

    private static function yesNoCell(array $r, string $k, string $what, string $blank, Closure $err): string
    {
        if ($r[$k] === '') {
            return $blank;
        }
        $v = self::choice($r[$k], self::YES_NO, ['y' => 'yes', 'true' => 'yes', '1' => 'yes', 'active' => 'yes', 'required' => 'yes', 'x' => 'yes', 'check' => 'yes',
            'n' => 'no', 'false' => 'no', '0' => 'no', 'inactive' => 'no', 'none' => 'no', 'notrequired' => 'no']);
        if ($v === null) {
            $err($what . ' "' . $r[$k] . '" is not Yes or No.', [$k]);
            return $r[$k];
        }
        return $v;
    }

    private static function choiceCell(array $r, string $k, string $what, array $options, string $blank, array $also, Closure $err): string
    {
        if ($r[$k] === '') {
            return $blank;
        }
        $v = self::choice($r[$k], $options, $also);
        if ($v === null) {
            $err($what . ' "' . $r[$k] . '" is not one of: ' . implode('; ', array_map('strval', $options)) . '.', [$k]);
            return $r[$k];
        }
        return $v;
    }

    /** The items of a cell: separated by semicolons, vertical bars or new lines (and, for codes, commas too) */
    private static function listOf(string $v, bool $keepCommas): array
    {
        $parts = preg_split($keepCommas ? '/\s*(?:;|\||\R)\s*/u' : '/\s*(?:;|\||,|\R)\s*/u', trim($v)) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ($p !== '' && !in_array(mb_strtolower($p), array_map('mb_strtolower', $out), true)) {
                $out[] = $p;
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ the upload

    /** The loan_products row of a checked row, with its charge ids */
    private static function record(array $r): array
    {
        $l = self::lists();
        $acct = function (string $code, string $list) use ($l): ?int {
            foreach ($l[$list] as $a) {
                if ((string)$a['code'] === $code) {
                    return (int)$a['id'];
                }
            }
            return null;
        };
        $d = [
            'code' => $r['code'], 'name' => $r['name'], 'loan_type' => $r['loan_type'] !== '' ? $r['loan_type'] : null, 'description' => $r['description'] !== '' ? $r['description'] : null,
            'receivable_account_id' => $r['receivable_account'] !== '' ? $acct($r['receivable_account'], 'assets') : null,
            'passbook_type_id' => $r['loan_passbook'] !== '' ? ((int)DB::value("SELECT id FROM passbook_types WHERE name = :n AND ledger = 'loan'", ['n' => $r['loan_passbook']]) ?: null) : null,
            'mode_of_payment' => $r['mode_of_payment'], 'max_loans' => (int)$r['max_loans'], 'term_unit' => $r['term_unit'], 'term_min' => Dec::fix($r['term_min'], 2), 'term_max' => Dec::fix($r['term_max'], 2),
            'amount_min' => Dec::fix($r['amount_min'], 2), 'amount_max' => Dec::fix($r['amount_max'], 2), 'charge_method' => $r['charge_method'], 'interest_method' => $r['interest_method'],
            'amort_type' => $r['amort_type'], 'diminishing_by' => $r['diminishing_by'], 'rate_default' => Dec::fix($r['rate_default'], 4),
            'rate_opt1' => $r['rate_opt1'] !== '' ? Dec::fix($r['rate_opt1'], 4) : null, 'rate_opt2' => $r['rate_opt2'] !== '' ? Dec::fix($r['rate_opt2'], 4) : null,
            'rate_opt3' => $r['rate_opt3'] !== '' ? Dec::fix($r['rate_opt3'], 4) : null, 'calendar_days' => (int)$r['calendar_days'],
            'interest_account_id' => $r['interest_account'] !== '' ? $acct($r['interest_account'], 'income') : null, 'interest_posting' => $r['interest_posting'], 'accrued_int_account_id' => null,
            'penalty_grace_days' => (int)$r['penalty_grace_days'], 'penalty_rate' => Dec::fix($r['penalty_rate'], 4), 'penalty_base' => $r['penalty_base'],
            'penalty_account_id' => $r['penalty_account'] !== '' ? $acct($r['penalty_account'], 'income') : null, 'req_member_months' => (int)$r['req_member_months'],
            'req_comakers' => (int)$r['req_comakers'], 'req_ndi' => Dec::fix($r['req_ndi'], 2), 'req_segment_id' => $r['segment'] !== '' ? ($l['segment_ids'][mb_strtolower($r['segment'])] ?? null) : null,
            'req_capital_mode' => $r['req_capital_mode'], 'req_capital_value' => Dec::fix($r['req_capital_value'], 2), 'req_savings_mode' => $r['req_savings_mode'],
            'req_savings_value' => Dec::fix($r['req_savings_value'], 2), 'req_age_min' => (int)$r['req_age_min'], 'req_age_max' => (int)$r['req_age_max'],
            'needs_ci' => $r['needs_ci'] === 'yes' ? 1 : 0, 'needs_collateral' => $r['needs_collateral'] === 'yes' ? 1 : 0, 'sort_order' => (int)$r['sort_order'], 'is_active' => $r['is_active'] === 'yes' ? 1 : 0,
        ];
        if (Loans::addlInterestReady()) {
            $d['addl_interest'] = (string)($r['addl_interest'] ?? 'auto') ?: 'auto';
        }
        $reqs = self::listOf($r['requirements'], true);
        $d['requirements_json'] = $reqs ? json_encode($reqs, JSON_UNESCAPED_UNICODE) : null;
        $charges = [];
        foreach (self::listOf($r['charges'], false) as $c) {
            foreach ($l['charges'] as $ch) {
                if (mb_strtolower((string)$ch['code']) === mb_strtolower($c)) {
                    $charges[] = (int)$ch['id'];
                }
            }
        }
        return [$d, array_values(array_unique($charges))];
    }

    /**
     * Checks the rows again and saves every product, or none when a row has a problem. Each product is in the audit
     * trail with the file it came from. Returns count, codes and ids.
     */
    public static function post(array $rows, array $opt, string $fileName, string $pageKey): array
    {
        $out = DB::tx(function () use ($rows, $opt, $fileName, $pageKey) {
            [$checked, $sum] = self::check($rows, $opt);
            if (!$checked) {
                fail('There is no loan product to upload.');
            }
            if ($sum['bad']) {
                $first = array_values(array_filter($checked, fn($r) => !empty($r['_errors'])))[0];
                fail($sum['bad'] . ' row(s) have a problem: correct them or remove them, then upload (line ' . (int)$first['_line'] . ': ' . $first['_errors'][0] . ')');
            }
            $codes = [];
            $ids = [];
            foreach ($checked as $r) {
                [$d, $charges] = self::record($r);
                if (DB::value('SELECT id FROM loan_products WHERE code = :c FOR UPDATE', ['c' => $d['code']])) {
                    fail('Product code ' . $d['code'] . ' was added on Loan Products a moment ago. Check the file again.');
                }
                $id = DB::insert('loan_products', $d);
                foreach ($charges as $i => $c) {
                    DB::insert('loan_product_charges', ['product_id' => $id, 'charge_id' => $c, 'sort_order' => $i + 1]);
                }
                Audit::log('import_create', 'loan', 'loan_product', $id, $d['code'] . ' ' . $d['name'], ['page_key' => $pageKey,
                    'snapshot' => $d + ['charges' => $r['charges']], 'reason' => 'Loan product import' . ($fileName !== '' ? ': ' . $fileName : '') . ' (line ' . (int)$r['_line'] . ')']);
                $codes[] = $d['code'];
                $ids[] = $id;
            }
            return ['count' => count($codes), 'codes' => $codes, 'ids' => $ids];
        });
        Loans::resetProducts();
        self::reset();
        return $out;
    }

    // ------------------------------------------------------------------ the templates

    /** The template's rows: the header (the column names) and the example rows, with the labels of the choices */
    public static function templateRows(): array
    {
        $cols = self::cols();
        $head = array_keys($cols);
        $data = [];
        foreach (self::samples() as $s) {
            $data[] = array_map(fn($k) => (string)($s[$k] ?? ''), $head);
        }
        return [$head, $data];
    }

    /**
     * The Excel template: the Import sheet (the column names, two example products to overwrite or delete; the code
     * and the account columns typed as text), the Columns sheet (what each column holds, required or not) and the
     * Lists sheet (what the choice columns may hold, with this cooperative's accounts, passbooks, segmentations and
     * charges).
     */
    public static function templateWorkbook(): Xlsx
    {
        [$head, $data] = self::templateRows();
        $cols = self::cols();
        $help = [['Column', 'Heading on the page', 'What it holds', 'Required']];
        foreach ($cols as $k => $c) {
            $help[] = [$k, $c['label'], (string)($c['hint'] ?? ''), !empty($c['req']) ? 'Yes' : ''];
        }
        $lists = [['Column', 'Write one of these']];
        $bold = [0];
        foreach ($cols as $k => $c) {
            if (($c['type'] ?? '') !== 'select' || !$c['options']) {
                continue;
            }
            $first = true;
            foreach ($c['options'] as $v => $label) {
                $lists[] = [$first ? $k : '', (string)$label];
                $first = false;
            }
            $lists[] = [];
        }
        $l = self::lists();
        if ($l['charges']) {
            $bold[] = count($lists);
            $lists[] = ['charges', 'Codes of Loan Charges (separated by commas)'];
            foreach ($l['charges'] as $ch) {
                $lists[] = ['', $ch['code'] . ' - ' . $ch['name'] . ((int)$ch['is_active'] ? '' : ' (inactive)')];
            }
        }
        $text = array_keys(array_intersect($head, ['code', 'name', 'receivable_account', 'interest_account', 'penalty_account', 'charges', 'requirements', 'loan_type', 'description']));
        return (new Xlsx())->sheet('Import', array_merge([$head], $data), [0], [], $text)->sheet('Columns', $help, [0])->sheet('Lists', $lists, $bold);
    }
}
