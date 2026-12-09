<?php
declare(strict_types=1);

/**
 * Version 76 (workbook v35): the user's Default Class (System Administration > User Accounts).
 *  - "When there is a selected class, every transaction the user will open, transact and save will have the default
 *    class selected by the system, although the user can change the class";
 *  - "every opening of Cash Voucher, Check Voucher, POS, Savings Transaction, Loan Collection, Loan Releases, Water
 *    Billing Transaction, Journal Voucher and other transaction will load the default class of the User";
 *  - "If the default class is empty, then the system will not select a class on every transaction".
 * The pages over HTTP (the user page, and the forms opened as the user) are tested in tests/water/e2e_http.php,
 * section v76.
 */

/** The option chosen in a <select name="$name"> of $html ('' when none is) */
function v76Selected(string $html, string $name = 'class_id'): string
{
    if (!preg_match('/<select[^>]*name="' . preg_quote($name, '/') . '"[^>]*>(.*?)<\/select>/s', $html, $m)) {
        return 'no box';
    }
    return preg_match('/<option value="([^"]*)" selected/', $m[1], $s) ? $s[1] : '';
}

test('Version 76: the user\'s Default Class: every new transaction form starts on it (optional and required Class boxes, the water forms, the POS), a saved one keeps its own; none set, no class is chosen', function () {
    global $ids;
    require_once APP_ROOT . '/water/process/organizationUnitHelpers.php';
    asUser('teller1');
    $me = Auth::id();
    $ho = (int)$ids['class.HO'];
    $br = (int)$ids['class.BR2'];
    $was = DB::value('SELECT pos_default_class_id FROM users WHERE id = :u', ['u' => $me]);
    $set = function ($classId) use ($me) {
        DB::run('UPDATE users SET pos_default_class_id = :c WHERE id = :u', ['c' => $classId, 'u' => $me]);
        Classes::reset();
    };
    try {
        // no Default Class: nothing is chosen, not even the class used last in the session
        $set(null);
        $_SESSION['last_class_id'] = $br;
        eq(Classes::userDefault(), null, 'no Default Class set: none');
        eq(Classes::startOn(), '', '...a new transaction starts on no class');
        eq(v76Selected(Classes::requiredField(fv('class_id', null))), '', 'a required Class box (savings, loans, teller) chooses no class: the user picks one (the last class used is no longer taken)');
        eq(v76Selected(Classes::field(fv('class_id', null, Classes::startOn()))), '', 'an optional Class box (vouchers, journal entries) stays blank');
        eq(v76Selected(render_water_class_field(null)), '', 'a water billing form chooses no class');
        unset($_SESSION['last_class_id']);

        // a Default Class: every new form starts on it
        $set($br);
        eq(Classes::userDefault(), $br, 'the Default Class of the user');
        eq(Classes::startOn(), $br, 'a new transaction starts on it');
        eq(v76Selected(Classes::requiredField(fv('class_id', null))), (string)$br, 'a required Class box starts on it (Savings Transaction, Official Receipt, Loan Release ...)');
        eq(v76Selected(Classes::requiredField(null, 'col-6', 'class_id')), (string)$br, '...also when the page passes no value (closing an account)');
        eq(v76Selected(Classes::field(fv('class_id', null, Classes::startOn()))), (string)$br, 'an optional Class box starts on it (Cash Voucher, Check Voucher, Journal Voucher ...)');
        eq(v76Selected(render_water_class_field(null)), (string)$br, 'the Class box of a water billing form starts on it');
        eq(v76Selected(render_water_class_field(null, true, 'qbClass', 'qb_class_id'), 'qb_class_id'), (string)$br, '...the bill made at the cashier too');
        eq(Pos::defaults($me)['class_id'], $br, 'the POS: every new sale starts on it (the same value as Settings > Point of Sale)');

        // the user can change it: what is posted wins, blank included on an optional box
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['class_id' => (string)$ho];
        eq(v76Selected(Classes::field(fv('class_id', null, Classes::startOn()))), (string)$ho, 'changed by the user: the form comes back with their choice');
        $_POST = ['class_id' => ''];
        eq(v76Selected(Classes::field(fv('class_id', null, Classes::startOn()))), '', '...or with no class, when they cleared an optional box');
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';

        // a transaction opened again keeps the class it was saved with, even none
        $saved = ['class_id' => null];
        eq(Classes::startOn($saved), '', 'a saved transaction opened again: no class put on it');
        eq(v76Selected(Classes::field(fv('class_id', $saved, Classes::startOn($saved)))), '', '...its box shows what it was saved with (none)');
        $saved = ['class_id' => $ho];
        eq(v76Selected(Classes::field(fv('class_id', $saved, Classes::startOn($saved)))), (string)$ho, '...or its own class');
        // a new transaction made from another (a memorized one with a class, an estimate, a purchase order) keeps that one's class
        $mem = ['class_id' => $ho];
        eq(v76Selected(Classes::field(fv('class_id', $mem, Classes::startOn()))), (string)$ho, 'filled from a memorized transaction with a class: that class');
        $mem = ['class_id' => null];
        eq(v76Selected(Classes::field(fv('class_id', $mem, Classes::startOn()))), (string)$br, '...from one with no class: the Default Class');
        eq(v76Selected(Classes::requiredField(fv('class_id', null, $ho))), (string)$ho, 'a required box given the class of the document (a restructured loan\'s application): that class');

        // a class switched off, or gone, counts as no Default Class
        DB::update('classes', ['is_active' => 0], 'id = :id', ['id' => $br]);
        Classes::reset();
        eq(Classes::userDefault(), null, 'a Default Class switched off: none, no class is chosen');
        eq(v76Selected(Classes::requiredField(fv('class_id', null))), '', '...the required box chooses nothing');
        DB::update('classes', ['is_active' => 1], 'id = :id', ['id' => $br]);
        Classes::reset();
        $set(999999);
        eq(Classes::userDefault(), null, 'a class no longer on the Class List: none');
    } finally {
        $set($was);
        $_POST = [];
        $_SERVER['REQUEST_METHOD'] = 'GET';
    }
});

