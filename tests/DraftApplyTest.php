<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\Draft;
use DreamFactory\Core\System\Components\KeptTables;
use DreamFactory\Core\System\Components\RoleRights;
use DreamFactory\Core\System\Contracts\RulePart;
use DreamFactory\Core\Utility\Session;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/ChangeLogRecords.php';

/** A part of another package that takes its place in a draft. */
class PartOfADraft implements RulePart
{
    public array $says = ['seen' => 'a', 'blocks' => []];
    public array $applied = [];
    public int $closed = 0;
    public ?\Closure $during = null;

    public function name(): string
    {
        return 'data';
    }

    public function offers(string $what): bool
    {
        return $what === self::DRAFT;
    }

    public function check(array $draft, array $roles): array
    {
        return $this->says;
    }

    public function apply(array $draft, array $roles): ?\Closure
    {
        $this->applied[] = $roles;
        $this->during && ($this->during)($roles);

        return function () {
            $this->closed++;
        };
    }

    public function forKey(int $roleId, array $tables): array
    {
        return [];
    }

    public function export(): array
    {
        return [];
    }

    public function compare(array $part): array
    {
        return [];
    }
}

/** POST system/rule_draft/check and apply: a change of roles, keys and limits as a whole. */
class DraftApplyTest extends ChangeLogRecords
{
    const PREFIX = 'draftapply';

    const TABLES = ['role', 'role_service_access', 'app', 'limits', 'system_change_log'];

    private int $db;

    private int $files;

    private PartOfADraft $part;

    public function setUp(): void
    {
        parent::setUp();
        $this->db = (int)DB::table('service')->where('name', 'db')->value('id');
        $this->files = (int)DB::table('service')->where('name', 'files')->value('id');
        foreach ([[$this->db, '_table/claim/*', 1, 1], [$this->db, '_table/policy/*', 1 | 8, 3], [$this->db, '_table/claim/*', 3, 2], [$this->files, '*', 1, 1]] as [$service, $component, $verbs, $from]) {
            DB::table('role_service_access')->insert([
                'role_id' => $this->roleId, 'service_id' => $service, 'component' => $component, 'verb_mask' => $verbs, 'requestor_mask' => $from,
                'filters' => '[]', 'filter_op' => 'AND', 'created_date' => now(), 'last_modified_date' => now(),
            ]);
        }
        $this->part = new PartOfADraft();
        $this->app->instance(PartOfADraft::class, $this->part);
        $this->app->tag([PartOfADraft::class], RulePart::TAG);
        $this->forget();
    }

    protected function clean(): void
    {
        Cache::flush();
        if (Schema::hasTable('limits')) {
            DB::table('limits')->where('name', 'like', static::PREFIX . '%')->delete();
        }
        parent::clean();
    }

    private function draft(array $more = []): array
    {
        $line = fn(string $table, string $can, array $more = []) => ['service' => 'db', 'component' => "_table/$table/*", 'can' => $can] + $more;

        return $more + [
            'name'   => 'Claims for the branches',
            'roles'  => [
                ['ref' => 'r1', 'id' => $this->roleId, 'based_on' => $this->rights($this->roleId), 'access' => [
                    $line('claim', 'rc', ['filters' => [['name' => 'state', 'operator' => '=', 'value' => 'open']]]), $line('note', 'r'),
                ]],
                ['ref' => 'r2', 'id' => null, 'name' => static::PREFIX . '_batch', 'access' => [$line('claim', 'r')]],
            ],
            'keys'   => [
                ['ref' => 'k1', 'id' => null, 'name' => static::PREFIX . '_batchkey', 'role' => 'r2'],
                ['ref' => 'k2', 'id' => $this->appId, 'role' => 'r2'],
            ],
            'limits' => Schema::hasTable('limits') ? [['role' => 'r2', 'calls' => 60, 'per' => 'minute'], ['role' => 'r1', 'calls' => 9, 'per' => 'day']] : [],
            'data'   => [['role' => 'r2', 'service' => 'db', 'table' => 'claim', 'column' => 'email', 'gets' => 'covered', 'why' => 'Letters']],
        ];
    }

    private function rights(int $role): string
    {
        return RoleRights::ofRoles([$role])[$role]->digest();
    }

