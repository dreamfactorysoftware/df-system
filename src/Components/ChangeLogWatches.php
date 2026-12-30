<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Utility\Session;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\InputInterface;

/**
 * What the change log compares before and after a request, because it is written without model events:
 *
 *  - service configurations: many models, several of which replace all their rows on every save
 *  - the API description of a service
 *  - rows that the database removes or empties together with a service, role, key or user
 *  - data masking and the compliance settings, which their packages write with the query builder
 */
class ChangeLogWatches
{
    /** Rows that go away or lose their reference with the record they belong to: [table, column, kind of row]. */
    const DEPENDANTS = [
        'api'  => [
            ['role_service_access', 'service_id', 'access'],
            ['scheduler_tasks', 'service_id', 'task'],
            ['app', 'storage_service_id', 'key'],
            ['event_script', 'storage_service_id', 'script'],
            ['semantic_entry', 'service_id', 'meaning'],
        ],
        'role' => [
            ['role_service_access', 'role_id', 'access'],
            ['app', 'role_id', 'key'],
            ['user_to_app_to_role', 'role_id', 'app_role'],
            ['lookup', 'role_id', 'lookup'],
        ],
        'key'  => [
            ['user_to_app_to_role', 'app_id', 'app_role'],
            ['lookup', 'app_id', 'lookup'],
            ['scheduler_tasks', 'app_id', 'task'],
        ],
        'user' => [
            ['user_to_app_to_role', 'user_id', 'app_role'],
            ['lookup', 'user_id', 'lookup'],
            ['scheduler_tasks', 'user_id', 'task'],
        ],
    ];

    /** Columns read for each kind of row. */
    const COLUMNS = [
        'access'   => ['id', 'role_id', 'service_id', 'component', 'verb_mask', 'requestor_mask', 'filters', 'filter_op'],
        'app_role' => ['id', 'user_id', 'app_id', 'role_id'],
        'key'      => ['id', 'name'],
        'task'     => ['id', 'name'],
        'script'   => ['name'],
        'lookup'   => ['id', 'name'],
        'meaning'  => ['id', 'name'],
    ];

    /** Most rows of one table followed when a record is removed. */
    const MAX_ROWS = 1000;

    /** Tables that come with other packages. */
    const OPTIONAL = ['scheduler_tasks', 'event_script', 'semantic_entry', 'dm_setting', 'dm_baseline', 'dm_scan', 'compliance_settings'];

    /** Settings of data masking with the value they have before anyone sets them. */
    const MASKING = [
        'mode' => 'off', 'ai' => 'masked', 'admins_mode' => 'none', 'admins_masked' => false, 'ai_admins_masked' => false,
    ];

    /** How data masking calls a scan that no person started. */
    const NOBODY = ['', 'System', 'Command line', 'Anonymous'];

    /**
     * Tells who gets something else after a change of data masking (capture(), changes()). Without it, in older versions
     * of the package, the settings themselves are recorded.
     *
     * @var string
     */
    public static string $maskingEffects = 'DreamFactory\Core\Masking\Callers\Effects';

    const MASKING_RESOURCES = ['data_masking', 'security_baseline'];

    /**
     * Other writes that may change data masking. What an answer changes is not here: it is made by nobody who is signed
     * in, so whoever puts it into effect calls masking() inside ChangeLog::by(), before the first write. Nor is a draft:
     * DraftApply looks itself, so that data masking is part of the one action of the draft.
     */
    const MAY_MASK = '~^(data_decision/(yes(/\d+)?|question/\d+/(apply|record)))$~D';

    /** They say what a change would do and store nothing. */
    const PREVIEWS = ['data_masking/callers/preview', 'data_masking/rehearsal'];

    const COMPLIANCE = 'DreamFactory\Core\Compliance\Models\ComplianceSetting';

    /** @var bool set while services are loaded in order to change their configuration */
    public static bool $services = false;

    /** @var bool the package itself told what changed in data masking */
    protected static bool $maskingRecorded = false;

    /** @var array<string, bool> */
    protected static array $tables = [];

    public static function reset(): void
    {
        static::$services = static::$maskingRecorded = false;
    }

    /** What was gathered is stored. */
    public static function stored(): void
    {
        static::$maskingRecorded = false;
    }

