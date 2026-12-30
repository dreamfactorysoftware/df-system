<?php

use DreamFactory\Core\Components\KeyOverlap;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\KeyLinks;
use DreamFactory\Core\System\Resources\KeyReplace;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/KeyPageRecords.php';

/** system/key_replace, and links to keys that are sent by mail. */
class KeyReplaceTest extends KeyPageRecords
{
    const PREFIX = 'keyreplace';

    private function replace(array $more = []): array
    {
        return $this->send(Verbs::POST, 'key_replace', $more + ['app_id' => $this->appId]);
    }

    private function stored(): array
    {
        return array_map(
            static fn(string $table) => DB::table($table)->orderBy('id')->get()->map(static fn($row) => (array)$row)->all(),
            ['app' => 'app', 'links' => KeyLinks::TABLE, 'overlap' => KeyOverlap::TABLE]
        );
    }

    public function testANewKeyThatOnlyItsReceiverSees()
    {
        $older = bin2hex(random_bytes(32));
        $this->send(Verbs::PATCH, "app/$this->appId", ['api_key' => $older], ['old_key_hours' => 24]);
        [$first, $this->key] = [$this->key, $older];
        $this->assertSame([$this->appId, $this->appId], [App::getAppIdByApiKey($first), App::getAppIdByApiKey($this->key)]);
        DB::table('app')->where('id', $this->appId)->update(['is_active' => false]);
        DB::table(ChangeLog::TABLE)->delete();

        $answer = $this->replace(['valid_for' => '7d', 'change_note' => 'It was in a chat']);
        $this->assertSame(200, $this->status, json_encode($answer));
        $this->assertSame('no-store', $this->headers['Cache-Control']);
        $this->assertSame(['app_id', 'name', 'old_key_ended', 'is_active', 'link', 'mailed', 'not_mailed', 'change_id'], array_keys($answer));
        $this->assertSame([[], [], true, true], [$answer['mailed'], $answer['not_mailed'], $answer['old_key_ended'], $answer['is_active']]);
        $key = DB::table('app')->where('id', $this->appId)->value('api_key');
        $this->assertNotSame($this->key, $key);
        $this->assertStringNotContainsString($key, json_encode($answer));
        $this->assertSame([null, null, $this->appId], array_map(static fn($k) => App::getAppIdByApiKey($k) ?: null, [$first, $this->key, $key]));
        $this->assertSame(1, (int)DB::table('app')->where('id', $this->appId)->value('is_active'));

        $log = DB::table(ChangeLog::TABLE)->get();
        $this->assertSame([[$answer['change_id']], ['It was in a chat']], [$log->pluck('action_id')->unique()->values()->all(), $log->pluck('note')->unique()->filter()->values()->all()]);
        $this->assertStringNotContainsString($key, json_encode($log));
        $this->assertStringNotContainsString($answer['link']['token'], json_encode($log));

        $opened = $this->open($answer['link']['token']);
        $this->assertSame([200, $key], [$this->status, $opened['api_key']]);
        $this->assertArrayNotHasKey('tables', $opened);
    }

    /** A key that was only just made is replaced by another one, too. */
    public function testAKeyThatIsNew()
    {
        for ($n = 0; $n < 2; $n++) {
            DB::table('app')->where('id', $this->appId)->update(['api_key' => $old = App::generateApiKey(static::PREFIX . '_app')]);
            Cache::flush();
            $this->assertSame($this->appId, App::getAppIdByApiKey($old));
            $this->replace();
            $this->assertSame(200, $this->status);
            $this->assertNotSame($old, DB::table('app')->where('id', $this->appId)->value('api_key'));
            $this->assertEmpty(App::getAppIdByApiKey($old));
        }
    }

    /** It breaks after each write in turn: the old key goes on working, and there is no new one. */
    public function testWhereverItBreaksTheOldKeyGoesOn()
    {
        $older = bin2hex(random_bytes(32));
        $this->send(Verbs::PATCH, "app/$this->appId", ['api_key' => $older], ['old_key_hours' => 24]);
        $keys = [$this->key, $older];
        $left = 0;
        $last = '';
        DB::listen(static function (QueryExecuted $query) use (&$left, $keys, &$last) {
            if ($left > 0 && preg_match('/^\s*(insert|update|delete)/i', $query->sql) && !preg_match('/cache|system_change_log|alert_log|app_old_key/i', $query->sql) && --$left === 0) {
                $last = $query->sql;
                array_map([App::class, 'getAppIdByApiKey'], $keys);
                throw new \RuntimeException('It broke here.');
            }
        });
        $before = $this->stored();
        for ($n = 1; $n < 40; $n++) {
            $left = $n;
            $answer = $this->replace();
            $broke = $left === 0;
            $left = 0;
            if (!$broke) {
                break;
            }
            $this->assertGreaterThanOrEqual(400, $this->status, "write $n: $last");
            $this->assertEquals($before, $this->stored(), "write $n");
            $this->assertSame([$this->appId, $this->appId], array_map([App::class, 'getAppIdByApiKey'], $keys), "write $n");
            $this->assertStringNotContainsString('token', json_encode($answer));
        }
        $this->assertGreaterThan(2, $n);
        $this->assertSame(200, $this->status, json_encode($answer));
        $this->assertSame([0, 0], array_map(static fn($k) => (int)App::getAppIdByApiKey($k), $keys));
    }

