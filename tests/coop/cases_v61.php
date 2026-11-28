<?php
declare(strict_types=1);

/**
 * The request of ADDITIONAL_MODULE_FOR_WATER_COOP_SYSTEMS_v25.xlsx (version 61), Sheet2 M12:M19, with the scan of the
 * cooperative's pre-printed water bill form on the left and the print preview of the collection receipt on the right:
 *  "please adjust the format of the printing of the Print Receipt using the size on the left side, the printable side
 *   of one is about 4.25" by 4" the details of the printing should be fitted on this size and make two copies of the
 *   same print, because the one side is the customers copy and the other one is the company copy. Do not put header
 *   and footer on the printing, print right away using the printer model Epson LX-310. Please make your new report the
 *   new Print Receipt default printing, replace the old one. Please fit the report you create to the pre printed form"
 * and, in the chat: the text black, its size and style visible with a ribbon; the sheet is 8.5 x 8 in, four forms in
 * all; one collection prints two receipts side by side, fitted on the scanned form.
 *
 * The boxes of the form below were measured on the scan (200 dpi): pixels of the COWASSCO's copy (the left one), the
 * row of the sheet starting 3 px below the top of the scan. The page itself is checked over HTTP
 * (tests/water/e2e_http.php) and in the browser over the scan (docs/TEST_EVIDENCE.md).
 */

/** A box of the form in tups of the row: [left, top, right, bottom] from pixels of the scan */
function v61Box(float $x0, float $y0, float $x1, float $y1): array
{
    return [$x0 * 7.2, ($y0 - 3) * 7.2, $x1 * 7.2, ($y1 - 3) * 7.2];
}

/** Where each entry of the default layout must print: the box of the form made for it */
function v61Regions(): array
{
    $charges = v61Box(338, 366, 823, 482);
    $money = v61Box(225, 590, 823, 700);
    return [
        'account' => v61Box(36, 178, 190, 236), 'name' => v61Box(191, 178, 590, 236), 'number' => v61Box(585, 178, 823, 236),
        'address' => v61Box(191, 229, 823, 262), 'rate_code' => v61Box(191, 258, 823, 287),
        'prev_date' => v61Box(150, 322, 337, 355), 'pres_date' => v61Box(150, 355, 337, 388), 'due_date' => v61Box(150, 388, 337, 420),
        'disconnection' => v61Box(150, 453, 337, 482),
        'present' => v61Box(338, 313, 501, 364), 'previous' => v61Box(502, 313, 665, 364), 'usage' => v61Box(666, 313, 825, 364),
        'water_fee' => $charges, 'arrears' => $charges, 'description' => $charges, 'amount' => $charges,
        'text:WATER FEE' => $charges, 'text:ARREARS' => $charges,
        'paid_at' => v61Box(36, 483, 337, 528), 'cashier' => v61Box(338, 483, 583, 528), 'amount_due' => v61Box(584, 483, 823, 528),
        'words' => v61Box(150, 555, 823, 595),
        'text:CASH TENDERED' => $money, 'cash' => $money, 'text:CHANGE' => $money, 'change' => $money,
    ];
}

/**
 * The entries of a layout as printed on the first copy, each with the box its letters take (tups of the row): the
 * width the font draws (no more than the entry's Width: a longer value is condensed to it), from the cap height to
 * the baseline of a line of 1.15, or to the descenders when the text has letters that go below it.
 */
