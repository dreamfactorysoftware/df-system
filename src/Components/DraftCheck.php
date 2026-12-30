<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\System\Contracts\RulePart;
use DreamFactory\Core\System\Resources\Contact;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What a draft means on this server as it is now: what each role may do then, who loses something, what data masking
 * says of it, and what is missing for it. Writes nothing.
 *
 * `seen` stands for all of that in a few signs. DraftApply works it out again within its transaction; when it is another
 * one, somebody changed something in between.
 */
final class DraftCheck
{
    /** Most entries of `changes` and of `hit`. */
    const MOST = 2000;

    /** Stands for a table nobody named. */
    const ANY = "\u{1}";

    /** @var array<string, object> the APIs of the draft by lower-case name */
    private array $services = [];

    /** @var array<int, object> */
    private array $serviceById = [];

    /** @var array<string, object[]> by ref: lines of the role as stored */
    private array $stored = [];

    /** @var array<string, array[]> by ref: lines as they would be */
    private array $planned = [];

    /** @var array<string, array[]> by ref: what to send with a PATCH of the role, or a POST */
    public array $payload = [];

    /** @var array<string, RoleRights> */
    private array $was = [];

    /** @var array<string, RoleRights> */
    private array $is = [];

    /** @var array<string, object> by ref: keys that exist */
    private array $apps = [];

    /** @var array<int, RoleRights> rights of roles that are not in the draft */
    private array $others = [];

    /** @var array<string, object> "ref period" => the limit that is there */
    public array $limits = [];

    private KeptTables $kept;

    /** @throws RestException */
    public function __construct(private readonly Draft $draft, private readonly string $service = 'system')
    {
        $this->kept = new KeptTables();
        $this->loadServices();
        $this->loadRoles();
        $this->loadKeys();
    }

    /**
     * @param bool $brief without the parts that take long and do not count for `seen`
     *
     * @return array{ok: bool, seen: string, changes: array, hit: array, others: ?array, limits: array, data: ?array, missing: string[], needs: string[]}
     */
    public function result(bool $brief = false): array
    {
        $changes = $this->changes();
        $hit = $this->hit();
        $limits = $this->limitsNow();
        [$data, $seen, $missing, $needs, $moved] = $this->data($brief);
        $others = $this->others($moved);
        $missing = [...$this->missing(), ...$missing];
        $needs = array_values(array_unique([...$this->needs(), ...$needs]));
        $state = [
            array_map(static fn(RoleRights $rights) => $rights->digest(), $this->was),
            array_map(static fn(RoleRights $rights) => $rights->digest(), $this->is),
            array_map(static fn(object $app) => [(int)$app->id, (int)$app->role_id], $this->apps),
            array_map(static fn(array $key) => array_diff_key($key, ['name' => 1]), $this->draft->keys),
            $changes, $hit, $limits, $missing, $seen, array_map(static fn(array $one) => array_diff_key($one, ['name' => 1]), $others ?? []),
        ];

        return [
            'ok'      => !$missing && !$needs && !($data['blocks'] ?? []),
            'seen'    => substr(hash('sha256', (string)json_encode($state, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR)), 0, 16),
            'changes' => array_slice($changes, 0, self::MOST),
            'hit'     => array_slice($hit, 0, self::MOST),
            'more'    => count($changes) > self::MOST || count($hit) > self::MOST,
            'others'  => $this->withoutThose($others),
            'limits'  => $limits,
            'data'    => $data,
            'missing' => $missing,
            'needs'   => $needs,
        ];
    }

    /** @return array<string, ?int> ids of the roles by ref, null for one that is still to be made */
    public function roleIds(): array
    {
        return array_map(static fn(array $role) => $role['id'], $this->draft->roles);
    }

    private function loadServices(): void
    {
        $names = [];
        foreach ($this->draft->roles as $role) {
            $names = [...$names, ...array_filter(array_column($role['access'], 'service')), ...$role['remove']];
        }
        $names = array_values(array_unique([...$names, ...array_column($this->draft->data, 'service'), ...array_column($this->draft->look, 'service')]));
        if ($names) {
            $this->requireMay(Verbs::GET, 'service');
        }
        foreach (array_chunk($names, 500) as $some) {
            $this->knowServices(DB::table('service')->whereIn('name', $some));
        }
        foreach ($names as $name) {
            if (!isset($this->services[strtolower($name)])) {
                throw RuleError::of(404, 'service', "There is no API '$name'.", ['service' => $name]);
            }
        }
    }

