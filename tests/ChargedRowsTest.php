<?php

use DreamFactory\Core\Database\Schema\ColumnSchema;
use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\ChargedApis;
use DreamFactory\Core\System\Components\ChargedRows;
use DreamFactory\Core\System\Components\RuleSheet;
use DreamFactory\Core\System\Components\SheetScope;
use DreamFactory\Core\System\Components\TryPlan;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/KeyPageRecords.php';

/** Rows of APIs whose database charges for being read: not on the page of a key link until somebody switches it on. */
class ChargedRowsTest extends KeyPageRecords
{
    const PREFIX = 'chargedrows';

    const MIGRATION = __DIR__ . '/../database/migrations/2026_12_29_000004_create_service_charged_rows_table.php';

    const ON = ['show_rows' => true, 'acknowledged_cost' => true];

    private int $warehouse;

    public function setUp(): void
    {
        parent::setUp();
        $this->warehouse = $this->api('warehouse', 'snowflake');
        $this->line($this->warehouse, '_table/ORDERS/*', 1);
        $this->reach(static fn() => ['body' => '{"resource":[{"ID":1}]}']);
    }

    protected function clean(): void
    {
        parent::clean();
        Schema::hasTable(ChargedRows::TABLE) && DB::table(ChargedRows::TABLE)->delete();
    }

    private function api(string $name, string $type, ?string $host = null): int
    {
        $id = (int)DB::table('service')->insertGetId([
            'name' => static::PREFIX . "_$name", 'label' => ucfirst($name), 'type' => $type, 'is_active' => true, 'mutable' => true, 'deletable' => true,
            'created_date' => now()->subDay(), 'last_modified_date' => now()->subDay(),
        ]);
        if ($host !== null) {
            DB::table('sql_db_config')->insert(['service_id' => $id, 'connection' => json_encode(['host' => $host])]);
        }

        return $id;
    }

    private function switch(array $body, ?int $id = null): array
    {
        return $this->send(Verbs::PATCH, 'charged_rows/' . ($id ?? $this->warehouse), $body);
    }

    /** @return array the tables of the page of a new link, by API */
    private function page(): array
    {
        $link = $this->send(Verbs::POST, 'key_link', ['app_id' => $this->appId, 'show' => ['rows']]);
        $this->assertSame(201, $this->status, json_encode($link));
        $this->calls = [];
        $answer = $this->open($link['token']);
        $this->assertSame($this->key, $answer['api_key']);

        return array_column($answer['tables'], null, 'service');
    }

    private function entries(): array
    {
        return DB::table(ChangeLog::TABLE)->where('record_type', 'charged_rows')->orderBy('id')->get()->all();
    }

    public function testOffUntilSwitchedOnAndOffAgain()
    {
        $name = static::PREFIX . '_warehouse';
        $page = $this->page();
        $this->assertSame([null, 'charged', null], [$page[$name]['rows'], $page[$name]['rows_why'], $page[$name]['columns']]);
        $this->assertSame([[['ID' => 1]], null], [$page['db']['rows'], $page['db']['rows_why']]);
        $this->assertArrayNotHasKey('columns', $page['db']);
        $this->assertSame(['db/_table/claim?limit=3'], array_column($this->calls, 0));

        $answer = $this->switch(self::ON);
        $this->assertSame([200, true, true, 'Snowflake' => 'snowflake'], [$this->status, $answer['charged'], $answer['show_rows'], 'Snowflake' => $answer['type']]);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $answer['at']);
        $this->assertNotNull($answer['by']);
        $page = $this->page();
        $this->assertSame([[['ID' => 1]], null], [$page[$name]['rows'], $page[$name]['rows_why']]);
        $this->assertCount(2, $this->calls);

