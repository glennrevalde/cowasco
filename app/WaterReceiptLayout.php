<?php
declare(strict_types=1);

/**
 * Water Billing receipts printed on a pre-printed form (version 46).
 *
 * Two receipts can be printed in two ways, chosen on Company, Security & Closing Date > Water Billing:
 *   - Printed:     the whole form is printed on plain paper (the frames, the titles, the labels and the entries), as
 *                  before;
 *   - Pre-Printed: only the entries are printed, each where the pre-printed form has room for it.
 * The receipts are the water bill / collection receipt (Collections, Payment History: two copies, the Cooperative's
 * and the Consumer's) and the official receipt (Generate Official Receipt). Since version 61 the water bill prints
 * Pre-Printed by default, on the cooperative's water bill form: a sheet of 8.5 x 8 inches with four forms of about
 * 4.25 x 4 inches, two receipts of two copies; each receipt prints on one row of 8.5 x 4 inches, the COWASSCO's copy
 * on the left and the Consumer's copy on the right, in black Arial Bold for a ribbon (dot-matrix) printer such as the
 * Epson LX-310.
 *
 * The layout of the pre-printed form is set on Water Billing > Setup > Receipt Layout Setup, as a passbook is on
 * Passbook Types: the paper, the top, right, bottom and left margins, and for each part of the receipt (the header, the
 * lines of charges, the totals) its origin and the entries it prints, each placed from that origin (Left, Top), with
 * its width, alignment, format and font size. Every measurement is in tups (1,440 tups = 1 inch, 567 = 1 cm). The
 * default layouts print each entry where the Printed receipt prints it (measured on it), so a pre-printed form of the
 * same design takes them as they are.
 *
 * The margins frame the printable area: nothing is printed in them. Left and Top of every part count from the top-left
 * corner of that area. The lines of charges print from Lines Top, one Interval apart, at most Max Lines: when a
 * receipt has more, the last line takes the rest together.
 */
final class WaterReceiptLayout
{
    public const KINDS = ['collection' => 'Water bill / collection receipt', 'official' => 'Official receipt'];
    public const TYPES = ['printed' => 'Printed', 'preprinted' => 'Pre-Printed'];
    public const TYPE_SETTING = ['collection' => 'water_collection_receipt_type', 'official' => 'water_official_receipt_type'];
    public const LAYOUT_SETTING = ['collection' => 'water_receipt_layout_collection', 'official' => 'water_receipt_layout_official'];
    public const SECTIONS = ['header' => 'Header', 'body' => 'Lines', 'footer' => 'Totals'];
    public const COPY_LABELS = ["Cooperative's Copy", "Consumer's Copy"];
    /** The most entries a part (header, lines, totals) keeps */
    public const MAX_ITEMS = 60;

    /** The entries each part can print: key => [label, kind]. Kinds: text, money, date. "text" may hold {key} of the others. */
    public const FIELDS = [
        'collection' => [
            'header' => [
                'account' => ['Account #', 'text'], 'name' => ["Concessionaire's name", 'text'], 'number' => ['Number (receipt no.)', 'text'],
                'address' => ['Address', 'text'], 'rate_code' => ['Rate code', 'text'],
                'prev_date' => ['Previous reading date', 'text'], 'pres_date' => ['Present reading date', 'text'], 'due_date' => ['Due date', 'text'],
                'charge_mode' => ['Charge mode', 'text'], 'disconnection' => ['Disconnection date', 'text'],
                'present' => ['Present reading', 'text'], 'previous' => ['Previous reading', 'text'], 'usage' => ['Usage (m3)', 'text'],
                'water_fee' => ['Water fee', 'money'], 'arrears' => ['Arrears', 'money'], 'text' => ['Text', 'text'],
            ],
            'body' => ['description' => ['Charge', 'text'], 'amount' => ['Amount', 'money'], 'text' => ['Text', 'text']],
            'footer' => [
                'paid_at' => ['Date - time of payment', 'text'], 'amount_due' => ['Total amount due', 'money'], 'words' => ['Amount in words', 'text'],
                'cash' => ['Cash tendered', 'money'], 'change' => ['Change', 'money'], 'cashier' => ['Cashier', 'text'],
                'copy' => ["Copy (Cooperative's / Consumer's)", 'text'], 'text' => ['Text', 'text'],
            ],
        ],
        'official' => [
            'header' => ['date' => ['Date', 'date'], 'name' => ['Customer name', 'text'], 'account' => ['Account #', 'text'], 'number' => ['Receipt no. (system)', 'text'],
                'text' => ['Text', 'text']],
            'body' => ['description' => ['Service / transaction', 'text'], 'amount' => ['Amount', 'money'], 'text' => ['Text', 'text']],
            'footer' => ['total_sales' => ['Total sales', 'money'], 'total_due' => ['Total due', 'money'], 'total_amount_due' => ['Total amount due', 'money'],
                'exempt_sales' => ['Exempt sales', 'money'], 'cash_mark' => ['Cash (check mark)', 'text'], 'cashier' => ['Cashier', 'text'], 'text' => ['Text', 'text']],
        ],
    ];

