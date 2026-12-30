<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Which calls the daily tries make. For every key that works one table its role may read and up to two it may not; for
 * every API one call without a key. All of them read one record of a table: writing is never tried, nor are APIs where a
 * read may do something, signed-in people and administrators.
 *
 * It takes callers, roles and APIs as the rule sheet has them, so both speak of the same.
 */
class TryPlan extends RuleSheet
{
    const ANSWER = 'answer';
    const REFUSAL = 'refusal';

    const NO_KEY = 'nokey';

    /** Tables a key may not read that are tried with it. */
    const REFUSALS = 2;

    /** Signs of a table's name that are kept with a try. */
    const LONGEST = 191;

    /** Days whose calls say which table a key uses most. */
    const DAYS = 7;

    // Why something is not tried.
    const FEW_CALLS = 'limit';
    const SCRIPT = 'script';
    /** The database charges for a read (ChargedApis). Only calls that are to be refused are made there: these end before it. */
    const CHARGES = 'charged';
    const TABLES_UNKNOWN = 'tables_unknown';
    const TOO_MANY = 'too_many';

    /** Seconds the key of an agent must still be valid. */
    private const VALID = 900;

    /** @var array<string, int> number of tries that are not made, by why */
    public array $left = [];

    /** @var list<array{caller: string, app_id: ?int, role_id: ?int, rights: ?string, service_id: int, service: string, table: string, want: string}> */
    public array $calls = [];

    /** @var array<int, object> the active database APIs, by id: name, charged, tables (by name in small letters, null: not known) and scripts */
    protected array $places = [];

    /** @param int $most calls in one run */
    public static function make(int $most): static
    {
        $plan = new static();
        $all = RoleRights::ofRoles();
        $plan->places = static::places($all);
        $keys = static::workingKeys($all);
        $used = static::mostRead();
        $limits = TryLimits::stored();
        $nobody = $plan->readByNobody($all);

        foreach ($plan->places as $id => $place) {
            if ($tables = static::quiet($place)) {
                $plan->add(static::NO_KEY, null, null, null, $id, reset($tables), static::REFUSAL, $most);
            }
        }
        $byRole = [];
        foreach ($keys as $key) {
            $byRole[$key['role_id']][] = $key;
        }
        foreach ($byRole as $roleId => $some) {
            $views = $plan->views($all[$roleId]);
            $refusals = $plan->refusals($views, $nobody);
            foreach ($some as $key) {
                $with = [$key['id'], $key['app_id'], $roleId, $all[$roleId]->digest()];
                foreach ($refusals as [$id, $name]) {
                    $plan->add(...[...$with, $id, $name, static::REFUSAL, $most]);
                }
                if ($read = $plan->toRead($roleId, $all[$roleId], $views, $used[$key['app_id']] ?? [], $limits)) {
                    $plan->add(...[...$with, ...$read, static::ANSWER, $most]);
                }
            }
        }

        return $plan;
    }

    /** @return array<string, ?string> when the key of each caller was made */
    public static function madeAt(): array
    {
        return array_column(static::keys()[0], 'made_at', 'id');
    }

    protected function add(string $caller, ?int $appId, ?int $roleId, ?string $rights, int $id, string $table, string $want, int $most): void
    {
        if (count($this->calls) >= $most) {
            $this->leave(static::TOO_MANY);

            return;
        }
        $this->calls[] = ['caller' => $caller, 'app_id' => $appId, 'role_id' => $roleId, 'rights' => $rights,
            'service_id' => $id, 'service' => $this->places[$id]->name, 'table' => $table, 'want' => $want];
    }

    protected function leave(string $why): void
    {
        $this->left[$why] = ($this->left[$why] ?? 0) + 1;
    }

