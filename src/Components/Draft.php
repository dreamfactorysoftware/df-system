<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Exceptions\RestException;

/**
 * A planned change of roles, keys, limits and data, as system/rule_draft takes it. Only its form is checked here; what it
 * means on this server is worked out by DraftCheck, and DraftApply makes it so.
 *
 * Roles and keys have a name within the draft, `ref`, so that what is made in it can be used in it.
 */
final class Draft
{
    /** Periods of a rate limit, by the number that is stored (df-limits). */
    const PERIODS = ['minute', 'hour', 'day', '7-day', '30-day'];

    const MOST_ROLES = 20;
    const MOST_KEYS = 50;
    const MOST_LIMITS = 50;
    /** A line for each table of a large database, twice for an AI agent. */
    const MOST_LINES = 5000;
    const MOST_DATA = 5000;
    const MOST_LOOK = 50;
    const MOST_FOR = 100;

    const NAME_LENGTH = 64;
    const WHY_LENGTH = 200;

    public string $name = '';

    /**
     * @var array<string, array{ref: string, id: ?int, name: ?string, description: ?string, based_on: ?string, remove: string[],
     *      access: list<array{service: ?string, component: string, can: string, filters: ?array, filter_op: ?string, requestor_mask: ?int}>}>
     */
    public array $roles = [];

    /** @var array<string, array{ref: string, id: ?int, name: ?string, role: ?string}> with contact_id where it is to be set */
    public array $keys = [];

    /** @var list<array{role: string, calls: int, per: string}> */
    public array $limits = [];

    /** @var list<array{role: string, service: string, table: string, column: string, gets: string, why: ?string, until: ?string}> with `ai` where it is for AI sessions of the role as well */
    public array $data = [];

    /** @var list<array{role: string, service: string, table: string}> tables whose columns the answer of a check lists, though nothing changes there */
    public array $look = [];

    /** @var string[] whom the draft is for, as callers are named in the answer of a check: everybody else who gets something different is in `others` */
    public array $for = [];

    /** @throws RestException 400 with the place in `context.at` */
    public static function of($body): self
    {
        $draft = new self();
        if (!is_array($body)) {
            throw self::wrong('', 'Send a draft: roles, keys, limits and data.');
        }
        $draft->name = self::text($body['name'] ?? null, 'name', 200) ?? '';
        foreach (self::listOf($body, 'roles', self::MOST_ROLES) as $i => $one) {
            $draft->role($one, "roles[$i]");
        }
        foreach (self::listOf($body, 'keys', self::MOST_KEYS) as $i => $one) {
            $draft->key($one, "keys[$i]");
        }
        foreach (self::listOf($body, 'limits', self::MOST_LIMITS) as $i => $one) {
            $at = "limits[$i]";
            $calls = $one['calls'] ?? null;
            if (!is_int($calls) || $calls < 1 || $calls > 2147483647) {
                throw self::wrong("$at.calls", 'calls is a number from 1.');
            }
            if (!in_array($one['per'] ?? null, self::PERIODS, true)) {
                throw self::wrong("$at.per", 'per is one of: ' . implode(', ', self::PERIODS) . '.');
            }
            $role = $draft->known($one, $at);
            if (isset($draft->limits["$role {$one['per']}"])) {
                throw self::wrong($at, 'A role has one limit for each period.');
            }
            $draft->limits["$role {$one['per']}"] = ['role' => $role, 'calls' => $calls, 'per' => $one['per']];
        }
        $draft->limits = array_values($draft->limits);
        foreach (self::listOf($body, 'data', self::MOST_DATA) as $i => $one) {
            $draft->data($one, "data[$i]");
        }
        $draft->data = array_values($draft->data);
        foreach (self::listOf($body, 'look', self::MOST_LOOK) as $i => $one) {
            $draft->look[] = [
                'role'    => $draft->known($one, "look[$i]"),
                'service' => self::text($one['service'] ?? null, "look[$i].service", 255, true),
                'table'   => self::text($one['table'] ?? null, "look[$i].table", 255, true),
            ];
        }
        $for = $body['for'] ?? [];
        if (!is_array($for) || !array_is_list($for) || count($for) > self::MOST_FOR
            || array_filter($for, static fn($caller) => !is_string($caller) || preg_match('/^[a-z_]+(:[A-Za-z0-9_]+)+$/D', $caller) !== 1)) {
            throw self::wrong('for', 'for is a list of callers such as key:13.');
        }
        $draft->for = $for;
        if (!$draft->roles && !$draft->keys) {
            throw self::wrong('', 'There is nothing in this draft.');
        }

        return $draft;
    }

