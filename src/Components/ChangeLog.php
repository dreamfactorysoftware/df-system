<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Models\AdminUser;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\AppLookup;
use DreamFactory\Core\Models\BaseServiceConfigModel;
use DreamFactory\Core\Models\BaseSystemLookup;
use DreamFactory\Core\Models\CorsConfig;
use DreamFactory\Core\Models\EmailTemplate;
use DreamFactory\Core\Models\Lookup;
use DreamFactory\Core\Models\NonAdminUser;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\RoleLookup;
use DreamFactory\Core\Models\RoleServiceAccess;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Models\ServiceDoc;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Models\UserAppRole;
use DreamFactory\Core\Models\UserLookup;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Records who changed APIs, keys, roles, limits, users and settings (system_change_log, read with system/change_log).
 *
 * Two ways of noticing a change:
 *  - model events, for records that are saved and removed one by one. Nothing is read from the database for them.
 *  - watch(): the state before the first write is remembered and compared with the state at the end of the request.
 *    For everything that is written without model events: service configurations, rows that go away together with the
 *    record they belong to, data masking (see ChangeLogWatches).
 *
 * Changes are gathered while the request runs, folded into one row per record, and stored with one insert when the
 * request is done, before the answer is sent. A change made in a database transaction counts only once the
 * transaction is committed. Recording never makes a change fail: a problem goes to the application log.
 *
 * The log starts with the first administrator: what is there before belongs to the installation.
 *
 * Other packages may record what this class cannot see. It exists only with this version of df-system and later:
 *
 *   if (class_exists(\DreamFactory\Core\System\Components\ChangeLog::class)) {
 *       ChangeLog::record('masking', 'claims.members.email', 'claims.members.email', ChangeLog::CHANGED,
 *           [['field' => 'class', 'old' => null, 'new' => 'email']]);
 *   }
 */
class ChangeLog
{
    const TABLE = 'system_change_log';

    const CREATED = 'created';
    const CHANGED = 'changed';
    const DELETED = 'deleted';

    const ACTIONS = [self::CREATED, self::CHANGED, self::DELETED];

    const CONSOLE = 'console';

    /** What a scan of data masking changed; the actor is the person who started the scan. */
    const SCAN = 'scan';

    /** What the opening of a link for a key changed; the actor is the person when one is signed in. */
    const LINK = 'link';

    /** What the answer of somebody who decides about data changed. Give by() the name; there is no account. */
    const ANSWER = 'answer';

    /** Query parameter of every system write: why the change is made. */
    const NOTE = 'change_note';

    /** Taken back within so many seconds, a change was tried more than made. The same in the activity of df-masking. */
    const TRIED = 600;

    /** Longest note, in characters. */
    const NOTE_LENGTH = 200;

    /** Query parameter of every write: one id for all requests of one action, so that they are one change (8 to 64 signs). */
    const ACTION = 'change_id';

    /** Where a change came from, besides SCAN, LINK and ANSWER. */
    const INTERFACE = 'interface';
    const API = 'api';
    const COMMAND_LINE = 'command_line';
    /** An AI client with the administration tools of a system_mcp service, for the person who signed in with it. */
    const AI_CLIENT = 'ai_client';

    /** Columns of later migrations; without them the rest is stored. */
    const LATER = ['note', 'action_id', 'origin', 'undoes'];

    /** Service types whose records are shown as MCP servers. */
    const MCP_TYPES = ['mcp', 'system_mcp'];

    /** Model classes that are records of their own: [record type, field with the name]. Subclasses count too. */
    const RECORDS = [
        Service::class                                      => ['api', 'name'],
        App::class                                          => ['key', 'name'],
        Role::class                                         => ['role', 'name'],
        User::class                                         => ['user', 'name'],
        CorsConfig::class                                   => ['cors', 'origin'],
        BaseSystemLookup::class                             => ['lookup', 'name'],
        EmailTemplate::class                                => ['template', 'name'],
        'DreamFactory\Core\Limit\Models\Limit'              => ['limit', 'name'],
        'DreamFactory\Core\Script\Models\EventScript'       => ['script', 'name'],
        'DreamFactory\Core\Scheduler\Models\SchedulerTask'  => ['task', 'name'],
        'DreamFactory\Core\Semantic\Models\SemanticEntry'   => ['meaning', 'name'],
    ];

    /** Model classes that are a part of such a record: kind of row. */
    const PARTS = [
        RoleServiceAccess::class      => 'access',
        UserAppRole::class            => 'app_role',
        ServiceDoc::class             => 'doc',
        BaseServiceConfigModel::class => 'config',
    ];

