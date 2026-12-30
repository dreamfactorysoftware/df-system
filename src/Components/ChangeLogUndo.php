<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\ConflictResourceException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\System\Models\ChargedRow;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Takes back one entry of the change log: the old values are put back with an ordinary PATCH of the record, so it needs
 * the same rights, passes the same checks, and is itself recorded.
 *
 * Only as long as nothing newer touched the same fields, and only for entries that hold everything: a record that was
 * added or removed, a value that is not written here (secrets, long texts, service configurations) cannot come back
 * from the log. Then 409 with the reason in the error's context.
 *
 * With `whole`, all that the action of an entry changed goes back at once (ChangeLogActions): the net change of every
 * record, checked before the first is written. A key, role, limit or MCP server the action made is removed again, unless
 * it was changed or is used outside of it.
 *
 * What data masking changed goes back through its own package, which keeps what it needs.
 *
 * Who owns a key and who said yes to what (ALONGSIDE) is not taken back: it stays as a record of what was said, and is
 * in nobody's way when the rest of the action goes back.
 */
class ChangeLogUndo
{
    /** Not a kind of change that can be taken back from the log. */
    const NOT_KEPT = 'not_kept';
    /** A field has another value than this change gave it, or a newer entry has it. */
    const CHANGED_SINCE = 'changed_since';
    /** The record, or one it would point to, does not exist any more. */
    const GONE = 'gone';
    /** All of it was taken back already. */
    const TAKEN_BACK = 'taken_back';
    /** Something the action made is used by something else. */
    const IN_USE = 'in_use';
    /** Rows that cost money are only shown again when somebody says so anew. */
    const NOT_ACKNOWLEDGED = ChargedRows::NOT_ACKNOWLEDGED;

    /** What a role or key can be used by: table, field, and what does not count when the action made it too (its field). */
    const USES = [
        'role' => [
            ['app', 'role_id', 'key'], ['user_to_app_to_role', 'role_id', 'key', 'app_id'], ['limits', 'role_id', 'limit'], ['agents', 'role_id'],
            ['role_adldap', 'role_id'], ['role_azure_ad', 'role_id'], ['role_google', 'role_id'], ['role_oidc', 'role_id'], ['app_role_map', 'role_id'],
            ['ldap_config', 'default_role'], ['oauth_config', 'default_role'], ['oidc_config', 'default_role'], ['saml_config', 'default_role'], ['azure_ad_config', 'default_role'],
        ],
        'key'  => [
            ['user_to_app_to_role', 'app_id'], ['mcp_server_config', 'app_id'], ['ai_connection_config', 'app_id'], ['scheduler_tasks', 'app_id'], ['app_role_map', 'app_id'],
        ],
        'mcp'  => [
            ['role_service_access', 'service_id', self::ROLE_WITH_IT, 'role_id'], ['limits', 'service_id', 'limit'], ['scheduler_tasks', 'service_id'],
        ],
    ];

    /** Among what an action made: keys it gave another role. They have their old one again before a role is removed. */
    const GETS_ITS_ROLE_BACK = 'key with another role';

    /** Among what an action touched: roles. What they have of an MCP server it made is a part of the same action. */
    const ROLE_WITH_IT = 'role of the action';

    /** What is removed again when all of an action is taken back. Users and APIs hold more than the log knows. */
    const REMOVED = ['key', 'role', 'limit', 'mcp'];

    /** Types that are recorded along with a change and stay when it is taken back. On their own they cannot be. */
    const ALONGSIDE = ['contact', 'decision'];

    const MESSAGES = [
        self::NOT_KEPT      => 'This change cannot be taken back from the change log.',
        self::CHANGED_SINCE => 'This cannot be taken back: it was changed again since.',
        self::GONE          => 'This cannot be taken back: a record it concerns no longer exists.',
        self::TAKEN_BACK    => 'This was taken back already.',
        self::IN_USE        => 'This cannot be taken back: something it added is used by something else.',
        self::NOT_ACKNOWLEDGED => 'This cannot be taken back: showing rows that cost money has to be switched on anew.',
    ];