    /** @return array<int, object> in the order of the sheet */
    protected static function places(array $rights): array
    {
        $scripts = static::scripts();
        $places = [];
        $apis = static::apis($rights);
        $charged = ChargedApis::among($apis);
        foreach ($apis as $api) {
            if ($api->kind !== 'tables' || !$api->is_active) {
                continue;
            }
            $names = TableNames::kept($api->name);
            if ($names !== null) {
                $names = array_filter($names, static fn(string $name) => mb_strlen($name) <= static::LONGEST);
                $names = array_combine(array_map('strtolower', $names), $names);
                // a name with a sign that means something in an address cannot be asked for in the plain way
                $names = array_diff_key($names, array_fill_keys(ApiRights::odd($names), true));
                ksort($names, SORT_NATURAL);
            }
            $places[(int)$api->id] = (object)[
                'name'    => (string)$api->name,
                'charged' => isset($charged[(int)$api->id]),
                'tables'  => $names,
                'scripts' => $scripts[strtolower($api->name)] ?? [],
            ];
        }

        return $places;
    }

    /** Whether a table is only read when it is read, and starts nothing. */
    protected static function isQuiet(object $place, string $table): bool
    {
        return !isset($place->scripts['*']) && !isset($place->scripts[$table]);
    }

    /** @return array<string, string> the tables of an API that start nothing */
    protected static function quiet(object $place): array
    {
        return array_diff_key(isset($place->scripts['*']) ? [] : $place->tables ?? [], $place->scripts);
    }

    /**
     * Tables whose reading starts a script or a message to somewhere: they are not tried, as those do more than answer.
     *
     * @return array<string, array<string, true>> by API, then by table; "*" for all of them
     */
    protected static function scripts(): array
    {
        $events = [
            ...static::optional('event_script', static fn() => DB::table('event_script')->where('is_active', true)->pluck('name')->all()),
            ...static::optional('service_event_map', static fn() => DB::table('service_event_map')->pluck('event')->all()),
        ];
        $found = [];
        foreach ($events as $event) {
            [$api, $rest] = explode('.', strtolower((string)$event), 2) + [1 => ''];
            if (preg_match('/^_table\.([^.{}*]+)(\.\{id\})?\.(\w+)/', $rest, $m)) {
                if ($m[2] === '' && $m[3] === 'get') {
                    $found[$api][$m[1]] = true;
                }
            } elseif (str_contains($rest, '*') || preg_match('/(^|\.)get(\.|$)/', $rest) && !preg_match('/^_(schema|proc|func)/', $rest)) {
                $found[$api]['*'] = true;
            }
        }

        return $found;
    }

    /** Keys, agents and AI chats that work, with a role that is there and switched on. */
    protected static function workingKeys(array $rights): array
    {
        $ended = static::endedAgents();

        return array_filter(
            static::callers(static::roles($rights), static::keys()[0]),
            static fn(array $key) => $key['works'] && !isset($ended[$key['id']])
        );
    }

    /** @return array<string, true> agents whose key is no longer valid, or not for the time of a run */
    protected static function endedAgents(): array
    {
        return static::optional('agents', static function () {
            $ended = [];
            foreach (DB::table('agents')->whereNotNull('key_issued_at')->get(['id', 'key_issued_at', 'key_ttl_hours']) as $agent) {
                $end = Carbon::parse((string)$agent->key_issued_at, config('app.timezone'))->addHours((int)$agent->key_ttl_hours);
                if ($end->getTimestamp() < Carbon::now()->getTimestamp() + self::VALID) {
                    $ended["agent:{$agent->id}"] = true;
                }
            }

            return $ended;
        });
    }

    /** @return array<int, list<array{0: string, 1: string}>> API and table in small letters by key, the most read ones first; none without the count of df-agents */
    protected static function mostRead(): array
    {
        return static::optional('agent_activity_day', static function () {
            $used = [];
            $rows = DB::table('agent_activity_day')->where('day', '>=', Carbon::now('UTC')->subDays(static::DAYS)->format('Y-m-d'))
                ->whereNotNull('app_id')->whereNotNull('table_name')->where('reads', '>', 0)
                ->groupBy('app_id', 'service_name', 'table_name')
                ->get(['app_id', 'service_name', 'table_name', DB::raw('sum(' . DB::getQueryGrammar()->wrap('reads') . ') as calls')])
                ->sortBy([['calls', 'desc'], ['service_name', 'asc'], ['table_name', 'asc']]);
            foreach ($rows as $row) {
                $used[(int)$row->app_id][] = [strtolower($row->service_name), strtolower($row->table_name)];
            }

            return $used;
        });
    }

