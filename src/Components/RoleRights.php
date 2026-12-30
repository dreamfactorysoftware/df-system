<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Enums\DbLogicalOperators;
use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\VerbsMask;
use Illuminate\Support\Facades\DB;

/**
 * What a role allows, worked out from its lines (role_service_access) without a session: for a stored role as well as
 * for one that is only planned.
 *
 * It decides as Session::getServicePermissions() does for a call: lines for exactly the component; else the wildcards
 * that fit it, added up, "*" among them; else, for the API as such, "*"; else the lines for every API. A line of a
 * higher rank decides alone, also when it allows nothing. Row conditions limit rows and take away no right; filters()
 * has them as Session::getServiceFilters() does.
 *
 * Whether the role is switched on is not a part of it.
 */
final class RoleRights
{
    const READ = 'r';
    const CREATE = 'c';
    const CHANGE = 'u';
    const DELETE = 'd';

    /** Verbs a letter stands for. */
    const LETTERS = [
        self::READ   => VerbsMask::GET_MASK,
        self::CREATE => VerbsMask::POST_MASK,
        self::CHANGE => VerbsMask::PUT_MASK | VerbsMask::PATCH_MASK,
        self::DELETE => VerbsMask::DELETE_MASK,
    ];

    const VERBS = [VerbsMask::GET_MASK, VerbsMask::POST_MASK, VerbsMask::PUT_MASK, VerbsMask::PATCH_MASK, VerbsMask::DELETE_MASK];

    /** Ids asked for in one query. SQL Server takes 2100 values. */
    private const CHUNK = 1000;

    /** @var array<int, list<array>> lines by the id of their API, 0 for every API */
    private array $lines = [];

    /** @var array<string, array> index() by API and kind of caller */
    private array $index = [];

    private ?string $digest = null;

    private function __construct()
    {
    }

    /**
     * @param iterable $rows arrays or objects with service_id (null: every API), component, verb_mask or `can` ("rcu"),
     *                       requestor_mask (default: calls from outside only), filters (list or JSON) and filter_op
     */
    public static function of(iterable $rows): self
    {
        $rights = new self();
        foreach ($rows as $row) {
            $row = (array)$row;
            $filters = $row['filters'] ?? null;
            $filters = is_string($filters) ? json_decode($filters, true) : $filters;
            $service = isset($row['service_id']) ? (int)$row['service_id'] : 0;
            $rights->lines[$service][] = [
                'service_id' => $service ?: null,
                'component'  => trim((string)($row['component'] ?? ''), '/'), // as Role::getCachedInfo() has it
                'verbs'      => isset($row['can']) && !isset($row['verb_mask']) ? self::mask((string)$row['can']) : (int)($row['verb_mask'] ?? 0),
                'requestors' => (int)($row['requestor_mask'] ?? ServiceRequestorTypes::API),
                'filters'    => is_array($filters) ? $filters : [],
                'filter_op'  => (string)($row['filter_op'] ?? '') ?: DbLogicalOperators::AND_STR,
            ];
        }

        return $rights;
    }

    /**
     * The rights of stored roles, read with one query.
     *
     * @param int[]|null $ids null: all roles
     *
     * @return array<int, self> by id, also for roles without lines; none for ids without a role
     */
    public static function ofRoles(?array $ids = null): array
    {
        $rows = $found = [];
        foreach ($ids === null ? [null] : array_chunk(array_values(array_unique(array_map('intval', $ids))), self::CHUNK) as $some) {
            $lines = DB::table('role')->leftJoin('role_service_access as a', 'a.role_id', '=', 'role.id')
                ->when($some !== null, static fn($query) => $query->whereIn('role.id', $some))
                ->orderBy('a.id')
                ->get(['role.id as role', 'a.id', 'a.service_id', 'a.component', 'a.verb_mask', 'a.requestor_mask', 'a.filters', 'a.filter_op']);
            foreach ($lines as $line) {
                $rows[(int)$line->role] ??= [];
                if ($line->id !== null) {
                    $rows[(int)$line->role][] = $line;
                }
            }
        }
        ksort($rows);
        foreach ($rows as $id => $lines) {
            $found[$id] = self::of($lines);
        }

        return $found;
    }

