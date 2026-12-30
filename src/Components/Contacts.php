<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Exceptions\RestException;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * People who own a key or decide about an API: a name, an address and a deputy, with or without an account here
 * (system/contact).
 */
class Contacts
{
    const TABLE = 'system_contact';
    const OWNERS = 'app_owner';

    /** Name of the record in the change log. */
    const TYPE = 'contact';

    /** Longest name, address and note. */
    const LENGTHS = ['name' => 120, 'email' => 190, 'note' => 200];

    /**
     * What a contact may be needed for, beside keys: tables of other packages, the column with the contact and what
     * has to hold for the row, and a column with the time until which it counts. A contact somebody still needs is not
     * removed.
     */
    const USES = [
        'decider'  => ['dm_decider', 'contact_id', [], null],
        'question' => ['dm_question', 'contact_id', ['state' => 'open'], 'answer_by'],
    ];

    public static function available(): bool
    {
        return Schema::hasTable(static::TABLE) && Schema::hasTable(static::OWNERS);
    }

    /** All of them by name, or the one with this id. */
    public static function listed(?int $id = null): array
    {
        $rows = static::present()->leftJoin(static::TABLE . ' as d', static fn($join) => $join->on('d.id', '=', 'c.deputy_id')->whereNull('d.removed_at'))
            ->when($id !== null, static fn($query) => $query->where('c.id', $id))
            ->get(['c.id', 'c.name', 'c.email', 'c.note', 'c.user_id', 'd.id as deputy_id', 'd.name as deputy']);
        $apps = [];
        foreach (DB::table(static::OWNERS . ' as o')->join('app as a', 'a.id', '=', 'o.app_id')
            ->when($id !== null, static fn($query) => $query->where('o.contact_id', $id))
            ->orderBy('o.app_id')->get(['o.app_id', 'o.contact_id', 'o.app_made_at', 'a.created_date']) as $row) {
            if (static::sameKey($row->app_made_at, static::madeAt($row->created_date))) {
                $apps[(int)$row->contact_id][] = (int)$row->app_id;
            }
        }
        $contacts = $rows->map(static fn(object $row) => [
            'id'      => (int)$row->id,
            'name'    => (string)$row->name,
            'email'   => $row->email,
            'note'    => $row->note,
            'user_id' => $row->user_id === null ? null : (int)$row->user_id,
            'deputy'  => $row->deputy_id === null ? null : ['id' => (int)$row->deputy_id, 'name' => (string)$row->deputy],
            'apps'    => $apps[(int)$row->id] ?? [],
        ])->all();
        usort($contacts, static fn($a, $b) => strnatcasecmp($a['name'], $b['name']) ?: $a['id'] <=> $b['id']);

        return $contacts;
    }

    /** @throws RestException 404 */
    public static function get(int $id): array
    {
        return static::listed($id)[0] ?? throw RuleError::of(404, 'contact', "There is no contact $id.");
    }

    /**
     * Who owns which key.
     *
     * @return array<int, object> by app id; none while the tables are missing
     */
    public static function owners(): array
    {
        // made after the table of the contacts, and removed before it
        if (!Schema::hasTable(static::OWNERS)) {
            return [];
        }

        return DB::table(static::OWNERS . ' as o')->join(static::TABLE . ' as c', 'c.id', '=', 'o.contact_id')
            ->leftJoin(static::TABLE . ' as d', static fn($join) => $join->on('d.id', '=', 'c.deputy_id')->whereNull('d.removed_at'))
            ->whereNull('c.removed_at')
            ->get(['o.app_id', 'o.app_made_at', 'c.id', 'c.name', 'd.name as deputy'])->keyBy('app_id')->all();
    }

    /**
     * @param array<int, object> $owners from owners()
     * @param string|null        $madeAt when the key was made, UTC
     *
     * @return array{contact_id: int, name: string, deputy: ?string}|null null for a key without one, also when the owner is
     *         that of a deleted key which had this id
     */
    public static function ownerIn(array $owners, int $appId, ?string $madeAt): ?array
    {
        $owner = $owners[$appId] ?? null;

        return $owner && static::sameKey($owner->app_made_at, $madeAt)
            ? ['contact_id' => (int)$owner->id, 'name' => (string)$owner->name, 'deputy' => $owner->deputy]
            : null;
    }

    /** @throws RestException */
    public static function create(array $given): array
    {
        if (!isset($given['name'])) {
            throw RuleError::of(400, 'name', "Send 'name', what people call this person.");
        }
        $now = static::now();
        $fields = static::checked($given, null) + ['email' => null, 'note' => null, 'user_id' => null, 'deputy_id' => null];
        $id = (int)DB::table(static::TABLE)->insertGetId($fields + ['created_at' => $now, 'updated_at' => $now]);
        static::note($id, $fields['name'], ChangeLog::CREATED, [], static::told($fields));

        return static::get($id);
    }