function v61Placed(array $l, array $vals, array $lines): array
{
    $s = $l['setup'];
    $out = [];
    $add = function (string $sec, array $it, array $v, int $x0, int $y0) use ($s, &$out) {
        $text = WaterReceiptLayout::format('collection', $sec, $it, $v);
        if ($text === '') {
            return;
        }
        $fs = (float)$it['fs'] > 0 ? (float)$it['fs'] : (float)$s['font_size_pt'];
        $natural = WaterReceiptLayout::textWidth((string)$s['font'], $fs, $text) * 20;
        $w = (int)$it['w'] > 0 ? min($natural, (float)$it['w']) : $natural;
        $left = $x0 + (int)$it['x'];
        if ((int)$it['w'] > 0 && $natural <= (int)$it['w']) {
            $left += $it['a'] === 'r' ? (int)$it['w'] - $natural : ($it['a'] === 'c' ? ((int)$it['w'] - $natural) / 2 : 0);
        }
        $top = $y0 + (int)$it['y'];
        $key = $it['f'] === 'text' ? 'text:' . $it['t'] : $it['f'];
        $below = preg_match('/[gjpqy,;()]/', $text) ? 0.212 : 0.0;
        $out[] = ['key' => $key, 'text' => $text, 'box' => [$left, $top + 0.2055 * $fs * 20, $left + $w, $top + (0.9215 + $below) * $fs * 20]];
    };
    foreach ($l['header'] as $it) {
        $add('header', $it, $vals, (int)$s['header_left'], (int)$s['header_top']);
    }
    foreach (WaterReceiptLayout::fitLines($lines, (int)$s['max_lines'], 'OTHER CHARGES') as $i => $line) {
        foreach ($l['body'] as $it) {
            $add('body', $it, $line + $vals, (int)$s['body_left'], (int)$s['body_top'] + $i * (int)$s['body_interval']);
        }
    }
    foreach ($l['footer'] as $it) {
        $add('footer', $it, $vals, (int)$s['footer_left'], (int)$s['footer_top']);
    }
    return $out;
}

/** A receipt as the cooperative prints it (the print preview of the workbook), and a long one */
function v61Receipt(bool $long = false): array
{
    $vals = ['account' => '50034', 'name' => 'TAJANLANGIT, LOUIS VINCENT', 'number' => 'COL-20261128-154823-D19D', 'address' => 'PUROK CAIMITO COGON ROAD NA, CORDOVA, CEBU',
        'rate_code' => 'A', 'prev_date' => '01-OCT-26', 'pres_date' => '01-NOV-26', 'due_date' => '16-NOV-26', 'charge_mode' => 'MANUAL', 'disconnection' => '18-NOV-26',
        'present' => '24', 'previous' => '0', 'usage' => '24', 'water_fee' => '201.00', 'arrears' => '0',
        'paid_at' => '11/28/2026 3:48:23 PM', 'amount_due' => '351.00', 'words' => 'THREE HUNDRED FIFTY ONE PESOS AND NO CENTAVOS', 'cash' => '400.00', 'change' => '49.00', 'cashier' => 'Reyes, Ana'];
    $lines = [['description' => 'PENALTY', 'amount' => '50.00'], ['description' => 'COMPROMISE', 'amount' => '100.00']];
    if ($long) {
        $vals = ['name' => 'DELA CRUZ-VILLANUEVA, MA. ESPERANZA FILOMENA', 'address' => 'PUROK MAHIGUGMAON, SITIO KALUBIHAN, BARANGAY POBLACION OCCIDENTAL, ARGAO, CEBU',
            'words' => 'ONE HUNDRED TWENTY THREE THOUSAND FOUR HUNDRED FIFTY SIX PESOS AND SEVENTY EIGHT CENTAVOS', 'amount_due' => '123456.78', 'water_fee' => '120000.00',
            'arrears' => '3006.78', 'cash' => '200000.00', 'change' => '76543.22', 'paid_at' => '12/31/2026 11:58:59 PM', 'cashier' => 'Villanueva-Dela Cruz, Maria Esperanza'] + $vals;
        $lines = [['description' => 'RECONNECTION FEE', 'amount' => '250.00'], ['description' => 'MATERIALS (METER STAND AND FITTINGS)', 'amount' => '150.00'], ['description' => 'PENALTY', 'amount' => '50.00']];
    }
    return [$vals, $lines];
}