    /** By record type: the resource to send the PATCH to, the model, its fields, and its rows by kind. */
    const KINDS = [
        'api'   => ['service', Service::class, ['label', 'description', 'is_active'], []],
        'mcp'   => ['service', Service::class, ['label', 'description', 'is_active'], []],
        'key'   => ['app', App::class, ['name', 'description', 'is_active', 'role_id'], []],
        'role'  => ['role', Role::class, ['name', 'description', 'is_active'], ['access']],
        'user'  => ['user', User::class, ['is_active'], ['app_role']],
        'admin' => ['admin', User::class, ['is_active'], ['app_role']],
        'limit' => ['limit', 'DreamFactory\Core\Limit\Models\Limit', ['name', 'description', 'rate', 'period', 'is_active'], []],
        ChargedRows::RECORD => ['charged_rows', ChargedRow::class, ['show_rows'], []],
    ];

    /** Rows of a record: relation, table, the field that names the record, how they are written in the log. */
    const ROWS = [
        'access'   => ['role_service_access_by_role_id', 'role_service_access', 'role_id', 'accessRow'],
        'app_role' => ['user_to_app_to_role_by_user_id', 'user_to_app_to_role', 'user_id', 'appRoleRow'],
    ];

    const REFERENCES = ['role_id' => 'role', 'app_id' => 'app', 'service_id' => 'service'];

    /** Takes back what data masking changed: entriesOf(), possible(). Looked for by name, it comes with another package. */
    public static string $masking = 'DreamFactory\Core\Masking\Resources\Handlers\UndoHandler';

    /**
     * @param int      $id  an entry, by its id
     * @param callable $send (string $resource, string $verb, array $payload): sends a call to the system service
     *
     * @return array{undone: bool, id: int, type: string, record_id: mixed, name: string|null, changes: array}
     * @throws NotFoundException|ConflictResourceException
     */
    public static function undo(int $id, callable $send): array
    {
        $entry = ChangeLogReport::one($id);
        if (!$entry) {
            throw new NotFoundException("There is no entry $id in the change log.");
        }
        $answer = ['undone' => true] + array_intersect_key($entry, array_flip(['id', 'type', 'record_id', 'name']));
        if ($entry['type'] === 'masking') {
            $activity = static::activitiesOf([$entry])[0];
            if ($activity === null) {
                throw static::conflict(static::NOT_KEPT);
            }
            ChangeLog::undoing($id, false, fn() => $send("data_masking/activity/$activity/undo", Verbs::POST, static::why()));

            return $answer + ['changes' => static::turned($entry['changes'])];
        }
        $kind = static::KINDS[$entry['type']][0] ?? '';
        static::oneAtATime("$kind/{$entry['record_id']}", function () use ($entry, $kind, $send) {
            [$reason, $payload] = static::plan($entry);
            if ($reason !== null) {
                throw static::conflict($reason);
            }
            ChangeLog::undoing((int)$entry['id'], false, fn() => $send("$kind/{$entry['record_id']}", Verbs::PATCH, $payload));
        });

        return $answer + ['changes' => static::turned($entry['changes'])];
    }