    public const FORMATS = [
        'date'  => ['m/d/Y' => '11/02/2026', 'n/j/y' => '11/2/26', 'm/d/y' => '11/02/26', 'M j, Y' => 'Nov 2, 2026', 'd-M-y' => '02-Nov-26'],
        'money' => ['comma' => '1,234.56', 'plain' => '1234.56', 'whole' => '1,235'],
    ];
    public const ZERO = ['' => 'blank', '-' => 'a dash', '0' => '0.00'];
    public const ALIGN = ['l' => 'Left', 'r' => 'Right', 'c' => 'Centre'];
    public const FONTS = ['sans_bold' => 'Arial Bold', 'mono_bold' => 'Dot matrix, bold (Courier New Bold)', 'mono' => 'Dot matrix (Courier New)', 'sans' => 'Arial'];
    public const CPI = [0 => 'As the font size', 10 => '10 (pica)', 12 => '12 (elite)', 15 => '15', 17 => '17 (condensed)', 20 => '20 (condensed elite)'];
    public const PAGE_SIZES = [
        '12240x5760'  => 'Water bill form 8.5 x 4 in (two copies side by side; two receipts on a sheet of 8.5 x 8 in)',
        '12240x15840' => 'Letter 8.5 x 11 in, portrait (the water bill before version 61: two copies, one above the other)',
        '12960x7920'  => 'Official receipt 9 x 5.5 in',
        '12240x7920'  => 'Half letter 8.5 x 5.5 in (one copy of the water bill)',
        '12474x5670'  => 'Former water bill form 22 x 10 cm (two copies side by side)',
        '6237x5670'   => 'Half of the former water bill form 11 x 10 cm (one copy)',
        '11906x16838' => 'A4 21 x 29.7 cm',
    ];
    /** The measurements of a layout: key => [label, min, max] (tups unless said) */
    public const MEASURES = [
        'page_width' => ['Paper width', 1440, 30000], 'page_height' => ['Paper height', 1440, 30000],
        'margin_top' => ['Top margin', 0, 7200], 'margin_right' => ['Right margin', 0, 7200], 'margin_bottom' => ['Bottom margin', 0, 7200], 'margin_left' => ['Left margin', 0, 7200],
        'header_top' => ['Header: Top', -14400, 30000], 'header_left' => ['Header: Left', -14400, 30000],
        'body_top' => ['Lines: Top', -14400, 30000], 'body_left' => ['Lines: Left', -14400, 30000], 'body_interval' => ['Lines: Interval', 50, 2000], 'max_lines' => ['Max Lines', 1, 40],
        'footer_top' => ['Totals: Top', -14400, 30000], 'footer_left' => ['Totals: Left', -14400, 30000],
        'copies' => ['Copies on the paper', 1, 2], 'copy_left' => ['Second copy: Left', 0, 30000], 'copy_top' => ['Second copy: Top', 0, 30000],
    ];

    // ================================================================================== the setting

    /**
     * Printed or Pre-Printed for a receipt (the company setting). The water bill / collection receipt is Pre-Printed
     * unless Printed is chosen (version 61); the official receipt Printed unless Pre-Printed is chosen.
     */
    public static function type(string $kind): string
    {
        $def = $kind === 'collection' ? 'preprinted' : 'printed';
        $v = Settings::get(self::TYPE_SETTING[$kind] ?? '', $def);
        return isset(self::TYPES[$v]) ? $v : $def;
    }

    /** A saved layout of the water bill that is one of its former defaults (as saved without a change) */
    private static function isFormerDefault(string $kind, array $clean): bool
    {
        return $kind === 'collection'
            && ($clean === self::clean('collection', self::formerCollectionLayout()) || $clean === self::clean('collection', self::letterCollectionLayout()));
    }

    /**
     * The saved layout of a receipt, or its default. A saved layout that is still a former default of the water bill
     * (22 x 10 cm before version 57, Letter bond paper before version 61: saved without a change) is the default of now.
     */
    public static function get(string $kind): array
    {
        $j = json_decode(Settings::get(self::LAYOUT_SETTING[$kind] ?? '', ''), true);
        if (!is_array($j) || !isset($j['setup'], $j['body'])) {
            return self::defaultLayout($kind);
        }
        $l = self::clean($kind, $j);
        return self::isFormerDefault($kind, $l) ? self::defaultLayout($kind) : $l;
    }

    public static function isCustom(string $kind): bool
    {
        $j = json_decode(Settings::get(self::LAYOUT_SETTING[$kind] ?? '', ''), true);
        if (!is_array($j) || !isset($j['setup'])) {
            return false;
        }
        return !(isset($j['body']) && self::isFormerDefault($kind, self::clean($kind, $j)));
    }

    public static function save(string $kind, array $layout, string $pageKey, string $reason = ''): void
    {
        if (!isset(self::KINDS[$kind])) {
            fail('Unknown receipt.');
        }
        $clean = self::clean($kind, $layout);
        $old = self::get($kind);
        Settings::set(self::LAYOUT_SETTING[$kind], json_encode($clean, JSON_UNESCAPED_UNICODE));
        Audit::log('edit', 'water', 'setting', null, 'Receipt layout: ' . self::KINDS[$kind], ['page_key' => $pageKey, 'before' => $old, 'after' => $clean] + ($reason !== '' ? ['reason' => $reason] : []));
    }

    public static function reset(string $kind, string $pageKey): void
    {
        $old = self::get($kind);
        Settings::set(self::LAYOUT_SETTING[$kind], '');
        Audit::log('edit', 'water', 'setting', null, 'Receipt layout: ' . self::KINDS[$kind], ['page_key' => $pageKey, 'before' => $old, 'reason' => 'Back to the default layout']);
    }

