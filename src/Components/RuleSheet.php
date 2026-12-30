<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\ServiceTypeGroups;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * What every role may do with every API and table, and who calls with it (system/rule_sheet).
 *
 * Rights hang on the role, so there is one entry per role and the callers are listed with it. It is worked out from
 * the roles and the lists of tables DreamFactory keeps; a database is only asked when that is wished for (refresh).
 */
class RuleSheet
{
    /** APIs whose tables are listed. */
    const WITH_TABLES = [ServiceTypeGroups::DATABASE, 'Big Data'];

    /** APIs that are one line each. Sign-in, logs, caches, AI servers and the system API are not in the sheet. */
    const WHOLE = [ServiceTypeGroups::REMOTE, ServiceTypeGroups::SCRIPT, ServiceTypeGroups::FILE, 'Excel', 'API Builder', ServiceTypeGroups::EMAIL];

    /** What comes with DreamFactory. In the sheet when a role names it, like services that are named after their type. */
    const SEEDED = [
        'system', 'api_docs', 'files', 'logs', 'db', 'email', 'user', 'script', 'ui', 'schema', 'api_doc', 'file', 'log',
        'admin', 'df-admin', 'dreamfactory', 'cache', 'push', 'pub_sub',
    ];

    /** Keys DreamFactory brings for its own pages. */
    const OWN_KEYS = ['admin', 'api_docs', 'file_manager'];

    /** Tables times roles in one answer. */
    const MAX_CELLS = 20000;

    const TABLES = 200;
    const MAX_TABLES = 1000;