    /**
     * Takes back all that the action of an entry changed and that was not taken back before.
     *
     * @return array{undone: bool, id: int, entries: int[], records: array, removed: array}
     * @throws NotFoundException|ConflictResourceException|\DreamFactory\Core\Exceptions\RestException
     */
    public static function undoAction(int $id, callable $send): array
    {
        $rows = ChangeLogActions::of($id);
        if (!$rows) {
            throw new NotFoundException("There is no entry $id in the change log.");
        }
        $steps = static::steps($rows, static::undone([$rows]));
        $records = [];
        foreach ($steps as $step) {
            if ($step['type'] !== 'masking' && isset(static::KINDS[$step['type']])) {
                $records[] = static::KINDS[$step['type']][0] . '/' . $step['record_id'];
            }
        }
        sort($records); // two of them take the locks in the same order
        $do = function () use ($rows, $send) {
            $steps = static::steps($rows, static::undone([$rows]));
            [$reason, $plans] = static::planAction($steps, $rows);
            if ($reason !== null) {
                throw static::conflict($reason);
            }
            $done = [];
            foreach ($plans as $i => [$resource, $verb, $payload]) {
                try {
                    ChangeLog::undoing(max($steps[$i]['ids']), true, fn() => $send($resource, $verb, $payload));
                } catch (RestException $e) {
                    if ($done) {
                        // each record is saved on its own: say which are back
                        $context = (array)$e->getContext() + ['taken_back' => array_merge(...$done)];
                        throw new RestException($e->getStatusCode(), $e->getMessage(), $e->getCode(), $e, $context);
                    }
                    throw $e;
                }
                $done[] = $steps[$i]['ids'];
            }

            return $steps;
        };
        foreach (array_reverse(array_unique($records)) as $record) {
            $inner = $do;
            $do = function () use ($record, $inner) {
                $steps = null;
                static::oneAtATime($record, function () use ($inner, &$steps) {
                    $steps = $inner();
                });

                return $steps;
            };
        }
        $steps = $do();
        $names = static fn(array $steps) => array_values(array_map(static fn($step) => array_intersect_key($step, array_flip(['type', 'record_id', 'name'])), $steps));
        $ids = array_merge(...array_column($steps, 'ids'));
        rsort($ids);

        return [
            'undone'  => true,
            'id'      => $id,
            'entries' => $ids,
            'records' => $names($steps),
            'removed' => $names(array_filter($steps, static fn($step) => $step['action'] === ChangeLog::CREATED)),
        ];
    }

    /**
     * Whether actions can be taken back now. Says nothing about who may.
     *
     * @param array $actions the rows of each, newest first
     * @param array $undone  undone()
     *
     * @return array by the same keys: possible, reason, removes (records that would be removed), columns and needs_super_admin
     */
    public static function ofActions(array $actions, array $undone): array
    {
        $out = $steps = $groups = [];
        foreach ($actions as $i => $rows) {
            $steps[$i] = static::steps($rows, $undone);
            foreach ($steps[$i] as $step) {
                if ($step['type'] === 'masking') {
                    $groups[$i] = $step;
                }
            }
        }
        $masking = static::maskingTogether($groups);
        foreach ($actions as $i => $rows) {
            [$reason] = static::planAction($steps[$i], $rows, $masking[$i] ?? null);
            $removes = array_filter($steps[$i], static fn($step) => $step['action'] === ChangeLog::CREATED);
            $out[$i] = [
                'possible'          => $reason === null,
                'reason'            => $reason,
                'removes'           => array_values(array_map(static fn($step) => array_intersect_key($step, array_flip(['type', 'record_id', 'name'])), $reason === null ? $removes : [])),
                'columns'           => $masking[$i]['columns'] ?? 0,
                'needs_super_admin' => $reason === null && !empty($masking[$i]['needs_super_admin']),
            ];
        }

        return $out;
    }

