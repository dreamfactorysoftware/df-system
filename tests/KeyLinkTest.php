<?php

use DreamFactory\Core\Contracts\ServiceResponseInterface;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Events\ApiEvent;
use DreamFactory\Core\Events\PostProcessApiEvent;
use DreamFactory\Core\Events\PreProcessApiEvent;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\System\Components\AccessUsageReport;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\KeyLinks;
use DreamFactory\Core\System\Models\ServerSetting;
use DreamFactory\Core\System\Resources\KeyLink;
use DreamFactory\Core\Utility\Session;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Schema;

/**
 * system/key_link: a link that shows an API key once and then ends.
 */
class KeyLinkTest extends \DreamFactory\Core\Testing\TestCase
{
    const RESOURCE = 'key_link';

    const FULL_MASK = VerbsMask::GET_MASK | VerbsMask::POST_MASK | VerbsMask::PUT_MASK | VerbsMask::PATCH_MASK | VerbsMask::DELETE_MASK;

    protected $serviceId = 'system';

    protected int $admin;

    protected int $role;

    protected int $appId;

    protected string $key;

    public function setUp(): void
    {
        parent::setUp();
        $this->cleanUp();
        Carbon::setTestNow('2026-12-27 14:03:00');
        $this->admin = Model::unguarded(fn() => User::create([
            'name' => 'Alex Admin', 'email' => 'klt_admin@test.com', 'password' => 'KeyLink#Test-123', 'is_sys_admin' => true, 'is_active' => true,
        ]))->id;
        $this->asAdmin();
        $db = DB::table('service')->where('name', 'db')->value('id');
        $files = DB::table('service')->where('name', 'files')->value('id');
        $this->role = Role::create(['name' => 'klt_role', 'is_active' => true])->id;
        foreach ([
            [$db, '_table/claims/*', 3, 1], [$db, '_table/claims', 3, 3], [$db, '_table/notes/*', 1, 1], [$db, '_table/ssn/*', 0, 1],
            [$files, '*', 1, 2], [null, '', 1, 1],
        ] as [$service, $component, $verbs, $requestors]) {
            DB::table('role_service_access')->insert([
                'role_id' => $this->role, 'service_id' => $service, 'component' => $component, 'verb_mask' => $verbs,
                'requestor_mask' => $requestors, 'filters' => '[]', 'filter_op' => 'AND',
                'created_date' => now(), 'last_modified_date' => now(),
            ]);
        }
        $this->key = bin2hex(random_bytes(32));
        $this->appId = App::create([
            'name' => 'klt_app', 'api_key' => $this->key, 'is_active' => true, 'type' => 0, 'role_id' => $this->role,
        ])->id;
        ChangeLog::flush();
        DB::table(ChangeLog::TABLE)->delete();
    }

