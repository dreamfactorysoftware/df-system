<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\System\Contracts\RulePart;
use DreamFactory\Core\Utility\OwnAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * What the page of a key link shows besides the key, when its maker chose so: a few rows of a few tables, the rate limits
 * and a file that describes what the key may call.
 *
 * The rows are fetched with the key itself, so they are exactly what it gets: with the row conditions of its role and
 * with columns covered as for any call of it. Nothing here keeps the key from being told: what is slow or fails is said.
 */
class ReceiverPage
{
    const MOST_TABLES = 3;
    const MOST_ROWS = 3;

    /** Seconds for all rows together. */
    const SECONDS = 2.0;

    /** Why there are no rows. */
    const SLOW = 'slow';
    const FAILED = 'failed';
    const NOT_A_TABLE = 'not_a_table';
    const NOT_READ = 'not_read';
    const LIMITED = 'limited';
    /** Reading them costs money, and nobody switched it on for this API (ChargedRows). */
    const CHARGED = 'charged';

    /** Fetching rows counts against the rate limits of the key. Below so many calls in a period they are the receiver's. */
    const LEAST_LIMIT = 10;

    public static function available(): bool
    {
        return KeyLinks::storesShow();
    }

    /**
     * @param object   $app  KeyLinks::app()
     * @param string[] $show some of KeyLinks::SHOW
     *
     * @return array empty when nothing was chosen
     */
    public static function of(object $app, array $show): array
    {
        if (!$show) {
            return [];
        }
        try {
            $roleId = (int)$app->role_id;
            $places = $roleId ? static::places($roleId) : [];
            $file = in_array('file', $show, true);
            $about = static::columns($roleId, array_slice($places, 0, $file ? KeyOpenApi::MOST_PATHS : static::MOST_TABLES));
            $tables = array_slice($places, 0, static::MOST_TABLES, true);
            $rows = in_array('rows', $show, true) ? static::rows($tables, (string)$app->api_key, $roleId) : [];
            $answer = [
                'tables'      => array_values(array_map(
                    static fn(array $place, int $i) => [
                        'service'  => $place['service'],
                        'table'    => $place['table'],
                        'can'      => $place['can'],
                        'address'  => static::address($place),
                        'rows'     => $rows[$i]['rows'] ?? null,
                        'rows_why' => $rows[$i]['why'] ?? null,
                    ] + (($rows[$i]['why'] ?? null) === static::CHARGED ? ['columns' => static::names($place)] : []) + ($about[$i] ?? []),
                    $tables,
                    array_keys($tables)
                )),
                'more_tables' => max(0, count($places) - count($tables)),
                'limits'      => static::limits($roleId),
            ];

            return $file ? $answer + ['openapi' => KeyOpenApi::of((string)$app->name, $places, $about)] : $answer;
        } catch (\Throwable $e) {
            Log::warning('The page of a key link is shown without its rows: ' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());

            return ['tables' => [], 'more_tables' => 0, 'limits' => []];
        }
    }

    /** "/api/v2/claims/_table/claim" */
    public static function address(array $place): string
    {
        $prefix = trim((string)config('df.api_route_prefix', 'api'), '/');

        return ($prefix === '' ? '' : "/$prefix") . '/v2/' . rawurlencode($place['service'])
            . ($place['table'] === null ? '' : '/_table/' . rawurlencode($place['table']));
    }

    /**
     * The tables the role may use, and the APIs that have none: those the role names first, tables before other APIs.
     *
     * @return list<array{service_id: int, service: string, label: string, charged: bool, table: ?string, can: string}> charged: its rows cost money and are not to be shown
     */
    protected static function places(int $roleId): array
    {
        $rights = RoleRights::ofRoles([$roleId])[$roleId] ?? RoleRights::of([]);
        $all = (bool)$rights->lines(0);
        $services = DB::table('service')->where('is_active', true)->when(!$all, static fn($query) => $query->whereIn('id', $rights->services()))
            ->orderBy('name')->get(['id', 'name', 'label', 'type']);
        $kept = new KeptTables();
        $charged = ChargedRows::among($services);
        $named = $listed = $whole = [];
        foreach ($services as $service) {
            $id = (int)$service->id;
            $place = ['service_id' => $id, 'service' => (string)$service->name, 'label' => (string)($service->label ?: $service->name),
                'charged' => ($charged[$id] ?? true) === false];
            if (!KeptTables::isDatabase((string)$service->type)) {
                $can = $rights->somewhere($id);
                // the services of this server itself are nothing an app is given a key for by a line for every API
                if ($can !== '' && ($rights->lines($id) || !in_array($service->type, ['system', 'user', 'swagger'], true))) {
                    $whole[] = $place + ['table' => null, 'can' => $can];
                }
                continue;
            }
            $seen = [];
            foreach ($rights->lines($id) as $line) {
                if (preg_match('~^_table/([^/*{]+)(/|$)~', $line['component'], $m)) {
                    $seen[strtolower($m[1])] = $m[1];
                }
            }
            foreach ([$seen, $kept->names((string)$service->name) ?? []] as $i => $tables) {
                foreach ($tables as $table) {
                    $can = $i && isset($seen[strtolower($table)]) ? '' : $rights->onTable($id, $table);
                    if ($can !== '') {
                        $i ? $listed[] = $place + ['table' => $table, 'can' => $can] : $named[] = $place + ['table' => $table, 'can' => $can];
                    }
                }
            }
        }
        // what can be read first, as only that has rows to show
        $read = static fn(array $a, array $b) => str_contains($b['can'], 'r') <=> str_contains($a['can'], 'r');
        usort($named, $read);
        usort($listed, $read);

        return [...$named, ...$listed, ...$whole];
    }