    /**
     * Runs $save with the configuration of every service it loads remembered.
     *
     * @param mixed $payload what the request sends; without a configuration there is nothing to remember
     *
     * @return mixed what $save returns
     */
    public static function whileSavingServices($payload, callable $save)
    {
        $payload = (array)$payload;
        $records = array_filter((array)($payload[config('df.resources_wrapper', 'resource')] ?? $payload), 'is_array');
        $fields = ['config' => 1, 'service_doc_by_service_id' => 1];
        foreach (array_merge([$payload], $records) as $record) {
            static::$services = static::$services || array_intersect_key($record, $fields);
        }
        try {
            return $save();
        } finally {
            static::$services = false;
        }
    }

    /** A write to a system resource starts. */
    public static function resource(string $path): void
    {
        if (in_array($path, static::PREVIEWS, true)) {
            return;
        }
        $name = strtok($path, '/') ?: '';
        if ($path === 'data_masking/scan') {
            static::maskingScan(null);
        } elseif (in_array($name, static::MASKING_RESOURCES, true) || preg_match(static::MAY_MASK, $path)) {
            static::masking();
        } elseif ($name === 'compliance_setting') {
            static::complianceSettings();
        }
    }

    /** The configuration of a service. */
    public static function service(int $id, bool $isNew = false): void
    {
        ChangeLog::watch(
            "service:$id",
            fn() => static::serviceState($id),
            function (?array $old, ?array $new) use ($id) {
                $of = $new ?: $old;
                ChangeLog::add(
                    ChangeLog::serviceType($of['type']),
                    $id,
                    $of['name'],
                    ChangeLog::CHANGED,
                    ChangeLogFields::config($old['config'] ?? null, $new['config'] ?? null, static::handler($of['type']))
                );
            },
            $isNew ? [] : null
        );
        if (static::$services) {
            static::document($id);
        }
    }

    /** Settings kept in the service record itself, when nobody remembered the configuration before the change. */
    public static function localConfig(Service $service, ?string $old, ?string $new): void
    {
        $id = (int)$service->getKey();
        if (!ChangeLog::isWatched("service:$id")) {
            $lines = ChangeLogFields::config(
                (array)json_decode((string)$old, true),
                (array)json_decode((string)$new, true),
                static::handler($service->type)
            );
            ChangeLog::add(ChangeLog::serviceType($service->type), $id, $service->name, ChangeLog::CHANGED, $lines);
        }
    }

    /** The API description of a service: only how many lines it has. */
    public static function document(int $id): void
    {
        ChangeLog::watch(
            "document:$id",
            fn() => DB::table('service_doc')->where('service_id', $id)->value('content'),
            function (?string $old, ?string $new) use ($id) {
                $service = DB::table('service')->where('id', $id)->first(['name', 'type']);
                if ($service && $line = ChangeLogFields::line('doc.content', $old, $new)) {
                    $type = ChangeLog::serviceType($service->type);
                    ChangeLog::add($type, $id, $service->name, ChangeLog::CHANGED, [['field' => 'doc'] + $line]);
                }
            }
        );
    }

    /** Rows that depend on a record that is about to be removed. */
    public static function dependants(string $type, int $id): void
    {
        foreach (static::DEPENDANTS[$type] ?? [] as [$table, $column, $kind]) {
            if (static::hasTable($table)) {
                static::dependantRows("$type:$id:$table", $table, $column, $kind, $id);
            }
        }
    }

    protected static function dependantRows(string $watch, string $table, string $column, string $kind, int $id): void
    {
        $key = $kind === 'script' ? 'name' : 'id';
        $columns = array_values(array_unique(array_merge(static::COLUMNS[$kind], [$column])));
        $rows = DB::table($table)->where($column, $id)->limit(static::MAX_ROWS)->get($columns)->keyBy($key)
            ->map(fn($row) => (array)$row)->all();
        if (!$rows) {
            return;
        }
        $read = function () use ($table, $key, $columns, $rows): array {
            $now = [];
            foreach (array_chunk(array_keys($rows), 500) as $some) {
                foreach (DB::table($table)->whereIn($key, $some)->get($columns) as $row) {
                    $now[$row->$key] = (array)$row;
                }
            }

            return $now;
        };
        ChangeLog::watch($watch, $read, function (array $old, array $new) use ($kind, $column) {
            foreach ($old as $key => $row) {
                static::lost($kind, $column, $key, $row, $new[$key] ?? null);
            }
        }, $rows);
    }

