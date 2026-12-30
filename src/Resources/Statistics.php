<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Exceptions\ServiceUnavailableException;
use DreamFactory\Core\Resources\BaseRestResource;
use DreamFactory\Core\Statistics\Config as StatConfig;
use DreamFactory\Core\Statistics\Sql as StatSql;
use DreamFactory\Core\Statistics\Statistics as Stats;

/**
 * Request statistics for administrators and licence reports (read only).
 *
 * GET system/statistics                  summary: today, the last 7 days, month to date, integrity
 * GET system/statistics/daily            rows of a view per day, optionally grouped
 * GET system/statistics/hourly           hourly totals of one day
 * GET system/statistics/snapshot         the inventory document and the day facts of one day
 * GET system/statistics/report           the report document of closed days (same as df:stats export)
 * GET system/statistics/integrity        verification result, journal and the state of the licence report and the
 *                                        interim report
 * GET system/statistics/nodes            the nodes that recorded requests
 *
 * Admin accounts only. A restricted admin also needs `statistics/*` on the system service in its role. A role grant
 * alone, for a non-admin user or an API key, is refused. Every read first stores the requests buffered on this node
 * and brings the daily records up to date (bounded to about two seconds).
 */
class Statistics extends BaseRestResource
{
    /** Time allowed for bringing the numbers up to date before a read, in milliseconds. */
    const REFRESH_BUDGET_MS = 2000;

    /** Longest period of one read, in days. */
    const MAX_SPAN_DAYS = 400;

    /** Days covered by `daily` when `from` is not given. */
    const DEFAULT_DAYS = 7;

    const ENDPOINTS = ['daily', 'hourly', 'snapshot', 'report', 'integrity', 'nodes'];