    /**
     * ChangeLogActions::undone(), and what data masking knows of its own part: taking that back changes nothing for
     * anybody, and so is no entry here, when the key or role it was about goes as well.
     *
     * `after_seconds`: how long the change stood; `tried`: a few minutes at most.
     *
     * @param array<int, object[]> $actions the rows of each action
     */
    public static function undone(array $actions): array
    {
        $undone = ChangeLogActions::undone($actions);
        $steps = [];
        foreach ($actions as $i => $rows) {
            foreach (static::steps($rows, $undone) as $step) {
                if ($step['type'] === 'masking') {
                    $steps[$i] = $step;
                }
            }
        }
        foreach (static::maskingTogether($steps) as $i => $masking) {
            if (!empty($masking['undone'])) {
                $by = $masking['undone'];
                $one = ['id' => null, 'at' => gmdate('Y-m-d H:i:s', (int)strtotime($by['at'])), 'actor_id' => $by['actor_id'], 'actor' => $by['actor'], 'note' => $by['note'] ?? null];
                $undone += array_fill_keys($steps[$i]['ids'], $one);
            }
        }
        foreach ($actions as $rows) {
            $rest = array_filter($rows, static fn($row) => !in_array($row->record_type, static::ALONGSIDE, true));
            $first = $rest ? reset($rest) : null;
            if ($first && count($rest) < count($rows) && !array_filter($rest, static fn($row) => !isset($undone[$row->id]))) {
                $undone += array_fill_keys(array_map(static fn($row) => (int)$row->id, $rows), $undone[$first->id]);
            }
        }
        foreach ($actions as $rows) {
            foreach ($rows as $row) {
                if (isset($undone[$row->id])) {
                    $stood = max(0, (int)strtotime($undone[$row->id]['at']) - (int)strtotime((string)$row->at));
                    $undone[$row->id] += ['after_seconds' => $stood, 'tried' => $stood <= ChangeLog::TRIED];
                }
            }
        }

        return $undone;
    }

    /**
     * What an action changed of each record in all, the last first, without what was taken back.
     *
     * @return array entries of ChangeLogReport with `ids`: the rows they are made of
     */
    protected static function steps(array $rows, array $undone): array
    {
        $by = [];
        $rest = array_filter($rows, static fn($row) => !in_array($row->record_type, static::ALONGSIDE, true));
        foreach ($rest ?: $rows as $row) {
            if (!isset($undone[$row->id])) {
                $by[ChangeLogActions::record($row)][] = $row;
            }
        }
        $steps = [];
        foreach ($by as $of) {
            $entry = null;
            $entries = array_map([ChangeLogReport::class, 'entry'], $of);
            $removed = array_filter($entries, static fn($one) => $one['action'] === ChangeLog::DELETED);
            foreach ($entries as $one) {
                $entry = $entry && $entry['type'] !== 'masking' ? ChangeLogReport::merged($one, $entry) : $entry ?? $one;
            }
            if ($entry['type'] !== 'masking') {
                if ($removed) {
                    $entry['action'] = ChangeLog::DELETED;
                }
                $entry['changes'] = array_values(array_filter($entry['changes'], static fn($line) =>
                    !array_key_exists('old', $line) || !array_key_exists('new', $line) || $line['old'] !== $line['new']));
            }
            $steps[] = $entry + ['ids' => array_map(static fn($row) => (int)$row->id, $of), 'rows' => $entries];
        }

        return $steps;
    }

    /**
     * @param array      $steps   steps()
     * @param object[]   $rows    all entries of the action
     * @param array|null $masking what data masking says of its part, when it was asked already
     *
     * @return array{0: string|null, 1: array} why it is not possible, and by the keys of $steps: resource, verb and payload
     */
    protected static function planAction(array $steps, array $rows, ?array $masking = null): array
    {
        if (!$steps) {
            return [static::TAKEN_BACK, []];
        }
        $plans = [];
        $ids = array_map(static fn($row) => (int)$row->id, $rows);
        $made = [];
        foreach ($steps as $step) {
            if ($step['type'] === 'role') {
                $made[static::ROLE_WITH_IT][] = (int)$step['record_id'];
            }
            if ($step['action'] === ChangeLog::CREATED) {
                $made[$step['type']][] = (int)$step['record_id'];
            } elseif ($step['type'] === 'key' && in_array('role_id', array_column($step['changes'], 'field'), true)) {
                $made[static::GETS_ITS_ROLE_BACK][] = (int)$step['record_id'];
            }
        }
        foreach ($steps as $i => $step) {
            if ($step['type'] === 'masking') {
                $masking ??= static::maskingTogether([$step])[0];
                if (!$masking['possible']) {
                    return [$masking['reason'], []];
                }
                $plans[$i] = ["data_masking/activity/{$masking['id']}/undo", Verbs::POST, ['whole' => true] + static::why()];
                continue;
            }
            $resource = static::KINDS[$step['type']][0] ?? '';
            if ($step['action'] === ChangeLog::CREATED) {
                $reason = static::removable($step, $made, $ids);
                $plans[$i] = ["$resource/{$step['record_id']}", Verbs::DELETE, []];
            } elseif ($step['action'] === ChangeLog::CHANGED && !$step['changes']) {
                $reason = null; // it is as it was
            } else {
                [$reason, $payload] = static::plan($step, $ids);
                $plans[$i] = ["$resource/{$step['record_id']}", Verbs::PATCH, $payload];
            }
            if ($reason !== null) {
                return [$reason, []];
            }
        }

        // records are removed last, those that need others before these
        $order = static fn($i) => $plans[$i][1] !== Verbs::DELETE ? 0 : array_search($steps[$i]['type'], ['limit', 'mcp', 'key', 'role'], true) + 1;
        uksort($plans, static fn($a, $b) => [$order($a), $a] <=> [$order($b), $b]);

        return $plans ? [null, $plans] : [static::NOT_KEPT, []];
    }

