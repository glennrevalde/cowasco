<?php
declare(strict_types=1);

/**
 * Version 63: the templates of Consolidated Import (Coop > Consolidated Import, "One row per member" and "Rows under
 * the member", Excel and CSV) have the columns water_rate_code and water_pipe_size, right after water_account_no. The
 * import read them before (a water-service account opened for the member), but the examples did not show them: the
 * example member has a water account no., and an account on file and an account to open do not go on one line.
 *  - the second example member (no water account) opens one: the rate code and pipe size most active water accounts
 *    have, among those with a complete tariff on Water Meter Rates, written as the import reads them back;
 *  - the columns are always there, blank when no rate code has a complete tariff;
 *  - the Excel template has them formatted as Text (Excel would make a date of 1/2 or 3/4) and lists, under the
 *    columns of the Columns sheet, each rate code with the pipe sizes of a complete tariff;
 *  - the template imported as it is checks with no line in red, and saved opens the second member's water account.
 * The page is checked over HTTP (tests/water/e2e_http.php).
 */

/** The cells of the first or second worksheet of a workbook: [row no. => [column letter => [text, style]]] */
function v63Sheet(string $path, int $sheet): array
{
    $zip = new ZipArchive();
    $zip->open($path);
    $xml = (string)$zip->getFromName('xl/worksheets/sheet' . $sheet . '.xml');
    $zip->close();
    $out = [];
    preg_match_all('/<c r="([A-Z]+)(\d+)"([^>]*)>(.*?)<\/c>/s', $xml, $m, PREG_SET_ORDER);
    foreach ($m as [$all, $col, $row, $attr, $inner]) {
        $style = preg_match('/ s="(\d+)"/', $attr, $s) ? (int)$s[1] : 0;
        $text = preg_match('/<t[^>]*>(.*?)<\/t>/s', $inner, $t) ? html_entity_decode($t[1], ENT_QUOTES | ENT_XML1, 'UTF-8') : strip_tags($inner);
        $out[(int)$row][$col] = [$text, $style];
    }
    return $out;
}

/** The <col> elements of a worksheet: [column no. (1 = A) => style or 0] */
function v63Cols(string $path, int $sheet): array
{
    $zip = new ZipArchive();
    $zip->open($path);
    $xml = (string)$zip->getFromName('xl/worksheets/sheet' . $sheet . '.xml');
    $zip->close();
    $out = [];
    preg_match_all('/<col min="(\d+)" max="\d+"[^>]*?(?: style="(\d+)")?\/>/', $xml, $m, PREG_SET_ORDER);
    foreach ($m as $c) {
        $out[(int)$c[1]] = (int)($c[2] ?? 0);
    }
    return $out;
}

/** The letters of a column (0 = A) */
function v63Letter(int $i): string
{
    $s = '';
    for ($i++; $i > 0; $i = intdiv($i - 1, 26)) {
        $s = chr(65 + ($i - 1) % 26) . $s;
    }
    return $s;
}

/** Whether a rate code and pipe size have a complete tariff: the check of a line that opens an account */
function v63Complete(int $rc, int $pipe): bool
{
    try {
        water_rate_validate_tiers(water_rate_get_rates_for_configuration(DB::pdo(), $rc, $pipe), true, false);
        return true;
    } catch (Throwable $e) {
        return false;
    }
}