    public function tearDown(): void
    {
        $this->cleanUp();
        Session::flush();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function cleanUp(): void
    {
        Carbon::setTestNow();
        Cache::flush();
        App::where('name', 'like', 'klt_%')->delete();
        Role::where('name', 'like', 'klt_%')->delete();
        User::where('email', 'like', 'klt_%')->delete();
        DB::table(KeyLinks::TABLE)->delete();
        DB::table(ServerSetting::TABLE)->where('name', 'key_links')->delete();
        ServerSetting::reset();
        ChangeLog::reset();
        DB::table(ChangeLog::TABLE)->delete();
    }

    protected function asAdmin(): void
    {
        Session::flush();
        Session::setUserInfo(['id' => $this->admin, 'name' => 'Alex Admin', 'email' => 'klt_admin@test.com', 'is_sys_admin' => true]);
    }

    /** Somebody with a role that has these components of the system service: [component => verb mask]. */
    protected function withRole(array $access, bool $admin): void
    {
        Session::flush();
        Session::setUserInfo(['id' => $this->admin, 'email' => 'klt_admin@test.com', 'is_sys_admin' => $admin]);
        Session::put('has_role', true);
        Session::put('role.services', array_map(
            fn($component, $mask) => ['service' => 'system', 'component' => $component, 'verb_mask' => $mask],
            array_keys($access),
            $access
        ));
    }

    protected function ask(string $verb, string $path = '', array $payload = [], array $query = []): ServiceResponseInterface
    {
        return $this->makeRequest($verb, static::RESOURCE . $path, $query, $payload);
    }

    /** @return array the link, with its token */
    protected function make(array $more = []): array
    {
        $this->asAdmin();
        $rs = $this->ask(Verbs::POST, '', ['app_id' => $this->appId] + $more);
        $this->assertSame(201, $rs->getStatusCode(), json_encode($rs->getContent()));

        return $rs->getContent();
    }

    protected function open(string $token): ServiceResponseInterface
    {
        Session::flush();

        return $this->ask(Verbs::POST, '/open', ['token' => $token]);
    }

    /** @return array the context of the error, after a look at the sentence */
    protected function assertGone(string $sentence, string $token): array
    {
        $rs = $this->open($token);
        $error = $rs->getContent()['error'] ?? [];
        $this->assertSame([410, $sentence], [$rs->getStatusCode(), $error['message'] ?? null], json_encode($rs->getContent()));
        $this->assertStringNotContainsString($this->key, json_encode($rs->getContent()));
        $this->assertSame('no-store', $rs->getHeaders()['Cache-Control']);

        return $error['context'];
    }

    protected function listed(): array
    {
        $this->asAdmin();

        return $this->ask(Verbs::GET, '', [], ['app_id' => $this->appId])->getContent()[static::$wrapper];
    }

    protected function notes(): array
    {
        ChangeLog::flush();

        return DB::table(ChangeLog::TABLE)->where('record_type', 'key')->where('record_id', (string)$this->appId)->orderBy('id')->get()
            ->map(fn($row) => [$row->actor, $row->via, json_decode($row->changes, true)])->all();
    }

    public function testALinkIsMadeWithATokenThatIsToldOnce()
    {
        $rs = $this->ask(Verbs::POST, '', ['app_id' => $this->appId]);
        $this->assertSame(201, $rs->getStatusCode());
        $this->assertSame('no-store', $rs->getHeaders()['Cache-Control']);
        $link = $rs->getContent();
        $this->assertSame(['id', 'token', 'expires_at'], array_keys($link));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $link['token']);
        $this->assertSame('2026-12-28 14:03:00', $link['expires_at']);

        $row = (array)DB::table(KeyLinks::TABLE)->first();
        $this->assertSame(hash('sha256', $link['token']), $row['token_digest']);
        $this->assertSame(hash('sha256', $this->key), $row['key_digest']);
        $this->assertStringNotContainsString($link['token'], json_encode($row));
        $this->assertStringNotContainsString($this->key, json_encode($row));

        $this->assertSame([[
            'id'         => $link['id'],
            'app_id'     => $this->appId,
            'state'      => 'open',
            'for_whom'   => null,
            'made_by'    => 'Alex Admin',
            'made_at'    => '2026-12-27 14:03:00',
            'expires_at' => '2026-12-28 14:03:00',
            'opened_at'  => null,
            'ended_at'   => null,
        ]], $this->listed());
        $this->assertNotSame($link['token'], $this->make()['token']);
    }

    public function testSeveralLinksAreToldApartByForWhomTheyAre()
    {
        $first = $this->make(['for_whom' => '  Billing team ']);
        $this->make(['for_whom' => '']);
        $this->make(['for_whom' => 'Night shift']);
        $this->assertSame(['Night shift', null, 'Billing team'], array_column($this->listed(), 'for_whom'));
        // for the list only: whoever opens the link does not see it
        $this->assertStringNotContainsString('Billing team', json_encode($this->open($first['token'])->getContent()));

        $this->asAdmin();
        foreach ([str_repeat('x', KeyLinks::MOST_WHOM + 1), "two\nlines", ['x'], 7] as $wrong) {
            $rs = $this->ask(Verbs::POST, '', ['app_id' => $this->appId, 'for_whom' => $wrong]);
            $this->assertSame(400, $rs->getStatusCode(), json_encode($wrong));
        }
        $this->assertCount(3, $this->listed());
    }