    private function check(array $draft): array
    {
        $answer = $this->send(Verbs::POST, 'rule_draft/check', $draft);
        $this->assertSame(200, $this->status, json_encode($answer));

        return $answer;
    }

    private function apply(array $draft, ?string $seen = null, array $query = []): array
    {
        return $this->send(Verbs::POST, 'rule_draft/apply', $draft + ['seen' => $seen ?? $this->check($draft)['seen']], $query);
    }

    /** What is stored, without when it was. */
    private function stored(): array
    {
        $out = [];
        foreach (array_filter(self::TABLES, [Schema::class, 'hasTable']) as $table) {
            $out[$table] = DB::table($table)->orderBy('id')->get()->map(static fn($row) => (array)$row)->all();
        }

        return $out;
    }

    /** What calls go by, cached, is what is stored. */
    private function assertCachesAreTrue(string $where): void
    {
        foreach (DB::table('role')->where('name', 'like', static::PREFIX . '%')->pluck('id') as $id) {
            $cached = Role::getCachedInfo($id);
            Cache::forget("role:$id");
            $this->assertEquals(Role::getCachedInfo($id), $cached, "role $id $where");
        }
        foreach (DB::table('app')->where('name', 'like', static::PREFIX . '%')->get(['id', 'role_id', 'api_key']) as $app) {
            $this->assertSame((int)$app->role_id, (int)App::getCachedInfo($app->id, 'role_id'), "app $app->id $where");
            $this->assertSame((int)$app->id, (int)App::getAppIdByApiKey($app->api_key), "key of $app->id $where");
        }
    }

    /** Fills the caches as calls of the keys would. */
    private function calls(): void
    {
        foreach (DB::table('role')->pluck('id') as $id) {
            Role::getCachedInfo($id);
        }
        foreach (DB::table('app')->get(['id', 'api_key']) as $app) {
            App::getCachedInfo($app->id, 'role_id');
            App::getAppIdByApiKey($app->api_key);
        }
    }

    public function testWhatADraftWouldChange()
    {
        $before = $this->stored();
        $answer = $this->check($this->draft());
        $this->assertSame($before, $this->stored(), 'a check writes nothing');
        $changes = array_map(static fn($c) => implode(' ', [$c['role'], $c['service'], $c['table'], $c['was'] ?: '-', $c['is'] ?: '-', $c['rows'] ?? '']), $answer['changes']);
        $this->assertContains('r1 db claim r rc fewer', $changes);
        $this->assertContains('r1 db policy ru - ', $changes);
        $this->assertContains('r1 db note - r ', $changes);
        $this->assertContains('r2 db claim - r ', $changes);
        $this->assertSame([], array_filter($changes, static fn($c) => str_contains($c, ' files ')), 'other APIs stay');

        // the key goes to the new role, so it loses what only the old one allows
        $key = "key:$this->appId";
        $hit = array_map(static fn($h) => implode(' ', [$h['caller'], $h['service'], $h['table'], $h['loses']]), $answer['hit']);
        $this->assertContains("$key db policy ru", $hit);
        $this->assertContains("$key files  r", $hit);
        $this->assertSame([true, [], []], [$answer['ok'], $answer['missing'], $answer['needs']], json_encode($answer));
        $this->assertSame(['blocks' => []], $answer['data']);
        $this->assertSame($answer['seen'], $this->check($this->draft(['name' => 'Other']))['seen'], 'words do not count');
        $this->part->says['seen'] = 'b';
        $this->assertNotSame($answer['seen'], $this->check($this->draft())['seen']);
    }

