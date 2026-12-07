<?php
declare(strict_types=1);

/**
 * Fixed Assets > Fixed Asset Register > Import Fixed Assets (version 69): the fixed assets of a register kept elsewhere
 * (a spreadsheet, the former program), from a CSV file or an Excel workbook, shown first in a review form (CsvReview):
 * every asset is a row of the form, its details (serial no., vendor, class, the units of production, the notes) under
 * Details; a row with a problem is in red with its reason; any cell can be corrected and any row removed. Uploaded only
 * when no row is in red: every asset, or none.
 *
 * An asset is added to the register as the New asset page adds it: its number (the next one when blank), description,
 * category, location (a new one is added to Asset Locations), the date acquired, the cost, the salvage value, the useful
 * life and the method (the category's when blank), and the depreciation already recorded before this program (the
 * accumulated depreciation and the month it runs through), so Run Depreciation goes on from the month after it.
 * The general ledger, as chosen for the file:
 *   opening  an opening balance for each asset, as New asset > "Existing asset (opening balance)" makes it: the cost
 *            debited to the asset account of the category, the accumulated depreciation credited to its accumulated
 *            depreciation account, the rest (the net book value) credited to Opening Balance Equity, dated the day
 *            acquired;
 *   none     already in the general ledger (an opening trial balance that carries the assets): no entry.
 * The upload is kept in the import log (System Administration > Import from CSV, recent imports) and each asset in
 * the audit trail.
 */
final class AssetImport
{
    public const PAGE = 'fa.register';

    /** How the assets are recorded in the general ledger */
    public const ENTRY = [
        'opening' => 'Post an opening balance for each asset (against Opening Balance Equity)',
        'none' => 'Already in the general ledger (the opening trial balance has them): no entry',
    ];

    /** The methods as the review names them => the method */
    public const METHODS = [
        'Straight-line' => 'straight_line',
        'Declining balance' => 'declining_balance',
        "Sum-of-the-years'-digits" => 'syd',
        'Units of production' => 'units_of_production',
    ];

    /** Other ways a method is written ("straight line", "SL", "double declining") => the method */
    private const METHOD_WORDS = [
        'straightline' => 'straight_line', 'sl' => 'straight_line', 'straight' => 'straight_line', 'linear' => 'straight_line',
        'decliningbalance' => 'declining_balance', 'declining' => 'declining_balance', 'db' => 'declining_balance', 'ddb' => 'declining_balance',
        'doubledecliningbalance' => 'declining_balance', 'doubledeclining' => 'declining_balance', 'reducingbalance' => 'declining_balance',
        'sumoftheyearsdigits' => 'syd', 'sumofyearsdigits' => 'syd', 'syd' => 'syd', 'sumoftheyears' => 'syd',
        'unitsofproduction' => 'units_of_production', 'unitofproduction' => 'units_of_production', 'uop' => 'units_of_production', 'units' => 'units_of_production',
        'productionunits' => 'units_of_production', 'usage' => 'units_of_production',
    ];

    /** The active asset categories, lower-case name => row */
    private static function categories(): array
    {
        $out = [];
        foreach (DB::all('SELECT * FROM asset_categories WHERE is_active = 1 ORDER BY name') as $c) {
            $out[mb_strtolower(trim((string)$c['name']))] = $c;
        }
        return $out;
    }

    /** The columns of the file (CsvReview) */
    public static function cols(): array
    {
        $cats = [];
        foreach (self::categories() as $c) {
            $cats[(string)$c['name']] = (string)$c['name'];
        }
        $methods = array_combine(array_keys(self::METHODS), array_keys(self::METHODS));
        $cols = [
            'asset_no' => ['label' => 'Asset no.', 'size' => 'sm', 'hint' => 'Blank: the next number of the register (FA-00001 ...). A number already on the register is refused.'],
            'description' => ['label' => 'Description', 'req' => true, 'size' => 'lg', 'hint' => 'What the asset is (at most 160 characters).'],
            'category' => ['label' => 'Category', 'req' => true, 'type' => 'select', 'options' => $cats, 'size' => 'md',
                'hint' => 'As Fixed Assets > Asset Categories names it: it gives the accounts, and the method and life when they are blank.'],
            'location' => ['label' => 'Location', 'size' => 'md', 'hint' => 'As Fixed Assets > Asset Locations names it; a location not on the list is added to it.'],
            'acquisition_date' => ['label' => 'Acquired', 'req' => true, 'type' => 'date', 'size' => 'sm', 'hint' => 'The date it was acquired: 2024-03-15, 03/15/2024 or 15-Mar-2024.'],
            'cost' => ['label' => 'Cost', 'req' => true, 'type' => 'money', 'size' => 'sm', 'hint' => 'What it cost: 150000.00 or 150,000.00.'],
            'salvage_value' => ['label' => 'Salvage value', 'type' => 'money', 'size' => 'sm', 'hint' => 'What it is worth at the end of its life. Blank: 0.'],
            'useful_life_years' => ['label' => 'Life (years)', 'type' => 'num', 'size' => 'xs', 'hint' => 'Its useful life in years (2.5 for two and a half). Blank: the category\'s.'],
            'method' => ['label' => 'Method', 'type' => 'select', 'options' => $methods, 'size' => 'md',
                'hint' => 'Straight-line, Declining balance, Sum-of-the-years\'-digits or Units of production. Blank: the category\'s.'],
            'opening_accum_dep' => ['label' => 'Accumulated depreciation', 'type' => 'money', 'size' => 'sm', 'hint' => 'The depreciation recorded on it before this program. Blank: 0.'],
            'opening_through' => ['label' => 'Depreciated through', 'type' => 'date', 'size' => 'sm',
                'hint' => 'The last month the accumulated depreciation covers: Run Depreciation goes on from the month after it. Blank: the date chosen for the file.'],
            'serial_no' => ['label' => 'Serial / plate no.', 'more' => true, 'section' => 'The asset', 'hint' => 'At most 60 characters.'],
            'vendor' => ['label' => 'Vendor', 'more' => true, 'section' => 'The asset', 'hint' => 'The supplier, as the Vendor list names it.'],
        ];
        if (Classes::ready() && Classes::inUse()) {
            $cols['class'] = ['label' => 'Default class', 'more' => true, 'section' => 'The asset', 'hint' => 'As the Class List names it: the class of its depreciation (and of its opening balance).'];
        }
        $cols += [
            'db_multiplier' => ['label' => 'Rate multiplier', 'type' => 'num', 'more' => true, 'section' => 'Declining balance and units of production', 'hint' => 'Declining balance: 2 is twice the straight-line rate. Blank: 2.'],
            'total_units' => ['label' => 'Estimated total output', 'type' => 'num', 'more' => true, 'section' => 'Declining balance and units of production', 'hint' => 'Units of production: what it will produce in its life (hours, kilometers, pieces).'],
            'unit_label' => ['label' => 'Unit', 'more' => true, 'section' => 'Declining balance and units of production', 'hint' => 'Units of production: hours, km, pieces. Blank: units.'],
            'notes' => ['label' => 'Notes', 'more' => true, 'size' => 'lg', 'section' => 'Notes', 'hint' => 'Anything else about the asset.'],
        ];
        return $cols;
    }

