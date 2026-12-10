<?php
declare(strict_types=1);

/**
 * The Certificate of Time Deposit (version 79, workbook v36): the design of the cooperative's certificate, drawn as
 * one SVG on a landscape letter page (11 x 8.5 in), so it prints the same on every printer and scales on the screen:
 *
 *   the gold frame (a guilloche band, a rosette in each corner), the inner border with its corner curls and
 *   diamonds, a rosette watermark; the company logo (left) and the cooperative movement's coop mark (right); the
 *   cooperative's name (the first word large, the rest under it) and address; CERTIFICATE OF TIME DEPOSIT;
 *   Account No. and Certificate No.; "This is to certify that ... has placed with the Cooperative a time deposit in
 *   the amount of ... (PHP ...)"; Term, Rate per Annum, Date of Deposit and Maturity Date; the Treasurer and the
 *   General Manager, with the gold seal of the cooperative between them.
 *
 * The values are written on the lines of the design. The fonts are Cinzel and Cormorant Garamond (SIL Open Font
 * License), kept with the program in assets/fonts/certificate, so no internet connection is needed. The company logo
 * is the one of System Administration > Company, Security & Closing Date; without one, the cooperative's initials are
 * drawn in a ring in its place.
 */
final class TdCertificate
{
    private const INK = '#1c2a5c';          // the values written on the lines
    private const BLUE = '#2b3aa3';         // the cooperative's name
    private const RED = '#bf271e';          // the title, the certificate no. line
    private const BROWN = '#5a3d22';        // the labels
    private const GOLD_D = '#8c5a26';
    private const GOLD = '#c89443';
    private const GOLD_L = '#f1d79e';

    /** The @font-face rules of the certificate's fonts */
    public static function fontCss(): string
    {
        $f = fn(string $file) => asset('fonts/certificate/' . $file);
        return "@font-face{font-family:'TdcCinzel';font-style:normal;font-weight:500;font-display:block;src:url('" . $f('cinzel-latin-500-normal.woff2') . "') format('woff2')}"
            . "@font-face{font-family:'TdcCinzel';font-style:normal;font-weight:700;font-display:block;src:url('" . $f('cinzel-latin-700-normal.woff2') . "') format('woff2')}"
            . "@font-face{font-family:'TdcGaramond';font-style:italic;font-weight:500;font-display:block;src:url('" . $f('cormorant-garamond-latin-500-italic.woff2') . "') format('woff2')}"
            . "@font-face{font-family:'TdcGaramond';font-style:italic;font-weight:600;font-display:block;src:url('" . $f('cormorant-garamond-latin-600-italic.woff2') . "') format('woff2')}"
            . "@font-face{font-family:'TdcGaramond';font-style:normal;font-weight:600;font-display:block;src:url('" . $f('cormorant-garamond-latin-600-normal.woff2') . "') format('woff2')}";
    }

