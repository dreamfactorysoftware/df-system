<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\System\Contracts\RulePart;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Makes a draft so: all of it, or nothing.
 *
 * Each step is the person's own call to system/role, app, limit and contact, with the rights and checks of doing it by
 * hand, all of them in one transaction of the system database. All of it is one action in the change log and can be taken
 * back there as a whole.
 */
final class DraftApply
{
    /** Where the draft is in the change log: `resource` of ChangeLog::started(), so that masking is looked at as well. */
    private const LOGGED_AS = 'data_masking/callers';

    private AllOrNothing $all;

    private DraftCheck $check;

    /** @var array<string, array> */
    private array $made = [];

    /** @var array<string, ?int> */
    private array $roles = [];

    private function __construct(private readonly Draft $draft, private readonly string $seen, private readonly string $service)
    {
    }

    /**
     * @param string      $seen of DraftCheck::result(), as the person saw it
     * @param string|null $note why, for the change log; else what the draft says
     *
     * @return array{applied: bool, change_id: string, made: array<string, array>}
     * @throws RestException nothing was changed
     */
    public static function run(Draft $draft, string $seen, ?string $note = null, string $service = 'system'): array
    {
        @set_time_limit(0); // many tables take longer than a page may, and the answer has to say how it ended
        $apply = new self($draft, $seen, $service);
        $change = ChangeLog::actionId() ?? 'draft-' . Str::uuid();
        $note = ChangeLogFields::sentence($note ?? $draft->note() ?? '', ChangeLog::NOTE_LENGTH) ?: null;
        ChangeLog::by(['action' => $change, 'note' => $note], static function () use ($apply, $draft, $note) {
            $do = static function () use ($apply, $draft, $note): array {
                // begun within by(), as what is watched from here on belongs to the action too
                $writes = ChangeLog::started(Verbs::POST, $draft->data ? self::LOGGED_AS : 'rule_draft', $note);
                try {
                    AllOrNothing::run($apply->steps(...), $apply->lock(...));
                } catch (RestException $e) {
                    $apply->requireFreeNames($e);
                    throw $e;
                } finally {
                    ChangeLog::finished($writes);
                }

                return [];
            };
            // A lock of a part goes around the transaction: one that began before it would read what was there then.
            foreach ($draft->data ? RuleParts::offering(RulePart::DRAFT) : [] as $part) {
                if (method_exists($part, 'locked')) {
                    $do = static fn(): array => $part->locked($do);
                }
            }
            $do();
        });

        return ['applied' => true, 'change_id' => $change, 'made' => $apply->made];
    }

    /**
     * A name was free when it was checked, but somebody else took it before this draft could: say that, not what the
     * database says.
     *
     * @throws RestException
     */
    private function requireFreeNames(RestException $e): void
    {
        $context = (array)$e->getContext();
        if (($context['code'] ?? null) === 'refused' && in_array($context['step'] ?? null, ['role', 'key'], true)) {
            (new DraftCheck($this->draft, $this->service))->requireFreeNames();
        }
    }

    /** Nobody else changes these records until all is done; what is read from here on is as it is now. */
    private function lock(AllOrNothing $all): void
    {
        $this->all = $all;
        $roles = array_filter(array_column($this->draft->roles, 'id'));
        $apps = array_filter(array_column($this->draft->keys, 'id'));
        if ($roles) {
            DB::table('role')->whereIn('id', $roles)->orderBy('id')->lockForUpdate()->pluck('id');
            DB::table('role_service_access')->whereIn('role_id', $roles)->orderBy('id')->lockForUpdate()->pluck('id');
        }
        if ($apps) {
            DB::table('app')->whereIn('id', $apps)->orderBy('id')->lockForUpdate()->pluck('id');
        }
        array_map($all->role(...), $roles);
        array_map($all->app(...), $apps);
    }