    // ================================================================================== the default layouts

    private static function it(string $f, int $x, int $y, int $w = 0, string $a = 'l', string $fmt = '', float $fs = 0, string $t = '', string $z = ''): array
    {
        return ['f' => $f, 'x' => $x, 'y' => $y, 'w' => $w, 'a' => $a, 'fmt' => $fmt, 'z' => $z, 't' => $t, 'fs' => $fs];
    }

    /**
     * The default layouts. The water bill / collection receipt (version 61): the cooperative's water bill form, one
     * row of the sheet, 8.5 x 4 inches; the COWASSCO's copy on the left and the Consumer's copy 6,026 tups (4.18 in)
     * to its right; each entry in the box of the form made for it, measured on the form (a scan at 200 dpi), in black
     * Arial Bold for a ribbon. The entries keep within 0.25 in and 8.25 in of the row: the 8 inches an Epson LX-310
     * prints across. The form has no box for the charges' names, the cash or the change: WATER FEE, ARREARS,
     * CASH TENDERED and CHANGE are printed as text beside their amounts. The official receipt is 9 x 5.5 inches.
     */
    public static function defaultLayout(string $kind): array
    {
        $it = [self::class, 'it'];
        if ($kind === 'official') {
            return [
                'setup' => ['page_width' => 12960, 'page_height' => 7920, 'margin_top' => 0, 'margin_right' => 0, 'margin_bottom' => 0, 'margin_left' => 0,
                    'header_top' => 0, 'header_left' => 0, 'body_top' => 2660, 'body_left' => 0, 'body_interval' => 265, 'max_lines' => 11,
                    'footer_top' => 0, 'footer_left' => 0, 'copies' => 1, 'copy_left' => 0, 'copy_top' => 0, 'font' => 'mono', 'cpi' => 0, 'font_size_pt' => '6.0'],
                'header' => [$it('date', 8034, 1173, 1237, 'c', 'm/d/Y'), $it('name', 2459, 1480, 0, 'l', '', 5.5)],
                'body' => [$it('description', 1415, 0, 6714, 'c', '', 5.5), $it('amount', 8128, 0, 1331, 'r', 'comma', 5.5)],
                'footer' => [$it('total_sales', 9558, 1973, 1902, 'r', 'comma'), $it('total_due', 9558, 2750, 1902, 'r', 'comma'),
                    $it('total_amount_due', 9558, 3528, 1902, 'r', 'comma'), $it('exempt_sales', 9558, 4305, 1902, 'r', 'comma')],
            ];
        }
        // the water bill form: Account # / Concessionaire's Name / Number, Address, Rate Code; the dates on the left of
        // Date / Meter Reading (Previous Rdng, Present Rdng, Due Date, Disconnection: the form's Penalty Date stays
        // blank, a penalty is entered by hand); Present / Previous / Usage; the charges in the box under them (the water
        // fee, the arrears, then at most two lines of the other charges); Date - Time of Payment, Received by (the
        // cashier), Total Amount Due; Amt in Words; the cash and the change in the free space beside the note
        return [
            'setup' => ['page_width' => 12240, 'page_height' => 5760, 'margin_top' => 0, 'margin_right' => 0, 'margin_bottom' => 0, 'margin_left' => 0,
                'header_top' => 0, 'header_left' => 0, 'body_top' => 3023, 'body_left' => 0, 'body_interval' => 202, 'max_lines' => 2,
                'footer_top' => 0, 'footer_left' => 0, 'copies' => 2, 'copy_left' => 6026, 'copy_top' => 0, 'font' => 'sans_bold', 'cpi' => 0, 'font_size_pt' => '9.0'],
            'header' => [
                $it('account', 274, 1356, 1080, 'c', '', 10), $it('name', 1440, 1356, 2772, 'l', '', 10), $it('number', 4262, 1386, 1588, 'r', '', 8),
                $it('address', 1440, 1637, 4410, 'l', '', 9), $it('rate_code', 1440, 1813, 0, 'l', '', 10),
                $it('prev_date', 1152, 2314, 1238, 'l', '', 9), $it('pres_date', 1152, 2555, 1238, 'l', '', 9), $it('due_date', 1152, 2782, 1238, 'l', '', 9),
                $it('disconnection', 1152, 3254, 1238, 'l', '', 9),
                $it('present', 2448, 2281, 1152, 'c', '', 11), $it('previous', 3629, 2281, 1152, 'c', '', 11), $it('usage', 4810, 2281, 1116, 'c', '', 11),
                $it('text', 2534, 2620, 2016, 'l', '', 9, 'WATER FEE'), $it('water_fee', 4608, 2620, 1242, 'r', 'comma', 9, '', '0'),
                $it('text', 2534, 2822, 2016, 'l', '', 9, 'ARREARS'), $it('arrears', 4608, 2822, 1242, 'r', 'comma', 9, '', '0'),
            ],
            'body' => [$it('description', 2534, 0, 2016, 'l', '', 9), $it('amount', 4608, 0, 1242, 'r', 'comma', 9)],
            'footer' => [
                $it('paid_at', 365, 3527, 2061, 'l', '', 9), $it('cashier', 2462, 3539, 1714, 'c', '', 8), $it('amount_due', 4248, 3479, 1602, 'r', 'comma', 12),
                $it('words', 1138, 4019, 4712, 'l', '', 8.5),
                $it('text', 3384, 4246, 0, 'l', '', 8.5, 'CASH TENDERED'), $it('cash', 4608, 4246, 1242, 'r', 'comma', 8.5, '', '0'),
                $it('text', 3384, 4433, 0, 'l', '', 8.5, 'CHANGE'), $it('change', 4608, 4433, 1242, 'r', 'comma', 8.5, '', '0'),
            ],
        ];
    }

