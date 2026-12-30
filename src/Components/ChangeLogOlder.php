<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What other records of this server know of the time before the change log begins: when the APIs, keys, roles, limits,
 * CORS entries, users and administrators there are were created, and what the log of alerts has about APIs, roles and
 * users, also about those that are gone.
 *
 * The entries look like those of the change log. They have no id: they are not a part of its pages and cannot be taken
 * back. `source` says where an entry is from, and the actor is null where no person was written down.
 */
class ChangeLogOlder
{
    /** created_date and created_by_id of the record itself. */
    const RECORD = 'record';
    /** The log of alerts. */
    const ALERTS = 'alert_log';

    /** Most entries listed. */
    const MOST = 200;

    /** Most rows read of one table. */
    const ROWS = 1000;

    /** The same creation in both sources, in seconds: the alert is written a moment later. */
    const SAME = 5;

    /** Table => record type, field with the name. The type of a service and of a person depends on the row. */
    const TABLES = [
        'service'     => ['api', 'name'],
        'app'         => ['key', 'name'],
        'role'        => ['role', 'name'],
        'limits'      => ['limit', 'name'],
        'cors_config' => ['cors', 'origin'],
        'user'        => ['user', 'name'],
    ];

    /**
     * @param array       $filter as ChangeLogReport::build() has it; limit and before do not matter
     * @param string|null $until  when the change log begins (UTC); null: it is empty
     *
     * @return array{entries: array, more: bool} newest first
     */
    public static function build(array $filter, ?string $until): array
    {
        $until ??= gmdate('Y-m-d H:i:s');
        $entries = static::withoutDouble(array_merge(static::created($until), static::alerts($until)));
        $entries = array_values(array_filter($entries, static fn(array $entry) => static::isWanted($entry, $filter)));
        usort($entries, static fn(array $a, array $b) => [$b['at'], $a['type'], (string)$a['name']] <=> [$a['at'], $b['type'], (string)$b['name']]);

        return ['entries' => array_slice($entries, 0, static::MOST), 'more' => count($entries) > static::MOST];
    }

    /** @return string[] what is known of the time before the change log: that something was created, and with a log of alerts more */
    public static function knows(): array
    {
        $alerts = Schema::hasTable('alert_log') ? DB::table('alert_log')->where(static function ($query) {
            foreach (['service', 'role', 'user'] as $kind) {
                $query->orWhereIn('event_name', ["system.$kind.modified", "system.$kind.deleted"]);
            }
        })->distinct()->pluck('event_name')->all() : [];
        $has = static fn(string $end) => (bool)array_filter($alerts, static fn($name) => str_ends_with((string)$name, $end));

        return array_merge([ChangeLog::CREATED], $has('.modified') ? [ChangeLog::CHANGED] : [], $has('.deleted') ? [ChangeLog::DELETED] : []);
    }

    /** The records there are. What is as old as the first administrator belongs to the installation. */
    protected static function created(string $until): array
    {
        $installed = DB::table('user')->where('is_sys_admin', true)->min('created_date');
        if ($installed === null) {
            return [];
        }
        $rows = [];
        foreach (static::TABLES as $table => [$type, $nameField]) {
            if (!Schema::hasTable($table) || !Schema::hasColumns($table, ['created_date', 'created_by_id'])) {
                continue;
            }
            $fields = ['id', $nameField, 'created_date', 'created_by_id'];
            if ($type === 'api') {
                $fields[] = 'type';
            } elseif ($type === 'user') {
                $fields[] = 'is_sys_admin';
            }
            $found = DB::table($table)->where('created_date', '>', $installed)->where('created_date', '<', static::stored($until))
                ->orderByDesc('created_date')->limit(static::ROWS)->get($fields);
            foreach ($found as $row) {
                $rows[] = [match ($type) {
                    'api'   => ChangeLog::serviceType($row->type),
                    'user'  => $row->is_sys_admin ? 'admin' : 'user',
                    default => $type,
                }, $row, (string)$row->$nameField];
            }
        }
        $people = static::people('id', array_map(static fn(array $row) => $row[1]->created_by_id, $rows));
        $entries = [];
        foreach ($rows as [$type, $row, $name]) {
            $actor = $row->created_by_id === null ? null : (int)$row->created_by_id;
            $entries[] = static::entry(static::RECORD, static::utc($row->created_date), $type, (int)$row->id, $name, ChangeLog::CREATED, $actor, $people[$actor ?? 0]->name ?? null);
        }

        return $entries;
    }

