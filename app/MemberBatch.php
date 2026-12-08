<?php
declare(strict_types=1);

/**
 * Members & Others > Batch Member Edit: the details of many members edited at once (workbook v33). The members are
 * found by filters (member type, address sub-group, sex, per account, account class ...), the user chooses which of the
 * membership details to show, any of them, and edits them in a grid, or gives one value to every member found. Each
 * member is saved as Member Information saves it (Members::save: its name everywhere, the audit trail with what
 * changed), the Water Defaults applied to its water-service account as the member form applies them.
 */
final class MemberBatch
{
    public const PAGE = 'coop.member_batch';

    /** How many members a page of the grid shows */
    public const PER_PAGE = [25, 50, 100, 200];

    /** The details shown the first time */
    public const DEFAULT_FIELDS = ['member_type_id', 'gender', 'civil_status', 'address_subgroup', 'account_class'];

    /** The groups of details, as on Member Information */
    public const GROUPS = [
        'name' => 'Name and membership type', 'personal' => 'Personal details', 'contact' => 'Contact', 'res' => 'Residence address', 'prov' => 'Provincial address',
        'off' => 'Office address', 'work' => 'Education and work', 'membership' => 'Membership', 'grouping' => 'Grouping', 'notes' => 'Alerts and notes', 'water' => 'Water Defaults',
    ];

    /** The details that are one member's own (a name, a number): not given to every member at once */
    public const OWN = ['last_name', 'first_name', 'middle_name', 'suffix', 'institution_name', 'passbook_no', 'birth_date', 'tin', 'mobile', 'email', 'water_sequence'];

    /** The members one step of "every member found" saves at most, and the seconds it takes at most */
    public const STEP_MEMBERS = 250;
    public const STEP_SECONDS = 5.0;

    private static ?array $fields = null;

    public static function reset(): void
    {
        self::$fields = null;
    }