    public function testTheNameOfALimitFollowsItsNumber()
    {
        if (!Schema::hasTable('limits')) {
            $this->markTestSkipped('df-limits is not on this server.');
        }
        $limits = fn() => DB::table('limits')->where('role_id', $this->roleId)->orderBy('period')->get()->map(static fn($l) => [$l->name, (int)$l->rate])->all();
        $draft = fn(int $minute, int $day) => ['name' => 'Calls', 'roles' => [['ref' => 'r1', 'id' => $this->roleId]],
            'limits' => [['role' => 'r1', 'calls' => $minute, 'per' => 'minute'], ['role' => 'r1', 'calls' => $day, 'per' => 'day']]];
        $role = DB::table('role')->where('id', $this->roleId)->value('name');
        $this->apply($draft(12, 100));
        $this->assertSame(200, $this->status);
        $this->assertSame([["$role: 12 calls per minute", 12], ["$role: 100 calls per day", 100]], $limits());
        DB::table('limits')->where('role_id', $this->roleId)->where('rate', 100)->update(['name' => static::PREFIX . ' chosen']);
        $change = $this->apply($draft(30, 200));
        $this->assertSame([["$role: 30 calls per minute", 30], [static::PREFIX . ' chosen', 200]], $limits());
        $this->assertSame(200, $this->status, json_encode($change));
    }

    public function testAllOfItAtOnceAndBackAgain()
    {
        $this->calls();
        $before = $this->stored();
        $answer = $this->apply($this->draft());
        $this->assertSame(200, $this->status, json_encode($answer));
        $this->assertTrue($answer['applied']);
        $made = json_decode(json_encode($answer['made']), true);
        $this->assertSame(['r2', 'k1'], array_keys($made));
        [$role, $app] = [$made['r2']['role_id'], $made['k1']['app_id']];
        $this->assertCachesAreTrue('afterwards');
        $this->assertSame([[['r1' => $this->roleId, 'r2' => $role]], 1], [$this->part->applied, $this->part->closed]);

        $rights = RoleRights::ofRoles([$this->roleId])[$this->roleId];
        $this->assertSame(['rc', '', 'r', 'r'], [
            $rights->can($this->db, '_table/claim'), $rights->can($this->db, '_table/policy'), $rights->can($this->db, '_table/note'), $rights->can($this->files, 'x'),
        ]);
        $this->assertSame('rc', $rights->can($this->db, '_table/claim', 2), 'lines for scripts stay');
        $this->assertSame([$role, $role], [(int)DB::table('app')->where('id', $app)->value('role_id'), (int)DB::table('app')->where('id', $this->appId)->value('role_id')]);
        if (Schema::hasTable('limits')) {
            $this->assertSame([[$this->roleId, 9, 2], [$role, 60, 0]], DB::table('limits')->whereIn('role_id', [$this->roleId, $role])->orderBy('rate')->get()
                ->map(static fn($l) => [(int)$l->role_id, (int)$l->rate, (int)$l->period])->all());
        }

        // one action, with what it is for
        $rows = DB::table(ChangeLog::TABLE)->get();
        $this->assertSame([$answer['change_id']], $rows->pluck('action_id')->unique()->values()->all());
        $this->assertSame(['Claims for the branches: Letters'], $rows->pluck('note')->unique()->values()->all());
        $this->assertStringNotContainsString(DB::table('app')->where('id', $app)->value('api_key'), json_encode($rows) . json_encode($answer));

        // handing over the key does not stand in the way
        $link = $this->send(Verbs::POST, 'key_link', ['app_id' => $app, 'mail_to' => []]);
        $this->assertSame(201, $this->status, json_encode($link));
        $this->send(Verbs::POST, 'key_link/open', ['token' => $link['token']]);
        $this->assertSame(200, $this->status);

        // the part of a test leaves no entry, so all that is in the log goes back
        $this->undoWhole((int)$rows->max('id'));
        $this->assertSame(200, $this->status);
        $strip = static fn(array $stored) => array_map(static fn($rows) => array_map(
            static fn($row) => array_diff_key($row, ['id' => 1, 'last_modified_date' => 1, 'created_date' => 1, 'last_modified_by_id' => 1, 'created_by_id' => 1]),
            $rows
        ), array_diff_key($stored, ['system_change_log' => 1]));
        $sorted = static function (array $stored) {
            usort($stored['role_service_access'], static fn($a, $b) => json_encode($a) <=> json_encode($b));

            return $stored;
        };
        $this->assertEquals($sorted($strip($before)), $sorted($strip($this->stored())));
        $this->assertCachesAreTrue('after taking it back');
        $this->send(Verbs::POST, 'key_link/open', ['token' => $link['token']]);
        $this->assertSame(410, $this->status, 'and the link ended with it');
    }

