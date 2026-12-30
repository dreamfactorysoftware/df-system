<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\System\Components\HealthChecks;
use DreamFactory\Core\System\Models\ServerSetting;
use DreamFactory\Core\Utility\Session;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * system/health: whether the database, the cache, the disk and the scheduler work.
 */
class HealthResourceTest extends \DreamFactory\Core\Testing\TestCase
{
    const RESOURCE = 'health';

    protected $serviceId = 'system';

    protected bool $created = false;

    protected array $state = [];

    public function setUp(): void
    {
        parent::setUp();
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'email' => 'admin@test.com', 'is_sys_admin' => true]);
        if (!Schema::hasTable('stat_state')) {
            Schema::create('stat_state', function (Blueprint $t) {
                $t->string('name', 64)->primary();
                $t->text('value')->nullable();
                $t->bigInteger('updated_at')->default(0);
            });
            $this->created = true;
        }
        $this->state = DB::table('stat_state')->get()->map(fn($row) => (array)$row)->all();
    }

    public function tearDown(): void
    {
        Session::flush();
        DB::table(ServerSetting::TABLE)->whereIn('name', [HealthChecks::SCHEDULER_RAN, HealthChecks::SCHEDULER_GAP])->delete();
        DB::table('stat_state')->delete();
        foreach ($this->state as $row) {
            DB::table('stat_state')->insert($row);
        }
        if ($this->created) {
            Schema::dropIfExists('stat_state');
        }
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function health(): array
    {
        $rs = $this->makeRequest(Verbs::GET, static::RESOURCE);
        $this->assertSame(200, $rs->getStatusCode(), json_encode($rs->getContent()));

        return json_decode(json_encode($rs->getContent()), true);
    }

    protected function check(string $name): array
    {
        return array_column($this->health()['checks'], null, 'name')[$name];
    }

    /** @param int|null $last seconds since the last scheduled run */
    protected function scheduler(?int $last, int $installed = 86400, string $row = 'checkin:scheduled_at'): array
    {
        DB::table('stat_state')->delete();
        DB::table('stat_state')->insert(['name' => 'schema:version', 'value' => '1', 'updated_at' => time() - $installed]);
        if ($last !== null) {
            DB::table('stat_state')->insert(['name' => $row, 'value' => (string)(time() - $last), 'updated_at' => time()]);
        }

        return $this->check('scheduler');
    }

    public function testAnswer()
    {
        $this->scheduler(60);
        $health = $this->health();
        $this->assertSame(['status', 'checked_at', 'checks', 'setup'], array_keys($health));
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $health['checked_at']);
        $this->assertSame(['database', 'cache', 'disk', 'scheduler'], array_column($health['checks'], 'name'));
        foreach ($health['checks'] as $check) {
            $this->assertSame(
                ['name', 'ok', 'code', 'detail', 'params', 'ms', 'consequence', 'affects', 'gone'],
                array_keys($check)
            );
            $this->assertGreaterThanOrEqual(0, $check['ms']);
        }
        $this->assertTrue($health['checks'][0]['ok']);
        $this->assertTrue($health['checks'][1]['ok']);
        // only the commands of the setup checks have a folder
        $this->assertStringNotContainsString(base_path(), json_encode($health['checks'], JSON_UNESCAPED_SLASHES));
    }

    public function testScheduler()
    {
        $this->assertSame([true, 'runs', 'Last run less than a minute ago.'], $this->told($this->scheduler(5)));
        $this->assertSame([true, 'runs', 'Last run 10 minutes ago.'], $this->told($this->scheduler(601, 86400, 'schedule:last_at')));
        $this->assertSame([false, 'late', 'Last run 3 hours ago.'], $this->told($this->scheduler(3 * 3600 + 5)));
        $this->assertSame(HealthChecks::PROBLEM, $this->health()['status']);
        $this->assertSame([false, 'late', 'Last run 5 days ago.'], $this->told($this->scheduler(5 * 86400 + 5)));
        $this->assertSame('never', $this->scheduler(null)['code']);
        $this->assertSame([null, 'waiting'], array_slice($this->told($this->scheduler(null, 60)), 0, 2));
    }

    /** Every scheduled run leaves its time, whatever the request statistics could note. */
    public function testSchedulerWithoutTheStatistics()
    {
        $this->assertSame('never', $this->scheduler(null)['code']);
        $run = fn() => event(new CommandStarting('schedule:run', new ArrayInput([]), new NullOutput()));
        $run();
        $run();
        $this->assertSame([true, 'runs', 'Last run less than a minute ago.'], $this->told($this->scheduler(null)));
        $this->assertSame('runs', $this->scheduler(3 * 3600)['code']);
        $rows = DB::table(ServerSetting::TABLE)->where('name', HealthChecks::SCHEDULER_RAN);
        $this->assertSame(1, $rows->count());
        $this->assertNotContains(HealthChecks::SCHEDULER_RAN, array_column(ServerSetting::rows(), 'name'), 'no setting');

        $rows->update(['value' => (string)(time() - 3 * 3600 - 5)]);
        $this->assertSame([false, 'late', 'Last run 3 hours ago.'], $this->told($this->scheduler(null)));

        // a server without the statistics
        Schema::rename('stat_state', 'stat_state_away');
        try {
            $this->assertSame('late', $this->check('scheduler')['code']);
            $rows->delete();
            $this->assertSame([null, 'unknown'], array_slice($this->told($this->check('scheduler')), 0, 2));
        } finally {
            Schema::rename('stat_state_away', 'stat_state');
        }
    }

    /** What a scheduler that does not run means, and that it runs again. */
    public function testSchedulerConsequences()
    {
        $this->assertNull($this->scheduler(5)['consequence']);
        $late = $this->scheduler(54 * 60 + 5);
        $this->assertSame(54, $late['params']['minutes']);
        $this->assertStringStartsWith('Scheduled jobs have not run for 54 minutes. ', $late['consequence']);
        $this->assertStringStartsWith('Scheduled jobs do not run. ', $this->scheduler(null)['consequence']);

        $texts = new class extends HealthChecks {
            public static function of(array $affects): string
            {
                return static::withoutScheduler('late', ['minutes' => 180], $affects);
            }
        };
        $this->assertSame(
            'Scheduled jobs have not run for 3 hours. 2 alerts come late. 1 scheduled task does not run.',
            $texts::of([['what' => 'alerts', 'count' => 2], ['what' => 'scheduled_tasks', 'count' => 1]])
        );
        $this->assertSame(
            'Scheduled jobs have not run for 3 hours. No alert and no scheduled task needs them at the moment.',
            $texts::of([])
        );
    }

    public function testAProblemThatIsOver()
    {
        HealthChecks::schedulerRuns();
        $this->assertNull($this->check('scheduler')['gone']);
        DB::table(ServerSetting::TABLE)->where('name', HealthChecks::SCHEDULER_RAN)
            ->update(['value' => (string)(time() - 54 * 60 - 5)]);
        HealthChecks::schedulerRuns();
        HealthChecks::schedulerRuns();

        $check = $this->check('scheduler');
        $this->assertTrue($check['ok']);
        $this->assertSame(54, $check['gone']['minutes']);
        $this->assertSame('Scheduled jobs did not run for 54 minutes. They run again.', $check['gone']['detail']);
        $this->assertNotContains(HealthChecks::SCHEDULER_GAP, array_column(ServerSetting::rows(), 'name'), 'no setting');

        DB::table(ServerSetting::TABLE)->where('name', HealthChecks::SCHEDULER_GAP)
            ->update(['value' => (time() - 100000) . '-' . (time() - 90000)]);
        $this->assertNull($this->check('scheduler')['gone']);
    }

    protected function told(array $check): array
    {
        return [$check['ok'], $check['code'], $check['detail']];
    }

    public function testCacheThatDoesNotWork()
    {
        Cache::swap(new class {
            public function put(): void
            {
                throw new \RuntimeException('Mark-reason cache.example.test');
            }
        });
        $result = array_column(json_decode(json_encode(HealthChecks::run()), true)['checks'], null, 'name')['cache'];
        $this->assertSame([false, 'no_answer', 'No answer. The reason is in the application log.'], $this->told($result));
    }

    public function testDiskSpace()
    {
        $disk = fn(float $free, float $total) => (new class extends HealthChecks {
            public static array $space;

            protected static function space(string $path): array
            {
                return static::$space;
            }

            public function of(float $free, float $total): array
            {
                static::$space = [$free, $total];

                return array_slice(static::disk(), 0, 3);
            }
        })->of($free, $total);
        $gb = 1073741824;
        $this->assertSame([true, 'enough', '7.8 GB of 77 GB free.'], $disk(7.8 * $gb, 77 * $gb));
        $this->assertSame([false, 'low', '3 GB of 77 GB free.'], $disk(3 * $gb, 77 * $gb));
        $this->assertSame([true, 'enough', '12 GB of 2 TB free.'], $disk(12 * $gb, 2048 * $gb));
        $this->assertSame([false, 'low', '512 MB of 4 GB free.'], $disk($gb / 2, 4 * $gb));
        $this->assertSame([false, 'low', '0 B of 4 GB free.'], $disk(0, 4 * $gb));
        $this->assertNull($disk(0, 0)[0]);
    }

    public function testReadOnly()
    {
        $type = app('df.system.resource')->getResourceType(static::RESOURCE);
        $this->assertTrue($type->isReadOnly() && $type->isSingleton());
        $this->assertSame(404, $this->makeRequest(Verbs::GET, static::RESOURCE . '/cache')->getStatusCode());
        $this->assertGreaterThanOrEqual(400, $this->makeRequest(Verbs::POST, static::RESOURCE, [], ['x' => 1])->getStatusCode());
    }

    /** Admin accounts only: a role that grants the system service is not enough. */
    public function testAdministratorsOnly()
    {
        Session::setUserInfo(['id' => 2, 'email' => 'user@test.com', 'is_sys_admin' => false]);
        Session::put('has_role', true);
        Session::put('role.services', [['service' => 'system', 'component' => '*', 'verb_mask' => VerbsMask::GET_MASK]]);
        $rs = $this->makeRequest(Verbs::GET, static::RESOURCE);
        $this->assertSame(403, $rs->getStatusCode());
        $this->assertArrayNotHasKey('checks', (array)$rs->getContent());
    }
}