    /** Data masking, unless its package records the changes itself. */
    public static function masking(): void
    {
        if (!static::hasTable('dm_setting')) {
            return;
        }
        ChangeLog::watch('masking', fn() => static::maskingState(), function (array $old, array $new) {
            if (static::$maskingRecorded) {
                return;
            }
            $lines = static::maskingEffects($old['effects']);
            $rows = ['format', 'column_format', 'rule', 'baseline'];
            if ($lines === null) {
                $rows = array_merge(['admin', 'role', 'role_masked', 'role_ai_masked', 'role_always'], $rows);
                foreach (static::MASKING as $name => $default) {
                    $field = $name === 'admins_mode' ? 'admins' : $name;
                    $lines[] = ChangeLogFields::line($field, $old['settings'][$name], $new['settings'][$name]);
                }
            }
            foreach ($rows as $field) {
                foreach ($old[$field] + $new[$field] as $id => $row) {
                    $lines[] = ChangeLogFields::row($field, $id, $old[$field][$id] ?? null, $new[$field][$id] ?? null);
                }
            }
            ChangeLog::add('masking', 'settings', 'Data masking', ChangeLog::CHANGED, array_values(array_filter($lines)));
            static::maskingDecisions($old['activity'], $new['activity']);
        });
    }

    /** @return object|null the settings as data masking hands them out, for maskingEffects() */
    protected static function maskingBefore(): ?object
    {
        return class_exists(static::$maskingEffects) ? static::$maskingEffects::capture() : null;
    }

    /**
     * Who gets something else than before: new keys, a caller, or a caller for one column. A setting that changes
     * nothing for anybody has no line.
     *
     * @return array|null null when data masking cannot tell
     */
    protected static function maskingEffects(?object $before): ?array
    {
        if (!$before) {
            return null;
        }
        $lines = [];
        foreach (static::$maskingEffects::changes($before) as $change) {
            ['kind' => $kind, 'caller' => $caller, 'column' => $column, 'from' => $from, 'to' => $to] = $change;
            if ($kind === 'new_keys') {
                $lines[] = $column === null
                    ? ChangeLogFields::row($kind, null, $from, $to)
                    : ChangeLogFields::row($kind, $column, ['column' => $column, 'values' => $from], ['column' => $column, 'values' => $to]);
                continue;
            }
            $row = ['caller' => $caller] + ($column === null ? [] : ['column' => $column]);
            $id = $change['id'] . ($column === null ? '' : " $column");
            $lines[] = ChangeLogFields::row($kind, $id, $row + ['values' => $from], $row + ['values' => $to]);
        }

        return $lines;
    }

    /** php artisan df:masking, typed by someone or started in the background for a scan. */
    public static function maskingCommand(InputInterface $input): void
    {
        ChangeLog::isOneCommand();
        $scan = (int)$input->getParameterOption('--scan-id', 0, true);
        if ($scan > 0) {
            static::maskingScan($scan);
        } else {
            static::masking();
        }
    }

    /**
     * A scan changes one setting: the first one puts masking into Preview, or on an instance that nothing calls yet has
     * new keys and AI signed in as an administrator masked. Whatever else is different at its end was done by someone
     * at the same time, and is recorded there.
     *
     * @param int|null $scan its number, or null for a scan that this request starts
     */
    protected static function maskingScan(?int $scan): void
    {
        if (!static::hasTable('dm_setting') || !static::hasTable('dm_scan')) {
            return;
        }
        ChangeLog::watch('masking', fn() => static::scanState(), function (array $old, array $new) use ($scan) {
            $effects = static::maskingEffects($old['effects']);
            if (static::$maskingRecorded || isset($old['first_scan_at']) || !isset($new['first_scan_at']) ||
                isset($old['mode']) || !in_array($new['mode']['value'] ?? null, $effects === null ? ['"preview"'] : ['"on"', '"preview"'], true) ||
                $new['mode']['updated_at'] < $new['first_scan_at']['updated_at'] // chosen while the scan was running
            ) {
                return;
            }
            $row = $scan === null
                ? DB::table('dm_scan')->orderByDesc('id')->first()
                : DB::table('dm_scan')->where('id', $scan)->first();
            if ($scan === null && (int)($row->pid ?? 0) !== getmypid()) {
                return; // it runs in the background and tells itself
            }
            $who = ['via' => ChangeLog::SCAN] + ($scan === null || !$row ? [] : static::scanStarter($row));
            $lines = $effects === null || $new['mode']['value'] === '"preview"' // changes nothing for anybody, but nobody chose it
                ? [ChangeLogFields::line('mode', static::MASKING['mode'], 'preview')]
                : array_values(array_filter($effects, fn($line) => in_array($line['id'] ?? $line['field'], ['new_keys', 'agent_as_admin:admins'], true)));
            ChangeLog::by($who, fn() => ChangeLog::add('masking', 'settings', 'Data masking', ChangeLog::CHANGED, $lines));
        });
    }

