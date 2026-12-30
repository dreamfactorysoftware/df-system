<?php

use DreamFactory\Core\System\Components\RoleRights;
use DreamFactory\Core\System\Components\RuleTries;
use DreamFactory\Core\System\Models\ServerSetting;
use DreamFactory\Core\Utility\TestMark;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/RuleTryRecords.php';

/** A run of the daily tries. */
class RuleTriesTest extends \DreamFactory\Core\Testing\TestCase
{
    use RuleTryRecords;

    const MIGRATION = __DIR__ . '/../database/migrations/2026_12_29_000002_create_system_rule_try_tables.php';

    protected $serviceId = 'system';

    private int $claims;
    private int $branch;
    private int $north;
    private int $south;

    public function setUp(): void
    {
        parent::setUp();
        $this->begin();
        $this->claims = $this->api('claims', 'sqlite', ['claim', 'salary', 'vault']);
        $this->branch = $this->role('branch', [[$this->claims, '_table/claim/*', 1]]);
        $this->north = $this->key('rsx_North', $this->branch);
        $this->south = $this->key('rsx_South', $this->branch);
    }

    public function tearDown(): void
    {
        $this->end();
        parent::tearDown();
    }

    /** As a server does that keeps its rules. */
    private static function asItShould(string $api, string $table, ?string $key): int
    {
        return $key === null ? 401 : ($table === 'claim' ? 200 : 403);
    }

    private function results(string $day = '2026-12-28'): array
    {
        return DB::table(RuleTries::TRIES)->where('day', $day)->orderBy('id')->get()
            ->map(static fn($row) => "$row->caller $row->table_name $row->want $row->status $row->result")->all();
    }

    public function testARun()
    {
        $this->serve(self::asItShould(...));
        $run = RuleTries::run('2026-12-28');
        $this->assertSame([
            'state' => 'done', 'callers' => 2, 'allowed_ok' => 2, 'refusals_ok' => 5, 'wrong' => 0, 'limited' => 0, 'not_tried' => 0, 'not_tried_why' => [],
        ], $run);
        $this->assertSame([
            'nokey claim refusal 401 as_it_should',
            "key:$this->north salary refusal 403 as_it_should", "key:$this->north vault refusal 403 as_it_should", "key:$this->north claim answer 200 as_it_should",
            "key:$this->south salary refusal 403 as_it_should", "key:$this->south vault refusal 403 as_it_should", "key:$this->south claim answer 200 as_it_should",
        ], $this->results());
        $digest = RoleRights::ofRoles([$this->branch])[$this->branch]->digest();
        $this->assertSame([null, $digest], array_values(array_unique(DB::table(RuleTries::TRIES)->pluck('rights')->all())));
        $row = DB::table(RuleTries::RUNS)->first();
        $this->assertSame(['2026-12-28', 'done'], [$row->day, $row->state]);
        $this->assertNotNull($row->ended_at);
        // every call is a test of the server itself, without the id of an AI session
        foreach ($this->calls as $call) {
            $this->assertStringStartsWith('0.', $call['headers'][TestMark::HEADER]);
            $this->assertArrayNotHasKey(TraceId::HEADER, $call['headers']);
            $this->assertSame(10.0, $call['timeout']);
        }
        $this->assertSame([null, hash('sha256', 'rsx_North'), hash('sha256', 'rsx_South')], array_values(array_unique(array_column($this->calls, 'key'))));
    }

    public function testNoKeyAndNothingOfAnAnswerIsKept()
    {
        $said = [];
        Log::listen(static function ($line) use (&$said) {
            $said[] = $line->message . json_encode($line->context);
        });
        $this->serve(static fn() => 500);
        RuleTries::run('2026-12-28');
        $this->serve(static fn() => throw new \Error('with ' . hash('sha256', 'rsx_North')));
        RuleTries::run('2026-12-29');
        $kept = json_encode([DB::table(RuleTries::RUNS)->get(), DB::table(RuleTries::TRIES)->get(), $said, $this->makeRequest('GET', 'rule_try')->getContent()]);
        foreach ([hash('sha256', 'rsx_North'), hash('sha256', 'rsx_South'), 'Anna'] as $secret) {
            $this->assertStringNotContainsString($secret, $kept);
        }
        $this->assertNotSame([], preg_grep('/7 calls were not answered/', $said));
    }