    /**
     * Every detail of a member that may be edited here: key => label, group, type (text, date, select, int, money,
     * email, textarea), len, options (a list), required (for an individual / every member), conf (a confidential
     * detail: only for users who may see them), water (a Water Defaults detail). The member no., the status (Member
     * Information > Change status), the hold and the pictures are changed on Member Information.
     */
    public static function fields(): array
    {
        if (self::$fields !== null) {
            return self::$fields;
        }
        $t = fn(string $label, string $group, int $len, array $more = []) => ['label' => $label, 'group' => $group, 'type' => 'text', 'len' => $len] + $more;
        $sel = fn(string $label, string $group, array $options, array $more = []) => ['label' => $label, 'group' => $group, 'type' => 'select', 'options' => $options] + $more;
        $date = fn(string $label, string $group, array $more = []) => ['label' => $label, 'group' => $group, 'type' => 'date'] + $more;
        $names = fn(array $n) => array_combine($n, $n) ?: [];
        $f = [
            'member_type_id' => $sel('Member type', 'name', Members::typeOptions(), ['required' => 'all', 'int' => true]),
            'salutation' => $sel('Salutation', 'name', $names(['Mr.', 'Ms.', 'Mrs.', 'Dr.', 'Engr.', 'Atty.', 'Hon.'])),
            'last_name' => $t('Last name', 'name', 60, ['required' => 'individual']),
            'first_name' => $t('First name', 'name', 60, ['required' => 'individual']),
            'middle_name' => $t('Middle name', 'name', 60),
            'suffix' => $t('Suffix', 'name', 10),
            'institution_name' => $t('Name of the joint account or institution', 'name', 160, ['required' => 'group']),
            'passbook_no' => $t('Passbook no.', 'name', 20),
            'birth_date' => $date('Date of birth', 'personal', ['conf' => true]),
            'birth_place' => $t('Place of birth', 'personal', 120),
            'gender' => $sel('Sex', 'personal', ['F' => 'Female', 'M' => 'Male']),
            'civil_status' => $sel('Civil status', 'personal', Members::CIVIL),
            'nationality' => $t('Nationality', 'personal', 40),
            'tin' => $t('TIN', 'personal', 20, ['conf' => true]),
            'mobile' => $t('Mobile', 'contact', 40, ['conf' => true]),
            'email' => ['label' => 'E-mail', 'group' => 'contact', 'type' => 'email', 'len' => 120, 'conf' => true],
        ];
        foreach (['res' => 'Residence', 'prov' => 'Provincial', 'off' => 'Office'] as $p => $what) {
            $conf = $p !== 'off';
            $f[$p . '_house'] = $t($what . ': house no.', $p, 60, ['conf' => $conf]);
            $f[$p . '_street'] = $t($what . ': street', $p, 120, ['conf' => $conf]);
            if ($p === 'res') {
                $f['res_barangay'] = $t('Residence: barangay', 'res', 80, ['conf' => true]);
            }
            $f[$p . '_city'] = $t($what . ': municipality / city', $p, 80, ['conf' => $conf]);
            $f[$p . '_province'] = $t($what . ': province', $p, 80, ['conf' => $conf]);
            $f[$p . '_postal'] = $t($what . ': postal code', $p, 10, ['conf' => $conf]);
        }
        $f += [
            'education' => $sel('Highest education', 'work', $names(['Elementary', 'High school', 'Senior high school', 'Vocational', 'College', 'Post-graduate'])),
            'year_completed' => $t('Year completed', 'work', 10),
            'course' => $t('Course', 'work', 120),
            'occupation' => $t('Occupation', 'work', 80),
            'organization' => $t('Organization', 'work', 120),
            'employment_type' => $sel('Employment', 'work', Members::EMPLOYMENT),
            'employer_name' => $t('Employer / business', 'work', 120),
            'employer_contact' => $t('Employer contact', 'work', 60),
            'employer_address' => $t('Employer address', 'work', 255),
            'membership_date' => $date('Membership date', 'membership'),
            'pmes_date' => $date('PMES date', 'membership'),
            'subscribed_shares' => ['label' => 'Subscribed shares', 'group' => 'membership', 'type' => 'int'],
            'par_value' => ['label' => 'Par value', 'group' => 'membership', 'type' => 'money'],
            'cluster_id' => $sel('Cluster', 'membership', Members::clusters(), ['int' => true]),
            'segment_id' => $sel('Segment', 'membership', Members::segments(), ['int' => true]),
            'account_officer_id' => $sel('Account officer', 'membership', DB::pairs("SELECT id, full_name FROM users WHERE status = 'active' AND COALESCE(is_platform, 0) = 0 ORDER BY full_name"), ['int' => true]),
        ];
        foreach (Members::GROUPING_LISTS as $gk => $len) {
            $f[$gk] = $sel(ucfirst(Members::LIST_SINGULAR[$gk]), 'grouping', $names(Members::listNames($gk)), ['len' => $len, 'list' => true]);
        }
        $f += [
            'alert_note' => $t('Alert note', 'notes', 255),
            'notes' => ['label' => 'Notes', 'group' => 'notes', 'type' => 'textarea', 'len' => 2000],
        ];
        if (count(Coop::branches()) > 1) {
            $f = ['branch_id' => $sel('Branch', 'name', Coop::branchOptions(), ['required' => 'all', 'int' => true])] + $f;
        }
        if (self::waterEditable()) {
            $w = MemberDefaults::waterOptions();
            $f += [
                'water_zone' => ['label' => 'Water: zone', 'group' => 'water', 'type' => 'int', 'water' => true],
                'water_sequence' => $t('Water: meter sequence', 'water', 50, ['water' => true]),
                'water_rc_id' => $sel('Water: rate code', 'water', $w['rates'], ['water' => true, 'int' => true]),
                'water_pipe_size_id' => $sel('Water: pipe size', 'water', $w['pipes'], ['water' => true, 'int' => true]),
                'water_connection_date' => $date('Water: connection date', 'water', ['water' => true]),
                'water_disconnection_date' => $date('Water: disconnection date', 'water', ['water' => true]),
                'water_connection_status' => $sel('Water: connection status', 'water', MemberDefaults::CONNECTION, ['water' => true, 'blankless' => true]),
            ];
        }
        // the confidential details only for the users who may see them (Member Information masks them for the others)
        if (Party::ready() && !Party::canSeeConfidential()) {
            $f = array_filter($f, fn($x) => empty($x['conf']));
        }
        return self::$fields = $f;
    }