    /** Subclasses in use. Others are found when they boot. */
    const SUBCLASSES = [
        AdminUser::class, NonAdminUser::class, Lookup::class, AppLookup::class, RoleLookup::class, UserLookup::class,
    ];

    /** Fields that are not worth a line, by record type: sign-ins, derived values, what is recorded elsewhere. */
    const IGNORED = [
        'api'   => ['config'],
        'user'  => ['last_login_date', 'remember_token', 'confirm_code'],
        'limit' => ['key_text'],
        // who approved it and when is what the entry says; the definition has a line for each of its parts
        'meaning' => ['approved_date', 'approved_by_id', 'definition'],
    ];

    /** Fields of a person that are named without their value: contact details do not outlive the account here. */
    const PERSONAL = ['first_name', 'last_name', 'phone'];

    /** The same when the person is removed. The entry keeps the name as record_name. */
    const PERSONAL_WHEN_DELETED = ['name', 'username', 'ldap_username', 'email'];

    /** Fields of a contact (type contact) that are named without their value, for the same reason. */
    const CONTACT = ['email', 'note'];

    /** Where the names of referenced records are, by table: the fields that hold a name, best first. */
    const NAMES = [
        'service' => ['name'],
        'role'    => ['name'],
        'app'     => ['name'],
        'user'    => ['name', 'email'],
    ];

    /** Most lines kept for one record in one request. */
    const MAX_LINES = 1000;

    /** Rows per insert. SQL Server takes 2100 values in one statement. */
    const INSERT_ROWS = 100;

    /** @var array changes of this request that were really made */
    protected static array $events = [];

    /** @var array state to compare at the end of the request, by key */
    protected static array $watches = [];

    protected static int $order = 0;

    /** @var int system service calls that write and are still running */
    protected static int $writing = 0;

    /** @var bool a system service call wrote in this request; middleware may add to it when the call is done */
    protected static bool $wrote = false;

    protected static ?array $who = null;

    protected static ?string $batch = null;

    /** @var string|null what the person wrote about the change that is being made */
    protected static ?string $note = null;

    /** @var string|null the entry that is being taken back, with a + behind it for all of its action */
    protected static ?string $undoes = null;

    protected static bool $storing = false;

    protected static bool $atExit = false;

    /** @var bool there is an administrator */
    protected static bool $installed = false;

    /** Forget everything that was gathered (tests). */
    public static function reset(): void
    {
        static::$events = static::$watches = [];
        static::$order = static::$writing = 0;
        static::$who = static::$batch = static::$note = static::$undoes = null;
        static::$storing = static::$wrote = static::$installed = false;
        ChangeLogWatches::reset();
    }

    public static function enabled(): bool
    {
        return (bool)config('df-change-log.enabled', true);
    }

    /**
     * Registers the listeners. Has to run before the first model is used.
     */
    public static function listen(Dispatcher $events): void
    {
        // Listeners are added by name, before any class is loaded. That puts them before the ones of the class itself,
        // which may end an event early, and it does not matter whether the class first boots while events are muted.
        $classes = array_merge(array_keys(static::RECORDS + static::PARTS), static::SUBCLASSES);
        static::listenTo($classes, $events);
        // the many configuration models, and subclasses of other packages
        $known = array_flip($classes);
        $events->listen('eloquent.booting: *', static function ($name, array $payload) use ($events, &$known): void {
            $model = $payload[0] ?? null;
            if ($model instanceof Model && !isset($known[$class = get_class($model)])) {
                $known[$class] = true;
                if (static::kind($model) !== false) {
                    static::listenTo([$class], $events);
                }
            }
        });
        // the state before the first write, when a service is loaded to be changed
        $events->listen('eloquent.retrieved: ' . Service::class, static function ($service): void {
            if (ChangeLogWatches::$services) {
                static::quietly(fn() => ChangeLogWatches::service((int)$service->getKey()));
            }
        });

        $events->listen(RequestHandled::class, static function (): void {
            static::flush();
            static::$batch = null;
        });
        $events->listen(CommandStarting::class, static function ($e): void {
            if ($e->command === 'df:masking') {
                static::quietly(fn() => ChangeLogWatches::maskingCommand($e->input));
            }
        });
        $done = [CommandFinished::class, JobProcessed::class, JobExceptionOccurred::class];
        $events->listen($done, static function (): void {
            if (app()->runningInConsole()) {
                static::flush();
                static::$batch = null;
            }
        });
    }