    private function knowServices($query): void
    {
        foreach ($query->get(['id', 'name', 'type']) as $row) {
            $row->id = (int)$row->id;
            $row->tables = KeptTables::isDatabase((string)$row->type);
            $this->services[strtolower((string)$row->name)] = $this->serviceById[$row->id] = $row;
        }
    }

    private function loadRoles(): void
    {
        $ids = array_filter(array_column($this->draft->roles, 'id'));
        if (count(array_unique($ids)) < count($ids)) {
            throw RuleError::of(400, 'draft', 'The same role is in the draft twice.', ['at' => 'roles']);
        }
        foreach ($ids as $id) {
            $this->requireMay(Verbs::GET, "role/$id");
        }
        $there = $ids ? DB::table('role')->whereIn('id', $ids)->pluck('is_active', 'id')->all() : [];
        $lines = $ids ? DB::table('role_service_access')->whereIn('role_id', $ids)->orderBy('id')->get()->groupBy('role_id')->all() : [];
        $differs = $new = [];
        foreach ($this->draft->roles as $ref => $role) {
            if ($role['id'] !== null && !array_key_exists($role['id'], $there)) {
                throw RuleError::of(404, 'role', "There is no role {$role['id']}.", ['role' => $ref]);
            }
            $this->stored[$ref] = $role['id'] === null || !isset($lines[$role['id']]) ? [] : $lines[$role['id']]->all();
            $this->was[$ref] = RoleRights::of($this->stored[$ref]);
            if ($role['based_on'] !== null && !hash_equals($this->was[$ref]->digest(), $role['based_on'])) {
                $differs[] = $ref;
            }
            if ($role['id'] === null) {
                $new[$ref] = $role['name'];
            }
        }
        if ($differs) {
            throw RuleError::of(409, 'changed', 'A role was changed since this draft was begun.', ['roles' => $differs]);
        }
        $this->requireFree('role', $new);
        foreach ($this->draft->roles as $ref => $role) {
            $this->lines($ref, $role);
            $this->is[$ref] = RoleRights::of($this->planned[$ref]);
        }
    }

    private function loadKeys(): void
    {
        $new = [];
        foreach ($this->draft->keys as $ref => $key) {
            if ($key['id'] === null) {
                $new[$ref] = $key['name'];
                continue;
            }
            $this->requireMay(Verbs::GET, "app/{$key['id']}");
            $app = DB::table('app')->where('id', $key['id'])->first(['id', 'name', 'role_id', 'is_active']);
            if (!$app) {
                throw RuleError::of(404, 'app', "There is no app {$key['id']}.", ['key' => $ref]);
            }
            $this->apps[$ref] = $app;
        }
        if (count(array_unique(array_filter(array_column($this->draft->keys, 'id')))) < count($this->apps)) {
            throw RuleError::of(400, 'draft', 'The same key is in the draft twice.', ['at' => 'keys']);
        }
        $this->requireFree('app', $new);
        foreach (RuleFeatures::has(Contact::class) ? $this->draft->keys : [] as $ref => $key) {
            if (isset($key['contact_id']) && !Contacts::present()->where('c.id', $key['contact_id'])->exists()) {
                throw RuleError::of(404, 'contact', "There is no contact {$key['contact_id']}.", ['key' => $ref]);
            }
        }
    }

    /** @throws RestException 409 name_taken: a new role or key cannot have its name */
    public function requireFreeNames(): void
    {
        $new = static fn(array $all) => array_column(array_filter(
            array_map(static fn(array $one, string $ref) => $one + ['ref' => $ref], $all, array_map('strval', array_keys($all))),
            static fn(array $one) => $one['id'] === null
        ), 'name', 'ref');
        $this->requireFree('role', $new($this->draft->roles));
        $this->requireFree('app', $new($this->draft->keys));
    }