    /** Whether the user may change the Water Defaults (the Edit right on Water Service Accounts, as on the member form) */
    public static function waterEditable(): bool
    {
        return MemberDefaults::waterReady() && Access::can('water.member_list', 'edit');
    }

    /** The details chosen (a list of keys of fields()); none: the first-time choice */
    public static function chosen($given): array
    {
        $keys = is_array($given) ? $given : array_filter(explode(',', (string)$given));
        $fields = self::fields();
        $out = array_values(array_unique(array_filter(array_map('strval', $keys), fn($k) => isset($fields[$k]))));
        return $out ?: array_values(array_filter(self::DEFAULT_FIELDS, fn($k) => isset($fields[$k])));
    }

    // ================================================================== finding the members

    /** The filters of the page, as given (unknown values dropped) */
    public static function filters(array $g): array
    {
        $str = fn(string $k) => is_scalar($g[$k] ?? '') ? trim((string)($g[$k] ?? '')) : '';
        $f = ['q' => mb_substr($str('q'), 0, 80), 'status' => array_key_exists($str('status'), Coop::MEMBER_STATUSES) ? $str('status') : '',
            'type' => (int)$str('type'), 'kind' => array_key_exists($str('kind'), Members::KINDS) ? $str('kind') : '', 'branch' => (int)$str('branch'),
            'gender' => in_array($str('gender'), ['F', 'M', 'none'], true) ? $str('gender') : '', 'civil' => array_key_exists($str('civil'), Members::CIVIL) || $str('civil') === 'none' ? $str('civil') : '',
            'acct' => isset(Members::accountKindOptions()[$str('acct')]) ? $str('acct') : '', 'cluster' => (int)$str('cluster'), 'segment' => (int)$str('segment'),
            'barangay' => mb_substr($str('barangay'), 0, 80), 'city' => mb_substr($str('city'), 0, 80),
            'since_from' => valid_date($str('since_from')) ? $str('since_from') : '', 'since_to' => valid_date($str('since_to')) ? $str('since_to') : ''];
        foreach (Members::GROUPING_LISTS as $gk => $_) {
            $f[$gk] = mb_substr($str($gk), 0, 60);
        }
        return $f;
    }

    /** The condition of the members found: [sql, params], the members as m (the user's branch only, as Member Center) */
    public static function where(array $f): array
    {
        [$bf, $bp] = Coop::branchFilter('m.branch_id');
        $w = '1 = 1' . $bf;
        $p = $bp;
        if ($f['q'] !== '') {
            $w .= ' AND (m.full_name LIKE :q1 OR m.member_no LIKE :q2 OR m.passbook_no = :q3 OR m.mobile LIKE :q4 OR m.tin = :q5)';
            $p += ['q1' => '%' . $f['q'] . '%', 'q2' => $f['q'] . '%', 'q3' => $f['q'], 'q4' => '%' . $f['q'] . '%', 'q5' => $f['q']];
        }
        $eq = ['status' => 'm.status', 'kind' => 'm.member_kind'];
        foreach ($eq as $k => $col) {
            if ($f[$k] !== '') {
                $w .= " AND $col = :f_$k";
                $p["f_$k"] = $f[$k];
            }
        }
        foreach (['type' => 'm.member_type_id', 'branch' => 'm.branch_id', 'cluster' => 'm.cluster_id', 'segment' => 'm.segment_id'] as $k => $col) {
            if ($f[$k]) {
                $w .= " AND $col = :f_$k";
                $p["f_$k"] = $f[$k];
            }
        }
        foreach (['gender' => 'm.gender', 'civil' => 'm.civil_status'] as $k => $col) {
            if ($f[$k] === 'none') {
                $w .= " AND COALESCE($col, '') = ''";
            } elseif ($f[$k] !== '') {
                $w .= " AND $col = :f_$k";
                $p["f_$k"] = $f[$k];
            }
        }
        foreach (Members::GROUPING_LISTS as $gk => $_) {
            if ($f[$gk] === '(none)') {
                $w .= " AND COALESCE(m.`$gk`, '') = ''";
            } elseif ($f[$gk] !== '') {
                $w .= " AND m.`$gk` = :f_$gk";
                $p["f_$gk"] = $f[$gk];
            }
        }
        foreach (['barangay' => 'm.res_barangay', 'city' => 'm.res_city'] as $k => $col) {
            if ($f[$k] !== '') {
                $w .= " AND $col LIKE :f_$k";
                $p["f_$k"] = $f[$k] . '%';
            }
        }
        if ($f['since_from'] !== '') {
            $w .= ' AND m.membership_date >= :f_sf';
            $p['f_sf'] = $f['since_from'];
        }
        if ($f['since_to'] !== '') {
            $w .= ' AND m.membership_date <= :f_st';
            $p['f_st'] = $f['since_to'];
        }
        if ($f['acct'] !== '' && ($cond = Members::accountKindSql($f['acct']))) {
            $w .= ' AND ' . $cond;
        }
        return [$w, $p];
    }