    /** The cooperative's name as the heading shows it: [the large name, the line under it] */
    public static function nameParts(string $name): array
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name));
        $words = $name === '' ? [] : explode(' ', $name);
        // "COWASCO MULTI-PURPOSE COOPERATIVE": COWASCO, Multi-Purpose Cooperative; a name without "Cooperative" is one line
        $at = null;
        foreach ($words as $i => $w) {
            if (preg_match('/^(co-?operative|cooperative|coop)\b/i', $w)) {
                $at = $i;
                break;
            }
        }
        if ($at === null || $at === 0) {
            return [$name, ''];
        }
        $typeFrom = $at;
        // the kind of cooperative before the word "Cooperative" (Multi-Purpose, Credit, Transport ...) goes with it
        if ($at >= 2) {
            $typeFrom = $at - 1;
        }
        $big = implode(' ', array_slice($words, 0, $typeFrom));
        $small = implode(' ', array_slice($words, $typeFrom));
        $tc = fn(string $s) => preg_replace_callback('/\b(\p{L})(\p{L}*)/u', fn($m) => mb_strtoupper($m[1]) . mb_strtolower($m[2]), $s);
        return [$big, $tc($small)];
    }

    /** "Ma. Nilda V. Abac": the member's name in the order it is said (a joint or institutional member as on file) */
    public static function memberName(array $m): string
    {
        $first = trim((string)($m['first_name'] ?? ''));
        $last = trim((string)($m['last_name'] ?? ''));
        if ($first === '' || $last === '' || ($m['member_kind'] ?? 'individual') !== 'individual') {
            return trim((string)$m['full_name']);
        }
        $mid = trim((string)($m['middle_name'] ?? ''));
        if ($mid !== '' && !str_ends_with($mid, '.') && mb_strlen($mid) > 2) {
            $mid = mb_substr($mid, 0, 1) . '.';
        }
        return trim(implode(' ', array_filter([$first, $mid, $last, trim((string)($m['suffix'] ?? ''))], fn($v) => $v !== '')));
    }

    /** "Fifty Thousand Pesos and 00/100 Only" */
    public static function words(string $amount): string
    {
        $w = ucwords(amount_in_words((float)$amount));
        return str_replace([' And ', '/100 Only'], [' and ', '/100 Only'], $w);
    }

    private static function n(float $v): string
    {
        return rtrim(rtrim(sprintf('%.2f', $v), '0'), '.');
    }

    /** A font size that keeps a text on its line: the size wanted, smaller for a long text (average glyph $em) */
    private static function fit(string $text, float $width, float $size, float $em, float $min): float
    {
        $len = max(1, mb_strlen($text));
        return max($min, min($size, $width / ($len * $em)));
    }

    private static function text(float $x, float $y, string $text, array $a = []): string
    {
        $attr = '';
        foreach ($a as $k => $v) {
            $attr .= ' ' . $k . '="' . h((string)$v) . '"';
        }
        return '<text x="' . self::n($x) . '" y="' . self::n($y) . '"' . $attr . '>' . h($text) . '</text>';
    }

    /** A spirograph rosette (the corners, the watermark, the seal): a closed path centred on 0,0 */
    private static function rosette(float $r, int $petals, float $depth, int $loops, int $points): string
    {
        $d = '';
        for ($i = 0; $i <= $points; $i++) {
            $t = 2 * M_PI * $loops * $i / $points;
            $rr = $r * (1 - $depth + $depth * cos($petals * $t / $loops));
            $x = $rr * cos($t);
            $y = $rr * sin($t);
            $d .= ($i ? 'L' : 'M') . sprintf('%.2f %.2f', $x, $y);
        }
        return $d . 'Z';
    }

    /** One tile of the guilloche band: six sine waves of one period, crossing */
    private static function bandTile(float $w, float $h): string
    {
        $out = '';
        $mid = $h / 2;
        $amp = $h / 2 - 1.6;
        foreach ([0, 90, 180, 270] as $ph) {
            $d = '';
            for ($i = 0; $i <= 20; $i++) {
                $x = $w * $i / 20;
                $y = $mid + $amp * sin(2 * M_PI * $x / $w + deg2rad($ph));
                $d .= ($i ? 'L' : 'M') . sprintf('%.2f %.2f', $x, $y);
            }
            $out .= '<path d="' . $d . '"/>';
        }
        return $out;
    }

    /**
     * The certificate of a placement (TimeDeposits::placement()), its member (Coop::member()), as SVG.
     */
    public static function svg(array $td, array $m): string
    {
        $W = 1100;
        $H = 850;
        [$big, $small] = self::nameParts(Coop::coopName());
        $s = Settings::all();
        $address = trim((string)($s['company_address'] ?? ''));
        $logo = Logo::path() ? Logo::url() : '';
        $coopMark = asset('img/certificate/coop-mark.png');
        $name = self::memberName($m);
        $words = self::words((string)$td['principal']);
        $term = trim((string)$td['term_label']) !== '' ? (string)$td['term_label'] : (int)$td['term_days'] . ' days';
        $rate = Dec::fix($td['rate'], 2) . '%';
        if (Dec::cmp($td['rate'], Dec::fix($td['rate'], 2)) !== 0) {
            $rate = rtrim(rtrim(Dec::fix($td['rate'], 4), '0'), '.') . '%';
        }
        $long = fn(string $d) => $d !== '' && valid_date($d) ? date('F j, Y', strtotime($d)) : '';
        $treasurer = trim((string)Coop::setting('signatory_treasurer'));
        $gm = trim((string)Coop::setting('signatory_gm'));
        $serif = "'TdcGaramond', 'Cormorant Garamond', Garamond, Georgia, serif";
        $caps = "'TdcCinzel', Cinzel, 'Trajan Pro', Georgia, serif";

        $o = '<svg class="tdc-svg" xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $W . ' ' . $H . '" role="img" aria-label="' . h('Certificate of Time Deposit ' . $td['certificate_no'] . ', ' . $name) . '">';
        // ---------------------------------------------------------------- the paints
        $o .= '<defs>'
            . '<radialGradient id="tdcPaper" cx="50%" cy="48%" r="70%"><stop offset="0" stop-color="#fffdf7"/><stop offset=".62" stop-color="#fbf4e5"/><stop offset="1" stop-color="#f2e3c4"/></radialGradient>'
            . '<linearGradient id="tdcBand" x1="0" y1="0" x2="0" y2="1"><stop offset="0" stop-color="#e9cf98"/><stop offset=".5" stop-color="#f7e8c6"/><stop offset="1" stop-color="#e2c286"/></linearGradient>'
            . '<linearGradient id="tdcBandV" x1="0" y1="0" x2="1" y2="0"><stop offset="0" stop-color="#e9cf98"/><stop offset=".5" stop-color="#f7e8c6"/><stop offset="1" stop-color="#e2c286"/></linearGradient>'
            . '<linearGradient id="tdcGoldLine" x1="0" y1="0" x2="1" y2="1"><stop offset="0" stop-color="#9a6a2e"/><stop offset=".45" stop-color="#d9b36d"/><stop offset="1" stop-color="#8a5a24"/></linearGradient>'
            . '<radialGradient id="tdcCorner" cx="50%" cy="50%" r="60%"><stop offset="0" stop-color="#fff6e2"/><stop offset="1" stop-color="#e8cf9d"/></radialGradient>'
            . '<radialGradient id="tdcSeal" cx="42%" cy="38%" r="68%"><stop offset="0" stop-color="#fbe7ad"/><stop offset=".45" stop-color="#e2b45e"/><stop offset=".8" stop-color="#bf8838"/><stop offset="1" stop-color="#9c6a27"/></radialGradient>'
            . '<radialGradient id="tdcSealIn" cx="45%" cy="40%" r="65%"><stop offset="0" stop-color="#f8dc98"/><stop offset="1" stop-color="#c99545"/></radialGradient>'
            . '<pattern id="tdcGh" width="11" height="20" patternUnits="userSpaceOnUse"><g fill="none" stroke="#9a6a32" stroke-width=".5">' . self::bandTile(11, 20) . '</g></pattern>'
            . '<pattern id="tdcGv" width="20" height="11" patternUnits="userSpaceOnUse"><g fill="none" stroke="#9a6a32" stroke-width=".5" transform="rotate(90) translate(0 -20)">' . self::bandTile(11, 20) . '</g></pattern>'
            . '<filter id="tdcSoft" x="-5%" y="-20%" width="110%" height="140%"><feDropShadow dx="0" dy=".8" stdDeviation=".7" flood-color="#5a4320" flood-opacity=".25"/></filter>'
            . '<path id="tdcSealText" d="M 0 43 A 43 43 0 1 1 0 -43 A 43 43 0 1 1 0 43"/>'
            . '<g id="tdcRose" fill="none" stroke="#9b6a31" stroke-width=".4"><path d="' . self::rosette(24, 26, .4, 11, 1400) . '"/><circle r="7" fill="#fbecc8" stroke="#8c5a26" stroke-width=".9"/><circle r="4.2" fill="none" stroke="#8c5a26" stroke-width=".7"/><circle r="1.9" fill="#8c5a26" stroke="none"/></g>'
            . '<g id="tdcDia"><path d="M0 -3.6 L3.6 0 L0 3.6 L-3.6 0 Z" fill="#a8742f"/></g>'
            . '</defs>';
        // ---------------------------------------------------------------- the paper and the frame
        $o .= '<rect width="' . $W . '" height="' . $H . '" fill="url(#tdcPaper)"/>';
        $O = 22;
        $B = 60;        // the frame band, corner square side
        $in = $O + $B;  // where the paper inside the frame starts
        // the guilloche strip all around, between thin lines (as on the design: a thick outer line, a thin line, the
        // strip, a thin line and a thick inner line)
        $S1 = 20;       // the strip, inset from the outer line
        $S2 = 40;
        $strip = function (string $fill) use ($O, $B, $W, $H, $S1, $S2): string {
            $w = $W - 2 * ($O + $B);
            $h = $H - 2 * ($O + $B);
            $t = $S2 - $S1;
            return '<rect x="' . ($O + $B) . '" y="' . ($O + $S1) . '" width="' . $w . '" height="' . $t . '" fill="' . $fill . '"/>'
                . '<rect x="' . ($O + $B) . '" y="' . ($H - $O - $S2) . '" width="' . $w . '" height="' . $t . '" fill="' . $fill . '"/>'
                . '<rect x="' . ($O + $S1) . '" y="' . ($O + $B) . '" width="' . $t . '" height="' . $h . '" fill="' . $fill . '"/>'
                . '<rect x="' . ($W - $O - $S2) . '" y="' . ($O + $B) . '" width="' . $t . '" height="' . $h . '" fill="' . $fill . '"/>';
        };
        $o .= $strip('#f3e2bd');
        $o .= '<g transform="translate(0 ' . ($O + $S1) . ')"><rect x="' . ($O + $B) . '" width="' . ($W - 2 * ($O + $B)) . '" height="' . ($S2 - $S1) . '" fill="url(#tdcGh)"/></g>'
            . '<g transform="translate(0 ' . ($H - $O - $S2) . ')"><rect x="' . ($O + $B) . '" width="' . ($W - 2 * ($O + $B)) . '" height="' . ($S2 - $S1) . '" fill="url(#tdcGh)"/></g>'
            . '<g transform="translate(' . ($O + $S1) . ' 0)"><rect y="' . ($O + $B) . '" width="' . ($S2 - $S1) . '" height="' . ($H - 2 * ($O + $B)) . '" fill="url(#tdcGv)"/></g>'
            . '<g transform="translate(' . ($W - $O - $S2) . ' 0)"><rect y="' . ($O + $B) . '" width="' . ($S2 - $S1) . '" height="' . ($H - 2 * ($O + $B)) . '" fill="url(#tdcGv)"/></g>';
        $line = fn(float $inset, float $w, string $col) => '<rect x="' . self::n($O + $inset) . '" y="' . self::n($O + $inset) . '" width="' . self::n($W - 2 * ($O + $inset)) . '" height="' . self::n($H - 2 * ($O + $inset)) . '" fill="none" stroke="' . $col . '" stroke-width="' . $w . '"/>';
        $o .= $line(0, 2.6, 'url(#tdcGoldLine)') . $line(7, .8, self::GOLD) . $line($S1, .7, self::GOLD_D) . $line($S2, .7, self::GOLD_D) . $line(52, .8, self::GOLD) . $line(58, 2.4, 'url(#tdcGoldLine)');
        // the corner squares, each with a rosette
        foreach ([[$O, $O], [$W - $O - $B, $O], [$O, $H - $O - $B], [$W - $O - $B, $H - $O - $B]] as [$x, $y]) {
            $o .= '<rect x="' . $x . '" y="' . $y . '" width="' . $B . '" height="' . $B . '" fill="url(#tdcCorner)" stroke="' . self::GOLD_D . '" stroke-width="1.6"/>'
                . '<rect x="' . ($x + 4) . '" y="' . ($y + 4) . '" width="' . ($B - 8) . '" height="' . ($B - 8) . '" fill="none" stroke="' . self::GOLD . '" stroke-width=".8"/>'
                . '<use href="#tdcRose" x="' . ($x + $B / 2) . '" y="' . ($y + $B / 2) . '"/>';
        }
        // the inner border: curled corners, diamonds at the corners and in the middle of the top and the bottom
        $L = 91;
        $T = 91;
        $R = $W - 91;
        $Bt = $H - 92;
        $c = 13;
        $o .= '<path d="M' . ($L + $c) . ' ' . $T . 'H' . ($R - $c) . 'A' . $c . ' ' . $c . ' 0 0 0 ' . $R . ' ' . ($T + $c) . 'V' . ($Bt - $c) . 'A' . $c . ' ' . $c . ' 0 0 0 ' . ($R - $c) . ' ' . $Bt
            . 'H' . ($L + $c) . 'A' . $c . ' ' . $c . ' 0 0 0 ' . $L . ' ' . ($Bt - $c) . 'V' . ($T + $c) . 'A' . $c . ' ' . $c . ' 0 0 0 ' . ($L + $c) . ' ' . $T . 'Z" fill="none" stroke="#b78a4e" stroke-width="1"/>';
        foreach ([[$L - 4, $T - 4], [$R + 4, $T - 4], [$L - 4, $Bt + 4], [$R + 4, $Bt + 4], [$W / 2, $T], [$W / 2, $Bt]] as [$x, $y]) {
            $o .= '<use href="#tdcDia" x="' . $x . '" y="' . $y . '"/>';
        }
        // the watermark
        $o .= '<g transform="translate(550 470)" fill="none" stroke="#c7a165" opacity=".2"><path d="' . self::rosette(178, 36, .5, 11, 2600) . '" stroke-width=".55"/>'
            . '<path d="' . self::rosette(92, 24, .45, 7, 1400) . '" stroke-width=".5"/><circle r="182" stroke-width=".8"/></g>';

        // ---------------------------------------------------------------- the heading
        if ($logo !== '') {
            $o .= '<image href="' . h($logo) . '" x="136" y="102" width="120" height="120" preserveAspectRatio="xMidYMid meet"/>';
        } else {
            // no company logo: the initials of the cooperative in a ring
            $ini = mb_strtoupper(mb_substr(preg_replace('/[^\p{L}]/u', '', $big) ?: 'C', 0, 3));
            $o .= '<g transform="translate(196 162)"><circle r="55" fill="#fff" stroke="' . self::BLUE . '" stroke-width="3"/><circle r="49" fill="none" stroke="' . self::BLUE . '" stroke-width=".8"/>'
                . self::text(0, 13, $ini, ['text-anchor' => 'middle', 'font-family' => $caps, 'font-weight' => '700', 'font-size' => mb_strlen($ini) > 2 ? '30' : '38', 'fill' => self::BLUE]) . '</g>';
        }
        $o .= '<image href="' . h($coopMark) . '" x="842" y="113" width="124" height="104" preserveAspectRatio="xMidYMid meet"/>';
        $bigSize = self::fit($big, 560, 58, .78, 30);
        $o .= self::text(550, 156, mb_strtoupper($big), ['text-anchor' => 'middle', 'font-family' => $caps, 'font-weight' => '700', 'font-size' => self::n($bigSize), 'letter-spacing' => '3', 'fill' => self::BLUE, 'filter' => 'url(#tdcSoft)']);
        if ($small !== '') {
            $o .= self::text(550, 190, $small, ['text-anchor' => 'middle', 'font-family' => $caps, 'font-weight' => '700', 'font-size' => self::n(self::fit($small, 560, 19.5, .72, 12)), 'letter-spacing' => '4.2', 'fill' => self::BLUE]);
        }
        if ($address !== '') {
            $o .= self::text(550, 217, $address, ['text-anchor' => 'middle', 'font-family' => $serif, 'font-style' => 'italic', 'font-weight' => '500', 'font-size' => self::n(self::fit($address, 560, 16.5, .42, 11)), 'fill' => '#4a3d32']);
        }
        $o .= '<g transform="translate(550 238)"><path d="M0 -4.2 L4.2 0 L0 4.2 L-4.2 0 Z" fill="none" stroke="#a8742f" stroke-width="1"/><circle cx="-10" r="1.4" fill="#a8742f"/><circle cx="10" r="1.4" fill="#a8742f"/><circle r="1.3" fill="#a8742f"/></g>';
        // the title between its flourishes
        $o .= self::text(550, 287, 'Certificate of Time Deposit', ['text-anchor' => 'middle', 'font-family' => $caps, 'font-weight' => '700', 'font-size' => '39.5', 'letter-spacing' => '1.2', 'fill' => self::RED, 'filter' => 'url(#tdcSoft)']);
        foreach ([[118, 207, 1], [982, 893, -1]] as [$a, $b, $dir]) {
            $o .= '<g stroke="#c2453c" stroke-width=".9" fill="#c2453c">'
                . '<line x1="' . $a . '" y1="276" x2="' . $b . '" y2="276"/>'
                . '<line x1="' . ($a + $dir * 30) . '" y1="273" x2="' . ($b - $dir * 6) . '" y2="273" stroke-width=".6"/>'
                . '<line x1="' . ($a + $dir * 30) . '" y1="279" x2="' . ($b - $dir * 6) . '" y2="279" stroke-width=".6"/>'
                . '<path d="M' . ($b - $dir * 2) . ' 276 l' . ($dir * 4) . ' -3.5 l' . ($dir * 4) . ' 3.5 l' . (-$dir * 4) . ' 3.5 Z"/><circle cx="' . ($b + $dir * 15) . '" cy="276" r="1.5"/></g>';
        }

        // ---------------------------------------------------------------- the account, the certificate no.
        $label = fn(float $x, float $y, string $t, string $anchor = 'start', float $size = 12.5) => self::text($x, $y, $t, ['text-anchor' => $anchor, 'font-family' => $caps, 'font-weight' => '700', 'font-size' => self::n($size), 'letter-spacing' => '1.6', 'fill' => self::BROWN]);
        $value = fn(float $x, float $y, string $t, float $width, float $size, string $style = 'normal') => self::text($x, $y, $t, ['text-anchor' => 'middle', 'font-family' => $serif, 'font-style' => $style, 'font-weight' => '600',
            'font-size' => self::n(self::fit($t, $width, $size, $style === 'italic' ? .4 : .46, 9)), 'fill' => self::INK, 'style' => 'font-variant-numeric:lining-nums']);
        $rule = fn(float $x1, float $x2, float $y, string $col = '#4d3b2c', float $w = .9) => '<line x1="' . self::n($x1) . '" y1="' . self::n($y) . '" x2="' . self::n($x2) . '" y2="' . self::n($y) . '" stroke="' . $col . '" stroke-width="' . $w . '"/>';
        $o .= $label(126, 343, 'Account No.') . $rule(232, 392, 348) . $value(312, 342, (string)$td['account_no'], 150, 17.5);
        $o .= $label(686, 343, 'Certificate No.') . $rule(814, 972, 348, '#b23a2e', 1.1) . $value(893, 342, (string)$td['certificate_no'], 150, 17.5);
        // ---------------------------------------------------------------- the clause
        $clause = ['text-anchor' => 'middle', 'font-family' => $serif, 'font-style' => 'italic', 'font-weight' => '500', 'font-size' => '22', 'fill' => '#2f2620'];
        $o .= self::text(550, 389, 'This is to certify that', $clause);
        $o .= $rule(216, 884, 437) . $value(550, 430, $name, 650, 30, 'italic');
        $o .= self::text(550, 467, 'has placed with the Cooperative a time deposit in the amount of', $clause);
        $o .= $rule(170, 712, 519) . $value(441, 512, $words, 530, 19, 'italic');
        $o .= self::text(731, 513, '(', ['font-family' => $serif, 'font-size' => '24', 'fill' => '#2f2620'])
            . self::text(738, 513, "\u{20B1}", ['font-family' => "'DejaVu Serif', Georgia, 'Times New Roman', serif", 'font-size' => '17', 'fill' => '#2f2620'])
            . $rule(757, 913, 519) . $value(835, 512, Dec::money($td['principal']), 150, 20)
            . self::text(919, 513, ')', ['font-family' => $serif, 'font-size' => '24', 'fill' => '#2f2620']);
        // ---------------------------------------------------------------- term, rate, dates
        foreach ([[147, 322, 'Term', $term], [357, 532, 'Rate per Annum', $rate], [568, 743, 'Date of Deposit', $long((string)$td['placement_date'])], [778, 953, 'Maturity Date', $long((string)$td['maturity_date'])]] as [$x1, $x2, $lab, $val]) {
            $o .= $rule($x1, $x2, 581) . $value(($x1 + $x2) / 2, 574, $val, $x2 - $x1 - 8, 17.5) . $label(($x1 + $x2) / 2, 601, $lab, 'middle', 11.5);
        }
        // ---------------------------------------------------------------- the signatories and the seal
        foreach ([[153, 412, 'Treasurer', $treasurer], [688, 947, 'General Manager', $gm]] as [$x1, $x2, $lab, $who]) {
            $o .= $rule($x1, $x2, 687) . ($who !== '' ? $value(($x1 + $x2) / 2, 680, $who, $x2 - $x1 - 10, 17.5) : '') . $label(($x1 + $x2) / 2, 708, $lab, 'middle', 11.5);
        }
        $teeth = '';
        for ($i = 0; $i < 48; $i++) {
            $a1 = 2 * M_PI * $i / 48;
            $a2 = 2 * M_PI * ($i + .5) / 48;
            $teeth .= ($i ? 'L' : 'M') . sprintf('%.2f %.2f', 60 * cos($a1), 60 * sin($a1)) . 'L' . sprintf('%.2f %.2f', 54.5 * cos($a2), 54.5 * sin($a2));
        }
        $sealText = mb_strtoupper(trim($big . ($small !== '' ? ' ' . $small : '')));
        $o .= '<g transform="translate(550 676)">'
            . '<path d="' . $teeth . 'Z" fill="url(#tdcSeal)" stroke="#8c5a22" stroke-width=".7" style="filter:drop-shadow(0 1.5px 1.5px rgba(70,45,10,.35))"/>'
            . '<circle r="51" fill="none" stroke="#8a5a20" stroke-width="1"/><circle r="49" fill="none" stroke="#f6dc9c" stroke-width=".6"/>'
            . '<circle r="34.5" fill="url(#tdcSealIn)" stroke="#8a5a20" stroke-width=".9"/>'
            . '<g fill="none" stroke="#8f5f22" stroke-width=".3" opacity=".9"><path d="' . self::rosette(31.5, 34, .34, 13, 2200) . '"/></g>'
            . '<circle r="14" fill="#f6dc9a" stroke="#9a6a2a" stroke-width=".6"/><circle r="10" fill="none" stroke="#c49447" stroke-width=".5"/><circle r="3.4" fill="#6f4415"/>'
            . '<text font-family="' . h($caps) . '" font-weight="700" font-size="' . self::n(min(8.4, 238 / max(10, mb_strlen($sealText)) * 1.02)) . '" letter-spacing="1.2" fill="#5a3810"><textPath href="#tdcSealText" startOffset="50%" text-anchor="middle">' . h($sealText) . '</textPath></text>'
            . '<use href="#tdcDia" transform="translate(0 42) scale(.9)"/><use href="#tdcDia" transform="translate(-9 41) scale(.6)"/><use href="#tdcDia" transform="translate(9 41) scale(.6)"/>'
            . '</g>';
        return $o . '</svg>';
    }
}