    /**
     * What calls may do: "rcud" or less, "" for nothing.
     *
     * @param string $component "_table/claim"; "" for the API as such
     */
    public function can(int $serviceId, string $component = '', int $requestor = ServiceRequestorTypes::API): string
    {
        return self::letters($this->allowed($serviceId, $component, $requestor));
    }

    /** What calls may do with a table: as a list, or with one record by its number. */
    public function onTable(int $serviceId, string $table, int $requestor = ServiceRequestorTypes::API): string
    {
        return self::letters($this->allowed($serviceId, "_table/$table", $requestor) | $this->allowed($serviceId, "_table/$table/1", $requestor));
    }

    /** The same as a verb mask. */
    public function allowed(int $serviceId, string $component = '', int $requestor = ServiceRequestorTypes::API): int
    {
        $component = self::without(ltrim($component, '/'));
        ['exact' => $exact, 'wild' => $wild, 'star' => $star, 'all' => $all, 'all_exact' => $allExact] = $this->index($serviceId, $requestor);
        if (empty($component)) {
            return $exact[''] ?? $star ?? ($all === null && $allExact === null ? 0 : (int)$all | (int)$allExact);
        }
        $name = strtolower($component);
        if (isset($exact[$name])) {
            return $exact[$name];
        }
        $mask = $star;
        foreach ($wild as $start => $verbs) {
            if (strncmp("$name/", (string)$start, strlen((string)$start)) === 0) {
                $mask = (int)$mask | $verbs;
            }
        }
        // "_table/{table_name}" asks for every table: lines about one of them count
        if (str_contains($component, '{') && str_contains($component, '}')) {
            $pattern = self::pattern($component);
            foreach ($this->lines[$serviceId] ?? [] as $line) {
                if (($line['requestors'] & $requestor) && @preg_match($pattern, $line['component'])) {
                    $mask = (int)$mask | $line['verbs'];
                }
            }
        }

        return $mask ?? $all ?? 0;
    }

    /** What some line of the role allows somewhere in an API; for one that is shown as a whole. */
    public function somewhere(int $serviceId, int $requestor = ServiceRequestorTypes::API): string
    {
        $index = $this->index($serviceId, $requestor);
        // "*" of the API itself is asked before the lines for every API
        $mask = $index['star'] ?? (int)$index['all'] | (int)$index['all_exact'];
        foreach ([...array_values($index['exact']), ...array_values($index['wild'])] as $verbs) {
            $mask |= $verbs;
        }

        return self::letters($mask);
    }