    /** How many members the filters find */
    public static function count(array $f): int
    {
        [$w, $p] = self::where($f);
        return (int)DB::value("SELECT COUNT(*) FROM members m WHERE $w", $p);
    }

    /** A page of the members found, by name: [id => the member's values of the chosen details, with id, member_no, full_name, member_kind] */
    public static function page(array $f, array $chosen, int $page, int $per): array
    {
        [$w, $p] = self::where($f);
        $rows = DB::all("SELECT m.* FROM members m WHERE $w ORDER BY m.full_name, m.id LIMIT $per OFFSET " . (max(1, $page) - 1) * $per, $p);
        $water = (bool)array_filter($chosen, fn($k) => !empty(self::fields()[$k]['water']));
        $out = [];
        foreach ($rows as $m) {
            $out[(int)$m['id']] = self::values($m, $chosen, $water);
        }
        return $out;
    }

    /** A member's values of the chosen details as the grid shows them (the Water Defaults as the member form shows them) */
    private static function values(array $m, array $chosen, bool $water): array
    {
        $v = ['id' => (int)$m['id'], 'member_no' => (string)$m['member_no'], 'full_name' => (string)$m['full_name'], 'member_kind' => (string)$m['member_kind'],
            'status' => (string)$m['status'], 'water_accounts' => 0];
        $wv = $water ? MemberDefaults::waterView($m) : [];
        if ($water) {
            $v['water_accounts'] = count(MemberDefaults::waterAccounts($m));
        }
        foreach ($chosen as $k) {
            $x = $water && array_key_exists($k, $wv) && !empty(self::fields()[$k]['water']) ? $wv[$k] : ($m[$k] ?? null);
            $v[$k] = self::show($k, $x);
        }
        return $v;
    }

    /** A stored value as the grid's cell holds it */
    private static function show(string $k, $x): string
    {
        $def = self::fields()[$k] ?? ['type' => 'text'];
        if ($x === null) {
            return '';
        }
        return match ($def['type']) {
            'date' => valid_date(substr((string)$x, 0, 10)) ? substr((string)$x, 0, 10) : '',
            'money' => Dec::fix(Dec::of((string)$x)),
            'int' => (string)(int)$x,
            'select' => !empty($def['int']) ? ((int)$x ? (string)(int)$x : '') : (string)$x,
            default => (string)$x,
        };
    }

    // ================================================================== checking and saving

