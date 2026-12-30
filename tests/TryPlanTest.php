<?php

use DreamFactory\Core\System\Components\ChargedApis;
use DreamFactory\Core\System\Components\TryCaller;
use DreamFactory\Core\System\Components\TryLimits;
use DreamFactory\Core\System\Components\TryPlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/RuleTryRecords.php';

/** Which calls the daily tries make. */
class TryPlanTest extends \DreamFactory\Core\Testing\TestCase
{
    use RuleTryRecords;

    protected $serviceId = 'system';

    private int $claims;
    private int $lending;

    public function setUp(): void
    {
        parent::setUp();
        $this->begin();
        $this->claims = $this->api('claims', 'sqlite', ['claim', 'policy', 'salary', 'vault', 'zone']);
        $this->lending = $this->api('lending', 'sqlite', ['loan', 'rate']);
    }

    public function tearDown(): void
    {
        $this->end();
        parent::tearDown();
    }

    /** @return string[] "key:1 answer claims.claim" */
    private function plan(int $most = 1000, ?TryPlan &$plan = null): array
    {
        $plan = TryPlan::make($most);

        return array_map(static fn(array $call) => "{$call['caller']} {$call['want']} " . substr($call['service'], 4) . ".{$call['table']}", $plan->calls);
    }

    private function of(string $caller, array $plan): array
    {
        return array_values(array_map(static fn(string $call) => substr($call, strlen($caller) + 1), preg_grep('/^' . preg_quote($caller) . ' /', $plan)));
    }

    public function testOneReadTwoRefusalsAndOneCallWithoutAKey()
    {
        $branch = $this->role('branch', [[$this->claims, '_table/policy/*', 1], [$this->claims, '_table/zone/*', 31], [$this->claims, '_table/vault/*', 2]]);
        $all = $this->role('all', [[$this->lending, '*', 31], [$this->claims, '_table/claim', 1]]);
        $north = $this->key('rsx_North', $branch);
        $south = $this->key('rsx_South', $branch);
        $desk = $this->key('rsx_Desk', $all);
        $plan = $this->plan();
        $this->assertSame(['refusal claims.claim', 'refusal lending.loan'], $this->of('nokey', $plan));
        // no role reads salary and vault: the same two for everybody
        $this->assertSame(['refusal claims.salary', 'refusal claims.vault', 'answer claims.policy'], $this->of("key:$north", $plan));
        $this->assertSame($this->of("key:$north", $plan), $this->of("key:$south", $plan));
        $this->assertSame(['refusal claims.salary', 'refusal claims.vault', 'answer claims.claim'], $this->of("key:$desk", $plan));
        $this->assertCount(11, $plan);
    }

    public function testRefusalsByNameWhereSomebodyReadsEverything()
    {
        $this->role('reader', [[$this->claims, '*', 1], [$this->lending, '_table/*', 1]]);
        $key = $this->key('rsx_North', $this->role('branch', [[$this->claims, '_table/claim/*', 1], [$this->claims, '_table/policy/*', 1]]));
        $this->assertSame(['refusal claims.salary', 'refusal claims.vault', 'answer claims.claim'], $this->of("key:$key", $this->plan()));
        $all = $this->key('rsx_All', $this->role('all', [[null, '*', 31]]));
        $this->assertSame(['answer claims.claim'], $this->of("key:$all", $this->plan()));
    }

    /** A role may allow single records without the list, which is what a try asks for. */
    public function testOnlyListsAreReadAndSingleRecordsAreNoRefusal()
    {
        $role = $this->role('one', [[$this->claims, '_table/claim/{id}', 1], [$this->claims, '_table/policy', 1]]);
        $key = $this->key('rsx_One', $role);
        $calls = $this->of("key:$key", $this->plan());
        $this->assertSame('answer claims.policy', end($calls));
        $this->assertSame([], preg_grep('/refusal claims\.policy/', $calls));
    }