    /** Other names of the columns (CsvReview::headerKey of the heading => the column); the Fixed Asset Register Report's headings too */
    public static function aliases(): array
    {
        return [
            'asset_number' => 'asset_no', 'asset_code' => 'asset_no', 'asset_id' => 'asset_no', 'tag_no' => 'asset_no', 'tag_number' => 'asset_no', 'property_no' => 'asset_no',
            'property_number' => 'asset_no', 'no' => 'asset_no', 'code' => 'asset_no',
            'name' => 'description', 'asset' => 'description', 'asset_name' => 'description', 'asset_description' => 'description', 'item' => 'description', 'particulars' => 'description',
            'asset_category' => 'category', 'category_name' => 'category', 'classification' => 'category', 'type' => 'category', 'asset_type' => 'category',
            'asset_location' => 'location', 'location_name' => 'location', 'site' => 'location', 'department' => 'location',
            'acquired' => 'acquisition_date', 'date_acquired' => 'acquisition_date', 'acquisition' => 'acquisition_date', 'acquired_date' => 'acquisition_date',
            'purchase_date' => 'acquisition_date', 'date_purchased' => 'acquisition_date', 'date' => 'acquisition_date', 'in_service' => 'acquisition_date',
            'acquisition_cost' => 'cost', 'purchase_cost' => 'cost', 'purchase_price' => 'cost', 'original_cost' => 'cost', 'amount' => 'cost', 'cost_amount' => 'cost',
            'salvage' => 'salvage_value', 'residual_value' => 'salvage_value', 'residual' => 'salvage_value', 'scrap_value' => 'salvage_value',
            'useful_life' => 'useful_life_years', 'life' => 'useful_life_years', 'life_years' => 'useful_life_years', 'estimated_life' => 'useful_life_years', 'years' => 'useful_life_years',
            'depreciation_method' => 'method', 'dep_method' => 'method',
            'accumulated_depreciation' => 'opening_accum_dep', 'accum_dep' => 'opening_accum_dep', 'accumulated_dep' => 'opening_accum_dep', 'acc_dep' => 'opening_accum_dep',
            'depreciation_to_date' => 'opening_accum_dep', 'opening_accumulated_depreciation' => 'opening_accum_dep',
            'depreciated_through' => 'opening_through', 'depreciation_through' => 'opening_through', 'depreciated_to' => 'opening_through', 'as_of' => 'opening_through',
            'as_of_date' => 'opening_through', 'cut_off' => 'opening_through', 'cut_off_date' => 'opening_through',
            'serial' => 'serial_no', 'serial_number' => 'serial_no', 'plate_no' => 'serial_no', 'plate_number' => 'serial_no', 'serial_plate_no' => 'serial_no',
            'supplier' => 'vendor', 'vendor_name' => 'vendor', 'bought_from' => 'vendor',
            'default_class' => 'class', 'class_name' => 'class',
            'multiplier' => 'db_multiplier', 'rate_multiplier' => 'db_multiplier', 'declining_rate' => 'db_multiplier',
            'total_output' => 'total_units', 'estimated_total_output' => 'total_units', 'estimated_output' => 'total_units', 'units' => 'total_units',
            'unit' => 'unit_label', 'output_unit' => 'unit_label',
            'remarks' => 'notes', 'note' => 'notes', 'details' => 'notes',
        ];
    }