test('Version 63: the Consolidated Import templates have water_rate_code and water_pipe_size after water_account_no; the second example member opens a water-service account of a complete tariff', function () {
    Auth::actAs($GLOBALS['adminId']);
    ConsolidatedImport::reset();
    ConsolidatedImport::loadWater();
    $sw = ConsolidatedImport::sampleWater();
    check($sw['water_rate_code'] !== '' && $sw['water_pipe_size'] !== '', 'the example has a rate code and a pipe size: ' . json_encode($sw));
    foreach (['wide', 'long'] as $layout) {
        [$head, $data] = ConsolidatedImport::templateRows($layout);
        $i = array_search('water_account_no', $head, true);
        eq(array_slice($head, (int)$i, 3), ['water_account_no', 'water_rate_code', 'water_pipe_size'], "$layout: the rate code and the pipe size right after the water account no.");
        eq(end($head), 'cut_off_date', "$layout: the cut-off date still the last column");
        $col = array_flip($head);
        $with = array_values(array_filter($data, fn($r) => $r[$col['water_rate_code']] !== '' || $r[$col['water_pipe_size']] !== ''));
        eq(count($with), 1, "$layout: one example row opens a water-service account");
        eq([$with[0][$col['last_name']], $with[0][$col['water_account_no']], $with[0][$col['water_rate_code']], $with[0][$col['water_pipe_size']]],
            ['Reyes', '', $sw['water_rate_code'], $sw['water_pipe_size']], "$layout: the second member, with no water account no., opens one");
        eq([$data[0][$col['water_rate_code']], $data[0][$col['water_pipe_size']]], ['', ''], "$layout: the first member, given by its water account no., opens none");
    }
    // written as the import reads it back: one rate code, one active pipe size, a complete tariff
    $hits = DB::all('SELECT rc_id FROM rate_code WHERE rc_id = :id OR LOWER(rc_code) = LOWER(:c) OR LOWER(rc_name) = LOWER(:c2) OR LOWER(CONCAT(rc_code, \' \', rc_name)) = LOWER(:c3)',
        ['id' => ctype_digit($sw['water_rate_code']) ? (int)$sw['water_rate_code'] : -1, 'c' => $sw['water_rate_code'], 'c2' => $sw['water_rate_code'], 'c3' => $sw['water_rate_code']]);
    eq(count($hits), 1, 'the rate code of the example names one rate code (' . $sw['water_rate_code'] . ')');
    $pipe = DB::row('SELECT * FROM water_pipe_sizes WHERE LOWER(size_code) = LOWER(:c) OR LOWER(size_label) = LOWER(:c2) ORDER BY pipe_size_id LIMIT 1', ['c' => $sw['water_pipe_size'], 'c2' => $sw['water_pipe_size']]);
    check($pipe && (int)$pipe['is_active'] === 1, 'the pipe size of the example is an active pipe size (' . $sw['water_pipe_size'] . ')');
    check(v63Complete((int)$hits[0]['rc_id'], (int)$pipe['pipe_size_id']), '...with a complete tariff on Water Meter Rates');
    check(!preg_match('~^\d+/\d+$~', $sw['water_pipe_size']), 'the pipe size written by its name, which Excel does not make a date (' . $sw['water_pipe_size'] . ')');
    // the pair most active water accounts have, among those with a complete tariff
    $first = null;
    foreach (DB::all("SELECT rc_id, pipe_size_id FROM water_accounts WHERE status = 'A' AND rc_id IS NOT NULL GROUP BY rc_id, pipe_size_id ORDER BY COUNT(*) DESC, rc_id, pipe_size_id") as $u) {
        if (v63Complete((int)$u['rc_id'], (int)$u['pipe_size_id'])) {
            $first = [(int)$u['rc_id'], (int)$u['pipe_size_id']];
            break;
        }
    }
    // every rate code and pipe size listed is written so it names itself alone
    $choices = ConsolidatedImport::waterChoices();
    if ($first === null) {
        // no active water account on a complete tariff: the first rate code that has one, with its first pipe size
        foreach ($choices as $c) {
            if ($c['write'] !== null && $c['pipes']) {
                $first = [$c['rc_id'], (int)array_key_first($c['pipes'])];
                break;
            }
        }
    }
    eq([(int)$hits[0]['rc_id'], (int)$pipe['pipe_size_id']], $first, 'the example: the rate code and pipe size most active water accounts have (of a complete tariff), else the first rate code with one');
    eq(count($choices), (int)DB::value('SELECT COUNT(*) FROM rate_code'), 'every rate code on file listed');
    $bad = [];
    foreach ($choices as $c) {
        $w = (string)$c['write'];
        $h = DB::column('SELECT rc_id FROM rate_code WHERE rc_id = :id OR LOWER(rc_code) = LOWER(:c) OR LOWER(rc_name) = LOWER(:c2) OR LOWER(CONCAT(rc_code, \' \', rc_name)) = LOWER(:c3)',
            ['id' => ctype_digit($w) ? (int)$w : -1, 'c' => $w, 'c2' => $w, 'c3' => $w]);
        if (array_map('intval', $h) !== [$c['rc_id']]) {
            $bad[] = $c['name'] . ' as "' . $w . '"';
        }
        foreach ($c['pipes'] as $pid => $pw) {
            $p = DB::value('SELECT pipe_size_id FROM water_pipe_sizes WHERE LOWER(size_code) = LOWER(:c) OR LOWER(size_label) = LOWER(:c2) OR pipe_size_id = :id ORDER BY pipe_size_id LIMIT 1',
                ['c' => $pw, 'c2' => $pw, 'id' => ctype_digit($pw) ? (int)$pw : -1]);
            if ((int)$p !== $pid || !v63Complete($c['rc_id'], $pid)) {
                $bad[] = $c['name'] . ' with "' . $pw . '"';
            }
        }
    }
    eq($bad, [], 'each rate code written as the words that name it alone (A, the code of two rate codes, by its name); each pipe size listed has a complete tariff');
    $twoA = array_values(array_filter($choices, fn($c) => str_starts_with($c['name'], 'A ')));
    check(count($twoA) >= 2 && !in_array('A', array_column($twoA, 'write'), true), 'the two rate codes A: by their names');
});

