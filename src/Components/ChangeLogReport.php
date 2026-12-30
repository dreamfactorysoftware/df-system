<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Support\Facades\DB;

/**
 * Reads the change log for system/change_log: newest first, paged by id.
 */
class ChangeLogReport
{
    /** Entries listed with one action; `count` has all. */
    const ENTRIES = 100;

    /**
     * @param array $filter limit, before, since, until, actor_id, types, record_id, action, undo, older, grouped; all but limit optional
     *
     * @return array{resource: array, meta: array}
     */
    public static function build(array $filter): array
    {
        if (!empty($filter['grouped'])) {
            [$found, $next] = ChangeLogActions::page($filter);

            return ['resource' => static::actions($found, !empty($filter['undo'])), 'meta' => static::meta($filter, $next)];
        }
        $limit = $filter['limit'];
        $rows = static::query($filter)->orderByDesc('id')->limit($limit + 1)->get()->all();

        $entries = [];
        $next = null;
        foreach ($rows as $row) {
            // what one request did to one record is one entry, also when it was stored in two steps
            $key = implode('|', [$row->batch, $row->at, $row->record_type, $row->record_id]);
            if (isset($entries[$key])) {
                $entries[$key] = static::merged(static::entry($row), $entries[$key]);
            } elseif (count($entries) === $limit) {
                $next = $last;
                break;
            } else {
                $entries[$key] = static::entry($row);
            }
            $last = (int)$row->id;
        }
        if ($next === null && count($rows) > $limit) {
            $next = $last; // two rows became one entry: the page is short and there may be more
        }

        $entries = array_values($entries);

        return [
            'resource' => empty($filter['undo']) ? $entries : ChangeLogUndo::withUndo($entries),
            'meta'     => static::meta($filter, $next),
        ];
    }

    protected static function meta(array $filter, ?int $next): array
    {
        $since = static::date(DB::table(ChangeLog::TABLE)->orderBy('id')->value('at'));
        $older = empty($filter['older']) ? null : ChangeLogOlder::build($filter, $since);

        return [
            'next_before' => $next,
            'since'       => $since,
            // what is known of the time before: nothing else of it was recorded
            'before_since' => ChangeLogOlder::knows(),
        ] + ($older === null ? [] : ['older' => $older['entries'], 'older_more' => $older['more']]);
    }

    /**
     * Actions as system/change_log?grouped=true lists them.
     *
     * @param array $found the rows of each, newest first
     */
    protected static function actions(array $found, bool $undo): array
    {
        $undone = ChangeLogUndo::undone($found);
        $can = $undo ? ChangeLogUndo::ofActions($found, $undone) : [];
        $out = [];
        foreach ($found as $i => $rows) {
            $entries = array_map(static fn(array $entry) => $entry + ['undone' => $undone[$entry['id']] ?? null], static::entries($rows));
            $notes = array_filter(array_column($entries, 'note'));
            $all = count(array_filter(array_column($entries, 'undone'))) === count($entries);
            $of = ['id', 'at', 'action_id', 'actor_id', 'actor', 'via', 'client', 'origin', 'undoes'];
            $out[] = array_intersect_key($entries[0], array_flip($of)) + [
                'note'    => $notes ? reset($notes) : null,
                'undone'  => $all ? $entries[0]['undone'] : null,
                'count'   => count($entries),
                'entries' => array_slice($entries, 0, static::ENTRIES),
            ] + ($undo ? ['undo' => $can[$i]] : []);
        }

        return $out;
    }

    /** @param object[] $rows newest first; what one request did to one record is one entry */
    public static function entries(array $rows): array
    {
        $entries = [];
        foreach ($rows as $row) {
            $key = implode('|', [$row->batch, $row->at, $row->record_type, $row->record_id]);
            $entries[$key] = isset($entries[$key]) ? static::merged(static::entry($row), $entries[$key]) : static::entry($row);
        }

        return array_values($entries);
    }