    /** The rows of the template: examples of each method, written over or deleted */
    public static function samples(): array
    {
        $cats = array_values(array_map(fn($c) => (string)$c['name'], self::categories()));
        $cat = fn(int $i) => $cats[$i] ?? ($cats[0] ?? 'Office Equipment');
        $locs = DB::column('SELECT name FROM asset_locations WHERE is_active = 1 ORDER BY name LIMIT 2');
        $y = (int)date('Y');
        return [
            ['asset_no' => '', 'description' => 'Delivery Truck, 6-wheeler', 'category' => $cat(0), 'location' => $locs[0] ?? 'Main Office', 'acquisition_date' => ($y - 2) . '-03-15',
                'cost' => '1,850,000.00', 'salvage_value' => '185,000.00', 'useful_life_years' => '10', 'method' => 'Straight-line', 'opening_accum_dep' => '416,250.00',
                'opening_through' => ($y - 1) . '-12-31', 'serial_no' => 'NBC-4521', 'vendor' => '', 'notes' => 'From the former register'],
            ['asset_no' => '', 'description' => 'Water pump, 15 HP', 'category' => $cat(1), 'location' => $locs[1] ?? ($locs[0] ?? 'Pump Station 1'), 'acquisition_date' => ($y - 1) . '-07-01',
                'cost' => '240,000.00', 'salvage_value' => '0', 'useful_life_years' => '5', 'method' => 'Declining balance', 'opening_accum_dep' => '48,000.00',
                'opening_through' => ($y - 1) . '-12-31', 'db_multiplier' => '2'],
            ['asset_no' => '', 'description' => 'Office computers (5 units)', 'category' => $cat(2), 'location' => $locs[0] ?? 'Main Office', 'acquisition_date' => $y . '-01-10',
                'cost' => '175,000.00', 'salvage_value' => '0', 'useful_life_years' => '3', 'method' => "Sum-of-the-years'-digits", 'opening_accum_dep' => '', 'opening_through' => ''],
            ['asset_no' => '', 'description' => 'Generator set, 50 kVA', 'category' => $cat(0), 'location' => $locs[0] ?? 'Main Office', 'acquisition_date' => ($y - 1) . '-05-20',
                'cost' => '620,000.00', 'salvage_value' => '20,000.00', 'useful_life_years' => '8', 'method' => 'Units of production', 'opening_accum_dep' => '30,000.00',
                'opening_through' => ($y - 1) . '-12-31', 'total_units' => '40000', 'unit_label' => 'hours'],
        ];
    }

    // ================================================================================== reading the cells

    private static function loose(string $x): string
    {
        return strtolower((string)preg_replace('/[^a-z0-9]+/i', '', $x));
    }

    /** The method a cell names, or null */
    public static function methodOf(string $v): ?string
    {
        $v = trim($v);
        if ($v === '') {
            return null;
        }
        foreach (self::METHODS as $label => $m) {
            if (strcasecmp($label, $v) === 0 || $m === strtolower($v)) {
                return $m;
            }
        }
        return self::METHOD_WORDS[self::loose($v)] ?? null;
    }

    /** A number of the file (12, 2.5, "1,500"); null when it is not one */
    private static function number(string $v): ?string
    {
        $v = trim(str_replace([',', ' '], '', $v));
        if ($v === '' || !preg_match('/^\d+(\.\d+)?$/', $v)) {
            return null;
        }
        return $v;
    }

    /** The label of a method on the review */
    public static function methodLabel(string $m): string
    {
        return (string)(array_search($m, self::METHODS, true) ?: $m);
    }

    // ================================================================================== the check