test('Version 61: the water bill prints Pre-Printed on the water bill form, one row of 8.5 x 4 in, the COWASSCO\'s copy on the left and the Consumer\'s on the right, every entry in the box of the form made for it', function () {
    $l = WaterReceiptLayout::defaultLayout('collection');
    $s = $l['setup'];
    eq([$s['page_width'], $s['page_height'], $s['copies'], $s['copy_left'], $s['copy_top']], [12240, 5760, 2, 6026, 0],
        'one row of the 8.5 x 8 in sheet: 8.5 x 4 in, two copies side by side, the second 4.18 in (837 px of the scan) to the right of the first');
    eq([$s['margin_top'], $s['margin_right'], $s['margin_bottom'], $s['margin_left'], $s['header_top'], $s['header_left']], [0, 0, 0, 0, 0, 0], 'measured from the corner of the row');
    eq([$s['font'], $s['cpi']], ['sans_bold', 0], 'in Arial Bold, the darkest on a ribbon');
    eq(WaterReceiptLayout::warnings('collection', $l), [], 'nothing to warn about');
    $min = 99.0;
    foreach (['header', 'body', 'footer'] as $sec) {
        foreach ($l[$sec] as $it) {
            $min = min($min, (float)($it['fs'] ?: $s['font_size_pt']));
        }
    }
    check($min >= 8.0, 'no entry smaller than 8 pt (smallest ' . $min . ' pt): readable from a ribbon');

    $regions = v61Regions();
    foreach ([false, true] as $long) {
        [$vals, $lines] = v61Receipt($long);
        $placed = v61Placed($l, $vals, $lines);
        $outside = [];
        foreach ($placed as $p) {
            $r = $regions[$p['key']] ?? null;
            if ($r === null || $p['box'][0] < $r[0] - 1 || $p['box'][1] < $r[1] - 1 || $p['box'][2] > $r[2] + 1 || $p['box'][3] > $r[3] + 1) {
                $outside[] = $p['key'] . ' "' . $p['text'] . '" ' . json_encode(array_map('intval', $p['box'])) . ' not in ' . json_encode(array_map('intval', $r ?? []));
            }
        }
        eq($outside, [], ($long ? 'a long receipt' : 'the receipt of the workbook') . ': every entry inside the box of the form made for it (' . count($placed) . ' entries)');
        $overlap = [];
        foreach ($placed as $i => $a) {
            foreach (array_slice($placed, $i + 1) as $b) {
                if ($a['box'][0] < $b['box'][2] && $b['box'][0] < $a['box'][2] && $a['box'][1] < $b['box'][3] && $b['box'][1] < $a['box'][3]) {
                    $overlap[] = $a['key'] . ' / ' . $b['key'];
                }
            }
        }
        eq($overlap, [], '...no two entries on each other');
        $right = max(array_map(fn($p) => $p['box'][2], $placed));
        $left = min(array_map(fn($p) => $p['box'][0], $placed));
        check($right <= $s['copy_left'], '...the first copy ends before the second begins');
        check($left >= 360 && $right + $s['copy_left'] <= 11880, '...both copies within 0.25 in and 8.25 in of the row (' . round($left / 1440, 3) . ' to ' . round(($right + $s['copy_left']) / 1440, 3) . ' in): the 8 inches the Epson LX-310 prints across');
    }
    // the form's labels have their place: the dates start right of Previous Rdng ... Disconnection (ending at 149 px),
    // the Penalty Date row stays blank (a penalty is entered by hand: it prints with the charges)
    $dates = array_filter($l['header'], fn($it) => in_array($it['f'], ['prev_date', 'pres_date', 'due_date', 'disconnection'], true));
    check(min(array_map(fn($it) => $it['x'], $dates)) >= 150 * 7.2, 'the dates begin right of their labels');
    check(!array_filter($l['header'], fn($it) => $it['f'] === 'charge_mode'), 'nothing on the Penalty Date row');

    // printed: the entries only, both copies at the same height, 6,026 tups apart
    [$vals, $lines] = v61Receipt();
    $html = WaterReceiptLayout::render('collection', $l, $vals, $lines);
    preg_match_all('/data-f="name"[^>]*data-copy="(\d)"[^>]*style="left:([0-9.]+)in;top:([0-9.]+)in/', $html, $m);
    eq([$m[1], round(((float)$m[2][1] - (float)$m[2][0]) * 1440), $m[3][0] === $m[3][1]], [['0', '1'], 6026.0, true], 'the name on the two copies, side by side');
    eq([substr_count($html, '>WATER FEE<'), substr_count($html, '>ARREARS<'), substr_count($html, '>CASH TENDERED<'), substr_count($html, '>CHANGE<')], [2, 2, 2, 2],
        'the form has no box for the charges\' names, the cash or the change: they print beside their amounts');
    eq([substr_count($html, '>0.00<'), substr_count($html, '>PENALTY<'), substr_count($html, '>COMPROMISE<')], [2, 2, 2], 'no arrears prints 0.00; the penalty and the compromise on the lines');
    check(!str_contains($html, "COWASSCO's Copy") && !str_contains($html, 'Concessionaire') && !str_contains($html, 'WATER BILL<'), 'the form\'s own titles and labels are not printed');
});