    /** @return array<string, array{value: string, updated_at: string}|object|null> */
    protected static function scanState(): array
    {
        return ['effects' => static::maskingBefore()] + DB::table('dm_setting')->whereIn('name', ['mode', 'first_scan_at'])->get(['name', 'value', 'updated_at'])
            ->keyBy('name')->map(fn($row) => ['value' => (string)$row->value, 'updated_at' => (string)$row->updated_at])
            ->all();
    }

    /**
     * Who started a scan that runs in the background.
     *
     * @return array{id?: int, name?: string}
     */
    protected static function scanStarter(object $scan): array
    {
        $name = (string)($scan->triggered_by ?? '');
        if (in_array($name, static::NOBODY, true)) {
            return [];
        }
        if (!empty($scan->triggered_by_id)) {
            return ['name' => $name, 'id' => (int)$scan->triggered_by_id];
        }
        // otherwise the activity log of data masking may know the person by number
        $ids = [];
        $started = DB::table('dm_activity')->where('kind', 'scan')->where('actor', $name)->whereNotNull('actor_id')
            ->orderByDesc('id')->limit(20)->get(['actor_id', 'meta']);
        foreach ($started as $row) {
            if ((int)(((array)json_decode((string)$row->meta, true))['scan_id'] ?? 0) === (int)$scan->id) {
                $ids = [(int)$row->actor_id];
                break;
            }
        }
        // or there is only one administrator of that name
        $ids = $ids ?: DB::table('user')->where('is_sys_admin', true)->where('name', $name)->limit(2)->pluck('id')->all();

        return ['name' => $name] + (count($ids) === 1 ? ['id' => (int)$ids[0]] : []);
    }

    public static function maskingIsRecorded(): void
    {
        static::$maskingRecorded = true;
    }

    /** Settings of the compliance package. */
    public static function complianceSettings(): void
    {
        if (!static::hasTable('compliance_settings')) {
            return;
        }
        $labels = defined(static::COMPLIANCE . '::ALLOWED') ? constant(static::COMPLIANCE . '::ALLOWED') : [];
        ChangeLog::watch(
            'compliance_settings',
            fn() => DB::table('compliance_settings')->pluck('value', 'name')->all(),
            function (array $old, array $new) use ($labels) {
                foreach (array_keys($old + $new) as $name) {
                    $default = $labels[$name]['default'] ?? null;
                    [$was, $is] = array_map(
                        fn($values) => array_key_exists($name, $values) ? $values[$name] === '1' : $default,
                        [$old, $new]
                    );
                    if ($line = ChangeLogFields::line('value', $was, $is)) {
                        ChangeLog::add('setting', $name, $labels[$name]['label'] ?? $name, ChangeLog::CHANGED, [$line]);
                    }
                }
            }
        );
    }

    /** @return array{type: string, name: string, config: array|null}|null */
    protected static function serviceState(int $id): ?array
    {
        $service = DB::table('service')->where('id', $id)->first(['name', 'type', 'config']);
        if (!$service) {
            return null;
        }
        $local = (array)json_decode((string)$service->config, true);
        $handler = static::handler($service->type);

        return [
            'type'   => $service->type,
            'name'   => $service->name,
            'config' => $handler ? static::readConfig($handler, $id, $local) : $local,
        ];
    }