    public function testWithoutTheMigrationForWhomALinkIsMadeAsBefore()
    {
        $file = dirname((new ReflectionClass(KeyLinks::class))->getFileName(), 3) . '/database/migrations/2026_12_29_000005_add_for_whom_to_app_key_link_table.php';
        (include $file)->down();
        try {
            $this->assertFalse(KeyLinks::storesWhom());
            $this->make();
            $this->assertNull($this->listed()[0]['for_whom']);
            $this->assertSame(404, $this->ask(Verbs::POST, '', ['app_id' => $this->appId, 'for_whom' => 'Billing team'])->getStatusCode());
        } finally {
            (include $file)->up();
        }
        (include $file)->up();
        $this->assertTrue(KeyLinks::storesWhom());
    }

    public function testHowLongALinkIsValid()
    {
        $this->assertSame('2026-12-27 15:03:00', $this->make(['valid_for' => '1h'])['expires_at']);
        $this->assertSame('2026-12-28 14:03:00', $this->make(['valid_for' => '24h'])['expires_at']);
        $this->assertSame('2027-01-03 14:03:00', $this->make(['valid_for' => '7d'])['expires_at']);
        foreach (['30d', '', 24, ['1h']] as $other) {
            $rs = $this->ask(Verbs::POST, '', ['app_id' => $this->appId, 'valid_for' => $other]);
            $this->assertSame(400, $rs->getStatusCode(), json_encode($other));
        }
    }

    public function testALinkNeedsAKeyThatIsOn()
    {
        foreach ([[[], 400], [['app_id' => 'x'], 400], [['app_id' => [1]], 400], [['app_id' => true], 400], [['app_id' => 99999999], 404]] as [$payload, $status]) {
            $this->assertSame($status, $this->ask(Verbs::POST, '', $payload ?: ['x' => 1])->getStatusCode(), json_encode($payload));
        }
        App::find($this->appId)->update(['is_active' => false]);
        $this->assertSame(409, $this->ask(Verbs::POST, '', ['app_id' => $this->appId])->getStatusCode());
        $this->assertSame(0, DB::table(KeyLinks::TABLE)->count());
    }

    public function testTheKeyIsGivenOnce()
    {
        $link = $this->make();
        Carbon::setTestNow('2026-12-27 14:30:00');
        $rs = $this->open($link['token']);

        $this->assertSame(200, $rs->getStatusCode(), json_encode($rs->getContent()));
        $this->assertSame('no-store', $rs->getHeaders()['Cache-Control']);
        $services = DB::table('service')->whereIn('name', ['db'])->pluck('label', 'name');
        $db = ['service' => 'db', 'label' => $services['db'], 'type' => DB::table('service')->where('name', 'db')->value('type')];
        $answer = $rs->getContent();
        $can = $answer['can'];
        usort($can, fn($a, $b) => [$a['service'], count($a['verbs'])] <=> [$b['service'], count($b['verbs'])]);
        $this->assertSame([
            ['service' => null, 'label' => null, 'type' => null, 'components' => [''], 'verbs' => ['GET']],
            $db + ['components' => ['_table/ssn/*'], 'verbs' => []],
            $db + ['components' => ['_table/notes/*'], 'verbs' => ['GET']],
            $db + ['components' => ['_table/claims', '_table/claims/*'], 'verbs' => ['GET', 'POST']],
        ], $can);
        unset($answer['can']);
        $this->assertSame([
            'name'       => 'klt_app',
            'api_key'    => $this->key,
            'active'     => true,
            'made_by'    => 'Alex Admin',
            'expires_at' => '2026-12-28 14:03:00',
        ], $answer);

        Carbon::setTestNow('2026-12-27 18:00:00');
        $this->assertSame(
            ['code' => 'opened', 'at' => '2026-12-27 14:30:00', 'made_by' => 'Alex Admin', 'key' => null],
            $this->assertGone('Opened Dec 27, 14:30 UTC. If that was not you, tell Alex Admin.', $link['token'])
        );
        $this->assertSame(['opened', '2026-12-27 14:30:00'], [$this->listed()[0]['state'], $this->listed()[0]['opened_at']]);
    }

    public function testOfTwoAtTheSameTimeOneGetsTheKey()
    {
        $link = $this->make();
        $other = null;
        // the other one comes in when this one has looked at the link and has not closed it yet
        DB::listen(function (QueryExecuted $query) use ($link, &$other) {
            if ($other === null && str_contains($query->sql, 'role_service_access')) {
                $other = false;
                $other = KeyLinks::open($link['token']);
            }
        });
        $this->assertSame('opened', $this->assertGone('Opened Dec 27, 14:03 UTC. If that was not you, tell Alex Admin.', $link['token'])['code']);
        $this->assertSame($this->key, $other['api_key']);
    }