    /** @return string[]|null the columns of a table as far as this server remembers them; null: not known */
    protected static function names(array $place): ?array
    {
        $columns = (new KeptTables())->columns($place['service'], $place['table']);

        return $columns ? array_map(static fn($column) => (string)$column->getName(true), $columns) : null;
    }

    /**
     * Columns that come covered, wait for a decision or are held back, by the keys of $places; empty without data masking.
     *
     * @return array<int, array{covered: string[], waiting: string[], held: string[]}>
     */
    protected static function columns(int $roleId, array $places): array
    {
        $tables = array_filter($places, static fn(array $place) => $place['table'] !== null);
        $about = [];
        foreach ($tables ? RuleParts::offering(RulePart::KEY) : [] as $part) {
            try {
                $about += $part->forKey($roleId, array_map(static fn(array $place) => array_intersect_key($place, ['service_id' => 1, 'service' => 1, 'table' => 1]), $tables));
            } catch (\Throwable $e) {
                Log::warning('The page of a key link does not say what is covered: ' . get_class($e));
            }
        }

        return $about;
    }

    /** @return array<int, array{rows: ?array, why: ?string}> */
    protected static function rows(array $tables, #[\SensitiveParameter] string $key, int $roleId): array
    {
        $few = static::hasFewCalls($roleId, array_column($tables, 'service_id'));
        $until = microtime(true) + static::SECONDS;
        $rows = [];
        foreach ($tables as $i => $place) {
            $left = $until - microtime(true);
            $rows[$i] = ['rows' => null, 'why' => match (true) {
                $place['table'] === null           => static::NOT_A_TABLE,
                !str_contains($place['can'], 'r')  => static::NOT_READ,
                $place['charged']                  => static::CHARGED,
                $few                               => static::LIMITED,
                $left < 0.05                       => static::SLOW,
                default                            => null,
            }];
            if ($rows[$i]['why'] !== null) {
                continue;
            }
            $answer = OwnAddress::get(rawurlencode($place['service']) . '/_table/' . rawurlencode($place['table']) . '?limit=' . static::MOST_ROWS, $key, $left);
            $body = ($answer['status'] ?? 0) === 200 ? json_decode($answer['body']) : null;
            $found = is_object($body) ? $body->{config('df.resources_wrapper', 'resource')} ?? null : $body;
            if (is_array($found)) {
                $rows[$i]['rows'] = array_slice($found, 0, static::MOST_ROWS);
            } else {
                $rows[$i]['why'] = match ($answer['status'] ?? null) {
                    0       => static::SLOW,
                    429     => static::LIMITED,
                    default => static::FAILED,
                };
            }
        }

        return $rows;
    }

    /** Whether a rate limit that calls with the key count against leaves only a few of them. */
    protected static function hasFewCalls(int $roleId, array $serviceIds): bool
    {
        return Schema::hasTable('limits') && DB::table('limits')->where('is_active', true)->where('rate', '<', static::LEAST_LIMIT)
            ->where(static fn($query) => $query->where('type', 'instance')
                ->orWhere(static fn($query) => $query->where('type', 'instance.role')->where('role_id', $roleId))
                ->orWhere(static fn($query) => $query->whereIn('type', ['instance.service', 'instance.service.endpoint'])->whereIn('service_id', $serviceIds)))
            ->exists();
    }

    /** @return list<array{calls: int, per: string}> rate limits all callers of the role share */
    protected static function limits(int $roleId): array
    {
        if (!$roleId || !Schema::hasTable('limits')) {
            return [];
        }

        return DB::table('limits')->where('type', 'instance.role')->where('role_id', $roleId)->where('is_active', true)->orderBy('period')
            ->get(['rate', 'period'])->map(static fn($row) => ['calls' => (int)$row->rate, 'per' => Draft::PERIODS[(int)$row->period] ?? (string)$row->period])->all();
    }
}