    /**
     * Whether a record the action made can go again.
     *
     * @param array $made by type: ids of the records it made, and of keys that get their role back
     * @param int[] $ids  its entries
     */
    protected static function removable(array $step, array $made, array $ids): ?string
    {
        $class = static::KINDS[$step['type']][1] ?? '';
        if (!in_array($step['type'], static::REMOVED, true) || !class_exists($class)) {
            return static::NOT_KEPT;
        }
        $id = (int)$step['record_id'];
        if (!$class::whereKey($id)->exists()) {
            return static::GONE;
        }
        if ($step['type'] === 'mcp' && (AiClient::current()['service'] ?? null) === $id) {
            return static::IN_USE; // by the client that asks for this
        }
        $newer = DB::table(ChangeLog::TABLE)->where('id', '>', min($ids))->whereNotIn('id', $ids)
            ->where(['record_type' => $step['type'], 'record_id' => (string)$id]);
        foreach ($newer->whereNotIn('id', static::settled($newer))->pluck('changes') as $changes) {
            // A link that hands over the key changes nothing about it, and ends with it.
            if (array_diff(array_column((array)json_decode((string)$changes, true), 'field') ?: [''], ['link'])) {
                return static::CHANGED_SINCE;
            }
        }
        foreach (static::USES[$step['type']] ?? [] as $use) {
            [$table, $field, $kind, $names] = $use + [2 => null, 3 => 'id'];
            if (Schema::hasTable($table) && Schema::hasColumn($table, $field) && DB::table($table)->where($field, $id)
                ->when($kind, static fn($query) => $query->whereNotIn($names, array_merge($made[$kind] ?? [], $table === 'app' ? $made[static::GETS_ITS_ROLE_BACK] ?? [] : [])))->exists()) {
                return static::IN_USE;
            }
        }

        return null;
    }

    /**
     * @param array $steps the part of data masking of several actions
     *
     * @return array by the same keys: possible, reason, columns, needs_super_admin, and id: one of its entries
     */
    protected static function maskingTogether(array $steps): array
    {
        $no = ['possible' => false, 'reason' => static::NOT_KEPT, 'columns' => 0, 'needs_super_admin' => false, 'id' => null];
        $all = $asked = $of = [];
        foreach ($steps as $i => $step) {
            foreach ($step['rows'] as $entry) {
                $asked[] = $entry;
                $of[] = $i;
            }
        }
        foreach ($asked ? static::activitiesOf($asked, true) : [] as $n => $ids) {
            $all[$of[$n]] = array_merge($all[$of[$n]] ?? [], $ids);
        }
        $all = array_filter(array_map(static fn($ids) => array_values(array_unique($ids)), $all));
        $known = $all && method_exists(static::$masking, 'possibleTogether') ? (new static::$masking())->possibleTogether($all) : [];
        $out = [];
        foreach ($steps as $i => $step) {
            $out[$i] = isset($known[$i]) ? ['id' => max($all[$i])] + $known[$i] : $no;
        }

        return $out;
    }