    public function testAKeyWithoutARoleAndOneWhoseRoleIsOff()
    {
        $link = $this->make();
        Role::find($this->role)->update(['is_active' => false]);
        $this->assertFalse($this->open($link['token'])->getContent()['active']);

        App::find($this->appId)->update(['role_id' => null]);
        $answer = $this->open($this->make()['token'])->getContent();
        $this->assertSame([true, []], [$answer['active'], $answer['can']]);
    }

    public function testAnExpiredLink()
    {
        $link = $this->make(['valid_for' => '1h']);
        Carbon::setTestNow('2026-12-27 15:02:59');
        $this->assertSame('open', $this->listed()[0]['state']);
        Carbon::setTestNow('2026-12-27 15:03:00');
        $this->assertSame('expired', $this->listed()[0]['state']);
        $context = $this->assertGone('This link expired Dec 27, 15:03 UTC. Ask Alex Admin for a new one.', $link['token']);
        $this->assertSame(['expired', '2026-12-27 15:03:00'], [$context['code'], $context['at']]);
    }

    public function testAnAdministratorEndsALink()
    {
        $link = $this->make();
        $this->assertSame(['ended', '2026-12-27 14:03:00'], array_values(array_intersect_key(
            $this->ask(Verbs::DELETE, '/' . $link['id'])->getContent(),
            ['state' => 1, 'ended_at' => 1]
        )));
        $context = $this->assertGone('This link was ended Dec 27, 14:03 UTC. Ask Alex Admin for a new one.', $link['token']);
        $this->assertSame('ended', $context['code']);

        // one that was opened before stays opened
        $link = $this->make();
        $this->open($link['token']);
        $this->asAdmin();
        $this->assertSame('opened', $this->ask(Verbs::DELETE, '/' . $link['id'])->getContent()['state']);

        $this->assertSame(404, $this->ask(Verbs::DELETE, '/99999999')->getStatusCode());
        $this->assertSame(404, $this->ask(Verbs::DELETE, '/' . $link['id'] . 'x')->getStatusCode());
        $this->assertSame(400, $this->ask(Verbs::DELETE)->getStatusCode());
    }

    public function testTheUseOfKeysNamesTheLatestLink()
    {
        $link = fn() => array_column(AccessUsageReport::build('app')['resource'], 'link', 'subject_id');
        $this->assertNull($link()[$this->appId]);
        $this->make();
        $made = $this->make();
        $this->assertSame([
            'id' => $made['id'], 'state' => 'open', 'made_at' => '2026-12-27 14:03:00', 'expires_at' => $made['expires_at'], 'opened_at' => null,
        ], $link()[$this->appId]);
        $this->open($made['token']);
        $this->assertSame(['opened', '2026-12-27 14:03:00'], [$link()[$this->appId]['state'], $link()[$this->appId]['opened_at']]);
        $this->assertArrayNotHasKey('link', AccessUsageReport::build('role')['resource'][0]);

        // a key that was made later under the same id
        DB::table('app')->where('id', $this->appId)->update(['created_date' => '2026-12-27 15:00:00']);
        $this->assertNull($link()[$this->appId]);
        $this->asAdmin();
        $listed = fn() => array_column($this->ask(Verbs::GET, '', [], ['app_id' => $this->appId])->getContent()['resource'], 'id');
        $this->assertSame([], $listed());
        \Illuminate\Support\Carbon::setTestNow('2026-12-27 15:01:00');
        $this->assertSame([$this->make()['id']], $listed());
    }

    public function testTheUseOfKeysWhenTheApplicationHasAnotherTimeZone()
    {
        $zone = date_default_timezone_get();
        $made = $this->make();
        try {
            date_default_timezone_set('Europe/Berlin');
            DB::table('app')->where('id', $this->appId)->update(['created_date' => '2026-12-27 15:02:00']);
            $this->assertSame($made['id'], array_column(AccessUsageReport::build('app')['resource'], 'link', 'subject_id')[$this->appId]['id']);
        } finally {
            date_default_timezone_set($zone);
        }
    }