    /**
     * The default of the water bill from version 57 to 60: Letter bond paper, portrait, the Cooperative's copy on the
     * upper half and the Consumer's copy 5.5 in (7,920 tups) below it, each entry where the plain-paper receipt prints
     * it. A layout saved as it was is read as the default of now; "Letter" on Paper size still sets the paper.
     */
    public static function letterCollectionLayout(): array
    {
        $it = [self::class, 'it'];
        return [
            'setup' => ['page_width' => 12240, 'page_height' => 15840, 'margin_top' => 0, 'margin_right' => 0, 'margin_bottom' => 0, 'margin_left' => 0,
                'header_top' => 0, 'header_left' => 0, 'body_top' => 4244, 'body_left' => 0, 'body_interval' => 288, 'max_lines' => 3,
                'footer_top' => 0, 'footer_left' => 0, 'copies' => 2, 'copy_left' => 0, 'copy_top' => 7920, 'font' => 'mono_bold', 'cpi' => 0, 'font_size_pt' => '11.0'],
            'header' => [
                $it('account', 764, 1994), $it('name', 2574, 1994, 5312, 'l', '', 12), $it('number', 8102, 1994, 0, 'l', '', 10),
                $it('address', 1633, 2517), $it('rate_code', 9116, 2517),
                $it('prev_date', 3072, 3244, 1440, 'r', '', 10.5), $it('pres_date', 3072, 3604, 1440, 'r', '', 10.5), $it('due_date', 3072, 3964, 1440, 'r', '', 10.5),
                $it('charge_mode', 3072, 4324, 1440, 'r', '', 10.5), $it('disconnection', 3072, 4684, 1440, 'r', '', 10.5),
                $it('present', 4728, 3146, 2115, 'c', '', 12), $it('previous', 7059, 3146, 2100, 'c', '', 12), $it('usage', 9376, 3146, 2100, 'c', '', 12),
                $it('water_fee', 10036, 3668, 1440, 'r', 'comma', 10.5), $it('arrears', 10036, 3956, 1440, 'r', 'comma', 10.5),
            ],
            'body' => [$it('description', 4728, 0, 0, 'l', '', 10), $it('amount', 10036, 0, 1440, 'r', 'comma', 10.5)],
            'footer' => [
                $it('paid_at', 764, 5156), $it('amount_due', 8102, 5156, 3374, 'r', 'comma', 13), $it('words', 2390, 5999, 0, 'l', '', 10),
                $it('cash', 3938, 6409, 2368, 'c', 'comma'), $it('amount_due', 6523, 6409, 2368, 'c', 'comma'), $it('change', 9108, 6409, 2368, 'c', 'comma'),
            ],
        ];
    }

    /**
     * The default of the water bill before version 57: the former form of 22 x 10 cm, the Cooperative's copy on the
     * left and the Consumer's copy 6,322 tups to its right. A layout saved as it was is read as the default of now.
     */
    public static function formerCollectionLayout(): array
    {
        $it = [self::class, 'it'];
        return [
            'setup' => ['page_width' => 12474, 'page_height' => 5670, 'margin_top' => 0, 'margin_right' => 0, 'margin_bottom' => 0, 'margin_left' => 0,
                'header_top' => 0, 'header_left' => 0, 'body_top' => 3406, 'body_left' => 0, 'body_interval' => 139, 'max_lines' => 2,
                'footer_top' => 0, 'footer_left' => 0, 'copies' => 2, 'copy_left' => 6322, 'copy_top' => 0, 'font' => 'mono', 'cpi' => 0, 'font_size_pt' => '6.4'],
            'header' => [
                $it('account', 241, 1452, 1134, 'c'), $it('name', 1458, 1452, 3260, 'l', '', 6.9), $it('number', 4822, 1458, 992, 'r', '', 6.0),
                $it('address', 2297, 1656), $it('rate_code', 2297, 1848),
                $it('prev_date', 1159, 2449, 1196, 'c', '', 6.1), $it('pres_date', 1159, 2664, 1196, 'c', '', 6.1), $it('due_date', 1159, 2880, 1196, 'c', '', 6.1),
                $it('charge_mode', 1159, 3096, 1196, 'c', '', 6.1), $it('disconnection', 1159, 3312, 1196, 'c', '', 6.1),
                $it('present', 2410, 2399, 1191, 'c'), $it('previous', 3616, 2399, 1176, 'c'), $it('usage', 4807, 2399, 1119, 'c'),
                $it('water_fee', 5087, 2589, 794, 'r', 'comma', 6.1), $it('arrears', 5087, 3267, 794, 'r', 'comma', 5.4),
            ],
            'body' => [$it('description', 2484, 0, 0, 'l', '', 5.4), $it('amount', 5087, 0, 794, 'r', 'comma', 5.4)],
            'footer' => [
                $it('paid_at', 281, 3607, 2075, 'l', '', 5.8), $it('amount_due', 4208, 3607, 1663, 'r', 'comma', 5.8), $it('words', 1426, 4112, 4440, 'l', '', 5.2),
                $it('cash', 1999, 4304, 1287, 'c', 'comma'), $it('amount_due', 3286, 4304, 1287, 'c', 'comma'), $it('change', 4573, 4304, 1287, 'c', 'comma'),
            ],
        ];
    }