    /** Whether row conditions hold for something the role may do with the component. */
    public function filtered(int $serviceId, string $component, int $requestor = ServiceRequestorTypes::API): bool
    {
        if (!array_filter(array_column($this->lines[$serviceId] ?? [], 'filters'))) {
            return false;
        }
        $allowed = $this->allowed($serviceId, $component, $requestor);
        foreach (self::VERBS as $verb) {
            if (($allowed & $verb) && $this->filters($serviceId, $component, $verb, $requestor) !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * The row conditions of one verb: those of the last line of the highest rank that allows it.
     *
     * @return array{filters: array, filter_op: string}|null
     */
    public function filters(int $serviceId, string $component, int $verb = VerbsMask::GET_MASK, int $requestor = ServiceRequestorTypes::API): ?array
    {
        $component = self::without($component);
        $pattern = str_contains($component, '{') && str_contains($component, '}') ? self::pattern($component) : null;
        $found = [];
        foreach ($this->lines[$serviceId] ?? [] as $line) {
            if (!($line['requestors'] & $requestor) || !($line['verbs'] & $verb)) {
                continue;
            }
            $given = $line['component'];
            $star = strpos($given, '*');
            if (empty($component)) {
                $rank = empty($given) ? 0 : ($given === '*' ? 2 : null);
            } else {
                $rank = match (true) {
                    strcasecmp($component, $given) === 0 => 0,
                    $star !== false && strcasecmp(substr("$component/", 0, $star) . '*', $given) === 0,
                    $pattern !== null && @preg_match($pattern, $given) === 1 => 1,
                    default => null,
                };
            }
            if ($rank !== null) {
                $found[$rank] = $line;
            }
        }
        ksort($found);
        $line = reset($found);

        return $line && $line['filters'] ? ['filters' => $line['filters'], 'filter_op' => $line['filter_op']] : null;
    }

    /** @return int[] ids of the APIs that have lines of their own */
    public function services(): array
    {
        return array_values(array_filter(array_keys($this->lines)));
    }

    /**
     * The lines, for an API (0: those for every API) or all.
     *
     * @return list<array{service_id: ?int, component: string, verbs: int, requestors: int, filters: array, filter_op: string}>
     */
    public function lines(?int $serviceId = null): array
    {
        return $serviceId === null ? array_merge([], ...array_values($this->lines)) : $this->lines[$serviceId] ?? [];
    }

    /**
     * Short text that is the same for roles with the same rights, in whatever order and however often their lines are
     * written. 16 signs.
     */
    public function digest(): string
    {
        if ($this->digest !== null) {
            return $this->digest;
        }
        $rights = $conditions = [];
        foreach ($this->lines() as $line) {
            foreach ([ServiceRequestorTypes::API, ServiceRequestorTypes::SCRIPT, ServiceRequestorTypes::AGENT] as $requestor) {
                if ($line['requestors'] & $requestor) {
                    $of = json_encode([(int)$line['service_id'], $requestor, strtolower($line['component'])]);
                    $rights[$of] = ($rights[$of] ?? 0) | $line['verbs'];
                    // of several lines for the same the last one with a verb has the say about rows
                    $conditions[$of][] = [$line['verbs'], $line['filters'], $line['filters'] ? strtoupper($line['filter_op']) : ''];
                }
            }
        }
        $conditions = array_filter($conditions, static fn(array $of) => (bool)array_filter(array_column($of, 1)));
        ksort($rights, SORT_STRING);
        ksort($conditions, SORT_STRING);

        return $this->digest = substr(hash('sha256', json_encode([$rights, $conditions], JSON_PARTIAL_OUTPUT_ON_ERROR)), 0, 16);
    }

    /** "rcu" for a verb mask. */
    public static function letters(int $mask): string
    {
        return implode('', array_keys(array_filter(self::LETTERS, static fn(int $verbs) => ($mask & $verbs) !== 0)));
    }

    /** The verb mask for "rcu". Other signs stand for nothing. */
    public static function mask(string $letters): int
    {
        return array_reduce(str_split($letters), static fn(int $mask, string $letter) => $mask | (self::LETTERS[$letter] ?? 0), 0);
    }

    /** The lines for one API, ordered by how they are looked for. Verbs are added up; null: there is no such line. */
    private function index(int $serviceId, int $requestor): array
    {
        $key = "$serviceId|$requestor";
        if (isset($this->index[$key])) {
            return $this->index[$key];
        }
        $index = ['exact' => [], 'wild' => [], 'star' => null, 'all' => null, 'all_exact' => null];
        foreach ($this->lines[$serviceId] ?? [] as $line) {
            if (!($line['requestors'] & $requestor)) {
                continue;
            }
            $name = strtolower($line['component']);
            if ($name === '*') {
                $index['star'] = (int)$index['star'] | $line['verbs'];
                continue;
            }
            $name = empty($name) ? '' : $name;
            $index['exact'][$name] = ($index['exact'][$name] ?? 0) | $line['verbs'];
            // only a star at the end stands for anything
            if (strpos($name, '*') === strlen($name) - 1 && $name !== '') {
                $start = substr($name, 0, -1);
                $index['wild'][$start] = ($index['wild'][$start] ?? 0) | $line['verbs'];
            }
        }
        foreach ($this->lines[0] ?? [] as $line) {
            if ($line['requestors'] & $requestor) {
                if ($line['component'] === '*') {
                    $index['all'] = (int)$index['all'] | $line['verbs'];
                } elseif (empty($line['component'])) {
                    $index['all_exact'] = (int)$index['all_exact'] | $line['verbs'];
                }
            }
        }

        return $this->index[$key] = $index;
    }

    /** "_proc/total(5)" is about "_proc/total". */
    private static function without(string $component): string
    {
        $start = strpos($component, '(');
        $end = strpos($component, ')');

        return $start === false || $end === false ? $component : substr_replace($component, '', $start, $end - $start + 1);
    }

    private static function pattern(string $component): string
    {
        $start = (int)strpos($component, '{');
        $pattern = '^' . substr_replace($component, '[a-zA-Z0-9_]{1,}$', $start, (int)strpos($component, '}') - $start + 1);

        return '/' . str_replace('/', '\/', $pattern) . '/';
    }
}