    /** The configuration without masks. What the current app key does not open is compared as it is stored. */
    protected static function readConfig(object $handler, int $id, array $local): array
    {
        try {
            return (array)$handler::getConfig($id, $local, false);
        } catch (DecryptException $e) {
            // stored with another app key; read once more below
        }
        $current = Crypt::getFacadeRoot();
        $lenient = new class($current->getKey(), config('app.cipher')) extends Encrypter {
            public function decrypt($payload, $unserialize = true)
            {
                try {
                    return parent::decrypt($payload, $unserialize);
                } catch (DecryptException $e) {
                    return $payload;
                }
            }
        };
        Crypt::swap($lenient->previousKeys($current->getPreviousKeys()));
        try {
            return (array)$handler::getConfig($id, $local, false);
        } finally {
            Crypt::swap($current);
        }
    }

    /** The model that keeps the configuration of a service type. */
    protected static function handler(string $type): ?object
    {
        $info = app('df.service')->getServiceType($type);
        $class = $info ? $info->getConfigHandler() : null;

        return $class ? new $class : null;
    }

    /**
     * One row that depended on a removed record.
     *
     * @param string     $column the column that pointed to the removed record
     * @param string|int $key
     * @param array|null $now    null when the row is gone as well
     */
    protected static function lost(string $kind, string $column, $key, array $row, ?array $now): void
    {
        if ($kind === 'access' || $kind === 'app_role') {
            [$type, $parent, $value] = $kind === 'access'
                ? ['role', 'role_id', [ChangeLog::class, 'accessRow']]
                : ['user', 'user_id', [ChangeLog::class, 'appRoleRow']];
            $line = ChangeLogFields::row($kind, (int)$key, $value($row), $now ? $value($now) : null);
            if ($line) {
                ChangeLog::add($type, (int)$row[$parent], null, ChangeLog::CHANGED, [$line]);
            }
        } elseif ($now === null) {
            $owner = ['role_id' => 'role', 'app_id' => 'key', 'user_id' => 'user', 'service_id' => 'api'][$column];
            ChangeLog::add($kind, $key, $row['name'], ChangeLog::DELETED, [], ['parent' => [$owner, $row[$column]]]);
        } elseif ($line = ChangeLogFields::line($column, $row[$column], $now[$column])) {
            ChangeLog::add($kind, $key, $row['name'], ChangeLog::CHANGED, [$line]);
        }
    }

    /** Everything an administrator decides about data masking, without the columns. */
    protected static function maskingState(): array
    {
        $settings = [];
        foreach (DB::table('dm_setting')->whereIn('name', array_keys(static::MASKING))->pluck('value', 'name') as $name => $v) {
            $settings[$name] = json_decode((string)$v, true);
        }

        return [
            'effects'  => static::maskingBefore(),
            'settings' => $settings + static::MASKING,
            'admin'    => static::maskingRows('dm_admin_grant', 'admin_id', ['admin_id', 'expires_at']),
            'role'     => array_filter(
                static::maskingRows('dm_role_access', 'role_id', ['role_id', 'enabled', 'scope']),
                fn($row) => $row['enabled']
            ),
            // roles that are masked in every mode
            'role_masked'    => static::maskingRoles('enforce'),
            // roles whose AI sessions are, and roles whose setting counts in every mode
            'role_ai_masked' => static::maskingRoles('enforce_ai'),
            'role_always'    => static::maskingRoles('apply_always'),
            'format'   => array_column(static::maskingRows('dm_mask_format', 'class', ['class', 'format']), 'format', 'class'),
            'column_format'  => static::columnFormats(),
            'rule'     => static::maskingRows('dm_rule', 'id', ['id', 'match', 'pattern', 'class']),
            'baseline' => static::hasTable('dm_baseline')
                ? DB::table('dm_baseline')->pluck('baseline_id', 'baseline_id')->all()
                : [],
            'activity' => (int)DB::table('dm_activity')->max('id'),
        ];
    }

    /** @return array<int, array{role_id: int}> the roles this column of dm_role_access is set for */
    protected static function maskingRoles(string $column): array
    {
        if (!Schema::hasColumn('dm_role_access', $column)) {
            return [];
        }

        return DB::table('dm_role_access')->where($column, true)->pluck('role_id')
            ->mapWithKeys(fn($id) => [(int)$id => ['role_id' => (int)$id]])->all();
    }