    /**
     * Checks the rows as the review shows them: [rows (with _errors, _notes, _info, _cells, and the cells written as the
     * program reads them), summary (rows, bad, cost, accumulated, nbv), general problems]. $opt: entry (opening | none),
     * through (the date the accumulated depreciation runs through when a row leaves it blank).
     */
    public static function check(array $rows, array $opt): array
    {
        $entry = isset(self::ENTRY[$opt['entry'] ?? '']) ? (string)$opt['entry'] : 'opening';
        $through = CsvReview::dateStrict((string)($opt['through'] ?? ''));
        $general = [];
        $cats = self::categories();
        if (!$cats) {
            $general[] = 'There is no asset category: set them up first (Fixed Assets > Asset Categories), with their accounts.';
        }
        if (($opt['through'] ?? '') !== '' && !$through) {
            $general[] = 'The date the accumulated depreciation runs through is not a date.';
        }
        $locs = [];
        foreach (DB::all('SELECT id, name, is_active FROM asset_locations') as $l) {
            $locs[mb_strtolower(trim((string)$l['name']))] = $l;
        }
        $vendors = [];
        foreach (DB::all('SELECT id, name, company_name FROM vendors') as $v) {
            foreach ([(string)$v['name'], (string)$v['company_name']] as $n) {
                if (trim($n) !== '') {
                    $vendors[mb_strtolower(trim($n))][(int)$v['id']] = (string)$v['name'];
                }
            }
        }
        $classes = [];
        if (Classes::ready()) {
            foreach (Classes::all() as $id => $c) {
                $classes[mb_strtolower(trim((string)$c['name']))] = ['id' => (int)$id, 'name' => (string)$c['name'], 'active' => (int)$c['is_active'] === 1];
            }
        }
        $onFile = array_change_key_case(DB::pairs('SELECT asset_no, id FROM fixed_assets'), CASE_LOWER);
        $closing = Settings::closingDate();
        $closedOk = (bool)Access::special('closed_period_changes');
        $today = today();
        $noLines = [];
        $colKeys = array_keys(self::cols());
        $sum = ['rows' => count($rows), 'bad' => 0, 'cost' => '0.00', 'accumulated' => '0.00', 'nbv' => '0.00', 'new_locations' => []];

        foreach ($rows as $i => &$r) {
            $r['_errors'] = [];
            $r['_notes'] = [];
            $r['_cells'] = [];
            $r['_info'] = '';
            $err = function (string $msg, array $cells) use (&$r): void {
                $r['_errors'][] = $msg;
                $r['_cells'][count($r['_errors']) - 1] = $cells;
            };
            foreach ($colKeys as $k) {
                $r[$k] = $k === 'notes' ? trim((string)($r[$k] ?? '')) : trim((string)preg_replace('/\s+/u', ' ', (string)($r[$k] ?? '')));
            }
            // the number
            if ($r['asset_no'] !== '') {
                if (mb_strlen($r['asset_no']) > 30) {
                    $err('The asset no. is longer than 30 characters.', ['asset_no']);
                } elseif (isset($onFile[mb_strtolower($r['asset_no'])])) {
                    $err('The asset no. ' . $r['asset_no'] . ' is already on the register: leave it blank for the next number, or write another.', ['asset_no']);
                } else {
                    $noLines[mb_strtolower($r['asset_no'])][] = $i;
                }
            }
            if ($r['description'] === '') {
                $err('Enter the description of the asset.', ['description']);
            } elseif (mb_strlen($r['description']) > 160) {
                $err('The description is longer than 160 characters.', ['description']);
            }
            // the category: its accounts, its usual method and life
            $cat = null;
            if ($r['category'] === '') {
                $err('Choose the category.', ['category']);
            } else {
                $cat = $cats[mb_strtolower($r['category'])] ?? null;
                if (!$cat) {
                    $err('"' . $r['category'] . '" is not an asset category. Choose one of Asset Categories' . ($cats ? ' (' . implode(', ', array_slice(array_map(fn($c) => $c['name'], $cats), 0, 6)) . (count($cats) > 6 ? ' ...' : '') . ')' : '') . '.', ['category']);
                } else {
                    $r['category'] = (string)$cat['name'];
                }
            }
            // the location: one of the list, or added to it
            if ($r['location'] !== '') {
                $loc = $locs[mb_strtolower($r['location'])] ?? null;
                if ($loc) {
                    $r['location'] = (string)$loc['name'];
                    if (!(int)$loc['is_active']) {
                        $r['_notes'][] = 'The location ' . $loc['name'] . ' is inactive on Asset Locations.';
                    }
                } elseif (mb_strlen($r['location']) > 120) {
                    $err('The location is longer than 120 characters.', ['location']);
                } else {
                    $r['_notes'][] = 'New location: ' . $r['location'] . ' is added to Asset Locations.';
                    $sum['new_locations'][mb_strtolower($r['location'])] = $r['location'];
                }
            }
            // the date acquired and the cost
            $acq = null;
            if ($r['acquisition_date'] === '') {
                $err('Enter the date it was acquired.', ['acquisition_date']);
            } else {
                $acq = CsvReview::dateStrict($r['acquisition_date']);
                if (!$acq) {
                    $err('"' . $r['acquisition_date'] . '" is not a date. Write the date acquired as 2024-03-15, 03/15/2024 or 15-Mar-2024.', ['acquisition_date']);
                } elseif ($acq > $today) {
                    $err('The date acquired, ' . fdate($acq) . ', is after today.', ['acquisition_date']);
                    $acq = null;
                } else {
                    $r['acquisition_date'] = $acq;
                    if ($entry === 'opening' && $closing && $acq <= $closing && !$closedOk) {
                        $err('Acquired on ' . fdate($acq) . ', in a closed period (the books are closed through ' . fdate($closing) . '): its opening balance cannot be posted. '
                            . 'Choose "Already in the general ledger" for the file, or ask for the right to record in a closed period.', ['acquisition_date']);
                    }
                }
            }
            $cost = null;
            if ($r['cost'] === '') {
                $err('Enter the cost.', ['cost']);
            } else {
                $cost = CsvReview::amount($r['cost']);
                if ($cost === null || !Dec::isPos($cost)) {
                    $err('The cost is an amount more than zero (150000.00 or 150,000.00).', ['cost']);
                    $cost = null;
                } elseif (Dec::cmp($cost, '9999999999999.99') > 0) {
                    $err('The cost is too large.', ['cost']);
                    $cost = null;
                } else {
                    $r['cost'] = Dec::money($cost);
                }
            }
            $salvage = '0.00';
            if ($r['salvage_value'] !== '') {
                $sv = CsvReview::amount($r['salvage_value']);
                if ($sv === null || Dec::isNeg($sv)) {
                    $err('The salvage value is an amount of zero or more.', ['salvage_value']);
                } else {
                    $salvage = $sv;
                    $r['salvage_value'] = Dec::money($sv);
                    if ($cost !== null && Dec::cmp($sv, $cost) > 0) {
                        $err('The salvage value is more than the cost.', ['salvage_value', 'cost']);
                    }
                }
            }
            // the life and the method: the category's when blank
            $life = null;
            if ($r['useful_life_years'] === '') {
                if ($cat) {
                    $life = rtrim(rtrim(Dec::fix($cat['default_life_years'], 2), '0'), '.');
                    $r['useful_life_years'] = $life;
                    $r['_notes'][] = 'Life: ' . $life . ' years, the category\'s.';
                }
            } else {
                $life = self::number($r['useful_life_years']);
                if ($life === null || !Dec::isPos($life) || Dec::cmp($life, '100') > 0) {
                    $err('The useful life is a number of years more than zero (at most 100): 5, or 2.5.', ['useful_life_years']);
                    $life = null;
                } elseif (Dec::cmp(Dec::round($life, 2), $life) !== 0) {
                    $err('The useful life has at most two decimals.', ['useful_life_years']);
                    $life = null;
                } else {
                    $r['useful_life_years'] = rtrim(rtrim(Dec::fix($life, 2), '0'), '.');
                }
            }
            $method = null;
            if ($r['method'] === '') {
                if ($cat) {
                    $method = (string)$cat['default_method'];
                    $r['method'] = self::methodLabel($method);
                    $r['_notes'][] = 'Method: ' . self::methodLabel($method) . ', the category\'s.';
                }
            } else {
                $method = self::methodOf($r['method']);
                if (!$method) {
                    $err('"' . $r['method'] . '" is not a method: Straight-line, Declining balance, Sum-of-the-years\'-digits or Units of production.', ['method']);
                } else {
                    $r['method'] = self::methodLabel($method);
                }
            }
            $mult = '2';
            if ($r['db_multiplier'] !== '') {
                $mx = self::number($r['db_multiplier']);
                if ($mx === null || !Dec::isPos($mx) || Dec::cmp($mx, '10') > 0) {
                    $err('The rate multiplier is a number more than zero (2 for double declining balance).', ['db_multiplier']);
                } else {
                    $mult = $mx;
                    $r['db_multiplier'] = rtrim(rtrim(Dec::fix($mx, 2), '0'), '.');
                    if ($method !== 'declining_balance') {
                        $r['_notes'][] = 'The rate multiplier is for declining balance only.';
                    }
                }
            }
            $units = null;
            if ($r['total_units'] !== '') {
                $units = self::number($r['total_units']);
                if ($units === null || !Dec::isPos($units)) {
                    $err('The estimated total output is a number more than zero.', ['total_units']);
                    $units = null;
                } else {
                    $r['total_units'] = rtrim(rtrim(Dec::fix($units, 2), '0'), '.');
                }
            }
            if ($method === 'units_of_production') {
                if ($r['total_units'] === '') {
                    $err('Units of production: enter the estimated total output (what it will produce in its life) under Details.', ['total_units']);
                }
                if ($r['unit_label'] === '') {
                    $r['unit_label'] = 'units';
                }
            }
            if (mb_strlen($r['unit_label']) > 30) {
                $err('The unit is longer than 30 characters.', ['unit_label']);
            }
            // the depreciation recorded before this program
            $accum = '0.00';
            if ($r['opening_accum_dep'] !== '') {
                $ad = CsvReview::amount($r['opening_accum_dep']);
                if ($ad === null || Dec::isNeg($ad)) {
                    $err('The accumulated depreciation is an amount of zero or more.', ['opening_accum_dep']);
                } else {
                    $accum = $ad;
                    $r['opening_accum_dep'] = Dec::money($ad);
                    if ($cost !== null && Dec::cmp($ad, Dec::sub($cost, $salvage, 2)) > 0) {
                        $err('The accumulated depreciation, ' . Dec::money($ad) . ', is more than the cost less the salvage value (' . Dec::money(Dec::sub($cost, $salvage, 2)) . ').', ['opening_accum_dep']);
                    }
                }
            }
            $thru = null;
            if ($r['opening_through'] !== '') {
                $thru = CsvReview::dateStrict($r['opening_through']);
                if (!$thru) {
                    $err('"' . $r['opening_through'] . '" is not a date. Write the month the depreciation runs through as 2025-12-31 or 12/31/2025.', ['opening_through']);
                } elseif (!Dec::isPos($accum)) {
                    $err('Depreciated through is for an asset with accumulated depreciation: enter it, or leave Depreciated through blank.', ['opening_through', 'opening_accum_dep']);
                    $thru = null;
                } else {
                    $r['opening_through'] = $thru;
                }
            } elseif (Dec::isPos($accum)) {
                if ($through) {
                    $thru = $through;
                    $r['opening_through'] = $thru;
                    $r['_notes'][] = 'Depreciated through ' . fdate($thru) . ', the date chosen for the file.';
                } else {
                    $err('Enter the month the accumulated depreciation runs through (Depreciated through), or choose the date for the file above.', ['opening_through']);
                }
            }
            if ($thru !== null && $acq !== null) {
                if (Depreciation::idx($thru) < Depreciation::idx($acq)) {
                    $err('Depreciated through ' . fdate($thru) . ' is before the month it was acquired.', ['opening_through', 'acquisition_date']);
                } elseif ($thru > Depreciation::monthEnd((int)date('Y'), (int)date('n'))) {
                    $err('Depreciated through ' . fdate($thru) . ' is after this month.', ['opening_through']);
                }
            }
            // the details
            if (mb_strlen($r['serial_no']) > 60) {
                $err('The serial / plate no. is longer than 60 characters.', ['serial_no']);
            }
            if ($r['vendor'] !== '') {
                $hit = $vendors[mb_strtolower($r['vendor'])] ?? [];
                if (!$hit) {
                    $err('No vendor is named ' . $r['vendor'] . ' on the Vendor list: write its name as on the list, or leave the vendor blank.', ['vendor']);
                } elseif (count($hit) > 1) {
                    $err('More than one vendor is named ' . $r['vendor'] . ': write the name of the one it was bought from as on the Vendor list.', ['vendor']);
                } else {
                    $r['vendor'] = (string)reset($hit);
                }
            }
            if (isset($r['class']) && $r['class'] !== '') {
                $cl = $classes[mb_strtolower($r['class'])] ?? null;
                if (!$cl) {
                    $err('"' . $r['class'] . '" is not on the Class List.', ['class']);
                } elseif (!$cl['active']) {
                    $err('The class ' . $cl['name'] . ' is inactive.', ['class']);
                } else {
                    $r['class'] = $cl['name'];
                }
            }
            // what the register will hold: the net book value, and what Run Depreciation charges next
            if (!$r['_errors'] && $cat && $cost !== null && $acq !== null && $life !== null && $method !== null) {
                $nbv = Dec::sub($cost, $accum, 2);
                $sum['cost'] = Dec::add($sum['cost'], $cost, 2);
                $sum['accumulated'] = Dec::add($sum['accumulated'], $accum, 2);
                $sum['nbv'] = Dec::add($sum['nbv'], $nbv, 2);
                $left = Dec::sub(Dec::sub($cost, $salvage, 2), $accum, 2);
                $from = max(Depreciation::idx($acq), $thru !== null ? Depreciation::idx($thru) + 1 : 0);
                [$fy, $fm] = Depreciation::idxToYm($from);
                $info = 'Net book value <strong>' . h(Dec::money($nbv)) . '</strong>';
                if (!Dec::isPos($accum) && $method !== 'units_of_production' && Depreciation::idx($acq) < Depreciation::idx($today)) {
                    $r['_notes'][] = 'No accumulated depreciation: Run Depreciation charges it from the month acquired, ' . date('M Y', strtotime($acq)) . '. Enter the depreciation recorded before this program, if any.';
                }
                if (!Dec::isPos($left)) {
                    $info .= '. Fully depreciated: its net book value is its salvage value.';
                } elseif ($method === 'units_of_production') {
                    $info .= '. Run Depreciation goes on from ' . h(date('M Y', mktime(0, 0, 0, $fm, 1, $fy))) . ', by the units entered each month.';
                } else {
                    $a = ['id' => 0, 'acquisition_date' => $acq, 'cost' => $cost, 'salvage_value' => $salvage, 'useful_life_years' => $life, 'method' => $method,
                        'db_multiplier' => $mult, 'total_units' => $units, 'basis_date' => null, 'basis_nbv' => null, 'basis_life_months' => null];
                    $next = min((float)Depreciation::rawMonthly($a, $from, null), (float)$left);
                    if ($next > 0.004) {
                        $info .= '. Run Depreciation goes on from ' . h(date('M Y', mktime(0, 0, 0, $fm, 1, $fy))) . ': ' . h(money($next)) . ' that month.';
                    } else {
                        // the life is over, the asset not fully depreciated: nothing more is charged on it
                        $info .= '. Its useful life ended before ' . h(date('M Y', mktime(0, 0, 0, $fm, 1, $fy))) . '.';
                        $r['_notes'][] = 'Its useful life ended before ' . date('M Y', mktime(0, 0, 0, $fm, 1, $fy)) . ', but ' . Dec::money($left)
                            . ' of it is not depreciated: Run Depreciation will not charge it. Correct the life or the accumulated depreciation if that is not right.';
                    }
                }
                $r['_info'] = $info;
            }
        }
        unset($r);
        // the same number twice in the file
        foreach ($noLines as $idx) {
            if (count($idx) > 1) {
                $lines = array_map(fn($i) => (int)$rows[$i]['_line'], $idx);
                foreach ($idx as $i) {
                    $rows[$i]['_errors'][] = 'The asset no. ' . $rows[$i]['asset_no'] . ' is on ' . count($idx) . ' lines (' . implode(', ', $lines) . '): correct or remove all but one.';
                    $rows[$i]['_cells'][count($rows[$i]['_errors']) - 1] = ['asset_no'];
                    $rows[$i]['_info'] = '';
                }
            }
        }
        foreach ($rows as $r) {
            if (!empty($r['_errors'])) {
                $sum['bad']++;
            }
        }
        if ($sum['bad']) {
            // the totals are those of the rows that will be uploaded once every row is ready
            $sum['cost'] = $sum['accumulated'] = $sum['nbv'] = '0.00';
            foreach ($rows as $r) {
                if (empty($r['_errors'])) {
                    $sum['cost'] = Dec::add($sum['cost'], CsvReview::amount($r['cost']) ?? '0', 2);
                    $sum['accumulated'] = Dec::add($sum['accumulated'], CsvReview::amount($r['opening_accum_dep']) ?? '0', 2);
                }
            }
            $sum['nbv'] = Dec::sub($sum['cost'], $sum['accumulated'], 2);
        }
        return [$rows, $sum, $general];
    }

