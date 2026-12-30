<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\System\Models\ServerSetting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * What this server needs to work: the system database, the cache, disk space and the scheduler (system/health).
 *
 * The answers carry no addresses, paths or error messages; the reason of a failure is in the application log. For a check
 * that failed they say what it means for the people and apps that use the server.
 */
class HealthChecks
{
    const OK = 'ok';
    const PROBLEM = 'problem';

    /** Disk space is low with less than this share free, unless ENOUGH_FREE is left, and always below MIN_FREE. */
    const LOW_SHARE = 0.05;
    const MIN_FREE = 1073741824; // 1 GB
    const ENOUGH_FREE = 10737418240; // 10 GB

    /** The scheduler leaves a sign of life every minute, with the request statistics every five. */
    const SCHEDULER_LATE = 960;

    /** Row of server_settings with the time of the last scheduled run. It is no setting: see ServerSetting::ALLOWED. */
    const SCHEDULER_RAN = 'scheduler:ran_at';

    /** Where the request statistics of df-core note a scheduled run: rows of stat_state with a time as value. */
    const SCHEDULER_STATE = ['checkin:scheduled_at', 'schedule:last_at'];
    const SCHEDULER_SINCE = 'schema:version';

    /** Row of server_settings with the last time without scheduled runs: "from-to". */
    const SCHEDULER_GAP = 'scheduler:gap';

    /** A problem that is over is told for this long, in seconds. */
    const GONE_FOR = 86400;

    /**
     * @return array{status: string, checked_at: string, checks: array, setup: array}
     */
    public static function run(): array
    {
        $checks = [];
        foreach (['database', 'cache', 'disk', 'scheduler'] as $name) {
            $start = hrtime(true);
            try {
                $result = static::$name();
            } catch (\Throwable $e) {
                Log::warning("Health check of the $name failed: " . $e->getMessage());
                $result = [false, 'no_answer', 'No answer. The reason is in the application log.', []];
            }
            [$ok, $code, $detail, $params] = $result;
            $checks[] = [
                'name'   => $name,
                'ok'     => $ok,
                'code'   => $code,
                'detail' => $detail,
                'params' => (object)$params,
                'ms'     => round((hrtime(true) - $start) / 1e6, 1),
            ] + static::meaning($name, $ok, $code, $params);
        }

        return [
            'status'     => in_array(false, array_column($checks, 'ok'), true) ? static::PROBLEM : static::OK,
            'checked_at' => gmdate('Y-m-d H:i:s'),
            'checks'     => $checks,
            // whether the server is set up as it should be; no part of `status`, which says whether it works
            'setup'      => SetupChecks::run(),
        ];
    }

    /**
     * What a failed check means, and the last problem that is over.
     *
     * @return array{consequence: string|null, affects: array, gone: array|null}
     */
    protected static function meaning(string $name, ?bool $ok, string $code, array $params): array
    {
        $affects = [];
        $gone = null;
        try {
            if ($name === 'scheduler') {
                $affects = $ok === false ? static::needsScheduler() : [];
                $gone = $ok ? static::schedulerGap() : null;
            }
        } catch (\Throwable $e) {
            Log::warning('What depends on the scheduler was not read: ' . $e->getMessage());
        }
        $consequence = $ok !== false ? null : match ($name) {
            'database'  => 'No API can be called and nothing can be changed until the system database answers.',
            'cache'     => $code === 'not_kept'
                ? 'Every call looks up its key and role again and takes longer.'
                : 'Calls to all APIs may fail, because each of them uses the cache.',
            'disk'      => $code === 'read_only'
                ? 'Logs and files cannot be written.'
                : 'When the disk is full, logs and files cannot be written and calls may fail.',
            'scheduler' => static::withoutScheduler($code, $params, $affects),
            default     => null,
        };

        return ['consequence' => $consequence, 'affects' => $affects, 'gone' => $gone];
    }