    /** @param string[] $classes models */
    protected static function listenTo(array $classes, Dispatcher $events): void
    {
        foreach (['saving', 'created', 'updated', 'deleting', 'deleted'] as $name) {
            $of = array_map(static fn($class) => "eloquent.$name: $class", $classes);
            $events->listen($of, static function ($model) use ($name): void {
                static::quietly(fn() => static::noticed($name, static::kind($model), $model));
            });
        }
    }

    /**
     * Records a change that happened. For packages that write without the models of this server.
     *
     * @param string          $type    record type: api, key, role, limit, user, admin, cors, lookup, template, script,
     *                                 task, mcp, masking, setting, contact, decision, meaning, or a new one of up to 16 letters and underscores
     * @param int|string|null $id
     * @param string|null     $name    what people call the record
     * @param string          $action  created, changed or deleted
     * @param array           $changes [['field' => 'mode', 'old' => 'off', 'new' => 'on'], ...]; add 'secret' => true
     *                                 for a value that must not be written, 'id' for one of several rows of a field
     */
    public static function record(string $type, $id, ?string $name, string $action = self::CHANGED, array $changes = []): void
    {
        static::quietly(function () use ($type, $id, $name, $action, $changes) {
            if (!preg_match('/^[a-z_]{1,16}$/', $type) || !in_array($action, static::ACTIONS, true)) {
                throw new \InvalidArgumentException("Unknown change '$type' '$action'.");
            }
            $lines = [];
            foreach ($changes as $change) {
                $field = (string)($change['field'] ?? '');
                [$old, $new] = [$change['old'] ?? null, $change['new'] ?? null];
                if ($type === 'contact' && in_array($field, static::CONTACT, true)) {
                    $change['secret'] = true;
                }
                $line = isset($change['id']) && empty($change['secret'])
                    ? ChangeLogFields::row($field, $change['id'], $old, $new)
                    : ChangeLogFields::line($field, $old, $new, !empty($change['secret']));
                if ($line !== null) {
                    $lines[] = $line + (isset($change['id']) ? ['id' => $change['id']] : []);
                }
            }
            if ($type === 'masking') {
                ChangeLogWatches::maskingIsRecorded();
            }
            static::add($type, $id, $name, $action, $lines);
        });
    }

    /**
     * A service is about to get a new configuration, which is stored while the service is still being filled.
     */
    public static function savingService(Service $service): void
    {
        if ($service->exists) {
            static::quietly(fn() => ChangeLogWatches::service((int)$service->getKey()));
        }
    }

    /**
     * Gathers a change of one record.
     *
     * @param array $lines from ChangeLogFields
     * @param array $more  parent => [type, id], admin => whether a user is an administrator
     */
    public static function add(string $type, $id, ?string $name, string $action, array $lines, array $more = []): void
    {
        if (($action === static::CHANGED && !$lines) || ($type !== 'user' && !static::isInstalled())) {
            return;
        }
        $event = [
            'type'   => $type,
            'id'     => $id,
            'name'   => $name,
            'action' => $action,
            'lines'  => $lines,
            'order'  => ++static::$order,
            'who'    => static::who(),
        ] + $more;
        static::whenCommitted(static function () use ($event): void {
            static::$events[] = $event;
            static::storeAtExit();
        });
    }

    /**
     * Remembers a state and compares it at the end of the request.
     *
     * @param string     $key    one watch per key; the first one has the state before every write
     * @param callable   $read   returns the state now
     * @param callable   $report gets the state before and after, when they differ
     * @param array|null $before the state before, when it is known; it replaces what an earlier watch remembered
     */
    public static function watch(string $key, callable $read, callable $report, ?array $before = null): void
    {
        if (($before !== null || !isset(static::$watches[$key])) && static::isInstalled()) {
            $before ??= $read();
            static::$watches[$key] = ['before' => $before, 'read' => $read, 'report' => $report, 'who' => static::who()];
            static::storeAtExit();
        }
    }

    public static function isWatched(string $key): bool
    {
        return isset(static::$watches[$key]);
    }

    /**
     * A call to the system service starts. Pass the result to finished().
     *
     * @param mixed $note the parameter change_note; it goes with everything the call changes
     */
    public static function started(string $method, ?string $resource, $note = null): bool
    {
        $resource = trim((string)$resource, '/');
        if (in_array(strtoupper($method), ['GET', 'HEAD', 'OPTIONS'], true) || str_ends_with($resource, 'session')) {
            return false;
        }
        if (static::$writing === 0) {
            static::$note = null; // of an earlier call in the same request
        }
        static::$writing++;
        static::$wrote = true;
        static::quietly(function () use ($resource, $note) {
            if (is_string($note)) {
                static::$note ??= ChangeLogFields::sentence($note, static::NOTE_LENGTH);
            }
            ChangeLogWatches::resource($resource);
        });

        return true;
    }