    /** Two that take back changes of the same record wait for each other, where the cache has locks. */
    protected static function oneAtATime(string $record, callable $do): void
    {
        if (!Cache::getStore() instanceof LockProvider) {
            $do();

            return;
        }
        try {
            Cache::lock('system.change_log.undo.' . $record, 30)->block(10, $do);
        } catch (LockTimeoutException $e) {
            throw static::conflict(static::CHANGED_SINCE);
        }
    }

    /**
     * Whether entries can be taken back now. Says nothing about who may.
     *
     * @param array $entries of ChangeLogReport
     *
     * @return array the entries with `undo`: possible, reason, and for data masking needs_super_admin and columns: how many
     *               decisions about columns go back together
     */
    public static function withUndo(array $entries): array
    {
        $rows = [];
        foreach ($entries as $i => $entry) {
            if ($entry['type'] === 'masking') {
                $rows[$i] = $entry;
                continue;
            }
            [$reason] = static::plan($entry);
            $entries[$i]['undo'] = ['possible' => $reason === null, 'reason' => $reason];
        }
        $rows = static::activitiesOf($rows);
        $ids = array_unique(array_filter($rows));
        $known = $ids
            ? (new static::$masking())->possible(DB::table('dm_activity')->whereIn('id', $ids)->get(['id', 'meta'])->all())
            : [];
        foreach ($rows as $i => $id) {
            $undo = $known[$id] ?? null;
            $entries[$i]['undo'] = $undo
                ? array_intersect_key($undo, array_flip(['possible', 'reason', 'columns', 'needs_super_admin']))
                : ['possible' => false, 'reason' => static::NOT_KEPT];
        }

        return $entries;
    }

    /**
     * What to send to take an entry back.
     *
     * @param int[] $with entries that are taken back together with it
     *
     * @return array{0: string|null, 1: array} the reason why it is not possible, and the payload
     */
    protected static function plan(array $entry, array $with = []): array
    {
        [$resource, $class, $fields, $kinds] = static::KINDS[$entry['type']] ?? [null, null, [], []];
        if ($resource === null || $entry['action'] !== ChangeLog::CHANGED || !$entry['changes'] || !class_exists($class) ||
            count($entry['changes']) >= ChangeLog::MAX_LINES // there may have been more
        ) {
            return [static::NOT_KEPT, []];
        }
        foreach ($entry['changes'] as $line) {
            $allowed = array_key_exists('id', $line) ? $kinds : $fields;
            if (!in_array($line['field'], $allowed, true) || !static::isWhole($line)) {
                return [static::NOT_KEPT, []];
            }
        }
        $model = $class::find($entry['record_id']);
        if (!$model) {
            return [static::GONE, []];
        }
        $payload = [];
        foreach ($entry['changes'] as $line) {
            [$reason, $value] = array_key_exists('id', $line)
                ? static::row($line, (int)$entry['record_id'])
                : static::field($entry['type'], $line, $model);
            if ($reason !== null) {
                return [$reason, []];
            }
            if (array_key_exists('id', $line)) {
                $payload[static::ROWS[$line['field']][0]][] = $value;
            } else {
                $payload[$line['field']] = $value;
            }
        }

        if ($entry['type'] === ChargedRows::RECORD && $payload['show_rows']) {
            return [static::NOT_ACKNOWLEDGED, []];
        }

        return static::hasNewer($entry, $with) ? [static::CHANGED_SINCE, []] : [null, $payload];
    }