    /** @param array<string, string> $names by ref */
    private function requireFree(string $table, array $names): void
    {
        $lower = array_map('mb_strtolower', $names);
        foreach ($names as $ref => $name) {
            if (count(array_keys($lower, $lower[$ref], true)) > 1 || DB::table($table)->whereRaw('LOWER(name) = ?', [$lower[$ref]])->exists()) {
                throw RuleError::of(409, 'name_taken', "The name '$name' is taken.", ['ref' => $ref]);
            }
        }
    }

    /**
     * The lines a role has then. Those of an API the draft names are replaced; a line that stays keeps its id, what its
     * letters stand for, and its row conditions when the draft says nothing about them. Lines only for scripts or AI
     * sessions are not what a draft speaks of, unless it names whom a line is for.
     */
    private function lines(string $ref, array $role): void
    {
        $named = $by = [];
        foreach ($role['remove'] as $name) {
            $named[$this->services[strtolower($name)]->id] = false;
        }
        foreach ($role['access'] as $line) {
            $id = $line['service'] === null ? 0 : $this->services[strtolower($line['service'])]->id;
            $named[$id] = ($named[$id] ?? false) || $line['requestor_mask'] !== null;
            $by[] = [$id, $line];
        }
        $rest = $kept = [];
        foreach ($this->stored[$ref] as $row) {
            $id = (int)$row->service_id;
            $isMeant = isset($named[$id]) && ($named[$id] || ((int)$row->requestor_mask & ServiceRequestorTypes::API));
            $isMeant ? $rest[] = $row : $kept[] = (array)$row;
        }
        $payload = [];
        foreach ($by as [$id, $line]) {
            $found = null;
            foreach ($rest as $i => $row) {
                if ((int)$row->service_id === $id && strcasecmp(trim((string)$row->component, '/'), trim($line['component'], '/')) === 0
                    && ($line['requestor_mask'] === null || $line['requestor_mask'] === (int)$row->requestor_mask)) {
                    $found = $row;
                    unset($rest[$i]);
                    break;
                }
            }
            $filters = $found === null ? [] : (json_decode((string)$found->filters, true) ?: []);
            $is = [
                'verb_mask'      => self::verbs($line['can'], (int)($found->verb_mask ?? 0)),
                'requestor_mask' => $line['requestor_mask'] ?? (int)($found->requestor_mask ?? ServiceRequestorTypes::API),
                'filters'        => $line['filters'] ?? $filters,
                'filter_op'      => $line['filter_op'] ?? (strtoupper((string)($found->filter_op ?? '')) ?: 'AND'),
            ];
            $kept[] = ['service_id' => $id ?: null, 'component' => $line['component']] + $is;
            if ($found === null) {
                $payload[] = ['service_id' => $id ?: null, 'component' => $line['component']] + $is;
            } elseif ($is != ['verb_mask' => (int)$found->verb_mask, 'requestor_mask' => (int)$found->requestor_mask, 'filters' => $filters,
                    'filter_op' => strtoupper((string)$found->filter_op) ?: 'AND']) {
                $payload[] = ['id' => (int)$found->id] + $is;
            }
        }
        foreach ($rest as $row) {
            $payload[] = ['id' => (int)$row->id, 'role_id' => null]; // takes the line out
        }
        $this->planned[$ref] = $kept;
        $this->payload[$ref] = $payload;
    }

    /** A letter that stays keeps its verbs: a line that allows PATCH and not PUT goes on so. */
    private static function verbs(string $can, int $had): int
    {
        $mask = 0;
        foreach (RoleRights::LETTERS as $letter => $verbs) {
            if (str_contains($can, $letter)) {
                $mask |= ($had & $verbs) ?: $verbs;
            }
        }

        return $mask;
    }

    /** What each role may do then and not now, or now and not then. */
    private function changes(): array
    {
        $out = [];
        foreach ($this->draft->roles as $ref => $role) {
            foreach ($this->between($this->was[$ref], $this->is[$ref]) as $change) {
                $out[] = ['role' => $ref] + $change;
            }
        }

        return $out;
    }

    /** @var array<string, array{caller: string, name: string, tables: list<array>}> callers who may do something else then than now */
    private array $affected = [];