    public static function finished(bool $writes): void
    {
        if ($writes) {
            static::$writing = max(0, static::$writing - 1);
            // an HTTP request stores its changes when it is done; the command line has no such moment
            if (static::$writing === 0 && app()->runningInConsole()) {
                static::flush();
            }
        }
    }

    /**
     * Removes many records at once with $remove, which raises no model events.
     *
     * @param Builder  $query  the records that $remove removes
     * @param callable $remove
     *
     * @return mixed what $remove returns
     */
    public static function removing(Builder $query, callable $remove)
    {
        $models = [];
        $kind = static::kind($query->getModel());
        if ($kind !== false) {
            static::quietly(function () use ($query, &$models) {
                $models = (clone $query)->limit(static::MAX_LINES)->get()->all();
            });
        }
        $result = $remove();
        foreach ($models as $model) {
            static::quietly(fn() => static::noticed('deleted', $kind, $model));
        }

        return $result;
    }

    /** Stores what was gathered. */
    public static function flush(): void
    {
        if (static::$storing) {
            return;
        }
        // what comes next may be done by someone else: a worker runs the jobs of many people
        static::$who = null;
        static::$wrote = static::$writing > 0;
        if (static::$writing === 0) {
            static::$note = null;
        }
        if (!static::$events && !static::$watches) {
            ChangeLogWatches::stored();

            return;
        }
        static::$storing = true;
        try {
            if (DB::connection()->transactionLevel() > 0) {
                return; // not decided yet
            }
            $watches = static::$watches;
            static::$watches = [];
            foreach ($watches as $watch) {
                static::quietly(function () use ($watch) {
                    static::$who = $watch['who'];
                    $after = $watch['read']();
                    if (ChangeLogFields::digest($watch['before']) !== ChangeLogFields::digest($after)) {
                        $watch['report']($watch['before'], $after);
                    }
                });
            }
            $events = static::$events;
            static::$events = [];
            static::$who = null;
            ChangeLogWatches::stored();
            static::store(static::rows($events));
        } catch (\Throwable $e) {
            static::failed($e);
        } finally {
            static::$storing = false;
        }
    }

    protected static function store(array $rows): void
    {
        $there = null;
        foreach (array_chunk($rows, static::INSERT_ROWS) as $some) {
            try {
                DB::table(static::TABLE)->insert($there === null ? $some : static::only($some, $there));
            } catch (QueryException $e) {
                // an upgrade that has not run its migrations yet
                $there = array_diff(static::LATER, array_intersect(static::LATER, Schema::getColumnListing(static::TABLE)));
                $noted = array_filter(array_column($some, 'note'));
                if (!$there && !$noted) {
                    throw $e;
                }
                foreach ($some as $i => $row) {
                    // a database may not take every character, such as emoji
                    $note = preg_replace('/[\x{10000}-\x{10FFFF}]/u', '?', (string)$row['note']);
                    $some[$i]['note'] = $note === '' ? null : $note;
                }
                DB::table(static::TABLE)->insert(static::only($some, $there));
            }
        }
    }

    /** @param string[] $missing columns the table does not have */
    protected static function only(array $rows, array $missing): array
    {
        return array_map(static fn(array $row) => array_diff_key($row, array_flip($missing)), $rows);
    }

    /**
     * What a model class stands for.
     *
     * @return array|string|false a record type and its name field, the kind of row, or false for everything else
     */
    protected static function kind(Model $model)
    {
        foreach (static::RECORDS + static::PARTS as $class => $kind) {
            if ($model instanceof $class) {
                return $kind;
            }
        }

        return false;
    }

    /** @param array|string $kind see kind() */
    protected static function noticed(string $event, $kind, Model $model): void
    {
        if ($kind === 'config' || $kind === 'doc') {
            $id = in_array($event, ['saving', 'deleting'], true) ? (int)($model->getAttributes()['service_id'] ?? 0) : 0;
            if ($id > 0) {
                $kind === 'doc' ? ChangeLogWatches::document($id) : ChangeLogWatches::service($id);
            }
        } elseif ($event === 'deleting') {
            if (is_array($kind)) {
                ChangeLogWatches::dependants($kind[0], (int)$model->getKey());
            }
        } elseif ($event === 'saving') {
            return; // told by the events after it
        } elseif (is_array($kind)) {
            static::noticedRecord($kind[0], $kind[1], $event, $model);
        } else {
            static::noticedRow($kind, $event, $model);
        }
    }