    public function testALinkIsForTheKeyItWasMadeFor()
    {
        $link = $this->make();
        App::find($this->appId)->update(['is_active' => false]);
        $context = $this->assertGone('The key is switched off. Ask Alex Admin.', $link['token']);
        $this->assertSame(['key_changed', null, 'off'], [$context['code'], $context['at'], $context['key']]);
        $this->assertSame('key_changed', $this->listed()[0]['state']);

        App::find($this->appId)->update(['is_active' => true]);
        $this->assertSame('open', $this->listed()[0]['state']);

        // the old key may go on working for a while; the link does not give it
        $this->asAdmin();
        $rs = $this->makeRequest(Verbs::PATCH, 'app/' . $this->appId, ['old_key_hours' => 24], ['api_key' => bin2hex(random_bytes(32))]);
        $this->assertSame(200, $rs->getStatusCode());
        $context = $this->assertGone('The key was replaced after this link was made. Ask Alex Admin for a new link.', $link['token']);
        $this->assertSame(['key_changed', 'replaced'], [$context['code'], $context['key']]);

        App::find($this->appId)->delete();
        $context = $this->assertGone('The key was deleted after this link was made. Ask Alex Admin.', $link['token']);
        $this->assertSame(['key_changed', 'deleted'], [$context['code'], $context['key']]);
    }

    public function testTheMakerMayBeGone()
    {
        $link = $this->make();
        $this->open($link['token']);
        DB::table('user')->where('id', $this->admin)->delete();
        $context = $this->assertGone('Opened Dec 27, 14:03 UTC. If that was not you, tell an administrator.', $link['token']);
        $this->assertNull($context['made_by']);
    }

    public function testUnknownTokensAreCountedPerAddress()
    {
        config(['df.login_attempts.max_attempts_per_ip' => 3]);
        $this->app['request']->server->set('REMOTE_ADDR', '198.51.100.7');
        $link = $this->make();
        $this->open($link['token']);
        for ($i = 0; $i < 5; $i++) {
            $this->assertSame(410, $this->open($link['token'])->getStatusCode()); // a link that was there
        }
        for ($i = 0; $i < 3; $i++) {
            $rs = $this->open("no-link-$i");
            $this->assertSame([404, 'no-store'], [$rs->getStatusCode(), $rs->getHeaders()['Cache-Control']]);
        }
        $next = $this->make();
        $rs = $this->open($next['token']);
        $this->assertSame(429, $rs->getStatusCode());
        $this->assertGreaterThan(0, (int)$rs->getHeaders()['Retry-After']);

        $this->app['request']->server->set('REMOTE_ADDR', '198.51.100.8');
        $this->assertSame(200, $this->open($next['token'])->getStatusCode());
    }

    public function testTheTokenIsTakenFromTheBodyOnly()
    {
        $link = $this->make();
        Session::flush();
        foreach ([[[], ['token' => $link['token']]], [['token' => $link['token']], ['token' => $link['token']]], [['token' => [$link['token']]], []]] as [$payload, $query]) {
            $this->assertSame(400, $this->ask(Verbs::POST, '/open', $payload, $query)->getStatusCode());
        }
        $this->assertSame('open', $this->listed()[0]['state']);
        $this->asAdmin();
        $this->assertSame(404, $this->ask(Verbs::POST, '/open/' . $link['id'], ['token' => $link['token']])->getStatusCode());
        $this->assertSame('open', $this->listed()[0]['state']);
        $this->assertSame(200, $this->open($link['token'])->getStatusCode());
    }

    public function testOnlyOpeningNeedsNoSession()
    {
        Session::flush();
        $allowed = fn(string $verb, string $path) => Session::checkServicePermission($verb, 'system', $path, 1, false);
        $this->assertTrue($allowed(Verbs::POST, 'key_link/open'));
        foreach ([[Verbs::GET, 'key_link/open'], [Verbs::POST, 'key_link'], [Verbs::GET, 'key_link'], [Verbs::DELETE, 'key_link/1']] as $call) {
            $this->assertFalse($allowed(...$call), implode(' ', $call));
        }
    }

