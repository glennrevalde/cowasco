<?php
declare(strict_types=1);

/**
 * Class tracking (Chart of Accounts > Class List).
 *
 * A class is your own way of splitting the books: branches, departments, projects, product lines.
 * Every transaction can carry one class; journal entry and cash voucher lines may carry their own.
 * The posting engine copies the class to the general ledger, so every financial report can
 * filter by class and the "by Class" statements can show one column per class.
 */
final class Classes
{
    /** Filter value for "transactions without a class" */
    public const UNCLASSIFIED = -1;

    /** The upgrade script this version of the program needs, and the session key that remembers it was found */
    public const MIGRATION = 'database/migrations/2026_09_19_classes_cash_voucher.sql';
    private const SCHEMA_FLAG = 'schema_ok_2026_09_19';

    private static ?array $all = null;
    private static ?bool $ready = null;
    /** user id => the Default Class read for them on this request */
    private static array $userDefaults = [];

    /** False until the migration that adds class tracking has been run */
    public static function ready(): bool
    {
        if (self::$ready === null) {
            $inSession = session_status() === PHP_SESSION_ACTIVE;
            if ($inSession && !empty($_SESSION[self::SCHEMA_FLAG])) {
                return self::$ready = true;
            }
            try {
                // one cheap statement: "WHERE 1 = 0" reads no rows, but MySQL still checks that every table and column exists
                DB::value('SELECT (SELECT COUNT(*) FROM classes WHERE 1 = 0)
                                + (SELECT COUNT(*) FROM other_names WHERE 1 = 0)
                                + (SELECT COUNT(class_id) + COUNT(other_name_id) FROM transactions WHERE 1 = 0)
                                + (SELECT COUNT(class_id) + COUNT(other_name_id) FROM transaction_lines WHERE 1 = 0)
                                + (SELECT COUNT(class_id) + COUNT(other_name_id) FROM journal_lines WHERE 1 = 0)
                                + (SELECT COUNT(show_in_pos) FROM payment_methods WHERE 1 = 0)
                                + (SELECT COUNT(class_id) FROM pos_terminals WHERE 1 = 0)');
                self::$ready = true;
                if ($inSession) {
                    $_SESSION[self::SCHEMA_FLAG] = 1;
                }
            } catch (Throwable $e) {
                self::$ready = false;
            }
        }
        return self::$ready;
    }

    public static function reset(): void
    {
        self::$all = null;
        self::$userDefaults = [];
    }

    /** Every class, in list order: id => row */
    public static function all(): array
    {
        if (self::$all === null) {
            self::$all = [];
            if (self::ready()) {
                foreach (DB::all('SELECT * FROM classes ORDER BY sort_order, name') as $r) {
                    self::$all[(int)$r['id']] = $r;
                }
            }
        }
        return self::$all;
    }

    /** id => name for drop-downs. Inactive classes are left out unless they are the current value. */
    public static function options(?int $keepId = null): array
    {
        $out = [];
        foreach (self::all() as $id => $r) {
            if ((int)$r['is_active'] === 1 || $id === $keepId) {
                $out[$id] = $r['name'] . ((int)$r['is_active'] === 1 ? '' : ' (inactive)');
            }
        }
        return $out;
    }

    /** Options for report filters: every class that exists, plus "no class" */
    public static function filterOptions(): array
    {
        $out = [];
        foreach (self::all() as $id => $r) {
            $out[$id] = $r['name'];
        }
        $out[self::UNCLASSIFIED] = '(Unclassified)';
        return $out;
    }

    public static function name($id): string
    {
        $id = (int)$id;
        if ($id === self::UNCLASSIFIED) {
            return '(Unclassified)';
        }
        return $id ? (string)(self::all()[$id]['name'] ?? '') : '';
    }

    /** True when at least one class has been set up */
    public static function inUse(): bool
    {
        return (bool)self::all();
    }

    /**
     * The user's Default Class (System Administration > User Accounts; the same value as the Default class of
     * Settings > Point of Sale). Every new transaction of theirs starts on it, and they can change it. Null when none
     * is set, or when the class has since been switched off: then no class is chosen for them.
     * It is kept in users.pos_default_class_id, the column the POS has used for it since version 2026_09_26.
     */
    public static function userDefault(?int $userId = null): ?int
    {
        $userId = $userId ?: (class_exists('Auth') ? Auth::id() : null);
        if (!$userId || !self::ready()) {
            return null;
        }
        $cache = &self::$userDefaults;
        if (!array_key_exists($userId, $cache)) {
            $id = null;
            try {
                $id = (int)DB::value('SELECT pos_default_class_id FROM users WHERE id = :u', ['u' => $userId]) ?: null;
            } catch (Throwable $e) {
                // the column comes with the POS defaults upgrade (2026_09_26); without it nobody has a default class
            }
            $cache[$userId] = $id;
        }
        $id = $cache[$userId];
        return $id && isset(self::all()[$id]) && (int)self::all()[$id]['is_active'] === 1 ? $id : null;
    }

    /**
     * What the Class box of a transaction form starts on when nothing was posted: the user's Default Class on a new
     * transaction, nothing on one that is opened again (it keeps the class it was saved with, even none).
     * $existing is the saved transaction being edited, or null on a new one.
     * Used as the third argument of fv(): fv('class_id', $rec, Classes::startOn($t)).
     */
    public static function startOn($existing = null)
    {
        if ($existing) {
            return '';
        }
        return self::userDefault() ?? '';
    }

    /**
     * The class drop-down for a transaction form.
     * $value is the current class (posted value first).
     */
    public static function field($value, string $cls = 'col-md-2', string $name = 'class_id', string $label = 'Class'): string
    {
        if (!self::ready()) {
            return '';
        }
        $value = $value === '' || $value === null ? null : (int)$value;
        $blank = self::inUse() ? '' : 'No classes yet (Class List)';
        return select_field($name, $label, self::options($value), $value, ['blank' => $blank, 'class' => $cls]);
    }

    /**
     * The Class box of a form that cannot be saved without a class (the cooperative and water-billing transactions).
     * It starts on the user's Default Class (User Accounts); with none set, no class is chosen and the user picks one.
     * With no class set up yet the form says where to add them.
     */
    public static function requiredField($value = null, string $cls = 'col-md-6', string $name = 'class_id', string $label = 'Class'): string
    {
        if (!self::ready()) {
            return '';
        }
        $value = $value === '' || $value === null ? self::userDefault() : (int)$value;
        if (!self::inUse()) {
            return '<div class="' . h($cls) . '"><label class="form-label">' . h($label) . '</label>'
                . '<select class="form-select form-select-sm" name="' . h($name) . '" required disabled><option value="">No class set up</option></select>'
                . '<div class="form-text text-danger">Add the classes on Financial > Class List first: this transaction is not saved without a class.</div></div>';
        }
        return select_field($name, $label, self::options($value), $value, ['blank' => 'Choose a class', 'class' => $cls, 'required' => true,
            'extra' => 'data-class-required title="Required: the class of this transaction, the same Class List as the accounting books"']);
    }

    /**
     * The class chosen on a form where it is required: refuses to save without one. (It is still remembered as this
     * user's last class of the session, lastUsed(); since version 76 the forms start on the user's Default Class
     * instead, and on no class when the user has none.)
     */
    public static function required(string $key = 'class_id', string $what = 'this transaction'): int
    {
        $id = self::valid($_POST[$key] ?? ($_GET[$key] ?? null));
        if ($id === null) {
            fail(self::inUse() ? 'Choose the class of ' . $what . ': it is required, and its journal entry carries it.'
                : 'Set up the classes first (Financial > Class List): ' . $what . ' is not saved without a class.');
        }
        if ((int)(self::all()[$id]['is_active'] ?? 1) !== 1) {
            fail('The class ' . self::name($id) . ' is no longer active. Choose another class.');
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION['last_class_id'] = $id;
        }
        return $id;
    }

    /** The class this user chose last on a form that requires one (this session). The forms no longer start on it: see userDefault() */
    public static function lastUsed(): ?int
    {
        $id = (int)($_SESSION['last_class_id'] ?? 0);
        return $id > 0 && isset(self::all()[$id]) && (int)self::all()[$id]['is_active'] === 1 ? $id : null;
    }

    /** A class <select> for line grids */
    public static function lineSelect(string $name, $value): string
    {
        $value = $value === '' || $value === null ? null : (int)$value;
        return '<select class="form-select form-select-sm" name="' . h($name) . '">' . options(self::options($value), $value, '') . '</select>';
    }

    /** The class chosen on the submitted form (null = none), checked against the list */
    public static function posted(string $key = 'class_id'): ?int
    {
        return self::valid($_POST[$key] ?? null);
    }

    public static function valid($id): ?int
    {
        $id = is_scalar($id) ? (int)$id : 0;
        if ($id <= 0) {
            return null;
        }
        if (!isset(self::all()[$id])) {
            fail('The class chosen on this form no longer exists. Choose another class.');
        }
        return $id;
    }

    /** SQL condition and parameters for a class filter on a ledger alias */
    public static function sqlFilter(?int $classId, string $alias = 'j', string $param = 'fclass'): array
    {
        $col = ($alias !== '' ? $alias . '.' : '') . 'class_id';
        // the line of business a report is run for narrows every class-filtered query the same way
        [$bsql, $bp] = BusinessUnits::sqlFilter($alias, $param . '_bu');
        if (!$classId) {
            return [$bsql, $bp];
        }
        if ($classId === self::UNCLASSIFIED) {
            return [" AND $col IS NULL" . $bsql, $bp];
        }
        return [" AND $col = :$param" . $bsql, [$param => $classId] + $bp];
    }

    /** How many transactions, lines and ledger entries use a class */
    public static function usage(int $id): int
    {
        return (int)DB::value('SELECT COUNT(*) FROM transactions WHERE class_id = :id', ['id' => $id])
            + (int)DB::value('SELECT COUNT(*) FROM transaction_lines WHERE class_id = :id', ['id' => $id])
            + (int)DB::value('SELECT COUNT(*) FROM journal_lines WHERE class_id = :id', ['id' => $id])
            + (int)DB::value('SELECT COUNT(*) FROM pos_terminals WHERE class_id = :id', ['id' => $id]);
    }
}
