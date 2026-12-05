<?php
declare(strict_types=1);

/**
 * A small reader of Excel 97-2003 workbooks (.xls) for the import pages: the cells of the first worksheet as text,
 * row by row, as a CSV file would give them, the same way XlsxReader reads an .xlsx workbook. Pure PHP, nothing to
 * install on the server.
 *
 * An .xls file is a compound document (OLE2: sectors, an allocation table, a directory of streams); its "Workbook"
 * stream holds BIFF8 records (Excel 97 to 2003; "Book" with BIFF5/7 records for Excel 5 and 95 is read too): the
 * shared strings (SST), the cell formats (XF, FORMAT) that tell a date from a number, the worksheets (BOUNDSHEET),
 * and in each worksheet its cells (LABELSST, LABEL, NUMBER, RK, MULRK, FORMULA with its STRING, BOOLERR).
 *
 * Numbers keep the digits Excel shows (an account number is not turned into 1.0001E+10); a cell shown as a date
 * comes back as YYYY-MM-DD.
 *
 * anyCsvText() reads whatever a spreadsheet file holds, whatever its name says: an .xls workbook, an .xlsx workbook
 * (a renamed one too), the HTML table or the XML Spreadsheet 2003 that some programs save as .xls, or plain text
 * (comma or tab separated) saved as .xls.
 */
final class XlsReader
{
    /** The largest file read: a real import file is a few MB */
    private const MAX_BYTES = 30 * 1024 * 1024;

    /** The columns read: an import has a few dozen; a cell far to the right is not read */
    private const MAX_COLS = 64;

    /** The last row read (Excel 97-2003 has 65,536) */
    private const MAX_ROW = 65536;

    private const OLE_SIGNATURE = "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1";

    /** A sector number at or above this ends a chain (ENDOFCHAIN, FREESECT, FATSECT, DIFSECT) */
    private const LAST_SECTOR = 0xFFFFFFFA;

    /** A number shown as a percentage (0.12 shown 12%) is read as "12%" (the import of loan products: its rates) */
    public static bool $percentSign = false;

    // ------------------------------------------------------------------ the file, whatever it holds