    private function undoWhole(int $id): array
    {
        $answer = $this->send(Verbs::POST, "change_log/$id/undo", null, ['whole' => 'true']);
        $this->assertSame(200, $this->status, json_encode($answer));

        return $answer;
    }

    /** It breaks after every single write in turn: nothing of it is left, and calls go by what is stored. */
    public function testWhereverItBreaksNothingIsLeft()
    {
        $draft = $this->draft();
        $seen = $this->check($draft)['seen'];
        $left = $writes = 0;
        $last = "";
        DB::listen(function (QueryExecuted $query) use (&$left, &$writes, &$last) {
            if ($left > 0 && preg_match('/^\s*(insert|update|delete)/i', $query->sql) && !preg_match('/cache|system_change_log|alert_log/i', $query->sql)) {
                $writes++;
                $last = $query->sql;
                if (--$left === 0) {
                    // what this request read by now is not to stay
                    $this->calls();
                    throw new \RuntimeException('It broke here.');
                }
            }
        });
        $this->calls();
        $before = $this->stored();
        for ($n = 1; $n < 200; $n++) {
            $left = $n;
            $closed = $this->part->closed;
            $answer = $this->apply($draft, $seen);
            $broke = $left === 0;
            $left = 0;
            if (!$broke) {
                break;
            }
            $this->assertGreaterThanOrEqual(400, $this->status, "write $n: $last");
            $this->assertEquals($before, $this->stored(), "write $n: " . json_encode($answer));
            $this->assertSame(0, DB::transactionLevel());
            $this->assertCachesAreTrue("after write $n");
            $this->assertContains($this->part->closed - $closed, [0, 1]);
        }
        $this->assertSame(200, $this->status, json_encode($answer));
        $this->assertGreaterThan(8, $n);
        $this->assertCachesAreTrue('at the end');
    }

    public function testAPartOfAnotherPackageThatBreaks()
    {
        $before = $this->stored();
        $this->part->during = function (): void {
            throw new \DreamFactory\Core\Exceptions\BadRequestException('Scan first.');
        };
        $answer = $this->apply($this->draft());
        $this->assertSame([400, 'data', 'Scan first.'], [$this->status, $answer['error']['context']['step'], $answer['error']['message']]);
        $this->assertEquals($before, $this->stored());
        $this->assertCachesAreTrue('after a part broke');
    }

    /** A call that comes in before the commit caches the old state; it does not stay. */
    public function testACallBetweenTheChangeAndTheCommit()
    {
        $old = [];
        $this->calls();
        foreach ([$this->roleId => 'role', $this->appId => 'app'] as $id => $kind) {
            $old["$kind:$id"] = Cache::get("$kind:$id");
        }
        $this->part->during = static function () use ($old): void {
            foreach ($old as $key => $value) {
                Cache::put($key, $value, 600);
            }
        };
        $this->apply($this->draft());
        $this->assertSame(200, $this->status);
        $this->assertCachesAreTrue('after the commit');
        $this->assertSame(1, $this->part->closed);
    }

    /** Who is told of a change is told after the commit. What goes wrong there does not undo it, and is no error. */
    public function testWhatFollowsTheCommit()
    {
        $this->part->during = function (): void {
            DB::afterCommit(function (): void {
                $this->assertCachesAreTrue('before anything else that waits for the commit');
                throw new \RuntimeException('Nobody could be told.');
            });
        };
        $this->calls();
        $this->assertTrue($this->apply($this->draft())['applied'] ?? null);
        $this->assertCachesAreTrue('afterwards');
        $this->assertTrue(DB::table('role')->where('name', static::PREFIX . '_batch')->exists());
    }

    /** Two people, one name, the same moment: the database lets one of them have it. */
    public function testANameThatIsTakenMeanwhile()
    {
        $name = static::PREFIX . '_batch';
        $other = static function () use ($name): void {
            if (!DB::table('role')->where('name', $name)->exists()) {
                DB::table('role')->insert(['name' => $name, 'is_active' => true]);
            }
        };
        \DreamFactory\Core\Models\Role::creating(static function ($role) use ($name, &$other): void {
            if ($other && $role->name === $name) {
                // what the other one has stored is seen by the unique index only
                DB::table('role')->insert(['name' => $name, 'is_active' => true]);
            }
        });
        \Illuminate\Support\Facades\Event::listen(\Illuminate\Database\Events\TransactionRolledBack::class, static function () use (&$other): void {
            $other && $other();
        });
        $answer = $this->apply($this->draft());
        $other = null;
        DB::table('role')->where('name', $name)->delete();
        $this->assertSame([409, 'name_taken'], [$this->status, $answer['error']['context']['code'] ?? null], json_encode($answer));
    }

