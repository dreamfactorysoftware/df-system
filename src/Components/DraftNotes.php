<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * What was said about a draft when it was made live: what leaves the server, what does not, what is not enforced, and
 * what whoever prepared it wrote for the person who opened it. For system/rule_draft/live.
 *
 * Sentences only, as they were at that time: they do not follow later changes. They stay as long as the change log keeps
 * something of the action, and are removed with it (df:change-log-prune).
 */
final class DraftNotes
{
    public const TABLE = 'system_draft_note';

    /** Drafts in one answer. */
    public const MOST = 50;

    public const MOST_NOTES = 100;
    private const LONGEST_NOTE = 400;

    private const CHUNK = 500;

    public static function available(): bool
    {
        return ChangeLog::enabled() && Schema::hasTable(self::TABLE);
    }

    /**
     * The notes of a body: sentences, or {about, text} with one word that says what a sentence is about.
     *
     * @return list<array{about: string|null, text: string}>
     */
    public static function of(mixed $notes): array
    {
        $out = [];
        foreach (is_array($notes) ? $notes : [] as $note) {
            $about = is_array($note) ? $note['about'] ?? null : null;
            $text = is_array($note) ? $note['text'] ?? null : $note;
            $text = is_string($text) ? (string)ChangeLogFields::sentence($text, self::LONGEST_NOTE) : '';
            if ($text !== '') {
                $out[] = ['about' => is_string($about) && preg_match('/^[a-z][a-z_]{0,31}$/D', $about) === 1 ? $about : null, 'text' => $text];
            }
            if (count($out) === self::MOST_NOTES) {
                break;
            }
        }

        return $out;
    }

