<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Models\App as AppModel;
use DreamFactory\Core\Models\Role as RoleModel;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** A role, another one and a key, and calls of system/change_log about them. */
abstract class ChangeLogRecords extends \DreamFactory\Core\Testing\TestCase
{
    const PREFIX = 'changelogundo';

    protected $serviceId = 'system';

    protected int $roleId;

    protected int $otherRoleId;

    protected int $appId;

    protected int $status = 0;

    public function setUp(): void
    {
        parent::setUp();
        $this->signIn();
        Schema::enableForeignKeyConstraints();
        $this->clean();
        $this->roleId = RoleModel::create(['name' => static::PREFIX . '_role', 'description' => 'First', 'is_active' => true])->id;
        $this->otherRoleId = RoleModel::create(['name' => static::PREFIX . '_other', 'is_active' => true])->id;
        $this->appId = AppModel::create(['name' => static::PREFIX . '_key', 'type' => 0, 'is_active' => true, 'role_id' => $this->roleId, 'api_key' => str_repeat('a', 64)])->id;
        $this->forget();
    }

    public function tearDown(): void
    {
        Session::flush();
        $this->clean();
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function signIn(): void
    {
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'email' => 'admin@test.com', 'is_sys_admin' => true]);
    }

    protected function clean(): void
    {
        foreach (['app', 'role'] as $table) {
            DB::table($table)->where('name', 'like', static::PREFIX . '%')->delete();
        }
        DB::table('user')->where('email', 'like', static::PREFIX . '%')->delete();
        $this->forget();
    }

    protected function forget(): void
    {
        ChangeLog::flush();
        DB::table(ChangeLog::TABLE)->delete();
        ChangeLog::reset();
    }

    protected function send(string $verb, string $path, $payload = null, array $query = []): array
    {
        $query += $payload === null ? [] : ['fields' => '*'];
        $response = $this->makeRequest($verb, $path, $query, $payload);
        ChangeLog::flush();
        ChangeLog::reset(); // the next one is a request of its own
        $this->status = $response->getStatusCode();

        return (array)$response->getContent();
    }

    /** @return array the newest entry */
    protected function entry(): array
    {
        return $this->send(Verbs::GET, 'change_log', null, ['undo' => 'true'])['resource'][0];
    }

    protected function undo(int $id): array
    {
        return $this->send(Verbs::POST, "change_log/$id/undo");
    }

    protected function refused(int $id): string
    {
        $answer = $this->undo($id);
        $this->assertSame(409, $this->status, json_encode($answer));

        return $answer['error']['context']['reason'];
    }

    protected function role(): array
    {
        return $this->send(Verbs::GET, "role/$this->roleId", null, ['related' => 'role_service_access_by_role_id']);
    }

    protected function access(): array
    {
        return array_map(
            fn($row) => array_intersect_key($row, ['component' => 1, 'verb_mask' => 1, 'service_id' => 1, 'requestor_mask' => 1, 'filters' => 1, 'filter_op' => 1]),
            $this->role()['role_service_access_by_role_id']
        );
    }
}