    /** A layout as saved: only the entries of its receipt and part, every value within its range */
    public static function clean(string $kind, array $j): array
    {
        $def = self::defaultLayout($kind);
        $in = (array)($j['setup'] ?? []);
        $setup = [];
        foreach (self::MEASURES as $k => [$label, $lo, $hi]) {
            $v = isset($in[$k]) && is_numeric($in[$k]) ? (int)round((float)$in[$k]) : (int)$def['setup'][$k];
            $setup[$k] = max($lo, min($hi, $v));
        }
        $setup['font'] = isset(self::FONTS[$in['font'] ?? '']) ? (string)$in['font'] : $def['setup']['font'];
        $setup['cpi'] = isset(self::CPI[(int)($in['cpi'] ?? -1)]) ? (int)$in['cpi'] : (int)$def['setup']['cpi'];
        $fs = (float)str_replace(',', '.', (string)($in['font_size_pt'] ?? $def['setup']['font_size_pt']));
        $setup['font_size_pt'] = number_format($fs >= 4 && $fs <= 20 ? $fs : (float)$def['setup']['font_size_pt'], 1, '.', '');
        $out = ['setup' => $setup];
        foreach (array_keys(self::SECTIONS) as $sec) {
            $out[$sec] = [];
            foreach ((array)($j[$sec] ?? []) as $item) {
                if (!is_array($item)) {
                    continue;
                }
                if (count($out[$sec]) >= self::MAX_ITEMS) {
                    break;   // a form has far fewer entries; the layout stays well inside its setting
                }
                $f = (string)($item['f'] ?? '');
                if (!isset(self::FIELDS[$kind][$sec][$f])) {
                    continue;
                }
                $k = self::FIELDS[$kind][$sec][$f][1];
                $fmt = (string)($item['fmt'] ?? '');
                if (!isset(self::FORMATS[$k][$fmt])) {
                    $fmt = isset(self::FORMATS[$k]) ? (string)array_key_first(self::FORMATS[$k]) : '';
                }
                $fsz = (float)($item['fs'] ?? 0);
                $out[$sec][] = ['f' => $f, 'x' => max(-14400, min(30000, (int)($item['x'] ?? 0))), 'y' => max(-14400, min(30000, (int)($item['y'] ?? 0))),
                    'w' => max(0, min(30000, (int)($item['w'] ?? 0))), 'a' => isset(self::ALIGN[$item['a'] ?? '']) ? (string)$item['a'] : 'l', 'fmt' => $fmt,
                    'z' => $k === 'money' && isset(self::ZERO[(string)($item['z'] ?? '')]) ? (string)($item['z'] ?? '') : '', 't' => mb_substr((string)($item['t'] ?? ''), 0, 160),
                    'fs' => $fsz >= 4 && $fsz <= 20 ? round($fsz, 1) : 0];
            }
        }
        return $out;
    }

    /** Problems of a layout the user should see (nothing is refused for them) */
    public static function warnings(string $kind, array $l): array
    {
        $s = $l['setup'];
        $out = [];
        if ($s['margin_left'] + $s['margin_right'] >= $s['page_width'] || $s['margin_top'] + $s['margin_bottom'] >= $s['page_height']) {
            $out[] = 'The margins leave no room to print on.';
        }
        if (!$l['body']) {
            $out[] = 'The lines print nothing: the charges of a receipt will not come out.';
        }
        if ($s['copies'] === 2 && $s['copy_left'] === 0 && $s['copy_top'] === 0) {
            $out[] = 'The second copy prints over the first one: set its Left or Top.';
        }
        if ($kind === 'collection' && $s['page_width'] === 12474 && $s['page_height'] === 5670) {
            $out[] = 'This layout is for the former 22 x 10 cm form. "Back to the default layout" prints on the water bill form, 8.5 x 4 in, the two copies side by side.';
        }
        if ($kind === 'collection' && $s['page_width'] === 12240 && $s['page_height'] === 15840) {
            $out[] = 'This layout is for Letter bond paper (the water bill before version 61). "Back to the default layout" prints on the water bill form, 8.5 x 4 in, the two copies side by side.';
        }
        return $out;
    }

    // ================================================================================== values