test('Version 61: black Arial Bold for a ribbon; an entry never prints past its Width (a longer value is condensed to it); no header or footer of the browser', function () {
    $l = WaterReceiptLayout::defaultLayout('collection');
    $css = WaterReceiptLayout::css($l, false, 'collection');
    check(str_contains($css, '@page{margin:0}'), 'the row of the form printed Portrait on the printer\'s paper: no page size (8.5 x 4 in would print Landscape, "portrait" would turn the form on its side), no margins of the browser (so no header or footer)');
    check(str_contains(WaterReceiptLayout::css(WaterReceiptLayout::letterCollectionLayout(), false, 'collection'), '@page{size:8.5in 11in;margin:0}')
        && str_contains(WaterReceiptLayout::css(WaterReceiptLayout::defaultLayout('official'), false, 'official'), '@page{size:9in 5.5in;margin:0}'), '...a Letter layout keeps its size; the official receipt as it was'); 
    check(str_contains($css, '.wrl-f{position:absolute;white-space:nowrap;color:#000}') && str_contains($css, 'color:#000;overflow:hidden'), 'black text');
    check(str_contains($css, '.wrl-page.wrl-sans{font-family:Arial') && str_contains($css, '.wrl-page.wrl-bold{font-weight:700}'), 'Arial, bold');
    [$vals, $lines] = v61Receipt();
    $html = WaterReceiptLayout::render('collection', $l, $vals, $lines);
    check(str_starts_with($html, '<div class="wrl-page wrl-sans wrl-bold"'), 'the page in Arial Bold');
    eq(WaterReceiptLayout::clean('collection', ['setup' => ['font' => 'sans_bold'], 'header' => [], 'body' => [], 'footer' => []])['setup']['font'], 'sans_bold', 'Arial Bold is a font of the layouts');
    check(array_key_first(WaterReceiptLayout::FONTS) === 'sans_bold' && array_key_first(WaterReceiptLayout::PAGE_SIZES) === '12240x5760', 'first on Font and on Paper of Receipt Layout Setup');

    // the widths of the fonts (Arial's, as Helvetica's; Courier New 0.6 of the size)
    eq([WaterReceiptLayout::textWidth('sans_bold', 10, '0123456789'), WaterReceiptLayout::textWidth('sans', 10, 'il'), WaterReceiptLayout::textWidth('mono_bold', 10, 'ABCDE'),
        WaterReceiptLayout::textWidth('sans_bold', 10, 'W W')], [55.6, 4.44, 30.0, 21.66], 'digits 0.556, i and l 0.222 (Arial), Courier New 0.6, W 0.944 and a space 0.278 (Arial Bold) of the size');

    // the workbook's receipt: the number and the name condensed to their boxes, the rest as they are
    $fitted = [];
    preg_match_all('/<div class="wrl-f" data-f="(\w+)"[^>]*data-fit="1"[^>]*data-copy="0"[^>]*style="([^"]*)"/', $html, $m, PREG_SET_ORDER);
    foreach ($m as [, $f, $style]) {
        preg_match('/width:([0-9.]+)in;text-align:left.*scaleX\(([0-9.]+)\);transform-origin:left top/', $style, $w);
        $fitted[$f] = round((float)$w[1] * 1440 * (float)$w[2]);
    }
    $wOf = fn(string $f) => (float)current(array_filter(array_merge($l['header'], $l['body'], $l['footer']), fn($it) => $it['f'] === $f))['w'];
    eq($fitted, array_combine(array_keys($fitted), array_map($wOf, array_keys($fitted))), 'each entry condensed to exactly its Width');
    eq(array_keys($fitted), ['name', 'number', 'address', 'words'], '...TAJANLANGIT, LOUIS VINCENT, COL-20261128-154823-D19D, the address and the amount in words a little; the rest fit as they are');
    // a long receipt: condensed, from Left, to the Width
    [$vals, $lines] = v61Receipt(true);
    $html = WaterReceiptLayout::render('collection', $l, $vals, $lines);
    check(substr_count($html, 'data-fit="1"') >= 8 && str_contains($html, '>OTHER CHARGES<'), 'a long receipt: the long entries condensed, the charges past two lines added together');
    // an entry without a Width, or a value that fits, is printed as it was
    $plain = WaterReceiptLayout::render('collection', ['setup' => ['font' => 'mono'] + $l['setup'], 'header' => [['f' => 'name', 'x' => 0, 'y' => 0, 'w' => 0, 'a' => 'l', 'fmt' => '', 'z' => '', 't' => '', 'fs' => 0]], 'body' => [], 'footer' => []], ['name' => str_repeat('X', 80)], []);
    check(!str_contains($plain, 'data-fit') && !str_contains($plain, 'scaleX'), 'an entry without a Width prints as it is');
    $mono = ['setup' => ['font' => 'mono', 'cpi' => 0, 'font_size_pt' => '10.0'] + $l['setup'], 'header' => [['f' => 'name', 'x' => 0, 'y' => 0, 'w' => 1440, 'a' => 'r', 'fmt' => '', 'z' => '', 't' => '', 'fs' => 0]], 'body' => [], 'footer' => []];
    check(!str_contains(WaterReceiptLayout::render('collection', $mono, ['name' => 'ABCDEFGHIJKL'], []), 'data-fit'), 'Courier New 10 pt (12 to the inch): twelve characters fit a Width of 1 in');
    check(str_contains(WaterReceiptLayout::render('collection', $mono, ['name' => 'ABCDEFGHIJKLMN'], []), 'width:1.1667in;text-align:left;transform:scaleX(0.8571)'), '...fourteen are condensed to it (1.1667 in at 0.8571)');
});