    /**
     * @param array{tables?: bool, service?: ?string, role?: ?int, q?: ?string, limit?: int, offset?: int, refresh?: bool} $ask
     *
     * @throws RestException 404 for an API or a role that is not there or not shown, 502 when the database cannot be read
     */
    public static function of(SheetScope $scope, array $ask = []): array
    {
        $only = $ask['service'] ?? null;
        $q = strtolower((string)($ask['q'] ?? ''));
        $offset = (int)($ask['offset'] ?? 0);
        $limit = (int)($ask['limit'] ?? static::TABLES);

        $rights = RoleRights::ofRoles();
        $shown = $hidden = [];
        foreach (static::apis($rights) as $api) {
            $scope->api((int)$api->id) ? $shown[] = $api : $hidden[] = $api;
        }
        if ($only !== null && !in_array($only, array_column($shown, 'name'), true)) {
            throw RuleError::of(404, 'service', "There is no API '$only'.");
        }
        $roles = static::roles($rights);
        [$people, $admins] = static::people();
        [$keys, $withoutRole] = static::keys();
        $callers = static::callers($roles, [...$keys, ...$people]);
        $hiddenCallers = array_filter($callers, static fn(array $one) => !(isset($one['user_id']) ? $scope->people : $scope->keys));
        $callers = array_values(array_diff_key($callers, $hiddenCallers));
        $hiddenRoles = $scope->roles ? 0 : count($roles);
        $roles = $scope->roles ? $roles : [];
        if (($role = $ask['role'] ?? null) !== null) {
            if (!$roles = array_intersect_key($roles, [$role => true])) {
                throw RuleError::of(404, 'role', "There is no role $role.");
            }
            $callers = array_values(array_filter($callers, static fn(array $one) => $one['role_id'] === $role));
        }
        $rights = array_intersect_key($rights, $roles);

        $charged = ChargedRows::among($shown);
        $sheet = ['apis' => []];
        $names = $views = [];
        $hiddenTables = 0;
        foreach ($shown as $api) {
            if ($only !== null && $api->name !== $only) {
                continue;
            }
            $id = (int)$api->id;
            $entry = [
                'service_id' => $id, 'service' => $api->name, 'label' => $api->label ?: $api->name, 'type' => $api->type,
                'kind' => $api->kind, 'is_active' => (bool)$api->is_active,
                'charged' => isset($charged[$id]), 'show_rows' => $charged[$id] ?? false, 'tables' => null, 'tables_known' => true, 'roles' => [],
            ];
            if ($api->kind === 'whole') {
                foreach ($rights as $roleId => $of) {
                    if ('' !== $can = $of->somewhere($id)) {
                        $entry['roles'][$roleId] = ['can' => $can];
                    }
                }
            } else {
                $list = $only !== null && !empty($ask['refresh']) ? static::read($api->name) : TableNames::kept($api->name);
                $entry['tables_known'] = $list !== null;
                if ($list !== null) {
                    $all = count($list);
                    $list = $scope->apis ? $list : array_filter($list, static fn(string $name) => $scope->table($id, $name));
                    $hiddenTables += $all - count($list);
                    $entry['tables'] = count($list);
                    $list = array_combine(array_map('strtolower', $list), $list);
                    ksort($list, SORT_NATURAL);
                    $names[$api->name] = $list;
                }
                $odd = $list ? ApiRights::odd($list) : [];
                foreach ($rights as $roleId => $of) {
                    $view = new ApiRights($of, $id, $list ?? ApiRights::namedIn($of->lines($id)), $odd);
                    $views[$api->name][$roleId] = $view;
                    $sums = $view->sums() + ['other' => count(static::others($of->lines($id), '~^_(proc|func)/~i'))];
                    if ($list === null && $view->all !== '') {
                        // the number of tables is not known, but that it is all of them
                        $sums['all'] = $view->all;
                    }
                    if (array_filter($sums)) {
                        $entry['roles'][$roleId] = $sums;
                    }
                }
            }
            $entry['roles'] = (object)$entry['roles'];
            $sheet['apis'][] = $entry;
        }

        $cells = array_sum(array_map('count', $names)) * count($roles);
        $tooLarge = $only === null && $q === '' && !empty($ask['tables']) && $cells > static::MAX_CELLS;
        $count = 0;
        if (!$tooLarge && ($only !== null || $q !== '' || !empty($ask['tables']))) {
            $paged = $only !== null || $q !== '';
            $tables = $other = [];
            foreach ($names as $service => $list) {
                foreach ($list as $table => $name) {
                    if (($q !== '' && !str_contains((string)$table, $q)) || ++$count <= $offset || ($paged && $count > $offset + $limit)) {
                        continue;
                    }
                    $can = $filtered = [];
                    foreach ($views[$service] ?? [] as $roleId => $view) {
                        if ('' !== $letters = $view->can((string)$table)) {
                            $can[$roleId] = $letters;
                            if ($view->filtered((string)$table)) {
                                $filtered[] = (string)$roleId;
                            }
                        }
                    }
                    $tables[] = ['service' => $service, 'table' => $name, 'can' => (object)$can, 'filtered' => $filtered];
                }
            }
            $sheet['tables'] = $tables;
            if ($q === '') {
                foreach ($shown as $api) {
                    if (isset($views[$api->name])) {
                        $other = [...$other, ...static::otherParts($api, $rights, $scope)];
                    }
                }
                $sheet['other'] = $other;
            }
        }

        $of = [];
        foreach ($callers as $caller) {
            $of[$caller['role_id']][] = $caller['id'];
        }
        $sheet['roles'] = array_values(array_map(static fn(array $one) => $one + ['callers' => $of[$one['id']] ?? []], $roles));
        $sheet['callers'] = $callers;
        // as in system/admin, a list that is for administrators without a role
        $sheet['admins'] = $scope->full ? $admins : count($admins);
        $sheet['without_role'] = $withoutRole;
        $sheet['hidden'] = ['apis' => count($hidden), 'roles' => $hiddenRoles, 'callers' => count($hiddenCallers), 'tables' => $hiddenTables];
        $sheet['meta'] = [
            'cells' => $cells, 'too_large' => $tooLarge, 'count' => $count, 'offset' => $offset, 'limit' => $limit,
        ];

        return ['version' => substr(hash('sha256', json_encode($sheet, JSON_PARTIAL_OUTPUT_ON_ERROR)), 0, 8)] + $sheet;
    }

    /** The APIs of the sheet by label, each with `kind`: tables or whole. */
    protected static function apis(array $rights): array
    {
        $named = [];
        foreach ($rights as $of) {
            $named += array_fill_keys($of->services(), true);
        }
        $kinds = [];
        foreach (\ServiceManager::getServiceTypes() as $type) {
            $groups = (array)$type->getGroup();
            $kinds[$type->getName()] = array_intersect($groups, static::WITH_TABLES) ? 'tables' : (array_intersect($groups, static::WHOLE) ? 'whole' : null);
        }
        $apis = [];
        foreach (DB::table('service')->get(['id', 'name', 'label', 'type', 'is_active', 'created_by_id']) as $api) {
            $name = strtolower($api->name);
            $brought = $api->created_by_id === null && (in_array($name, static::SEEDED, true) || $name === strtolower($api->type));
            if (isset($kinds[$api->type]) && (!$brought || isset($named[(int)$api->id]))) {
                $api->kind = $kinds[$api->type];
                $apis[] = $api;
            }
        }
        usort($apis, static fn($a, $b) => strnatcasecmp($a->label ?: $a->name, $b->label ?: $b->name) ?: $a->id <=> $b->id);

        return $apis;
    }