    // ================================================================================== saving

    /**
     * Adds the checked assets to the register, every one or none, with their opening balances when chosen. Returns
     * [count, nos (the asset numbers), cost, accumulated, entries (opening balances posted), locations (added)].
     */
    public static function post(array $rows, array $opt, string $fileName, string $pageKey): array
    {
        @set_time_limit(600);
        $out = DB::tx(function () use ($rows, $opt, $fileName, $pageKey) {
            [$checked, $sum, $general] = self::check($rows, $opt);
            if ($general) {
                fail(implode(' ', $general));
            }
            if (!$checked) {
                fail('There is no asset to upload.');
            }
            if ($sum['bad']) {
                fail($sum['bad'] . ' row(s) have a problem: correct them or remove them, then upload.');
            }
            $entry = isset(self::ENTRY[$opt['entry'] ?? '']) ? (string)$opt['entry'] : 'opening';
            $cats = self::categories();
            $locIds = [];
            foreach (DB::all('SELECT id, name FROM asset_locations') as $l) {
                $locIds[mb_strtolower(trim((string)$l['name']))] = (int)$l['id'];
            }
            $vendorIds = [];
            foreach (DB::all('SELECT id, name FROM vendors') as $v) {
                $vendorIds[mb_strtolower(trim((string)$v['name']))] ??= (int)$v['id'];
            }
            $classIds = [];
            if (Classes::ready()) {
                foreach (Classes::all() as $id => $c) {
                    $classIds[mb_strtolower(trim((string)$c['name']))] = (int)$id;
                }
            }
            $taken = array_change_key_case(DB::pairs('SELECT asset_no, id FROM fixed_assets'), CASE_LOWER);
            foreach ($checked as $r) {
                if ($r['asset_no'] !== '') {
                    $taken[mb_strtolower($r['asset_no'])] = true;
                }
            }
            $src = 'Import Fixed Assets' . ($fileName !== '' ? ': ' . $fileName : '');
            $res = ['count' => 0, 'nos' => [], 'cost' => '0.00', 'accumulated' => '0.00', 'entries' => 0, 'locations' => [], 'ids' => []];
            foreach ($checked as $r) {
                $cat = $cats[mb_strtolower($r['category'])];
                $locId = null;
                if ($r['location'] !== '') {
                    $lk = mb_strtolower($r['location']);
                    if (!isset($locIds[$lk])) {
                        $locIds[$lk] = (int)DB::insert('asset_locations', ['name' => mb_substr($r['location'], 0, 120)]);
                        $res['locations'][] = $r['location'];
                    }
                    $locId = $locIds[$lk];
                }
                $no = $r['asset_no'];
                if ($no === '') {
                    // the next number of the register, past any number of the file or the register
                    for ($tries = 0; $tries < 5000; $tries++) {
                        $no = Seq::next('asset');
                        if (!isset($taken[mb_strtolower($no)])) {
                            break;
                        }
                    }
                    $taken[mb_strtolower($no)] = true;
                }
                $method = self::methodOf($r['method']) ?? 'straight_line';
                $cost = (string)CsvReview::amount($r['cost']);
                $salvage = CsvReview::amount($r['salvage_value']) ?? '0.00';
                $accum = CsvReview::amount($r['opening_accum_dep']) ?? '0.00';
                $classId = isset($r['class']) && $r['class'] !== '' ? ($classIds[mb_strtolower($r['class'])] ?? null) : null;
                $d = [
                    'asset_no' => $no, 'description' => mb_substr($r['description'], 0, 160), 'category_id' => (int)$cat['id'],
                    'location' => $r['location'] !== '' ? mb_substr($r['location'], 0, 120) : null, 'location_id' => $locId,
                    'class_id' => $classId, 'serial_no' => $r['serial_no'] !== '' ? mb_substr($r['serial_no'], 0, 60) : null,
                    'vendor_id' => $r['vendor'] !== '' ? ($vendorIds[mb_strtolower($r['vendor'])] ?? null) : null,
                    'acquisition_date' => $r['acquisition_date'], 'cost' => $cost, 'salvage_value' => $salvage,
                    'useful_life_years' => Dec::round($r['useful_life_years'], 2), 'method' => $method,
                    'db_multiplier' => Dec::round($r['db_multiplier'] !== '' ? $r['db_multiplier'] : '2', 2),
                    'total_units' => $method === 'units_of_production' && $r['total_units'] !== '' ? Dec::round($r['total_units'], 2) : null,
                    'unit_label' => $method === 'units_of_production' ? mb_substr($r['unit_label'] !== '' ? $r['unit_label'] : 'units', 0, 30) : ($r['unit_label'] !== '' ? mb_substr($r['unit_label'], 0, 30) : null),
                    'opening_accum_dep' => $accum, 'opening_through' => Dec::isPos($accum) && $r['opening_through'] !== '' ? $r['opening_through'] : null,
                    'notes' => $r['notes'] !== '' ? $r['notes'] : null,
                    // fully depreciated already: the net book value is the salvage value
                    'status' => Dec::cmp(Dec::sub($cost, $accum, 2), $salvage) <= 0 ? 'fully_depreciated' : 'active',
                ];
                if ($entry === 'opening') {
                    // the opening balance New asset makes for an existing asset: the cost, the accumulated depreciation, the
                    // net book value against Opening Balance Equity, on the day acquired
                    $lines = [
                        ['line_kind' => 'journal', 'account_id' => (int)$cat['asset_account_id'], 'amount' => (float)$cost, 'description' => 'Opening balance - ' . $d['description']],
                        ['line_kind' => 'journal', 'account_id' => Accts::get('opening_equity'), 'amount' => -(float)Dec::sub($cost, $accum, 2), 'description' => 'Opening balance'],
                    ];
                    if (Dec::isPos($accum)) {
                        $lines[] = ['line_kind' => 'journal', 'account_id' => (int)$cat['accum_dep_account_id'], 'amount' => -(float)$accum, 'description' => 'Opening accumulated depreciation'];
                    }
                    $d['acquisition_txn_id'] = Txn::save('opening_balance', ['txn_date' => $d['acquisition_date'], 'memo' => 'Opening balance of asset ' . $no]
                        + (Classes::ready() ? ['class_id' => $classId] : []), $lines, null, ['reason' => $src]);
                    $res['entries']++;
                }
                $id = (int)DB::insert('fixed_assets', $d);
                Audit::log('import_create', 'fa', 'asset', $id, $no . ' ' . $d['description'], ['snapshot' => $d, 'amount' => (float)$cost, 'page_key' => $pageKey,
                    'reason' => $src . ($entry === 'opening' ? ' (opening balance posted)' : ' (already in the general ledger)')]);
                $res['count']++;
                $res['nos'][] = $no;
                $res['ids'][] = ['type' => 'asset', 'id' => $id, 'name' => $no . ' ' . $d['description']];
                $res['cost'] = Dec::add($res['cost'], $cost, 2);
                $res['accumulated'] = Dec::add($res['accumulated'], $accum, 2);
            }
            // the next number of the register goes past the numbers of the file written as its own (FA-00031)
            $seq = DB::row("SELECT prefix, next_no, pad FROM sequences WHERE seq_key = 'asset'");
            if ($seq) {
                $max = 0;
                foreach ($checked as $r) {
                    if ($r['asset_no'] !== '' && preg_match('/^' . preg_quote((string)$seq['prefix'], '/') . '(\d+)$/i', $r['asset_no'], $m)) {
                        $max = max($max, (int)$m[1]);
                    }
                }
                if ($max >= (int)$seq['next_no']) {
                    DB::run("UPDATE sequences SET next_no = :n WHERE seq_key = 'asset'", ['n' => $max + 1]);
                }
            }
            Importer::logBatch('fixed_assets', $fileName !== '' ? $fileName : 'fixed_assets.csv', count($checked), $res['count'], 0, $res['ids'],
                [$res['count'] . ' fixed asset(s) added to the register from Fixed Asset Register > Import Fixed Assets'
                    . ($entry === 'opening' ? ', ' . $res['entries'] . ' opening balance(s) posted.' : ', already in the general ledger (no entry).')]);
            return $res;
        });
        unset($out['ids']);
        $out['cost'] = Dec::fix($out['cost']);
        $out['accumulated'] = Dec::fix($out['accumulated']);
        return $out;
    }

