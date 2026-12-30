<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\KeyLinks;
use DreamFactory\Core\System\Components\ReceiverPage;
use DreamFactory\Core\Utility\OwnAddress;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/KeyPageRecords.php';

/** What the page of a key link shows besides the key. */
class ReceiverPageTest extends KeyPageRecords
{
    const PREFIX = 'receiverpage';

    const MIGRATION = __DIR__ . '/../database/migrations/2026_12_29_000003_add_show_to_app_key_link_table.php';

    private function link(array $show = ['rows', 'file']): string
    {
        $link = $this->send(Verbs::POST, 'key_link', ['app_id' => $this->appId, 'show' => $show]);
        $this->assertSame(201, $this->status, json_encode($link));

        return $link['token'];
    }

    public function testRowsLimitsAndTheFile()
    {
        $this->line($this->db, '_table/note/*', 1);
        $this->line($this->db, '_table/inbox/*', 2);
        $this->line($this->db, '_table/secret/*', 0);
        if (Schema::hasTable('limits')) {
            $limit = $this->send(Verbs::POST, 'limit', ['resource' => [['name' => static::PREFIX, 'type' => 'instance.role', 'role_id' => $this->roleId, 'rate' => 60, 'period' => 'minute', 'is_active' => true]]]);
            $this->assertLessThan(300, $this->status, json_encode($limit));
        }
        $this->reach(static fn(string $path) => ['body' => json_encode(['resource' => [['id' => 1, 'path' => $path, 'more' => (object)[]], ['id' => 2], ['id' => 3], ['id' => 4]]])]);
        $answer = $this->open($this->link());
        $this->assertSame(200, $this->status, json_encode($answer));
        $this->assertSame($this->key, $answer['api_key']);
        $this->assertSame(['claim', 'note', 'inbox'], array_column($answer['tables'], 'table'));
        $this->assertSame(['rc', 'r', 'c'], array_column($answer['tables'], 'can'));
        $this->assertSame([null, null, 'not_read'], array_column($answer['tables'], 'rows_why'));
        $this->assertSame([3, 'db/_table/claim?limit=3'], [count($answer['tables'][0]['rows']), $answer['tables'][0]['rows'][0]['path']]);
        $this->assertStringEndsWith('/v2/db/_table/claim', $answer['tables'][0]['address']);
        $this->assertSame([$this->key, $this->key], array_column($this->calls, 1), 'the rows are what the key gets');
        if (Schema::hasTable('limits')) {
            $this->assertSame([['calls' => 60, 'per' => 'minute']], $answer['limits']);
            DB::table('limits')->where('name', static::PREFIX)->delete();
        }

        $file = $answer['openapi'];
        $this->assertStringStartsWith('3.', $file['openapi']);
        $paths = json_encode($file, JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('_table/claim', $paths);
        $this->assertStringNotContainsString('secret', $paths);
        $this->assertStringNotContainsString($this->key, $paths);
        foreach ($file['paths'] as $path => $calls) {
            if (str_contains($path, 'note')) {
                $this->assertSame([], array_values(array_diff(array_keys($calls), ['get', 'parameters'])), $path);
            }
        }
    }

    /** Fetching rows counts as calls of the key: where it has only a few, they are left to the receiver. */
    public function testAKeyWithFewCalls()
    {
        if (!Schema::hasTable('limits')) {
            $this->markTestSkipped('df-limits is not installed.');
        }
        $this->reach(static fn() => ['body' => '{"resource":[]}']);
        $row = ['type' => 'instance.role', 'name' => static::PREFIX, 'period' => 86400, 'is_active' => true, 'key_text' => static::PREFIX];
        $why = function (array $limit) use ($row) {
            DB::table('limits')->insert($limit + $row);
            $answer = $this->open($this->link(['rows']));
            DB::table('limits')->where('name', static::PREFIX)->delete();
            $this->assertSame($this->key, $answer['api_key']);

            return $answer['tables'][0]['rows_why'];
        };
        $this->assertSame('limited', $why(['role_id' => $this->roleId, 'rate' => 9]));
        $this->assertSame('limited', $why(['type' => 'instance', 'rate' => 9]));
        $this->assertCount(0, $this->calls);
        $this->assertNull($why(['role_id' => $this->roleId, 'rate' => 10]));
        $this->assertNull($why(['role_id' => $this->roleId, 'rate' => 9, 'is_active' => false]));
        $this->reach(static fn() => ['status' => 429, 'body' => '{}']);
        $this->assertSame('limited', $why(['role_id' => $this->roleId, 'rate' => 10]));
    }

    public function testOnlyWhatWasChosen()
    {
        $this->reach(static fn() => ['body' => '{"resource":[]}']);
        $answer = $this->open($this->link(['rows']));
        $this->assertArrayNotHasKey('openapi', $answer);
        $this->assertSame([[]], array_column($answer['tables'], 'rows'));
        $answer = $this->open($this->link(['file']));
        $this->assertSame([null], array_column($answer['tables'], 'rows'));
        $this->assertCount(1, $this->calls);
        $this->assertSame(['name', 'api_key', 'active', 'can', 'made_by', 'expires_at'], array_keys($this->open($this->link([]))), 'nothing chosen: the answer as before');
    }

    /** A database that hangs takes two seconds at most, however many tables there are, and the key is told. */
    public function testASlowDatabase()
    {
        $this->line($this->db, '_table/note/*', 1);
        $this->line($this->db, '_table/visit/*', 1);
        $this->reach(static function (string $path, float $timeout) {
            usleep((int)($timeout * 1000000));
            throw new \RuntimeException('no answer in time');
        });
        $token = $this->link(['rows']);
        $at = microtime(true);
        $answer = $this->open($token);
        $this->assertLessThan(3, microtime(true) - $at);
        $this->assertSame([200, $this->key], [$this->status, $answer['api_key']]);
        $this->assertSame(['slow', 'slow', 'slow'], array_column($answer['tables'], 'rows_why'));
        $this->assertCount(1, $this->calls);
        $this->open($token);
        $this->assertSame(410, $this->status);
    }

    public function testWhateverFailsTheKeyIsTold()
    {
        $this->reach(static fn() => ['status' => 500, 'body' => '{"error":{"message":"SQLSTATE of somewhere"}}']);
        $answer = $this->open($this->link());
        $this->assertSame([$this->key, ['failed']], [$answer['api_key'], array_column($answer['tables'], 'rows_why')]);
        $this->assertStringNotContainsString('SQLSTATE', json_encode($answer));

        OwnAddress::reset();
        \Illuminate\Support\Facades\Cache::flush();
        OwnAddress::$http = static fn() => throw new \RuntimeException('cannot be reached');
        $answer = $this->open($this->link());
        $this->assertSame([$this->key, ['failed']], [$answer['api_key'], array_column($answer['tables'], 'rows_why')]);
    }

    public function testTablesByTheListTheServerKeeps()
    {
        DB::table('role_service_access')->where('role_id', $this->roleId)->delete();
        $this->line($this->db, '_table/*', 1);
        $this->line((int)DB::table('service')->where('name', 'files')->value('id'), '*', 1);
        $this->keep(['a', 'b', 'c', 'd', 'e']);
        $this->reach(static fn() => ['body' => '{"resource":[]}']);
        $answer = $this->open($this->link(['rows']));
        $this->assertSame([['a', 'b', 'c'], 3], [array_column($answer['tables'], 'table'), $answer['more_tables']]);
    }

    public function testTheMigrationBothWays()
    {
        $migration = include self::MIGRATION;
        $token = $this->link();
        $migration->up();
        $migration->down();
        $migration->down();
        $this->assertFalse(ReceiverPage::available());
        $this->assertSame([200, $this->key], [[$answer = $this->open($token), $this->status][1], $answer['api_key']]);
        $this->assertArrayNotHasKey('tables', $answer);
        $this->assertSame(404, $this->send(Verbs::POST, 'key_link', ['app_id' => $this->appId, 'show' => ['rows']])['error']['code']);
        $this->assertSame(['id', 'token', 'expires_at'], array_keys($this->send(Verbs::POST, 'key_link', ['app_id' => $this->appId])));
        $migration->up();
        $this->assertTrue(KeyLinks::storesShow());
    }
}