    /**
     * A value typed or chosen for a detail, as it is kept: [value (null: blank), error or null]. $kind: the member's
     * kind (individual, joint, institutional) for the details it needs.
     */
    public static function clean(string $k, $raw, string $kind = 'individual'): array
    {
        $def = self::fields()[$k] ?? null;
        if (!$def) {
            return [null, 'This detail cannot be changed here.'];
        }
        $v = trim((string)preg_replace('/[\r\n\t]+/', ' ', is_scalar($raw) ? (string)$raw : ''));
        if ($def['type'] === 'textarea') {
            $v = trim(is_scalar($raw) ? (string)$raw : '');
        }
        $need = $def['required'] ?? '';
        if ($v === '') {
            if ($need === 'all' || ($need === 'individual' && $kind === 'individual') || ($need === 'group' && $kind !== 'individual')) {
                return [null, 'Enter the ' . lcfirst($def['label']) . '.'];
            }
            if (!empty($def['blankless'])) {
                return [null, 'Choose the ' . lcfirst($def['label']) . '.'];
            }
            return [null, null];
        }
        switch ($def['type']) {
            case 'date':
                $d = CsvReview::dateStrict($v);
                if (!$d) {
                    return [null, 'Enter a date (YYYY-MM-DD or MM/DD/YYYY).'];
                }
                if (in_array($k, ['birth_date', 'membership_date', 'pmes_date'], true) && $d > today()) {
                    return [null, 'The date cannot be after today.'];
                }
                return [$d, null];
            case 'int':
                if (!preg_match('/^\d{1,9}$/', $v)) {
                    return [null, 'Enter a whole number.'];
                }
                return [(int)$v, null];
            case 'money':
                $a = CsvReview::amount($v);
                if ($a === null || !Dec::isPos($a)) {
                    return [null, 'Enter an amount more than zero.'];
                }
                return [Dec::fix($a), null];
            case 'email':
                if (!filter_var($v, FILTER_VALIDATE_EMAIL)) {
                    return [null, 'The e-mail address is not valid.'];
                }
                return [mb_substr($v, 0, (int)$def['len']), null];
            case 'select':
                $opts = $def['options'];
                if (!array_key_exists($v, $opts)) {
                    // by its name, as a file or a person writes it
                    $hit = array_search(mb_strtolower($v), array_map('mb_strtolower', array_map('strval', $opts)), true);
                    if ($hit === false) {
                        return [null, '"' . $v . '" is not one of the choices of ' . lcfirst($def['label']) . '.'];
                    }
                    $v = (string)$hit;
                }
                return [!empty($def['int']) ? (int)$v : $v, null];
            default:
                if (isset($def['len']) && mb_strlen($v) > (int)$def['len']) {
                    return [null, 'Up to ' . $def['len'] . ' characters.'];
                }
                if ($k === 'water_sequence' && !preg_match('~^[A-Za-z0-9 ._/-]+$~', $v)) {
                    return [null, 'Letters, numbers, spaces, periods, underscores, slashes and hyphens only.'];
                }
                return [$v, null];
        }
    }

    /**
     * Saves the changes of the grid: [member id => [detail => value]]. Every change is checked first; when one is
     * wrong nothing is saved and ['errors' => [id => [detail => message]]] says which. Saved: ['saved' => members,
     * 'rows' => [id => the member's values of those details as now kept]].
     */
    public static function save(array $changes, string $pageKey = self::PAGE): array
    {
        if (!$changes) {
            fail('Nothing was changed.');
        }
        if (count($changes) > 500) {
            fail('Save at most 500 members at a time.');
        }
        $errors = [];
        $plans = [];
        foreach ($changes as $id => $set) {
            $id = (int)$id;
            $m = $id ? Coop::member($id) : null;
            if (!$m || !is_array($set)) {
                $errors[$id]['_'] = 'This member is no longer on file.';
                continue;
            }
            if (!Coop::branchAllowed($m['branch_id'] ? (int)$m['branch_id'] : null)) {
                $errors[$id]['_'] = 'This member belongs to another branch.';
                continue;
            }
            $plan = self::plan($m, $set, $errors[$id]);
            if (empty($errors[$id])) {
                unset($errors[$id]);
                if ($plan) {
                    $plans[$id] = [$m, $plan];
                }
            }
        }
        if ($errors) {
            return ['errors' => $errors];
        }
        if (!$plans) {
            return ['saved' => 0, 'rows' => []];
        }
        $failed = [];
        try {
            DB::tx(function () use ($plans, $pageKey, &$failed) {
                foreach ($plans as $id => [$m, $plan]) {
                    try {
                        self::apply($m, $plan, $pageKey);
                    } catch (UserError $e) {
                        $failed[$id]['_'] = $e->getMessage();
                    }
                }
                if ($failed) {
                    throw new UserError('rollback');
                }
            });
        } catch (UserError $e) {
            if ($failed) {
                return ['errors' => $failed];
            }
            throw $e;
        }
        $rows = [];
        foreach ($plans as $id => [, $plan]) {
            $m = Coop::member($id);
            $rows[$id] = self::values($m, array_keys($plan), (bool)array_filter(array_keys($plan), fn($k) => !empty(self::fields()[$k]['water'])));
        }
        Audit::log('edit', 'coop', 'member_batch', null, 'Batch Member Edit: ' . count($plans) . ' member(s)', ['page_key' => $pageKey,
            'reason' => mb_substr('Changed: ' . implode(', ', array_unique(array_merge(...array_map(fn($x) => array_map(fn($k) => self::fields()[$k]['label'], array_keys($x[1])), array_values($plans))))), 0, 255)]);
        return ['saved' => count($plans), 'rows' => $rows];
    }

