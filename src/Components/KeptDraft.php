<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * A draft somebody else is to look at and make live: an AI client prepares it, a person opens it by its id.
 *
 * Kept in the cache for a day and in no table. It changes nothing and grants nothing: whoever opens it needs the right to
 * drafts, and making it live is a call of its own with the rights of that person.
 *
 * It is `open` until it was made live (`used`) or whoever made it kept a later one in its place (`replaced`). Then only
 * that is told of it, and not what was in it. What was said about one that is live is kept apart (DraftNotes) and stays
 * longer than the day.
 */
final class KeptDraft
{
    public const HOURS = 24;

    /** Characters of all of it together, as JSON. */
    private const MOST = 300000;

    private const MOST_NOTES = 20;
    private const LONGEST_NOTE = 400;
    private const PREFIX = 'system.rule_draft.kept.';

    /**
     * @param array $body the draft as rule_draft/check takes it, and what a person should know who opens it:
     *                    `callers` [{role, key, kind: key or agent, name}] and `notes`, sentences; `replaces` is the
     *                    id of an earlier one of the same person that does not count any more
     *
     * @return array{id: string, expires_at: string, address: string|null}
     * @throws \DreamFactory\Core\Exceptions\RestException when it is no draft
     */
    public static function keep(mixed $body): array
    {
        $draft = Draft::of($body);
        $callers = [];
        foreach (is_array($body['callers'] ?? null) ? $body['callers'] : [] as $caller) {
            $role = is_array($caller) ? $caller['role'] ?? null : null;
            if (!is_string($role) || !isset($draft->roles[$role])) {
                continue; // a caller is one of the roles of the draft
            }
            $key = $caller['key'] ?? null;
            $callers[] = [
                'role' => $role,
                'key'  => is_string($key) && isset($draft->keys[$key]) ? $key : null,
                'kind' => ($caller['kind'] ?? null) === 'agent' ? 'agent' : 'key',
                'name' => (string)ChangeLogFields::sentence((string)(is_scalar($caller['name'] ?? null) ? $caller['name'] : ''), 64),
            ];
        }
        $notes = [];
        foreach (is_array($body['notes'] ?? null) ? $body['notes'] : [] as $note) {
            if (is_string($note) && ($note = (string)ChangeLogFields::sentence($note, self::LONGEST_NOTE)) !== '') {
                $notes[] = $note;
            }
        }
        $client = AiClient::current();
        $until = now()->addHours(self::HOURS);
        $kept = [
            'draft'      => array_diff_key($body, ['callers' => 0, 'notes' => 0, 'seen' => 0, 'replaces' => 0, 'kept' => 0]),
            'callers'    => $callers,
            'notes'      => array_slice($notes, 0, self::MOST_NOTES),
            'made_by'    => ['name' => session('user.name') ?: null, 'client' => $client['name'] ?? null, 'ai' => $client !== null],
            'made_at'    => now()->utc()->format('Y-m-d\TH:i:s\Z'),
            'expires_at' => $until->copy()->utc()->format('Y-m-d\TH:i:s\Z'),
        ];
        if (strlen((string)json_encode($kept)) > self::MOST) {
            throw RuleError::of(400, 'draft', 'This draft is too long to be kept.');
        }
        $id = Str::lower(Str::random(20));
        $kept['by'] = self::person();
        Cache::put(self::PREFIX . $id, $kept, $until);
        $before = $body['replaces'] ?? null;
        $earlier = is_string($before) ? self::read($before) : null;
        // Nobody takes away what somebody else has prepared.
        if ($earlier && $kept['by'] !== null && ($earlier['by'] ?? null) === $kept['by']) {
            self::close($before, ['replaced_by' => $id]);
        }

        return ['id' => $id, 'expires_at' => $kept['expires_at'], 'address' => ServerPlace::page('/draft?id=' . $id)];
    }

    /** @return array|null null when there is none, or not any more */
    public static function open(string $id): ?array
    {
        $kept = self::read($id);
        $state = $kept ? self::stateOf($kept) : 'used';
        $live = $state === 'used' && self::isId($id) ? DraftNotes::find(['draft_id' => $id])[0] ?? null : null;
        if (!$kept) {
            return $live === null ? null : [
                'id' => $id, 'state' => 'used', 'callers' => [], 'made_by' => $live['made_by'], 'made_at' => $live['made_at'], 'expires_at' => null,
                'used' => ['by' => $live['by'], 'at' => $live['at'], 'change_id' => $live['change_id']], 'live' => $live,
            ];
        }
        unset($kept['by']);

        return ['id' => $id, 'state' => $state] + ($state === 'open' ? $kept : array_diff_key($kept, ['draft' => 0, 'notes' => 0]))
            + ($state === 'used' ? ['live' => $live] : []);
    }

    /** What is told of it when it is made live: its callers and notes, and who made it. */
    public static function said(string $id): ?array
    {
        $kept = self::read($id);

        return $kept ? ['id' => $id] + array_intersect_key($kept, ['callers' => 0, 'notes' => 0, 'made_by' => 0, 'made_at' => 0]) : null;
    }

    /**
     * Before a draft is made live that was opened by this id. One that has ended meanwhile is no reason to refuse: what is
     * in it was sent along, and is checked like any other.
     *
     * @throws \DreamFactory\Core\Exceptions\RestException 409 when it was made live already or does not count any more
     */
    public static function requireOpen(string $id): void
    {
        $kept = self::read($id);
        $state = $kept ? self::stateOf($kept) : 'open';
        if ($state !== 'open') {
            throw RuleError::of(409, $state, $state === 'used'
                ? 'This draft was made live already. Nothing was changed.'
                : 'A later draft took the place of this one. Nothing was changed.', array_intersect_key($kept, ['used' => 0, 'replaced_by' => 0]));
        }
    }

    /** It is live now, whatever a person changed in it before. */
    public static function used(string $id, string $change): void
    {
        self::close($id, ['used' => ['by' => session('user.name') ?: null, 'at' => now()->utc()->format('Y-m-d\TH:i:s\Z'), 'change_id' => $change]]);
    }

    private static function stateOf(array $kept): string
    {
        return isset($kept['used']) ? 'used' : (isset($kept['replaced_by']) ? 'replaced' : 'open');
    }

    /** Until the day is over it says what became of it. */
    private static function close(string $id, array $how): void
    {
        $kept = self::read($id);
        if ($kept && self::stateOf($kept) === 'open') {
            Cache::put(self::PREFIX . $id, $kept + $how, Carbon::parse($kept['expires_at']));
        }
    }

    private static function read(string $id): ?array
    {
        $kept = self::isId($id) ? Cache::get(self::PREFIX . $id) : null;

        return is_array($kept) ? $kept : null;
    }

    private static function isId(string $id): bool
    {
        return preg_match('/^[a-z0-9]{20}$/D', $id) === 1;
    }

    private static function person(): ?int
    {
        return ((int)session('user.id')) ?: null;
    }
}
