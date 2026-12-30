<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Utility\OwnAddress;
use DreamFactory\Core\Utility\TestMark;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The daily tries of the rules: once a day the server calls itself with the keys it has, and keeps for each call
 * whether it was answered or refused as the role of the key says (df:rule-try, system/rule_try).
 *
 * The calls carry the mark of a test, so they are no use of a key. Neither a key nor anything of an answer is kept.
 */
class RuleTries
{
    const RUNS = 'system_rule_run';
    const TRIES = 'system_rule_try';

    // States of a run.
    const RUNNING = 'running';
    const DONE = 'done';
    /** It ended at its limit of time; the rest was not tried. */
    const CUT = 'cut';
    /** This server does not reach itself over HTTP. */
    const UNREACHABLE = 'unreachable';
    const FAILED = 'failed';
    /** It never came to its end: the process was ended. */
    const STOPPED = 'stopped';

    /** Calls in one run. */
    const MOST = 1000;

    /** Seconds after which a run makes no further call. */
    const SECONDS = 300;

    /** Calls without an answer in time after which an API is not asked for records again in this run. */
    const SILENT = 3;

    const KEPT_DAYS = 400;

    // Why a planned call was not made, beside the reasons of TryPlan.
    const NO_TIME = 'time';
    const NO_ANSWER = 'no_answer';
    const CHANGED = 'changed';

    /** Seconds after which a run without an end is one that was stopped. */
    private const LOST = 900;

    /** Rows written at once. */
    private const CHUNK = 50;

    public static function available(): bool
    {
        return class_exists(OwnAddress::class) && method_exists(TestMark::class, 'makeForServer')
            && Schema::hasTable(static::RUNS) && Schema::hasTable(static::TRIES);
    }

    /** Today, when its time has come and there was no run yet; else null. */
    public static function due(string $time): ?string
    {
        $day = ServerPlace::day();
        if (!preg_match('/^\d\d:\d\d$/D', $time) || Carbon::now(ServerPlace::timezone())->format('H:i') < $time) {
            return null;
        }

        return DB::table(static::RUNS)->where('day', $day)->exists() ? null : $day;
    }

    /**
     * Makes the run of a day.
     *
     * @return array|null its state and numbers; null when another server makes it
     */
    public static function run(string $day): ?array
    {
        if (!static::begin($day)) {
            return null;
        }
        $rows = $left = [];
        $state = static::FAILED;
        try {
            [$state, $left] = static::tries($day, $rows);
        } catch (\Throwable $e) {
            // Without the message: it may be one of a database.
            Log::error('The daily tries of the rules ended early: ' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());
        }
        $summary = static::count($rows) + ['not_tried' => array_sum($left), 'not_tried_why' => $left];
        DB::table(static::RUNS)->where('day', $day)->update(['state' => $state, 'summary' => json_encode($summary), 'ended_at' => Carbon::now('UTC')->format('Y-m-d H:i:s')]);
        if ($summary['wrong']) {
            Log::warning("Daily tries of the rules: {$summary['wrong']} calls were not answered as they should be. system/rule_try has them.");
        }

        return ['state' => $state] + $summary;
    }

    /** Whether this process makes the run: the one that writes the row of the day. */
    protected static function begin(string $day): bool
    {
        try {
            return DB::table(static::RUNS)->insert(['day' => $day, 'state' => static::RUNNING, 'started_at' => Carbon::now('UTC')->format('Y-m-d H:i:s')]);
        } catch (QueryException $e) {
            if (DB::table(static::RUNS)->where('day', $day)->exists()) {
                return false;
            }
            throw $e;
        }
    }

    /**
     * @param array $rows takes what was tried
     *
     * @return array{0: string, 1: array<string, int>} state, and how many calls were not made, by why
     */
    protected static function tries(string $day, array &$rows): array
    {
        if (OwnAddress::find(true) === null) {
            return [static::UNREACHABLE, []];
        }
        $began = Carbon::now()->getTimestamp();
        $plan = TryPlan::make(static::MOST);
        $left = $plan->left;
        $leave = static function (string $why, int $calls = 1) use (&$left): void {
            $left[$why] = ($left[$why] ?? 0) + $calls;
        };
        $state = static::DONE;
        $silent = $waiting = [];
        try {
            foreach ($plan->calls as $i => $call) {
                $reads = $call['want'] === TryPlan::ANSWER;
                if (Carbon::now()->getTimestamp() - $began >= static::SECONDS) {
                    $leave(static::NO_TIME, count($plan->calls) - $i);
                    $state = static::CUT;
                    break;
                }
                if ($reads && ($silent[$call['service']] ?? 0) >= static::SILENT) {
                    $leave(static::NO_ANSWER);
                    continue;
                }
                if (null === $said = TryCaller::call($call)) {
                    $leave(static::CHANGED);
                    continue;
                }
                if ($reads && $said['status'] === 0) {
                    $silent[$call['service']] = ($silent[$call['service']] ?? 0) + 1;
                }
                $rows[] = $waiting[] = [
                    'day' => $day, 'caller' => $call['caller'], 'rights' => $call['rights'], 'service' => $call['service'], 'table_name' => $call['table'],
                    'want' => $call['want'], 'status' => $said['status'], 'result' => $said['result'], 'tried_at' => Carbon::now('UTC')->format('Y-m-d H:i:s'),
                ];
                if (count($waiting) >= static::CHUNK) {
                    DB::table(static::TRIES)->insert($waiting);
                    $waiting = [];
                }
            }
        } finally {
            if ($waiting) {
                DB::table(static::TRIES)->insert($waiting);
            }
        }

        return [$state, $left];
    }

