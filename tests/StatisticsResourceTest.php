<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Models\Service as ServiceModel;
use DreamFactory\Core\Statistics\LineFormat;
use DreamFactory\Core\Statistics\SegmentWriter;
use DreamFactory\Core\Statistics\Sql;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\Artisan;

/**
 * system/statistics: request statistics for administrators and licence reports.
 */
class StatisticsResourceTest extends \DreamFactory\Core\Testing\TestCase
{
    const RESOURCE = 'statistics';

    const PATHS = ['', '/daily', '/hourly', '/snapshot', '/report', '/integrity', '/nodes'];

    protected $serviceId = 'system';

    protected string $dir = '';

    public function setUp(): void
    {
        if (!class_exists(\DreamFactory\Core\Statistics\Statistics::class)) {
            $this->markTestSkipped('This df-core has no request statistics.');
        }
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/df-system-stats-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/journal', 0775, true);
        config(['df.stats.path' => $this->dir, 'df.stats.journal_path' => $this->dir . '/journal']);
        $this->resetStatistics();
        // no JWT signing key in the stock test container, so seed the admin session directly
        Session::setUserInfo(['id' => 1, 'email' => 'admin@test.com', 'is_sys_admin' => true]);
    }

    public function tearDown(): void
    {
        if ($this->dir !== '') {
            set_time_limit(0);
            $this->resetStatistics();
            $this->removeDir($this->dir);
        }
        parent::tearDown();
    }

    protected function resetStatistics(): void
    {
        foreach (['Config', 'Sql', 'Flusher', 'NodeIdentity', 'Names', 'Keys', 'Journal', 'Snapshot', 'Checkin',
                     'ConsoleSink', 'StatContext', 'Recorder'] as $class) {
            $class = '\\DreamFactory\\Core\\Statistics\\' . $class;
            if (method_exists($class, 'reset')) {
                $class::reset();
            }
        }
    }