    /**
     * Everybody who gets something different, tables or single columns of them. `tables` are those of between(),
     * `columns` what data masking says of tables they can read before and after.
     *
     * @param array|null $moved of data masking; null when it cannot tell
     *
     * @return list<array{caller: string, name: string, of: ?string, tables: list<array>, columns: list<array>}>|null null: not known
     */
    private function others(?array $moved): ?array
    {
        if (!$this->may(Verbs::GET, 'app') || ($moved === null && $this->draft->data)) {
            return null;
        }
        $out = [];
        foreach ($this->affected as $caller => $one) {
            $out[$caller] = ['caller' => $caller, 'name' => $one['name'], 'of' => null, 'tables' => $one['tables'], 'columns' => []];
        }
        foreach ($moved ?? [] as $one) {
            $out[$one['caller']] ??= ['caller' => $one['caller'], 'name' => $one['name'], 'of' => $one['of'], 'tables' => [], 'columns' => []];
            $out[$one['caller']]['columns'] = $one['columns'];
        }

        return array_values($out);
    }

    /** Without the callers the draft is for, and the AI clients that use their keys. */
    private function withoutThose(?array $others): ?array
    {
        return $others === null ? null : array_slice(array_values(array_filter(
            $others,
            fn(array $one) => !in_array($one['caller'], $this->draft->for, true) && !in_array($one['of'], $this->draft->for, true)
        )), 0, self::MOST);
    }

    /** Callers who may do less then than now. */
    private function hit(): array
    {
        $out = [];
        $moved = [];
        $add = function (string $caller, string $name, RoleRights $was, RoleRights $is) use (&$out): void {
            $changes = $this->between($was, $is);
            if ($changes) {
                $this->affected[$caller] = ['caller' => $caller, 'name' => $name, 'tables' => $changes];
            }
            foreach ($changes as $change) {
                $loses = implode('', array_diff(str_split($change['was']), str_split($change['is'])));
                if ($loses !== '' || in_array($change['rows'] ?? null, ['fewer', 'other'], true)) {
                    $out[] = ['caller' => $caller] + array_diff_key($change, ['was' => 1, 'is' => 1]) + ['loses' => $loses];
                }
            }
        };
        foreach ($this->apps as $ref => $app) {
            $moved[(int)$app->id] = true;
            $role = $this->draft->keys[$ref]['role'];
            $from = $role === null ? $this->refOf((int)$app->role_id) : null;
            if ($app->is_active && ($role !== null || $from !== null)) {
                $add(self::caller($app), (string)$app->name, $this->rightsNow((int)$app->role_id), $this->is[$role ?? $from]);
            }
        }
        if (!$this->may(Verbs::GET, 'app')) {
            return $out;
        }
        foreach ($this->draft->roles as $ref => $role) {
            if ($role['id'] === null || !$this->payload[$ref] || !DB::table('role')->where('id', $role['id'])->where('is_active', true)->exists()) {
                continue;
            }
            foreach (DB::table('app')->where('role_id', $role['id'])->where('is_active', true)->orderBy('id')->get(['id', 'name']) as $app) {
                isset($moved[(int)$app->id]) || $add(self::caller($app), (string)$app->name, $this->was[$ref], $this->is[$ref]);
            }
            // the same people as in system/rule_sheet
            $people = DB::table('user_to_app_to_role as m')->join('user as u', 'u.id', '=', 'm.user_id')->where('u.is_active', true)
                ->where('u.is_sys_admin', false)->where('m.role_id', $role['id'])->orderBy('u.id')->distinct()->get(['u.id', 'u.name', 'u.email']);
            foreach ($people as $user) {
                RuleSheet::isOfChat((string)$user->email) || $add("person:$user->id:{$role['id']}", (string)($user->name ?: $user->email), $this->was[$ref], $this->is[$ref]);
            }
        }

        return $out;
    }

    private function refOf(int $roleId): ?string
    {
        foreach ($this->draft->roles as $ref => $role) {
            if ($role['id'] === $roleId) {
                return $ref;
            }
        }

        return null;
    }

    private function rightsNow(int $roleId): RoleRights
    {
        $ref = $this->refOf($roleId);

        return $ref !== null ? $this->was[$ref] : $this->others[$roleId] ??= RoleRights::ofRoles([$roleId])[$roleId] ?? RoleRights::of([]);
    }