        $this->assertFalse($this->switch(['show_rows' => false])['show_rows']);
        $this->assertSame([200, 'charged'], [$this->status, $this->page()[$name]['rows_why']]);
    }

    /** A link is not tied to what was switched when it was made. */
    public function testALinkMadeBefore()
    {
        $this->switch(self::ON);
        $token = $this->send(Verbs::POST, 'key_link', ['app_id' => $this->appId, 'show' => ['rows']])['token'];
        $this->switch(['show_rows' => false]);
        $tables = array_column($this->open($token)['tables'], 'rows_why', 'service');
        $this->assertSame('charged', $tables[static::PREFIX . '_warehouse']);
    }

    public function testTheColumnsTheServerRemembers()
    {
        $name = static::PREFIX . '_warehouse';
        $table = new TableSchema(['name' => 'ORDERS', 'resourceName' => 'ORDERS']);
        foreach (['ID', 'AMOUNT'] as $column) {
            $table->addColumn(new ColumnSchema(['name' => $column]));
        }
        \ServiceManager::getService($name)->addToCache('table:orders', $table, true);
        $this->assertSame(['ID', 'AMOUNT'], $this->page()[$name]['columns']);
    }

    public function testWithoutTheAcknowledgement()
    {
        foreach ([[], ['acknowledged_cost' => false], ['acknowledged_cost' => 'true'], ['acknowledged_cost' => 1]] as $more) {
            $error = $this->switch(['show_rows' => true] + $more)['error'];
            $this->assertSame([400, 'cost_not_acknowledged'], [$this->status, $error['context']['code']], json_encode($more));
        }
        foreach ([[], ['show_rows' => 'true'], ['show_rows' => null], ['show_rows' => 1]] as $body) {
            $this->assertSame([400, 'show_rows'], [$this->switch($body + ['acknowledged_cost' => true])['error']['code'], $this->switch($body)['error']['context']['code']]);
        }
        $this->assertSame([0, []], [DB::table(ChargedRows::TABLE)->count(), $this->entries()]);
        $this->assertSame('charged', $this->page()[static::PREFIX . '_warehouse']['rows_why']);
    }

    public function testWhichApi()
    {
        $error = $this->switch(self::ON, $this->db)['error'];
        $this->assertSame([409, 'not_charged'], [$this->status, $error['context']['code']]);
        $this->assertSame([false, false, null], array_values(array_intersect_key($this->switch(['show_rows' => false], $this->db), ['charged' => 1, 'show_rows' => 1, 'by' => 1])));
        foreach (['999999', '9999999999', 'warehouse', $this->warehouse . '/x'] as $id) {
            $error = $this->send(Verbs::GET, "charged_rows/$id")['error'];
            $this->assertSame([404, 'service'], [$this->status, $error['context']['code']], $id);
        }
        $this->assertFalse($this->send(Verbs::GET, "charged_rows/$this->db")['charged']);
        $list = $this->send(Verbs::GET, 'charged_rows')['resource'];
        $this->assertSame([[$this->warehouse, 'Warehouse', true, false, null, null]], array_map(
            static fn(array $one) => [$one['service_id'], $one['label'], $one['charged'], $one['show_rows'], $one['by'], $one['at']],
            array_values(array_filter($list, static fn(array $one) => str_starts_with($one['service'], static::PREFIX)))
        ));
        $this->assertNotContains('db', array_column($list, 'service'));
    }

    public function testWhoMay()
    {
        $all = 31;
        $this->signIn(['charged_rows/*' => $all, 'service/*' => $all]);
        $this->switch(self::ON);
        $this->assertSame(200, $this->status);
        $this->signIn(['charged_rows/*' => $all, 'service/*' => 1]);
        $this->assertTrue($this->send(Verbs::GET, "charged_rows/$this->warehouse")['show_rows']);
        $this->switch(['show_rows' => false]);
        $this->assertSame(403, $this->status);
        $this->signIn(['charged_rows/*' => $all]);
        $this->assertSame([], $this->send(Verbs::GET, 'charged_rows')['resource']);
        $this->send(Verbs::GET, "charged_rows/$this->warehouse");
        $this->assertSame(403, $this->status);
        \DreamFactory\Core\Utility\Session::setUserInfo(['id' => 2, 'name' => 'Pat', 'email' => 'pat@test.com', 'is_sys_admin' => false]);
        $this->switch(['show_rows' => false]);
        $this->assertSame(403, $this->status);
        $this->signIn();
        $this->assertTrue($this->send(Verbs::GET, "charged_rows/$this->warehouse")['show_rows']);
    }

    public function testTheChangeLogAndTakingItBack()
    {
        $this->switch(self::ON);
        $this->switch(self::ON); // it is on: nothing changes
        [$on] = $entries = $this->entries();
        $this->assertCount(1, $entries);
        $this->assertSame([(string)$this->warehouse, static::PREFIX . '_warehouse', 'changed'], [(string)$on->record_id, $on->record_name, $on->action]);
        $this->assertSame([['field' => 'show_rows', 'old' => false, 'new' => true]], json_decode($on->changes, true));

        $answer = $this->send(Verbs::POST, "change_log/$on->id/undo");
        $this->assertSame([200, true], [$this->status, $answer['undone'] ?? null], json_encode($answer));
        $this->assertFalse($this->send(Verbs::GET, "charged_rows/$this->warehouse")['show_rows']);

        // switched off: only the tick switches it on again
        $off = $this->entries()[1];
        foreach (["change_log/$off->id/undo" => [], "change_log/{$off->id}/undo " => ['whole' => 'true']] as $path => $query) {
            $error = $this->send(Verbs::POST, trim($path), [], $query)['error'];
            $this->assertSame([409, 'cost_not_acknowledged'], [$this->status, $error['context']['reason']]);
        }
        $listed = array_column($this->send(Verbs::GET, 'change_log', null, ['undo' => 'true', 'type' => 'charged_rows'])['resource'], 'undo', 'id');
        $this->assertSame(['possible' => false, 'reason' => 'cost_not_acknowledged'], $listed[$off->id]);
        $this->assertFalse($this->send(Verbs::GET, "charged_rows/$this->warehouse")['show_rows']);
    }

    /** Some databases give the number of a deleted record again. */
    public function testAnotherApiWithTheSameNumber()
    {
        $this->switch(self::ON);
        DB::table('service')->where('id', $this->warehouse)->update(['created_date' => now()->addMinute()]);
        $answer = $this->send(Verbs::GET, "charged_rows/$this->warehouse");
        $this->assertSame([false, null, null], [$answer['show_rows'], $answer['by'], $answer['at']]);
        Carbon::setTestNow(now()->addMinutes(2));
        try {
            $this->assertTrue($this->switch(self::ON)['show_rows']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function testTheRuleSheetTells()
    {
        $flags = function () {
            $apis = array_column(RuleSheet::of(SheetScope::ofSession(static fn() => true))['apis'], null, 'service');

            return array_map(static fn(array $api) => [$api['charged'], $api['show_rows']], $apis);
        };
        $mine = static::PREFIX . '_warehouse';
        $this->assertSame([[true, false], [false, false]], [$flags()[$mine], $flags()['db']]);
        $this->switch(self::ON);
        $this->assertSame([true, true], $flags()[$mine]);
    }

    public function testWhichDatabases()
    {
        $hosts = [
            'synapse'    => ['sqlsrv', 'acme-ondemand.sql.azuresynapse.net', true],
            'synapse2'   => ['sqlsrv', 'tcp:Acme.SQL.azuresynapse.net,1433', true],
            'redshift'   => ['pgsql', 'c.x1.eu-west-1.redshift.amazonaws.com', true],
            'azure'      => ['sqlsrv', 'acme.database.windows.net', false],
            'near'       => ['sqlsrv', 'sql.azuresynapse.net.example.org', false],
            'postgres'   => ['pgsql', 'db.example.org', false],
            'mysql'      => ['mysql', null, false],
            'databricks' => ['databricks', null, true],
            'bigquery'   => ['bigquery', null, true],
        ];
        $ids = array_map(fn(array $one, string $name) => $this->api($name, $one[0], $one[1]), $hosts, array_keys($hosts));
        $charged = ChargedApis::among(DB::table('service')->whereIn('id', $ids)->get(['id', 'type']));
        $this->assertSame(array_column($hosts, 2), array_map(static fn(int $id) => isset($charged[$id]), $ids));
    }

    /** The daily tries go by the same list, and do not read such a database even when its rows are shown on the page. */
    public function testTheDailyTries()
    {
        $this->switch(self::ON);
        DB::table('role_service_access')->where('role_id', $this->roleId)->where('service_id', $this->db)->delete();
        \ServiceManager::getService(static::PREFIX . '_warehouse')->addToCache('tables', ['orders' => new TableSchema(['name' => 'ORDERS', 'resourceName' => 'ORDERS'])], true);
        $plan = TryPlan::make(1000);
        $this->assertSame([], array_filter($plan->calls, fn(array $call) => $call['app_id'] === $this->appId && $call['want'] === TryPlan::ANSWER));
        $this->assertSame(1, $plan->left['charged']);
    }

    public function testTheMigrationBothWays()
    {
        $migration = include self::MIGRATION;
        $this->switch(self::ON);
        $migration->up();
        $this->assertTrue($this->send(Verbs::GET, "charged_rows/$this->warehouse")['show_rows']);
        $this->assertTrue($this->send(Verbs::GET, 'environment')['platform']['rules']['charged_rows']);
        $migration->down();
        $migration->down();
        try {
            $this->assertFalse($this->send(Verbs::GET, 'environment')['platform']['rules']['charged_rows']);
            $this->assertSame([404, 'not_set_up'], [$this->switch(self::ON)['error']['code'], $this->switch(self::ON)['error']['context']['code']]);
            $this->assertSame('charged', $this->page()[static::PREFIX . '_warehouse']['rows_why']);
        } finally {
            $migration->up();
        }
        $this->assertFalse($this->send(Verbs::GET, "charged_rows/$this->warehouse")['show_rows']);
    }
}