    public function testWhoMayMakeSeeAndEndLinks()
    {
        $link = $this->make();
        $answers = function (): array {
            return [
                $this->ask(Verbs::GET, '', [], ['app_id' => $this->appId])->getStatusCode(),
                $this->ask(Verbs::POST, '', ['app_id' => $this->appId])->getStatusCode(),
                $this->ask(Verbs::DELETE, '/' . DB::table(KeyLinks::TABLE)->max('id'))->getStatusCode(),
            ];
        };
        $all = static::FULL_MASK;
        $this->withRole(['*' => $all, 'key_link/*' => $all, 'app/*' => $all], false);
        $this->assertSame([403, 403, 403], $answers(), 'a user who is no administrator');
        $this->withRole(['key_link/*' => $all], true);
        $this->assertSame([403, 403, 403], $answers(), 'an administrator without access to keys');
        $this->withRole(['key_link/*' => $all, 'app/*' => VerbsMask::GET_MASK], true);
        $this->assertSame([403, 403, 403], $answers(), 'an administrator who may only read keys');
        $this->withRole(['key_link/*' => $all, 'app/' . ($this->appId + 1) => $all], true);
        $this->assertSame([403, 403, 403], $answers(), 'an administrator of another key');
        $this->assertSame([[$link['id'], 'open']], array_map(fn($l) => [$l['id'], $l['state']], $this->listed()));

        $this->withRole(['key_link/*' => $all, 'app/*' => $all], true);
        $this->assertSame([200, 201, 200], $answers(), 'an administrator of keys');
    }

    public function testTheChangeLogOfTheKeyTellsOfItsLinks()
    {
        $first = $this->make(['valid_for' => '1h']);
        $this->open($first['token']);
        $second = $this->make();
        $this->ask(Verbs::DELETE, '/' . $second['id']);
        $this->ask(Verbs::DELETE, '/' . $second['id']);
        $this->open($first['token']);
        $third = $this->make();
        $this->ask(Verbs::POST, '/open', ['token' => $third['token']]); // by somebody who is signed in
        $line = fn(int $id, ?array $old, array $new) => [['field' => 'link', 'id' => $id, 'old' => $old, 'new' => $new]];
        $open = ['state' => 'open'];
        $this->assertSame([
            ['Alex Admin', 'console', $line($first['id'], null, $open + ['expires_at' => '2026-12-27 15:03:00'])],
            [null, 'link', $line($first['id'], $open, ['state' => 'opened'])],
            ['Alex Admin', 'console', $line($second['id'], null, $open + ['expires_at' => '2026-12-28 14:03:00'])],
            ['Alex Admin', 'console', $line($second['id'], $open, ['state' => 'ended'])],
            ['Alex Admin', 'console', $line($third['id'], null, $open + ['expires_at' => '2026-12-28 14:03:00'])],
            ['Alex Admin', 'link', $line($third['id'], $open, ['state' => 'opened'])],
        ], $this->notes());

        $this->asAdmin();
        $entries = $this->makeRequest(Verbs::GET, 'change_log', ['type' => 'key', 'undo' => true])->getContent()[static::$wrapper];
        $this->assertSame([false], array_values(array_unique(array_column(array_column($entries, 'undo'), 'possible'))));
    }

