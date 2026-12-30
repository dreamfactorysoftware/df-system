<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Models\App as AppModel;
use DreamFactory\Core\Models\Role as RoleModel;
use DreamFactory\Core\Models\Service as ServiceModel;
use DreamFactory\Core\Models\ServiceDoc;
use DreamFactory\Core\Models\User as UserModel;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\ChangeLogWatches;
use DreamFactory\Core\System\Models\ServerSetting;
use DreamFactory\Core\Utility\Session;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * system/change_log: who changed what.
 */
class ChangeLogTest extends \DreamFactory\Core\Testing\TestCase
{
    const RESOURCE = 'change_log';

    const PREFIX = 'changelogtest';

    const FULL_MASK = VerbsMask::GET_MASK | VerbsMask::POST_MASK | VerbsMask::PUT_MASK | VerbsMask::PATCH_MASK | VerbsMask::DELETE_MASK;

    protected $serviceId = 'system';

    public function setUp(): void
    {
        parent::setUp();
        if (Schema::hasTable('dm_setting')) {
            // Somebody said what new keys get: data masking sets nothing with the first key.
            DB::table('dm_setting')->updateOrInsert(['name' => 'defaults_answered'], ['value' => 'true', 'updated_at' => now()]);
            \Illuminate\Support\Facades\Cache::flush();
        }
        // the stock test container has no app key either
        $this->useAppKey('k');
        // no JWT secret in the stock test container, so seed the admin session directly
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'email' => 'admin@test.com', 'is_sys_admin' => true]);
        // the migrations of the first test leave them off on SQLite
        Schema::enableForeignKeyConstraints();
        $this->clean();
    }

    public function tearDown(): void
    {
        ChangeLogWatches::$maskingEffects = 'DreamFactory\Core\Masking\Callers\Effects';
        Session::flush();
        $this->clean();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function useAppKey(string $letter): void
    {
        config(['app.key' => 'base64:' . base64_encode(str_repeat($letter, 32))]);
        app()->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Crypt::clearResolvedInstance('encrypter');
    }

    protected function clean(): void
    {
        foreach (['service', 'app', 'role', 'limits', 'lookup', 'email_template', 'event_script', 'scheduler_tasks'] as $table) {
            if (Schema::hasTable($table)) {
                DB::table($table)->where('name', 'like', static::PREFIX . '%')->delete();
            }
        }
        DB::table('user')->where('email', 'like', static::PREFIX . '%')->delete();
        DB::table('cors_config')->where('path', 'like', static::PREFIX . '%')->delete();
        ChangeLog::reset();
        DB::table(ChangeLog::TABLE)->delete();
    }

    /** Sends a request that has to work and returns the content. */
    protected function send(string $verb, string $path, $payload = null, array $query = []): array
    {
        $rs = $this->makeRequest($verb, $path, $query, $payload);
        $this->assertLessThan(300, $rs->getStatusCode(), "$verb $path: " . json_encode($rs->getContent()));

        return (array)$rs->getContent();
    }

    protected function create(string $resource, array $record, array $query = []): int
    {
        $content = $this->send(Verbs::POST, $resource, [static::$wrapper => [$record]], $query);

        return (int)$content[static::$wrapper][0]['id'];
    }

    /** @return array the changes, newest first */
    protected function changes(array $query = []): array
    {
        return $this->send(Verbs::GET, static::RESOURCE, null, $query)[static::$wrapper];
    }

    protected function forget(): void
    {
        DB::table(ChangeLog::TABLE)->delete();
    }

    /** @return array the only change since the last forget() */
    protected function change(): array
    {
        $changes = $this->changes();
        $this->assertCount(1, $changes, json_encode($changes));

        return $changes[0];
    }

    protected function line(array $change, string $field): ?array
    {
        foreach ($change['changes'] as $line) {
            if ($line['field'] === $field) {
                return $line;
            }
        }

        return null;
    }

    protected function mysqlService(array $config = [], array $more = []): int
    {
        return $this->create('service', $more + [
                'name'      => static::PREFIX . '_db',
                'label'     => 'Claims',
                'type'      => 'mysql',
                'is_active' => true,
                'config'    => $config + ['host' => 'db.example.test', 'database' => 'claims', 'username' => 'Mark-login', 'password' => 'Mark-pw'],
            ]);
    }

    public function testRegisteredAsReadOnlySingleton()
    {
        $type = app('df.system.resource')->getResourceType(static::RESOURCE);
        $this->assertNotNull($type);
        $this->assertTrue($type->isSingleton());
        $this->assertTrue($type->isReadOnly());
    }

    public function testApiDocsDescribeTheResource()
    {
        $resource = new \DreamFactory\Core\System\Resources\ChangeLog(['name' => static::RESOURCE]);
        $resource->setParent($this->service);
        $paths = $this->invokeMethod($resource, 'getApiDocPaths');
        $this->assertSame(
            ['limit', 'before', 'since', 'until', 'actor_id', 'type', 'record_id', 'action', 'undo', 'grouped', 'older'],
            array_column($paths['/' . static::RESOURCE]['get']['parameters'], 'name')
        );
    }

    /** A role with access rows, a key and a lookup in one request: one entry each, one batch. */
    public function testNestedWriteGivesOneEntryPerRecord()
    {
        $service = $this->mysqlService();
        $this->forget();
        $role = $this->create('role', [
            'name'                          => static::PREFIX . ' Underwriting',
            'is_active'                     => true,
            'role_service_access_by_role_id' => [
                [
                    'service_id' => $service, 'component' => '_table/members/*', 'verb_mask' => 1, 'requestor_mask' => 3,
                    'filters'    => [['name' => 'region', 'operator' => '=', 'value' => 'EU']], 'filter_op' => 'AND',
                ],
                ['service_id' => $service, 'component' => '_schema/*', 'verb_mask' => 1, 'requestor_mask' => 1],
            ],
            'app_by_role_id'                => [['name' => static::PREFIX . ' portal', 'type' => 0, 'is_active' => true]],
            'lookup_by_role_id'             => [['name' => static::PREFIX . 'region', 'value' => 'Mark-lookup', 'private' => true]],
        ]);

        $changes = array_column($this->changes(), null, 'type');
        $this->assertEqualsCanonicalizing(['role', 'key', 'lookup'], array_keys($changes));
        $this->assertCount(1, array_unique(array_column($changes, 'batch')));

        $change = $changes['role'];
        $this->assertSame(['created', $role, static::PREFIX . ' Underwriting'], [$change['action'], $change['record_id'], $change['name']]);
        $this->assertSame([1, 'Alex Admin', 'console'], [$change['actor_id'], $change['actor'], $change['via']]);
        $access = array_values(array_filter($change['changes'], fn($l) => $l['field'] === 'access'));
        $this->assertCount(2, $access);
        $this->assertNull($access[0]['old']);
        $this->assertIsInt($access[0]['id']);
        $this->assertSame([
            'service_id'     => $service,
            'service'        => static::PREFIX . '_db',
            'component'      => '_table/members/*',
            'verb_mask'      => 1,
            'requestor_mask' => 3,
            'filters'        => [['name' => 'region', 'operator' => '=', 'value' => 'EU']],
            'filter_op'      => 'AND',
        ], $access[0]['new']);

        $this->assertSame(static::PREFIX . ' Underwriting', $this->line($changes['key'], 'role_id')['new_name']);
        $this->assertSame(['role', $role], [$changes['lookup']['parent_type'], $changes['lookup']['parent_id']]);
        $this->assertSame(['field' => 'value', 'secret' => true], $this->line($changes['lookup'], 'value'));
    }

    public function testChangedAndRemovedAccessRows()
    {
        $service = $this->mysqlService();
        $role = $this->create('role', [
            'name' => static::PREFIX . ' role', 'is_active' => true, 'role_service_access_by_role_id' => [
                ['service_id' => $service, 'component' => 'a/*', 'verb_mask' => 1, 'requestor_mask' => 3],
                ['service_id' => $service, 'component' => 'b/*', 'verb_mask' => 1, 'requestor_mask' => 3],
                ['service_id' => $service, 'component' => 'c/*', 'verb_mask' => 1, 'requestor_mask' => 3],
            ],
        ]);
        $related = ['related' => 'role_service_access_by_role_id'];
        $rows = $this->send(Verbs::GET, "role/$role", null, $related)['role_service_access_by_role_id'];
        $this->forget();

        $rows[0]['verb_mask'] = 3;
        $rows[1]['role_id'] = null;
        $this->send(Verbs::PATCH, "role/$role", ['role_service_access_by_role_id' => $rows], $related);

        $change = $this->change();
        $this->assertSame(['role', 'changed', static::PREFIX . ' role'], [$change['type'], $change['action'], $change['name']]);
        $lines = array_column($change['changes'], null, 'id');
        $this->assertCount(2, $change['changes'], 'the third row was sent as it was');
        $this->assertSame([1, 3], [$lines[$rows[0]['id']]['old']['verb_mask'], $lines[$rows[0]['id']]['new']['verb_mask']]);
        $this->assertSame('b/*', $lines[$rows[1]['id']]['old']['component']);
        $this->assertNull($lines[$rows[1]['id']]['new']);
    }

    public function testKeyIsNamedButNeverWritten()
    {
        $id = $this->create('app', ['name' => static::PREFIX . ' key', 'type' => 0, 'is_active' => true]);
        $key = DB::table('app')->where('id', $id)->value('api_key');
        $this->assertNotEmpty($key);
        $change = $this->change();
        $this->assertSame(['key', 'created'], [$change['type'], $change['action']]);
        $this->assertSame(['field' => 'api_key', 'secret' => true], $this->line($change, 'api_key'));

        $this->forget();
        $this->send(Verbs::PATCH, "app/$id", ['is_active' => false]);
        $this->assertSame([['field' => 'is_active', 'old' => true, 'new' => false]], $this->change()['changes']);

        $this->forget();
        $this->send(Verbs::DELETE, "app/$id");
        $this->assertSame('deleted', $this->change()['action']);
        $this->assertStringNotContainsString($key, DB::table(ChangeLog::TABLE)->get()->toJson());
    }

    public function testServiceConfiguration()
    {
        $id = $this->mysqlService(['max_records' => 500, 'options' => ['ssl-mode' => 'Mark-option']]);
        $change = $this->change();
        $this->assertSame(['api', 'created', $id], [$change['type'], $change['action'], $change['record_id']]);
        $this->assertSame('db.example.test', $this->line($change, 'config.host')['new']);
        $this->assertSame(500, $this->line($change, 'config.max_records')['new']);
        $this->assertSame(['field' => 'config.password', 'secret' => true], $this->line($change, 'config.password'));
        $this->assertSame(['field' => 'config.username', 'secret' => true], $this->line($change, 'config.username'));
        $this->assertSame(
            ['field' => 'config.options', 'secret' => true, 'entries' => ['ssl-mode']],
            $this->line($change, 'config.options')
        );

        // what a form sends: everything it got, with the password masked
        $this->forget();
        $service = $this->send(Verbs::GET, "service/$id");
        $this->send(Verbs::PATCH, "service/$id", array_intersect_key($service, ['label' => 1, 'config' => 1]));
        $this->assertSame([], $this->changes(), 'saved without a change');

        $service['config']['host'] = 'db2.example.test';
        $service['config']['password'] = 'Mark-other';
        $service['config']['max_records'] = 900;
        $this->send(Verbs::PATCH, "service/$id", ['config' => $service['config'], 'label' => 'Claims 2']);
        $change = $this->change();
        $this->assertEqualsCanonicalizing([
            ['field' => 'label', 'old' => 'Claims', 'new' => 'Claims 2'],
            ['field' => 'config.host', 'old' => 'db.example.test', 'new' => 'db2.example.test'],
            ['field' => 'config.password', 'secret' => true],
            ['field' => 'config.max_records', 'old' => 500, 'new' => 900],
        ], $change['changes']);

        $this->forget();
        $this->send(Verbs::DELETE, "service/$id");
        $change = $this->change();
        $this->assertSame('deleted', $change['action']);
        $this->assertSame('db2.example.test', $this->line($change, 'config.host')['old']);
        $this->assertStringNotContainsString('Mark-', json_encode($change));
    }

    /** @return array<string, array{0: string, 1: array, 2: array}> type, configuration, the rows of its lists by field */
    public static function typesWithLists(): array
    {
        return [
            'http'  => ['rws', ['base_url' => 'https://api.example.test/v1'], [
                'headers'    => [['name' => 'X-Site', 'value' => 'Mark-header', 'pass_from_client' => false, 'action' => 31]],
                'parameters' => [['name' => 'region', 'value' => 'Mark-region', 'exclude' => false, 'outbound' => true, 'cache_key' => false, 'action' => 31]],
            ]],
            'email' => ['smtp_email', ['host' => 'mail.example.test', 'port' => 587, 'from_email' => 'claims@example.test'], [
                'parameters' => [['name' => 'sign', 'value' => 'Mark-sign', 'active' => true]],
            ]],
        ];
    }

    /** Lines for lists of which every row was added or removed. */
    protected function listLines(array $lists): array
    {
        $lines = [];
        foreach ($lists as $field => $rows) {
            $lines[] = ['field' => "config.$field", 'secret' => true, 'entries' => array_column($rows, 'name')];
        }

        return $lines;
    }

    /** Rows such as headers are removed and written anew on every save. */
    public function testListsOfAConfiguration()
    {
        foreach (static::typesWithLists() as [$type, $config, $lists]) {
            if (!app('df.service')->getServiceType($type)) {
                continue;
            }
            $id = $this->create('service', [
                'name' => static::PREFIX . "_$type", 'label' => 'x', 'type' => $type, 'is_active' => true, 'config' => $config + $lists,
            ]);
            $this->forget();
            $this->send(Verbs::PATCH, "service/$id", ['config' => $config + $lists]);
            $this->assertSame([], $this->changes(), "$type: saved without a change");

            $this->send(Verbs::PATCH, "service/$id", ['config' => $config + array_map(fn() => [], $lists)]);
            $this->assertEqualsCanonicalizing($this->listLines($lists), $this->change()['changes'], $type);
        }
    }

    public function testImportOfServices()
    {
        foreach (static::typesWithLists() as [$type, $config, $lists]) {
            if (!app('df.service')->getServiceType($type)) {
                continue;
            }
            $import = function (array $config) use ($type) {
                $this->forget();
                $content = $this->send(Verbs::POST, 'config_package', [
                    'format'   => 'dreamfactory.config/v1',
                    'services' => [['name' => static::PREFIX . "_$type", 'label' => 'x', 'type' => $type, 'config' => $config]],
                ], ['overwrite' => 'true']);
                $this->assertSame([], $content['errors']);
            };
            $import($config + $lists);
            $this->assertSame('created', $this->change()['action'], $type);

            $import($config + $lists);
            $this->assertSame([], $this->changes(), "$type: the same again");

            $import($config + array_map(fn() => [], $lists));
            $change = $this->change();
            $this->assertSame(['api', 'changed'], [$change['type'], $change['action']], $type);
            $this->assertEqualsCanonicalizing($this->listLines($lists), $change['changes'], $type);
            $this->assertStringNotContainsString('Mark-', json_encode($change));
        }
    }

    /** All credentials are entered again after the app key was replaced; the stored ones cannot be read any more. */
    public function testConfigurationStoredWithAnotherAppKey()
    {
        $id = $this->mysqlService(['max_records' => 500]);
        $this->forget();
        $this->useAppKey('n');
        $encrypter = app('encrypter');
        $this->send(Verbs::PATCH, "service/$id", ['label' => 'Claims 2'], ['fields' => 'id']);
        $this->assertSame([['field' => 'label', 'old' => 'Claims', 'new' => 'Claims 2']], $this->change()['changes']);

        $this->forget();
        $this->send(Verbs::PATCH, "service/$id", [
            'label'  => 'Claims 3',
            'config' => ['host' => 'db2.example.test', 'username' => 'Mark-login', 'password' => 'Mark-new', 'max_records' => 500],
        ]);
        $this->assertEqualsCanonicalizing([
            ['field' => 'label', 'old' => 'Claims 2', 'new' => 'Claims 3'],
            ['field' => 'config.host', 'old' => 'db.example.test', 'new' => 'db2.example.test'],
            ['field' => 'config.username', 'secret' => true],
            ['field' => 'config.password', 'secret' => true],
        ], $this->change()['changes']);
        $this->assertSame($encrypter, app('encrypter'));
        $this->assertSame($encrypter, \Illuminate\Support\Facades\Crypt::getFacadeRoot());
    }

    /** Settings of a type without a table of its own, changed without the API. */
    public function testServiceSettingsKeptInTheServiceRecord()
    {
        $id = $this->mysqlService(['max_records' => 500]);
        $this->forget();
        $service = ServiceModel::find($id);
        $service->setRawAttributes(['config' => json_encode(['max_records' => 700])] + $service->getAttributes());
        $service->save();
        ChangeLog::flush();
        $this->assertSame([['field' => 'config.max_records', 'old' => 500, 'new' => 700]], $this->change()['changes']);
    }

    public function testApiDescriptionOnlyByItsLength()
    {
        $id = $this->mysqlService();
        $this->forget();
        ServiceDoc::create(['service_id' => $id, 'format' => 0, 'content' => "Mark-a\nb"]);
        ChangeLog::flush();
        $this->assertSame([['field' => 'doc', 'lines' => true, 'old' => 0, 'new' => 2]], $this->change()['changes']);

        // removed without a model event, while the service is saved
        $this->forget();
        ChangeLogWatches::whileSavingServices(['service_doc_by_service_id' => null], function () use ($id) {
            ServiceModel::find($id);
            DB::table('service_doc')->where('service_id', $id)->delete();
        });
        ChangeLog::flush();
        $this->assertSame([['field' => 'doc', 'lines' => true, 'old' => 2, 'new' => 0]], $this->change()['changes']);
    }

    /** The configuration is stored before the service itself: when the service is then refused, that much did change. */
    public function testPartOfAChangeThatFailedIsRecorded()
    {
        $id = $this->mysqlService();
        $this->forget();
        $rs = $this->makeRequest(Verbs::PATCH, "service/$id", [], [
            'label' => str_repeat('x', 200), 'config' => ['host' => 'db3.example.test'],
        ]);
        $this->assertSame(400, $rs->getStatusCode());
        $stored = $this->send(Verbs::GET, "service/$id");
        $expected = $stored['config']['host'] === 'db3.example.test'
            ? [['field' => 'config.host', 'old' => 'db.example.test', 'new' => 'db3.example.test']]
            : null;
        $this->assertSame($expected, $this->changes()[0]['changes'] ?? null);
    }

    public function testUndoneChangesAreNotRecorded()
    {
        $names = [['name' => static::PREFIX . ' a', 'is_active' => true], ['name' => static::PREFIX . ' a', 'is_active' => true]];
        $rs = $this->makeRequest(Verbs::POST, 'role', ['rollback' => 'true'], [static::$wrapper => $names]);
        $this->assertGreaterThanOrEqual(400, $rs->getStatusCode());
        $this->assertSame(0, DB::table('role')->where('name', 'like', static::PREFIX . '%')->count());
        $this->assertSame([], $this->changes());

        // without rollback the first one stays
        $rs = $this->makeRequest(Verbs::POST, 'role', [], [static::$wrapper => $names]);
        $this->assertGreaterThanOrEqual(400, $rs->getStatusCode());
        $this->assertSame(static::PREFIX . ' a', $this->change()['name']);
    }

    public function testNestedTransactions()
    {
        $role = RoleModel::create(['name' => static::PREFIX . ' r', 'description' => 'one', 'is_active' => true]);
        ChangeLog::flush();
        $this->forget();

        DB::transaction(function () use ($role) {
            $role->update(['description' => 'two']);
            DB::transaction(fn() => $role->update(['description' => 'three']));
            try {
                DB::transaction(function () use ($role) {
                    RoleModel::create(['name' => static::PREFIX . ' undone', 'is_active' => true]);
                    throw new \RuntimeException('undo');
                });
            } catch (\RuntimeException $e) {
                // only the inner transaction is undone
            }
            ChangeLog::flush();
            $this->assertSame(0, DB::table(ChangeLog::TABLE)->count(), 'nothing is stored before the commit');
        });
        ChangeLog::flush();

        $change = $this->change();
        $this->assertSame($role->id, $change['record_id']);
        $this->assertSame([['field' => 'description', 'old' => 'one', 'new' => 'three']], $change['changes']);
    }

    public function testWhatGoesAwayWithARemovedRecord()
    {
        $service = $this->mysqlService();
        $role = $this->create('role', [
            'name' => static::PREFIX . ' role', 'is_active' => true, 'role_service_access_by_role_id' => [
                ['service_id' => $service, 'component' => 'a/*', 'verb_mask' => 1, 'requestor_mask' => 3],
            ],
            'lookup_by_role_id' => [['name' => static::PREFIX . 'x', 'value' => '1', 'private' => false]],
        ]);
        $keys = [];
        foreach (['one', 'two'] as $name) {
            $keys[] = $this->create('app', ['name' => static::PREFIX . " $name", 'type' => 0, 'is_active' => true, 'role_id' => $role]);
        }
        $user = $this->create('user', [
            'name' => 'Ann', 'first_name' => 'Ann', 'last_name' => 'Lee', 'email' => static::PREFIX . '@example.test',
            'is_active' => true, 'user_to_app_to_role_by_user_id' => [['app_id' => $keys[0], 'role_id' => $role]],
        ]);

        $this->forget();
        $this->send(Verbs::DELETE, "service/$service");
        $changes = array_column($this->changes(), null, 'type');
        $this->assertEqualsCanonicalizing(['api', 'role'], array_keys($changes));
        $this->assertSame('changed', $changes['role']['action']);
        $line = $this->line($changes['role'], 'access');
        $this->assertSame(['a/*', static::PREFIX . '_db'], [$line['old']['component'], $line['old']['service']]);
        $this->assertNull($line['new']);

        $this->forget();
        $this->send(Verbs::DELETE, "role/$role");
        $changes = $this->changes();
        $this->assertCount(1, array_unique(array_column($changes, 'batch')));
        $seen = [];
        foreach ($changes as $change) {
            $seen[$change['type'] . ' ' . $change['record_id']] = $change;
        }
        $this->assertSame('deleted', $seen["role $role"]['action']);
        foreach ($keys as $key) {
            $this->assertSame('changed', $seen["key $key"]['action'], 'the key is still there');
            $this->assertSame(
                [['field' => 'role_id', 'old' => $role, 'new' => null, 'old_name' => static::PREFIX . ' role']],
                $seen["key $key"]['changes']
            );
        }
        $this->assertSame(static::PREFIX . ' role', $this->line($seen["user $user"], 'app_role')['old']['role']);
        $lookup = array_values(array_filter($changes, fn($c) => $c['type'] === 'lookup'))[0];
        $this->assertSame(['deleted', 'role', $role], [$lookup['action'], $lookup['parent_type'], $lookup['parent_id']]);
        $this->assertCount(5, $changes);
    }

    /** DELETE with force and without ids empties the table and raises no model events. */
    public function testRemovedAllAtOnce()
    {
        foreach (['a', 'b'] as $name) {
            $this->create('cors', ['path' => static::PREFIX . "/$name", 'origin' => "https://$name.example.test", 'header' => '*', 'method' => ['GET'], 'max_age' => 0]);
        }
        $this->forget();
        $this->makeRequest(Verbs::DELETE, 'cors', ['force' => 'true']);
        $this->assertSame(0, DB::table('cors_config')->count());
        $changes = $this->changes(['type' => 'cors', 'action' => 'deleted']);
        $this->assertEqualsCanonicalizing(["https://a.example.test", "https://b.example.test"], array_column($changes, 'name'));
        $this->assertSame(['GET'], $this->line($changes[0], 'method')['old']);
    }

    /** An import replaces all access rows of a role at once; only the ones that differ are a change. */
    public function testImportOfAConfiguration()
    {
        $this->mysqlService();
        $access = fn(string $component, int $verbs) => [
            'service' => static::PREFIX . '_db', 'component' => $component, 'verb_mask' => $verbs, 'requestor_mask' => 3, 'filters' => [], 'filter_op' => 'AND',
        ];
        $import = function (array $rows) {
            $this->forget();
            $this->send(Verbs::POST, 'config_package', [
                'format' => 'dreamfactory.config/v1',
                'roles'  => [['name' => static::PREFIX . ' role', 'is_active' => true, 'service_access' => $rows]],
            ], ['overwrite' => 'true']);
        };
        $import([$access('a/*', 1), $access('b/*', 1)]);
        $this->assertSame('created', $this->change()['action']);

        $import([$access('a/*', 1), $access('b/*', 1)]);
        $this->assertSame([], $this->changes(), 'the same again');

        $import([$access('a/*', 1), $access('b/*', 3)]);
        $change = $this->change();
        $this->assertSame(['role', 'changed'], [$change['type'], $change['action']]);
        $this->assertCount(2, $change['changes']);
        $this->assertSame([1, null], [$change['changes'][0]['old']['verb_mask'], $change['changes'][0]['new']]);
        $this->assertSame([null, 3], [$change['changes'][1]['old'], $change['changes'][1]['new']['verb_mask']]);
    }

    public function testUsersAndAdministrators()
    {
        $person = ['first_name' => 'Ann', 'last_name' => 'Lee', 'is_active' => true, 'password' => 'Mark-Passw0rd!long', 'security_answer' => 'Mark-dog', 'security_question' => 'Mark-pet?'];
        $user = $this->create('user', ['name' => 'Ann Lee', 'email' => static::PREFIX . '1@example.test'] + $person);
        $change = $this->change();
        $this->assertSame(['user', 'created', 'Ann Lee'], [$change['type'], $change['action'], $change['name']]);
        foreach (['password', 'security_answer'] as $field) {
            $this->assertSame(['field' => $field, 'secret' => true], $this->line($change, $field));
        }

        $this->forget();
        $admin = $this->create('admin', ['name' => 'Max Lee', 'email' => static::PREFIX . '2@example.test'] + $person);
        $change = $this->change();
        $this->assertSame(['admin', 'created', $admin], [$change['type'], $change['action'], $change['record_id']]);
        $this->assertTrue($this->line($change, 'is_sys_admin')['new']);

        $this->forget();
        $this->send(Verbs::PATCH, "admin/$admin", ['last_name' => 'Law']);
        $this->assertSame('admin', $this->change()['type']);

        // a sign-in writes to the user, but nobody changed anything
        $this->forget();
        $model = UserModel::find($user);
        $model->last_login_date = '2026-01-01 10:00:00';
        $model->confirm_code = null;
        $model->save();
        ChangeLog::flush();
        $this->assertSame([], $this->changes());
        $this->assertStringNotContainsString('Mark-', DB::table(ChangeLog::TABLE)->get()->toJson());
    }

    /** Who can sign in is on record. Contact details are named without their value, and all of it when the person goes. */
    public function testContactDetailsOfAPerson()
    {
        $email = static::PREFIX . '@example.test';
        foreach (['user', 'admin'] as $type) {
            $id = $this->create($type, [
                'name' => 'Ann Lee', 'first_name' => 'Mark-Ann', 'last_name' => 'Mark-Lee', 'phone' => 'Mark-555', 'email' => $email,
                'username' => static::PREFIX, 'is_active' => true,
            ]);
            $change = $this->change();
            foreach (['first_name', 'last_name', 'phone'] as $field) {
                $this->assertSame(['field' => $field, 'secret' => true], $this->line($change, $field));
            }
            $this->assertSame([$email, static::PREFIX], [$this->line($change, 'email')['new'], $this->line($change, 'username')['new']]);

            $this->forget();
            $this->send(Verbs::PATCH, "$type/$id", ['email' => "x$email", 'phone' => 'Mark-556']);
            $this->assertEqualsCanonicalizing(
                [['field' => 'email', 'old' => $email, 'new' => "x$email"], ['field' => 'phone', 'secret' => true]],
                $this->change()['changes']
            );

            $this->forget();
            $this->send(Verbs::DELETE, "$type/$id");
            $change = $this->change();
            $this->assertSame([$type, 'deleted', $id, 'Ann Lee'], [$change['type'], $change['action'], $change['record_id'], $change['name']]);
            foreach (['name', 'username', 'email', 'phone', 'first_name', 'last_name'] as $field) {
                $this->assertSame(['field' => $field, 'secret' => true], $this->line($change, $field));
            }
            $this->assertStringNotContainsString(static::PREFIX, json_encode($change));
            $this->assertStringNotContainsString('Mark-', json_encode($change));
            $this->forget();
        }
    }

    /** A sign-in may store the password again, with the hash settings of today. */
    public function testPasswordStoredAgainAtSignIn()
    {
        $id = $this->create('user', ['name' => 'Ann Lee', 'email' => static::PREFIX . '@example.test', 'is_active' => true]);
        $this->forget();
        (new \ReflectionProperty($this->app, 'isRunningInConsole'))->setValue($this->app, false);
        $store = function (string $path, string $hash) use ($id) {
            $this->app->instance('request', \Illuminate\Http\Request::create($path, 'POST'));
            UserModel::find($id)->updatePasswordHash($hash);
            event(new RequestHandled(request(), response('')));
        };
        foreach (['user', 'system/admin'] as $login) {
            $store("/api/v2/$login/session", "Mark-$login");
            $this->assertSame([], $this->changes());
        }
        $store('/api/v2/user/password', 'Mark-changed');
        $this->assertSame([['field' => 'password', 'secret' => true]], $this->change()['changes']);
    }

    public function testCorsLookupAndTemplate()
    {
        $id = $this->create('cors', ['path' => static::PREFIX . '/*', 'origin' => 'https://a.example.test', 'header' => '*', 'method' => ['GET', 'POST'], 'max_age' => 0]);
        $this->assertSame(['https://a.example.test', ['GET', 'POST']], [$this->change()['name'], $this->line($this->change(), 'method')['new']]);
        $this->assertSame(static::PREFIX . '/*', $this->line($this->change(), 'path')['new']);
        $this->forget();
        $this->send(Verbs::PATCH, "cors/$id", ['method' => ['GET']]);
        $this->assertSame([['field' => 'method', 'old' => ['GET', 'POST'], 'new' => ['GET']]], $this->change()['changes']);

        $this->forget();
        $id = $this->create('lookup', ['name' => static::PREFIX . 'x', 'value' => 'Mark-1', 'private' => false]);
        $this->assertSame(['field' => 'value', 'secret' => true], $this->line($this->change(), 'value'));
        $this->forget();
        $this->send(Verbs::PATCH, "lookup/$id", ['value' => 'Mark-1']);
        $this->assertSame([], $this->changes(), 'encrypted anew, but the same');
        $this->send(Verbs::PATCH, "lookup/$id", ['value' => 'Mark-2']);
        $this->assertSame([['field' => 'value', 'secret' => true]], $this->change()['changes']);

        $this->forget();
        $id = $this->create('email_template', ['name' => static::PREFIX . 't', 'subject' => 'Hi', 'body_html' => "<p>\nMark-body</p>"]);
        $this->assertSame(['field' => 'body_html', 'lines' => true, 'old' => 0, 'new' => 2], $this->line($this->change(), 'body_html'));
        $this->forget();
        $this->send(Verbs::PATCH, "email_template/$id", ['body_html' => "<p>\nMark-text</p>\n<b/>"]);
        $this->assertSame([['field' => 'body_html', 'lines' => true, 'old' => 2, 'new' => 3]], $this->change()['changes']);
    }

    /** ?change_note= on any write goes with everything the call changes. */
    public function testNote()
    {
        $note = ['change_note' => "  Asked for by\nthe claims team "];
        $id = $this->create('app', ['name' => static::PREFIX . ' key', 'type' => 0, 'is_active' => true], $note);
        $this->assertSame('Asked for by the claims team', $this->change()['note']);

        $this->forget();
        $this->send(Verbs::PATCH, "app/$id", ['is_active' => false]);
        $this->assertNull($this->change()['note'], 'only with the call that sent it');

        // many records at once
        $ids = [$id];
        foreach (['b', 'c'] as $name) {
            $ids[] = $this->create('app', ['name' => static::PREFIX . $name, 'type' => 0, 'is_active' => false]);
        }
        $many = array_map(fn($id) => ['id' => $id, 'is_active' => true], $ids);
        $ways = [
            [Verbs::PATCH, [static::$wrapper => $many], []],
            [Verbs::PATCH, [static::$wrapper => [['is_active' => false]]], ['ids' => implode(',', $ids)]],
            [Verbs::DELETE, null, ['ids' => implode(',', $ids)]],
        ];
        foreach ($ways as $i => [$verb, $payload, $query]) {
            $this->forget();
            $this->send($verb, 'app', $payload, $query + ['change_note' => "Move $i"]);
            $changes = $this->changes();
            $this->assertEqualsCanonicalizing($ids, array_column($changes, 'record_id'));
            $this->assertSame(["Move $i"], array_values(array_unique(array_column($changes, 'note'))));
        }

        // what is compared at the end, and what goes away with the record
        $service = $this->mysqlService();
        $role = $this->create('role', [
            'name' => static::PREFIX . ' role', 'is_active' => true,
            'role_service_access_by_role_id' => [['service_id' => $service, 'component' => '*', 'verb_mask' => 1, 'requestor_mask' => 1]],
        ], ['related' => 'role_service_access_by_role_id']);
        $this->forget();
        $this->send(Verbs::PATCH, "service/$service", ['config' => ['host' => 'new.example.test']], ['change_note' => 'New server']);
        $this->assertSame(['New server', 'api'], [$this->change()['note'], $this->change()['type']]);
        $this->forget();
        $this->send(Verbs::DELETE, "service/$service", null, ['change_note' => 'Not used']);
        $changes = array_column($this->changes(), 'note', 'type');
        $this->assertEquals(['api' => 'Not used', 'role' => 'Not used'], $changes);
        $this->send(Verbs::DELETE, "role/$role");
    }

    public function testNoteIsCleaned()
    {
        $notes = [
            'Ticket INC-20419: replaced after the audit of 2026-03-01' => 'Ticket INC-20419: replaced after the audit of 2026-03-01',
            'see https://hooks.example.com/services/T0AB12CD34/B0EF56GH78/a1B2c3D4e5F6g7H8, now quiet' => 'see https://hooks.example.com/**********, now quiet',
            'old one was a1b2c3d4e5f60718293a4b5c6d7e8f90, now new' => 'old one was ********** now new',
            'password: Mark-1 was shared' => '**********',
            'the password is Mark-1 for now' => 'the password is ********** for now',
            'Password was changed to a longer one in 2026' => 'Password was changed to a longer one in 2026',
            'moved to https://ann:Mark-1@db.example.test/x' => 'moved to **********',
            "a\u{202E}b\u{0}c\td" => 'a b c d',
            '   ' => null,
            str_repeat('é', 250) => str_repeat('é', 199) . '…',
            "broken \xC3 text" => 'broken ? text',
        ];
        foreach ($notes as $sent => $kept) {
            $this->forget();
            $id = $this->create('role', ['name' => static::PREFIX . ' role', 'is_active' => true], ['change_note' => (string)$sent]);
            $this->assertSame($kept, $this->change()['note'], json_encode($sent));
            $this->send(Verbs::DELETE, "role/$id");
        }
        $this->forget();
        $this->create('role', ['name' => static::PREFIX . ' list', 'is_active' => true], ['change_note' => ['a', 'b']]);
        $this->assertNull($this->change()['note']);
    }

    /** A change is recorded also when the database cannot keep every character of its note. */
    public function testNoteWithCharactersTheDatabaseDoesNotTake()
    {
        if (DB::connection()->getDriverName() !== 'sqlite') {
            $this->markTestSkipped('Uses a trigger of SQLite.');
        }
        DB::unprepared("CREATE TRIGGER dfsys_note BEFORE INSERT ON system_change_log WHEN NEW.note LIKE '%\u{1F600}%' " .
            "BEGIN SELECT RAISE(ABORT, 'Incorrect string value'); END");
        try {
            $this->create('role', ['name' => static::PREFIX . ' role', 'is_active' => true], ['change_note' => "Live \u{1F600} für alle"]);
        } finally {
            DB::unprepared('DROP TRIGGER dfsys_note');
        }
        $this->assertSame(['created', 'Live ? für alle'], [$this->change()['action'], $this->change()['note']]);
    }

    /** An upgraded server records changes before its migrations have run. */
    public function testChangesAreRecordedWithoutTheNoteColumn()
    {
        $migration = include __DIR__ . '/../database/migrations/2026_12_25_000002_add_note_to_system_change_log_table.php';
        $migration->down();
        try {
            $this->create('role', ['name' => static::PREFIX . ' role', 'is_active' => true], ['change_note' => 'x']);
            $this->assertSame(['created', null], [$this->change()['action'], $this->change()['note']]);
        } finally {
            $migration->up();
            $migration->up();
        }
        $this->assertTrue(Schema::hasColumn(ChangeLog::TABLE, 'note'));
    }

    public function testLimitScriptAndTask()
    {
        $types = app('df.system.resource');
        foreach (['limit', 'event_script', 'scheduler'] as $name) {
            if (!$types->getResourceType($name)) {
                $this->markTestSkipped("$name is not installed.");
            }
        }
        $id = $this->create('limit', ['name' => static::PREFIX . 'l', 'type' => 'instance', 'rate' => 100, 'period' => 'minute', 'is_active' => true]);
        $change = $this->change();
        $this->assertSame(['limit', 'minute'], [$change['type'], $this->line($change, 'period')['new']]);
        $this->assertNull($this->line($change, 'key_text'));
        $this->forget();
        $this->send(Verbs::DELETE, "limit/$id");
        $this->assertSame('deleted', $this->change()['action']);

        $this->forget();
        $name = static::PREFIX . '.get.pre_process';
        $this->send(Verbs::POST, "event_script/$name", ['name' => $name, 'type' => 'php', 'content' => "a\n\$x = 'Mark-script';", 'is_active' => false]);
        $change = $this->change();
        $this->assertSame(['script', $name, $name], [$change['type'], $change['record_id'], $change['name']]);
        $this->assertSame(['field' => 'content', 'lines' => true, 'old' => 0, 'new' => 2], $this->line($change, 'content'));
        $this->assertSame($name, $this->changes(['type' => 'script', 'record_id' => $name])[0]['name']);

        $service = $this->mysqlService();
        $this->forget();
        $id = $this->create('scheduler', [
            'name' => static::PREFIX . 'task', 'is_active' => false, 'service_id' => $service, 'component' => '_table/x',
            'verb_mask' => 2, 'frequency' => 5, 'payload' => '{"note":"Mark-payload"}',
        ]);
        $change = $this->change();
        $this->assertSame(['task', $id], [$change['type'], $change['record_id']]);
        $this->assertSame(static::PREFIX . '_db', $this->line($change, 'service_id')['new_name']);
        $this->assertSame(['field' => 'payload', 'secret' => true, 'entries' => ['note']], $this->line($change, 'payload'));

        $this->forget();
        $this->send(Verbs::DELETE, "service/$service");
        $changes = array_column($this->changes(), null, 'type');
        $this->assertSame(['deleted', 'api', $service], [
            $changes['task']['action'], $changes['task']['parent_type'], $changes['task']['parent_id'],
        ]);
        $this->assertStringNotContainsString('Mark-', json_encode($changes));
    }

    public function testMcpServer()
    {
        if (!app('df.service')->getServiceType('mcp')) {
            $this->markTestSkipped('MCP servers are not installed.');
        }
        $id = $this->create('service', [
            'name' => static::PREFIX . '_mcp', 'label' => 'Tools', 'type' => 'mcp', 'is_active' => true, 'config' => ['exposed_services' => ['db']],
        ]);
        $change = $this->change();
        $this->assertSame(['mcp', 'created', $id], [$change['type'], $change['action'], $change['record_id']]);
        $this->assertSame(['field' => 'config.oauth_client_secret', 'secret' => true], $this->line($change, 'config.oauth_client_secret'));
        $this->forget();
        $this->send(Verbs::PATCH, "service/$id", ['config' => ['exposed_services' => ['db', 'files']]]);
        $change = $this->change();
        $this->assertSame('mcp', $change['type']);
        $this->assertSame([['field' => 'config.exposed_services', 'old' => ['db'], 'new' => ['db', 'files']]], $change['changes']);
    }

    public function testServerSetting()
    {
        $before = ServerSetting::row('log_level')['value'];
        $after = $before === 'error' ? 'debug' : 'error';
        try {
            $this->send(Verbs::PATCH, 'server_setting/log_level', ['value' => $after]);
            $change = $this->change();
            $this->assertSame(['setting', 'log_level', 'Log level'], [$change['type'], $change['record_id'], $change['name']]);
            $this->assertSame([['field' => 'value', 'old' => $before, 'new' => $after]], $change['changes']);
            $this->send(Verbs::PATCH, 'server_setting/log_level', ['value' => $after]);
            $this->change();
        } finally {
            $this->send(Verbs::DELETE, 'server_setting/log_level');
        }
        $this->assertSame($before, $this->line($this->changes()[0], 'value')['new']);
    }

    /** Data masking writes with the query builder; its state is compared instead. */
    public function testDataMasking()
    {
        $this->maskingEffects(null);
        $created = $this->maskingTables();
        DB::beginTransaction();
        try {
            $user = UserModel::where('is_sys_admin', true)->value('id');
            DB::table('dm_admin_grant')->where('admin_id', $user)->delete();
            DB::table('dm_setting')->where('name', 'mode')->delete();
            DB::commit();
            $this->forget();

            ChangeLogWatches::masking();
            DB::table('dm_setting')->insert(['name' => 'mode', 'value' => '"on"', 'updated_at' => now()]);
            DB::table('dm_setting')->where('name', 'token_key')->delete();
            DB::table('dm_setting')->insert(['name' => 'token_key', 'value' => '"Mark-token"', 'updated_at' => now()]);
            DB::table('dm_admin_grant')->insert(['admin_id' => $user, 'expires_at' => null]);
            foreach ([1, 99] as $actor) {
                DB::table('dm_activity')->insert([
                    'created_at' => now(), 'actor' => 'x', 'actor_id' => $actor, 'kind' => 'decision', 'text' => 'x',
                    'target'     => "claims.members.c$actor", 'meta' => '{"from":null,"to":"email"}',
                ]);
            }
            ChangeLog::flush();

            $changes = array_column($this->changes(['type' => 'masking']), null, 'record_id');
            $this->assertEqualsCanonicalizing(['settings', 'claims.members.c1'], array_keys($changes), 'only what this person did');
            $this->assertSame(['field' => 'mode', 'old' => 'off', 'new' => 'on'], $this->line($changes['settings'], 'mode'));
            $grant = $this->line($changes['settings'], 'admin');
            $this->assertSame([null, $user], [$grant['old'], $grant['new']['admin_id']]);
            $this->assertNotEmpty($grant['new']['admin']);
            $this->assertSame([
                ['field' => 'decision', 'old' => null, 'new' => 'masked'],
                ['field' => 'class', 'old' => null, 'new' => 'email'],
            ], $changes['claims.members.c1']['changes']);
            $this->assertStringNotContainsString('Mark-', json_encode($changes));

            // a reason alone, and a decision taken back
            $this->forget();
            ChangeLogWatches::masking();
            foreach (['r' => '{"from":null,"to":null,"reason":"Only codes"}', 'u' => '{"from":"email","to":null,"undecided":true,"verdict":"clear"}'] as $c => $meta) {
                DB::table('dm_activity')->insert([
                    'created_at' => now(), 'actor' => 'x', 'actor_id' => 1, 'kind' => 'decision', 'text' => 'x',
                    'target'     => "claims.members.$c", 'meta' => $meta,
                ]);
            }
            ChangeLog::flush();
            $changes = array_column($this->changes(['type' => 'masking']), 'changes', 'record_id');
            $this->assertSame([
                ['field' => 'decision', 'old' => null, 'new' => 'not_sensitive'],
                ['field' => 'reason', 'old' => null, 'new' => 'Only codes'],
            ], $changes['claims.members.r']);
            $this->assertSame([['field' => 'decision', 'old' => 'masked', 'new' => null]], $changes['claims.members.u']);

            // the same decision for many columns, with the note of the call
            foreach (['{"to":null,"count":2,"columns":["claims.a.x","claims.a.y"],"reason":"Only codes"}' => 'not_sensitive',
                '{"to":"email","count":2,"columns":["claims.a.x","claims.a.y"]}' => 'masked'] as $meta => $decision) {
                $this->forget();
                $writes = ChangeLog::started(Verbs::PATCH, 'data_masking/column', 'Checked together');
                DB::table('dm_activity')->insert([
                    'created_at' => now(), 'actor' => 'x', 'actor_id' => 1, 'kind' => 'decision', 'text' => 'x', 'meta' => $meta,
                ]);
                ChangeLog::finished($writes);
                $changes = $this->changes(['type' => 'masking']);
                $this->assertEqualsCanonicalizing(['claims.a.x', 'claims.a.y'], array_column($changes, 'record_id'));
                $this->assertSame(['Checked together', 'Checked together'], array_column($changes, 'note'));
                $this->assertSame(['field' => 'decision', 'old' => null, 'new' => $decision], $changes[0]['changes'][0]);
                $this->assertCount(2, $changes[0]['changes']);
            }

            // a role that is masked in every mode
            if (Schema::hasColumn('dm_role_access', 'enforce')) {
                $role = $this->create('role', ['name' => static::PREFIX . ' masked', 'is_active' => true]);
                $this->forget();
                ChangeLogWatches::masking();
                DB::table('dm_role_access')->insert(['role_id' => $role, 'enabled' => false, 'scope' => 'except_restricted', 'enforce' => true]);
                ChangeLog::flush();
                $line = $this->line($this->change(), 'role_masked');
                $this->assertSame([null, ['role_id' => $role, 'role' => static::PREFIX . ' masked']], [$line['old'], $line['new']]);
                $this->assertCount(1, $this->change()['changes'], 'not the same as real values for a role');
                DB::table('dm_role_access')->where('role_id', $role)->delete();
            }

            // AI signed in as an administrator, and the format of one column
            DB::table('dm_setting')->where('name', 'ai_admins_masked')->delete();
            $this->forget();
            ChangeLogWatches::masking();
            DB::table('dm_setting')->insert(['name' => 'ai_admins_masked', 'value' => 'true']);
            ChangeLog::flush();
            $line = $this->line($this->change(), 'ai_admins_masked');
            $this->assertSame([false, true], [$line['old'], $line['new']]);
            $this->assertCount(1, $this->change()['changes']);
            DB::table('dm_setting')->where('name', 'ai_admins_masked')->delete();
            if (Schema::hasColumn('dm_column', 'mask_format')) {
                $this->forget();
                ChangeLogWatches::masking();
                $id = DB::table('dm_column')->insertGetId([
                    'service_id' => 1, 'table_name' => 'visits', 'column_name' => 'seen_on', 'mask_format' => 'year_month',
                ] + (Schema::hasColumn('dm_column', 'verdict') ? ['verdict' => 'masked'] : []));
                ChangeLog::flush();
                $line = $this->line($this->change(), 'column_format');
                $this->assertStringEndsWith('.visits.seen_on', $line['id']);
                $this->assertSame([null, 'year_month'], [$line['old'], $line['new']]);
                DB::table('dm_column')->where('id', $id)->delete();
            }

            // a package that records on its own is not recorded twice
            $this->forget();
            ChangeLogWatches::masking();
            DB::table('dm_setting')->where('name', 'mode')->update(['value' => '"off"']);
            ChangeLog::record('masking', 'settings', 'Data masking', ChangeLog::CHANGED, [['field' => 'mode', 'old' => 'on', 'new' => 'off']]);
            ChangeLog::flush();
            $this->assertSame([['field' => 'mode', 'old' => 'on', 'new' => 'off']], $this->change()['changes']);
        } finally {
            foreach ($created as $table) {
                Schema::dropIfExists($table);
            }
        }
    }

    /** php artisan df:masking writes without the system service. */
    public function testDataMaskingFromTheCommandLine()
    {
        $this->maskingEffects(null);
        $created = $this->maskingTables();
        $input = new \Symfony\Component\Console\Input\ArrayInput([]);
        $output = new \Symfony\Component\Console\Output\NullOutput();
        try {
            DB::table('dm_setting')->where('name', 'mode')->delete();
            Session::flush();
            event(new CommandStarting('df:masking', $input, $output));
            DB::table('dm_setting')->insert(['name' => 'mode', 'value' => '"preview"', 'updated_at' => now()]);
            event(new CommandFinished('df:masking', $input, $output, 0));
            $row = DB::table(ChangeLog::TABLE)->first();
            $this->assertNotNull($row);
            $this->assertSame(['masking', 'settings', 'console', null], [$row->record_type, $row->record_id, $row->via, $row->actor]);
            $this->assertSame([['field' => 'mode', 'old' => 'off', 'new' => 'preview']], json_decode($row->changes, true));
        } finally {
            DB::table('dm_setting')->where('name', 'mode')->delete();
            foreach ($created as $table) {
                Schema::dropIfExists($table);
            }
        }
    }

    public function testComplianceSetting()
    {
        if (!app('df.system.resource')->getResourceType('compliance_setting') || !Schema::hasTable('compliance_settings')) {
            $this->markTestSkipped('The compliance package is not installed.');
        }
        $name = 'admins_visible_to_non_root';
        $path = "compliance_setting/$name";
        $stored = DB::table('compliance_settings')->where('name', $name)->value('value');
        DB::table('compliance_settings')->where('name', $name)->delete();
        try {
            $this->send(Verbs::PATCH, $path, ['value' => true]);
            $change = $this->change();
            $this->assertSame(['setting', 'changed', $name], [$change['type'], $change['action'], $change['record_id']]);
            $this->assertNotEmpty($change['name']);
            $this->assertSame([['field' => 'value', 'old' => false, 'new' => true]], $change['changes']);

            $this->forget();
            $this->send(Verbs::PATCH, $path, ['value' => true]);
            $this->assertSame([], $this->changes(), 'the same again');
        } finally {
            DB::table('compliance_settings')->where('name', $name)->delete();
            if ($stored !== null) {
                $this->send(Verbs::PATCH, $path, ['value' => $stored === '1']);
            }
        }
    }

    /** The first scan puts masking into Preview, in a process of its own. */
    public function testWhatAScanOfDataMaskingChanged()
    {
        $this->maskingEffects(null);
        $created = $this->maskingTables();
        $output = new \Symfony\Component\Console\Output\NullOutput();
        $starter = $this->create('admin', ['name' => 'Second Person', 'email' => static::PREFIX . '@example.test', 'is_active' => true]);
        $set = fn(string $name, string $value, string $at) => DB::table('dm_setting')->insert(['name' => $name, 'value' => $value, 'updated_at' => $at]);
        $scan = function (string $startedBy, ?callable $activity, callable $during) use ($output): ?array {
            DB::table('dm_setting')->whereIn('name', ['mode', 'first_scan_at'])->delete();
            $this->forget();
            $id = DB::table('dm_scan')->insertGetId(['triggered_by' => $startedBy, 'status' => 'running']);
            $input = new \Symfony\Component\Console\Input\ArgvInput(['artisan', 'df:masking', 'scan', "--scan-id=$id", '--no-interaction']);
            event(new CommandStarting('df:masking', $input, $output));
            $activity && $activity($id);
            $during();
            event(new CommandFinished('df:masking', $input, $output, 0));
            $row = (array)DB::table(ChangeLog::TABLE)->first();

            return $row ? [$row['actor_id'], $row['actor'], $row['via'], json_decode($row['changes'], true)] : null;
        };
        $first = function () use ($set) {
            $set('first_scan_at', '"x"', '2026-03-01 10:00:05');
            $set('mode', '"preview"', '2026-03-01 10:00:05');
        };
        $preview = [['field' => 'mode', 'old' => 'off', 'new' => 'preview']];
        Session::flush();
        try {
            $told = fn(int $id) => DB::table('dm_activity')->insert([
                'created_at' => now(), 'actor' => 'Alex Admin', 'actor_id' => 77, 'kind' => 'scan', 'text' => 'x', 'meta' => json_encode(['scan_id' => $id]),
            ]);
            $this->assertSame([77, 'Alex Admin', 'scan', $preview], $scan('Alex Admin', $told, $first));
            $this->assertSame([$starter, 'Second Person', 'scan', $preview], $scan('Second Person', null, $first), 'the only one of that name');
            if (Schema::hasColumn('dm_scan', 'triggered_by_id')) {
                $by = fn(int $id) => DB::table('dm_scan')->where('id', $id)->update(['triggered_by_id' => 78]);
                $this->assertSame([78, 'Second Person', 'scan', $preview], $scan('Second Person', $by, $first));
            }
            $this->assertSame([null, 'Nobody Known', 'scan', $preview], $scan('Nobody Known', null, $first));
            $this->assertSame([null, null, 'scan', $preview], $scan('System', null, $first));
            $this->assertNull($scan('Alex Admin', $told, function () use ($set) {
                $set('mode', '"preview"', '2026-03-01 10:00:01');
                $set('first_scan_at', '"x"', '2026-03-01 10:00:05');
            }), 'chosen by someone while the scan was running');
            $this->assertNull($scan('Alex Admin', $told, function () use ($set) {
                $set('first_scan_at', '"x"', '2026-03-01 10:00:05');
                $set('mode', '"on"', '2026-03-01 10:00:09');
            }));

            // where no process can be started, the request scans
            Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'is_sys_admin' => true]);
            foreach ([getmypid() => [1, 'Alex Admin', 'scan'], 0 => null] as $pid => $expected) {
                DB::table('dm_setting')->whereIn('name', ['mode', 'first_scan_at'])->delete();
                $this->forget();
                $writes = ChangeLog::started(Verbs::POST, 'data_masking/scan');
                DB::table('dm_scan')->insert(['triggered_by' => 'Alex Admin', 'status' => 'done', 'pid' => $pid]);
                $first();
                ChangeLog::finished($writes);
                $row = DB::table(ChangeLog::TABLE)->first();
                $this->assertSame($expected, $row ? [$row->actor_id, $row->actor, $row->via] : null);
            }
        } finally {
            DB::table('dm_setting')->whereIn('name', ['mode', 'first_scan_at'])->delete();
            foreach ($created as $table) {
                Schema::dropIfExists($table);
            }
        }
    }

    /** A scan that changes a setting is told, also when data masking says that nobody gets anything else. */
    public function testAScanThatChangesNothingForAnybody()
    {
        $this->maskingEffects([]);
        $created = $this->maskingTables();
        $output = new \Symfony\Component\Console\Output\NullOutput();
        Session::flush();
        try {
            DB::table('dm_setting')->whereIn('name', ['mode', 'first_scan_at'])->delete();
            $this->forget();
            $id = DB::table('dm_scan')->insertGetId(['triggered_by' => 'System', 'status' => 'running']);
            $input = new \Symfony\Component\Console\Input\ArgvInput(['artisan', 'df:masking', 'scan', "--scan-id=$id", '--no-interaction']);
            event(new CommandStarting('df:masking', $input, $output));
            foreach (['first_scan_at' => '"x"', 'mode' => '"preview"'] as $name => $value) {
                DB::table('dm_setting')->insert(['name' => $name, 'value' => $value, 'updated_at' => '2026-03-01 10:00:05']);
            }
            event(new CommandFinished('df:masking', $input, $output, 0));
            $row = DB::table(ChangeLog::TABLE)->first();
            $this->assertSame([['field' => 'mode', 'old' => 'off', 'new' => 'preview']], json_decode($row->changes, true));
            $this->assertSame(\DreamFactory\Core\Utility\TraceId::get(), $row->batch, 'data masking finds its own entry by it');
        } finally {
            DB::table('dm_setting')->whereIn('name', ['mode', 'first_scan_at'])->delete();
            foreach ($created as $table) {
                Schema::dropIfExists($table);
            }
        }
    }

    /** The preview of a change stores nothing, so nothing is remembered for it. */
    public function testPreviewsOfDataMaskingAreNotWatched()
    {
        $created = $this->maskingTables();
        try {
            foreach (['data_masking/callers/preview' => false, 'data_masking/rehearsal' => false, 'data_masking/callers' => true] as $path => $watched) {
                ChangeLogWatches::resource($path);
                $this->assertSame($watched, ChangeLog::isWatched('masking'), $path);
            }
        } finally {
            ChangeLog::flush();
            foreach ($created as $table) {
                Schema::dropIfExists($table);
            }
        }
    }

    /** @return string[] the tables that were not there */
    /**
     * What data masking tells about a change.
     *
     * @param array|null $changes null for a version that tells nothing: the settings are recorded then
     */
    protected function maskingEffects(?array $changes): void
    {
        $told = new class {
            public static array $changes = [];

            public static function capture(): ?object
            {
                return (object)['settings' => 1];
            }

            public static function changes(object $before): array
            {
                return static::$changes;
            }
        };
        $told::$changes = $changes ?? [];
        ChangeLogWatches::$maskingEffects = $changes === null ? '' : get_class($told);
    }

    /** Data masking tells who gets something else. A setting that changes nothing for anybody is not recorded. */
    public function testWhoGetsSomethingElseAfterAChangeOfDataMasking()
    {
        $created = $this->maskingTables();
        $change = fn(string $kind, ?string $id, ?string $caller, ?string $column, string $from, string $to) => compact('kind', 'id', 'caller', 'column', 'from', 'to');
        $set = fn(string $name, string $value, ?string $at = null) => DB::table('dm_setting')->insert(['name' => $name, 'value' => $value, 'updated_at' => $at]);
        $names = ['mode', 'admins_mode', 'first_scan_at'];
        try {
            DB::table('dm_setting')->whereIn('name', $names)->delete();
            $this->maskingEffects([]);
            $this->forget();
            ChangeLogWatches::masking();
            $set('mode', '"preview"');
            $set('admins_mode', '"all"');
            ChangeLog::flush();
            $this->assertSame([], $this->changes(['type' => 'masking']));

            $this->maskingEffects([
                $change('new_keys', null, null, null, 'real', 'masked'),
                $change('new_keys', null, null, 'claims.members.phone', 'real', 'masked'),
                $change('caller', 'key:4', 'Dashboard', null, 'real', 'masked'),
                $change('caller_column', 'key:4', 'Dashboard', 'claims.members.email', 'masked', 'real'),
            ]);
            $this->forget();
            ChangeLogWatches::masking();
            DB::table('dm_setting')->where('name', 'mode')->update(['value' => '"on"']);
            ChangeLog::flush();
            $this->assertSame([
                ['field' => 'new_keys', 'id' => null, 'old' => 'real', 'new' => 'masked'],
                [
                    'field' => 'new_keys', 'id' => 'claims.members.phone',
                    'old'   => ['column' => 'claims.members.phone', 'values' => 'real'],
                    'new'   => ['column' => 'claims.members.phone', 'values' => 'masked'],
                ],
                ['field' => 'caller', 'id' => 'key:4', 'old' => ['caller' => 'Dashboard', 'values' => 'real'], 'new' => ['caller' => 'Dashboard', 'values' => 'masked']],
                [
                    'field' => 'caller_column', 'id' => 'key:4 claims.members.email',
                    'old'   => ['caller' => 'Dashboard', 'column' => 'claims.members.email', 'values' => 'masked'],
                    'new'   => ['caller' => 'Dashboard', 'column' => 'claims.members.email', 'values' => 'real'],
                ],
            ], $this->change()['changes']);

            // the first scan of an instance that nothing calls yet
            foreach (['"on"' => ['new_keys', 'caller'], '"preview"' => ['mode']] as $mode => $fields) {
                $this->maskingEffects([
                    $change('new_keys', null, null, null, 'real', 'masked'),
                    $change('caller', 'agent_as_admin:admins', 'AI signed in as an administrator', null, 'real', 'masked'),
                    $change('caller', 'key:4', 'Changed by someone at the same time', null, 'real', 'masked'),
                ]);
                DB::table('dm_setting')->whereIn('name', $names)->delete();
                $this->forget();
                $id = DB::table('dm_scan')->insertGetId(['triggered_by' => 'System', 'status' => 'running']);
                $input = new \Symfony\Component\Console\Input\ArgvInput(['artisan', 'df:masking', 'scan', "--scan-id=$id", '--no-interaction']);
                $output = new \Symfony\Component\Console\Output\NullOutput();
                event(new CommandStarting('df:masking', $input, $output));
                $set('first_scan_at', '"x"', '2026-03-01 10:00:05');
                $set('mode', $mode, '2026-03-01 10:00:05');
                event(new CommandFinished('df:masking', $input, $output, 0));
                $row = DB::table(ChangeLog::TABLE)->first();
                $this->assertSame($fields, $row ? array_column(json_decode($row->changes, true), 'field') : null);
            }
        } finally {
            DB::table('dm_setting')->whereIn('name', $names)->delete();
            foreach ($created as $table) {
                Schema::dropIfExists($table);
            }
        }
    }

    protected function maskingTables(): array
    {
        if (Schema::hasTable('dm_setting')) {
            return [];
        }
        $tables = [
            'dm_setting'     => fn(Blueprint $t) => [$t->string('name')->primary(), $t->text('value'), $t->dateTime('updated_at')->nullable()],
            'dm_admin_grant' => fn(Blueprint $t) => [$t->increments('id'), $t->integer('admin_id'), $t->dateTime('expires_at')->nullable()],
            'dm_role_access' => fn(Blueprint $t) => [$t->integer('role_id'), $t->boolean('enabled'), $t->string('scope'), $t->boolean('enforce')->default(false)],
            'dm_column'      => fn(Blueprint $t) => [
                $t->increments('id'), $t->integer('service_id'), $t->string('table_name'), $t->string('column_name'),
                $t->string('mask_format')->nullable(),
            ],
            'dm_mask_format' => fn(Blueprint $t) => [$t->string('class'), $t->string('format')],
            'dm_rule'        => fn(Blueprint $t) => [$t->increments('id'), $t->string('match'), $t->string('pattern'), $t->string('class')],
            'dm_scan'        => fn(Blueprint $t) => [
                $t->increments('id'), $t->string('triggered_by')->nullable(), $t->string('status'), $t->integer('pid')->nullable(),
                $t->integer('triggered_by_id')->nullable(),
            ],
            'dm_activity'    => fn(Blueprint $t) => [
                $t->increments('id'), $t->dateTime('created_at'), $t->string('actor'), $t->integer('actor_id')->nullable(),
                $t->string('kind'), $t->text('text'), $t->string('target')->nullable(), $t->text('meta')->nullable(),
            ],
        ];
        foreach ($tables as $name => $columns) {
            Schema::create($name, function (Blueprint $t) use ($columns) {
                $columns($t);
            });
        }

        return array_keys($tables);
    }

    public function testChangedWithAKey()
    {
        $id = $this->create('app', ['name' => static::PREFIX . ' robot', 'type' => 0, 'is_active' => true]);
        $cors = $this->create('cors', ['path' => static::PREFIX . '/*', 'origin' => '*', 'header' => '*', 'method' => ['GET'], 'max_age' => 0]);
        $this->forget();
        Session::flush();
        Session::put('app.id', $id);
        $this->service->handleRequest(
            (new \DreamFactory\Core\Testing\TestServiceRequest(Verbs::PATCH))->setContent(['max_age' => 5]), "cors/$cors"
        );
        $row = DB::table(ChangeLog::TABLE)->first();
        $this->assertSame([null, null, static::PREFIX . ' robot'], [$row->actor_id, $row->actor, $row->via]);

        // the key of the interface itself says nothing about a person's change
        $this->forget();
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'is_sys_admin' => true]);
        Session::put('app.id', AppModel::whereName('admin')->value('id'));
        $this->send(Verbs::PATCH, "cors/$cors", ['max_age' => 6]);
        $this->assertNotSame('admin', $this->change()['via']);
    }

    public function testChangedFromTheCommandLine()
    {
        Session::flush();
        RoleModel::create(['name' => static::PREFIX . ' cli', 'is_active' => true]);
        event(new CommandFinished(
            'x', new \Symfony\Component\Console\Input\ArrayInput([]), new \Symfony\Component\Console\Output\NullOutput(), 0
        ));
        $row = DB::table(ChangeLog::TABLE)->first();
        $this->assertSame([null, null, 'console', 'created'], [$row->actor_id, $row->actor, $row->via, $row->action]);
    }

    /** A worker runs many jobs in one process; each change belongs to whoever is behind the job. */
    public function testTheNextPersonInOneProcess()
    {
        $id = $this->create('admin', ['name' => 'Second Person', 'email' => static::PREFIX . '@example.test', 'is_active' => true]);
        $second = ['id' => $id, 'name' => 'Second Person', 'is_sys_admin' => true];
        $this->forget();
        try {
            DB::transaction(function () {
                RoleModel::create(['name' => static::PREFIX . ' undone', 'is_active' => true]);
                throw new \RuntimeException('undo');
            });
        } catch (\RuntimeException $e) {
            // nothing is left to store
        }
        ChangeLog::flush();
        Session::setUserInfo($second);
        RoleModel::create(['name' => static::PREFIX . ' second', 'is_active' => true]);
        ChangeLog::flush();
        $this->assertSame([$id, 'Second Person'], [$this->change()['actor_id'], $this->change()['actor']]);

        // compared at the end, but started by the first person
        $this->forget();
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'is_sys_admin' => true]);
        $value = 'a';
        ChangeLog::watch('test', function () use (&$value) {
            return $value;
        }, fn($old, $new) => ChangeLog::record('test', 1, 'x', ChangeLog::CHANGED, [['field' => 'x', 'old' => $old, 'new' => $new]]));
        $value = 'b';
        Session::setUserInfo($second);
        ChangeLog::flush();
        $this->assertSame([1, 'Alex Admin'], [$this->change()['actor_id'], $this->change()['actor']]);
    }

    /** A class may be used for the first time while events are muted; later changes are recorded all the same. */
    public function testModelFirstUsedWithoutEvents()
    {
        Model::clearBootedModels();
        RoleModel::withoutEvents(fn() => RoleModel::create(['name' => static::PREFIX . ' muted', 'is_active' => true]));
        $role = RoleModel::create(['name' => static::PREFIX . ' heard', 'is_active' => true]);
        ChangeLog::flush();
        $this->assertSame(['created', $role->id], [$this->change()['action'], $this->change()['record_id']]);
        $this->forget();
        $role->update(['is_active' => false]);
        ChangeLog::flush();
        $this->assertSame([['field' => 'is_active', 'old' => true, 'new' => false]], $this->change()['changes']);
    }

    /** What an installation puts in is no change. The log starts with the first administrator. */
    public function testRecordsOfAnInstallation()
    {
        $administrators = DB::table('user')->where('is_sys_admin', true)->pluck('id')->all();
        DB::table('user')->whereIn('id', $administrators)->update(['is_sys_admin' => false]);
        Session::flush();
        ChangeLog::reset();
        try {
            RoleModel::create(['name' => static::PREFIX . ' built in', 'is_active' => true]);
            ServiceModel::create([
                'name'   => static::PREFIX . '_db', 'type' => 'mysql', 'is_active' => true,
                'config' => ['host' => 'db.example.test', 'database' => 'claims', 'username' => 'x', 'password' => 'x'],
            ]);
            $first = UserModel::create(['name' => 'Alex Admin', 'email' => static::PREFIX . '@example.test', 'is_active' => true]);
            $first->is_sys_admin = true;
            $first->save();
            RoleModel::create(['name' => static::PREFIX . ' later', 'is_active' => true]);
            ChangeLog::flush();
        } finally {
            DB::table('user')->whereIn('id', $administrators)->update(['is_sys_admin' => true]);
        }
        $rows = DB::table(ChangeLog::TABLE)->orderBy('id')->get(['record_type', 'record_name', 'action'])->map(fn($r) => array_values((array)$r));
        $this->assertSame([['admin', 'Alex Admin', 'created'], ['role', static::PREFIX . ' later', 'created']], $rows->all());
    }

    /** An HTTP request stores its changes before the answer is sent. */
    public function testStoredWhenTheRequestIsHandled()
    {
        RoleModel::create(['name' => static::PREFIX . ' http', 'is_active' => true]);
        $this->assertSame(0, DB::table(ChangeLog::TABLE)->count());
        event(new RequestHandled(request(), response('')));
        $this->assertSame(static::PREFIX . ' http', $this->change()['name']);
    }

    /** A single sign-on assigns roles anew each time; middleware does it once, after an administrator was created. */
    public function testRolesGivenOutsideOfASystemCall()
    {
        $role = $this->create('role', ['name' => static::PREFIX . ' role', 'is_active' => true]);
        $key = $this->create('app', ['name' => static::PREFIX . ' key', 'type' => 0, 'is_active' => true]);
        $user = $this->create('user', ['name' => 'Ann Lee', 'email' => static::PREFIX . '@example.test', 'is_active' => true]);
        $this->forget();
        $http = new \ReflectionProperty($this->app, 'isRunningInConsole');
        $http->setValue($this->app, false);
        $assign = function () use ($user, $key, $role) {
            $row = \DreamFactory\Core\Models\UserAppRole::create(['user_id' => $user, 'app_id' => $key, 'role_id' => $role]);
            event(new RequestHandled(request(), response('')));

            return $row;
        };
        $row = $assign();
        $this->assertSame([], $this->changes());
        DB::table('user_to_app_to_role')->where('id', $row->id)->delete();

        ChangeLog::finished(ChangeLog::started(Verbs::POST, 'admin'));
        $assign();
        $this->assertSame(static::PREFIX . ' role', $this->line($this->change(), 'app_role')['new']['role']);
    }

    public function testCustomRecordsAreNotRecorded()
    {
        $this->send(Verbs::POST, 'custom', [static::$wrapper => [['name' => static::PREFIX, 'value' => 'x']]]);
        $this->send(Verbs::DELETE, 'custom/' . static::PREFIX);
        $this->assertSame([], $this->changes());
    }

    public function testCreatedAndRemovedInOneRequestIsNoChange()
    {
        $role = RoleModel::create(['name' => static::PREFIX . ' short', 'is_active' => true]);
        $role->delete();
        ChangeLog::flush();
        $this->assertSame([], $this->changes());
    }

    public function testRecordForOtherPackages()
    {
        ChangeLog::record('masking', 'claims.members.email', 'claims.members.email', ChangeLog::CHANGED, [
            ['field' => 'class', 'old' => null, 'new' => 'email'],
            ['field' => 'token', 'old' => 'Mark-a', 'new' => 'Mark-b'],
            ['field' => 'note', 'old' => null, 'new' => 'Mark-c', 'secret' => true],
            ['field' => 'same', 'old' => 1, 'new' => 1],
            ['field' => 'rule', 'id' => 7, 'old' => null, 'new' => ['pattern' => 'x*']],
        ]);
        ChangeLog::record('Not a type', 1, 'x', ChangeLog::CHANGED, [['field' => 'a', 'old' => 1, 'new' => 2]]);
        ChangeLog::record('masking', 1, 'x', 'renamed', [['field' => 'a', 'old' => 1, 'new' => 2]]);
        ChangeLog::flush();
        $this->assertSame([
            ['field' => 'class', 'old' => null, 'new' => 'email'],
            ['field' => 'token', 'secret' => true],
            ['field' => 'note', 'secret' => true],
            ['field' => 'rule', 'id' => 7, 'old' => null, 'new' => ['pattern' => 'x*']],
        ], $this->change()['changes']);
    }

    /** New code on a database that was not migrated yet, and a log that cannot be written. */
    public function testAChangeWorksWithoutTheTable()
    {
        Schema::rename(ChangeLog::TABLE, 'change_log_away');
        try {
            $id = $this->create('role', ['name' => static::PREFIX . ' role', 'is_active' => true]);
            $this->assertGreaterThan(0, $id);
            $this->assertSame(404, $this->makeRequest(Verbs::GET, static::RESOURCE)->getStatusCode());
        } finally {
            Schema::rename('change_log_away', ChangeLog::TABLE);
        }
    }

    public function testSwitchedOff()
    {
        config(['df-change-log.enabled' => false]);
        $this->create('role', ['name' => static::PREFIX . ' role', 'is_active' => true]);
        $this->mysqlService();
        $this->assertSame([], $this->changes());
    }

    protected function insert(array $rows): array
    {
        $ids = [];
        foreach ($rows as $i => $row) {
            $ids[] = DB::table(ChangeLog::TABLE)->insertGetId($row + [
                    'batch'       => "batch-$i", 'at' => '2026-03-01 10:00:00', 'actor_id' => 1, 'actor' => 'Alex Admin', 'record_type' => 'role',
                    'record_id'   => (string)$i, 'record_name' => "r$i", 'action' => 'changed', 'changes' => '[]',
                ]);
        }

        return $ids;
    }

    public function testPagesByIdWithoutGapsOrRepeats()
    {
        $ids = $this->insert(array_fill(0, 7, []));
        $seen = [];
        $before = null;
        $pages = 0;
        do {
            $page = $this->send(Verbs::GET, static::RESOURCE, null, ['limit' => 3] + ($before ? ['before' => $before] : []));
            $seen = array_merge($seen, array_column($page[static::$wrapper], 'id'));
            $before = $page['meta']['next_before'];
            // newer rows do not move what comes next
            $this->insert(['new' . $pages => []]);
        } while ($before !== null && ++$pages < 10);
        $this->assertSame(array_reverse($ids), $seen);
        $this->assertSame('2026-03-01 10:00:00', $page['meta']['since']);
        $this->assertSame([], $this->changes(['before' => min($ids)]));
    }

    public function testRowsOfOneBatchAndRecordAreOneEntry()
    {
        $same = ['batch' => 'same', 'record_id' => '7'];
        $ids = $this->insert([
            ['record_id' => '1'],
            $same + ['action' => 'created', 'changes' => '[{"field":"name","old":null,"new":"a"},{"field":"rate","old":null,"new":1}]'],
            $same + ['changes' => '[{"field":"name","old":"a","new":"b"}]'],
        ]);
        $page = $this->send(Verbs::GET, static::RESOURCE, null, ['limit' => 1]);
        $this->assertCount(1, $page[static::$wrapper]);
        $entry = $page[static::$wrapper][0];
        $this->assertSame([$ids[2], 'created'], [$entry['id'], $entry['action']]);
        $this->assertSame([['field' => 'name', 'old' => null, 'new' => 'b'], ['field' => 'rate', 'old' => null, 'new' => 1]], $entry['changes']);
        $rest = $this->changes(['limit' => 5, 'before' => $page['meta']['next_before']]);
        $this->assertNotContains(7, array_column($rest, 'record_id'));
        $this->assertContains($ids[0], array_column($rest, 'id'));
    }

    public function testFilters()
    {
        [$a, $b, $c] = $this->insert([
            ['at' => '2026-03-01 10:00:00', 'record_type' => 'role', 'record_id' => '7'],
            ['at' => '2026-03-02 10:00:00', 'record_type' => 'key', 'record_id' => '7', 'actor_id' => 2],
            ['at' => '2026-03-03 10:00:00', 'record_type' => 'script', 'record_id' => 'db.get', 'action' => 'deleted'],
        ]);
        $ids = fn(array $query) => array_column($this->changes($query), 'id');
        $this->assertSame([$c, $b, $a], $ids([]));
        $this->assertSame([$b, $a], $ids(['type' => 'role, key']));
        $this->assertSame([$a], $ids(['type' => 'role', 'record_id' => 7]));
        $this->assertSame([$c], $ids(['type' => 'script', 'record_id' => 'db.get']));
        $this->assertSame([$b], $ids(['actor_id' => 2]));
        $this->assertSame([$c], $ids(['action' => 'deleted']));
        $this->assertSame([$c, $b], $ids(['since' => '2026-03-02 10:00:00']));
        $this->assertSame([$c, $b], $ids(['since' => '2026-03-02T12:00:00+02:00']));
        $this->assertSame([$b, $a], $ids(['until' => '2026-03-02 10:00:00']));
        $this->assertSame([$b], $ids(['since' => '2026-03-02', 'until' => '2026-03-03']));
        $this->assertSame([7, 7, 'db.get'], array_reverse(array_column($this->changes(), 'record_id')));
    }

    public function testUnusableParametersAreRefused()
    {
        foreach ([
            ['limit' => '0'], ['limit' => 'x'], ['before' => '-1'], ['actor_id' => 'x'], ['actor_id' => '99999999999'], ['since' => 'yesterday'],
            ['until' => '2026-13-45'], ['action' => 'renamed'], ['type' => 'role;key'], ['record_id' => 7],
            ['record_id' => 7, 'type' => 'role,key'], ['type' => ['role']],
        ] as $query) {
            $rs = $this->makeRequest(Verbs::GET, static::RESOURCE, $query);
            $this->assertSame(400, $rs->getStatusCode(), json_encode($query));
        }
        $this->assertSame(404, $this->makeRequest(Verbs::GET, static::RESOURCE . '/7')->getStatusCode());
        foreach ([Verbs::POST, Verbs::PATCH, Verbs::DELETE] as $verb) {
            $rs = $this->makeRequest($verb, static::RESOURCE, [], ['x' => 1]);
            $this->assertGreaterThanOrEqual(400, $rs->getStatusCode());
        }
    }

    /** Admin accounts only: a role that grants the system service is not enough. */
    public function testAdministratorsOnly()
    {
        $this->insert([[]]);
        $grant = [['service' => 'system', 'component' => '*', 'verb_mask' => static::FULL_MASK]];
        Session::setUserInfo(['id' => 2, 'email' => 'user@test.com', 'is_sys_admin' => false]);
        Session::put('has_role', true);
        Session::put('role.services', $grant);
        $rs = $this->makeRequest(Verbs::GET, static::RESOURCE);
        $this->assertSame(403, $rs->getStatusCode());
        $this->assertArrayNotHasKey(static::$wrapper, (array)$rs->getContent());

        // a restricted admin: AccessCheck decides, and an administrator account it is
        Session::setUserInfo(['id' => 3, 'email' => 'restricted@test.com', 'is_sys_admin' => true]);
        $this->assertCount(1, $this->changes());
    }

    public function testPrune()
    {
        $this->insert([['at' => gmdate('Y-m-d H:i:s', time() - 401 * 86400)], ['at' => gmdate('Y-m-d H:i:s', time() - 399 * 86400)]]);
        config(['df-change-log.retention_days' => 0]);
        $this->assertSame(0, Artisan::call('df:change-log-prune'));
        $this->assertSame(2, DB::table(ChangeLog::TABLE)->count());
        config(['df-change-log.retention_days' => 400]);
        $this->assertSame(0, Artisan::call('df:change-log-prune'));
        $this->assertSame(1, DB::table(ChangeLog::TABLE)->count());
        $this->assertSame(1, Artisan::call('df:change-log-prune', ['--days' => 'x']));

        $commands = array_map(fn($e) => (string)$e->command, app(\Illuminate\Console\Scheduling\Schedule::class)->events());
        $this->assertCount(1, array_filter($commands, fn($c) => str_contains($c, 'df:change-log-prune')));
    }

    /** One insert per request, and nothing else for a change that only model events report. */
    public function testCostOfAChange()
    {
        $id = $this->create('role', ['name' => static::PREFIX . ' role', 'description' => 'a', 'is_active' => true]);
        $count = function (bool $enabled, string $description) use ($id): int {
            config(['df-change-log.enabled' => $enabled]);
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->send(Verbs::PATCH, "role/$id", ['description' => $description]);
            DB::disableQueryLog();

            // the alerts package reads its rules now and then, not with every change
            return count(array_filter(DB::getQueryLog(), fn($entry) => !str_contains($entry['query'], 'alert_')));
        };
        $count(true, 'b'); // warm up
        $this->assertSame($count(false, 'c') + 1, $count(true, 'd'));
        $this->assertSame($count(false, 'd'), $count(true, 'd'), 'nothing changed');
    }

    public function testMeaningsOfColumnsAreListedWithTheirText()
    {
        if (!Schema::hasTable('semantic_entry')) {
            $this->markTestSkipped('needs the semantic catalog');
        }
        $service = $this->create('service', ['name' => static::PREFIX . '_words', 'label' => 'Words', 'type' => 'sqlite', 'is_active' => true, 'config' => ['database' => ':memory:']]);
        $path = 'semantic/' . static::PREFIX . '_words';
        $this->forget();
        $id = $this->create($path, ['kind' => 'term', 'name' => 'Open claim', 'description' => 'For the team', 'definition' => ['meaning' => 'Not paid yet']]);
        ChangeLog::flush();
        $made = $this->change();
        $this->assertSame(['meaning', $id, 'Open claim', 'created', 'api', (string)$service], [$made['type'], (int)$made['record_id'], $made['name'], $made['action'], $made['parent_type'], (string)$made['parent_id']]);
        $this->assertSame([null, 'Not paid yet'], [$this->line($made, 'definition.meaning')['old'], $this->line($made, 'definition.meaning')['new']]);
        $this->assertSame('For the team', $this->line($made, 'description')['new']);
        $this->assertSame(static::PREFIX . '_words', $this->line($made, 'service_id')['new_name']);

        $this->forget();
        $this->send(Verbs::POST, "$path/$id/approve");
        ChangeLog::flush();
        $this->assertSame([['field' => 'status', 'old' => 'draft', 'new' => 'approved']], $this->change()['changes']);

        $this->forget();
        $this->send(Verbs::PATCH, "$path/$id", ['definition' => ['meaning' => 'Not decided yet', 'synonyms' => ['pending']]]);
        ChangeLog::flush();
        $edited = $this->change();
        $this->assertSame(['changed', 'Not paid yet', 'Not decided yet'], [$edited['action'], $this->line($edited, 'definition.meaning')['old'], $this->line($edited, 'definition.meaning')['new']]);
        $this->assertSame(['pending'], $this->line($edited, 'definition.synonyms')['new']);
        $this->assertSame(['approved', 'draft'], [$this->line($edited, 'status')['old'], $this->line($edited, 'status')['new']]);

        $this->forget();
        $this->send(Verbs::DELETE, "$path/$id");
        ChangeLog::flush();
        $gone = $this->changes(['undo' => 'true'])[0];
        $this->assertSame(['deleted', 'Not decided yet', null], [$gone['action'], $this->line($gone, 'definition.meaning')['old'], $this->line($gone, 'definition.meaning')['new']]);
        $this->assertSame(['possible' => false, 'reason' => 'not_kept'], $gone['undo']);

        // Those that go with their API
        $this->create($path, ['kind' => 'note', 'name' => 'Test rows', 'definition' => ['text' => 'Skip them']]);
        ChangeLog::flush();
        $this->forget();
        $this->send(Verbs::DELETE, "service/$service");
        ChangeLog::flush();
        $gone = array_column($this->changes(), 'action', 'type');
        $this->assertSame(['deleted', 'deleted'], [$gone['api'] ?? null, $gone['meaning'] ?? null]);
    }
}