    /** @return array<int, array> by id, in the order of their names */
    protected static function roles(array $rights): array
    {
        $roles = [];
        foreach (DB::table('role')->get(['id', 'name', 'is_active']) as $role) {
            $id = (int)$role->id;
            if (isset($rights[$id])) {
                $roles[$id] = ['id' => $id, 'name' => (string)$role->name, 'is_active' => (bool)$role->is_active, 'rights' => $rights[$id]->digest()];
            }
        }
        uasort($roles, static fn($a, $b) => strnatcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);

        return $roles;
    }

    /**
     * @param array<int, array> $roles
     * @param array[]           $callers
     *
     * @return array[] those with a role that is there, with `works`, by name
     */
    protected static function callers(array $roles, array $callers): array
    {
        $callers = array_filter($callers, static fn(array $one) => isset($roles[$one['role_id']]));
        foreach ($callers as &$one) {
            $one['works'] = $one['works'] && $roles[$one['role_id']]['is_active'];
        }
        unset($one);
        usort($callers, static fn($a, $b) => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['id'], $b['id']));

        return $callers;
    }

    /**
     * Keys, agents and the AI chat, which come in with a key, and how many keys have no role.
     *
     * @return array{0: array[], 1: int}
     */
    protected static function keys(): array
    {
        $agents = static::agents();
        $through = static::through();
        $owners = Contacts::owners();
        $keys = [];
        $without = 0;
        foreach (DB::table('app')->get(['id', 'name', 'role_id', 'is_active', 'created_by_id', 'created_date']) as $app) {
            $id = (int)$app->id;
            $name = (string)$app->name;
            if (!$app->role_id) {
                $without += $app->created_by_id === null && in_array($name, static::OWN_KEYS, true) ? 0 : 1;
                continue;
            }
            $active = (bool)$app->is_active;
            $madeAt = static::time($app->created_date);
            $key = ['id' => "key:$id", 'name' => $name, 'owner' => Contacts::ownerIn($owners, $id, $madeAt)];
            if (preg_match('/^agent:(\d+)$/D', $name, $m)) {
                $agent = $agents[(int)$m[1]] ?? null;
                $active = $active && ($agent->is_active ?? true);
                $key = [
                    'id'    => $name,
                    'name'  => $agent->name ?? $name,
                    'owner' => $agent?->owner_id ? ['contact_id' => null, 'user_id' => (int)$agent->owner_id, 'name' => static::personName($agent), 'deputy' => null] : null,
                ];
            } elseif (preg_match('/^ai-agent-app-role-\d+$/D', $name)) {
                $key['id'] = "chat:$id";
            }
            $keys[] = ['id' => $key['id'], 'app_id' => $id, 'name' => $key['name'], 'role_id' => (int)$app->role_id, 'is_active' => $active,
                'works' => $active, 'through' => $through[$id] ?? [], 'owner' => $key['owner'], 'made_at' => $madeAt];
        }

        return [$keys, $without];
    }

    /** @return array<int, object> by id: name, is_active, owner_id and the name of the owner; none without df-agents */
    protected static function agents(): array
    {
        return static::optional('agents', static fn() => DB::table('agents')->leftJoin('user as u', 'u.id', '=', 'agents.owner_id')
            ->get(['agents.id', 'agents.name', 'agents.is_active', 'agents.owner_id', 'u.name as person', 'u.first_name', 'u.last_name', 'u.email'])
            ->keyBy('id')->all());
    }

    /** @return array<int, string[]> names of the MCP servers that use a key, by its app */
    protected static function through(): array
    {
        return static::optional('mcp_server_config', static function () {
            $of = [];
            foreach (DB::table('mcp_server_config as c')->join('service as s', 's.id', '=', 'c.service_id')->whereNotNull('c.app_id')
                ->orderBy('s.name')->get(['c.app_id', 's.name']) as $row) {
                $of[(int)$row->app_id][] = (string)$row->name;
            }

            return $of;
        });
    }

    /** What another package keeps. The sheet stands without it. */
    protected static function optional(string $table, \Closure $read): array
    {
        try {
            return Schema::hasTable($table) ? $read() : [];
        } catch (\Throwable $e) {
            Log::warning("The rule sheet is made without $table: " . $e->getMessage());

            return [];
        }
    }

    /** Whether this is the address of the user AI Chat works with for a role. */
    public static function isOfChat(string $email): bool
    {
        return preg_match('/^ai-agent-role-\d+@dreamfactory\.local$/iD', $email) === 1;
    }

    /**
     * People who sign in with a role, once for each of their roles, and the administrators.
     *
     * @return array{0: array[], 1: array[]}
     */
    protected static function people(): array
    {
        $you = (int)Session::getCurrentUserId();
        $people = $admins = [];
        $rows = DB::table('user as u')->leftJoin('user_to_app_to_role as r', 'r.user_id', '=', 'u.id')->leftJoin('app as a', 'a.id', '=', 'r.app_id')
            ->where(static fn($query) => $query->where('u.is_sys_admin', true)->orWhereNotNull('r.role_id'))
            ->orderBy('u.id')->orderBy('r.id')
            ->get(['u.id', 'u.name as person', 'u.first_name', 'u.last_name', 'u.email', 'u.is_active', 'u.is_sys_admin', 'r.role_id', 'a.is_active as app_active']);
        foreach ($rows as $row) {
            $id = (int)$row->id;
            if ($row->is_sys_admin) {
                if ($row->is_active) {
                    $admins[$id] = ['user_id' => $id, 'name' => static::personName($row), 'you' => $id === $you,
                        'restricted' => $row->role_id !== null || !empty($admins[$id]['restricted'])];
                }
                continue;
            }
            // the user AI Chat works with comes in with its key
            if (static::isOfChat((string)$row->email)) {
                continue;
            }
            $of = "person:$id:" . (int)$row->role_id;
            $works = $row->is_active && $row->app_active;
            $people[$of] ??= ['id' => $of, 'user_id' => $id, 'name' => static::personName($row), 'role_id' => (int)$row->role_id,
                'is_active' => (bool)$row->is_active, 'works' => false, 'through' => [], 'owner' => null, 'made_at' => null];
            $people[$of]['works'] = $people[$of]['works'] || $works;
        }
        usort($admins, static fn($a, $b) => strnatcasecmp($a['name'], $b['name']) ?: $a['user_id'] <=> $b['user_id']);

        return [array_values($people), $admins];
    }

    protected static function personName(object $row): string
    {
        $name = trim((string)$row->person) ?: trim($row->first_name . ' ' . $row->last_name);

        return $name ?: (string)$row->email;
    }

    /** Stored in the time zone of the application. */
    protected static function time($value): ?string
    {
        return $value ? Carbon::parse((string)$value, config('app.timezone'))->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }

    /** @throws RestException */
    protected static function read(string $service): array
    {
        try {
            return TableNames::read($service);
        } catch (\Throwable $e) {
            Log::warning("The tables of $service could not be read: " . $e->getMessage());
            throw RuleError::of(502, 'database', 'The database could not be read. The log of this server says why.');
        }
    }

    /**
     * The parts of an API that lines about calls from outside allow something for, by the pattern they have to fit.
     *
     * @return array<string, string> by the name in small letters
     */
    protected static function others(array $lines, string $pattern): array
    {
        $others = [];
        foreach ($lines as $line) {
            if ($line['verbs'] && ($line['requestors'] & ServiceRequestorTypes::API) && preg_match($pattern, $line['component'])) {
                $others[strtolower($line['component'])] ??= $line['component'];
            }
        }

        return $others;
    }

    /** What roles name beside the tables: procedures, functions, the schema. */
    protected static function otherParts(object $api, array $rights, SheetScope $scope): array
    {
        $id = (int)$api->id;
        $parts = $found = [];
        foreach ($rights as $of) {
            $parts += static::others($of->lines($id), '~^_(?!table(/|$))~i');
        }
        ksort($parts, SORT_NATURAL);
        foreach ($parts as $part) {
            if ($scope->component($id, $part)) {
                $can = array_filter(array_map(static fn(RoleRights $of) => $of->can($id, $part), $rights), static fn(string $can) => $can !== '');
                $found[] = ['service' => $api->name, 'component' => $part, 'can' => (object)$can];
            }
        }

        return $found;
    }
}