    /** The draft as other packages get it (Contracts\RulePart). */
    public function toArray(): array
    {
        return ['name' => $this->name, 'roles' => array_values($this->roles), 'keys' => array_values($this->keys), 'limits' => $this->limits, 'data' => $this->data, 'look' => $this->look];
    }

    /** What it is for, in the words of the person, for the change log. */
    public function note(): ?string
    {
        $why = array_values(array_unique(array_filter(array_column($this->data, 'why'))));
        $note = implode(': ', array_filter([$this->name, implode('; ', $why)]));

        return $note === '' ? null : $note;
    }

    private function role(array $one, string $at): void
    {
        $ref = self::ref($one, $at, $this->roles);
        $id = self::id($one, 'id', $at);
        $access = [];
        $seen = [];
        foreach (self::listOf($one, 'access', self::MOST_LINES, "$at.") as $i => $line) {
            $there = "$at.access[$i]";
            $service = $line['service'] ?? null;
            $component = $line['component'] ?? '';
            if (!array_key_exists('service', $line) || !($service === null || (is_string($service) && $service !== ''))) {
                throw self::wrong("$there.service", 'service is the name of an API, or null for every API.');
            }
            if (!is_string($component) || strlen($component) > 255) {
                throw self::wrong("$there.component", 'component is text such as _table/claim/*.');
            }
            // Nothing at all arrives as null: the framework makes empty text null.
            $can = array_key_exists('can', $line) ? $line['can'] ?? '' : null;
            if (!is_string($can) || preg_match('/^[rcud]{0,4}$/D', $can) !== 1) {
                throw self::wrong("$there.can", 'can has the letters r, c, u and d, or none of them.');
            }
            $filters = $line['filters'] ?? null;
            if ($filters !== null && (!is_array($filters) || !array_is_list($filters) || array_filter($filters, static fn($filter) => !is_array($filter)))) {
                throw self::wrong("$there.filters", 'filters is a list of row conditions as a role has them.');
            }
            $op = $line['filter_op'] ?? null;
            if ($op !== null && !in_array($op = strtoupper((string)(is_string($op) ? $op : '')), ['AND', 'OR'], true)) {
                throw self::wrong("$there.filter_op", 'filter_op is AND or OR.');
            }
            $from = $line['requestor_mask'] ?? null;
            if ($from !== null && (!is_int($from) || $from < 1 || $from > 7)) {
                throw self::wrong("$there.requestor_mask", 'requestor_mask is a number as a role has it.');
            }
            $same = json_encode([$service === null ? null : strtolower($service), strtolower(trim($component, '/')), $from ?? 1], JSON_INVALID_UTF8_SUBSTITUTE);
            if (isset($seen[$same])) {
                throw self::wrong($there, 'The same component is in access twice.');
            }
            $seen[$same] = true;
            $access[] = ['service' => $service, 'component' => $component, 'can' => $can, 'filters' => $filters, 'filter_op' => $op, 'requestor_mask' => $from];
        }
        $remove = $one['remove'] ?? [];
        if (!is_array($remove) || !array_is_list($remove) || array_filter($remove, static fn($name) => !is_string($name) || $name === '')) {
            throw self::wrong("$at.remove", 'remove is a list of names of APIs.');
        }
        $this->roles[$ref] = [
            'ref'         => $ref,
            'id'          => $id,
            'name'        => self::text($one['name'] ?? null, "$at.name", self::NAME_LENGTH, $id === null),
            'description' => self::text($one['description'] ?? null, "$at.description", 255),
            'based_on'    => $id === null ? null : self::text($one['based_on'] ?? null, "$at.based_on", 64),
            'remove'      => $remove,
            'access'      => $access,
        ];
    }