    public function testNothingButDatabases()
    {
        $rates = $this->api('rates', 'rws');
        $off = $this->api('off', 'sqlite', ['old'], ['is_active' => false]);
        $file = $this->api('papers', 'local_file');
        $key = $this->key('rsx_All', $this->role('all', [[$rates, '*', 31], [$off, '*', 31], [$file, '*', 31], [null, '*', 31]]));
        $plan = $this->plan();
        $this->assertSame([], preg_grep('/ (rates|off|papers)\./', $plan));
        $this->assertSame(['answer claims.claim'], $this->of("key:$key", $plan));
    }

    public function testOnlyWhatWorks()
    {
        $lines = [[$this->claims, '_table/claim/*', 1]];
        $role = $this->role('branch', $lines);
        $this->key('rsx_Off', $role, ['is_active' => false]);
        $this->key('rsx_RoleOff', $this->role('off', $lines, false));
        $this->key('rsx_NoRole', null);
        $door = $this->key('rsx_Door', null);
        $this->gives($this->person('Dora'), $door, $role);
        $this->assertSame(['nokey', 'nokey'], array_map(static fn(string $call) => strtok($call, ' '), $this->plan()));
    }

    public function testAgentsWhileTheirKeyIsValid()
    {
        if (!Schema::hasTable('agents')) {
            $this->markTestSkipped('df-agents is not installed.');
        }
        $role = $this->role('agent', [[$this->claims, '_table/claim/*', 1]]);
        foreach (['fresh' => 10, 'ended' => 300, 'ending' => 235] as $name => $minutes) {
            $id = DB::table('agents')->insertGetId(['name' => "rsx_$name", 'owner_id' => 1, 'role_id' => $role, 'api_key' => "rsx-$name", 'key_ttl_hours' => 4, 'is_active' => true,
                'key_issued_at' => Carbon::now(config('app.timezone'))->subMinutes($minutes)->format('Y-m-d H:i:s')]);
            $this->key("agent:$id", $role, ['api_key' => "rsx-$name"]);
            $agents[$name] = "agent:$id";
        }
        $callers = array_unique(array_map(static fn(string $call) => strtok($call, ' '), $this->plan()));
        $this->assertSame([$agents['fresh']], array_values(array_diff($callers, ['nokey'])));
    }

    public function testTheTableItReadsMost()
    {
        if (!Schema::hasTable('agent_activity_day')) {
            $this->markTestSkipped('df-agents is not installed.');
        }
        $unread = $this->api('unread');
        $role = $this->role('branch', [[$this->claims, '*', 1], [$unread, '_table/letter/*', 1]]);
        [$north, $south, $east] = [$this->key('rsx_North', $role), $this->key('rsx_South', $role), $this->key('rsx_East', $role)];
        $today = Carbon::now('UTC')->format('Y-m-d');
        foreach ([[$north, 'claims', 'zone', 5, $today], [$north, 'claims', 'claim', 3, $today], [$north, 'claims', 'claim', 3, Carbon::now('UTC')->subDays(3)->format('Y-m-d')],
            [$north, 'claims', 'policy', 99, '2020-01-01'], [$north, 'lending', 'loan', 50, $today], [$north, 'claims', 'gone', 60, $today],
            [$south, 'claims', 'zone', 1, $today], [$east, 'unread', 'letter', 2, $today]] as $i => [$app, $api, $table, $reads, $day]) {
            DB::table('agent_activity_day')->insert(['cell' => "rsx$i", 'day' => $day, 'app_id' => $app, 'service_name' => "rsx_$api", 'table_name' => $table, 'reads' => $reads]);
        }
        $plan = $this->plan();
        $read = fn(int $key) => array_values(preg_grep('/^answer/', $this->of("key:$key", $plan)));
        $this->assertSame(['answer claims.claim'], $read($north), 'not one it may not read, nor one that is gone');
        $this->assertSame(['answer claims.zone'], $read($south));
        $this->assertSame(['answer unread.letter'], $read($east), 'also where the list of tables is not known');
    }