    /** An error of the database that somebody on the way kept to himself. */
    public function testATransactionTheDatabaseEnded()
    {
        $before = $this->stored();
        $this->part->during = static function (): void {
            DB::connection()->getPdo()->exec('ROLLBACK');
        };
        $this->apply($this->draft());
        $this->assertSame(500, $this->status);
        $this->assertEquals($before, $this->stored());

        if (DB::connection()->getDriverName() === 'pgsql') {
            $this->part->during = static function (): void {
                try {
                    DB::select('select * from not_there');
                } catch (\Throwable $e) {
                }
            };
            $this->apply($this->draft());
            $this->assertSame(500, $this->status);
            $this->assertEquals($before, $this->stored());
        }
    }

    public function testSomethingWasChangedSince()
    {
        $draft = $this->draft();
        $seen = $this->check($draft)['seen'];
        DB::table('role_service_access')->where('role_id', $this->roleId)->where('service_id', $this->files)->update(['verb_mask' => 31]);
        $before = $this->stored();
        $answer = $this->apply($draft, $seen);
        $this->assertSame([409, 'changed', ['r1']], [$this->status, $answer['error']['context']['code'], $answer['error']['context']['roles']]);
        unset($draft['roles'][0]['based_on']);
        $answer = $this->apply($draft, $seen);
        $this->assertSame([409, 'changed'], [$this->status, $answer['error']['context']['code']]);
        $this->assertSame($before, $this->stored());

        $this->part->says += ['missing' => ['held']];
        $answer = $this->apply($draft, $seen);
        $this->assertSame([409, 'package_missing', ['held']], [$this->status, $answer['error']['context']['code'], $answer['error']['context']['parts']]);
        $this->app->forgetInstance(PartOfADraft::class);
        $this->assertSame($before, $this->stored());
    }