    private function steps(): void
    {
        $this->check = new DraftCheck($this->draft, $this->service);
        $result = $this->check->result(true);
        if ($result['missing']) {
            throw RuleError::of(409, 'package_missing', 'Something this draft needs is not on this server. Nothing was changed.', ['parts' => $result['missing']]);
        }
        if (!hash_equals($result['seen'], $this->seen)) {
            throw RuleError::of(409, 'changed', 'Something was changed since this draft was checked. Nothing was changed by it.', ['roles' => []]);
        }
        if (in_array('data', $result['needs'], true)) {
            throw RuleError::of(403, 'not_allowed', 'Your role does not allow deciding who gets which values. Nothing was changed.', ['step' => 'data']);
        }
        $this->roles = $this->check->roleIds();
        foreach ($this->draft->roles as $ref => $role) {
            $this->step('role', $ref, fn() => $this->role($ref, $role));
        }
        foreach ($this->draft->keys as $ref => $key) {
            $this->step('key', $ref, fn() => $this->key($ref, $key));
        }
        foreach ($this->draft->limits as $limit) {
            $this->step('limit', $limit['role'], fn() => $this->limit($limit));
        }
        $draft = $this->draft->toArray();
        foreach ($this->draft->data ? RuleParts::offering(RulePart::DRAFT) : [] as $name => $part) {
            $this->step($name, null, function () use ($part, $draft) {
                if ($after = $part->apply($draft, $this->roles)) {
                    $this->all->afterwards($after);
                }
            });
        }
    }

    private function role(string $ref, array $role): void
    {
        $lines = $this->check->payload[$ref];
        if ($role['id'] === null) {
            $id = $this->make('role', [
                'name' => $role['name'], 'description' => $role['description'], 'is_active' => true, 'role_service_access_by_role_id' => $lines,
            ]);
            $this->all->role($id);
            $this->roles[$ref] = $id;
            $this->made[$ref] = ['role_id' => $id];
        } elseif ($lines) {
            $this->send("role/{$role['id']}", Verbs::PATCH, ['role_service_access_by_role_id' => $lines]);
        }
    }

    private function key(string $ref, array $key): void
    {
        $id = $key['id'];
        $role = $key['role'] === null ? null : $this->roles[$key['role']];
        if ($id === null) {
            $id = $this->make('app', ['name' => $key['name'], 'type' => 0, 'is_active' => true, 'role_id' => $role]);
            $this->all->app($id);
            $this->made[$ref] = ['app_id' => $id];
        } elseif ($role !== null) {
            $this->send("app/$id", Verbs::PATCH, ['role_id' => $role]);
        }
        if (array_key_exists('contact_id', $key)) {
            $this->send("contact/app/$id", Verbs::PUT, ['contact_id' => $key['contact_id']]);
        }
    }

    private function limit(array $limit): void
    {
        $id = $this->roles[$limit['role']];
        $role = (string)DB::table('role')->where('id', $id)->value('name');
        $name = static fn(int $calls): string => mb_substr("$role: $calls calls per {$limit['per']}", 0, 60);
        if ($there = $this->check->limits["{$limit['role']} {$limit['per']}"] ?? null) {
            // A name that says the number follows it. One that somebody chose stays.
            $new = (string)$there->name === $name((int)$there->rate) ? ['name' => $name($limit['calls'])] : [];
            $this->send("limit/$there->id", Verbs::PATCH, ['rate' => $limit['calls'], 'is_active' => true] + $new);

            return;
        }
        $this->make('limit', [
            'name' => $name($limit['calls']), 'type' => 'instance.role', 'role_id' => $id,
            'rate' => $limit['calls'], 'period' => $limit['per'], 'is_active' => true,
        ]);
    }

    /** @return int the id of the new record */
    private function make(string $resource, array $record): int
    {
        $answer = $this->send($resource, Verbs::POST, ['resource' => [$record]]);
        $rows = $answer[config('df.resources_wrapper', 'resource')] ?? $answer;
        $id = (int)($rows[0]['id'] ?? $rows['id'] ?? 0);
        if ($id < 1) {
            throw new \RuntimeException("The new $resource has no id.");
        }

        return $id;
    }

    private function send(string $resource, string $verb, array $payload): array
    {
        return SystemCall::send($resource, $verb, $payload, ['fields' => 'id'], $this->service);
    }

    /** Runs one step; an error says which one it was. Whatever is thrown here undoes all of them. */
    private function step(string $name, ?string $ref, callable $do): void
    {
        try {
            $do();
        } catch (RestException $e) {
            $context = is_array($e->getContext()) ? $e->getContext() : [];
            throw new RestException($e->getStatusCode(), $e->getMessage(), $e->getCode(), $e, [
                'code' => $context['code'] ?? 'refused', 'step' => $name, 'ref' => $ref,
            ] + $context);
        }
    }
}