    /** "Scheduled jobs have not run for 54 minutes. 2 alerts come late. 1 scheduled task does not run." */
    protected static function withoutScheduler(string $code, array $params, array $affects): string
    {
        $text = $code === 'late'
            ? 'Scheduled jobs have not run for ' . static::duration((int)($params['minutes'] ?? 0)) . '.'
            : 'Scheduled jobs do not run.';
        if (!$affects) {
            return $text . ' No alert and no scheduled task needs them at the moment.';
        }
        foreach ($affects as ['what' => $what, 'count' => $count]) {
            $one = $count === 1;
            $text .= $what === 'alerts'
                ? " $count " . ($one ? 'alert comes late.' : 'alerts come late.')
                : " $count scheduled " . ($one ? 'task does not run.' : 'tasks do not run.');
        }

        return $text;
    }

    /**
     * What is waiting for the scheduler: alerts that read the logs (alerts about changes of APIs, roles and users are
     * sent at once), and scheduled tasks.
     *
     * @return array<int, array{what: string, count: int}>
     */
    protected static function needsScheduler(): array
    {
        $counts = [];
        if (Schema::hasTable('alert_rules') && Schema::hasTable('alert_channels')) {
            $counts['alerts'] = DB::table('alert_rules')->where('is_active', true)
                ->where(fn($q) => $q->where('event_pattern', 'like', 'key.%')->orWhere('event_pattern', 'like', 'api.%')
                    ->orWhere('event_pattern', 'like', 'server.%'))
                ->whereIn('channel_id', DB::table('alert_channels')->where('is_active', true)->select('id'))->count();
        }
        if (Schema::hasTable('scheduler_tasks')) {
            $counts['scheduled_tasks'] = DB::table('scheduler_tasks')->where('is_active', true)->count();
        }

        return array_map(
            fn($what, $count) => ['what' => $what, 'count' => $count],
            array_keys(array_filter($counts)),
            array_filter($counts)
        );
    }

    /** @return array{from: string, to: string, minutes: int, detail: string}|null */
    protected static function schedulerGap(): ?array
    {
        if (!Schema::hasTable(ServerSetting::TABLE)) {
            return null;
        }
        $value = (string)DB::table(ServerSetting::TABLE)->where('name', static::SCHEDULER_GAP)->value('value');
        [$from, $to] = array_map('intval', explode('-', $value . '-0-0'));
        if ($from <= 0 || $to <= $from || now()->getTimestamp() - $to > static::GONE_FOR) {
            return null;
        }
        $minutes = intdiv($to - $from, 60);

        return [
            'from'    => gmdate('Y-m-d H:i:s', $from),
            'to'      => gmdate('Y-m-d H:i:s', $to),
            'minutes' => $minutes,
            'detail'  => 'Scheduled jobs did not run for ' . static::duration($minutes) . '. They run again.',
        ];
    }

    protected static function duration(int $minutes): string
    {
        return match (true) {
            $minutes < 120  => $minutes . ($minutes === 1 ? ' minute' : ' minutes'),
            $minutes < 2880 => intdiv($minutes, 60) . ' hours',
            default         => intdiv($minutes, 1440) . ' days',
        };
    }

    /** @return array{bool|null, string, string, array} ok (null: not known), code, detail, params */
    protected static function database(): array
    {
        DB::table('service')->limit(1)->value('id');

        return [true, 'answers', 'Answers.', []];
    }

    protected static function cache(): array
    {
        if (config('cache.stores.' . config('cache.default') . '.driver') === 'null') {
            return [true, 'off', 'Caching is turned off.', []];
        }
        $key = 'df-health:' . Str::random(20);
        $value = Str::random(20);
        Cache::put($key, $value, 30);
        $read = Cache::get($key);
        Cache::forget($key);

        return $read === $value
            ? [true, 'answers', 'Keeps and returns values.', []]
            : [false, 'not_kept', 'Does not keep values.', []];
    }