    /** @param array[] $rows with caller, want and result */
    protected static function count(array $rows): array
    {
        $right = static fn(string $want) => count(array_filter($rows, static fn(array $row) => $row['want'] === $want && $row['result'] === TryCaller::AS_IT_SHOULD));
        $results = array_column($rows, 'result');

        return [
            'callers'     => count(array_diff(array_unique(array_column($rows, 'caller')), [TryPlan::NO_KEY])),
            'allowed_ok'  => $right(TryPlan::ANSWER),
            'refusals_ok' => $right(TryPlan::REFUSAL),
            'wrong'       => count(array_intersect($results, TryCaller::WRONG)),
            'limited'     => count(array_keys($results, TryCaller::LIMITED, true)),
        ];
    }

    /**
     * The run of a day, by default of the last one that ended.
     *
     * @throws RestException 404 not_recorded
     */
    public static function of(SheetScope $scope, ?string $day = null): array
    {
        $lost = Carbon::now('UTC')->subSeconds(self::LOST)->format('Y-m-d H:i:s');
        $run = $day !== null ? DB::table(static::RUNS)->where('day', $day)->first()
            : DB::table(static::RUNS)->where(static fn($query) => $query->whereNotNull('ended_at')->orWhere('started_at', '<', $lost))->orderByDesc('day')->first()
            // the very first one, while it is made
            ?? DB::table(static::RUNS)->orderByDesc('day')->first();
        if (!$run) {
            throw RuleError::of(404, 'not_recorded', $day === null ? 'The rules were not tried yet.' : "The rules were not tried on $day.",
                ['first' => DB::table(static::RUNS)->min('day')]);
        }
        $rows = DB::table(static::TRIES)->where('day', $run->day)->orderBy('id')->get()->map(static fn($row) => (array)$row)->all();
        $summary = $run->summary === null ? null : json_decode((string)$run->summary, true);
        $summary ??= static::count($rows) + ['not_tried' => 0, 'not_tried_why' => []];
        [$rows, $hidden] = static::shown($rows, $scope);
        $order = array_flip([...TryCaller::WRONG, TryCaller::LIMITED, TryCaller::AS_IT_SHOULD]);
        usort($rows, static fn(array $a, array $b) => $order[$a['result']] <=> $order[$b['result']] ?: $a['id'] <=> $b['id']);

        return [
            'day'        => $run->day,
            'state'      => $run->state === static::RUNNING && $run->started_at < $lost ? static::STOPPED : $run->state,
            'started_at' => static::time($run->started_at),
            'ended_at'   => static::time($run->ended_at),
            'not_tried_why' => (object)$summary['not_tried_why'],
        ] + $summary + [
            'hidden'     => $hidden,
            'results'    => array_map(static fn(array $row) => ['caller' => $row['caller']] + ($row['rights'] === null ? [] : ['rights' => $row['rights']]) + [
                'service' => $row['service'], 'table' => $row['table_name'], 'want' => $row['want'], 'status' => (int)$row['status'],
                'result'  => $row['result'], 'at' => static::time($row['tried_at']),
            ], $rows),
        ];
    }

    /**
     * What the person who asks may see, by the rules of the sheet, and how many results are left out for that. Those of a
     * key that was deleted and whose number a newer one has are in neither.
     *
     * @return array{0: array[], 1: int}
     */
    protected static function shown(array $rows, SheetScope $scope): array
    {
        $madeAt = TryPlan::madeAt();
        $rows = array_filter($rows, static fn(array $row) => ($madeAt[$row['caller']] ?? '') <= static::time($row['tried_at']));
        if ($scope->full) {
            return [$rows, 0];
        }
        $ids = DB::table('service')->pluck('id', 'name');
        $shown = array_filter($rows, static fn(array $row) => isset($ids[$row['service']])
            && $scope->api((int)$ids[$row['service']]) && $scope->table((int)$ids[$row['service']], (string)$row['table_name'])
            && ($scope->keys || $row['caller'] === TryPlan::NO_KEY));

        return [$shown, count($rows) - count($shown)];
    }

    /** Removes runs older than KEPT_DAYS. */
    public static function prune(): void
    {
        $first = ServerPlace::day(-static::KEPT_DAYS);
        foreach ([static::TRIES, static::RUNS] as $table) {
            DB::table($table)->where('day', '<', $first)->delete();
        }
    }

    /** Stored in UTC. */
    protected static function time(?string $value): ?string
    {
        return $value === null ? null : Carbon::parse($value, 'UTC')->format('Y-m-d\TH:i:s\Z');
    }
}
