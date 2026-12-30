<?php

use DreamFactory\Core\Components\KeyOverlap;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Http\Middleware\AuthCheck;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\System\Components\ChangeLogFields;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\TestMark;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * system/app/{id}/old_key and the old_key_hours parameter: a replaced API key goes on working for a while beside the
 * new one.
 */
class OldKeyTest extends \DreamFactory\Core\Testing\TestCase
{
    const RESOURCE = 'app';

    protected $serviceId = 'system';

    protected int $role;

    protected int $appId;

    protected string $key;

    public function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        $this->asAdmin();
        $this->role = Role::create(['name' => 'okt_role', 'is_active' => true])->id;
        $this->key = $this->key();
        $this->appId = App::create([
            'name' => 'okt_app', 'api_key' => $this->key, 'is_active' => true, 'type' => 0, 'role_id' => $this->role,
        ])->id;
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();
        $this->cleanUp();
        Session::flush();
        TraceId::reset();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function cleanUp(): void
    {
        Cache::flush();
        DB::table(KeyOverlap::TABLE)->delete();
        App::where('name', 'like', 'okt_%')->orWhere('name', 'like', 'agent:99%')->delete();
        Role::where('name', 'like', 'okt_%')->delete();
    }

    protected function asAdmin(): void
    {
        Session::flush();
        Session::setUserInfo(['id' => 1, 'email' => 'admin@test.com', 'is_sys_admin' => true]);
    }

    protected function key(): string
    {
        return bin2hex(random_bytes(32));
    }

    protected function change(string $path, array $params = [], array $payload = [], int $status = 200): array
    {
        $this->asAdmin();
        $rs = $this->makeRequest(Verbs::PATCH, static::RESOURCE . $path, $params, $payload);
        $this->assertSame($status, $rs->getStatusCode(), json_encode($rs->getContent()));

        return (array)$rs->getContent();
    }

    protected function replace(int $hours, ?string $key = null): string
    {
        $key = $key ?? $this->key();
        $this->change('/' . $this->appId, ['old_key_hours' => $hours], ['api_key' => $key]);

        return $key;
    }

    protected function listed(): array
    {
        $this->asAdmin();
        $rs = $this->makeRequest(Verbs::GET, static::RESOURCE . "/{$this->appId}/old_key");
        $this->assertSame(200, $rs->getStatusCode());

        return Arr::get($rs->getContent(), static::$wrapper);
    }

    /** Sends a call through the key check. Returns the role it ran with, or null when it was not let in. */
    protected function callWith(string $key, array $headers = [], string $ip = '203.0.113.9'): ?int
    {
        Session::flush();
        TraceId::reset();
        $request = Request::create('/api/v2/db/_table/x', 'GET', [], [], [], ['REMOTE_ADDR' => $ip]);
        $request->headers->set('X-DreamFactory-API-Key', $key);
        $request->headers->add($headers);
        $this->app->instance('request', $request);
        $check = new AuthCheck();
        $role = null;
        $response = @$check->handle($request, function () use (&$role) {
            $role = Session::getRoleId();

            return 'ok';
        });
        $check->terminate($request, $response);

        return $role;
    }

    public function testWithoutHoursTheOldKeyEndsAtOnce()
    {
        $this->assertSame($this->role, $this->callWith($this->key));
        $new = $this->key();
        $this->change('/' . $this->appId, [], ['api_key' => $new]);

        $this->assertNull($this->callWith($this->key));
        $this->assertSame($this->role, $this->callWith($new));
        $this->assertSame([], $this->listed());
        $this->assertNull(App::find($this->appId)->old_key_until);
    }

    public function testBothKeysWorkUntilTheEnd()
    {
        $this->callWith($this->key);
        $new = $this->replace(24);

        $this->assertSame($this->role, $this->callWith($this->key));
        $this->assertSame($this->role, $this->callWith($new));
        $this->assertSame($this->appId, App::getAppIdByApiKey($this->key));

        Carbon::setTestNow(now()->addHours(23));
        $this->assertSame($this->role, $this->callWith($this->key));
        Carbon::setTestNow(now()->addHours(2));
        $this->assertNull($this->callWith($this->key));
        $this->assertSame($this->role, $this->callWith($new));
        $this->assertTrue($this->listed()[0]['ended']);
    }

    public function testRegenerateTakesHoursToo()
    {
        $this->change('/' . $this->appId, ['regenerate' => 'true', 'old_key_hours' => 1]);
        $new = App::find($this->appId)->api_key;

        $this->assertNotSame($this->key, $new);
        $this->assertSame($this->role, $this->callWith($this->key));
        $this->assertSame($this->role, $this->callWith($new));
    }