    /** Calls through all middleware: what the server writes down, wherever it does. */
    public function testTokenAndKeyAreWrittenNowhere()
    {
        $written = [];
        Event::listen(MessageLogged::class, function ($e) use (&$written) {
            $written[] = $e->message . json_encode($e->context, JSON_PARTIAL_OUTPUT_ON_ERROR);
        });
        $events = [];
        Event::listen([PreProcessApiEvent::class, PostProcessApiEvent::class, ApiEvent::class], function ($e) use (&$events) {
            $events[] = $e->name;
        });
        $errors = tempnam(sys_get_temp_dir(), 'klt');
        $before = ini_set('error_log', $errors);
        config(['df.db.query_log_enabled' => true]);
        $signedIn = ['PHP_AUTH_USER' => 'klt_admin@test.com', 'PHP_AUTH_PW' => 'KeyLink#Test-123'];
        $send = function (string $method, string $path, array $body = [], array $server = []) {
            Session::flush();

            // quietly: the key check changes a session setting, which PHP refuses once a test has printed something
            return @$this->call($method, "/api/v2/$path", [], [], [], $server + [
                'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
            ], json_encode($body));
        };
        try {
            $made = $send('POST', 'system/key_link', ['app_id' => $this->appId], $signedIn);
            $this->assertSame(201, $made->getStatusCode(), $made->getContent());
            $token = $made->json('token');
            $this->assertStringContainsString('no-store', $made->headers->get('Cache-Control'));
            $opened = $send('POST', 'system/key_link/open', ['token' => $token]);
            $this->assertSame([200, $this->key], [$opened->getStatusCode(), $opened->json('api_key')], $opened->getContent());
            $this->assertStringContainsString('no-store', $opened->headers->get('Cache-Control'));
            $this->assertSame(410, $send('POST', 'system/key_link/open', ['token' => $token])->getStatusCode());
            $this->assertSame(404, $send('POST', 'system/key_link/open', ['token' => $unknown = strrev($token)])->getStatusCode());
            $this->assertNotSame(200, $send('GET', 'system/key_link/open', ['token' => $token])->getStatusCode());
            $this->assertSame(200, $send('GET', 'system/key_link?app_id=' . $this->appId, [], $signedIn)->getStatusCode());
            $send('GET', 'db/_table/claims'); // one that the request log has
        } finally {
            ini_set('error_log', (string)$before);
            $written[] = (string)file_get_contents($errors);
            unlink($errors);
        }

        $this->assertNotEmpty(preg_grep('/key_link/', $written));
        $this->assertStringContainsString('#410', end($written));
        $this->assertSame(
            ['system.key_link.get.pre_process', 'system.key_link.get.post_process', 'system.key_link.get'],
            array_values(preg_grep('/key_link/', $events))
        );
        $tables = [];
        foreach (Schema::getTables() as $table) {
            foreach (DB::table($table['name'])->get() as $row) {
                $tables[$table['name']][] = json_encode($row, JSON_INVALID_UTF8_SUBSTITUTE);
            }
        }
        if (class_exists('DreamFactory\Core\Agents\Http\Middleware\ActivityLedger')) {
            $this->assertNotEmpty($tables['agent_activity_ledger'] ?? []);
        }
        $this->assertCount(2, $this->notes());
        $all = $tables + ['log' => $written];
        unset($all['app']);
        foreach ($all as $where => $lines) {
            foreach (['token' => $token, 'unknown token' => $unknown, 'key' => $this->key] as $what => $secret) {
                $this->assertStringNotContainsString($secret, implode("\n", $lines), "$what in $where");
            }
        }
    }

    public function testSwitchedOff()
    {
        $link = $this->make();
        foreach ([false, 'false', 'off', '0'] as $off) {
            config(['df.key_links' => $off]);
            $this->assertFalse(KeyLinks::enabled());
        }
        $this->asAdmin();
        $missing = $this->makeRequest(Verbs::POST, 'no_such_thing', [], ['app_id' => $this->appId]);
        $rs = $this->ask(Verbs::POST, '', ['app_id' => $this->appId]);
        $this->assertSame(404, $rs->getStatusCode());
        $this->assertSame(
            str_replace('no_such_thing', static::RESOURCE, json_encode($missing->getContent())),
            json_encode($rs->getContent())
        );
        $this->assertSame($rs->getContent(), $this->open($link['token'])->getContent());
        // what is there can still be seen and ended
        $this->assertSame('open', $this->listed()[0]['state']);
        $this->assertSame('ended', $this->ask(Verbs::DELETE, '/' . $link['id'])->getContent()['state']);

        foreach ([true, 'true', 'on', '1'] as $on) {
            config(['df.key_links' => $on]);
            $this->assertTrue(KeyLinks::enabled());
        }
    }