    // ================================================================================== the templates

    /** The header and the rows of the template */
    public static function templateRows(): array
    {
        $head = array_keys(self::cols());
        $data = [];
        foreach (self::samples() as $s) {
            $data[] = array_map(fn($k) => (string)($s[$k] ?? ''), $head);
        }
        return [$head, $data];
    }

    /**
     * The Excel template: the Import sheet (the column names, examples to write over or delete; the numbers and the
     * names typed as text), the Columns sheet (what each column holds, required or not) and the Lists sheet (the
     * categories with their usual method and life, the locations, the methods).
     */
    public static function templateWorkbook(): Xlsx
    {
        [$head, $data] = self::templateRows();
        $cols = self::cols();
        $help = [['Column', 'Heading on the page', 'What it holds', 'Required']];
        foreach ($cols as $k => $c) {
            $help[] = [$k, $c['label'], (string)($c['hint'] ?? ''), !empty($c['req']) ? 'Yes' : ''];
        }
        $lists = [['category', 'Asset Categories', 'Usual method', 'Usual life (years)']];
        $bold = [0];
        foreach (self::categories() as $c) {
            $lists[] = ['', (string)$c['name'], self::methodLabel((string)$c['default_method']), (float)$c['default_life_years']];
        }
        $lists[] = [];
        $bold[] = count($lists);
        $lists[] = ['method', 'Write one of these'];
        foreach (array_keys(self::METHODS) as $m) {
            $lists[] = ['', $m];
        }
        $lists[] = [];
        $bold[] = count($lists);
        $lists[] = ['location', 'Asset Locations (a new one is added to the list)'];
        foreach (DB::column('SELECT name FROM asset_locations WHERE is_active = 1 ORDER BY name') as $l) {
            $lists[] = ['', (string)$l];
        }
        $text = array_keys(array_intersect($head, ['asset_no', 'description', 'serial_no', 'notes']));
        return (new Xlsx())->sheet('Import', array_merge([$head], $data), [0], [], $text)->sheet('Columns', $help, [0])->sheet('Lists', $lists, $bold);
    }
}