    public function testStoppedIsStoppedForBothAndStartStartsBoth()
    {
        $new = $this->replace(24);
        $this->callWith($this->key);
        $this->callWith($new);

        $this->change('/' . $this->appId, [], ['is_active' => false]);
        $this->assertNull($this->callWith($this->key));
        $this->assertNull($this->callWith($new));
        $this->assertFalse($this->listed()[0]['works']);

        $this->change('/' . $this->appId, [], ['is_active' => true]);
        $this->assertSame($this->role, $this->callWith($this->key));
        $this->assertSame($this->role, $this->callWith($new));
    }

    public function testEndNow()
    {
        $new = $this->replace(168);
        $this->assertSame($this->role, $this->callWith($this->key));

        $answer = $this->change("/{$this->appId}/old_key", [], ['hours' => 0]);

        $this->assertTrue($answer[static::$wrapper][0]['ended']);
        $this->assertNull($this->callWith($this->key));
        $this->assertSame($this->role, $this->callWith($new));
        $this->assertLessThanOrEqual(KeyOverlap::now(), App::find($this->appId)->getAttributes()['old_key_until']);
        // nothing left to end
        $this->change("/{$this->appId}/old_key", [], ['hours' => 0], 404);
    }

    public function testTheTimeCanBeChangedWhileItRuns()
    {
        $this->replace(168);
        $this->callWith($this->key);
        $this->change("/{$this->appId}/old_key", [], ['hours' => 1]);

        $this->assertSame($this->role, $this->callWith($this->key));
        Carbon::setTestNow(now()->addHours(2));
        $this->assertNull($this->callWith($this->key));
        $this->change("/{$this->appId}/old_key", [], ['hours' => 24], 404);
    }

    public function testUseOfBothKeysIsToldApart()
    {
        $new = $this->replace(24);
        // a try of the admin interface does not show that the app has changed to the new key
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $mark = [TestMark::HEADER => TestMark::make((int)User::whereIsSysAdmin(true)->value('id'))];
        $this->callWith($new, $mark);
        $this->callWith($new, ['X-DreamFactory-Trace-Id' => 'console-' . $mark[TestMark::HEADER] . '-12345678']);
        $row = $this->listed()[0];
        $this->assertNull($row['last_call_at']);
        $this->assertNull($row['new_key_first_call_at']);

        $this->callWith($this->key, $mark); // any call with the old key counts
        $row = $this->listed()[0];
        $this->assertNotNull($row['last_call_at']);
        $this->assertSame('203.0.113.9', $row['last_call_from']);
        $this->assertNull($row['new_key_first_call_at']);

        $this->callWith($new, ['X-DreamFactory-Console' => '1', 'X-DreamFactory-Trace-Id' => 'console-12345678']); // no mark of the server
        $first = $this->listed()[0]['new_key_first_call_at'];
        $this->assertNotNull($first);
        Carbon::setTestNow(now()->addHours(2));
        $this->callWith($new);
        $this->assertSame($first, $this->listed()[0]['new_key_first_call_at']);
    }

    public function testATestIsNoUseOfTheKey()
    {
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        $admin = (int)User::whereIsSysAdmin(true)->value('id');
        $id = (int)App::whereApiKey($this->key)->value('id');
        $used = fn(string $type, int $of) => DB::table('access_usage')->where('subject_type', $type)->where('subject_id', $of);
        $call = function (array $headers, int $status) use ($id, $admin) {
            foreach (['app' => $id, 'user' => $admin] as $type => $of) {
                foreach (['used', 'denied'] as $what) {
                    Cache::forget("access_usage:$type:$of:$what");
                }
            }
            $request = Request::create('/api/v2/db/_table/x');
            $request->headers->add($headers);
            $request->setRouteResolver(fn() => (new \Illuminate\Routing\Route('GET', 'api/v2/{service}', []))->bind(Request::create('/api/v2/db')));
            Session::flush();
            Session::put('app.id', $id);
            Session::put('user.id', $admin);
            (new \DreamFactory\Core\System\Http\Middleware\RecordAccessUsage())->terminate($request, response('', $status));
        };
        $used('app', $id)->delete();
        $used('user', $admin)->delete();
        foreach ([200, 401] as $status) {
            $call([TestMark::HEADER => TestMark::make($admin)], $status);
        }
        $this->assertFalse($used('app', $id)->exists());
        $this->assertTrue($used('user', $admin)->exists());

        $call([TestMark::HEADER => '1'], 200);
        $this->assertNotNull($used('app', $id)->value('last_used_at'));
        $this->assertNull($used('app', $id)->value('last_denied_at'));
        $used('app', $id)->delete();
    }

    public function testTheAddressIsLeftOutWhereTheRequestLogLeavesItOut()
    {
        config(['df-agents.ledger.client_ip' => false]);
        $this->replace(24);
        $this->callWith($this->key);

        $row = $this->listed()[0];
        $this->assertNotNull($row['last_call_at']);
        $this->assertNull($row['last_call_from']);
        config(['df-agents.ledger.client_ip' => true]);
    }

