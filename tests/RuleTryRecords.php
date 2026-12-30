<?php

use DreamFactory\Core\System\Components\RuleTries;
use DreamFactory\Core\System\Models\ServerSetting;
use DreamFactory\Core\Utility\OwnAddress;
use DreamFactory\Core\Utility\TestMark;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/RuleSheetRecords.php';

/** Records for the tests of the daily tries, and a server that answers the calls. */
trait RuleTryRecords
{
    use RuleSheetRecords;

    /** @var list<array{path: string, key: ?string, headers: array, timeout: float}> calls of the server to itself */
    private array $calls = [];

    private function begin(): void
    {
        $this->clear();
        $this->signIn();
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32)), 'df.access_status_codes' => 'standard']);
        ServerSetting::reset();
    }

    private function clear(): void
    {
        Carbon::setTestNow();
        OwnAddress::$http = null;
        OwnAddress::reset();
        foreach (['event_script' => 'name', 'service_event_map' => 'event', 'limits' => 'name', 'agents' => 'name', 'agent_activity_day' => 'service_name'] as $table => $name) {
            Schema::hasTable($table) && DB::table($table)->where($name, 'like', 'rsx_%')->delete();
        }
        DB::table('app')->where('name', 'like', 'agent:%')->delete();
        DB::table(RuleTries::RUNS)->delete();
        DB::table(RuleTries::TRIES)->delete();
        DB::table(ServerSetting::TABLE)->where('name', 'daily_tries')->delete();
        DB::table('system_custom')->where('name', 'ui_server_address')->delete();
        $this->forget();
    }

    private function end(): void
    {
        $this->clear();
        ServerSetting::reset();
        $this->leave();
    }

    /** @param callable $answer gets API, table and key, gives the status; null: the server does not reach itself */
    private function serve(?callable $answer): void
    {
        $this->calls = [];
        OwnAddress::reset();
        OwnAddress::$http = function (string $url, array $headers, float $timeout) use ($answer) {
            $path = substr($url, strpos($url, '/v2/') + 4);
            if ($answer === null) {
                throw new \RuntimeException('no way there');
            }
            if ($path === 'system/environment') {
                $sent = substr($headers[TraceId::HEADER], strlen(TestMark::TRACE));

                return ['status' => 200, 'headers' => [strtolower(TraceId::HEADER) => TestMark::TRACE . substr($sent, strrpos($sent, '-') + 1)], 'body' => ''];
            }
            $this->calls[] = ['path' => $path, 'key' => $headers['X-DreamFactory-API-Key'] ?? null, 'headers' => $headers, 'timeout' => $timeout];
            preg_match('~^([^/]+)/_table/([^/?]+)\?limit=1$~D', $path, $m) ?: $this->fail("not a read of one record: $path");

            return ['status' => $answer($m[1], rawurldecode($m[2]), $headers['X-DreamFactory-API-Key'] ?? null), 'headers' => [], 'body' => '{"resource":[{"name":"Anna"}]}'];
        };
    }

    private function zone(string $zone): void
    {
        DB::table('system_custom')->insert(['name' => 'ui_server_address', 'value' => json_encode(['origin' => 'https://df.example.org', 'timezone' => $zone]),
            'created_date' => now(), 'last_modified_date' => now()]);
    }
}