test('Version 63: the Excel template has the water columns formatted as Text, lists the rate codes and pipe sizes on the Columns sheet, and reads back as written', function () {
    ConsolidatedImport::reset();
    foreach (['long', 'wide'] as $layout) {
        [$head, $data] = ConsolidatedImport::templateRows($layout);
        $tmp = tempnam(sys_get_temp_dir(), 'v63') . '.xlsx';
        ConsolidatedImport::templateWorkbook($layout)->save($tmp);
        $rc = array_search('water_rate_code', $head, true);
        $ps = array_search('water_pipe_size', $head, true);
        $cols = v63Cols($tmp, 1);
        eq(array_keys(array_filter($cols)), [$rc + 1, $ps + 1], "$layout: only the rate code and pipe size columns carry a style of their own");
        eq([$cols[$rc + 1], $cols[$ps + 1]], [4, 4], "$layout: ...the Text format, so what is typed in them later stays as typed");
        $zip = new ZipArchive();
        $zip->open($tmp);
        $styles = (string)$zip->getFromName('xl/styles.xml');
        $zip->close();
        check(preg_match('/<cellXfs count="6">(?:<xf [^>]*\/>){4}<xf numFmtId="49"[^>]*\/><xf numFmtId="49" fontId="1"[^>]*\/><\/cellXfs>/', $styles) === 1, "$layout: style 4 is Text (@), style 5 bold Text");
        $sheet = v63Sheet($tmp, 1);
        eq([$sheet[1][v63Letter($rc)], $sheet[1][v63Letter($ps)]], [['water_rate_code', 5], ['water_pipe_size', 5]], "$layout: the column names bold, in Text");
        $reyes = array_search('Reyes', array_column($data, array_search('last_name', $head, true)), true);
        eq($sheet[$reyes + 2][v63Letter($ps)], [$data[$reyes][$ps], 4], "$layout: the example pipe size a text cell");
        // read back as the import reads an Excel file
        $rows = XlsxReader::rows($tmp);
        eq(array_map(fn($r) => array_pad(array_map('strval', $r), count($head), ''), $rows), array_merge([$head], $data), "$layout: read back as written");
        // the Columns sheet: the hint of the two columns, then the rate codes with their pipe sizes
        $help = v63Sheet($tmp, 2);
        $byName = [];
        foreach ($help as $n => $r) {
            $byName[$r['A'][0] ?? ''] = [$n, array_map(fn($c) => $c[0], $r)];
        }
        check(str_contains($byName['water_rate_code'][1]['C'] ?? '', 'listed under the columns') && str_contains($byName['water_pipe_size'][1]['C'] ?? '', 'its name (1/2 inch'), "$layout: the two columns point to the list");
        [$hn, $hr] = $byName['Rate code on file'] ?? [0, []];
        eq([$hr['B'] ?? '', $help[$hn]['A'][1] ?? -1], ['Write in water_rate_code', 1], "$layout: the list under the columns, its heading bold");
        $miss = [];
        foreach (ConsolidatedImport::waterChoices() as $c) {
            $r = $byName[$c['name']][1] ?? null;
            $want = $c['pipes'] ? implode(', ', $c['pipes']) : 'None: complete its tariff on Water Meter Rates first';
            if (!$r || ($r['B'] ?? '') !== $c['write'] || ($r['C'] ?? '') !== $want || $byName[$c['name']][0] <= $hn) {
                $miss[] = $c['name'];
            }
        }
        eq($miss, [], "$layout: every rate code on file listed with what to write and its pipe sizes");
        @unlink($tmp);
    }
    // another workbook (a report export) is as before: no column style
    $tmp = tempnam(sys_get_temp_dir(), 'v63') . '.xlsx';
    (new Xlsx())->sheet('Report', [['Code', 'Amount'], ['1/2', 12.5]], [0], [1])->save($tmp);
    eq(array_filter(v63Cols($tmp, 1)), [], 'a report export: no column formatted as Text');
    eq(v63Sheet($tmp, 1)[2], ['A' => ['1/2', 0], 'B' => ['12.5', 2]], '...its numbers still numbers');
    @unlink($tmp);
});