    /** One entry as build() lists it, by its id; null when there is none. */
    public static function one(int $id): ?array
    {
        $row = DB::table(ChangeLog::TABLE)->where('id', $id)->first();
        if (!$row) {
            return null;
        }
        // stored in two steps: rows of the same request about the same record, next to each other
        $rows = DB::table(ChangeLog::TABLE)->whereBetween('id', [$id - 1000, $id + 1000])
            ->where(['batch' => $row->batch, 'at' => $row->at, 'record_type' => $row->record_type, 'record_id' => $row->record_id])
            ->orderByDesc('id')->get();
        $entry = null;
        foreach ($rows as $one) {
            $entry = $entry ? static::merged(static::entry($one), $entry) : static::entry($one);
        }

        return $entry;
    }

    public static function query(array $filter)
    {
        $query = DB::table(ChangeLog::TABLE);
        if (isset($filter['before'])) {
            $query->where('id', '<', $filter['before']);
        }
        if (isset($filter['since'])) {
            $query->where('at', '>=', $filter['since']);
        }
        if (isset($filter['until'])) {
            $query->where('at', '<=', $filter['until']);
        }
        if (isset($filter['actor_id'])) {
            $query->where('actor_id', $filter['actor_id']);
        }
        if (!empty($filter['types'])) {
            $query->whereIn('record_type', $filter['types']);
        }
        if (isset($filter['record_id'])) {
            $query->where('record_id', ChangeLogFields::cut((string)$filter['record_id'], 191));
        }
        if (isset($filter['action'])) {
            $query->where('action', $filter['action']);
        }

        return $query;
    }

    public static function entry(object $row): array
    {
        $byClient = ($row->origin ?? null) === ChangeLog::AI_CLIENT;

        return [
            'id'          => (int)$row->id,
            'at'          => static::date($row->at),
            'batch'       => $row->batch,
            'actor_id'    => $row->actor_id === null ? null : (int)$row->actor_id,
            'actor'       => $row->actor,
            'via'         => $byClient ? null : $row->via,
            'client'      => $byClient ? $row->via : null,
            'type'        => $row->record_type,
            'record_id'   => static::id($row->record_id),
            'name'        => $row->record_name,
            'parent_type' => $row->parent_type,
            'parent_id'   => static::id($row->parent_id),
            'action'      => $row->action,
            'changes'     => (array)json_decode((string)$row->changes, true),
            'note'        => $row->note ?? null,
            'action_id'   => $row->action_id ?? null,
            // entries from before this was recorded: only the command line is known
            'origin'      => $row->origin ?? ($row->via === ChangeLog::CONSOLE ? ChangeLog::COMMAND_LINE : null),
            'undoes'      => isset($row->undoes) ? (int)$row->undoes : null,
        ];
    }

    /** Two entries for the same record: the first old values, the last new ones. */
    public static function merged(array $older, array $newer): array
    {
        $lines = [];
        foreach ([$older, $newer] as $entry) {
            foreach ($entry['changes'] as $line) {
                $key = ($line['field'] ?? '') . '#' . ($line['id'] ?? '');
                if (isset($lines[$key]) && array_key_exists('old', $line) && array_key_exists('old', $lines[$key])) {
                    $line['old'] = $lines[$key]['old'];
                }
                $lines[$key] = $line;
            }
        }
        $newer['changes'] = array_values($lines);
        $newer['note'] ??= $older['note'];
        if ($newer['action'] === ChangeLog::CHANGED) {
            $newer['action'] = $older['action'];
        }

        return $newer;
    }

    protected static function id(?string $id)
    {
        return $id !== null && preg_match('/^[1-9]\d{0,14}$/', $id) ? (int)$id : $id;
    }

    /** Some databases add fractions of a second. */
    protected static function date($value): ?string
    {
        return $value === null ? null : substr((string)$value, 0, 19);
    }
}