    /** @return array<int, ApiRights> what a role may do with the tables of each API whose tables are known */
    protected function views(RoleRights $rights): array
    {
        $views = [];
        foreach ($this->places as $id => $place) {
            if ($place->tables) {
                $views[$id] = new ApiRights($rights, $id, $place->tables, []);
            }
        }

        return $views;
    }

    /** @return list<array{0: int, 1: string}> the first tables that no role may read */
    protected function readByNobody(array $rights): array
    {
        $found = [];
        foreach ($this->places as $id => $place) {
            $tables = static::quiet($place);
            foreach ($rights as $of) {
                if (!$tables) {
                    break;
                }
                $view = new ApiRights($of, $id, $place->tables, []);
                $tables = array_filter($tables, static fn($name, $table) => !str_contains($view->can((string)$table), RoleRights::READ), ARRAY_FILTER_USE_BOTH);
            }
            foreach ($tables as $name) {
                $found[] = [$id, $name];
                if (count($found) === static::REFUSALS) {
                    return $found;
                }
            }
        }

        return $found;
    }

    /**
     * Tables a role may not read: those nobody may, which are the same for all keys, then others by name.
     *
     * @param array<int, ApiRights> $views
     */
    protected function refusals(array $views, array $found): array
    {
        foreach ($views as $id => $view) {
            foreach (static::quiet($this->places[$id]) as $table => $name) {
                if (count($found) >= static::REFUSALS) {
                    return $found;
                }
                if (!str_contains($view->can((string)$table), RoleRights::READ) && !in_array([$id, $name], $found, true)) {
                    $found[] = [$id, $name];
                }
            }
        }

        return $found;
    }

    /**
     * A table the role may read: the one the key read most lately, else the first by name. Null, with the reason noted,
     * when there is one that cannot be tried; null as well when there is none.
     *
     * @param array<int, ApiRights>                $views
     * @param list<array{0: string, 1: string}>    $used
     *
     * @return array{0: int, 1: string}|null
     */
    protected function toRead(int $roleId, RoleRights $rights, array $views, array $used, TryLimits $limits): ?array
    {
        $why = null;
        $full = [];
        foreach ($this->readable($rights, $views, $used) as [$id, $table, $name]) {
            $place = $this->places[$id];
            if (isset($full[$id])) {
                continue;
            }
            if ($place->charged) {
                $why ??= static::CHARGES;
            } elseif (!static::isQuiet($place, $table)) {
                $why ??= static::SCRIPT;
            } elseif (!$limits->take($roleId, $id, $name)) {
                $why ??= static::FEW_CALLS;
                $full[$id] = true;
            } else {
                return [$id, $name];
            }
        }
        foreach ($this->places as $id => $place) {
            if ($why === null && $place->tables === null && $rights->somewhere($id) !== '') {
                $why = static::TABLES_UNKNOWN;
            }
        }
        if ($why !== null) {
            $this->leave($why);
        }

        return null;
    }

    /** @return \Generator<array{0: int, 1: string, 2: string}> API, table in small letters and as it is asked for */
    protected function readable(RoleRights $rights, array $views, array $used): \Generator
    {
        $may = static fn(int $id, string $table) => str_contains($rights->can($id, "_table/$table"), RoleRights::READ);
        $ids = $used ? array_flip(array_map(static fn(object $place) => strtolower($place->name), $this->places)) : [];
        foreach ($used as [$api, $table]) {
            $id = $ids[$api] ?? null;
            // of an API whose tables are not known, one that answered lately is
            $name = $id === null ? null : ($this->places[$id]->tables === null ? $table : $this->places[$id]->tables[$table] ?? null);
            if ($name !== null && $may($id, $name)) {
                yield [$id, $table, $name];
            }
        }
        foreach ($views as $id => $view) {
            foreach ($this->places[$id]->tables as $table => $name) {
                // the list of records is asked for, and a role may allow single ones only
                if (str_contains($view->can((string)$table), RoleRights::READ) && $may($id, $name)) {
                    yield [$id, (string)$table, $name];
                }
            }
        }
    }
}