test('Version 63: the Excel template imported as it is checks with no line in red; saved, the second member\'s water-service account is opened with that rate code and pipe size', function () {
    Auth::actAs($GLOBALS['adminId']);
    ConsolidatedImport::reset();
    $sw = ConsolidatedImport::sampleWater();
    [$head, $data] = ConsolidatedImport::templateRows('long');
    $tmp = tempnam(sys_get_temp_dir(), 'v63') . '.xlsx';
    ConsolidatedImport::templateWorkbook('long')->save($tmp);
    $bin = (string)file_get_contents($tmp);
    @unlink($tmp);
    $id = ConsolidatedImport::create('consolidated_import_rows_under_the_member.xlsx', strlen($bin));
    foreach (str_split($bin, ConsolidatedImport::CHUNK_BYTES) as $i => $piece) {
        ConsolidatedImport::storeChunk(ConsolidatedImport::batch($id), $i, $piece);
    }
    $b = ConsolidatedImport::parse(ConsolidatedImport::batch($id));
    $mapped = [];
    foreach ($b['mapping'] as $i => $m) {
        $mapped[$b['headers'][$i]] = $m['field'] ?? '';
    }
    eq([$mapped['water_rate_code'] ?? null, $mapped['water_pipe_size'] ?? null], ['water_rate_code', 'water_pipe_size'], 'the two columns recognised by their names');
    // the values for the blank cells, as chosen on the page (the class of a bill balance of the first member's water account)
    ConsolidatedImport::setOptions(ConsolidatedImport::batch($id), ['cut_off_date' => $data[0][array_search('cut_off_date', $head, true)], 'savings_txn_code' => 'INI', 'balancing_account' => '3900',
        'class_id' => (string)v56Fixture()['class']]);
    $sum = v56Check($id);
    $red = [];
    foreach (array_keys(ConsolidatedImport::KINDS) as $kind) {
        foreach (v56Lines($id, $kind) as $l) {
            if ($l['errors']) {
                $red[] = $kind . ' ' . $l['line'] . ': ' . implode(' ', $l['errors']);
            }
        }
    }
    eq([$red, $sum['bad']], [[], 0], 'every line of the template good');
    $reyes = array_values(array_filter(v56Lines($id, 'member'), fn($l) => ($l['values']['last_name'] ?? '') === 'Reyes'))[0] ?? [];
    check(str_contains(implode(' ', $reyes['notes'] ?? []), 'A water-service account is opened for the member'), 'the second member: a water-service account opened (' . implode(' ', $reyes['notes'] ?? []) . ')');
    eq([$sum['general'], $sum['ready']], [[], true], 'ready to save');
    $steps = v56Save($id);
    $last = end($steps) ?: [];
    eq([$last['done'] ?? false, $last['saved'] ?? 0], [true, 2], 'both members saved');
    $m = DB::row("SELECT * FROM members WHERE member_no = '100302'");
    $w = $m && $m['water_account_id'] ? DB::row('SELECT w.*, r.rc_code, r.rc_name, p.size_label, p.size_code FROM water_accounts w JOIN rate_code r ON r.rc_id = w.rc_id JOIN water_pipe_sizes p ON p.pipe_size_id = w.pipe_size_id WHERE w.pkey = :p',
        ['p' => $m['water_account_id']]) : null;
    check($w !== null, 'the second member has a water-service account');
    eq([(int)$w['party_id'], $w['status'], in_array($sw['water_rate_code'], [$w['rc_code'], $w['rc_name'], trim($w['rc_code'] . ' ' . $w['rc_name'])], true), in_array($sw['water_pipe_size'], [$w['size_label'], $w['size_code']], true)],
        [(int)$m['party_id'], 'A', true, true], '...the member\'s, active, with the rate code and pipe size of the template');
});

test('Version 63: with no complete tariff the template keeps the two columns, blank, and the Columns sheet says what to complete', function () {
    Auth::actAs($GLOBALS['adminId']);
    $pdo = DB::pdo();
    $pdo->beginTransaction();
    try {
        DB::run('DELETE FROM water_meter_members');
        ConsolidatedImport::reset();
        eq(ConsolidatedImport::sampleWater(), ['water_rate_code' => '', 'water_pipe_size' => ''], 'no pair to open: the example blank');
        foreach (['wide', 'long'] as $layout) {
            [$head, $data] = ConsolidatedImport::templateRows($layout);
            $i = array_search('water_account_no', $head, true);
            eq(array_slice($head, (int)$i, 3), ['water_account_no', 'water_rate_code', 'water_pipe_size'], "$layout: the columns still there");
            $col = array_flip($head);
            eq(array_unique(array_merge(array_column($data, $col['water_rate_code']), array_column($data, $col['water_pipe_size']))), [''], "$layout: ...blank");
        }
        $tmp = tempnam(sys_get_temp_dir(), 'v63') . '.xlsx';
        ConsolidatedImport::templateWorkbook('wide')->save($tmp);
        $texts = array_map(fn($r) => $r['C'][0] ?? '', v63Sheet($tmp, 2));
        @unlink($tmp);
        eq(count(array_filter($texts, fn($t) => $t === 'None: complete its tariff on Water Meter Rates first')), (int)DB::value('SELECT COUNT(*) FROM rate_code'), 'each rate code: none, complete its tariff first');
    } finally {
        $pdo->rollBack();
        ConsolidatedImport::reset();
    }
    check((int)DB::value('SELECT COUNT(*) FROM water_meter_members') > 0, 'the tariffs back');
});
