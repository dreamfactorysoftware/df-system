<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * What a person can call: with which key, in which role, and what these roles allow.
 *
 * The role of a call is decided as at sign-in (Session::setSessionData() in df-core): the role given to the person
 * for the key, otherwise the key's own role. Holds names and ids, never a key.
 */
class PersonReach
{
    /** The role was given to the person for this key. */
    const OWN = 'person';
    /** The key has it for everybody. */
    const OF_KEY = 'key';

    /** Most keys made by the person that are listed. */
    const MAX_MADE = 100;

    /**
     * @return array{id: int, name: string|null, is_active: bool, is_sys_admin: bool, full_access: bool,
     *               last_sign_in: string|null, keys: array, roles: array, keys_made: array}
     */
    public static function of(User $user): array
    {
        $given = DB::table('user_to_app_to_role')->where('user_id', $user->id)->orderBy('id')->get(['app_id', 'role_id'])->unique('app_id');
        $apps = DB::table('app')->whereIn('id', $given->pluck('app_id')->all())->orderBy('name')->get(['id', 'name', 'is_active', 'role_id'])->keyBy('id');
        $made = DB::table('app')->where('created_by_id', $user->id)->orderByDesc('id')->limit(static::MAX_MADE)->get(['id', 'name', 'is_active', 'role_id']);

        $roleIds = $given->pluck('role_id')->merge($apps->pluck('role_id'))->merge($made->pluck('role_id'))->filter()->unique()->values()->all();
        $roles = DB::table('role')->whereIn('id', $roleIds)->get(['id', 'name', 'is_active'])->keyBy('id');

        $keys = [];
        foreach ($given as $row) {
            if ($app = $apps->get($row->app_id)) {
                $own = $roles->get($row->role_id);
                $keys[] = static::key($app, $own ?: $roles->get($app->role_id), $own ? static::OWN : static::OF_KEY);
            }
        }
        usort($keys, fn($a, $b) => strnatcasecmp($a['name'], $b['name']) ?: $a['app_id'] <=> $b['app_id']);
        $used = array_values(array_unique(array_filter(array_column($keys, 'role_id'))));
        $access = static::access($used);
        $isAdmin = (bool)$user->is_sys_admin;

        return [
            'id'           => (int)$user->id,
            'name'         => $user->name,
            'is_active'    => (bool)$user->is_active,
            'is_sys_admin' => $isAdmin,
            // an administrator without a role is asked by nobody
            'full_access'  => $isAdmin && $given->isEmpty(),
            'last_sign_in' => static::date(DB::table('user')->where('id', $user->id)->value('last_login_date')),
            'keys'         => $keys,
            'roles'        => array_map(fn($id) => [
                'role_id'   => $id,
                'name'      => $roles[$id]->name,
                'is_active' => (bool)$roles[$id]->is_active,
                'access'    => $access[$id] ?? [],
            ], $used),
            'keys_made'    => $made->map(fn($app) => static::key($app, $roles->get($app->role_id), static::OF_KEY))->all(),
        ];
    }

    /** `works`: the key and the role are on. */
    protected static function key(object $app, ?object $role, string $from): array
    {
        return [
            'app_id'    => (int)$app->id,
            'name'      => (string)$app->name,
            'is_active' => (bool)$app->is_active,
            'role_id'   => $role ? (int)$role->id : null,
            'role'      => $role ? $role->name : null,
            'role_from' => $role ? $from : null,
            'works'     => (bool)$app->is_active && $role && $role->is_active,
        ];
    }

    /** @return array<int, array> what roles allow calls from outside to do, by role */
    public static function access(array $roleIds): array
    {
        $rows = DB::table('role_service_access as a')->leftJoin('service as s', 's.id', '=', 'a.service_id')
            ->whereIn('a.role_id', $roleIds)->orderBy('s.name')->orderBy('a.component')->orderBy('a.id')
            ->get(['a.role_id', 'a.service_id', 'a.component', 'a.verb_mask', 'a.requestor_mask', 'a.filters', 's.name', 's.label', 's.type', 's.is_active']);
        $access = [];
        foreach ($rows as $row) {
            if (((int)$row->requestor_mask & ServiceRequestorTypes::API) === 0) {
                continue; // for scripts only
            }
            $component = (string)$row->component;
            $access[(int)$row->role_id][] = [
                'service_id' => $row->service_id === null ? null : (int)$row->service_id, // null: every API
                'service'    => $row->name,
                'label'      => $row->label,
                'type'       => $row->type,
                'is_active'  => $row->service_id === null || (bool)$row->is_active,
                'component'  => $component === '' ? null : $component,
                'table'      => preg_match('~^_table/([^/*]+)(?:/\*?)?$~', $component, $m) ? $m[1] : null,
                'verbs'      => VerbsMask::maskToArray((int)$row->verb_mask),
                'filtered'   => !empty(json_decode((string)$row->filters, true)),
            ];
        }

        return $access;
    }

    /** Stored in the time zone of the application. */
    protected static function date($value): ?string
    {
        return $value ? \Illuminate\Support\Carbon::parse((string)$value, config('app.timezone'))->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }
}