    protected static function noticedRecord(string $type, string $nameField, string $event, Model $model): void
    {
        $now = $model->getAttributes();
        $before = $model->getRawOriginal();
        [$action, $old, $new, $fields] = [
            'created' => [static::CREATED, null, $now, null],
            'updated' => [static::CHANGED, $before, $now, array_keys($model->getChanges())],
            'deleted' => [static::DELETED, $before ?: $now, null, null],
        ][$event];

        $ignore = static::IGNORED[$type] ?? [];
        $hide = $more = [];
        if ($type === 'user') {
            $hide = array_merge(static::PERSONAL, $event === 'deleted' ? static::PERSONAL_WHEN_DELETED : []);
            $more['admin'] = !empty($now['is_sys_admin']) || !empty($before['is_sys_admin']);
            if (static::isSigningIn()) {
                $ignore[] = 'password'; // stored again with the current hash settings
            }
        } elseif ($type === 'lookup') {
            foreach (['role_id' => 'role', 'app_id' => 'key', 'user_id' => 'user'] as $field => $parent) {
                if (!empty($now[$field])) {
                    $more['parent'] = [$parent, $now[$field]];
                }
            }
        }
        $lines = ChangeLogFields::model($model, $old, $new, $fields, $ignore, $hide);
        if ($type === 'limit') {
            $lines = array_map([static::class, 'withPeriod'], $lines);
        } elseif ($type === 'api') {
            if ($event === 'created') {
                ChangeLogWatches::service((int)$model->getKey(), true);
            } elseif ($event === 'updated' && in_array('config', $fields, true)) {
                ChangeLogWatches::localConfig($model, $before['config'] ?? null, $now['config'] ?? null);
            }
            $type = static::serviceType($now['type'] ?? null);
        } elseif ($type === 'meaning') {
            $more['parent'] = ['api', $now['service_id'] ?? $before['service_id'] ?? null];
            $lines = array_merge($lines, ChangeLogFields::definition($old['definition'] ?? null, $new['definition'] ?? null));
        }
        $name = (string)($now[$nameField] ?? '');
        if ($type === 'cors') {
            $name = (string)ChangeLogFields::sentence($name, 255); // an address, written like the field itself
        }
        static::add($type, $model->getKey(), $name === '' ? null : $name, $action, $lines, $more);
    }

    /** An access row of a role, or the role a user has with one key. */
    protected static function noticedRow(string $kind, string $event, Model $model): void
    {
        if ($kind === 'app_role' && !static::$wrote && !app()->runningInConsole()) {
            return; // assigned anew by every single sign-on
        }
        [$parent, $type, $row] = $kind === 'access' ? ['role_id', 'role', 'accessRow'] : ['user_id', 'user', 'appRoleRow'];
        $old = $event === 'created' ? null : $model->getRawOriginal();
        $new = $event === 'deleted' ? null : $model->getAttributes();
        // a row can move to another parent
        foreach (array_unique(array_filter([$old[$parent] ?? null, $new[$parent] ?? null])) as $id) {
            $line = ChangeLogFields::row(
                $kind,
                (int)$model->getKey(),
                $old && $old[$parent] == $id ? static::$row($old) : null,
                $new && $new[$parent] == $id ? static::$row($new) : null
            );
            if ($line !== null) {
                static::add($type, (int)$id, null, static::CHANGED, [$line]);
            }
        }
    }

    /** @param array|object $row stored values of role_service_access */
    public static function accessRow($row): array
    {
        $row = (array)$row;
        $filters = $row['filters'] ?? null;

        return [
            'service_id'     => isset($row['service_id']) ? (int)$row['service_id'] : null,
            'component'      => $row['component'] ?? null,
            'verb_mask'      => (int)($row['verb_mask'] ?? 0),
            'requestor_mask' => (int)($row['requestor_mask'] ?? 0),
            'filters'        => is_string($filters) ? (array)json_decode($filters, true) : (array)$filters,
            'filter_op'      => $row['filter_op'] ?? 'and', // the default of the column
        ];
    }

    /** @param array|object $row stored values of user_to_app_to_role */
    public static function appRoleRow($row): array
    {
        $row = (array)$row;

        return ['app_id' => (int)($row['app_id'] ?? 0), 'role_id' => (int)($row['role_id'] ?? 0)];
    }

    public static function serviceType(?string $type): string
    {
        return in_array($type, static::MCP_TYPES, true) ? 'mcp' : 'api';
    }

    /** The period of a limit by its name, as in the API. */
    public static function withPeriod(array $line): array
    {
        if ($line['field'] === 'period') {
            $periods = \DreamFactory\Core\Limit\Models\Limit::$limitPeriods;
            foreach (['old', 'new'] as $side) {
                $line[$side] = is_numeric($line[$side]) ? ($periods[(int)$line[$side]] ?? $line[$side]) : $line[$side];
            }
        }

        return $line;
    }