    /** Whether both values are written in full. */
    protected static function isWhole(array $line): bool
    {
        if (array_diff_key($line, array_flip(['field', 'id', 'old', 'new', 'old_name', 'new_name'])) ||
            !array_key_exists('old', $line) || !array_key_exists('new', $line)
        ) {
            return false; // secret, a number of lines, a part of a list
        }
        if (isset($line['id']) ? $line['old'] === null && $line['new'] === null : is_array($line['old']) || is_array($line['new'])) {
            return false; // a row that came and went; a text that is written as the list it looks like
        }
        $whole = true;
        $values = [$line['old'], $line['new']];
        array_walk_recursive($values, function ($value) use (&$whole) {
            // cut, masked, or with a sign that could not be written
            $whole = $whole && !(is_string($value) && preg_match('~…$|' . preg_quote(ChangeLogFields::MASK) . '|\x{FFFD}~u', $value) !== 0);
        });

        return $whole;
    }

    /** @return array{0: string|null, 1: mixed} */
    protected static function field(string $type, array $line, Model $model): array
    {
        $now = ChangeLogFields::model($model, null, $model->getRawOriginal(), [$line['field']])[0] ?? null;
        if ($now && $type === 'limit') {
            $now = ChangeLog::withPeriod(['old' => null] + $now);
        }
        if (ChangeLogFields::digest($now['new'] ?? null) !== ChangeLogFields::digest($line['new'])) {
            return [static::CHANGED_SINCE, null];
        }

        return [static::isThere([$line['field'] => $line['old']]) ? null : static::GONE, $line['old']];
    }

    /** @return array{0: string|null, 1: mixed} */
    protected static function row(array $line, int $parent): array
    {
        [, $table, $owner, $written] = static::ROWS[$line['field']];
        // a row that was added without filter_op has the default of the column since
        $alike = fn(array $row) => ChangeLogFields::digest(
            array_key_exists('filter_op', $row) ? ['filter_op' => strtoupper($row['filter_op'] ?? 'and')] + $row : $row
        );
        $write = fn($row) => $alike(ChangeLogFields::row($line['field'], 0, null, ChangeLog::$written($row))['new']);
        $plain = function (?array $row): ?array {
            // the log adds the names of what a row points to
            return $row === null ? null : array_diff_key($row, ['service' => 1, 'app' => 1, 'role' => 1]);
        };
        [$old, $new] = [$plain($line['old']), $plain($line['new'])];
        $now = DB::table($table)->where('id', $line['id'])->where($owner, $parent)->first();
        if ($new === null) {
            foreach (DB::table($table)->where($owner, $parent)->get() as $other) {
                $same = $line['field'] === 'app_role'
                    ? (int)$other->app_id === (int)$old['app_id']
                    : $write($other) === $alike($old);
                if ($same) {
                    return [static::CHANGED_SINCE, null]; // it was added again
                }
            }

            return [static::isThere($old) ? null : static::GONE, $old];
        }
        // Saved once more without a change, a record may have the same row under another id.
        $now ??= DB::table($table)->where($owner, $parent)->orderBy('id')->get()
            ->first(static fn($other) => $write($other) === $alike($new));
        if (!$now || $write($now) !== $alike($new)) {
            return [static::CHANGED_SINCE, null];
        }
        if ($old === null) {
            return [null, ['id' => (int)$now->id, $owner => null]]; // takes the row out
        }

        return [static::isThere($old) ? null : static::GONE, ['id' => (int)$now->id] + $old];
    }

    /** Whether the records that these values point to exist. */
    protected static function isThere(array $values): bool
    {
        foreach (static::REFERENCES as $field => $table) {
            if (!empty($values[$field]) && !DB::table($table)->where('id', $values[$field])->exists()) {
                return false;
            }
        }

        return true;
    }