test('Version 76: Settings > Point of Sale keeps the Default Class of the users it is saved for, and leaves the others alone; the Consolidated Import starts the class of the bill balances on it', function () {
    global $ids;
    $ho = (int)$ids['class.HO'];
    $br = (int)$ids['class.BR2'];
    $teller = (int)$ids['user.teller1'];
    $admin = (int)$GLOBALS['adminId'];
    $keep = DB::pairs('SELECT id, pos_default_class_id FROM users');
    try {
        DB::run('UPDATE users SET pos_default_class_id = :c WHERE id = :u', ['c' => $ho, 'u' => $teller]);
        DB::run('UPDATE users SET pos_default_class_id = :c WHERE id = :u', ['c' => $br, 'u' => $admin]);
        // the page was opened before the teller was there: the teller is not in what is posted
        $changes = Pos::saveDefaults([$admin => ''], [$admin => (string)$ho]);
        eq((int)DB::value('SELECT pos_default_class_id FROM users WHERE id = :u', ['u' => $admin]), $ho, 'the user on the page: the class chosen there');
        eq((int)DB::value('SELECT pos_default_class_id FROM users WHERE id = :u', ['u' => $teller]), $ho, 'a user not on the page keeps their Default Class (it was cleared before)');
        check((bool)array_filter($changes, fn($c) => str_starts_with($c['field'], 'Default class: ')), 'the audit trail names it the Default class');
        eq(Classes::userDefault($teller), $ho, 'read for another user by id (the teller, while the administrator works)');
        Pos::saveDefaults([$admin => ''], [$admin => '']);
        eq(DB::value('SELECT pos_default_class_id FROM users WHERE id = :u', ['u' => $admin]), null, 'cleared on the page: none');

        // the Consolidated Import: a file read by a user with a Default Class starts its class of the bill balances on it
        if (ConsolidatedImport::ready()) {
            asUser('teller1');
            Classes::reset();
            $b1 = ConsolidatedImport::create('v76_default_class.csv', 10);
            eq((string)ConsolidatedImport::options(ConsolidatedImport::batch($b1))['class_id'], (string)$ho, 'Consolidated Import: the class of the bill balances starts on the Default Class');
            DB::run('UPDATE users SET pos_default_class_id = NULL WHERE id = :u', ['u' => $teller]);
            Classes::reset();
            $b2 = ConsolidatedImport::create('v76_no_class.csv', 10);
            eq((string)ConsolidatedImport::options(ConsolidatedImport::batch($b2))['class_id'], '', '...with none, no class is chosen');
            DB::run("UPDATE coop_import_batches SET status = 'cancelled' WHERE id IN (:a, :b)", ['a' => $b1, 'b' => $b2]);
        }
    } finally {
        foreach ($keep as $u => $c) {
            DB::run('UPDATE users SET pos_default_class_id = :c WHERE id = :u', ['c' => $c ?: null, 'u' => $u]);
        }
        Classes::reset();
    }
});