    public function testWhatIsNotReplaced()
    {
        $before = $this->stored();
        foreach ([[['app_id' => 'x'], 400], [['app_id' => 99999999], 404], [['valid_for' => '30d'], 400], [['mail_to' => 'x'], 400], [['mail_to' => [99999999]], 404], [['show' => ['all']], 400]] as [$more, $status]) {
            $this->assertNotEmpty($this->replace($more)['error']['context']['code'], json_encode($more));
            $this->assertSame($status, $this->status, json_encode($more));
        }
        $agent = App::create(['name' => 'agent:991', 'api_key' => bin2hex(random_bytes(32)), 'is_active' => true, 'type' => 0, 'role_id' => $this->roleId])->id;
        $this->assertSame([409, 'agent'], [$this->replace(['app_id' => $agent])['error']['code'], $this->replace(['app_id' => $agent])['error']['context']['code']]);
        DB::table('app')->where('id', $agent)->delete();
        $this->send(Verbs::PATCH, 'server_setting/key_links', ['value' => 'off']);
        $this->assertSame('links_off', $this->replace()['error']['context']['code']);
        $this->send(Verbs::DELETE, 'server_setting/key_links');
        DB::table('role')->where('id', $this->roleId)->update(['is_active' => false]);
        $this->assertSame('role_off', $this->replace()['error']['context']['code']);
        $this->assertSame(409, $this->status);
        $this->assertEquals($before, $this->stored());
    }

    public function testARestrictedAdministrator()
    {
        $before = $this->stored();
        foreach ([['key_replace/*' => 31, 'app/*' => 1], ['key_replace/*' => 31, "app/$this->appId" => 8]] as $access) {
            $this->signIn($access);
            $this->replace();
            $this->assertSame(403, $this->status, json_encode($access));
        }
        $person = $this->contact('Kim');
        $this->signIn(['key_replace/*' => 31, 'app/*' => 31]);
        $this->replace(['mail_to' => [$person]]);
        $this->assertSame(403, $this->status, 'contacts');
        $this->assertEquals($before, $this->stored());
        $this->replace();
        $this->assertSame(200, $this->status);
        \DreamFactory\Core\Utility\Session::setUserInfo(['id' => 1, 'email' => 'admin@test.com', 'is_sys_admin' => false]);
        $this->replace();
        $this->assertSame(403, $this->status);
    }

    public function testALinkByMail()
    {
        $this->mailService();
        [$kim, $lee, $nobody] = [$this->contact('Kim'), $this->contact('Lee'), $this->contact('Without', null)];
        $answer = $this->replace(['mail_to' => [$kim, $lee, $nobody, $kim]]);
        $this->assertSame([200, [$kim, $lee], [$nobody]], [$this->status, $answer['mailed'], $answer['not_mailed']], json_encode($answer));
        $key = DB::table('app')->where('id', $this->appId)->value('api_key');
        $messages = $this->messages();
        $this->assertCount(2, $messages);
        foreach ($messages as $message) {
            $this->assertStringContainsString('https://df.example.org', $message);
            $this->assertStringContainsString("/key/{$answer['link']['token']}", $message);
            $this->assertStringContainsString(static::PREFIX . '_app', $message);
            foreach ([$key, $this->key, substr($key, 0, 12), hash('sha256', $key)] as $secret) {
                $this->assertStringNotContainsString($secret, $message);
            }
            $this->assertSame(1, (int)str_contains($message, 'kim@') + (int)str_contains($message, 'lee@'), 'nobody sees who else got it');
        }

        // a server that does not take it: the key is replaced and the link can be copied
        touch("$this->mail/refuse");
        $answer = $this->replace(['mail_to' => [$kim]]);
        $this->assertSame([200, [], [$kim]], [$this->status, $answer['mailed'], $answer['not_mailed']]);
        $this->assertSame(200, [$this->open($answer['link']['token']), $this->status][1]);
    }

    public function testALinkThatIsThereByMail()
    {
        $this->mailService();
        $kim = $this->contact('Kim');
        $link = $this->send(Verbs::POST, 'key_link', ['app_id' => $this->appId]);
        $other = $this->send(Verbs::POST, 'key_link', ['app_id' => $this->appId]);
        $this->assertArrayNotHasKey('mailed', $link);
        $mail = fn(string $token, $to) => $this->send(Verbs::POST, "key_link/{$link['id']}/mail", ['token' => $token, 'mail_to' => $to]);

        $this->assertSame('other_link', $mail($other['token'], [$kim])['error']['context']['code']);
        $this->assertSame(409, $this->status);
        $this->assertGreaterThanOrEqual(400, $mail('x', [$kim])['error']['code']);
        $this->assertSame(400, $mail($link['token'], [])['error']['code']);
        $this->assertSame([], $this->messages(), 'nothing is sent with a token that does not fit');

        $this->assertSame([[$kim], []], array_values(array_intersect_key($mail($link['token'], [$kim]), ['mailed' => 1, 'not_mailed' => 1])));
        $this->assertCount(1, $this->messages());
        $this->assertStringNotContainsString($this->key, $this->messages()[0]);
        $this->open($link['token']);
        $mail($link['token'], [$kim]);
        $this->assertSame(410, $this->status);
        $this->assertCount(1, $this->messages());

        $made = $this->send(Verbs::POST, 'key_link', ['app_id' => $this->appId, 'mail_to' => [$kim]]);
        $this->assertSame([201, [$kim], []], [$this->status, $made['mailed'], $made['not_mailed']]);
    }

    public function testApiDescription()
    {
        $resource = new KeyReplace(['name' => 'key_replace']);
        $resource->setParent($this->service);
        $this->assertSame(['/key_replace'], array_keys($this->invokeMethod($resource, 'getApiDocPaths')));
    }
}