    /** Sample entries to show a layout and to print a test page */
    public static function sample(string $kind): array
    {
        if ($kind === 'official') {
            return ['values' => ['date' => date('Y-m-d'), 'name' => 'SANTOS, MARIA', 'account' => '50012', 'number' => 'COL-20261102-104803-2AEB',
                    'total_sales' => '1924.00', 'total_due' => '1924.00', 'total_amount_due' => '1924.00', 'exempt_sales' => '1924.00', 'cash_mark' => '✓', 'cashier' => 'Reyes, Ana'],
                'lines' => [['description' => 'CONNECTION FEE', 'amount' => '250.00'], ['description' => 'WATER BILL', 'amount' => '1599.00'],
                    ['description' => 'PENALTY', 'amount' => '50.00'], ['description' => 'COMPROMISE', 'amount' => '25.00']]];
        }
        return ['values' => ['account' => '50012', 'name' => 'SANTOS, MARIA', 'number' => 'COL-20261102-104803-2AEB', 'address' => 'PUROK 3, POBLACION, CORDOVA, CEBU',
                'rate_code' => 'A', 'prev_date' => '01-SEP-26', 'pres_date' => '01-OCT-26', 'due_date' => '16-OCT-26', 'charge_mode' => 'MANUAL', 'disconnection' => '',
                'present' => '251', 'previous' => '0', 'usage' => '251', 'water_fee' => '1599.00', 'arrears' => '0',
                'paid_at' => date('n/j/Y') . ' 10:48:03 AM', 'amount_due' => '1924.00', 'words' => 'ONE THOUSAND NINE HUNDRED TWENTY FOUR PESOS AND NO CENTAVOS',
                'cash' => '1950.00', 'change' => '26.00', 'cashier' => 'Reyes, Ana'],
            'lines' => [['description' => 'CONNECTION FEE', 'amount' => '250.00'], ['description' => 'PENALTY', 'amount' => '50.00'], ['description' => 'COMPROMISE', 'amount' => '25.00']]];
    }

    /** A money string as shown on the receipts ("1,599.00") back to a number string */
    public static function num($v): string
    {
        $s = trim(str_replace([',', '₱', ' '], '', (string)$v));
        return is_numeric($s) ? $s : '0';
    }

    /** The entries of a collection receipt (cr_fetch_receipt()['layout']) */
    public static function collectionValues(array $layout, string $cashier = ''): array
    {
        $vals = ['account' => (string)($layout['account_number'] ?? ''), 'name' => (string)($layout['concessionaire_name'] ?? ''), 'number' => (string)($layout['receipt_number'] ?? ''),
            'address' => (string)($layout['address'] ?? ''), 'rate_code' => (string)($layout['rate_code'] ?? ''), 'prev_date' => (string)($layout['previous_reading_date'] ?? ''),
            'pres_date' => (string)($layout['present_reading_date'] ?? ''), 'due_date' => (string)($layout['due_date'] ?? ''), 'charge_mode' => (string)($layout['charge_mode'] ?? ''),
            'disconnection' => (string)($layout['disconnection_date'] ?? ''), 'present' => (string)($layout['present_reading'] ?? ''), 'previous' => (string)($layout['previous_reading'] ?? ''),
            'usage' => (string)($layout['usage'] ?? ''), 'water_fee' => self::num($layout['water_fee'] ?? ''), 'arrears' => self::num($layout['arrears'] ?? ''),
            'paid_at' => (string)($layout['date_time_of_payment'] ?? ''), 'amount_due' => self::num($layout['amount_due'] ?? ''), 'words' => (string)($layout['amount_in_words'] ?? ''),
            'cash' => self::num($layout['cash'] ?? ''), 'change' => self::num($layout['change'] ?? ''), 'cashier' => $cashier];
        $lines = [];
        foreach ((array)($layout['other_fee_items'] ?? []) as $fee) {
            $lines[] = ['description' => (string)($fee['description'] ?? ''), 'amount' => self::num($fee['amount'] ?? '')];
        }
        return ['values' => $vals, 'lines' => $lines];
    }

    /** A value as printed by an entry of the layout */
    public static function format(string $kind, string $sec, array $item, array $vals): string
    {
        $f = (string)$item['f'];
        if ($f === 'text') {
            $rep = [];
            foreach (self::FIELDS[$kind][$sec] as $k => [$label, $kd]) {
                if ($k !== 'text') {
                    $rep['{' . $k . '}'] = self::format($kind, $sec, ['f' => $k, 'fmt' => isset(self::FORMATS[$kd]) ? (string)array_key_first(self::FORMATS[$kd]) : '', 'z' => ''], $vals);
                }
            }
            return strtr((string)($item['t'] ?? ''), $rep);
        }
        $k = self::FIELDS[$kind][$sec][$f][1] ?? 'text';
        $raw = $vals[$f] ?? '';
        $fmt = (string)($item['fmt'] ?? '');
        if ($k === 'date') {
            $d = substr((string)$raw, 0, 10);
            return $d !== '' && valid_date($d) ? date(isset(self::FORMATS['date'][$fmt]) ? $fmt : 'm/d/Y', strtotime($d)) : (string)$raw;
        }
        if ($k === 'money') {
            $s = self::num($raw);
            if ($raw === '' || $raw === null) {
                return '';
            }
            if (abs((float)$s) < 0.005) {
                return ['-' => '-', '0' => $fmt === 'whole' ? '0' : '0.00'][(string)($item['z'] ?? '')] ?? '';
            }
            $n = round((float)$s, 2);
            $t = match ($fmt) {
                'plain' => number_format(abs($n), 2, '.', ''),
                'whole' => number_format(abs($n), 0),
                default => number_format(abs($n), 2),
            };
            return ($n < 0 ? '-' : '') . $t;
        }
        return (string)$raw;
    }