    /** @return array<string, string> the format of single columns, by service.table.column */
    protected static function columnFormats(): array
    {
        if (!Schema::hasColumn('dm_column', 'mask_format')) {
            return [];
        }
        $rows = DB::table('dm_column')->leftJoin('service', 'service.id', '=', 'dm_column.service_id')
            ->whereNotNull('dm_column.mask_format')->limit(static::MAX_ROWS)
            ->get(['service.name', 'dm_column.table_name', 'dm_column.column_name', 'dm_column.mask_format']);

        return $rows->mapWithKeys(
            fn($row) => ["$row->name.$row->table_name.$row->column_name" => (string)$row->mask_format]
        )->all();
    }

    protected static function maskingRows(string $table, string $key, array $columns): array
    {
        $rows = [];
        foreach (DB::table($table)->get($columns) as $row) {
            $row = (array)$row;
            foreach (['admin_id', 'role_id'] as $id) {
                $row = isset($row[$id]) ? [$id => (int)$row[$id]] + $row : $row;
            }
            if (isset($row['enabled'])) {
                $row['enabled'] = (bool)$row['enabled'];
            }
            $id = $row[$key];
            unset($row['id']);
            $rows[$id] = $row;
        }

        return $rows;
    }

    /** Decisions about columns, from the activity log of data masking. */
    protected static function maskingDecisions(int $from, int $to): void
    {
        $user = Session::getCurrentUserId();
        $rows = DB::table('dm_activity')->where('id', '>', $from)->where('id', '<=', $to)->where('kind', 'decision')
            ->orderBy('id')->limit(static::MAX_ROWS)->get(['actor_id', 'target', 'meta']);
        foreach ($rows as $row) {
            if ((int)$row->actor_id !== (int)$user) {
                continue; // someone else, at the same moment
            }
            $meta = (array)json_decode((string)$row->meta, true);
            [$old, $new] = [$meta['from'] ?? null, $meta['to'] ?? null];
            if (array_key_exists('format', $meta)) {
                continue; // no decision: the format of a column is one of the settings above
            }
            if (is_array($meta['columns'] ?? null)) {
                static::maskingDecidedTogether($meta['columns'], $new, $meta['reason'] ?? null, $meta);
                continue;
            }
            if (!empty($meta['undecided'])) {
                // taken back: from here on the scan decides again
                $lines = [ChangeLogFields::line('decision', $old === null ? 'not_sensitive' : 'masked', null)];
            } elseif ($old === null && $new === null && array_key_exists('reason', $meta)) {
                // the decision may be an older one that only got its reason now
                $lines = [
                    ChangeLogFields::line('decision', null, 'not_sensitive'),
                    ChangeLogFields::line('reason', null, $meta['reason']),
                ];
            } else {
                $lines = [
                    ChangeLogFields::line('decision', null, $new === null ? 'not_sensitive' : 'masked'),
                    ChangeLogFields::line('class', $old, $new),
                ];
            }
            ChangeLog::add('masking', $row->target, $row->target, ChangeLog::CHANGED, array_values(array_filter($lines)));
        }
    }

    /** The same decision for many columns is one row in the activity log, and one change for each of them here. */
    protected static function maskingDecidedTogether(array $columns, ?string $class, ?string $reason, array $meta = []): void
    {
        foreach ($columns as $column) {
            if (!empty($meta['undecided'])) {
                $was = ($meta['from'] ?? null) === null ? 'not_sensitive' : 'masked';
                ChangeLog::add('masking', $column, $column, ChangeLog::CHANGED, [ChangeLogFields::line('decision', $was, null)]);
                continue;
            }
            ChangeLog::add('masking', $column, $column, ChangeLog::CHANGED, array_values(array_filter([
                ChangeLogFields::line('decision', null, $class === null ? 'not_sensitive' : 'masked'),
                ChangeLogFields::line('class', null, $class),
                ChangeLogFields::line('reason', null, $reason),
            ])));
        }
    }

    protected static function hasTable(string $table): bool
    {
        if (!in_array($table, static::OPTIONAL, true)) {
            return true;
        }

        // a table can appear while a command runs, it does not go away again
        return static::$tables[$table] = !empty(static::$tables[$table]) || Schema::hasTable($table);
    }
}