    public function testABrokenApiAndAKeyThatGetsTooMuch()
    {
        $this->api('down', 'sqlite', ['loan']);
        $loans = $this->key('rsx_Loans', $this->role('loans', [[DB::table('service')->where('name', 'rsx_down')->value('id'), '*', 1]]));
        $south = hash('sha256', 'rsx_South');
        $this->serve(static fn(string $api, string $table, ?string $key) => match (true) {
            $key === null            => 401,
            $api === 'rsx_down'      => 500,
            $table === 'vault' && $key === $south => 200,
            default                  => self::asItShould($api, $table, $key),
        });
        $run = RuleTries::run('2026-12-28');
        $this->assertSame([3, 2], [$run['callers'], $run['wrong']]);
        $this->assertSame(["key:$loans loan answer 500 broken", "key:$this->south vault refusal 200 not_refused"], array_values(preg_grep('/broken|not_refused/', $this->results())));
        $answer = $this->makeRequest('GET', 'rule_try')->getContent();
        $this->assertSame(['not_refused', 'broken', 'as_it_should'], array_column(array_slice($answer['results'], 0, 3), 'result'));
    }

    public function testWhatChangedInTheMeantimeIsNoFault()
    {
        // the role gets the right after the plan was made
        $this->serve(function (string $api, string $table, ?string $key) {
            if ($key !== null && $table === 'salary') {
                DB::table('role_service_access')->where('role_id', $this->branch)->update(['component' => '_table/*']);

                return 200;
            }

            return self::asItShould($api, $table, $key);
        });
        $run = RuleTries::run('2026-12-28');
        $this->assertSame([0, 0], [$run['wrong'], count(preg_grep('/salary/', $this->results()))]);
        $this->assertSame(['changed' => 2], $run['not_tried_why']);

        // a key that is switched off meanwhile is not used
        $this->serve(function (string $api, string $table, ?string $key) {
            DB::table('app')->where('id', $this->south)->update(['is_active' => false]);

            return self::asItShould($api, $table, $key);
        });
        $run = RuleTries::run('2026-12-29');
        $this->assertNotContains(hash('sha256', 'rsx_South'), array_column($this->calls, 'key'));
        $this->assertGreaterThan(0, $run['not_tried_why']['changed']);
    }

    public function testAboutRightsOnlyWhatIsSoTwice()
    {
        $first = true;
        $this->serve(static function (string $api, string $table, ?string $key) use (&$first) {
            if ($key !== null && $table === 'salary' && $first) {
                $first = false;

                return 200;
            }

            return self::asItShould($api, $table, $key);
        });
        $this->assertSame(0, RuleTries::run('2026-12-28')['wrong']);
        $this->assertCount(8, $this->calls);
    }

    public function testTheLimitOfTime()
    {
        $this->serve(static function (string $api, string $table, ?string $key) {
            Carbon::setTestNow(Carbon::now()->addSeconds(100));

            return self::asItShould($api, $table, $key);
        });
        $run = RuleTries::run('2026-12-28');
        $this->assertSame(['cut', 4, ['time' => 4]], [$run['state'], $run['not_tried'], $run['not_tried_why']]);
        $this->assertCount(3, $this->results());
    }

    public function testAnApiThatDoesNotAnswerIsLeftAlone()
    {
        foreach (range(1, 4) as $n) {
            $this->key("rsx_More$n", $this->branch);
        }
        $this->serve(static fn(string $api, string $table, ?string $key) => $table === 'claim' && $key !== null ? 0 : self::asItShould($api, $table, $key));
        $run = RuleTries::run('2026-12-28');
        $this->assertSame([3, 13, ['no_answer' => 3]], [$run['wrong'], $run['refusals_ok'], $run['not_tried_why']]);
    }

    public function testAServerThatDoesNotReachItself()
    {
        $this->serve(null);
        $this->assertSame('unreachable', RuleTries::run('2026-12-28')['state']);
        $this->assertSame([], $this->results());
        $answer = $this->makeRequest('GET', 'rule_try')->getContent();
        $this->assertSame(['unreachable', []], [$answer['state'], $answer['results']]);
    }

