<?php

use DreamFactory\Core\System\Components\AccessUsageRecorder;
use DreamFactory\Core\System\Components\AccessUsageReport;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The figures of system/access_usage that come from the request history of df-agents.
 */
class AccessUsageReportTest extends \DreamFactory\Core\Testing\TestCase
{
    const LEDGER = AccessUsageRecorder::LEDGER_TABLE;

    protected int $keyId;

    protected bool $hadLedger;

    public function setUp(): void
    {
        parent::setUp();
        if ($this->hadLedger = Schema::hasTable(static::LEDGER)) {
            Schema::rename(static::LEDGER, 'ledger_away');
        }
        $this->makeKey();
    }

    public function tearDown(): void
    {
        Schema::dropIfExists(static::LEDGER);
        if ($this->hadLedger) {
            Schema::rename('ledger_away', static::LEDGER);
        }
        DB::table('app')->where('name', 'accessusagetest')->delete();
        DB::table(AccessUsageRecorder::TABLE)->where('subject_type', 'app')->where('subject_id', $this->keyId)->delete();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function makeKey(): void
    {
        DB::table('app')->where('name', 'accessusagetest')->delete();
        $this->keyId = (int)DB::table('app')->insertGetId([
            'name' => 'accessusagetest', 'type' => 0, 'is_active' => true, 'created_date' => now()->subYear(), 'last_modified_date' => now(),
        ]);
    }

    protected function ledger(bool $withOutcome): void
    {
        Schema::create(static::LEDGER, function (Blueprint $t) use ($withOutcome) {
            $t->bigIncrements('id');
            foreach (['app_id', 'role_id', 'user_id'] as $column) {
                $t->unsignedInteger($column)->nullable();
            }
            $t->string('service_name');
            $t->unsignedSmallInteger('status_code');
            $t->dateTime('occurred_at');
            if ($withOutcome) {
                $t->string('outcome', 16)->nullable();
            }
        });
    }

    protected function addCall(string $service, int $status, int $daysAgo, array $more = []): void
    {
        DB::table(static::LEDGER)->insert($more + [
                'app_id' => $this->keyId, 'service_name' => $service, 'status_code' => $status,
                'occurred_at' => now()->subDays($daysAgo)->format('Y-m-d H:i:s'),
            ]);
    }

    protected function row(): array
    {
        $rows = array_column(AccessUsageReport::build('app')['resource'], null, 'subject_id');

        return $rows[$this->keyId];
    }

    public function testCountsCallsThatWereLetIn()
    {
        $this->ledger(false);
        $this->addCall('claims', 200, 1);
        $this->addCall('claims', 404, 1);
        $this->addCall('files', 500, 2);
        $this->addCall('files', 401, 1);
        $this->addCall('hr', 403, 1);
        $this->addCall('claims', 200, 40);

        $row = $this->row();
        $this->assertSame(3, $row['requests_30d']);
        $this->assertSame(
            [['service' => 'claims', 'requests' => 2], ['service' => 'files', 'requests' => 1]],
            $row['top_services']
        );
    }

    /** A newer request history says itself which calls were turned down; older rows in it do not. */
    public function testUsesTheOutcomeWhenThereIsOne()
    {
        $this->ledger(true);
        $this->addCall('claims', 200, 1, ['outcome' => null]);
        $this->addCall('claims', 200, 1, ['outcome' => 'ok']);
        $this->addCall('claims', 500, 1, ['outcome' => 'failed']);
        $this->addCall('claims', 400, 1, ['outcome' => 'refused']);
        $this->addCall('hr', 403, 1, ['outcome' => 'refused']);
        $this->addCall('hr', 401, 1, ['outcome' => null]);

        $row = $this->row();
        $this->assertSame(3, $row['requests_30d']);
        $this->assertSame([['service' => 'claims', 'requests' => 3]], $row['top_services']);
    }

    public function testLastUseIsTakenFromCallsThatWereLetIn()
    {
        $this->ledger(true);
        $this->addCall('claims', 200, 10);
        $this->addCall('claims', 400, 1, ['outcome' => 'refused']);
        $this->addCall('claims', 403, 1);
        AccessUsageRecorder::backfillFromLedger();
        $this->assertSame(now()->subDays(10)->format('Y-m-d'), substr($this->row()['last_used_at'], 0, 10));
    }

    /** Some databases give the id of a deleted key to the next new one. */
    public function testUseFromBeforeAKeyWasMadeIsNotItsOwn()
    {
        $this->ledger(true);
        $this->addCall('claims', 200, 10);
        $this->addCall('files', 200, 9);
        AccessUsageRecorder::backfillFromLedger();
        DB::table(AccessUsageRecorder::TABLE)->where('subject_type', 'app')->where('subject_id', $this->keyId)
            ->update(['last_service' => 'files', 'last_status' => 200, 'last_denied_at' => now()->subDays(8)]);
        $this->assertSame([2, 'files', false], [$this->row()['requests_30d'], $this->row()['last_service'], $this->row()['never_used']]);

        DB::table('app')->where('id', $this->keyId)->update(['created_date' => now()->subDays(5)]);
        $row = $this->row();
        $this->assertSame([null, null, null, null, true], [$row['last_used_at'], $row['last_denied_at'], $row['last_service'], $row['last_status'], $row['never_used']]);
        $this->assertSame([0, []], [$row['requests_30d'], $row['top_services']]);

        $this->addCall('claims', 200, 1);
        AccessUsageRecorder::backfillFromLedger();
        $row = $this->row();
        $this->assertSame([1, [['service' => 'claims', 'requests' => 1]]], [$row['requests_30d'], $row['top_services']]);
        $this->assertSame([now()->subDay()->format('Y-m-d'), false], [substr($row['last_used_at'], 0, 10), $row['never_used']]);
    }

    public function testWithoutARequestHistory()
    {
        $row = $this->row();
        $this->assertNull($row['requests_30d']);
        $this->assertNull($row['top_services']);
    }
}