    /** Whose key it is belongs to what is looked at first. */
    public function testTheContactOfAKey()
    {
        if (!Schema::hasTable('system_contact')) {
            $this->markTestSkipped('The tables of the contacts are not there.');
        }
        $draft = ['roles' => [['ref' => 'r1', 'id' => $this->roleId, 'access' => []]], 'keys' => [['ref' => 'k1', 'id' => $this->appId, 'role' => 'r1', 'contact_id' => 99999999]]];
        $error = $this->send(Verbs::POST, 'rule_draft/check', $draft)['error'];
        $this->assertSame([404, 'contact', 'k1'], [$error['code'], $error['context']['code'], $error['context']['key']]);
        $draft['keys'][0]['contact_id'] = null;
        foreach ([[['contact'], []], [[], ['contact/*' => 4]]] as [$needs, $more]) {
            Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'email' => 'admin@test.com', 'is_sys_admin' => true]);
            Session::put('has_role', true);
            $access = ['rule_draft/*' => 31, 'role/*' => 31, 'service/*' => 1, 'app/*' => 31] + $more;
            Session::put('role.services', array_map(static fn($component, $mask) => ['service' => 'system', 'component' => $component, 'verb_mask' => $mask], array_keys($access), $access));
            $this->assertSame($needs, $this->check($draft)['needs']);
        }
    }

    /** Whoever loses something has the name of system/rule_sheet, and who is not in that is not named. */
    public function testPeopleWhoLoseSomething()
    {
        $ids = [];
        foreach (['ann@draftapply.test' => false, "ai-agent-role-{$this->roleId}@dreamfactory.local" => false, 'adm@draftapply.test' => true] as $email => $admin) {
            $ids[] = $id = DB::table('user')->insertGetId(['name' => 'x', 'email' => $email, 'password' => 'x', 'is_active' => true, 'is_sys_admin' => $admin, 'created_date' => now(), 'last_modified_date' => now()]);
            DB::table('user_to_app_to_role')->insert(['user_id' => $id, 'app_id' => $this->appId, 'role_id' => $this->roleId]);
        }
        try {
            $check = $this->check(['roles' => [['ref' => 'r1', 'id' => $this->roleId, 'remove' => ['db']]]]);
            $hit = array_column($check['hit'], 'caller');
            $this->assertEqualsCanonicalizing(array_values(array_unique($hit)), array_column($check['others'], 'caller'));
            $this->assertSame(["person:{$ids[0]}:$this->roleId"], array_values(array_unique(array_filter($hit, static fn($who) => str_starts_with($who, 'person:')))));
        } finally {
            DB::table('user_to_app_to_role')->whereIn('user_id', $ids)->delete();
            DB::table('user')->whereIn('id', $ids)->delete();
        }
    }

    /** Whoever may do more is among the others too, unless the draft is for them. */
    public function testOthersWhoGetSomethingDifferent()
    {
        $more = ['roles' => [['ref' => 'r1', 'id' => $this->roleId, 'access' => [['service' => 'db', 'component' => '*', 'can' => 'rcud']]]]];
        $check = $this->check($more);
        $others = array_column($check['others'], null, 'caller');
        $this->assertSame([], $check['hit']);
        $this->assertArrayHasKey("key:$this->appId", $others);
        $this->assertSame([static::PREFIX . '_key', []], [$others["key:$this->appId"]['name'], $others["key:$this->appId"]['columns']]);
        $this->assertNotSame([], $others["key:$this->appId"]['tables']);
        $this->assertSame([], $this->check($more + ['for' => array_keys($others)])['others']);
        $this->assertSame([], $this->check(['roles' => [['ref' => 'r1', 'id' => null, 'name' => static::PREFIX . '_new', 'access' => [['service' => 'db', 'component' => '*', 'can' => 'r']]]]])['others']);
        // Columns were planned, and data masking does not say who gets them otherwise.
        $data = [['role' => 'r1', 'service' => 'db', 'table' => 'a', 'column' => 'b', 'gets' => 'covered']];
        $this->assertNull($this->check($more + ['data' => $data])['others']);
        $this->part->says['moved'] = [['caller' => 'agent:3', 'name' => 'Helper', 'of' => null, 'columns' => [['service' => 'db', 'table' => 'a', 'column' => 'b', 'was' => 'real', 'is' => 'covered']]]];
        $this->assertContains('agent:3', array_column($this->check($more + ['data' => $data])['others'], 'caller'));
    }

    /** The lock of a part is taken before the transaction begins, and only for a draft with data in it. */
    public function testTheLockOfAPart()
    {
        $part = new class extends PartOfADraft {
            public array $levels = [];

            public function locked(\Closure $do): array
            {
                $this->levels[] = DB::transactionLevel();

                return $do();
            }
        };
        $this->app->forgetInstance(PartOfADraft::class);
        $this->app->instance(PartOfADraft::class, $part);
        $level = DB::transactionLevel();
        $this->apply(['data' => []] + $this->draft(['name' => 'a']));
        $this->assertSame([200, []], [$this->status, $part->levels]);
        $this->apply(['roles' => [['ref' => 'r1', 'id' => $this->roleId, 'access' => []]], 'data' => [['role' => 'r1', 'service' => 'db', 'table' => 'claim', 'column' => 'email', 'gets' => 'covered']]]);
        $this->assertSame([200, [$level]], [$this->status, $part->levels]);
        $this->assertCount(1, $part->applied);
    }

    /** By table are the APIs that are by table in system/rule_sheet. */
    public function testWhichApisHaveTables()
    {
        $found = [];
        foreach (\ServiceManager::getServiceTypes() as $type) {
            $groups = (array)$type->getGroup();
            $this->assertSame((bool)array_intersect($groups, ['Database', 'Big Data']), KeptTables::isDatabase($type->getName()), $type->getName());
            $found = [...$found, ...$groups];
        }
        $this->assertContains('Database', $found);
    }

    /** What is refused by hand is refused in a draft, and then nothing of it happens. */
    public function testARestrictedAdministrator()
    {
        $draft = ['data' => []] + $this->draft(['limits' => []]);
        $as = function (array $access) {
            Session::flush();
            Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'email' => 'admin@test.com', 'is_sys_admin' => true]);
            Session::put('has_role', true);
            Session::put('role.services', array_map(
                static fn($component, $mask) => ['service' => 'system', 'component' => $component, 'verb_mask' => $mask],
                array_keys($access),
                $access
            ));
        };
        $before = $this->stored();
        $as(['rule_draft/*' => 31, 'role/*' => 31, 'service/*' => 1, 'app/*' => 1]);
        $answer = $this->check($draft);
        $this->assertSame([false, ['app'], null], [$answer['ok'], $answer['needs'], $answer['data']]);
        $refused = $this->apply($draft, $answer['seen']);
        $this->assertSame([403, 'key', 'k1'], [$this->status, $refused['error']['context']['step'] ?? null, $refused['error']['context']['ref'] ?? null], json_encode($refused));
        $this->signIn();
        $this->assertSame($before, $this->stored());

        $as(['rule_draft/*' => 31, 'role/*' => 31, 'service/*' => 1, 'app/*' => 31]);
        $answer = $this->check($this->draft(['limits' => []]));
        $this->assertSame(['data'], $answer['needs']);
        $this->apply($this->draft(['limits' => []]), $answer['seen']);
        $this->assertSame(403, $this->status);
        $as(['rule_draft/*' => 31, 'service/*' => 1]);
        $this->assertSame(403, $this->send(Verbs::POST, 'rule_draft/check', $draft)['error']['code']);
        $as(['role/*' => 31]);
        $this->assertSame(403, $this->send(Verbs::POST, 'rule_draft/check', $draft)['error']['code']);
        $as(['rule_draft/*' => 31, 'role/*' => 31, 'service/*' => 1, 'app/*' => 31]);
        $this->apply($draft);
        $this->assertSame(200, $this->status);
    }

    public function testWhatADraftSaysNothingAbout()
    {
        $service = $this->db;
        DB::table('role_service_access')->where('role_id', $this->roleId)->where('component', '_table/policy/*')
            ->update(['filters' => json_encode([['name' => 'a', 'operator' => '=', 'value' => 1]]), 'filter_op' => 'OR']);
        $ids = DB::table('role_service_access')->where('role_id', $this->roleId)->orderBy('id')->pluck('id')->all();
        $same = ['roles' => [['ref' => 'r1', 'id' => $this->roleId, 'access' => [
            ['service' => 'db', 'component' => '_table/policy/*', 'can' => 'ru'], ['service' => 'db', 'component' => '_table/claim/*', 'can' => 'r'],
        ]]]];
        $this->assertSame([], $this->check($same)['changes']);
        $this->apply($same);
        $this->assertSame(200, $this->status);
        $this->assertSame($ids, DB::table('role_service_access')->where('role_id', $this->roleId)->orderBy('id')->pluck('id')->all());
        $this->assertSame(0, DB::table(ChangeLog::TABLE)->count(), 'nothing changed, nothing is logged');
        $line = DB::table('role_service_access')->where('role_id', $this->roleId)->where('component', '_table/policy/*')->first();
        $this->assertSame([9, 'OR', 3], [(int)$line->verb_mask, $line->filter_op, (int)$line->requestor_mask]);

        // an API that is taken away as a whole
        $this->apply(['roles' => [['ref' => 'r1', 'id' => $this->roleId, 'remove' => ['db']]]]);
        $this->assertSame(200, $this->status);
        $this->assertSame([[$this->files, 1], [$service, 2]], DB::table('role_service_access')->where('role_id', $this->roleId)->orderBy('requestor_mask')->get()
            ->map(static fn($row) => [(int)$row->service_id, (int)$row->requestor_mask])->all());
    }

    /** A line without a letter arrives as null. */
    public function testALineThatGivesNothing()
    {
        $line = ['service' => 'db', 'component' => '_table/claim/*', 'can' => 'r'];
        foreach (['', null] as $can) {
            $answer = $this->check(['name' => 'All but one', 'roles' => [['ref' => 'r1', 'id' => null, 'name' => static::PREFIX . '_most', 'access' => [
                $line, ['component' => '_table/note/*', 'can' => $can] + $line, ['component' => '_table/note', 'can' => $can] + $line,
            ]]]]);
            $tables = array_column($answer['changes'], 'is', 'table');
            $this->assertArrayHasKey('claim', $tables);
            $this->assertArrayNotHasKey('note', $tables);
        }
        // A line about all tables adds up with it.
        $answer = $this->check(['name' => 'All', 'roles' => [['ref' => 'r1', 'id' => null, 'name' => static::PREFIX . '_most', 'access' => [
            ['component' => '_table/*'] + $line, ['component' => '_table/note/*', 'can' => ''] + $line, ['component' => '_table/note', 'can' => ''] + $line,
        ]]]]);
        $this->assertSame('r', array_column($answer['changes'], 'is', 'table')['note']);
        $this->send(Verbs::POST, 'rule_draft/check', ['roles' => [['ref' => 'r1', 'id' => null, 'name' => 'x', 'access' => [array_diff_key($line, ['can' => 1])]]]]);
        $this->assertSame(400, $this->status);
    }

    public function testADraftForEveryTableOfALargeDatabase()
    {
        $line = static fn(int $i): array => ['service' => 'shop', 'component' => "_table/t$i/*", 'can' => 'r'];
        $draft = static fn(int $lines): array => ['roles' => [['ref' => 'r1', 'name' => 'Many', 'access' => array_map($line, range(1, $lines))]]];
        $this->assertCount(3000, Draft::of($draft(3000))->roles['r1']['access']);
        $this->expectException(RestException::class);
        Draft::of($draft(Draft::MOST_LINES + 1));
    }

    public function testDraftsThatAreWrong()
    {
        $role = ['ref' => 'r1', 'id' => $this->roleId, 'access' => []];
        $line = ['service' => 'db', 'component' => '_table/a', 'can' => 'r'];
        foreach ([
            [[], 400], [['roles' => 'x'], 400], [['roles' => [['id' => 1]]], 400], [['roles' => [$role, $role]], 400],
            [['roles' => [['ref' => 'r1', 'id' => null]]], 400],
            [['roles' => [['access' => [['can' => 'x'] + $line]] + $role]], 400], [['roles' => [['access' => [$line, $line]] + $role]], 400],
            [['roles' => [['access' => [['component' => 'x', 'can' => 'r']]] + $role]], 400],
            [['roles' => [$role], 'keys' => [['ref' => 'k1', 'name' => 'x', 'role' => 'r9']]], 400],
            [['roles' => [$role], 'limits' => [['role' => 'r1', 'calls' => 0, 'per' => 'minute']]], 400],
            [['roles' => [$role], 'limits' => [['role' => 'r1', 'calls' => 1, 'per' => 'week']]], 400],
            [['roles' => [$role], 'data' => [['role' => 'r1', 'service' => 'db', 'table' => 'a', 'column' => 'b', 'gets' => 'maybe']]], 400],
            [['roles' => [$role], 'look' => [['role' => 'r1', 'service' => 'db']]], 400], [['roles' => [$role], 'for' => ['somebody']], 400],
            [['roles' => [$role], 'data' => [['role' => 'r1', 'service' => 'db', 'table' => 'a', 'column' => 'b', 'gets' => 'real', 'ai' => 1]]], 400],
            [['roles' => [['id' => 99999999] + $role]], 404], [['roles' => [['access' => [['service' => 'not_there'] + $line]] + $role]], 404],
            [['roles' => [['ref' => 'r1', 'name' => strtoupper(static::PREFIX) . '_ROLE']]], 409],
        ] as $i => [$draft, $status]) {
            $answer = $this->send(Verbs::POST, 'rule_draft/check', $draft ?: ['x' => 1]);
            $this->assertSame($status, $this->status, "$i " . json_encode($answer));
            $this->assertNotEmpty($answer['error']['context']['code']);
        }
        $this->assertSame(400, $this->send(Verbs::POST, 'rule_draft/apply', ['roles' => [$role]])['error']['code']);
        $this->assertSame(404, $this->send(Verbs::POST, 'rule_draft/other', ['roles' => [$role]])['error']['code']);
    }
}