    private static function caller(object $app): string
    {
        return match (true) {
            preg_match('/^agent:(\d+)$/D', (string)$app->name, $m) === 1         => "agent:$m[1]",
            preg_match('/^ai-agent-app-role-\d+$/D', (string)$app->name) === 1 => "chat:$app->id",
            default                                                             => "key:$app->id",
        };
    }

    /** @var array<string, array> */
    private array $compared = [];

    /**
     * Where two sets of rights differ: tables one by one, as far as their names are known; "*" for all others.
     *
     * @return list<array{service: ?string, table: ?string, was: string, is: string}> some with `component`, or with `rows`: fewer, more or other
     */
    private function between(RoleRights $was, RoleRights $is): array
    {
        $key = $was->digest() . $is->digest();
        if (isset($this->compared[$key]) || $was->digest() === $is->digest()) {
            return $this->compared[$key] ??= [];
        }
        $lines = [];
        foreach ([...$was->lines(), ...$is->lines()] as $line) {
            $lines[(int)$line['service_id']][strtolower($line['component'])] = $line['component'];
        }
        $everywhere = RoleRights::of($was->lines(0))->digest() !== RoleRights::of($is->lines(0))->digest();
        $unknown = array_diff(array_filter(array_keys($lines)), array_keys($this->serviceById));
        if ($everywhere || $unknown) {
            $this->knowServices(DB::table('service')->where('is_active', true)->when(!$everywhere, static fn($query) => $query->whereIn('id', $unknown)));
        }
        $out = [];
        foreach ($everywhere ? array_keys($this->serviceById) : array_filter(array_keys($lines)) as $id) {
            if (!$service = $this->serviceById[$id] ?? null) {
                continue;
            }
            $places = [];
            foreach ($lines[$id] ?? [] as $component) {
                if ($service->tables && preg_match('~^_table/([^/*{]+)(/|$)~', $component, $m)) {
                    $places['t ' . strtolower($m[1])] = [$m[1], null, "_table/$m[1]"];
                } elseif ($component !== '' && $component !== '*' && !($service->tables && in_array(rtrim($component, '/*'), ['_table'], true))) {
                    $places['c ' . strtolower($component)] = [null, $component, str_replace('*', self::ANY, $component)];
                }
            }
            if ($service->tables) {
                $names = $this->kept->names((string)$service->name);
                foreach ($names ?? [] as $name) {
                    $places['t ' . strtolower($name)] ??= [$name, null, "_table/$name"];
                }
                $places += $names === null ? ['t *' => ['*', null, '_table/' . self::ANY]] : [];
            } else {
                $places['c '] = [null, null, null];
            }
            foreach ($places as [$table, $component, $asked]) {
                $rows = $asked === null ? [] : self::rows($was, $is, $id, $asked);
                $change = match (true) {
                    $asked === null => ['was' => $was->somewhere($id), 'is' => $is->somewhere($id)],
                    $table !== null => ['was' => $was->onTable($id, substr($asked, 7)), 'is' => $is->onTable($id, substr($asked, 7))],
                    default         => ['was' => $was->can($id, $asked), 'is' => $is->can($id, $asked)],
                } + $rows;
                if ($change['was'] !== $change['is'] || isset($change['rows'])) {
                    $out[] = ['service' => (string)$service->name, 'table' => $table] + ($component === null ? [] : ['component' => $component]) + $change;
                }
            }
        }

        return $this->compared[$key] = $out;
    }

    /** Whether other row conditions hold for what may be done both now and then. */
    private static function rows(RoleRights $was, RoleRights $is, int $service, string $component): array
    {
        $both = $was->allowed($service, $component) & $is->allowed($service, $component);
        foreach (RoleRights::VERBS as $verb) {
            if ($both & $verb) {
                [$before, $after] = [$was->filters($service, $component, $verb), $is->filters($service, $component, $verb)];
                if ($before != $after) {
                    return ['rows' => $before === null ? 'fewer' : ($after === null ? 'more' : 'other')];
                }
            }
        }

        return [];
    }