    /** The lines that fit: more than Max Lines leaves the last one with the rest of them together */
    public static function fitLines(array $lines, int $max, string $restLabel): array
    {
        $max = max(1, $max);
        if (count($lines) <= $max) {
            foreach ($lines as $i => &$l) {
                $l['_src'] = [$i];
            }
            return $lines;
        }
        $keep = array_slice($lines, 0, $max - 1);
        foreach ($keep as $i => &$k) {
            $k['_src'] = [$i];
        }
        unset($k);
        $sum = '0';
        $src = [];
        foreach (array_slice($lines, $max - 1, null, true) as $i => $l) {
            $sum = Dec::add($sum, self::num($l['amount'] ?? '0'), 2);
            $src[] = $i;
        }
        $keep[] = ['description' => $restLabel, 'amount' => $sum, '_src' => $src];
        return $keep;
    }

    // ================================================================================== printing

    private static function inch(int $tw): string
    {
        return rtrim(rtrim(number_format($tw / 1440, 4, '.', ''), '0'), '.') . 'in';
    }

    /** The horizontal scale of the characters for the characters per inch (condensed print), as on a passbook */
    public static function squeeze(array $setup, float $fs): float
    {
        $cpi = (int)($setup['cpi'] ?? 0);
        if ($cpi <= 0 || $fs <= 0) {
            return 1.0;
        }
        $natural = (str_starts_with((string)($setup['font'] ?? 'mono'), 'sans') ? 129.5 : 120) / $fs;
        return round(min(2.0, max(0.3, $natural / $cpi)), 4);
    }

    /**
     * The widths of the characters of Arial and Arial Bold, in thousandths of the font size (the same as Helvetica's,
     * which Arial matches), one for each character of SANS_CHARS; Courier New is 600 for every character. A character
     * not listed counts as a capital.
     */
    private const SANS_CHARS = ' !"#$%&\'()*+,-./0123456789:;?@ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz';
    private const SANS_W = '278 278 355 556 556 889 667 191 333 333 389 584 278 333 278 278 556 556 556 556 556 556 556 556 556 556 278 278 556 1015 667 667 722 722 667 611 778 722 278 500 667 556 833 722 778 667 778 722 667 611 722 667 944 667 667 611 556 556 500 556 556 278 556 556 222 222 500 222 833 556 556 556 556 333 500 278 556 500 722 500 500 500';
    private const SANS_BOLD_W = '278 333 474 556 556 889 722 238 333 333 389 584 278 333 278 278 556 556 556 556 556 556 556 556 556 556 333 333 611 975 722 722 722 722 667 611 778 722 278 556 722 611 833 722 778 667 778 722 667 611 722 667 944 667 667 611 556 611 556 611 556 333 611 611 278 278 556 278 889 611 611 611 611 389 556 333 611 556 778 556 556 500';

    /** The width of a text as printed in a font, in points, before any squeeze */
    public static function textWidth(string $font, float $fs, string $text): float
    {
        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (!str_starts_with($font, 'sans')) {
            return count($chars) * 0.6 * $fs;
        }
        static $tables = [];
        if (!isset($tables[$font])) {
            $tables[$font] = array_combine(str_split(self::SANS_CHARS), array_map('intval', explode(' ', $font === 'sans_bold' ? self::SANS_BOLD_W : self::SANS_W)));
        }
        $t = $tables[$font];
        $sum = 0;
        foreach ($chars as $ch) {
            $sum += $t[$ch] ?? ($font === 'sans_bold' ? 722 : 667);
        }
        return $sum * $fs / 1000;
    }

    private static function place(string $kind, array $l, string $sec, array $item, array $vals, int $x0, int $y0, array $data): string
    {
        $v = self::format($kind, $sec, $item, $vals);
        $s = $l['setup'];
        $fs = (float)$item['fs'] > 0 ? (float)$item['fs'] : (float)$s['font_size_pt'];
        $style = 'left:' . self::inch($x0 + (int)$item['x']) . ';top:' . self::inch($y0 + (int)$item['y']);
        if ((int)$item['w'] > 0) {
            $style .= ';width:' . self::inch((int)$item['w']) . ';text-align:' . ['l' => 'left', 'r' => 'right', 'c' => 'center'][$item['a']];
        }
        if ((float)$item['fs'] > 0) {
            $style .= ';font-size:' . $fs . 'pt';
        }
        $k = self::squeeze($s, $fs);
        // an entry with a Width never prints past it (version 61): a longer value is condensed to fit, from its Left, so
        // it does not run into the next box of the form or the other copy
        $fitted = false;
        if ((int)$item['w'] > 0 && $v !== '') {
            $natural = self::textWidth((string)$s['font'], $fs, $v);   // points, as the font draws it
            $have = (int)$item['w'] / 20;                                // points (20 tups a point)
            if ($natural * $k > $have + 0.25) {
                $k = round(max(0.35, $have / $natural), 4);
                $style = 'left:' . self::inch($x0 + (int)$item['x']) . ';top:' . self::inch($y0 + (int)$item['y'])
                    . ';width:' . rtrim(rtrim(number_format($natural / 72, 4, '.', ''), '0'), '.') . 'in;text-align:left'
                    . ((float)$item['fs'] > 0 ? ';font-size:' . $fs . 'pt' : '');
                $fitted = true;
            }
        }
        if ($k !== 1.0) {
            $style .= ';transform:scaleX(' . rtrim(rtrim(number_format($k, 4, '.', ''), '0'), '.') . ');transform-origin:'
                . (!$fitted && (int)$item['w'] > 0 && $item['a'] === 'r' ? 'right' : (!$fitted && (int)$item['w'] > 0 && $item['a'] === 'c' ? 'center' : 'left')) . ' top';
        }
        $kd = self::FIELDS[$kind][$sec][$item['f']][1] ?? 'text';
        $attrs = ' data-f="' . h((string)$item['f']) . '" data-kind="' . h($kd) . '" data-fmt="' . h((string)$item['fmt']) . '" data-z="' . h((string)$item['z']) . '"' . ($fitted ? ' data-fit="1"' : '');
        foreach ($data as $dk => $dv) {
            $attrs .= ' data-' . $dk . '="' . h((string)$dv) . '"';
        }
        return '<div class="wrl-f"' . $attrs . ' style="' . $style . '">' . h($v) . '</div>';
    }