    /** What was written about each event; several rules may have written about the same one. */
    protected static function alerts(string $until): array
    {
        if (!Schema::hasTable('alert_log')) {
            return [];
        }
        $rows = DB::table('alert_log')->where('created_at', '<', static::stored($until))
            ->where(static function ($query) {
                foreach (['service', 'role', 'user'] as $kind) {
                    $query->orWhereIn('event_name', ["system.$kind.created", "system.$kind.modified", "system.$kind.deleted"]);
                }
            })
            ->orderByDesc('id')->limit(static::ROWS)->get(['event_name', 'payload_sent', 'created_at']);
        $found = [];
        foreach ($rows as $row) {
            $told = json_decode((string)$row->payload_sent, true);
            if (!is_array($told)) {
                continue;
            }
            [, $kind, $action] = explode('.', $row->event_name);
            $text = is_string($told['text'] ?? null) ? $told['text'] : '';
            // the text of a rule may be its own; what cannot be read from it stays open
            $by = preg_match('/\n_by (\S[^\n]*?) · /u', $text, $m) && $m[1] !== 'system' ? $m[1] : null;
            $name = match ($kind) {
                'service' => $told['service'] ?? null,
                'role'    => $told['role_name'] ?? null,
                default   => preg_match('/: `([^`\n]+)` </u', $text, $m) ? $m[1] : null,
            };
            if (!is_scalar($name) || (string)$name === '') {
                continue;
            }
            $lines = $action === 'modified' ? static::lines($told['changes'] ?? null) : [];
            $key = json_encode([$row->event_name, $name, (string)$row->created_at, $lines]);
            $found[$key] ??= [
                'at'     => static::utc($row->created_at),
                'type'   => $kind === 'service' ? 'api' : ($kind === 'user' && str_contains($text, '*(admin)*') ? 'admin' : $kind),
                'id'     => $kind === 'role' && is_numeric($told['role_id'] ?? null) ? (int)$told['role_id'] : null,
                'name'   => (string)$name,
                'action' => $action === 'modified' ? ChangeLog::CHANGED : $action,
                'by'     => $by,
                'lines'  => $lines,
            ];
            $found[$key]['by'] ??= $by;
        }
        $services = [];
        foreach (array_chunk(array_values(array_unique(array_column(array_filter($found, static fn($f) => $f['type'] === 'api'), 'name'))), 500) as $names) {
            foreach (DB::table('service')->whereIn('name', $names)->get(['id', 'name', 'type']) as $service) {
                $services[$service->name] = $service;
            }
        }
        $people = static::people('email', array_column($found, 'by'));
        $entries = [];
        foreach ($found as $one) {
            // A name may have been used again since: the id only for one that is still there.
            $service = $one['type'] === 'api' ? $services[$one['name']] ?? null : null;
            $entries[] = ['changes' => $one['lines']] + static::entry(
                static::ALERTS,
                $one['at'],
                $service ? ChangeLog::serviceType($service->type) : $one['type'],
                $one['id'] ?? ($service ? (int)$service->id : null),
                $one['name'],
                $one['action'],
                isset($people[$one['by']]) ? (int)$people[$one['by']]->id : null,
                $people[$one['by']]->name ?? $one['by']
            );
        }

        return $entries;
    }