    public function testNoKeyIsStoredOrReturned()
    {
        $new = $this->replace(24);
        $stored = json_encode(DB::table(KeyOverlap::TABLE)->get());

        $this->assertStringNotContainsString($this->key, $stored);
        $this->assertStringNotContainsString($new, $stored);
        $this->assertStringNotContainsString(hash('sha256', $this->key), json_encode($this->listed()));
    }

    public function testReplacingTwiceKeepsEachTimeAndEndingEndsAll()
    {
        $second = $this->replace(168);
        $third = $this->replace(1);
        foreach ([$this->key, $second, $third] as $key) {
            $this->assertSame($this->role, $this->callWith($key));
        }
        Carbon::setTestNow(now()->addHours(2));
        $this->assertSame($this->role, $this->callWith($this->key));
        $this->assertNull($this->callWith($second));

        $fourth = $this->replace(0);
        $this->assertNull($this->callWith($this->key));
        $this->assertNull($this->callWith($third));
        $this->assertSame($this->role, $this->callWith($fourth));
        $this->assertFalse(KeyOverlap::isRunning(App::find($this->appId)->getAttributes()['old_key_until']));
    }

    public function testOneOfSeveralCanBeEnded()
    {
        $second = $this->replace(168);
        $this->replace(24);
        $newest = $this->listed()[0];
        $this->change("/{$this->appId}/old_key", [], ['hours' => 0, 'id' => $newest['id']]);

        $this->assertNull($this->callWith($second));
        $this->assertSame($this->role, $this->callWith($this->key));
        $this->assertTrue(KeyOverlap::isRunning(App::find($this->appId)->getAttributes()['old_key_until']));
    }

    public function testAnOldKeyCanBeTakenIntoUseAgain()
    {
        $new = $this->replace(24);
        $this->callWith($this->key);
        $this->replace(0, $this->key);

        $this->assertSame($this->role, $this->callWith($this->key));
        $this->assertNull($this->callWith($new));
        $this->assertSame([], $this->listed());
    }

    public function testDeletingTheAppEndsBoth()
    {
        $new = $this->replace(24);
        $this->callWith($this->key);
        App::find($this->appId)->delete();

        $this->assertNull($this->callWith($this->key));
        $this->assertNull($this->callWith($new));
        $this->assertSame(0, DB::table(KeyOverlap::TABLE)->count());
    }

    public function testAKeyThatStillWorksIsNotGivenToAnotherApp()
    {
        $this->replace(24);

        $this->assertFalse(App::isApiKeyUnique($this->key));
        $this->assertTrue(App::isApiKeyUnique($this->key()));
    }

    public function testRequestsThatDoNotFit()
    {
        foreach (['169', '-1', '1.5', 'x'] as $hours) {
            $this->change('/' . $this->appId, ['old_key_hours' => $hours], ['api_key' => $this->key()], 400);
        }
        $this->change('/' . $this->appId, ['old_key_hours' => 24], ['is_active' => true], 400);
        $this->change('/' . $this->appId, ['old_key_hours' => 24], ['api_key' => $this->key], 400);
        $this->change('', ['old_key_hours' => 24], [static::$wrapper => [['id' => $this->appId]]], 400);
        $this->change("/{$this->appId}/old_key", [], ['id' => 1], 400);
        $this->change('/999999/old_key', [], ['hours' => 0], 404);
        $this->asAdmin();
        $rs = $this->makeRequest(Verbs::DELETE, static::RESOURCE . "/{$this->appId}/old_key");
        $this->assertSame(400, $rs->getStatusCode());

        $this->assertSame($this->key, App::find($this->appId)->api_key);
    }

    public function testTheKeyOfAnAgentHasNoOverlap()
    {
        $id = App::create(['name' => 'agent:991', 'api_key' => $this->key(), 'is_active' => true, 'type' => 0])->id;

        $this->change('/' . $id, ['old_key_hours' => 24], ['api_key' => $this->key()], 400);
    }

    public function testTheChangeLogSaysUntilWhen()
    {
        $line = ChangeLogFields::line('old_key_until', null, new \DateTimeImmutable('2026-12-27 10:35:26'));

        $this->assertSame([null, '2026-12-27 10:35:26'], [$line['old'], $line['new']]);
        $this->assertTrue(ChangeLogFields::line('api_key', 'a', 'b')['secret']);
    }

    /** A key without an overlap is found with the same queries as ever. */
    public function testCurrentKeysNeedNoMoreQueries()
    {
        $this->replace(24);
        Cache::flush();
        $key = App::find($this->appId)->api_key;
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->assertSame($this->appId, App::getAppIdByApiKey($key));
        $this->assertCount(1, DB::getQueryLog(), 'looked up once');
        $this->assertSame($this->appId, App::getAppIdByApiKey($key));
        $this->assertCount(1, DB::getQueryLog(), 'then from the cache');
        DB::disableQueryLog();
    }
}