    protected function removeDir(string $path): void
    {
        if (is_dir($path) && !is_link($path)) {
            foreach (scandir($path) as $f) {
                if ($f !== '.' && $f !== '..') {
                    $this->removeDir($path . '/' . $f);
                }
            }
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }

    /** A data service of the test install (requests to system services are not part of the request views). */
    protected function dataService(): ServiceModel
    {
        $svc = ServiceModel::whereIn('type', ['local_file', 'sqlite', 'mysql', 'pgsql'])->orderBy('id')->first();
        $this->assertNotNull($svc, 'the test install has a data service');

        return $svc;
    }

    /** Writes $n buffered request lines at time $t, as the recorder does after a response. */
    protected function record(int $t, int $n, array $fields = []): void
    {
        $svc = $this->dataService();
        $lines = '';
        for ($i = 0; $i < $n; $i++) {
            $lines .= LineFormat::encode($fields + [
                    'ts'        => $t,
                    'kind'      => 'e',
                    'channel'   => 'api',
                    'origin'    => 'ext',
                    'svc_id'    => $svc->id,
                    'svc_name'  => $svc->name,
                    'svc_type'  => $svc->type,
                    'verb'      => 'GET',
                    'status'    => 200,
                    'stop'      => 'service',
                    'requestor' => 1,
                    'app_id'    => 0,
                    'role_id'   => 0,
                    'user_id'   => 0,
                    'n'         => 1,
                    'units'     => 1,
                    'bytes'     => 10,
                    'dur_ms'    => 5,
                ]) . "\n";
        }
        SegmentWriter::append($lines, $t);
    }

    protected function stats(string $path = '', array $query = [])
    {
        return $this->makeRequest(Verbs::GET, static::RESOURCE . $path, $query);
    }

    protected function content($rs): array
    {
        return (array)$rs->getContent();
    }

    public function testRegisteredAsReadOnlySingleton()
    {
        $type = app('df.system.resource')->getResourceType(static::RESOURCE);
        $this->assertNotNull($type);
        $this->assertTrue($type->isSingleton());
        $this->assertTrue($type->isReadOnly());
        $this->assertSame(\DreamFactory\Core\System\Resources\Statistics::class, $type->getClassName());
    }

    public function testAdminGetsEveryPath()
    {
        foreach (static::PATHS as $path) {
            $query = $path === '/snapshot' ? ['day' => gmdate('Y-m-d')] : [];
            $rs = $this->stats($path, $query);
            $this->assertSame(200, $rs->getStatusCode(), "GET statistics$path: " . json_encode($rs->getContent()));
        }
    }

    public function testSummaryIncludesRequestsBufferedJustBefore()
    {
        $now = time();
        $this->record($now, 3);
        $this->record($now, 1, ['status' => 404]);

        $s = $this->content($this->stats());
        $this->assertTrue($s['enabled']);
        $this->assertSame((int)gmdate('Ymd', $now), $s['today']['day']);
        $this->assertSame(4, $s['today']['requests']);
        $this->assertSame(4, $s['today']['calls']);
        $this->assertSame(1, $s['today']['failed']);
        $this->assertArrayHasKey('integrity', $s);
        $this->assertArrayHasKey('month_to_date', $s);

        $day = gmdate('Y-m-d', $now);
        $daily = $this->content($this->stats('/daily', ['from' => $day, 'to' => $day, 'group_by' => 'service,status']));
        $rows = $daily[static::$wrapper];
        $this->assertSame(4, array_sum(array_column($rows, 'value')));
        $this->assertSame([200, 404], array_values(array_unique(array_column($rows, 'status'))));
        $this->assertSame($this->dataService()->name, $rows[0]['service_name']);
        $this->assertSame(['from' => $day, 'to' => $day, 'view' => 'requests', 'group_by' => ['service', 'status']],
            $daily['meta']);

        $hourly = $this->content($this->stats('/hourly', ['day' => $day]));
        $this->assertSame(4, array_sum(array_column($hourly[static::$wrapper], 'requests')));

        $nodes = $this->content($this->stats('/nodes'))[static::$wrapper];
        $this->assertCount(1, $nodes);
        // the flush filled the node's environment facts (classes only)
        $this->assertIsArray($nodes[0]['env']);
        $this->assertSame('unspecified', $nodes[0]['env']['declared']);
        $this->assertSame(['declared' => 'unspecified', 'alias' => ''], $s['environments']['this_node']);
        $this->assertSame([], $s['environments']['warnings']);
    }

    /**
     * Admin accounts only. A role that grants the system service (or statistics itself) to a non-admin user or to an
     * API key must not be enough, even though the role check lets the request through.
     */
    public function testNonAdminUserWithRoleGrantForbidden()
    {
        Session::setUserInfo(['id' => 2, 'email' => 'user@test.com', 'is_sys_admin' => false]);
        $this->grantRole();
        $this->assertAllForbidden();
    }

    public function testApiKeyWithRoleGrantAndNoSessionForbidden()
    {
        // an API key whose app has a role: role data in the session, no user
        Session::flush();
        $this->grantRole();
        $this->assertFalse(Session::isAuthenticated());
        $this->assertAllForbidden();
    }

    protected function grantRole(): void
    {
        $mask = VerbsMask::GET_MASK | VerbsMask::POST_MASK | VerbsMask::PUT_MASK | VerbsMask::PATCH_MASK |
            VerbsMask::DELETE_MASK;
        Session::put('has_role', true);
        Session::put('role.services', [
            ['service' => 'system', 'component' => '*', 'verb_mask' => $mask],
            ['service' => 'system', 'component' => static::RESOURCE . '/*', 'verb_mask' => $mask],
        ]);
        // the role allows it, so AccessCheck would pass these requests on to the resource
        $this->assertTrue(Session::checkServicePermission(Verbs::GET, 'system', static::RESOURCE));
        $this->assertTrue(Session::checkServicePermission(Verbs::GET, 'system', static::RESOURCE . '/report'));
    }

    protected function assertAllForbidden(): void
    {
        foreach (static::PATHS as $path) {
            $rs = $this->stats($path);
            $this->assertSame(403, $rs->getStatusCode(), "GET statistics$path should be forbidden");
            $body = json_encode($rs->getContent());
            foreach (['today', 'days', 'verify', 'env_id', static::$wrapper . '"'] as $key) {
                $this->assertStringNotContainsString('"' . $key, $body, "GET statistics$path returned data");
            }
        }
    }

    public function testInvalidParametersAreBadRequests()
    {
        $cases = [
            ['/daily', ['from' => '2026-13-01']],
            ['/daily', ['from' => '20260101']],
            ['/daily', ['to' => 'yesterday']],
            ['/daily', ['from' => '2026-02-02', 'to' => '2026-02-01']],
            ['/daily', ['from' => '2024-01-01', 'to' => '2026-01-01']],
            ['/daily', ['view' => 'everything']],
            ['/daily', ['group_by' => 'service,password']],
            ['/hourly', ['day' => '2026-02-30']],
            ['/snapshot', ['day' => 'today']],
            ['/report', ['month' => '2026-13']],
            ['/report', ['month' => '2026-1']],
            ['/report', ['month' => '2026-01', 'from' => '2026-01-01']],
        ];
        foreach ($cases as [$path, $query]) {
            $rs = $this->stats($path, $query);
            $this->assertSame(400, $rs->getStatusCode(), "GET statistics$path " . json_encode($query));
        }
        // the longest allowed period
        $rs = $this->stats('/daily', ['from' => '2025-01-01', 'to' => '2026-02-04']);
        $this->assertSame(200, $rs->getStatusCode());
    }

    public function testUnknownPathNotFound()
    {
        $this->assertSame(404, $this->stats('/weekly')->getStatusCode());
        $this->assertSame(404, $this->stats('/daily/extra')->getStatusCode());
        $this->assertSame(404, $this->stats('/snapshot', ['day' => '2001-01-01'])->getStatusCode());
    }

    public function testWritesAreNotSupported()
    {
        foreach ([Verbs::POST, Verbs::PUT, Verbs::PATCH, Verbs::DELETE] as $verb) {
            $rs = $this->makeRequest($verb, static::RESOURCE, [], ['x' => 1]);
            $this->assertContains($rs->getStatusCode(), [400, 403, 405], "$verb statistics");
        }
    }

    public function testReportEqualsExportForTheSameMonth()
    {
        // a day that can close (more than 48 hours after its end), in the month of that day
        $t = gmmktime(10, 0, 0, (int)gmdate('n'), (int)gmdate('j'), (int)gmdate('Y')) - 4 * 86400;
        $day = (int)gmdate('Ymd', $t);
        $c = Sql::connection();
        Sql::setState($c, 'first_day', (string)$day);
        Sql::purge();
        $this->record($t, 5);
        $this->record($t, 2, ['status' => 401, 'stop' => 'auth', 'svc_id' => 0, 'svc_name' => '', 'svc_type' => '']);

        $month = gmdate('Y-m', $t);
        $rs = $this->stats('/report', ['month' => $month]);
        $this->assertSame(200, $rs->getStatusCode(), json_encode($rs->getContent()));
        $api = $this->content($rs);
        $this->assertSame('df-stat', $api['payload']);
        $closed = array_column($api['days'], 'day');
        $this->assertContains($day, $closed, 'the day was closed by the read');

        $file = $this->dir . '/export.json';
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'export', '--month' => $month, '--out' => $file]));
        $export = json_decode(file_get_contents($file), true);

        $sort = function (array $a) use (&$sort) {
            ksort($a);

            return array_map(fn($v) => is_array($v) ? $sort($v) : $v, $a);
        };
        $strip = function (array $p) use ($sort) {
            unset($p['generated_at'], $p['signature']);

            return $sort($p);
        };
        $this->assertSame($strip($export), $strip(json_decode(json_encode($api), true)));

        // the same days through from/to
        $range = $this->content($this->stats('/report', ['from' => gmdate('Y-m-01', $t),
            'to' => gmdate('Y-m-t', $t)]));
        $this->assertSame($strip($export), $strip(json_decode(json_encode($range), true)));

        $snap = $this->content($this->stats('/snapshot', ['day' => gmdate('Y-m-d', $t)]));
        $this->assertSame($day, $snap['day']);
        $this->assertNotNull($snap['facts']);
    }

    public function testIntegrity()
    {
        $i = $this->content($this->stats('/integrity'));
        foreach (['env_id', 'verify', 'journal', 'checkin', 'attestation'] as $key) {
            $this->assertArrayHasKey($key, $i);
        }
        // the daily licence report is always sent, to DreamFactory
        $this->assertTrue($i['checkin']['enabled']);
        $this->assertSame(\DreamFactory\Core\Statistics\Checkin::URL, $i['checkin']['url']);
        $this->assertArrayHasKey('next_attempt', $i['checkin']);
    }

    public function testOfferedOnlyWithEverythingItUsesFromDfCore()
    {
        $this->assertTrue(\DreamFactory\Core\System\Resources\Statistics::supported());
    }

    public function testDocsThatCannotBeBuiltLeaveTheOtherSystemDocs()
    {
        $broken = new class extends \DreamFactory\Core\System\Resources\Statistics {
            public function __construct()
            {
            }

            protected function apiDocPaths(): array
            {
                throw new \Error('docs cannot be built');
            }

            public function docs()
            {
                return $this->getApiDocPaths();
            }
        };
        $this->assertSame([], $broken->docs());
    }

    public function testMissingTablesNameTheInstallCommandAndInstallRestoresThem()
    {
        $c = Sql::connection();
        $c->getSchemaBuilder()->drop('stat_state');
        Sql::purge();
        $rs = $this->stats();
        $this->assertSame(503, $rs->getStatusCode());
        $this->assertStringContainsString('php artisan df:stats install', json_encode($rs->getContent()));
        $this->assertSame(0, Artisan::call('df:stats', ['action' => 'install']), Artisan::output());
        $this->resetStatistics();
        $this->assertSame(200, $this->stats()->getStatusCode());
    }

    public function testOpenApiDocumentsEveryPath()
    {
        $doc = $this->service->getApiDoc(true);
        $paths = array_keys($doc['paths'] ?? []);
        foreach (static::PATHS as $path) {
            $this->assertContains('/' . static::RESOURCE . $path, $paths);
            $this->assertArrayHasKey('get', $doc['paths']['/' . static::RESOURCE . $path]);
        }
        $daily = $doc['paths']['/' . static::RESOURCE . '/daily']['get'];
        $this->assertSame(['from', 'to', 'view', 'group_by'], array_column($daily['parameters'], 'name'));
    }
}