    /**
     * The rows to store: everything that happened to one record in this request in one row.
     */
    protected static function rows(array $events): array
    {
        usort($events, fn($a, $b) => $a['order'] <=> $b['order']);
        $records = [];
        foreach ($events as $event) {
            $key = $event['type'] . ':' . $event['id'];
            $record = $records[$key] ?? ['lines' => [], 'first' => null, 'last' => null, 'name' => null] + $event;
            $record['name'] = $event['name'] ?? $record['name'];
            $record['admin'] = ($record['admin'] ?? false) || ($event['admin'] ?? false);
            $record['parent'] = $event['parent'] ?? $record['parent'] ?? null;
            foreach (['note', 'action', 'undoes'] as $of) {
                $record['who'][$of] ??= $event['who'][$of] ?? null;
            }
            if ($event['action'] !== static::CHANGED) {
                $record['first'] ??= $event['action'];
                $record['last'] = $event['action'];
            }
            foreach ($event['lines'] as $line) {
                $at = $line['field'] . '#' . ($line['id'] ?? '');
                $record['lines'][$at] = isset($record['lines'][$at])
                    ? static::folded($record['lines'][$at], $line)
                    : $line;
            }
            $records[$key] = $record;
        }

        $rows = [];
        foreach ($records as $record) {
            $action = $record['last'] ?? static::CHANGED;
            $lines = static::withoutReplaced(
                array_filter($record['lines'], fn($l) => $l[ChangeLogFields::WAS] !== $l[ChangeLogFields::IS])
            );
            if ($record['first'] === static::CREATED && $action === static::DELETED) {
                continue; // it never was there
            }
            if ($record['first'] === static::DELETED && $action === static::CREATED) {
                $action = static::CHANGED; // replaced
            }
            if ($action === static::CHANGED && !$lines) {
                continue;
            }
            $rows[] = ['action' => $action, 'lines' => array_values($lines)] + $record;
        }

        return static::described($rows);
    }

    /** Leaves out rows that were removed and added again with the same content, as an import does. */
    protected static function withoutReplaced(array $lines): array
    {
        $removed = [];
        foreach ($lines as $at => $line) {
            if (isset($line['id']) && $line[ChangeLogFields::IS] === '') {
                $removed[$line['field'] . $line[ChangeLogFields::WAS]][] = $at;
            }
        }
        foreach ($removed ? $lines : [] as $at => $line) {
            if (isset($line['id']) && $line[ChangeLogFields::WAS] === '') {
                $same = $line['field'] . $line[ChangeLogFields::IS];
                if (!empty($removed[$same])) {
                    unset($lines[$at], $lines[array_shift($removed[$same])]);
                }
            }
        }

        return $lines;
    }

    /** Two lines for the same field: the first old value and the last new one. */
    protected static function folded(array $first, array $last): array
    {
        $line = $last;
        $line[ChangeLogFields::WAS] = $first[ChangeLogFields::WAS];
        if (!empty($first['secret']) || !empty($last['secret'])) {
            unset($line['old'], $line['new']);
            $line['secret'] = true;
            if ($entries = array_merge($first['entries'] ?? [], $last['entries'] ?? [])) {
                $line['entries'] = array_values(array_unique($entries));
            }
        } else {
            $line['old'] = $first['old'];
        }

        return $line;
    }

