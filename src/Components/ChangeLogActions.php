<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What one action changed, as one: all entries of one request, or of the requests that name the same action
 * (query parameter change_id). For system/change_log?grouped=true and for taking all of it back together.
 */
class ChangeLogActions
{
    /** Seconds between two entries of one request, and between two requests of one action, at most. */
    const REQUEST = 60;
    const ACTION = 600;

    /** Rows read in one step. */
    const ROWS = 200;

    /** @var bool|null whether the columns of the later migration are there */
    protected static ?bool $hasActions = null;

    /**
     * One page of actions, newest first. The filters choose the entries; an action with one of them is listed with all.
     *
     * @param array $filter of ChangeLogReport
     *
     * @return array{0: array<int, array>, 1: int|null} each action as its rows, newest first, and next_before
     */
    public static function page(array $filter): array
    {
        $before = $filter['before'] ?? null;
        $at = $before;
        $seen = $found = [];
        do {
            $rows = ChangeLogReport::query(['before' => $at] + $filter)->orderByDesc('id')->limit(static::ROWS)->get()->all();
            $actions = static::with($rows);
            foreach ($rows as $row) {
                if (!isset($seen[$row->id])) {
                    if (count($found) === $filter['limit']) {
                        return [$found, $at];
                    }
                    $action = $actions[$row->id];
                    $ids = array_map(static fn($one) => (int)$one->id, $action);
                    $seen += array_fill_keys($ids, true);
                    if (!static::isListedBefore($ids, $before, $filter)) {
                        $found[] = $action;
                    }
                }
                $at = (int)$row->id;
            }
        } while (count($rows) === static::ROWS);

        return [$found, null];
    }

    /** Whether an earlier page has the action already. */
    protected static function isListedBefore(array $ids, ?int $before, array $filter): bool
    {
        $newer = $before === null ? [] : array_values(array_filter($ids, static fn(int $id) => $id >= $before));

        return $newer && ChangeLogReport::query(['before' => null] + $filter)->whereIn('id', array_slice($newer, 0, 1000))->exists();
    }

    /**
     * The actions these rows are a part of.
     *
     * @param object[] $rows
     *
     * @return array<int, object[]> by the id of each of these rows: all rows of its action, newest first
     */
    public static function with(array $rows): array
    {
        $all = [];
        foreach (static::hasActions() ? ['action_id', 'batch'] : ['batch'] as $by) {
            $some = array_filter($rows, static fn($row) => $by === 'batch' ? empty($row->action_id) : !empty($row->action_id));
            foreach (array_chunk(array_values(array_unique(array_column($some, $by))), 100) as $values) {
                foreach (DB::table(ChangeLog::TABLE)->whereIn($by, $values)->orderBy('id')->get() as $row) {
                    $all[$row->id] = $row;
                }
            }
        }
        foreach ($rows as $row) {
            $all[$row->id] ??= $row;
        }
        ksort($all);
        $open = $actions = $of = [];
        foreach ($all as $row) {
            $isAction = !empty($row->action_id);
            $key = json_encode([$isAction, $isAction ? $row->action_id : $row->batch ?? "row $row->id", $row->actor_id]);
            $time = strtotime($row->at . ' UTC');
            // An id can be used again: that is another action.
            if (!isset($open[$key]) || $time - $open[$key][1] > ($isAction ? static::ACTION : static::REQUEST)) {
                $open[$key] = [count($actions), $time];
                $actions[] = [];
            }
            $open[$key][1] = $time;
            array_unshift($actions[$open[$key][0]], $row);
            $of[$row->id] = $open[$key][0];
        }
        $out = [];
        foreach ($rows as $row) {
            $out[$row->id] = $actions[$of[$row->id]];
        }

        return $out;
    }

    /** @return object[] all rows of the action an entry is a part of, newest first */
    public static function of(int $id): array
    {
        $row = DB::table(ChangeLog::TABLE)->where('id', $id)->first();

        return $row ? static::with([$row])[$id] : [];
    }

    /**
     * Who took back which of these entries, as far as that still holds: taking it back may have been taken back as well.
     * An entry with a + stands for all that its action changed of the same record.
     *
     * @param array<int, object[]> $actions the rows of each action
     *
     * @return array<int, array{id: int, at: string, actor_id: int|null, actor: string|null, note: string|null}> by id of the entry
     */
    public static function undone(array $actions, int $depth = 0): array
    {
        $rows = array_merge([], ...array_values($actions));
        if (!$rows || !static::hasActions() || $depth > 20) {
            return [];
        }
        $by = [];
        foreach (array_chunk(array_column($rows, 'id'), 500) as $ids) {
            $names = array_merge(array_map('strval', $ids), array_map(static fn($id) => $id . '+', $ids));
            foreach (DB::table(ChangeLog::TABLE)->whereIn('undoes', $names)->orderBy('id')->get() as $row) {
                $by[$row->undoes][] = $row;
            }
        }
        if (!$by) {
            return [];
        }
        $again = static::undone(array_values($by), $depth + 1);
        $still = [];
        foreach ($by as $name => $undoing) {
            $undoing = array_filter($undoing, static fn($row) => !isset($again[$row->id]));
            if ($undoing) {
                $row = end($undoing);
                $still[$name] = [
                    'id'       => (int)$row->id,
                    'at'       => substr((string)$row->at, 0, 19),
                    'actor_id' => $row->actor_id === null ? null : (int)$row->actor_id,
                    'actor'    => $row->actor,
                    'note'     => $row->note ?? null,
                ];
            }
        }
        $out = [];
        foreach ($actions as $rows) {
            $whole = [];
            foreach ($rows as $row) {
                if (isset($still[$row->id . '+'])) {
                    $whole[static::record($row)] = $still[$row->id . '+'];
                }
            }
            foreach ($rows as $row) {
                $one = $still[$row->id] ?? $whole[static::record($row)] ?? null;
                if ($one) {
                    $out[(int)$row->id] = $one;
                }
            }
        }

        return $out;
    }

    /** What data masking changed goes back together, whichever column it is about. */
    public static function record(object $row): string
    {
        return $row->record_type === 'masking' ? 'masking' : $row->record_type . '|' . $row->record_id;
    }

    public static function hasActions(): bool
    {
        // "no" is not remembered: the migration may run any time
        return static::$hasActions = static::$hasActions || Schema::hasColumns(ChangeLog::TABLE, ['action_id', 'origin', 'undoes']);
    }

    /** Forget what was looked up (tests). */
    public static function reset(): void
    {
        static::$hasActions = null;
    }
}
