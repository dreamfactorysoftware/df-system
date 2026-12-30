<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/** DELETE system/service/{id}?sample_file=true. */
class SampleFileTest extends \DreamFactory\Core\Testing\TestCase
{
    protected $serviceId = 'system';

    private string $folder;

    public function setUp(): void
    {
        parent::setUp();
        Session::setUserInfo(['id' => 1, 'email' => 'admin@test.com', 'is_sys_admin' => true]);
        $this->folder = sys_get_temp_dir() . '/df_sample_file_test';
        File::deleteDirectory($this->folder);
        mkdir($this->folder);
        config(['df.db.sqlite_storage' => $this->folder]);
        $this->cleanup();
    }

    public function tearDown(): void
    {
        $this->cleanup();
        File::deleteDirectory($this->folder);
        // Services close their connections when they go, and need the application for it.
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    private function cleanup(): void
    {
        DB::table('service')->where('name', 'like', 'sample_claims_9%')->orWhere('name', 'like', 'own_file_9%')->delete();
    }

    private function service(string $name, string $database, array $tables = ['members', 'claims']): int
    {
        $id = (int)DB::table('service')->insertGetId(['name' => $name, 'label' => $name, 'type' => 'sqlite', 'is_active' => true]);
        DB::table('sql_db_config')->insert(['service_id' => $id, 'connection' => json_encode(['database' => $database])]);
        $file = new \PDO('sqlite:' . $this->folder . '/' . $database);
        foreach ($tables as $table) {
            $file->exec("create table if not exists $table (id integer primary key)");
        }

        return $id;
    }

    private function remove(int $id, array $query = ['sample_file' => 'true']): array
    {
        $answer = $this->makeRequest(Verbs::DELETE, "service/$id", $query)->getContent();
        $this->assertFalse(DB::table('service')->where('id', $id)->exists());

        return $answer;
    }

    public function testTheFileOfTheSampleGoesWithIt()
    {
        $id = $this->service('sample_claims_91', 'sample_claims_91_abc1.sqlite');
        $answer = $this->remove($id);
        $this->assertSame([$id, ['deleted' => true, 'reason' => null]], [$answer['id'], $answer['sample_file']]);
        $this->assertSame([], File::files($this->folder));
    }

    public function testOnlyWhenAskedFor()
    {
        $answer = $this->remove($this->service('sample_claims_91', 'sample_claims_91_abc1.sqlite'), []);
        $this->assertArrayNotHasKey('sample_file', $answer);
        $this->assertCount(1, File::files($this->folder));
    }

    public function testOtherFilesStay()
    {
        $kept = fn(string $reason) => ['deleted' => false, 'reason' => $reason];
        $this->assertSame($kept('not_sample'), $this->remove($this->service('own_file_9', 'sample_claims_91_abc1.sqlite'))['sample_file']);
        $this->assertSame($kept('not_sample'), $this->remove($this->service('sample_claims_92', 'people.sqlite'))['sample_file']);
        $this->assertSame($kept('other_tables'), $this->remove($this->service('sample_claims_93', 'sample_claims_93_abc1.sqlite', ['members', 'notes']))['sample_file']);
        $id = $this->service('sample_claims_94', 'sample_claims_94_abc1.sqlite');
        $this->service('own_file_9b', 'sample_claims_94_abc1.sqlite');
        $this->assertSame($kept('in_use'), $this->remove($id)['sample_file']);
        $this->assertCount(4, File::files($this->folder));
    }
}