    public function testReadingThatStartsAScriptIsLeftOut()
    {
        if (!Schema::hasTable('event_script')) {
            $this->markTestSkipped('df-script is not installed.');
        }
        $key = $this->key('rsx_North', $this->role('branch', [[$this->claims, '_table/claim/*', 1], [$this->claims, '_table/policy/*', 1]]));
        $loans = $this->key('rsx_Loans', $this->role('loans', [[$this->lending, '*', 1]]));
        $script = static fn(string $name, bool $active = true) => DB::table('event_script')->insert(['name' => $name, 'type' => 'php', 'is_active' => $active, 'content' => '',
            'created_date' => now(), 'last_modified_date' => now()]);
        $script('rsx_claims._table.claim.get.post_process');
        $script('rsx_claims._table.salary.get.queued');
        $script('rsx_claims._table.policy.post.pre_process');
        $script('rsx_claims._table.policy.{id}.get.pre_process');
        $script('rsx_claims._schema.get.pre_process');
        $script('rsx_claims._table.zone.get.pre_process', false);
        $script('rsx_lending._table.{table_name}.get.pre_process');
        $plan = $this->plan(1000, $made);
        $this->assertSame(['refusal claims.vault', 'refusal claims.zone', 'answer claims.policy'], $this->of("key:$key", $plan));
        $this->assertSame([], preg_grep('/ lending\./', $plan));
        $this->assertSame([], preg_grep('/answer/', $this->of("key:$loans", $plan)));
        $this->assertSame(['script' => 1], $made->left);
    }

    public function testSmallLimitsAreLeftAlone()
    {
        if (!Schema::hasTable('limits')) {
            $this->markTestSkipped('df-limits is not installed.');
        }
        $lines = [[$this->claims, '_table/claim/*', 1], [$this->lending, '*', 1]];
        [$small, $wide] = [$this->role('small', $lines), $this->role('wide', $lines)];
        [$one, $two] = [$this->key('rsx_One', $small), $this->key('rsx_Two', $wide)];
        $limit = static fn(array $of) => DB::table('limits')->insert($of + ['name' => 'rsx_limit', 'period' => 60, 'is_active' => true, 'key_text' => bin2hex(random_bytes(4))]);
        $limit(['type' => 'instance.role', 'role_id' => $small, 'rate' => 9]);
        $limit(['type' => 'instance.service', 'service_id' => $this->claims, 'rate' => 5]);
        $limit(['type' => 'instance.service', 'service_id' => $this->lending, 'rate' => 5, 'is_active' => false]);
        $plan = $this->plan(1000, $made);
        $this->assertSame(['refusal claims.policy', 'refusal claims.salary'], $this->of("key:$one", $plan), 'a refused call counts against no limit');
        $this->assertSame('answer lending.loan', $this->of("key:$two", $plan)[2]);
        $this->assertSame(['limit' => 1], $made->left);
    }

    public function testWhatARunTakesOfALimit()
    {
        $row = static fn(array $of) => (object)($of + ['type' => 'instance', 'rate' => 100, 'role_id' => null, 'service_id' => null, 'endpoint' => null, 'verb' => null]);
        $takes = static function (array $limits, int $role = 1, int $api = 1, string $table = 'claim') use ($row) {
            $limits = new TryLimits(array_map($row, $limits));
            for ($n = 0; $n < 200 && $limits->take($role, $api, $table); $n++);

            return $n;
        };
        $this->assertSame(200, $takes([]));
        $this->assertSame(25, $takes([[]]));
        $this->assertSame([3, 0], [$takes([['rate' => 10]]), $takes([['rate' => 9]])]);
        $this->assertSame([25, 200], [$takes([['type' => 'instance.role', 'role_id' => 1]]), $takes([['type' => 'instance.role', 'role_id' => 2]])]);
        $this->assertSame([25, 200], [$takes([['type' => 'instance.service', 'service_id' => 1]]), $takes([['type' => 'instance.service', 'service_id' => 2]])]);
        $endpoint = static fn(string $of) => [['type' => 'instance.service.endpoint', 'service_id' => 1, 'endpoint' => $of]];
        $this->assertSame([25, 25, 200], [$takes($endpoint('_table/claim')), $takes($endpoint('_table/*')), $takes($endpoint('_table/loan'))]);
        $this->assertSame([200, 25], [$takes([['verb' => 'POST']]), $takes([['verb' => 'GET']])]);
        $this->assertSame(200, $takes([['type' => 'instance.each_user', 'rate' => 1]]));
    }