    /** Adds the names of the records that are only known by number, and builds the rows of the table. */
    protected static function described(array $records): array
    {
        if (!$records) {
            return [];
        }
        $tables = ['api' => 'service', 'mcp' => 'service', 'key' => 'app', 'role' => 'role', 'user' => 'user'];
        $known = $wanted = [];
        foreach ($records as $record) {
            $table = $tables[$record['type']] ?? null;
            if ($table && $record['name'] !== null) {
                $known[$table][$record['id']] = ['name' => $record['name'], 'admin' => $record['admin'] ?: null];
            } elseif ($table) {
                $wanted[$table][$record['id']] = true;
            }
            foreach ($record['lines'] as $line) {
                foreach (static::references($line) as [$table, $id]) {
                    $wanted[$table][$id] = true;
                }
            }
        }
        foreach ($wanted as $table => $ids) {
            $ids = array_keys(array_diff_key($ids, $known[$table] ?? []));
            foreach (array_chunk($ids, 500) as $some) {
                $fields = array_merge(['id'], static::NAMES[$table], $table === 'user' ? ['is_sys_admin'] : []);
                foreach (DB::table($table)->whereIn('id', $some)->get($fields) as $row) {
                    $names = array_filter(array_map(fn($f) => (string)$row->$f, static::NAMES[$table]), 'strlen');
                    $known[$table][$row->id] = ['name' => reset($names) ?: null, 'admin' => !empty($row->is_sys_admin)];
                }
            }
        }

        $at = gmdate('Y-m-d H:i:s');
        $batch = static::batch();
        $rows = [];
        foreach ($records as $record) {
            [$type, $id] = [$record['type'], $record['id']];
            $found = isset($tables[$type]) ? ($known[$tables[$type]][$id] ?? null) : null;
            if ($type === 'user' && ($record['admin'] || !empty($found['admin']))) {
                $type = 'admin';
            }
            $lines = [];
            foreach (array_slice($record['lines'], 0, static::MAX_LINES) as $line) {
                $lines[] = static::withNames($line, $known);
            }
            $rows[] = [
                'batch'       => $batch,
                'at'          => $at,
                'actor_id'    => $record['who']['id'],
                'actor'       => static::text($record['who']['name']),
                'via'         => static::text($record['who']['via']),
                'record_type' => $type,
                'record_id'   => static::text($id, 191),
                'record_name' => static::text($record['name'] ?? $found['name'] ?? null),
                'parent_type' => $record['parent'][0] ?? null,
                'parent_id'   => static::text($record['parent'][1] ?? null, 191),
                'action'      => $record['action'],
                'note'        => $record['who']['note'] ?? null,
                'action_id'   => $record['who']['action'] ?? null,
                'origin'      => $record['who']['origin'] ?? null,
                'undoes'      => $record['who']['undoes'] ?? null,
                'changes'     => json_encode(
                    $lines,
                    JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE
                ),
            ];
        }

        return $rows;
    }

    /** @return array [table, id] of the records a line points to */
    protected static function references(array $line): array
    {
        $found = [];
        foreach (['old', 'new'] as $side) {
            $value = $line[$side] ?? null;
            if (is_array($value) && isset($line['id'])) {
                foreach ($value as $field => $id) {
                    if (is_int($id) && $id > 0 && ($table = static::referenced((string)$field))) {
                        $found[] = [$table, $id];
                    }
                }
            } elseif (is_numeric($value) && $value > 0 && ($table = static::referenced($line['field']))) {
                $found[] = [$table, (int)$value];
            }
        }

        return $found;
    }

    protected static function withNames(array $line, array $known): array
    {
        foreach (['old', 'new'] as $side) {
            $value = $line[$side] ?? null;
            if (is_array($value) && isset($line['id'])) {
                $row = [];
                foreach ($value as $field => $item) {
                    $row[$field] = $item;
                    if (substr((string)$field, -3) === '_id' && ($table = static::referenced((string)$field))) {
                        $row[substr($field, 0, -3)] = $known[$table][$item]['name'] ?? null; // service_id 10, service "claims"
                    }
                }
                $line[$side] = $row;
            } elseif (is_numeric($value) && ($table = static::referenced($line['field'])) && isset($known[$table][$value])) {
                $line[$side . '_name'] = $known[$table][$value]['name'];
            }
        }

        return ChangeLogFields::stored($line);
    }

    /** The table a field such as `default_app_id` points to. */
    protected static function referenced(string $field): ?string
    {
        if (preg_match('/(?:^|[._])(service|role|app|user|admin)_id$|(?:^|\.)default_(role)$/', $field, $m)) {
            $table = end($m);

            return $table === 'admin' ? 'user' : $table;
        }

        return null;
    }

    /**
     * Who is making the change: a person, a key, the command line.
     *
     * @return array{id: int|null, name: string|null, via: string|null, origin: string, note: string|null, action: string|null,
     *               undoes: string|null}
     */
    protected static function who(): array
    {
        if (static::$who === null) {
            $id = Session::getCurrentUserId();
            $name = $id ? (session('user.name') ?: session('user.email')) : null;
            $via = null;
            $origin = app()->runningInConsole() ? static::COMMAND_LINE : static::API;
            if ($app = Session::get('app.id')) {
                $via = static::keyName((int)$app);
                $origin = $via === 'admin' ? static::INTERFACE : static::API;
                if ($id && $via === 'admin') {
                    $via = null; // the key of this server's own interface
                }
            }
            if ($client = AiClient::current()) {
                $via = $client['name'];
                $origin = static::AI_CLIENT;
            }
            static::$who = [
                'id'   => $id ? (int)$id : null,
                'name' => $name,
                'via'  => $via ?? (app()->runningInConsole() && $origin !== static::AI_CLIENT ? static::CONSOLE : null),
                'origin' => $origin,
            ];
        }

        return static::$who + ['note' => static::$note, 'action' => static::actionId(), 'undoes' => static::$undoes];
    }