    /** @throws RestException */
    public static function change(int $id, array $given): array
    {
        $fields = static::checked($given, $id);

        return DB::transaction(static function () use ($id, $fields) {
            $old = (array)static::present()->where('c.id', $id)->lockForUpdate()->first(['c.name', 'c.email', 'c.note', 'c.user_id', 'c.deputy_id']);
            if (!$old) {
                throw RuleError::of(404, 'contact', "There is no contact $id.");
            }
            $fields = array_filter($fields, static fn($value, $field) => (string)$value !== (string)$old[$field], ARRAY_FILTER_USE_BOTH);
            if ($fields) {
                DB::table(static::TABLE)->where('id', $id)->update($fields + ['updated_at' => static::now()]);
                static::note($id, $fields['name'] ?? $old['name'], ChangeLog::CHANGED, static::told(array_intersect_key($old, $fields)), static::told($fields));
            }

            return static::get($id);
        });
    }

    /**
     * Takes a contact out of the lists. The row stays: answers that were given name it.
     *
     * @throws RestException 409 `in_use` when it still decides about an API or has an open question
     */
    public static function remove(int $id): array
    {
        return DB::transaction(static function () use ($id) {
            $contact = static::get($id);
            if ($uses = static::uses($id)) {
                throw RuleError::of(409, 'in_use', "{$contact['name']} is still needed. Name somebody else first.", ['uses' => $uses]);
            }
            $now = static::now();
            if (DB::table(static::TABLE)->where('id', $id)->whereNull('removed_at')->update(['removed_at' => $now, 'updated_at' => $now])) {
                DB::table(static::OWNERS)->where('contact_id', $id)->delete();
                static::note($id, $contact['name'], ChangeLog::DELETED, static::told(['name' => $contact['name']]), []);
            }

            return ['id' => $id];
        });
    }

    /** Of two at the same time the later one stands. */
    protected static function enter(int $appId, array $row): void
    {
        $entry = DB::table(static::OWNERS)->where('app_id', $appId);
        if (!(clone $entry)->exists()) {
            try {
                // in a transaction of its own: on PostgreSQL the one around it could not go on after an error
                DB::transaction(static fn() => DB::table(static::OWNERS)->insert(['app_id' => $appId] + $row));

                return;
            } catch (UniqueConstraintViolationException) {
            }
        }
        $entry->update($row);
    }

    /** @return array<string, int[]> ids of the APIs a contact decides about, and of the questions that wait for it */
    public static function uses(int $id): array
    {
        $uses = [];
        foreach (static::USES as $what => [$table, $column, $where, $until]) {
            if (Schema::hasTable($table)) {
                $of = DB::table($table)->where($column, $id)->where($where)
                    ->when($until, static fn($query) => $query->where($until, '>=', now()->utc()->format('Y-m-d H:i:s')))->orderBy('id')->pluck($what === 'decider' ? 'service_id' : 'id')->all();
                if ($of) {
                    $uses[$what] = array_map('intval', $of);
                }
            }
        }

        return $uses;
    }

    /**
     * Says who owns a key; null: nobody.
     *
     * @throws RestException
     */
    public static function own(int $appId, ?int $contactId): array
    {
        $app = DB::table('app')->where('id', $appId)->first(['id', 'name', 'created_date']);
        if (!$app) {
            throw RuleError::of(404, 'app', "There is no key $appId.");
        }
        if (preg_match('/^agent:\d+$/D', (string)$app->name)) {
            throw RuleError::of(409, 'agent', 'This key is of an agent. Its owner is the account that is entered with the agent.');
        }
        if ($contactId !== null) {
            static::get($contactId);
        }
        $madeAt = static::madeAt($app->created_date);

        return DB::transaction(static function () use ($app, $contactId, $madeAt) {
            $appId = (int)$app->id;
            $before = DB::table(static::OWNERS . ' as o')->join(static::TABLE . ' as c', 'c.id', '=', 'o.contact_id')
                ->where('o.app_id', $appId)->lockForUpdate()->first(['o.contact_id', 'o.app_made_at', 'c.name']);
            $was = $before && static::sameKey($before->app_made_at, $madeAt) ? $before : null;
            if ($contactId === null) {
                DB::table(static::OWNERS)->where('app_id', $appId)->delete();
            } else {
                $row = ['contact_id' => $contactId, 'app_made_at' => $madeAt === null ? null : static::stored($madeAt), 'updated_at' => static::now()];
                static::enter($appId, $row);
            }
            $owner = $contactId === null ? null : static::get($contactId);
            if (($was ? (int)$was->contact_id : null) !== $contactId) {
                ChangeLog::record('key', $appId, (string)$app->name, ChangeLog::CHANGED, [
                    ['field' => 'owner', 'old' => $was->name ?? null, 'new' => $owner['name'] ?? null],
                ]);
            }

            return ['app_id' => $appId, 'owner' => $owner ? ['contact_id' => $owner['id'], 'name' => $owner['name'], 'deputy' => $owner['deputy']['name'] ?? null] : null];
        });
    }