    /**
     * True when df-core provides everything this resource uses (an older or newer df-core may not: the resource is
     * then not offered).
     */
    public static function supported(): bool
    {
        try {
            foreach ([Stats::class => ['refresh', 'summary', 'daily', 'hourly', 'snapshot', 'report', 'integrity',
                                       'nodes'],
                      StatSql::class => ['ready', 'purge'], StatConfig::class => ['enabled']] as $class => $methods) {
                if (!class_exists($class)) {
                    return false;
                }
                foreach ($methods as $m) {
                    if (!method_exists($class, $m)) {
                        return false;
                    }
                }
            }

            return defined(Stats::class . '::VIEWS') && defined(Stats::class . '::GROUP_BY');
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected static function getResourceIdentifier()
    {
        return 'name';
    }

    /**
     * The role check has already run in AccessCheck and decides for a restricted admin. It would also pass any role
     * that grants the system service, so require an admin account here.
     */
    protected function requireAdmin()
    {
        if (!boolval(session('user.is_sys_admin'))) {
            throw new ForbiddenException('Request statistics are limited to administrators.');
        }
    }

    protected function handleGET()
    {
        $this->requireAdmin();
        $endpoint = strtolower(trim((string)$this->resource, '/'));
        if ($endpoint !== '' && (!in_array($endpoint, static::ENDPOINTS, true) || !empty($this->resourceId))) {
            throw new NotFoundException("Statistics resource '{$this->resourcePath}' not found.");
        }

        // validate before doing any work
        $read = match ($endpoint) {
            ''          => $this->summaryReader(),
            'daily'     => $this->dailyReader(),
            'hourly'    => $this->hourlyReader(),
            'snapshot'  => $this->snapshotReader(),
            'report'    => $this->reportReader(),
            'integrity' => fn() => Stats::integrity(),
            'nodes'     => fn() => [static::wrapper() => Stats::nodes()],
        };

        $this->requireTables();
        Stats::refresh(static::REFRESH_BUDGET_MS);

        try {
            return $read();
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestException($e->getMessage());
        }
    }

    protected function summaryReader(): callable
    {
        return fn() => ['enabled' => StatConfig::enabled()] + Stats::summary();
    }

    protected function dailyReader(): callable
    {
        [$from, $to] = $this->period(static::DEFAULT_DAYS);
        $view = (string)$this->request->getParameter('view', 'requests');
        if (!in_array($view, Stats::VIEWS, true)) {
            throw new BadRequestException("Invalid view '$view'. Use one of: " . implode(', ', Stats::VIEWS) . '.');
        }
        $groupBy = $this->groupBy();

        return fn() => [
            static::wrapper() => Stats::daily($from, $to, $view, $groupBy),
            'meta'            => [
                'from'     => static::formatDay($from),
                'to'       => static::formatDay($to),
                'view'     => $view,
                'group_by' => $groupBy,
            ],
        ];
    }

    protected function hourlyReader(): callable
    {
        $day = $this->dayParameter('day') ?? static::today();

        return fn() => [static::wrapper() => Stats::hourly($day), 'meta' => ['day' => static::formatDay($day)]];
    }

    protected function snapshotReader(): callable
    {
        $day = $this->dayParameter('day') ?? static::today();

        return function () use ($day) {
            $doc = Stats::snapshot($day);
            if ($doc === null) {
                throw new NotFoundException('No inventory snapshot or day facts for ' . static::formatDay($day) . '.');
            }

            return $doc;
        };
    }

    protected function reportReader(): callable
    {
        if ($this->request->getParameter('from') !== null || $this->request->getParameter('to') !== null) {
            if ($this->request->getParameter('month') !== null) {
                throw new BadRequestException('Use either month or from and to.');
            }
            [$from, $to] = $this->period(1);
        } else {
            [$from, $to] = static::monthRange((string)$this->request->getParameter('month',
                gmdate('Y-m', gmmktime(0, 0, 0, (int)gmdate('n') - 1, 1, (int)gmdate('Y')))));
        }

        return fn() => Stats::report($from, $to);
    }

    /** [from, to] from the `from`/`to` parameters; defaults: to = today, from = $days days ending on to. */
    protected function period(int $days): array
    {
        $to = $this->dayParameter('to') ?? static::today();
        $from = $this->dayParameter('from') ?? static::dayOf(static::timeOf($to) - ($days - 1) * 86400);
        if ($from > $to) {
            throw new BadRequestException('from must not be after to.');
        }
        if (static::timeOf($to) - static::timeOf($from) >= static::MAX_SPAN_DAYS * 86400) {
            throw new BadRequestException('A period covers at most ' . static::MAX_SPAN_DAYS . ' days.');
        }

        return [$from, $to];
    }

    /** The day of a `YYYY-MM-DD` parameter as an integer YYYYMMDD, or null when the parameter is absent. */
    protected function dayParameter(string $name): ?int
    {
        $v = $this->request->getParameter($name);
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $v, $m) ||
            !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
            throw new BadRequestException("Invalid $name. Use YYYY-MM-DD.");
        }

        return (int)($m[1] . $m[2] . $m[3]);
    }

    protected function groupBy(): array
    {
        $v = $this->request->getParameter('group_by');
        if ($v === null || $v === '') {
            return [];
        }
        if (is_string($v)) {
            $v = explode(',', $v);
        }
        if (!is_array($v)) {
            throw new BadRequestException('Invalid group_by.');
        }
        $out = [];
        foreach ($v as $g) {
            $g = is_string($g) ? strtolower(trim($g)) : '';
            if ($g === '') {
                continue;
            }
            if (!in_array($g, Stats::GROUP_BY, true)) {
                throw new BadRequestException("Invalid group_by '$g'. Use any of: " . implode(', ', Stats::GROUP_BY) .
                    '.');
            }
            $out[$g] = $g;
        }

        return array_values($out);
    }