    /** What the file holds by its first bytes: ole (.xls), zip (.xlsx), html, xml (XML Spreadsheet 2003) or text */
    public static function sniff(string $path): string
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            fail('The file could not be read.');
        }
        $head = (string)fread($fh, 2048);
        fclose($fh);
        if (str_starts_with($head, self::OLE_SIGNATURE)) {
            return 'ole';
        }
        if (str_starts_with($head, "PK\x03\x04")) {
            return 'zip';
        }
        $text = ltrim((string)preg_replace('/^(\xEF\xBB\xBF|\xFF\xFE|\xFE\xFF)/', '', $head));
        if (str_contains($text, "\0")) {
            // UTF-16 text (Unicode Text of Excel): the markup is looked for in its ASCII bytes
            $text = str_replace("\0", '', $text);
        }
        $lower = strtolower(substr($text, 0, 1024));
        if (str_contains($lower, 'urn:schemas-microsoft-com:office:spreadsheet') && str_contains($lower, '<workbook')) {
            return 'xml';
        }
        if (preg_match('/^<(!doctype html|html|table|meta|head|body|style|\?xml[^>]*>\s*<html)/', $lower) || str_contains($lower, '<table')) {
            return 'html';
        }
        return 'text';
    }

    /**
     * The first worksheet of a spreadsheet file as the text of a CSV file (for CsvReview::readText), an empty line for
     * each empty row between the rows, so "line N" of the review is row N of the worksheet. A text file is given back
     * as it is (in UTF-8).
     */
    public static function anyCsvText(string $path, int $max = 20000): string
    {
        $kind = self::sniff($path);
        if ($kind === 'zip') {
            return XlsxReader::csvText($path, $max);
        }
        if ($kind === 'text') {
            $fh = Importer::openAsUtf8($path);
            $text = (string)stream_get_contents($fh);
            fclose($fh);
            return $text;
        }
        return self::toCsv(match ($kind) {
            'ole' => self::numbered($path, $max),
            'html' => self::htmlRows($path, $max),
            default => self::xmlRows($path, $max),
        });
    }

    /** The rows of the first worksheet of an .xls workbook as CSV text (see anyCsvText) */
    public static function csvText(string $path, int $max = 20000): string
    {
        return self::toCsv(self::numbered($path, $max));
    }

    /** The rows of the first worksheet (a list of lists of strings, the empty cells as '') */
    public static function rows(string $path, int $max = 20000, int $maxCols = self::MAX_COLS): array
    {
        return array_values(self::numbered($path, $max, $maxCols));
    }

    /**
     * The rows of the first worksheet of an .xls workbook that hold something, keyed by their row number (1 = the
     * first row). Fails with a message the user can act on when the file is not one.
     */
    public static function numbered(string $path, int $max = 20000, int $maxCols = self::MAX_COLS): array
    {
        $data = self::load($path);
        $wb = self::workbookStream($data);
        unset($data);
        return self::sheetRows($wb, $max, $maxCols);
    }

    private static function load(string $path): string
    {
        $size = @filesize($path);
        if ($size === false) {
            fail('The file could not be read.');
        }
        if ($size > self::MAX_BYTES) {
            fail('The workbook is too large to read here (' . number_format($size / 1048576, 1) . ' MB). Save it as CSV, or split it into smaller files.');
        }
        $data = (string)file_get_contents($path);
        if (!str_starts_with($data, self::OLE_SIGNATURE) || strlen($data) < 1024) {
            fail('The file is not an Excel 97-2003 workbook (.xls). Save it from Excel as "Excel Workbook (.xlsx)" or as CSV, and choose it again.');
        }
        return $data;
    }

    private static function toCsv(array $numbered): string
    {
        $fh = fopen('php://temp', 'r+');
        $at = 0;
        foreach ($numbered as $r => $line) {
            if ($at > 0) {
                fwrite($fh, str_repeat("\n", max(0, $r - $at - 1)));
            }
            fputcsv($fh, $line, ',', '"', '');
            $at = $r;
        }
        rewind($fh);
        $text = (string)stream_get_contents($fh);
        fclose($fh);
        return $text;
    }

    // ------------------------------------------------------------------ the compound document (OLE2)

    private static function corrupt(): never
    {
        fail('The Excel file is damaged or is not an Excel 97-2003 workbook. Open it in Excel, save it again (as .xlsx or CSV) and choose it again.');
    }

    private static function u32(string $s, int $at): int
    {
        if ($at < 0 || $at + 4 > strlen($s)) {
            self::corrupt();
        }
        return unpack('V', $s, $at)[1];
    }

    private static function u16(string $s, int $at): int
    {
        if ($at < 0 || $at + 2 > strlen($s)) {
            self::corrupt();
        }
        return unpack('v', $s, $at)[1];
    }

    /** The Workbook (BIFF8) or Book (BIFF5/7) stream of the compound document */
    private static function workbookStream(string $data): string
    {
        $shift = self::u16($data, 0x1E);
        $miniShift = self::u16($data, 0x20);
        if (!in_array($shift, [9, 12], true) || $miniShift !== 6) {
            self::corrupt();
        }
        $ss = 1 << $shift;
        $len = strlen($data);
        $sector = static function (int $n) use ($data, $ss, $len): string {
            $at = ($n + 1) * $ss;
            if ($at >= $len) {
                self::corrupt();
            }
            return substr($data, $at, $ss);
        };

        // the allocation table (FAT): its first 109 sectors are listed in the header, the others in the DIFAT sectors
        $fatSectors = [];
        for ($i = 0; $i < 109; $i++) {
            $s = self::u32($data, 0x4C + 4 * $i);
            if ($s < self::LAST_SECTOR) {
                $fatSectors[] = $s;
            }
        }
        $dif = self::u32($data, 0x44);
        $difCount = self::u32($data, 0x48);
        $per = intdiv($ss, 4) - 1;
        $guard = 0;
        while ($dif < self::LAST_SECTOR && $difCount-- > 0) {
            if (++$guard > 5000) {
                self::corrupt();
            }
            $sec = $sector($dif);
            for ($i = 0; $i < $per; $i++) {
                $s = self::u32($sec, 4 * $i);
                if ($s < self::LAST_SECTOR) {
                    $fatSectors[] = $s;
                }
            }
            $dif = self::u32($sec, 4 * $per);
        }
        if (!$fatSectors || count($fatSectors) > intdiv($len, $ss) + 1) {
            self::corrupt();
        }
        $fatBytes = '';
        foreach ($fatSectors as $s) {
            $fatBytes .= $sector($s);
        }
        $fat = array_values(unpack('V*', $fatBytes));
        unset($fatBytes);

        $chain = static function (int $start, array $table, int $limit): array {
            $out = [];
            $seen = [];
            $s = $start;
            while ($s < self::LAST_SECTOR) {
                if (isset($seen[$s]) || count($out) > $limit || !isset($table[$s])) {
                    self::corrupt();
                }
                $seen[$s] = true;
                $out[] = $s;
                $s = $table[$s];
            }
            return $out;
        };
        $maxSectors = intdiv($len, $ss) + 1;
        $read = static function (int $start, int $size) use ($chain, $fat, $sector, $maxSectors): string {
            $bytes = '';
            foreach ($chain($start, $fat, $maxSectors) as $s) {
                $bytes .= $sector($s);
                if (strlen($bytes) >= $size && $size > 0) {
                    break;
                }
            }
            return $size > 0 ? substr($bytes, 0, $size) : $bytes;
        };

        // the directory: 128 bytes an entry; the first is the root, whose stream is the mini stream
        $dir = $read(self::u32($data, 0x30), 0);
        $entries = [];
        for ($at = 0; $at + 128 <= strlen($dir); $at += 128) {
            $nameLen = self::u16($dir, $at + 0x40);
            $type = ord($dir[$at + 0x42]);
            if ($type === 0 || $nameLen < 2 || $nameLen > 64) {
                continue;
            }
            $name = (string)mb_convert_encoding(substr($dir, $at, $nameLen - 2), 'UTF-8', 'UTF-16LE');
            $entries[] = ['name' => $name, 'type' => $type, 'start' => self::u32($dir, $at + 0x74), 'size' => self::u32($dir, $at + 0x78)];
        }
        $root = null;
        $book = null;
        foreach ($entries as $e) {
            if ($e['type'] === 5 && $root === null) {
                $root = $e;
            }
            if ($e['type'] === 2 && in_array(strtolower($e['name']), ['workbook', 'book'], true) && ($book === null || strtolower($e['name']) === 'workbook')) {
                $book = $e;
            }
        }
        if ($book === null) {
            fail('The file holds no Excel workbook. Open it in Excel, save it as "Excel Workbook (.xlsx)" or as CSV, and choose it again.');
        }
        if ($book['size'] > self::MAX_BYTES) {
            self::corrupt();
        }
        $cutoff = self::u32($data, 0x38);
        if ($book['size'] >= $cutoff || $root === null) {
            $stream = $read($book['start'], $book['size']);
        } else {
            // a small stream lives in the mini stream (sectors of 64 bytes, chained by the mini FAT)
            $miniFatStart = self::u32($data, 0x3C);
            $miniFat = $miniFatStart < self::LAST_SECTOR ? array_values(unpack('V*', $read($miniFatStart, 0))) : [];
            $mini = $read($root['start'], $root['size']);
            $stream = '';
            foreach ($chain($book['start'], $miniFat, intdiv(strlen($mini), 64) + 1) as $s) {
                if ($s * 64 + 64 > strlen($mini) + 63) {
                    self::corrupt();
                }
                $stream .= substr($mini, $s * 64, 64);
            }
            $stream = substr($stream, 0, $book['size']);
        }
        if (strlen($stream) < $book['size'] || strlen($stream) < 8) {
            self::corrupt();
        }
        return $stream;
    }

    // ------------------------------------------------------------------ the records (BIFF8, BIFF5/7)

    /** The records of the stream from $pos: [id, body, position after it] */
    private static function record(string $wb, int $pos): ?array
    {
        if ($pos + 4 > strlen($wb)) {
            return null;
        }
        $id = unpack('v', $wb, $pos)[1];
        $n = unpack('v', $wb, $pos + 2)[1];
        return [$id, (string)substr($wb, $pos + 4, $n), $pos + 4 + $n];
    }

    private static function sheetRows(string $wb, int $max, int $maxCols): array
    {
        $first = self::record($wb, 0);
        if ($first === null || !in_array($first[0], [0x0809, 0x0409, 0x0209, 0x0009], true)) {
            self::corrupt();
        }
        if ($first[0] !== 0x0809) {
            fail('The file is an Excel 2 to 4 workbook, too old to read here. Open it in Excel, save it as "Excel Workbook (.xlsx)" or as CSV, and choose it again.');
        }
        $biff8 = self::u16($first[1], 0) >= 0x0600;
        $codepage = 1252;
        $date1904 = false;
        $formats = [];
        $xfFormat = [];
        $sheetPos = null;
        $sst = [];
        $pos = $first[2];
        while (($rec = self::record($wb, $pos)) !== null) {
            [$id, $body, $next] = $rec;
            $pos = $next;
            switch ($id) {
                case 0x000A:   // EOF of the workbook globals
                    break 2;
                case 0x002F:   // FILEPASS
                    fail('The workbook is protected with a password. Open it in Excel, remove the password (File > Info > Protect Workbook), save it and choose it again.');
                case 0x0042:   // CODEPAGE
                    $codepage = self::u16($body, 0);
                    break;
                case 0x0022:   // DATEMODE
                    $date1904 = self::u16($body, 0) === 1;
                    break;
                case 0x041E:   // FORMAT
                    $idx = self::u16($body, 0);
                    $formats[$idx] = $biff8 ? self::uniString($body, 2, 2)[0] : self::byteString($body, 2, 1, $codepage);
                    break;
                case 0x00E0:   // XF: the format of each cell style, in order
                    $xfFormat[] = self::u16($body, 2);
                    break;
                case 0x0085:   // BOUNDSHEET: the first worksheet (not a chart or macro sheet)
                    if ($sheetPos === null && strlen($body) >= 6 && ord($body[5]) === 0) {
                        $sheetPos = self::u32($body, 0);
                    }
                    break;
                case 0x00FC:   // SST, continued in the CONTINUE records after it
                    $chunks = [$body];
                    while (($c = self::record($wb, $pos)) !== null && $c[0] === 0x003C) {
                        $chunks[] = $c[1];
                        $pos = $c[2];
                    }
                    $sst = self::sharedStrings($chunks);
                    break;
            }
        }
        if ($sheetPos === null) {
            fail('The workbook has no worksheet.');
        }
        $dateXf = [];
        $pctXf = [];
        foreach ($xfFormat as $i => $f) {
            if (($f >= 14 && $f <= 22) || ($f >= 45 && $f <= 47) || (isset($formats[$f]) && self::isDateFormat((string)$formats[$f]))) {
                $dateXf[$i] = true;
            } elseif (self::$percentSign && ($f === 9 || $f === 10 || (isset($formats[$f]) && str_contains((string)preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\./', '', (string)$formats[$f]), '%')))) {
                $pctXf[$i] = true;
            }
        }

        $sheet = self::record($wb, $sheetPos);
        if ($sheet === null || $sheet[0] !== 0x0809) {
            self::corrupt();
        }
        $pos = $sheet[2];
        $cells = [];
        $count = 0;
        $pending = null;
        $depth = 0;
        $put = static function (int $r, int $c, string $text) use (&$cells, &$count, $maxCols, $max): void {
            if ($c >= $maxCols || $r >= self::MAX_ROW) {
                return;
            }
            $text = trim($text);
            if ($text === '') {
                return;
            }
            if (!isset($cells[$r])) {
                if (++$count > $max) {
                    fail('The workbook has more than ' . number_format($max) . ' rows. Split it into smaller files.');
                }
            }
            $cells[$r][$c] = $text;
        };
        $num = fn(float $v, int $xf): string => isset($pctXf[$xf]) && is_finite($v)
            ? rtrim(rtrim(number_format($v * 100, 6, '.', ''), '0'), '.') . '%'
            : self::numberText($v, isset($dateXf[$xf]), $date1904);
        while (($rec = self::record($wb, $pos)) !== null) {
            [$id, $b, $next] = $rec;
            $pos = $next;
            if ($id === 0x0809) {
                $depth++;   // a chart inside the worksheet: its records are skipped
                continue;
            }
            if ($id === 0x000A) {
                if ($depth-- === 0) {
                    break;
                }
                continue;
            }
            if ($depth > 0) {
                continue;
            }
            switch ($id) {
                case 0x00FD:   // LABELSST
                    if (strlen($b) >= 10) {
                        $put(self::u16($b, 0), self::u16($b, 2), (string)($sst[self::u32($b, 6)] ?? ''));
                    }
                    break;
                case 0x0204:   // LABEL
                case 0x00D6:   // RSTRING
                    if (strlen($b) >= 8) {
                        $put(self::u16($b, 0), self::u16($b, 2), $biff8 ? self::uniString($b, 6, 2)[0] : self::byteString($b, 6, 2, $codepage));
                    }
                    break;
                case 0x0203:   // NUMBER
                    if (strlen($b) >= 14) {
                        $put(self::u16($b, 0), self::u16($b, 2), $num(unpack('e', $b, 6)[1], self::u16($b, 4)));
                    }
                    break;
                case 0x027E:   // RK
                    if (strlen($b) >= 10) {
                        $put(self::u16($b, 0), self::u16($b, 2), $num(self::rk(self::u32($b, 6)), self::u16($b, 4)));
                    }
                    break;
                case 0x00BD:   // MULRK: several RK cells of a row
                    $r = self::u16($b, 0);
                    $c = self::u16($b, 2);
                    for ($at = 4; $at + 6 <= strlen($b) - 2; $at += 6, $c++) {
                        $put($r, $c, $num(self::rk(self::u32($b, $at + 2)), self::u16($b, $at)));
                    }
                    break;
                case 0x0006:   // FORMULA: its last result
                    if (strlen($b) < 14) {
                        break;
                    }
                    $r = self::u16($b, 0);
                    $c = self::u16($b, 2);
                    if (substr($b, 12, 2) === "\xFF\xFF") {
                        $kind = ord($b[6]);
                        if ($kind === 0) {
                            $pending = [$r, $c];   // the text is in the STRING record that follows
                        } elseif ($kind === 1) {
                            $put($r, $c, ord($b[8]) ? 'TRUE' : 'FALSE');
                        }
                    } else {
                        $put($r, $c, $num(unpack('e', $b, 6)[1], self::u16($b, 4)));
                    }
                    break;
                case 0x0207:   // STRING: the text result of the formula before it
                    if ($pending !== null) {
                        $put($pending[0], $pending[1], $biff8 ? self::uniString($b, 0, 2)[0] : self::byteString($b, 0, 2, $codepage));
                        $pending = null;
                    }
                    break;
                case 0x0205:   // BOOLERR
                    if (strlen($b) >= 8 && ord($b[7]) === 0) {
                        $put(self::u16($b, 0), self::u16($b, 2), ord($b[6]) ? 'TRUE' : 'FALSE');
                    }
                    break;
            }
        }
        ksort($cells);
        $rows = [];
        foreach ($cells as $r => $line) {
            $out = [];
            for ($i = 0, $n = max(array_keys($line)); $i <= $n; $i++) {
                $out[] = $line[$i] ?? '';
            }
            $rows[$r + 1] = $out;
        }
        return $rows;
    }

    /**
     * A BIFF8 string at $at: its length ($lenBytes: 1 or 2 bytes), its option flags (bit 0: two bytes a character;
     * bit 2: extended data; bit 3: formatting runs), then its characters. Returns [text, position after it].
     */
    private static function uniString(string $s, int $at, int $lenBytes): array
    {
        if ($at + $lenBytes + 1 > strlen($s)) {
            return ['', strlen($s)];
        }
        $n = $lenBytes === 1 ? ord($s[$at]) : self::u16($s, $at);
        $at += $lenBytes;
        $flags = ord($s[$at++]);
        $runs = 0;
        $ext = 0;
        if ($flags & 0x08) {
            $runs = self::u16($s, $at);
            $at += 2;
        }
        if ($flags & 0x04) {
            $ext = self::u32($s, $at);
            $at += 4;
        }
        $bytes = ($flags & 0x01) ? $n * 2 : $n;
        $raw = (string)substr($s, $at, $bytes);
        $text = ($flags & 0x01) ? (string)mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') : (string)mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
        return [$text, $at + $bytes + 4 * $runs + $ext];
    }

    /** A BIFF5/7 string: its length (1 or 2 bytes) and its bytes in the workbook's code page */
    private static function byteString(string $s, int $at, int $lenBytes, int $codepage): string
    {
        if ($at + $lenBytes > strlen($s)) {
            return '';
        }
        $n = $lenBytes === 1 ? ord($s[$at]) : self::u16($s, $at);
        $raw = (string)substr($s, $at + $lenBytes, $n);
        if ($codepage === 1200) {
            return (string)mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE');
        }
        $enc = in_array($codepage, [1250, 1251, 1252, 1253, 1254, 1255, 1256, 1257, 1258], true) ? 'Windows-' . $codepage : 'Windows-1252';
        if ($codepage === 10000 || $codepage === 32768) {
            $enc = 'macintosh';
        }
        $out = @mb_convert_encoding($raw, 'UTF-8', $enc);
        return is_string($out) ? $out : (string)mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
    }

    /**
     * The shared strings of the SST record and the CONTINUE records after it. A string may run on into the next
     * record: its characters go on after a new option byte (one or two bytes a character from there on); its
     * formatting runs and extended data go on as they are.
     */
    private static function sharedStrings(array $chunks): array
    {
        $out = [];
        $ci = 0;
        $at = 8;
        $chunk = (string)($chunks[0] ?? '');
        if (strlen($chunk) < 8) {
            return $out;
        }
        $unique = self::u32($chunk, 4);
        // bytes across the records, for the parts of a string that are not its characters
        $take = static function (int $n) use (&$chunks, &$ci, &$at, &$chunk): string {
            $got = '';
            while ($n > 0) {
                if ($at >= strlen($chunk)) {
                    if (!isset($chunks[$ci + 1])) {
                        return $got;
                    }
                    $chunk = (string)$chunks[++$ci];
                    $at = 0;
                    continue;
                }
                $part = (string)substr($chunk, $at, $n);
                $got .= $part;
                $at += strlen($part);
                $n -= strlen($part);
            }
            return $got;
        };
        for ($i = 0; $i < $unique; $i++) {
            if ($at >= strlen($chunk)) {
                if (!isset($chunks[$ci + 1])) {
                    break;
                }
                $chunk = (string)$chunks[++$ci];
                $at = 0;
            }
            $head = $take(3);
            if (strlen($head) < 3) {
                break;
            }
            $n = unpack('v', $head)[1];
            $flags = ord($head[2]);
            $runs = ($flags & 0x08) ? unpack('v', str_pad($take(2), 2, "\0"))[1] : 0;
            $ext = ($flags & 0x04) ? unpack('V', str_pad($take(4), 4, "\0"))[1] : 0;
            $wide = (bool)($flags & 0x01);
            $text = '';
            $left = $n;
            while ($left > 0) {
                if ($at >= strlen($chunk)) {
                    if (!isset($chunks[$ci + 1])) {
                        break;
                    }
                    $chunk = (string)$chunks[++$ci];
                    // the characters go on after an option byte of their own
                    $wide = (bool)(ord($chunk[0] ?? "\0") & 0x01);
                    $at = 1;
                    continue;
                }
                $per = $wide ? 2 : 1;
                $fit = min($left, intdiv(strlen($chunk) - $at, $per));
                if ($fit <= 0) {
                    $at = strlen($chunk);
                    continue;
                }
                $raw = (string)substr($chunk, $at, $fit * $per);
                $text .= $wide ? (string)mb_convert_encoding($raw, 'UTF-8', 'UTF-16LE') : (string)mb_convert_encoding($raw, 'UTF-8', 'ISO-8859-1');
                $at += $fit * $per;
                $left -= $fit;
            }
            if ($runs || $ext) {
                $take(4 * $runs + $ext);
            }
            $out[] = $text;
        }
        return $out;
    }

    /** An RK number: a 30-bit integer or the top 30 bits of a double, divided by 100 when bit 0 is set */
    private static function rk(int $v): float
    {
        if ($v & 0x02) {
            $n = $v >> 2;
            if ($n & 0x20000000) {
                $n -= 0x40000000;   // negative (30-bit two's complement)
            }
            $f = (float)$n;
        } else {
            $f = unpack('e', pack('V2', 0, $v & 0xFFFFFFFC))[1];
        }
        return ($v & 0x01) ? $f / 100 : $f;
    }

    /** A number as Excel shows it (15 significant digits), a date as YYYY-MM-DD */
    private static function numberText(float $v, bool $isDate, bool $date1904): string
    {
        if (!is_finite($v)) {
            return '';
        }
        if ($isDate && $v > 0 && $v < 2958466) {
            $days = (int)floor($v) + ($date1904 ? 1462 : 0);
            return gmdate('Y-m-d', ($days - 25569) * 86400);
        }
        if (floor($v) === $v && abs($v) < 1e15) {
            return number_format($v, 0, '.', '');
        }
        return sprintf('%.15G', $v);
    }

    /** A number format that shows a date (d, m or y outside quoted text, colors and escapes; not a number pattern) */
    private static function isDateFormat(string $code): bool
    {
        $code = (string)preg_replace('/"[^"]*"|\[[^\]]*\]|\\\\.|_.|\*./', '', $code);
        return (bool)preg_match('/[dmy]/i', $code) && !preg_match('/^[#0.,%\s]+$/', $code);
    }

    // ------------------------------------------------------------------ an HTML table or an XML Spreadsheet 2003 saved as .xls

    /** The rows of the first table of an HTML file (what some programs save as .xls) */
    private static function htmlRows(string $path, int $max): array
    {
        $html = (string)file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (strlen($html) > self::MAX_BYTES) {
            fail('The file is too large to read here. Save it as CSV, or split it into smaller files.');
        }
        if (!mb_check_encoding($html, 'UTF-8')) {
            $html = (string)mb_convert_encoding($html, 'UTF-8', 'Windows-1252');
        }
        $doc = new DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        $table = $doc->getElementsByTagName('table')->item(0);
        if ($table === null) {
            fail('The file holds no table. Save it from Excel as "Excel Workbook (.xlsx)" or as CSV, and choose it again.');
        }
        $rows = [];
        $n = 0;
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $n++;
            $line = [];
            foreach ($tr->childNodes as $td) {
                if (!$td instanceof DOMElement || !in_array(strtolower($td->nodeName), ['td', 'th'], true)) {
                    continue;
                }
                $line[] = trim((string)preg_replace('/\s+/u', ' ', $td->textContent));
                for ($k = (int)$td->getAttribute('colspan'); $k > 1; $k--) {
                    $line[] = '';
                }
            }
            $line = array_slice($line, 0, self::MAX_COLS);
            while ($line && end($line) === '') {
                array_pop($line);
            }
            if (!$line) {
                continue;
            }
            $rows[$n] = $line;
            if (count($rows) > $max) {
                fail('The file has more than ' . number_format($max) . ' rows. Split it into smaller files.');
            }
        }
        return $rows;
    }

    /** The rows of the first worksheet of an XML Spreadsheet 2003 file */
    private static function xmlRows(string $path, int $max): array
    {
        $xml = (string)file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if (strlen($xml) > self::MAX_BYTES) {
            fail('The file is too large to read here. Save it as CSV, or split it into smaller files.');
        }
        $prev = libxml_use_internal_errors(true);
        $doc = simplexml_load_string($xml, SimpleXMLElement::class, LIBXML_NONET | LIBXML_COMPACT);
        libxml_use_internal_errors($prev);
        $ns = 'urn:schemas-microsoft-com:office:spreadsheet';
        if ($doc === false) {
            fail('The XML spreadsheet could not be read. Save it from Excel as "Excel Workbook (.xlsx)" or as CSV, and choose it again.');
        }
        $ws = $doc->children($ns)->Worksheet[0] ?? null;
        $table = $ws?->children($ns)->Table[0] ?? null;
        if ($table === null) {
            fail('The workbook has no worksheet.');
        }
        $rows = [];
        $r = 0;
        foreach ($table->children($ns)->Row as $row) {
            $ri = (int)($row->attributes($ns)['Index'] ?? 0);
            $r = $ri > 0 ? $ri : $r + 1;
            $line = [];
            $c = 0;
            foreach ($row->children($ns)->Cell as $cell) {
                $ci = (int)($cell->attributes($ns)['Index'] ?? 0);
                $c = $ci > 0 ? $ci : $c + 1;
                if ($c > self::MAX_COLS) {
                    break;
                }
                $data = $cell->children($ns)->Data[0] ?? null;
                $v = $data === null ? '' : trim((string)$data);
                if ($data !== null && (string)($data->attributes($ns)['Type'] ?? '') === 'DateTime' && preg_match('/^\d{4}-\d\d-\d\d/', $v)) {
                    $v = substr($v, 0, 10);
                }
                $line[$c - 1] = $v;
            }
            $line = array_filter($line, fn($v) => $v !== '');
            if (!$line) {
                continue;
            }
            $out = [];
            for ($i = 0, $n = max(array_keys($line)); $i <= $n; $i++) {
                $out[] = $line[$i] ?? '';
            }
            $rows[$r] = $out;
            if (count($rows) > $max) {
                fail('The file has more than ' . number_format($max) . ' rows. Split it into smaller files.');
            }
        }
        return $rows;
    }
}