    private function limitsNow(): array
    {
        $out = [];
        $there = $this->draft->limits && Schema::hasTable('limits');
        foreach ($this->draft->limits as $limit) {
            $id = $this->draft->roles[$limit['role']]['id'];
            $now = $there && $id !== null
                ? DB::table('limits')->where('type', 'instance.role')->where('role_id', $id)->whereNull('verb')
                    ->where('period', array_search($limit['per'], Draft::PERIODS, true))->first(['id', 'name', 'rate', 'is_active'])
                : null;
            if ($now) {
                $this->limits["{$limit['role']} {$limit['per']}"] = $now;
            }
            $out[] = ['role' => $limit['role'], 'per' => $limit['per'], 'was' => $now && $now->is_active ? (int)$now->rate : null, 'is' => $limit['calls']];
        }

        return $out;
    }

    /** @return array{0: ?array, 1: mixed, 2: string[], 3: string[], 4: ?array} what the parts of other packages say, for `seen`, missing, needs, and who gets other columns */
    private function data(bool $brief): array
    {
        if (!Session::isSysAdmin()) {
            return [null, null, [], $this->draft->data ? ['data'] : [], null];
        }
        $answer = $seen = $moved = null;
        $missing = $needs = [];
        $draft = ['brief' => $brief, 'rights' => $this->planned] + $this->draft->toArray();
        $parts = RuleParts::offering(RulePart::DRAFT);
        foreach ($parts as $name => $part) {
            $said = $part->check($draft, $this->roleIds());
            $seen[$name] = $said['seen'] ?? null;
            $missing = [...$missing, ...($said['missing'] ?? [])];
            $needs = [...$needs, ...($said['needs'] ?? [])];
            $moved = isset($said['moved']) ? [...($moved ?? []), ...$said['moved']] : $moved;
            $answer = array_diff_key($said, ['seen' => 1, 'missing' => 1, 'needs' => 1, 'moved' => 1]) + ($answer ?? []);
        }
        if ($this->draft->data && !isset($parts['data'])) {
            $missing[] = 'data';
        }

        return [$answer, $seen, $missing, $needs, $moved];
    }

    /** @return string[] parts of the draft whose package is not there */
    private function missing(): array
    {
        $contacts = array_filter($this->draft->keys, static fn(array $key) => array_key_exists('contact_id', $key));

        return array_keys(array_filter([
            'limits'   => $this->draft->limits && (!class_exists('DreamFactory\Core\Limit\Models\Limit') || !Schema::hasTable('limits')),
            'contacts' => $contacts && !RuleFeatures::has(Contact::class),
        ]));
    }

    /** @return string[] what the person may not do of it: role, app, limit, contact */
    private function needs(): array
    {
        $calls = [];
        foreach ($this->draft->roles as $ref => $role) {
            if ($role['id'] === null || $this->payload[$ref]) {
                $calls[] = [$role['id'] === null ? Verbs::POST : Verbs::PATCH, 'role', $role['id']];
            }
        }
        foreach ($this->draft->keys as $key) {
            if ($key['id'] === null || $key['role'] !== null) {
                $calls[] = [$key['id'] === null ? Verbs::POST : Verbs::PATCH, 'app', $key['id']];
            }
        }
        foreach ($this->draft->keys as $key) {
            if (array_key_exists('contact_id', $key)) {
                $calls[] = [Verbs::PUT, 'contact', 'app/' . ($key['id'] ?? 0)];
            }
        }
        foreach ($this->draft->limits as $limit) {
            $there = $this->limits["{$limit['role']} {$limit['per']}"] ?? null;
            $calls[] = [$there ? Verbs::PATCH : Verbs::POST, 'limit', $there ? (int)$there->id : null];
        }

        return array_values(array_unique(array_column(array_filter(
            $calls,
            fn(array $call) => !$this->may($call[0], $call[1] . ($call[2] === null ? '' : "/$call[2]"))
        ), 1)));
    }

    private function may(string $verb, string $resource): bool
    {
        return (bool)Session::checkServicePermission($verb, $this->service, $resource, Session::getRequestor(), false);
    }

    private function requireMay(string $verb, string $resource): void
    {
        if (!$this->may($verb, $resource)) {
            throw RuleError::of(403, 'not_allowed', "Your role does not allow reading '$resource'.", ['resource' => $resource]);
        }
    }
}