    /** [first day, last day] of a `YYYY-MM` month. */
    protected static function monthRange(string $month): array
    {
        if (!preg_match('/^(\d{4})-(\d{2})$/', $month, $m) || (int)$m[2] < 1 || (int)$m[2] > 12) {
            throw new BadRequestException('Invalid month. Use YYYY-MM.');
        }
        $ym = (int)($m[1] . $m[2]);
        $last = (int)gmdate('t', gmmktime(0, 0, 0, (int)$m[2], 1, (int)$m[1]));

        return [$ym * 100 + 1, $ym * 100 + $last];
    }

    /** Fails with 503 when the statistics tables have not been created (migration not run yet). */
    protected function requireTables(): void
    {
        try {
            $ready = StatSql::ready();
        } catch (\Throwable $e) {
            $ready = false;
        } finally {
            StatSql::purge();
        }
        if (!$ready) {
            throw new ServiceUnavailableException('Request statistics are not available yet: their tables are ' .
                'missing or the database cannot be reached. Run "php artisan df:stats install" to create the tables; ' .
                '"php artisan df:stats status" shows the details.');
        }
    }

    /** A list constant of the df-core statistics facade, or [] when this df-core does not have it. */
    protected static function listOf(string $name): array
    {
        $c = Stats::class . '::' . $name;

        return defined($c) && is_array(constant($c)) ? constant($c) : [];
    }

    protected static function wrapper(): string
    {
        return (string)config('df.resources_wrapper', 'resource');
    }

    protected static function today(): int
    {
        return (int)gmdate('Ymd');
    }

    protected static function timeOf(int $day): int
    {
        return gmmktime(0, 0, 0, intdiv($day, 100) % 100, $day % 100, intdiv($day, 10000));
    }

    protected static function dayOf(int $time): int
    {
        return (int)gmdate('Ymd', $time);
    }

    protected static function formatDay(int $day): string
    {
        return sprintf('%04d-%02d-%02d', intdiv($day, 10000), intdiv($day, 100) % 100, $day % 100);
    }

    /** API docs of this resource; empty when they cannot be built (the other system docs are not affected). */
    protected function getApiDocPaths()
    {
        try {
            return $this->apiDocPaths();
        } catch (\Throwable $e) {
            return [];
        }
    }

