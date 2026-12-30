<?php

namespace DreamFactory\Core\System\Models;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\RuleFeatures;
use DreamFactory\Core\System\Resources\RuleTry;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * DB-backed overrides for an allow-listed set of config values.
 * Anything not in ALLOWED is rejected on write and ignored on apply.
 */
class ServerSetting
{
    const TABLE = 'server_settings';

    const CACHE_KEY = 'df-server-settings';

    /** Seconds. Bounds how long another node with its own cache can lag a change. */
    const CACHE_TTL = 60;

    const LEVELS = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];

    const CHANNELS = ['single', 'daily', 'syslog', 'errorlog'];

    /**
     * With a default, that stands in for a value in .env that is not one of the values. With `needs`, the setting is
     * there only while that class says that it is available().
     */
    const ALLOWED = [
        'log_level' => ['config' => 'logging.log_level', 'label' => 'Log level', 'values' => self::LEVELS],
        'access_status_codes' => [
            'config'  => 'df.access_status_codes',
            'label'   => 'Status codes for refused calls',
            'values'  => ['classic', 'standard'],
            'default' => 'classic',
        ],
        'key_links' => [
            'config'  => 'df.key_links',
            'label'   => 'Links for keys',
            'values'  => ['on', 'off'],
            'default' => 'on',
        ],
        'daily_tries' => [
            'config'  => 'df.daily_tries',
            'label'   => 'Try the rules every day',
            'values'  => ['off', '02:00', '04:00', '06:00', '22:00'],
            'default' => 'off',
            'needs'   => RuleTry::class,
        ],
    ];

    /** @var bool set while config:cache / optimize run, so overrides never reach the cache file */
    public static $suspended = false;

    /** @var array the .env value of each setting, captured before any override is applied */
    protected static $baseline = [];

    /** @var array channels whose level followed the baseline, captured with it */
    protected static $channels = [];

    /** Whether a setting can be read and changed on this server. */
    public static function has(string $name): bool
    {
        $setting = static::ALLOWED[$name] ?? null;

        return $setting !== null && (!isset($setting['needs']) || RuleFeatures::has($setting['needs']));
    }

    /** @return string[] the settings of this server */
    public static function names(): array
    {
        return array_values(array_filter(array_keys(static::ALLOWED), [static::class, 'has']));
    }

    /** Forget the captured baseline (tests). */
    public static function reset(): void
    {
        static::$baseline = [];
        static::$channels = [];
    }

    protected static function baseline(string $name): string
    {
        if (!static::$baseline) {
            foreach (static::ALLOWED as $key => $setting) {
                $value = (string)config($setting['config']);
                if (isset($setting['default'])) {
                    $value = strtolower(trim($value));
                    $value = in_array($value, $setting['values'], true) ? $value : $setting['default'];
                }
                static::$baseline[$key] = $value;
            }
            // the stock channels that read APP_LOG_LEVEL; stderr and others keep their own level
            foreach (static::CHANNELS as $channel) {
                if (config("logging.channels.$channel.level") === static::$baseline['log_level']) {
                    static::$channels[] = $channel;
                }
            }
        }

        return static::$baseline[$name];
    }

    protected static function validate(string $name, $value): string
    {
        if (!static::has($name)) {
            throw new BadRequestException("Server setting '$name' is not overridable.");
        }
        // an array or object here would be a server error on the string cast
        $value = is_string($value) ? strtolower(trim($value)) : null;
        if (!in_array($value, static::ALLOWED[$name]['values'], true)) {
            throw new BadRequestException(
                "Invalid value for '$name'. Use one of: " . implode(', ', static::ALLOWED[$name]['values']) . '.'
            );
        }

        return $value;
    }

    public static function set(string $name, $value): array
    {
        $value = static::validate($name, $value);
        static::baseline($name);
        $before = static::row($name)['value'];
        $userId = Session::getCurrentUserId();
        $now = date('Y-m-d H:i:s');
        DB::table(static::TABLE)->upsert([
            'name' => $name, 'value' => $value, 'created_date' => $now, 'last_modified_date' => $now,
            'created_by_id' => $userId, 'last_modified_by_id' => $userId,
        ], ['name'], ['value', 'last_modified_date', 'last_modified_by_id']);
        static::forget();
        static::applyAll();

        return static::recorded($name, $before);
    }

    public static function clear(string $name): array
    {
        if (!static::has($name)) {
            throw new BadRequestException("Server setting '$name' is not overridable.");
        }
        $before = static::row($name)['value'];
        DB::table(static::TABLE)->where('name', $name)->delete();
        static::forget();
        static::apply($name, static::baseline($name));

        return static::recorded($name, $before);
    }

    /** The setting as it is now, with the change written to the change log. */
    protected static function recorded(string $name, string $before): array
    {
        $row = static::row($name);
        ChangeLog::record('setting', $name, $row['label'], ChangeLog::CHANGED, [
            ['field' => 'value', 'old' => $before, 'new' => $row['value']],
        ]);

        return $row;
    }

    /** Stored overrides, cached like CORS so a boot costs no query. An empty map is cached too. */
    protected static function stored(): array
    {
        $read = fn() => DB::table(static::TABLE)->pluck('value', 'name')->all();
        try {
            $rows = Cache::get(static::CACHE_KEY);
        } catch (\Throwable $e) {
            return $read(); // cache down: go to the DB; if that fails too the caller keeps .env
        }
        if ($rows !== null) {
            return $rows;
        }
        $rows = $read(); // a DB failure propagates once, not twice
        try {
            Cache::put(static::CACHE_KEY, $rows, static::CACHE_TTL);
        } catch (\Throwable $e) {
            // next boot reads the DB again
        }

        return $rows;
    }

    /** Drop the cached map after a write. A cache outage must not fail a write that already happened. */
    protected static function forget(): void
    {
        try {
            Cache::forget(static::CACHE_KEY);
        } catch (\Throwable $e) {
            // the TTL bounds the staleness
        }
    }

    /** Apply every stored override on top of config. Silent if the table or DB is unavailable. */
    public static function applyAll(): void
    {
        try {
            $rows = static::stored();
        } catch (\Throwable $e) {
            return;
        }
        foreach (static::ALLOWED as $name => $setting) {
            static::baseline($name);
            $value = $rows[$name] ?? null;
            if (in_array($value, $setting['values'], true)) {
                static::apply($name, $value);
            }
        }
    }

    protected static function apply(string $name, string $value): void
    {
        if ($name === 'log_level') {
            static::applyLevel($value);
        } else {
            config([static::ALLOWED[$name]['config'] => $value]);
        }
    }

    protected static function applyLevel(string $level): void
    {
        config(['logging.log_level' => $level]);
        foreach (static::$channels as $ch) {
            config(["logging.channels.$ch.level" => $level]);
            // a channel resolved before we booted would keep its old level
            app('log')->forgetChannel($ch);
        }
        // so the stack channel rebuilds with the new level in this request
        app('log')->forgetChannel(config('logging.default'));
    }

    public static function row(string $name): array
    {
        $stored = null;
        try {
            $stored = DB::table(static::TABLE)->where('name', $name)->value('value');
        } catch (\Throwable $e) {
            // table not migrated yet: report the .env value
        }
        $valid = $stored !== null && in_array($stored, static::ALLOWED[$name]['values'], true);

        return [
            'name'           => $name,
            'label'          => static::ALLOWED[$name]['label'],
            'value'          => $valid ? $stored : static::baseline($name),
            'env_value'      => static::baseline($name),
            'source'         => $valid ? 'override' : 'env',
            'allowed_values' => static::ALLOWED[$name]['values'],
        ] + ($name === 'access_status_codes' && !$valid && static::suggestsStandard() ? ['suggested' => 'standard'] : []);
    }

    /**
     * Whether nobody can depend on the classic status codes yet: no key and no user has a role. Only
     * a suggestion for whoever sets up the server; the setting itself stays as it is until somebody changes it.
     */
    protected static function suggestsStandard(): bool
    {
        try {
            return static::baseline('access_status_codes') === 'classic' && !DB::table('app')->whereNotNull('role_id')->exists()
                && !DB::table('user_to_app_to_role')->exists();
        } catch (\Throwable $e) {
            return false;
        }
    }

    public static function rows(): array
    {
        return array_map([static::class, 'row'], static::names());
    }
}