    /** What the caller says its requests belong to; null when it says nothing, or no usable id. */
    public static function actionId(): ?string
    {
        $id = app()->bound('request') ? request()?->query(static::ACTION) : null;

        return is_string($id) && preg_match('/^[A-Za-z0-9._-]{8,64}$/D', $id) === 1 ? $id : null;
    }

    /**
     * Runs $do; the entries of what it changes say which entry they take back.
     *
     * @param bool $whole all of the action the entry is a part of
     */
    public static function undoing(int $entry, bool $whole, callable $do)
    {
        static::$undoes = $entry . ($whole ? '+' : '');
        try {
            return $do();
        } finally {
            static::$undoes = null;
        }
    }

    /**
     * Gathers what $do reports as the changes of someone else than the one who runs this request.
     *
     * With `action`, a change_id of its own, what is changed in several steps is one action also where the caller cannot
     * send one.
     *
     * @param array $who some of id, name, via, origin and action
     */
    public static function by(array $who, callable $do): void
    {
        $before = static::who();
        if (in_array($who['via'] ?? null, [static::SCAN, static::LINK, static::ANSWER], true)) {
            $who += ['origin' => $who['via']];
        }
        static::$who = $who + $before;
        try {
            $do();
        } finally {
            static::$who = $before;
        }
    }

    protected static function keyName(int $id): ?string
    {
        try {
            return App::getCachedInfo($id, 'name');
        } catch (\Throwable $e) {
            return DB::table('app')->where('id', $id)->value('name'); // the change switched the key itself off
        }
    }

    /** Why the call that is running makes its changes, when it says so itself and not with change_note. */
    public static function because(?string $note): void
    {
        $note = ChangeLogFields::sentence((string)$note, static::NOTE_LENGTH);
        if ($note !== '' && $note !== null) {
            static::$note = $note;
            if (static::$who !== null && array_key_exists('note', static::$who)) {
                static::$who['note'] = $note;
            }
        }
    }

    public static function note(): ?string
    {
        return static::$note;
    }

    /** What this command changes is found by its trace id, as in a request. Not for a worker, which runs many jobs under one. */
    public static function isOneCommand(): void
    {
        if (class_exists(TraceId::class)) {
            static::$batch = TraceId::get();
        }
    }

    /** One id for everything this request, command or job changed. */
    protected static function batch(): string
    {
        if (static::$batch === null) {
            // a worker runs many jobs under one trace id
            static::$batch = !app()->runningInConsole() && class_exists(TraceId::class)
                ? TraceId::get()
                : (string)Str::uuid();
        }

        return static::$batch;
    }

    /** Before there is an administrator nobody can change anything: that is the installation putting its records in. */
    protected static function isInstalled(): bool
    {
        return static::$installed = static::$installed || static::who()['id'] !== null ||
            DB::table('user')->where('is_sys_admin', true)->exists();
    }

    protected static function isSigningIn(): bool
    {
        return !app()->runningInConsole() && request()->isMethod('POST') &&
            str_ends_with(trim(request()->path(), '/'), '/session');
    }

    /** Runs $do now, or once the open transaction of the system database is committed; never when it is undone. */
    protected static function whenCommitted(\Closure $do): void
    {
        $connection = DB::connection()->getName();
        $open = app()->bound('db.transactions')
            ? app('db.transactions')->callbackApplicableTransactions()->last(fn($t) => $t->connection === $connection)
            : null;
        $open ? $open->addCallback($do) : $do();
    }

    /** A script that ends without finishing the request still stores what it changed. */
    protected static function storeAtExit(): void
    {
        if (!static::$atExit) {
            static::$atExit = true;
            register_shutdown_function(static function (): void {
                static::quietly(fn() => static::flush());
            });
        }
    }

    protected static function quietly(callable $do): void
    {
        try {
            if (static::enabled()) {
                $do();
            }
        } catch (\Throwable $e) {
            static::failed($e);
        }
    }

    protected static function failed(\Throwable $e): void
    {
        try {
            // nothing to say while an upgrade has not run its migrations yet
            if (!$e instanceof QueryException || Schema::hasTable(static::TABLE)) {
                Log::warning('Change log: ' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
            }
        } catch (\Throwable $ignored) {
            // recording never disturbs the request
        }
    }

    protected static function text($value, int $length = 255): ?string
    {
        return $value === null || $value === '' ? null : ChangeLogFields::cut((string)$value, $length);
    }
}