    protected static function disk(): array
    {
        $path = storage_path();
        if (!is_writable($path)) {
            return [false, 'read_only', 'The storage folder cannot be written.', []];
        }
        [$free, $total] = static::space($path);
        if (!$free && !$total) {
            return [null, 'unknown', 'The free space is not known here.', []];
        }
        $low = max(static::MIN_FREE, min($total * static::LOW_SHARE, static::ENOUGH_FREE));
        $detail = sprintf('%s of %s free.', static::size($free), static::size($total));

        return [$free >= $low, $free >= $low ? 'enough' : 'low', $detail, ['free' => (int)$free, 'total' => (int)$total]];
    }

    protected static function scheduler(): array
    {
        $last = Schema::hasTable(ServerSetting::TABLE)
            ? (int)DB::table(ServerSetting::TABLE)->where('name', static::SCHEDULER_RAN)->value('value')
            : 0;
        $rows = [];
        if (Schema::hasTable('stat_state')) {
            $names = array_merge(static::SCHEDULER_STATE, [static::SCHEDULER_SINCE]);
            $rows = DB::table('stat_state')->whereIn('name', $names)->get(['name', 'value', 'updated_at'])->keyBy('name');
        } elseif ($last === 0) {
            return [null, 'unknown', 'Not known whether scheduled tasks run.', []];
        }
        foreach (static::SCHEDULER_STATE as $name) {
            $last = max($last, (int)($rows[$name]->value ?? 0));
        }
        $now = now()->getTimestamp();
        if ($last === 0) {
            $since = (int)($rows[static::SCHEDULER_SINCE]->updated_at ?? 0);

            return $since > 0 && $now - $since > static::SCHEDULER_LATE
                ? [false, 'never', 'Has never run. Scheduled tasks need the cron entry of this server.', []]
                : [null, 'waiting', 'Has not run yet.', []];
        }
        $minutes = max(0, intdiv($now - $last, 60));
        $ago = ($minutes < 1 ? 'less than a minute' : static::duration($minutes)) . ' ago';
        $ok = $now - $last <= static::SCHEDULER_LATE;

        return [$ok, $ok ? 'runs' : 'late', "Last run $ago.", ['last_at' => gmdate('Y-m-d H:i:s', $last), 'minutes' => $minutes]];
    }

    /** The scheduler starts. The statistics cannot always note it, for example where root owns the storage folder. */
    public static function schedulerRuns(): void
    {
        try {
            $now = now()->getTimestamp();
            $last = (int)DB::table(ServerSetting::TABLE)->where('name', static::SCHEDULER_RAN)->value('value');
            static::keep(static::SCHEDULER_RAN, (string)$now);
            if ($last > 0 && $now - $last > static::SCHEDULER_LATE) {
                static::keep(static::SCHEDULER_GAP, "$last-$now");
            }
        } catch (\Throwable $e) {
            // the scheduled tasks run all the same
        }
    }

    protected static function keep(string $name, string $value): void
    {
        $row = DB::table(ServerSetting::TABLE)->where('name', $name);
        if ((clone $row)->update(['value' => $value]) === 0 && !$row->exists()) {
            DB::table(ServerSetting::TABLE)->insert(['name' => $name, 'value' => $value]);
        }
    }

    /** @return array{float, float} bytes that are free, and all of them; 0 when the server does not say */
    protected static function space(string $path): array
    {
        $ask = fn(string $function) => function_exists($function) ? (float)@$function($path) : 0.0;

        return [$ask('disk_free_space'), $ask('disk_total_space')];
    }

    protected static function size(float $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB', 'PB'];
        $unit = 0;
        while ($bytes >= 1024 && $unit < count($units) - 1) {
            $bytes /= 1024;
            $unit++;
        }

        return round($bytes, $bytes < 10 && $unit > 2 ? 1 : 0) . ' ' . $units[$unit];
    }
}