    /** "• label: `old` → `new`", as the message of an alert has it, as lines of the change log. */
    protected static function lines($told): array
    {
        $lines = [];
        foreach (is_array($told) ? $told : [] as $line) {
            if (!is_string($line) || !preg_match('/^• ([^:]+): (?:_changed_|`(.*)` → `(.*)`)$/us', $line, $m)) {
                continue;
            }
            $value = static fn(string $text) => match ($text) {
                '∅'     => null,
                'true'  => true,
                'false' => false,
                default => $text,
            };
            $made = isset($m[2]) ? ChangeLogFields::line($m[1], $value($m[2]), $value($m[3])) : ['field' => $m[1], 'secret' => true];
            if ($made !== null) {
                $lines[] = array_diff_key($made, [ChangeLogFields::WAS => 1, ChangeLogFields::IS => 1]);
            }
        }

        return $lines;
    }

    protected static function entry(string $source, ?string $at, string $type, ?int $id, string $name, string $action, ?int $actorId, ?string $actor): array
    {
        return [
            'id'              => null,
            'at'              => $at,
            'batch'           => null,
            'actor_id'        => $actorId,
            'actor'           => $actor,
            'via'             => null,
            'type'            => $type,
            'record_id'       => $id,
            'name'            => $name,
            'parent_type'     => null,
            'parent_id'       => null,
            'action'          => $action,
            'changes'         => [],
            'note'            => null,
            'action_id'       => null,
            'origin'          => null,
            'undoes'          => null,
            'source'          => $source,
            'person_recorded' => $actorId !== null || $actor !== null,
        ];
    }

    /** One entry for a creation that both sources have: that of the record, with the person of whichever knows it. */
    protected static function withoutDouble(array $entries): array
    {
        $created = [];
        foreach ($entries as $i => $entry) {
            if ($entry['source'] === static::RECORD) {
                $created[$entry['type'] . '|' . $entry['name']] = $i;
            }
        }
        foreach ($entries as $i => $entry) {
            $same = $created[$entry['type'] . '|' . $entry['name']] ?? null;
            if ($entry['source'] === static::ALERTS && $entry['action'] === ChangeLog::CREATED && $same !== null
                && abs(strtotime($entry['at'] . ' UTC') - strtotime($entries[$same]['at'] . ' UTC')) <= static::SAME
            ) {
                if (!$entries[$same]['person_recorded']) {
                    $entries[$same] = array_intersect_key($entry, ['actor_id' => 1, 'actor' => 1, 'person_recorded' => 1]) + $entries[$same];
                }
                unset($entries[$i]);
            }
        }

        return $entries;
    }

    protected static function isWanted(array $entry, array $filter): bool
    {
        return (!isset($filter['since']) || $entry['at'] >= $filter['since'])
            && (!isset($filter['until']) || $entry['at'] <= $filter['until'])
            && (!isset($filter['actor_id']) || $entry['actor_id'] === $filter['actor_id'])
            && (empty($filter['types']) || in_array($entry['type'], $filter['types'], true))
            && (!isset($filter['record_id']) || (string)$entry['record_id'] === (string)$filter['record_id'])
            && (!isset($filter['action']) || $entry['action'] === $filter['action']);
    }

    /** @return array<int|string, object> people by this field */
    protected static function people(string $field, array $values): array
    {
        $people = [];
        foreach (array_chunk(array_values(array_unique(array_filter($values))), 500) as $some) {
            foreach (DB::table('user')->whereIn($field, $some)->get(['id', 'name', 'email']) as $row) {
                $row->name = $row->name ?: $row->email;
                $people[$row->$field] = $row;
            }
        }

        return $people;
    }

    /** Those tables have the time zone of the application, the change log UTC. */
    protected static function utc($value): ?string
    {
        return $value === null ? null : Carbon::parse((string)$value, config('app.timezone', 'UTC'))->utc()->format('Y-m-d H:i:s');
    }

    protected static function stored(string $utc): string
    {
        return Carbon::parse($utc, 'UTC')->setTimezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
    }
}