    /**
     * The pre-printed receipt: the paper with only the entries on it. $vals are the entries of the header and the
     * totals, $lines the lines of charges ([description, amount]). Every entry carries data-f (its field), data-kind,
     * data-fmt, data-z and, on a line, data-line (and data-src: the lines it stands for), so a page can change it.
     */
    public static function render(string $kind, array $l, array $vals, array $lines, string $restLabel = 'OTHER CHARGES'): string
    {
        $s = $l['setup'];
        $area = 'left:' . self::inch($s['margin_left']) . ';top:' . self::inch($s['margin_top'])
            . ';width:' . self::inch(max(0, $s['page_width'] - $s['margin_left'] - $s['margin_right'])) . ';height:' . self::inch(max(0, $s['page_height'] - $s['margin_top'] - $s['margin_bottom']));
        $html = '<div class="wrl-page' . (str_starts_with((string)$s['font'], 'sans') ? ' wrl-sans' : '') . (in_array($s['font'], ['mono_bold', 'sans_bold'], true) ? ' wrl-bold' : '') . '" data-wrl="' . h($kind) . '" style="width:' . self::inch($s['page_width']) . ';height:' . self::inch($s['page_height'])
            . ';font-size:' . (float)$s['font_size_pt'] . 'pt"><div class="wrl-area" style="' . $area . '">';
        $fit = self::fitLines($lines, (int)$s['max_lines'], $restLabel);
        for ($c = 0; $c < ($kind === 'collection' ? (int)$s['copies'] : 1); $c++) {
            $dx = $c * (int)$s['copy_left'];
            $dy = $c * (int)$s['copy_top'];
            $v = ['copy' => self::COPY_LABELS[$c] ?? ''] + $vals;
            foreach ($l['header'] as $it) {
                $html .= self::place($kind, $l, 'header', $it, $v, $dx + (int)$s['header_left'], $dy + (int)$s['header_top'], ['copy' => $c]);
            }
            foreach ($fit as $i => $line) {
                foreach ($l['body'] as $it) {
                    $html .= self::place($kind, $l, 'body', $it, $line + $v, $dx + (int)$s['body_left'], $dy + (int)$s['body_top'] + $i * (int)$s['body_interval'],
                        ['copy' => $c, 'line' => $i, 'src' => implode(',', $line['_src'] ?? [$i])]);
                }
            }
            foreach ($l['footer'] as $it) {
                $html .= self::place($kind, $l, 'footer', $it, $v, $dx + (int)$s['footer_left'], $dy + (int)$s['footer_top'], ['copy' => $c]);
            }
        }
        return $html . '</div></div>';
    }

    /**
     * The style of a pre-printed receipt page (screen and print). The water bill form (8.5 x 4 in) is wider than it is
     * tall: a page of that size is printed Landscape by the browser, and "portrait" with it would turn the form's paper
     * on its side (4 x 8.5 in). The form goes through the printer with its 8.5 inches across, so the water bill page
     * names no size (version 61): it prints Portrait, the browser's default, on the paper set on the printer (the
     * "Water bill form" of 8.5 x 4 in on the Epson LX-310; on Letter paper, at the top of the sheet), at full size.
     */
    public static function css(array $l, bool $printOnly = false, string $kind = ''): string
    {
        $s = $l['setup'];
        $size = $kind === 'collection' && $s['page_width'] > $s['page_height'] ? '' : 'size:' . self::inch($s['page_width']) . ' ' . self::inch($s['page_height']) . ';';
        $css = '.wrl-page{position:relative;background:#fff;color:#000;overflow:hidden;font-family:"Courier New",Courier,monospace;line-height:1.15;box-sizing:border-box;print-color-adjust:exact;-webkit-print-color-adjust:exact}'
            . '.wrl-page.wrl-sans{font-family:Arial,Helvetica,"Liberation Sans",sans-serif}'
            . '.wrl-page.wrl-bold{font-weight:700}'
            . '.wrl-area{position:absolute;overflow:hidden}'
            . '.wrl-f{position:absolute;white-space:nowrap;color:#000}'
            . '@media screen{.wrl-page{box-shadow:0 10px 28px rgba(15,23,42,.16);outline:1px dashed #cbd5e1;outline-offset:-1px}.wrl-area{outline:1px dotted #e2e8f0}}'
            . '@page{' . $size . 'margin:0}';
        return $css;
    }

    /** The JSON a page's script needs to show and change the entries as the editor of a receipt changes them */
    public static function formatsJson(): string
    {
        return json_encode(['formats' => self::FORMATS, 'zero' => self::ZERO], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);
    }
}