    /**
     * Keeps what was said about a draft that is live now. It never disturbs that: without the table, or when it fails,
     * nothing is kept.
     *
     * @param array      $answer of DraftApply::run()
     * @param array      $notes  of of()
     * @param array|null $kept   the kept draft it comes from, as KeptDraft::open() has it, with its id
     *
     * @return bool whether something was kept
     */
    public static function keep(Draft $draft, array $answer, array $notes, ?array $kept = null): bool
    {
        try {
            $notes = $notes ?: self::of($kept['notes'] ?? []);
            if (!$notes || !self::available()) {
                return false;
            }
            $roles = $apps = [];
            foreach ($draft->roles as $ref => $role) {
                $roles[$ref] = $role['id'] ?? $answer['made'][$ref]['role_id'] ?? null;
            }
            foreach ($draft->keys as $ref => $key) {
                $apps[$ref] = $key['id'] ?? $answer['made'][$ref]['app_id'] ?? null;
            }
            $callers = [];
            foreach ($kept['callers'] ?? [] as $caller) {
                $callers[] = [
                    'kind'    => $caller['kind'],
                    'name'    => $caller['name'],
                    'role_id' => $roles[$caller['role']] ?? null,
                    'app_id'  => $apps[$caller['key'] ?? ''] ?? null,
                ];
            }
            DB::table(self::TABLE)->insert([
                'action_id' => $answer['change_id'],
                'draft_id'  => $kept['id'] ?? null,
                'at'        => gmdate('Y-m-d H:i:s'),
                'actor_id'  => ((int)session('user.id')) ?: null,
                'actor'     => ChangeLogFields::cut((string)session('user.name'), 255) ?: null,
                'roles'     => self::ids($roles),
                'apps'      => self::ids($apps),
                'content'   => json_encode([
                    'name'    => (string)ChangeLogFields::sentence($draft->name),
                    'notes'   => $notes,
                    'callers' => $callers,
                    'made_by' => $kept['made_by'] ?? null,
                    'made_at' => $kept['made_at'] ?? null,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
            ]);

            return true;
        } catch (\Throwable $e) {
            Log::warning('The notes of a draft were not kept: ' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());

            return false;
        }
    }

    /**
     * Newest first.
     *
     * @param array $by some of action_id, draft_id, role_id and app_id
     *
     * @return list<array>
     */
    public static function find(array $by): array
    {
        if (!Schema::hasTable(self::TABLE)) {
            return [];
        }
        $query = DB::table(self::TABLE);
        foreach (array_intersect_key($by, ['action_id' => 0, 'draft_id' => 0]) as $column => $value) {
            $query->where($column, $value);
        }
        foreach (['role_id' => 'roles', 'app_id' => 'apps'] as $name => $column) {
            if (isset($by[$name])) {
                $query->where($column, 'like', '%,' . (int)$by[$name] . ',%');
            }
        }
        $rows = $query->whereExists(static fn($log) => $log->selectRaw('1')->from(ChangeLog::TABLE)
            ->whereColumn(ChangeLog::TABLE . '.action_id', self::TABLE . '.action_id'))
            ->orderByDesc('id')->limit(self::MOST)->get()->all();
        $undone = self::undone(array_column($rows, 'action_id'));

        return array_map(static function (object $row) use ($undone): array {
            $content = (array)json_decode((string)$row->content, true);

            return [
                'change_id' => $row->action_id,
                'draft_id'  => $row->draft_id,
                'name'      => $content['name'] ?? '',
                'at'        => self::utc((string)$row->at),
                'by'        => $row->actor,
                'notes'     => $content['notes'] ?? [],
                'callers'   => $content['callers'] ?? [],
                'role_ids'  => self::numbers($row->roles),
                'app_ids'   => self::numbers($row->apps),
                'made_by'   => $content['made_by'] ?? null,
                'made_at'   => $content['made_at'] ?? null,
                'undone'    => $undone[$row->action_id] ?? null,
            ];
        }, $rows);
    }

    /** Removes the notes of actions the change log has nothing of any more. */
    public static function prune(string $before): int
    {
        if (!Schema::hasTable(self::TABLE)) {
            return 0;
        }
        $removed = 0;
        do {
            $ids = DB::table(self::TABLE)->where('at', '<', $before)
                ->whereNotExists(static fn($log) => $log->selectRaw('1')->from(ChangeLog::TABLE)
                    ->whereColumn(ChangeLog::TABLE . '.action_id', self::TABLE . '.action_id'))
                ->orderBy('id')->limit(self::CHUNK)->pluck('id')->all();
            $removed += $ids ? DB::table(self::TABLE)->whereIn('id', $ids)->delete() : 0;
        } while (count($ids) === self::CHUNK);

        return $removed;
    }

    /**
     * Who took all of an action back, for those of these of which nothing is left.
     *
     * @param string[] $actions
     *
     * @return array<string, array{at: string, actor: string|null, note: string|null}>
     */
    private static function undone(array $actions): array
    {
        $rows = [];
        foreach (array_chunk(array_values(array_unique($actions)), 100) as $some) {
            foreach (DB::table(ChangeLog::TABLE)->whereIn('action_id', $some)->orderByDesc('id')->get() as $row) {
                $rows[$row->action_id][] = $row;
            }
        }
        $undone = $rows ? ChangeLogUndo::undone(array_values($rows)) : [];
        $out = [];
        foreach ($rows as $action => $of) {
            $by = array_filter(array_map(static fn(object $row) => $undone[(int)$row->id] ?? null, $of));
            if (count($by) === count($of)) {
                $out[$action] = array_intersect_key(reset($by), ['at' => 0, 'actor' => 0, 'note' => 0]);
                $out[$action]['at'] = self::utc((string)$out[$action]['at']);
            }
        }

        return $out;
    }

    private static function utc(string $at): string
    {
        return str_replace(' ', 'T', substr($at, 0, 19)) . 'Z';
    }

    private static function ids(array $ids): string
    {
        $ids = array_unique(array_filter($ids));

        return $ids ? ',' . implode(',', $ids) . ',' : '';
    }

    /** @return int[] */
    private static function numbers(?string $ids): array
    {
        return array_map('intval', array_values(array_filter(explode(',', (string)$ids), 'strlen')));
    }
}