    public function testAnAdministratorSwitchesLinksOffAndOn()
    {
        $link = $this->make();
        $answers = function (): array {
            $this->asAdmin();

            return [
                $this->makeRequest(Verbs::GET, 'environment')->getContent()['platform']['key_links'],
                $this->ask(Verbs::POST, '', ['app_id' => $this->appId])->getStatusCode(),
            ];
        };
        $this->assertSame([true, 201], $answers());

        $rs = $this->makeRequest(Verbs::PATCH, 'server_setting/key_links', [], ['value' => 'off']);
        $this->assertSame(
            ['key_links', 'off', 'on', 'override', ['on', 'off']],
            array_values(array_diff_key($rs->getContent(), ['label' => 1])),
            json_encode($rs->getContent())
        );
        $this->assertSame([false, 404], $answers());
        $this->assertSame(404, $this->open($link['token'])->getStatusCode());
        // as the next request finds it
        ServerSetting::reset();
        config(['df.key_links' => 'on']);
        ServerSetting::applyAll();
        $this->assertSame([false, 404], $answers());

        $this->makeRequest(Verbs::DELETE, 'server_setting/key_links');
        $this->assertSame([true, 201], $answers());
        $this->assertSame(200, $this->open($link['token'])->getStatusCode());

        $platform = fn() => $this->makeRequest(Verbs::GET, 'environment')->getContent()['platform'] ?? [];
        Session::setUserInfo(['id' => $this->admin, 'email' => 'klt_admin@test.com', 'is_sys_admin' => false]);
        $this->assertArrayNotHasKey('key_links', $platform());
        Session::flush();
        $this->assertArrayNotHasKey('key_links', $platform());
    }

    public function testLinksAreRemovedAMonthAfterTheirEnd()
    {
        $ids = [];
        foreach (['expired' => '1h', 'opened' => '7d', 'ended' => '7d'] as $how => $validFor) {
            $ids[$how] = $this->make(['valid_for' => $validFor]);
        }
        $this->open($ids['opened']['token']);
        $this->asAdmin();
        $this->ask(Verbs::DELETE, '/' . $ids['ended']['id']);
        config(['df-change-log.retention_days' => 0]); // links have a time of their own
        $left = function (string $at): array {
            Carbon::setTestNow($at);
            $this->assertSame(0, Artisan::call('df:change-log-prune'));

            return DB::table(KeyLinks::TABLE)->orderBy('id')->pluck('id')->all();
        };
        $this->assertCount(3, $left('2027-01-26 14:03:00'));
        $this->assertSame([$ids['expired']['id']], $left('2027-01-26 14:03:01'));
        config(['df-change-log.retention_days' => -1]);
        $this->assertSame([], $left('2027-01-26 15:03:01'));

        $commands = array_map(fn($e) => (string)$e->command, app(Schedule::class)->events());
        $this->assertCount(1, array_filter($commands, fn($c) => str_contains($c, 'df:change-log-prune')));
    }

    public function testTheMigrationCanRunAgain()
    {
        $file = dirname((new ReflectionClass(KeyLinks::class))->getFileName(), 3) . '/database/migrations/2026_12_27_000001_create_app_key_link_table.php';
        $link = $this->make();
        (include $file)->up();
        $this->assertSame([$link['id']], array_column($this->listed(), 'id'));

        (include $file)->down();
        (include $file)->down();
        $this->assertArrayNotHasKey('link', AccessUsageReport::build('app')['resource'][0]);
        $this->asAdmin();
        $rs = $this->ask(Verbs::GET, '', [], ['app_id' => $this->appId]);
        $this->assertSame(404, $rs->getStatusCode());
        $this->assertStringContainsString('php artisan migrate', $rs->getContent()['error']['message']);
        $this->assertSame(404, $this->open($link['token'])->getStatusCode());
        $this->assertSame(0, Artisan::call('df:change-log-prune'));

        (include $file)->up();
        $this->assertSame([], $this->listed());
        (include dirname($file) . '/2026_12_29_000003_add_show_to_app_key_link_table.php')->up();
        (include dirname($file) . '/2026_12_29_000005_add_for_whom_to_app_key_link_table.php')->up();
    }

    public function testApiDescription()
    {
        $resource = new KeyLink(['name' => static::RESOURCE]);
        $resource->setParent($this->service);
        $paths = $this->invokeMethod($resource, 'getApiDocPaths');
        $this->assertSame(['/key_link', '/key_link/{id}', '/key_link/{id}/mail', '/key_link/open'], array_keys($paths));
        $this->assertSame([['get', 'post'], ['delete'], ['post'], ['post']], array_map('array_keys', array_values($paths)));
        $this->assertSame(['200', '404', '410', '429'], array_map('strval', array_keys($paths['/key_link/open']['post']['responses'])));
        $body = fn(array $call) => $call['requestBody']['content']['application/json']['schema'];
        $this->assertSame(['1h', '24h', '7d'], $body($paths['/key_link']['post'])['properties']['valid_for']['enum']);
        $this->assertSame(['token'], $body($paths['/key_link/open']['post'])['required']);
    }
}