    public static function present(): Builder
    {
        return DB::table(static::TABLE . ' as c')->whereNull('c.removed_at');
    }

    /** @throws RestException 400 */
    protected static function checked(array $given, ?int $id): array
    {
        $fields = [];
        foreach (static::LENGTHS as $field => $length) {
            if (!array_key_exists($field, $given)) {
                continue;
            }
            $value = $given[$field];
            if ($value !== null && !is_string($value)) {
                throw RuleError::of(400, $field, "'$field' is a text.");
            }
            $value = trim((string)preg_replace('/[\s\p{C}]+/u', ' ', mb_scrub((string)$value)));
            if (mb_strlen($value) > $length) {
                throw RuleError::of(400, $field, "'$field' has at most $length characters.");
            }
            if ($field === 'name' && $value === '') {
                throw RuleError::of(400, 'name', "Send 'name', what people call this person.");
            }
            if ($field === 'email' && $value !== '' && !filter_var($value, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE)) {
                throw RuleError::of(400, 'email', "'email' is not an email address.");
            }
            $fields[$field] = $value === '' ? null : $value;
        }
        if (array_key_exists('user_id', $given)) {
            $fields['user_id'] = static::id($given, 'user_id');
            if ($fields['user_id'] !== null && !DB::table('user')->where('id', $fields['user_id'])->exists()) {
                throw RuleError::of(400, 'user_id', "There is no account {$fields['user_id']}.");
            }
        }
        if (array_key_exists('deputy_id', $given)) {
            $fields['deputy_id'] = static::id($given, 'deputy_id');
            if ($fields['deputy_id'] !== null) {
                static::checkDeputy($fields['deputy_id'], $id);
            }
        }

        return $fields;
    }

    protected static function id(array $given, string $field): ?int
    {
        if ($given[$field] === null) {
            return null;
        }
        $id = is_int($given[$field]) || is_string($given[$field]) ? filter_var($given[$field], FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        return $id ?: throw RuleError::of(400, $field, "'$field' is an id or null.");
    }

    /** @throws RestException 400 when somebody would stand in for themselves, also over others */
    protected static function checkDeputy(int $deputyId, ?int $id): void
    {
        $deputies = static::present()->pluck('c.deputy_id', 'c.id')->all();
        if (!array_key_exists($deputyId, $deputies)) {
            throw RuleError::of(400, 'deputy_id', "There is no contact $deputyId.");
        }
        $seen = [];
        for ($next = $deputyId; $next !== null && !isset($seen[$next]); $next = isset($deputies[$next]) ? (int)$deputies[$next] : null) {
            if ($next === $id) {
                throw RuleError::of(400, 'deputy_id', $deputyId === $id ? 'Somebody cannot be their own deputy.' : 'This would lead back to the same person.');
            }
            $seen[$next] = true;
        }
    }

    /** Names of people and accounts instead of their numbers, for the change log. */
    protected static function told(array $fields): array
    {
        if (array_key_exists('deputy_id', $fields)) {
            $fields['deputy'] = $fields['deputy_id'] === null ? null : DB::table(static::TABLE)->where('id', $fields['deputy_id'])->value('name');
        }
        if (array_key_exists('user_id', $fields)) {
            $fields['account'] = $fields['user_id'] === null ? null : DB::table('user')->where('id', $fields['user_id'])->value('name');
        }
        unset($fields['deputy_id'], $fields['user_id']);

        return $fields;
    }

    protected static function note(int $id, string $name, string $action, array $old, array $new): void
    {
        $changes = [];
        foreach (array_keys($old + $new) as $field) {
            if (($old[$field] ?? null) !== ($new[$field] ?? null)) {
                $changes[] = ['field' => $field, 'old' => $old[$field] ?? null, 'new' => $new[$field] ?? null];
            }
        }
        ChangeLog::record(static::TYPE, $id, $name, $action, $changes);
    }

    /** The time of a key is in the time zone of the application, the one kept with its owner is UTC. */
    protected static function madeAt($created): ?string
    {
        return $created ? Carbon::parse((string)$created, config('app.timezone'))->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }

    protected static function stored(string $time): string
    {
        return strtr($time, ['T' => ' ', 'Z' => '']);
    }

    /** Whether a time kept with an owner is the one of this key. Some databases return fractions of a second. */
    protected static function sameKey($kept, ?string $madeAt): bool
    {
        return $kept === null || $madeAt === null || substr((string)$kept, 0, 19) === static::stored($madeAt);
    }

    protected static function now(): string
    {
        return gmdate('Y-m-d H:i:s', now()->getTimestamp());
    }
}