test('Version 61: Pre-Printed is the Print Receipt of the water bill; its former defaults are read as the new one; a layout of the cooperative\'s own stays, told of the form', function () {
    eq(WaterReceiptLayout::type('collection'), 'preprinted', 'the water bill prints Pre-Printed');
    Settings::set('water_collection_receipt_type', 'printed');
    eq(WaterReceiptLayout::type('collection'), 'printed', 'Printed when chosen on Company, Security & Closing Date (the whole receipt on Letter bond paper)');
    Settings::set('water_collection_receipt_type', 'nonsense');
    eq(WaterReceiptLayout::type('collection'), 'preprinted', 'anything else prints as the default');
    Settings::set('water_collection_receipt_type', 'preprinted');

    $default = WaterReceiptLayout::defaultLayout('collection');
    foreach (['Letter (version 57 to 60)' => WaterReceiptLayout::letterCollectionLayout(), '22 x 10 cm (before version 57)' => WaterReceiptLayout::formerCollectionLayout()] as $what => $former) {
        Settings::set('water_receipt_layout_collection', json_encode(WaterReceiptLayout::clean('collection', $former)));
        check(!WaterReceiptLayout::isCustom('collection') && WaterReceiptLayout::get('collection') === $default, 'a saved layout that is the former default, ' . $what . ', prints on the water bill form');
    }
    $mine = WaterReceiptLayout::letterCollectionLayout();
    $mine['setup']['margin_top'] = 144;
    Settings::set('water_receipt_layout_collection', json_encode(WaterReceiptLayout::clean('collection', $mine)));
    check(WaterReceiptLayout::isCustom('collection') && WaterReceiptLayout::get('collection')['setup']['page_height'] === 15840, 'a Letter layout the cooperative changed stays (until the update script or "Back to the default layout")');
    check((bool)array_filter(WaterReceiptLayout::warnings('collection', WaterReceiptLayout::get('collection')), fn($w) => str_contains($w, 'Letter bond paper') && str_contains($w, 'water bill form, 8.5 x 4 in')), '...told that the default is the water bill form');
    Settings::set('water_receipt_layout_collection', '');
    eq(WaterReceiptLayout::get('collection'), $default, 'back to the default');
});