    protected function apiDocPaths(): array
    {
        $capitalized = camelize($this->getServiceName());
        $path = '/' . strtolower($this->name);
        $access = 'Admin accounts only; a restricted admin also needs `statistics/*` access on the system service. ' .
            'The requests buffered on this node are stored and the daily records brought up to date first.';
        $day = fn(string $name, string $description) => [
            'name'        => $name,
            'in'          => 'query',
            'description' => $description,
            'schema'      => ['type' => 'string', 'format' => 'date'],
        ];
        $ok = fn(string $description) => [
            '200' => [
                'description' => $description,
                'content'     => ['application/json' => ['schema' => ['type' => 'object']]],
            ],
        ];

        return [
            $path                => [
                'get' => [
                    'summary'     => 'Retrieve a summary of request statistics.',
                    'description' => 'Requests, calls, failed and internal calls for today, the last 7 days and ' .
                        'the month to date (UTC days), with the integrity status, the previous month\'s ' .
                        'attestation line and the declared environment of each node seen in the last 24 hours ' .
                        '(environments: this node\'s DF_STATS_ENVIRONMENT, the combined value, the nodes and ' .
                        'warnings such as nodes that disagree or a restored, moved or copied system database). ' .
                        $access,
                    'operationId' => 'get' . $capitalized . 'Statistics',
                    'responses'   => $ok('Summary'),
                ],
            ],
            $path . '/daily'     => [
                'get' => [
                    'summary'     => 'Retrieve daily request statistics.',
                    'description' => 'Values of one view per UTC day, optionally grouped by dimensions. Local ' .
                        'service names are included. ' . $access,
                    'operationId' => 'get' . $capitalized . 'StatisticsDaily',
                    'parameters'  => [
                        $day('from', 'First day (YYYY-MM-DD). Default: six days before to.'),
                        $day('to', 'Last day (YYYY-MM-DD). Default: today. A period covers at most ' .
                            static::MAX_SPAN_DAYS . ' days.'),
                        [
                            'name'        => 'view',
                            'in'          => 'query',
                            'description' => 'What to count.',
                            'schema'      => ['type' => 'string', 'enum' => static::listOf('VIEWS'), 'default' => 'requests'],
                        ],
                        [
                            'name'        => 'group_by',
                            'in'          => 'query',
                            'description' => 'Comma-separated dimensions to group by.',
                            'style'       => 'form',
                            'explode'     => false,
                            'schema'      => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => static::listOf('GROUP_BY')]],
                        ],
                    ],
                    'responses'   => $ok('Rows of the view per day, with the period in meta.'),
                ],
            ],
            $path . '/hourly'    => [
                'get' => [
                    'summary'     => 'Retrieve hourly request statistics for one day.',
                    'description' => 'Hourly totals of one UTC day (kept 35 days). ' . $access,
                    'operationId' => 'get' . $capitalized . 'StatisticsHourly',
                    'parameters'  => [$day('day', 'Day (YYYY-MM-DD). Default: today.')],
                    'responses'   => $ok('Hourly totals.'),
                ],
            ],
            $path . '/snapshot'  => [
                'get' => [
                    'summary'     => 'Retrieve the inventory snapshot and day facts of one day.',
                    'description' => 'The inventory recorded at the start of the day and the facts computed when ' .
                        'the day was closed (including the environment classes of the day\'s nodes, entries per ' .
                        'keyed node id, request classes and capacity). ' . $access,
                    'operationId' => 'get' . $capitalized . 'StatisticsSnapshot',
                    'parameters'  => [$day('day', 'Day (YYYY-MM-DD). Default: today.')],
                    'responses'   => $ok('Inventory and day facts.') +
                        ['404' => ['description' => 'Nothing recorded for that day.']],
                ],
            ],
            $path . '/report'    => [
                'get' => [
                    'summary'     => 'Retrieve the licence report of closed days.',
                    'description' => 'The same document as `php artisan df:stats export`: closed days with their ' .
                        'digests and chain heads, a summary and the integrity block. Counts only; no request ' .
                        'data. ' . $access,
                    'operationId' => 'get' . $capitalized . 'StatisticsReport',
                    'parameters'  => [
                        [
                            'name'        => 'month',
                            'in'          => 'query',
                            'description' => 'Month (YYYY-MM). Default: the previous month.',
                            'schema'      => ['type' => 'string', 'pattern' => '^\d{4}-\d{2}$'],
                        ],
                        $day('from', 'Instead of month: first day (YYYY-MM-DD).'),
                        $day('to', 'Instead of month: last day (YYYY-MM-DD).'),
                    ],
                    'responses'   => $ok('Report document.'),
                ],
            ],
            $path . '/integrity' => [
                'get' => [
                    'summary'     => 'Retrieve the integrity status of request statistics.',
                    'description' => 'Verification of the daily records against their chain and journal, the ' .
                        'journal status, the state of the licence report sent to DreamFactory after each day closes ' .
                        '(checkin: last day sent, last failure, next attempt), the state of the interim report with ' .
                        'the running totals of the open days (interim: interval, last sent, next attempt, last ' .
                        'failure, and why runs started by requests left it to the scheduled run) and the ' .
                        'attestation lines. ' . $access,
                    'operationId' => 'get' . $capitalized . 'StatisticsIntegrity',
                    'responses'   => $ok('Integrity status.'),
                ],
            ],
            $path . '/nodes'     => [
                'get' => [
                    'summary'     => 'Retrieve the nodes that recorded requests.',
                    'description' => 'One row per node (local host names included), with its environment facts ' .
                        '(env: the declared environment and classes of its settings; null until the node has ' .
                        'computed them). ' . $access,
                    'operationId' => 'get' . $capitalized . 'StatisticsNodes',
                    'responses'   => $ok('Nodes.'),
                ],
            ],
        ];
    }
}