    /** The details of a member that change, checked: [detail => value]; $err: detail => message */
    private static function plan(array $m, array $set, ?array &$err): array
    {
        $err = [];
        $fields = self::fields();
        $plan = [];
        $kind = (string)$m['member_kind'];
        $water = MemberDefaults::waterReady() ? MemberDefaults::waterView($m) : [];
        foreach ($set as $k => $raw) {
            $k = (string)$k;
            if (!isset($fields[$k])) {
                $err[$k] = 'This detail cannot be changed here.';
                continue;
            }
            [$v, $e] = self::clean($k, $raw, $kind);
            if ($e !== null) {
                $err[$k] = $e;
                continue;
            }
            $now = !empty($fields[$k]['water']) && array_key_exists($k, $water) ? $water[$k] : ($m[$k] ?? null);
            if (self::show($k, $v) === self::show($k, $now)) {
                continue;
            }
            $plan[$k] = $v;
        }
        // what the member form checks too
        if (isset($plan['member_type_id']) && $kind !== 'individual') {
            $t = Members::types()[(int)$plan['member_type_id']] ?? null;
            $kindHasTypes = (bool)array_filter(Members::types(), fn($x) => $x['member_kind'] === $kind && (int)$x['is_active'] === 1);
            if ($t && $t['member_kind'] !== $kind && $kindHasTypes) {
                $err['member_type_id'] = 'Choose a member type of ' . ($kind === 'joint' ? 'a joint account' : 'an institution') . ' (' . $t['name'] . ' is for ' . (Members::KINDS[$t['member_kind']] ?? $t['member_kind']) . ').';
            }
        }
        if (isset($plan['branch_id']) && !Coop::branchAllowed((int)$plan['branch_id'])) {
            $err['branch_id'] = 'You may only file members under your own branch.';
        }
        if (!empty($plan['passbook_no'])) {
            $other = DB::row('SELECT member_no FROM members WHERE passbook_no = :p AND id <> :id LIMIT 1', ['p' => $plan['passbook_no'], 'id' => $m['id']]);
            if ($other) {
                $err['passbook_no'] = 'Passbook no. ' . $plan['passbook_no'] . ' is given to member ' . $other['member_no'] . '.';
            }
        }
        if (array_intersect_key($plan, ['water_connection_date' => 1, 'water_disconnection_date' => 1])) {
            $con = array_key_exists('water_connection_date', $plan) ? $plan['water_connection_date'] : ($water['water_connection_date'] ?? null);
            $dis = array_key_exists('water_disconnection_date', $plan) ? $plan['water_disconnection_date'] : ($water['water_disconnection_date'] ?? null);
            if ($con && $dis && $dis < $con) {
                $err['water_disconnection_date'] = 'The disconnection date cannot be before the connection date.';
            }
        }
        return $plan;
    }