    public function testDatabasesThatChargeForARead()
    {
        $id = $this->api('warehouse', 'snowflake');
        $cost = new class extends TryPlan {
            protected static function places(array $rights): array
            {
                $places = parent::places($rights);
                foreach ($places as $place) {
                    $place->charged = $place->name === 'rsx_lending';
                }

                return $places;
            }
        };
        $key = $this->key('rsx_Loans', $this->role('loans', [[$this->lending, '_table/loan/*', 1]]));
        $plan = $cost::make(1000);
        $this->assertSame(['refusal', 'refusal'], array_column(array_filter($plan->calls, static fn(array $call) => $call['caller'] === "key:$key"), 'want'));
        $this->assertSame(['charged' => 1], $plan->left);
        $this->assertTrue(ChargedApis::among([(object)['id' => $id, 'type' => 'snowflake']])[$id]);
        DB::table('service')->where('id', $id)->delete();
    }

    public function testMoreThanOneRunTakes()
    {
        $role = $this->role('branch', [[$this->claims, '_table/claim/*', 1]]);
        foreach (range(1, 5) as $n) {
            $this->key("rsx_Key$n", $role);
        }
        $this->assertCount(17, $this->plan());
        $this->assertCount(10, $this->plan(10, $plan));
        $this->assertSame(['too_many' => 7], $plan->left);
    }

    /** 5,000 tables, 200 roles with 5 lines each and 300 keys. */
    public function testALargeServer()
    {
        $apis = [];
        foreach (range(1, 40) as $n) {
            $apis[] = $this->api("big$n", 'sqlite', array_map(static fn(int $t) => "table_$t", range(1, 125)));
        }
        foreach (range(1, 200) as $n) {
            $lines = array_map(static fn(int $i) => [$apis[($n * 7 + $i) % 40], $i % 2 ? '_table/table_' . ($n % 100 + 1) . '/*' : '_table/*', 1], range(0, 4));
            $roles[] = $this->role("big$n", $lines);
        }
        foreach (range(1, 300) as $n) {
            $this->key("rsx_Big$n", $roles[$n % 200]);
        }
        $queries = 0;
        DB::listen(static function () use (&$queries) {
            $queries++;
        });
        $began = microtime(true);
        $plan = TryPlan::make(1000);
        $took = microtime(true) - $began;
        $this->assertSame([942, 300], [count($plan->calls), count(array_filter($plan->calls, static fn(array $call) => $call['want'] === 'answer'))]);
        $this->assertLessThan(10, $took);
        $this->assertLessThan(120, $queries);
    }

    public function testWhatAStatusSays()
    {
        $says = static fn(string $want, bool $withoutKey = false) => static fn(int $status) => TryCaller::judge($want, $status, $withoutKey);
        $this->assertSame(['as_it_should', 'as_it_should', 'refused', 'refused', 'limited', 'broken', 'broken', 'broken', 'broken'],
            array_map($says('answer'), [200, 204, 401, 403, 429, 400, 404, 500, 0]));
        $this->assertSame(['not_refused', 'as_it_should', 'as_it_should', 'limited', 'not_refused', 'not_refused', 'broken', 'broken'],
            array_map($says('refusal'), [200, 401, 403, 429, 400, 404, 500, 0]));
        $this->assertSame('not_refused', $says('refusal', true)(400));
        config(['df.access_status_codes' => 'classic']);
        $this->assertSame(['as_it_should', 'not_refused'], [$says('refusal', true)(400), $says('refusal')(400)]);
    }
}