    private function key(array $one, string $at): void
    {
        $ref = self::ref($one, $at, $this->keys + $this->roles);
        $id = self::id($one, 'id', $at);
        $key = [
            'ref'  => $ref,
            'id'   => $id,
            'name' => $id === null ? self::text($one['name'] ?? null, "$at.name", self::NAME_LENGTH, true) : null,
            'role' => $id !== null && !isset($one['role']) ? null : $this->known($one, $at),
        ];
        if (array_key_exists('contact_id', $one)) {
            $key['contact_id'] = self::id($one, 'contact_id', $at);
        }
        $this->keys[$ref] = $key;
    }

    private function data(array $one, string $at): void
    {
        $row = ['role' => $this->known($one, $at)];
        foreach (['service', 'table', 'column'] as $name) {
            $row[$name] = self::text($one[$name] ?? null, "$at.$name", 255, true);
        }
        $gets = $one['gets'] ?? null;
        if (!is_string($gets) || preg_match('/^(real|covered|held|format:[a-z0-9_]{1,32})$/D', $gets) !== 1) {
            throw self::wrong("$at.gets", 'gets is real, covered, held or format: with a format.');
        }
        $until = $one['until'] ?? null;
        if ($until !== null && !ServerPlace::isDay($until)) {
            throw self::wrong("$at.until", 'until is a day such as 2027-03-31.');
        }
        if (!is_bool($one['ai'] ?? false)) {
            throw self::wrong("$at.ai", 'ai is true or false.');
        }
        $same = json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE);
        if (isset($this->data[$same])) {
            throw self::wrong($at, 'The same column is in data twice for this role.');
        }
        $this->data[$same] = $row + ['gets' => $gets, 'why' => self::text($one['why'] ?? null, "$at.why", self::WHY_LENGTH), 'until' => $until] + (($one['ai'] ?? false) ? ['ai' => true] : []);
    }

    private function known(array $one, string $at): string
    {
        $role = $one['role'] ?? null;
        if (!is_string($role) || !isset($this->roles[$role])) {
            throw self::wrong("$at.role", 'role is the ref of a role in this draft.');
        }

        return $role;
    }

    private static function ref(array $one, string $at, array $taken): string
    {
        $ref = $one['ref'] ?? null;
        if (!is_string($ref) || preg_match('/^[A-Za-z][A-Za-z0-9]{0,31}$/D', $ref) !== 1 || isset($taken[$ref])) {
            throw self::wrong("$at.ref", 'ref is a name of letters and digits that nothing else in the draft has.');
        }

        return $ref;
    }

    private static function id(array $one, string $name, string $at): ?int
    {
        $id = $one[$name] ?? null;
        if ($id !== null && (!is_int($id) || $id < 1 || $id > 2147483647)) {
            throw self::wrong("$at.$name", "$name is a number or null.");
        }

        return $id;
    }

    /** @return list<array> */
    private static function listOf(array $body, string $name, int $most, string $at = ''): array
    {
        $list = $body[$name] ?? [];
        if (!is_array($list) || !array_is_list($list) || array_filter($list, static fn($one) => !is_array($one))) {
            throw self::wrong($at . $name, "$name is a list.");
        }
        if (count($list) > $most) {
            throw self::wrong($at . $name, "$name has at most $most entries.");
        }

        return $list;
    }

    private static function text($value, string $at, int $most, bool $needed = false): ?string
    {
        $text = is_string($value) ? trim($value) : null;
        if (($value !== null && $text === null) || ($needed && ($text === null || $text === '')) || ($text !== null && mb_strlen($text) > $most)) {
            throw self::wrong($at, "$at is text of up to $most signs" . ($needed ? '.' : ', or null.'));
        }

        return $text === '' ? null : $text;
    }

    private static function wrong(string $at, string $message): RestException
    {
        return RuleError::of(400, 'draft', $message, ['at' => $at]);
    }
}