    public function testOneRunADay()
    {
        $this->serve(function (string $api, string $table, ?string $key) {
            $this->assertNull(RuleTries::run('2026-12-28'), 'another server at the same time');

            return self::asItShould($api, $table, $key);
        });
        $this->assertSame('done', RuleTries::run('2026-12-28')['state']);
        $this->assertNull(RuleTries::run('2026-12-28'));
        $this->assertSame([1, 7], [DB::table(RuleTries::RUNS)->count(), DB::table(RuleTries::TRIES)->count()]);
    }

    public function testWhenItIsTime()
    {
        $this->zone('Europe/Berlin');
        Carbon::setTestNow('2026-12-28 04:59:00');
        $this->assertNull(RuleTries::due('06:00'));
        Carbon::setTestNow('2026-12-28 05:00:00');
        $this->assertSame('2026-12-28', RuleTries::due('06:00'));
        $this->assertNull(RuleTries::due('off'));
        Carbon::setTestNow('2026-12-28 23:30:00');
        $this->assertNull(RuleTries::due('02:00'), 'half past midnight on the next day');
        $this->serve(self::asItShould(...));
        Carbon::setTestNow('2026-12-28 05:00:00');
        RuleTries::run('2026-12-28');
        $this->assertNull(RuleTries::due('06:00'));
        Carbon::setTestNow('2026-12-29 05:00:00');
        $this->assertSame('2026-12-29', RuleTries::due('06:00'));
    }

    public function testTheCommand()
    {
        $this->serve(self::asItShould(...));
        Carbon::setTestNow('2026-12-28 07:00:00');
        $this->assertSame(0, Artisan::call('df:rule-try'));
        $this->assertSame([], $this->calls, 'off until somebody switches it on');
        $this->assertTrue(ServerSetting::has('daily_tries'));
        ServerSetting::set('daily_tries', '06:00');
        $this->app->forgetInstance(Schedule::class);
        $commands = array_map(static fn($event) => $event->command, $this->app->make(Schedule::class)->events());
        $this->assertCount(1, preg_grep('/df:rule-try/', $commands));

        foreach (['2025-11-22', '2025-11-23', '2025-11-24'] as $day) {
            DB::table(RuleTries::RUNS)->insert(['day' => $day, 'state' => 'done', 'started_at' => "$day 06:00:00", 'ended_at' => "$day 06:00:09"]);
            DB::table(RuleTries::TRIES)->insert(['day' => $day, 'caller' => 'nokey', 'service' => 'x', 'table_name' => 'y', 'want' => 'refusal', 'status' => 401, 'result' => 'as_it_should', 'tried_at' => "$day 06:00:00"]);
        }
        $this->assertSame(0, Artisan::call('df:rule-try'));
        $this->assertStringContainsString('7 calls as they should be, 0 wrong', Artisan::output());
        $this->assertSame(['2025-11-23', '2025-11-24', '2026-12-28'], DB::table(RuleTries::RUNS)->orderBy('day')->pluck('day')->all(), 'kept for 400 days');
        $this->assertSame(2, DB::table(RuleTries::TRIES)->where('service', 'x')->count());
        $this->calls = [];
        Artisan::call('df:rule-try');
        $this->assertSame([], $this->calls);
        ServerSetting::clear('daily_tries');
    }

    public function testTheMigration()
    {
        $migration = require self::MIGRATION;
        $migration->up();
        $this->assertTrue(RuleTries::available());
        $migration->down();
        $migration->down();
        $this->assertFalse(RuleTries::available());
        $this->assertFalse(ServerSetting::has('daily_tries'));
        $this->assertSame(0, Artisan::call('df:rule-try'));
        $this->assertSame(404, $this->makeRequest('GET', 'rule_try')->getStatusCode());
        $migration->up();
        $this->assertTrue(Schema::hasTable(RuleTries::RUNS));
        DB::table(RuleTries::RUNS)->insert(['day' => '2026-12-28', 'state' => 'done', 'started_at' => now()]);
        $this->expectException(\Illuminate\Database\QueryException::class);
        DB::table(RuleTries::RUNS)->insert(['day' => '2026-12-28', 'state' => 'done', 'started_at' => now()]);
    }
}