    /** Saves a member's changes as Member Information does, then its Water Defaults on its water-service account */
    private static function apply(array $m, array $plan, string $pageKey): void
    {
        if (!$plan) {
            return;
        }
        $id = (int)$m['id'];
        // the details Members::save works out the name and the capital from, then the changes
        // (the TIN and the mobile too: Members::save copies the TIN to the member's name and fills an empty mobile from
        // the contacts)
        $d = array_intersect_key($m, array_flip(['member_kind', 'last_name', 'first_name', 'middle_name', 'suffix', 'institution_name', 'subscribed_shares', 'par_value',
            'branch_id', 'birth_date', 'membership_date', 'member_type_id', 'tin', 'mobile']));
        $waterKeys = array_flip(MemberDefaults::WATER_FIELDS);
        $memberPart = array_diff_key($plan, $waterKeys);
        $waterPart = array_intersect_key($plan, $waterKeys);
        $d = array_merge($d, $memberPart);
        // a member already sharing its name and date of birth with another (two members of the former system) keeps
        // being saved; a new name or date of birth is checked as Member Information checks it
        $d['allow_duplicate'] = !array_intersect_key($plan, array_flip(['last_name', 'first_name', 'middle_name', 'suffix', 'institution_name', 'birth_date']));
        // the Water Defaults are kept on the member as the member form keeps them; a disconnection date makes it inactive
        if ($waterPart) {
            $wv = MemberDefaults::waterView($m);
            foreach (MemberDefaults::WATER_FIELDS as $k) {
                $d[$k] = array_key_exists($k, $waterPart) ? $waterPart[$k] : ($wv[$k] ?? null);
            }
            if (!empty($d['water_disconnection_date'])) {
                $d['water_connection_status'] = 'inactive';
            }
            $d['water_connection_status'] = ($d['water_connection_status'] ?? 'active') === 'inactive' ? 'inactive' : 'active';
        }
        Members::save($d, [], $id, $pageKey);
        // the member's water-service account takes its Water Defaults (and its address sub-group), as the member form does
        if (($waterPart || array_key_exists('address_subgroup', $plan)) && self::waterEditable() && MemberDefaults::waterAccounts(Coop::member($id))) {
            MemberDefaults::applyWater($id, $pageKey, null, false);
        }
    }

    /**
     * One value for every member the filters find, a step at a time (from the member after $after, by id): the members
     * whose detail is not that value already are saved, each on its own; one that cannot take it is left as it is and
     * counted with the reason. Returns ['done', 'after', 'saved', 'same', 'skipped' => [[member, reason], ...], 'total'].
     */
    public static function setAll(array $f, string $k, $raw, int $after, string $pageKey = self::PAGE): array
    {
        $fields = self::fields();
        if (!isset($fields[$k])) {
            fail('Choose the detail to set.');
        }
        if (in_array($k, self::OWN, true)) {
            fail('The ' . lcfirst($fields[$k]['label']) . ' is each member\'s own: change it in the grid.');
        }
        // a value no member can take (not a date, not one of the choices ...) is refused before any member is changed
        [, $e1] = self::clean($k, $raw, 'individual');
        [, $e2] = self::clean($k, $raw, 'joint');
        if ($e1 !== null && $e2 !== null) {
            fail($e1);
        }
        @set_time_limit(300);
        [$w, $p] = self::where($f);
        $start = microtime(true);
        $saved = 0;
        $same = 0;
        $skipped = [];
        $last = $after;
        $done = false;
        while (true) {
            $ids = DB::column("SELECT m.id FROM members m WHERE $w AND m.id > :aft ORDER BY m.id LIMIT 50", $p + ['aft' => $last]);
            if (!$ids) {
                $done = true;
                break;
            }
            foreach ($ids as $id) {
                $last = (int)$id;
                $m = Coop::member($last);
                $plan = self::plan($m, [$k => $raw], $err);
                if ($err) {
                    $skipped[] = [$m['member_no'] . ' ' . $m['full_name'], (string)reset($err)];
                    continue;
                }
                if (!$plan) {
                    $same++;
                    continue;
                }
                try {
                    DB::tx(fn() => self::apply($m, $plan, $pageKey));
                    $saved++;
                } catch (UserError $e) {
                    $skipped[] = [$m['member_no'] . ' ' . $m['full_name'], $e->getMessage()];
                }
            }
            if ($saved + $same + count($skipped) >= self::STEP_MEMBERS || microtime(true) - $start > self::STEP_SECONDS) {
                break;
            }
        }
        if ($saved) {
            // the value as the user chose it (a choice by its name)
            [$v] = self::clean($k, $raw, 'individual');
            $shown = $v === null ? '(blank)' : (string)(($fields[$k]['options'] ?? [])[$v] ?? $v);
            Audit::log('edit', 'coop', 'member_batch', null, 'Batch Member Edit: ' . $fields[$k]['label'] . ' set for ' . $saved . ' member(s)', ['page_key' => $pageKey,
                'reason' => mb_substr($fields[$k]['label'] . ' = ' . $shown . ' for the members found', 0, 255)]);
        }
        return ['done' => $done, 'after' => $last, 'saved' => $saved, 'same' => $same, 'skipped' => $skipped, 'total' => self::count($f)];
    }
}
