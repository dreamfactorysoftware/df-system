<?php

use DreamFactory\Core\Contracts\ServiceResponseInterface;
use DreamFactory\Core\Database\Schema\TableSchema;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\KeyLinks;
use DreamFactory\Core\System\Models\ServerSetting;
use DreamFactory\Core\Utility\OwnAddress;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\TestMark;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** A key with a role, people to send links to, a mail program that keeps what it is given, and calls of the server to itself. */
abstract class KeyPageRecords extends \DreamFactory\Core\Testing\TestCase
{
    const PREFIX = 'keypage';

    protected $serviceId = 'system';

    protected int $roleId;

    protected int $appId;

    protected string $key;

    protected int $db;

    protected int $status = 0;

    protected array $headers = [];

    protected string $mail;

    /** @var list<array{0: string, 1: ?string, 2: float}> calls of the server to itself: path, key, seconds */
    protected array $calls = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->mail = sys_get_temp_dir() . '/' . static::PREFIX . getmypid();
        $this->clean();
        $this->signIn();
        $this->db = (int)DB::table('service')->where('name', 'db')->value('id');
        $this->roleId = Role::create(['name' => static::PREFIX . '_role', 'is_active' => true])->id;
        $this->line($this->db, '_table/claim/*', 3);
        $this->key = bin2hex(random_bytes(32));
        $this->appId = App::create([
            'name' => static::PREFIX . '_app', 'api_key' => $this->key, 'is_active' => true, 'type' => 0, 'role_id' => $this->roleId,
        ])->id;
        ChangeLog::flush();
        DB::table(ChangeLog::TABLE)->delete();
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

    protected function clean(): void
    {
        OwnAddress::$http = null;
        OwnAddress::reset();
        Cache::flush();
        foreach (['app', 'role', 'service'] as $table) {
            DB::table($table)->where('name', 'like', static::PREFIX . '%')->delete();
        }
        DB::table('app')->where('name', 'like', 'agent:99%')->delete();
        DB::table('system_contact')->where('email', 'like', '%@' . static::PREFIX . '.example')->delete();
        DB::table(KeyLinks::TABLE)->delete();
        DB::table(ServerSetting::TABLE)->where('name', 'key_links')->delete();
        DB::table('system_custom')->where('name', 'ui_server_address')->delete();
        ServerSetting::reset();
        ChangeLog::flush();
        DB::table(ChangeLog::TABLE)->delete();
        ChangeLog::reset();
        DB::table('service')->where('type', 'like', '%_email')->update(['is_active' => true]);
        foreach (is_dir($this->mail) ? glob("$this->mail/*") : [] as $file) {
            unlink($file);
        }
        is_dir($this->mail) && rmdir($this->mail);
    }

    protected function signIn(?array $access = null): void
    {
        Session::flush();
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'email' => 'admin@test.com', 'is_sys_admin' => true]);
        if ($access !== null) {
            Session::put('has_role', true);
            Session::put('role.services', array_map(
                static fn($component, $mask) => ['service' => 'system', 'component' => $component, 'verb_mask' => $mask],
                array_keys($access),
                $access
            ));
        }
    }

    protected function line(?int $service, string $component, int $verbs): void
    {
        DB::table('role_service_access')->insert([
            'role_id' => $this->roleId, 'service_id' => $service, 'component' => $component, 'verb_mask' => $verbs, 'requestor_mask' => 1,
            'filters' => '[]', 'filter_op' => 'AND', 'created_date' => now(), 'last_modified_date' => now(),
        ]);
    }

    protected function contact(string $name, ?string $email = ''): int
    {
        return (int)DB::table('system_contact')->insertGetId([
            'name' => $name, 'email' => $email === '' ? strtolower($name) . '@' . static::PREFIX . '.example' : $email, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /** An email service whose program keeps each message in a file. */
    protected function mailService(): void
    {
        mkdir($this->mail);
        DB::table('service')->where('type', 'like', '%_email')->update(['is_active' => false]);
        file_put_contents("$this->mail/sendmail", "#!/bin/sh\n[ -e $this->mail/refuse ] && exit 1\ncat > $this->mail/\$\$.eml\n");
        chmod("$this->mail/sendmail", 0755);
        $id = DB::table('service')->insertGetId([
            'name' => static::PREFIX . '_mail', 'label' => 'Mail', 'type' => 'local_email', 'is_active' => true, 'mutable' => true, 'deletable' => true,
            'created_date' => now(), 'last_modified_date' => now(),
        ]);
        DreamFactory\Core\Email\Models\LocalEmailConfig::create(['service_id' => $id, 'command' => "$this->mail/sendmail -t"]);
        config(['mail.from.address' => 'server@' . static::PREFIX . '.example']);
        DB::table('system_custom')->insert([
            'name' => 'ui_server_address', 'value' => json_encode(['origin' => 'https://df.example.org', 'name' => 'Production']),
            'created_date' => now(), 'last_modified_date' => now(),
        ]);
        Cache::flush();
    }

    /** @return string[] the messages, decoded */
    protected function messages(): array
    {
        return array_map(static fn($file) => quoted_printable_decode((string)file_get_contents($file)), glob("$this->mail/*.eml"));
    }

    protected function send(string $verb, string $path, ?array $payload = null, array $query = []): array
    {
        $response = $this->makeRequest($verb, $path, $query, $payload);
        ChangeLog::flush();
        ChangeLog::reset();
        $this->status = $response->getStatusCode();
        $this->headers = $response instanceof ServiceResponseInterface ? (array)$response->getHeaders() : [];

        return json_decode(json_encode($response->getContent()), true);
    }

    protected function open(string $token): array
    {
        Session::flush();
        $answer = $this->send(Verbs::POST, 'key_link/open', ['token' => $token]);
        $this->signIn();

        return $answer;
    }

    /** Lets the server reach itself; $answer gets path, key and seconds. */
    protected function reach(callable $answer): void
    {
        $this->calls = [];
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        OwnAddress::reset();
        OwnAddress::$http = function (string $url, array $headers, float $timeout) use ($answer) {
            $path = substr($url, strpos($url, '/v2/') + 4);
            if ($path === 'system/environment') {
                $sent = substr($headers[TraceId::HEADER], strlen(TestMark::TRACE));

                return ['status' => 200, 'headers' => [strtolower(TraceId::HEADER) => TestMark::TRACE . substr($sent, strrpos($sent, '-') + 1)], 'body' => ''];
            }
            $this->calls[] = [$path, $headers['X-DreamFactory-API-Key'] ?? null, $timeout];

            return $answer($path, $timeout) + ['status' => 200, 'headers' => [], 'body' => ''];
        };
    }

    /** What DreamFactory keeps after it has read the tables. */
    protected function keep(array $names): void
    {
        $tables = [];
        foreach ($names as $name) {
            $tables[strtolower($name)] = new TableSchema(['name' => $name, 'resourceName' => $name]);
        }
        \ServiceManager::getService('db')->addToCache('tables', $tables, true);
    }
}
