<?php

namespace DreamFactory\Core\System\Components;

/**
 * What one role may do with the tables of one API. Tables no line of the role is about share one answer, so the work
 * grows with the lines of the role and not with the number of tables.
 *
 * What a role may do with a table is what it may do with the list of its records or with a single one: a line can
 * allow `_table/claim/*` without `_table/claim`, and the other way round.
 */
final class ApiRights
{
    private const TABLE = '_table/';

    /** Stands for every table, and every record, that is not named. */
    private const ANY = "\0";

    /** What the role allows for tables that no line names. */
    public readonly string $all;
    private bool $allFiltered;

    /** @var array<string, array{0: string, 1: bool}> letters and row conditions by table, for the tables that lines name */
    private array $named = [];

    /** @param array<string, string> $tables names of the tables, by the name in small letters */
    public function __construct(RoleRights $rights, int $serviceId, private array $tables, ?array $odd = null)
    {
        $about = array_fill_keys($odd ?? self::odd($tables), true);
        $filtered = false;
        foreach ($rights->lines($serviceId) as $line) {
            $name = strtolower($line['component']);
            $filtered = $filtered || $line['filters'];
            if (!str_starts_with($name, self::TABLE)) {
                continue;
            }
            $name = substr($name, strlen(self::TABLE));
            $star = strpos($name, '*');
            $start = $star === false ? $name : substr($name, 0, $star);
            if ($star === false || str_ends_with($start, '/')) {
                $start = $star === false ? $start : substr($start, 0, -1);
                if (isset($tables[$start])) {
                    $about[$start] = true;
                }
            } elseif ($start !== '') {
                foreach ($tables as $table => $x) {
                    if (str_starts_with((string)$table, $start)) {
                        $about[$table] = true;
                    }
                }
            }
        }
        $one = static fn(string $table) => [
            $can = self::letters($rights, $serviceId, $table),
            $filtered && $can !== '' && self::hasConditions($rights, $serviceId, $table),
        ];
        [$this->all, $this->allFiltered] = $one(self::ANY);
        foreach ($about as $table => $x) {
            $this->named[$table] = $one((string)$table);
        }
    }

    /** What a role may do with a table: "rcu". */
    public static function letters(RoleRights $rights, int $serviceId, string $table): string
    {
        return RoleRights::letters($rights->allowed($serviceId, self::TABLE . $table) | $rights->allowed($serviceId, self::TABLE . $table . '/' . self::ANY));
    }

    /** Whether conditions limit the rows of a table for something the role may do with it. */
    public static function hasConditions(RoleRights $rights, int $serviceId, string $table): bool
    {
        return $rights->filtered($serviceId, self::TABLE . $table) || $rights->filtered($serviceId, self::TABLE . $table . '/' . self::ANY);
    }

    /**
     * Tables whose name has a sign that means something else in an address: they are looked at one by one.
     *
     * @return string[]
     */
    public static function odd(array $tables): array
    {
        return array_values(array_filter(array_map('strval', array_keys($tables)), static fn(string $name) => strpbrk($name, '/(){}*') !== false || $name === '0'));
    }

    /**
     * The tables the lines of some roles name, for an API whose tables are not known.
     *
     * @param array[] $lines
     *
     * @return array<string, string> by the name in small letters
     */
    public static function namedIn(array $lines): array
    {
        $names = [];
        foreach ($lines as $line) {
            if (preg_match('~^_table/([^/*(]+)(/|$)~i', $line['component'], $m)) {
                $names[strtolower($m[1])] ??= $m[1];
            }
        }

        return $names;
    }

    /** "rcu" for a table, by its name in small letters. */
    public function can(string $table): string
    {
        return ($this->named[$table] ?? [$this->all])[0];
    }

    public function filtered(string $table): bool
    {
        return ($this->named[$table] ?? [1 => $this->allFiltered])[1];
    }

    /** @return array{r: int, c: int, u: int, d: int, filtered: int} number of tables for each */
    public function sums(): array
    {
        $rest = count($this->tables) - count($this->named);
        $sums = [];
        foreach (array_keys(RoleRights::LETTERS) as $letter) {
            $sums[$letter] = str_contains($this->all, $letter) ? $rest : 0;
        }
        $sums['filtered'] = $this->allFiltered ? $rest : 0;
        foreach ($this->named as [$can, $filtered]) {
            foreach ($can === '' ? [] : str_split($can) as $letter) {
                $sums[$letter]++;
            }
            $sums['filtered'] += $filtered ? 1 : 0;
        }

        return $sums;
    }
}
