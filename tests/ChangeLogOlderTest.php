<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\Utility\Session;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** What other records know of the time before the change log begins. */
class ChangeLogOlderTest extends \DreamFactory\Core\Testing\TestCase
{
    const PREFIX = 'df_test_older';

    protected $serviceId = 'system';

    private bool $madeTable = false;

    public function setUp(): void
    {
        parent::setUp();
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'email' => 'admin@test.com', 'is_sys_admin' => true]);
        $this->clean();
        if (!Schema::hasTable('alert_log')) {
            $this->madeTable = true;
            Schema::create('alert_log', function (Blueprint $t) {
                $t->increments('id');
                $t->string('event_name');
                $t->text('payload_sent')->nullable();
                $t->string('status')->default('sent');
                $t->timestamp('created_at')->nullable();
            });
        }
    }

    public function tearDown(): void
    {
        $this->clean();
        if ($this->madeTable) {
            Schema::drop('alert_log');
        }
        Session::flush();
        // Services close their connections when they go, and need the application for it.
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    private function clean(): void
    {
        foreach (['app', 'role', 'service'] as $table) {
            DB::table($table)->where('name', 'like', static::PREFIX . '%')->delete();
        }
        if (Schema::hasTable('alert_log')) {
            DB::table('alert_log')->where('payload_sent', 'like', '%' . static::PREFIX . '%')->delete();
        }
        ChangeLog::flush();
        DB::table(ChangeLog::TABLE)->delete();
        ChangeLog::reset();
    }

    private function role(string $name, string $at, ?int $by = null): int
    {
        return DB::table('role')->insertGetId(['name' => static::PREFIX . $name, 'is_active' => true, 'created_date' => $at, 'last_modified_date' => $at, 'created_by_id' => $by]);
    }

    private function alert(string $event, string $at, array $payload): void
    {
        DB::table('alert_log')->insert(['event_name' => $event, 'payload_sent' => json_encode($payload), 'status' => 'sent', 'created_at' => $at]);
    }

    /** The entries of this test, and the answer. */
    private function older(array $query = []): array
    {
        $answer = (array)$this->makeRequest(Verbs::GET, 'change_log', $query + ['older' => 'true'])->getContent();
        $mine = array_values(array_filter($answer['meta']['older'], fn($e) => str_starts_with((string)$e['name'], static::PREFIX)));

        return [$mine, $answer];
    }

    private function begin(string $at): void
    {
        DB::table(ChangeLog::TABLE)->insert(['at' => $at, 'batch' => 'x', 'record_type' => 'role', 'record_id' => '9', 'record_name' => 'x', 'action' => 'created', 'changes' => '[]']);
    }

    public function testCreationsOfRecords()
    {
        $installed = DB::table('user')->where('is_sys_admin', true)->min('created_date');
        $me = DB::table('user')->where('is_sys_admin', true)->orderBy('id')->first(['id', 'name']);
        $this->role('_built_in', $installed);
        $known = $this->role('_known', '2035-01-02 10:00:00', $me->id);
        $this->role('_nobody', '2035-01-01 10:00:00');
        $this->role('_recorded', '2035-01-05 10:00:00', $me->id);
        $this->begin('2035-01-04 00:00:00');

        [$older, $answer] = $this->older();
        $this->assertSame([static::PREFIX . '_known', static::PREFIX . '_nobody'], array_column($older, 'name'));
        $this->assertSame([
            'id' => null, 'at' => '2035-01-02 10:00:00', 'batch' => null, 'actor_id' => (int)$me->id, 'actor' => $me->name, 'via' => null, 'type' => 'role',
            'record_id' => $known, 'name' => static::PREFIX . '_known', 'parent_type' => null, 'parent_id' => null, 'action' => 'created',
            'changes' => [], 'note' => null, 'action_id' => null, 'origin' => null, 'undoes' => null, 'source' => 'record', 'person_recorded' => true,
        ], $older[0]);
        $this->assertSame([null, false], [$older[1]['actor'], $older[1]['person_recorded']]);
        $this->assertFalse($answer['meta']['older_more']);
        $this->assertCount(1, $answer['resource'], 'the pages of the log stay as they are');

        $this->assertCount(1, $this->older(['type' => 'role', 'record_id' => $known])[0]);
        $this->assertCount(0, $this->older(['type' => 'key'])[0]);
        $this->assertCount(0, $this->older(['action' => 'changed'])[0]);
        $this->assertCount(1, $this->older(['since' => '2035-01-02'])[0]);
        $this->assertCount(1, $this->older(['actor_id' => $me->id])[0]);
        $this->assertArrayNotHasKey('older', ((array)$this->makeRequest(Verbs::GET, 'change_log')->getContent())['meta']);
    }

    public function testTheLogOfAlerts()
    {
        $email = DB::table('user')->where('is_sys_admin', true)->orderBy('id')->value('email');
        $name = static::PREFIX . '_role';
        $id = $this->role('_role', '2035-01-01 10:00:00');
        $text = fn(string $word, string $by) => ":rotating_light: *df-alerts* — Role *$word*: `$name` (id $id) · active\n_by $by · 2035-01-01 10:00:01 UTC_";
        $role = ['role_id' => $id, 'role_name' => $name, 'access' => []];
        // Two rules wrote about the same creation, which the role knows without a person.
        $this->alert('system.role.created', '2035-01-01 10:00:01', ['text' => $text('created', $email), 'changes' => []] + $role);
        $this->alert('system.role.created', '2035-01-01 10:00:01', ['text' => 'My own words', 'changes' => []] + $role);
        $this->alert('system.role.modified', '2035-01-02 10:00:00', [
            'text' => $text('modified', 'gone@example.test'), 'changes' => ['• description: `∅` → `Reads loans`', '• api_key: _changed_'],
        ] + $role);
        $this->alert('system.service.deleted', '2035-01-03 10:00:00', ['service' => static::PREFIX . '_db', 'text' => "Service *deleted*\n_by system · 2035_"]);
        $this->alert('system.user.created', '2035-01-01 09:00:00', ['email' => 'p@example.test', 'text' => ':rotating_light: *df-alerts* — User *created*: `' . static::PREFIX . " P` <p@example.test> *(admin)*\n_by $email · x_"]);
        $this->alert('key.refused', '2035-01-03 10:00:00', ['text' => static::PREFIX]);
        $this->alert('system.role.created', '2035-01-09 10:00:00', ['text' => '', 'role_id' => 77, 'role_name' => static::PREFIX . '_late']);
        $this->begin('2035-01-04 00:00:00');

        [$older] = $this->older();
        $this->assertSame([
            ['api', static::PREFIX . '_db', 'deleted', 'alert_log', null, false],
            ['role', $name, 'changed', 'alert_log', 'gone@example.test', true],
            ['role', $name, 'created', 'record', DB::table('user')->where('email', $email)->value('name'), true],
            ['admin', static::PREFIX . ' P', 'created', 'alert_log', DB::table('user')->where('email', $email)->value('name'), true],
        ], array_map(fn($e) => [$e['type'], $e['name'], $e['action'], $e['source'], $e['actor'], $e['person_recorded']], $older));
        $this->assertEquals([['field' => 'description', 'old' => null, 'new' => 'Reads loans'], ['field' => 'api_key', 'secret' => true]], $older[1]['changes']);
        $this->assertSame([$id, null], [$older[1]['record_id'], $older[0]['record_id']]);
    }
}