    /** Whether a newer entry of the record has one of the fields, also when it ended with the same value. */
    protected static function hasNewer(array $entry, array $with = []): bool
    {
        $of = fn(array $line) => $line['field'] . '#' . ($line['id'] ?? '');
        $mine = array_map($of, $entry['changes']);
        $newer = DB::table(ChangeLog::TABLE)->where('id', '>', $with ? min($with) : $entry['id'])
            ->when($with, static fn($query) => $query->whereNotIn('id', $with))
            ->whereIn('record_type', in_array($entry['type'], ['user', 'admin'], true) ? ['user', 'admin'] : [$entry['type']])
            ->where('record_id', (string)$entry['record_id']);
        $newer->whereNotIn('id', static::settled($newer));
        foreach ($newer->orderBy('id')->select(['id', 'changes'])->lazyById(200) as $row) {
            $lines = (array)json_decode((string)$row->changes, true);
            if (count($lines) >= ChangeLog::MAX_LINES || array_intersect($mine, array_map($of, $lines))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Entries that change nothing any more: one that was taken back, and the one that took it back. Only where both are
     * among these, all that went back with them too.
     *
     * @param \Illuminate\Database\Query\Builder $newer entries of one record; it is not changed
     *
     * @return int[]
     */
    protected static function settled($newer): array
    {
        if (!ChangeLogActions::hasActions()) {
            return [];
        }
        $undoing = (clone $newer)->whereNotNull('undoes')->pluck('undoes', 'id')->all();
        if (!$undoing) {
            return [];
        }
        // An entry with a + stands for its action, which is read as a whole.
        $taken = DB::table(ChangeLog::TABLE)->whereIn('id', array_unique(array_map('intval', $undoing)))->get()->all();
        $actions = [];
        foreach (ChangeLogActions::with($taken) as $rows) {
            $actions[$rows[0]->id] = $rows;
        }
        $back = [];
        foreach (ChangeLogActions::undone($actions) as $id => $by) {
            $back[$by['id']][] = $id;
        }
        $back = array_intersect_key($back, $undoing);
        $here = $back ? (clone $newer)->whereIn('id', array_merge(...array_values($back)))->pluck('id')->all() : [];
        $settled = [];
        foreach ($back as $by => $ids) {
            if (!array_diff($ids, $here)) {
                array_push($settled, $by, ...$ids);
            }
        }

        return $settled;
    }

    /**
     * The entries of the activity log of data masking that tell of the same changes.
     *
     * @param bool $all one of each change they made, instead of the one entry when it is one
     *
     * @return array<int, int|int[]|null> by the keys of $entries
     */
    protected static function activitiesOf(array $entries, bool $all = false): array
    {
        $found = array_fill_keys(array_keys($entries), $all ? [] : null);
        $asked = [];
        foreach ($entries as $i => $entry) {
            if ($entry['batch']) {
                $column = $entry['record_id'] === 'settings' ? null : (string)$entry['record_id'];
                $asked[$i] = [(string)$entry['batch'], $entry['actor_id'], (int)strtotime($entry['at'] . ' UTC'), $column];
            }
        }
        if (!$asked || !class_exists(static::$masking) || !Schema::hasTable('dm_activity')) {
            return $found;
        }

        if ($all && !method_exists(static::$masking, 'allOf')) {
            return $found; // an older data masking
        }

        return array_replace($found, $all ? static::$masking::allOf($asked) : static::$masking::entriesOf($asked));
    }

    /** The lines as the entry of taking them back will have them. */
    protected static function turned(array $lines): array
    {
        return array_map(function (array $line) {
            $turned = $line;
            foreach ([['old', 'new'], ['new', 'old'], ['old_name', 'new_name'], ['new_name', 'old_name']] as [$from, $to]) {
                unset($turned[$to]);
                if (array_key_exists($from, $line)) {
                    $turned[$to] = $line[$from];
                }
            }

            return $turned;
        }, $lines);
    }

    /** @return array{reason?: string} for data masking, which keeps it with its own entries */
    protected static function why(): array
    {
        return array_filter(['reason' => ChangeLog::note()]);
    }

    protected static function conflict(string $reason): ConflictResourceException
    {
        return new ConflictResourceException(static::MESSAGES[$reason], null, null, ['reason' => $reason]);
    }
}