test('Version 61: the update script makes the water bill Pre-Printed and puts a Letter layout aside, once; run again it changes nothing', function () {
    $file = APP_ROOT . '/database/migrations/2027_05_16_water_bill_receipt_form.sql';
    $sql = (string)file_get_contents($file);
    check(!preg_match('/\b(JSON_[A-Z]+|WITH\s+\w+\s+AS|OVER\s*\(|CREATE\s+TABLE|DROP\s+|ALTER\s+)/i', $sql), 'MySQL 5.5: no JSON functions, no WITH, no window functions; no table made, dropped or changed');
    $audits = fn() => (int)DB::value("SELECT COUNT(*) FROM audit_trail WHERE reason LIKE 'Migration 2027_05_16%'");
    $get = fn(string $k) => DB::value('SELECT setting_value FROM settings WHERE setting_key = :k', ['k' => $k]);
    eq([$get('water_collection_receipt_type'), (int)DB::value("SELECT COUNT(*) FROM settings WHERE setting_key = 'water_bill_form_since'")], ['preprinted', 1], 'run with the tests\' install: Pre-Printed, recorded');

    // a company of version 60: Printed, a Letter layout of its own (moved down 0.1 in)
    DB::run("DELETE FROM settings WHERE setting_key IN ('water_bill_form_since', 'water_receipt_layout_collection_before_v61')");
    Settings::set('water_collection_receipt_type', 'printed');
    $mine = WaterReceiptLayout::letterCollectionLayout();
    $mine['setup']['margin_top'] = 144;
    $json = json_encode(WaterReceiptLayout::clean('collection', $mine), JSON_UNESCAPED_UNICODE);
    Settings::set('water_receipt_layout_collection', $json);
    $before = $audits();
    Schema::flush();
    check(in_array('database/migrations/2027_05_16_water_bill_receipt_form.sql', Schema::pending(), true), 'until it is run, the program asks for the update script');
    run_sql_file(DB::pdo(), $file);
    Settings::flush();
    Schema::flush();
    eq([$get('water_collection_receipt_type'), $get('water_receipt_layout_collection'), $get('water_receipt_layout_collection_before_v61'), $audits() - $before],
        ['preprinted', '', $json, 1], 'run: Pre-Printed, the Letter layout put aside (a copy kept), in the audit trail');
    check(!WaterReceiptLayout::isCustom('collection') && WaterReceiptLayout::get('collection') === WaterReceiptLayout::defaultLayout('collection') && !Schema::pending(), '...the receipt prints on the water bill form; nothing pending');

    // chosen later on the pages, run again: nothing changes
    Settings::set('water_collection_receipt_type', 'printed');
    Settings::set('water_receipt_layout_collection', $json);
    run_sql_file(DB::pdo(), $file);
    Settings::flush();
    eq([$get('water_collection_receipt_type'), $get('water_receipt_layout_collection'), $audits() - $before], ['printed', $json, 1], 'run again: what was chosen after it stays, no second entry in the audit trail');

    // a layout made for another paper stays on a first run
    DB::run("DELETE FROM settings WHERE setting_key IN ('water_bill_form_since', 'water_receipt_layout_collection_before_v61')");
    $own = WaterReceiptLayout::defaultLayout('collection');
    $own['setup']['margin_top'] = 100;
    $ownJson = json_encode(WaterReceiptLayout::clean('collection', $own), JSON_UNESCAPED_UNICODE);
    Settings::set('water_receipt_layout_collection', $ownJson);
    run_sql_file(DB::pdo(), $file);
    Settings::flush();
    eq([$get('water_collection_receipt_type'), $get('water_receipt_layout_collection'), $get('water_receipt_layout_collection_before_v61')], ['preprinted', $ownJson, null], 'a layout for the water bill form of the cooperative\'s own stays');

    Settings::set('water_receipt_layout_collection', '');
    Settings::set('water_collection_receipt_type', 'preprinted');
    Schema::flush();
    eq(Schema::pending(), [], 'up to date');
});
