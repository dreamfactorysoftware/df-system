<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\System\Components\Drivers;
use DreamFactory\Core\System\Components\SetupChecks;
use DreamFactory\Core\System\Models\ServerSetting;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Checks with the files, the licence and the kind of installation a test gives them. */
class SetupChecksWith extends SetupChecks
{
    public static ?string $lock = null;
    public static bool $licence = false;
    public static string $place = self::SERVER;

    protected static function lockFile(): string
    {
        return static::$lock ?? '/nowhere/composer.lock';
    }

    protected static function hasLicenceKey(): bool
    {
        return static::$licence;
    }

    public static function place(): string
    {
        return static::$place;
    }
}

class DriversWith extends Drivers
{
    public static array $loaded = [];

    protected static function loaded(string $extension): bool
    {
        return in_array($extension, static::$loaded, true);
    }
}

/** `setup` of system/health, what helps with a forgotten password, and which kinds of API can connect. */
class SetupChecksTest extends \DreamFactory\Core\Testing\TestCase
{
    const KEY = 'kkkkkkkkkkkkkkkkkkkkkkkkkkkkkkkk';

    protected $serviceId = 'system';

    protected ?string $saved;
    protected array $record;
    protected array $mail;

    public function setUp(): void
    {
        parent::setUp();
        $this->key(self::KEY);
        $this->saved = DB::table(ServerSetting::TABLE)->where('name', SetupChecks::KEY_SAVED)->value('value');
        $this->record = DB::table('system_custom')->where('name', 'ui_server_address')->get()->map(fn($row) => (array)$row)->all();
        $this->mail = DB::table('service')->where('type', 'like', '%_email')->where('is_active', true)->pluck('id')->all();
        $this->clean();
        DB::table('service')->whereIn('id', $this->mail)->update(['is_active' => false]);
        config(['app.url' => 'http://localhost']);
        SetupChecksWith::$lock = null;
        SetupChecksWith::$licence = false;
        SetupChecksWith::$place = SetupChecks::SERVER;
        $this->signedIn();
    }

    public function tearDown(): void
    {
        $this->clean();
        if ($this->saved !== null) {
            DB::table(ServerSetting::TABLE)->insert(['name' => SetupChecks::KEY_SAVED, 'value' => $this->saved]);
        }
        foreach ($this->record as $row) {
            DB::table('system_custom')->insert($row);
        }
        DB::table('service')->whereIn('id', $this->mail)->update(['is_active' => true]);
        Session::flush();
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function clean(): void
    {
        DB::table(ServerSetting::TABLE)->where('name', SetupChecks::KEY_SAVED)->delete();
        DB::table('system_custom')->where('name', 'ui_server_address')->delete();
        DB::table('service')->where('name', 'like', 'sct_%')->delete();
        DB::table('user')->where('email', 'like', 'sct_%')->delete();
        if (SetupChecksWith::$lock) {
            @unlink(SetupChecksWith::$lock);
        }
    }

    protected function key(string $key): void
    {
        config(['app.key' => 'base64:' . base64_encode($key)]);
        $this->app->forgetInstance('encrypter');
        Crypt::clearResolvedInstance('encrypter');
    }

    protected function signedIn(bool $restricted = false): void
    {
        Session::flush();
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'email' => 'admin@test.com', 'is_sys_admin' => true]);
        Session::put('has_role', $restricted);
    }

    protected function check(string $name): array
    {
        $checks = array_column(SetupChecksWith::run(), null, 'name');
        $this->assertSame(SetupChecks::NAMES, array_keys($checks));

        return json_decode(json_encode($checks[$name]), true);
    }

    protected function service(string $type, ?string $password = null): int
    {
        $id = DB::table('service')->insertGetId([
            'name' => 'sct_' . $type, 'label' => 'Sample', 'type' => $type, 'is_active' => true, 'mutable' => true, 'deletable' => true,
            'created_date' => now(), 'last_modified_date' => now(),
        ]);
        if ($password !== null) {
            DB::table('sql_db_config')->insert(['service_id' => $id, 'connection' => json_encode(['password' => $password])]);
        }

        return $id;
    }

    protected function lock(array $packages): void
    {
        SetupChecksWith::$lock = tempnam(sys_get_temp_dir(), 'lock');
        file_put_contents(SetupChecksWith::$lock, json_encode(['packages' => $packages]));
    }

    public function testPackages()
    {
        // a server without the list of its packages does not say that all is well
        $check = $this->check('packages');
        $this->assertSame([null, 'not_checked', null], [$check['ok'], $check['code'], $check['fix']]);

        $framework = ['name' => 'laravel/framework', 'dist' => ['reference' => \Composer\InstalledVersions::getReference('laravel/framework')]];
        $this->lock([$framework]);
        $this->assertSame([true, 'complete'], [$this->check('packages')['ok'], $this->check('packages')['code']]);

        $this->lock([$framework, ['name' => 'some/addon', 'dist' => ['reference' => 'abc']]]);
        $check = $this->check('packages');
        $this->assertSame([false, 'not_as_locked', ['some/addon']], [$check['ok'], $check['code'], $check['params']['packages']]);
        $this->assertSame(
            ['copy_licence_files', 'install_packages', 'update_database', 'clear_cache'],
            array_column($check['fix']['commands'], 'do')
        );

        $this->lock([$framework]);
        $id = $this->service('sct_gone');
        $check = $this->check('packages');
        $this->assertSame([false, 'connector_missing', 1, $id], [$check['ok'], $check['code'], $check['params']['count'], $check['params']['apis'][0]['id']]);
        DB::table('service')->where('id', $id)->delete();
        $this->assertTrue($this->check('packages')['ok']);
    }

    public function testTheAppKeyIsToBeSaved()
    {
        $check = $this->check('app_key');
        $this->assertSame([false, 'not_saved', 'app_key_saved'], [$check['ok'], $check['code'], $check['fix']['confirm']]);

        $answer = $this->makeRequest(Verbs::POST, 'health', [], ['confirm' => 'app_key_saved']);
        $this->assertSame(200, $answer->getStatusCode());
        $check = $this->check('app_key');
        $this->assertSame([true, 'saved', null], [$check['ok'], $check['code'], $check['fix']]);
        $this->assertNotContains(SetupChecks::KEY_SAVED, array_column(ServerSetting::rows(), 'name'), 'no setting');
        $kept = DB::table(ServerSetting::TABLE)->where('name', SetupChecks::KEY_SAVED)->value('value');
        $this->assertStringNotContainsString(self::KEY, $kept);
        $this->assertStringNotContainsString(base64_encode(self::KEY), $kept . json_encode(SetupChecksWith::run()));

        $this->key(str_repeat('o', 32));
        $this->assertSame('saved_other', $this->check('app_key')['code']);
    }

    public function testOnlyTheOneWordIsConfirmedAndByFullAdministrators()
    {
        $this->assertSame(400, $this->answer(['confirm' => 'mail']));
        $this->signedIn(true);
        $this->assertSame(403, $this->answer(['confirm' => 'app_key_saved']));
        $this->assertNull(DB::table(ServerSetting::TABLE)->where('name', SetupChecks::KEY_SAVED)->value('value'));
    }

    private function answer(array $body): int
    {
        try {
            return $this->makeRequest(Verbs::POST, 'health', [], $body)->getStatusCode();
        } catch (\DreamFactory\Core\Exceptions\RestException $e) {
            return $e->getStatusCode();
        }
    }

    public function testPasswordsStoredWithAnotherAppKey()
    {
        SetupChecks::confirmKeySaved();
        $id = $this->service('mysql', Crypt::encryptString('sample'));
        $this->assertSame('saved', $this->check('app_key')['code']);

        $this->key(str_repeat('o', 32));
        $check = $this->check('app_key');
        $this->assertSame([false, 'changed', ['former_key']], [$check['ok'], $check['code'], $check['fix']['fill']]);
        $this->assertContains($id, array_column($check['params']['apis'], 'id'));

        $this->key(self::KEY); // the former key is back
        $this->assertSame('saved', $this->check('app_key')['code']);
    }

    public function testTheAddress()
    {
        $at = function (string $url, array $server = []): array {
            $this->app->instance('request', \Illuminate\Http\Request::create($url, 'GET', [], [], [], $server));
            $check = $this->check('address');

            return [$check['ok'], $check['code']];
        };
        $this->assertSame([true, 'https'], $at('https://df.example.org/api/v2/system/health'));
        $this->assertSame([false, 'http'], $at('http://df.example.org/api/v2/system/health'));
        $this->assertStringContainsString('df.example.org', json_encode($this->check('address')['fix']));
        $this->assertSame([true, 'https'], $at('http://df.example.org/', ['HTTP_X_FORWARDED_PROTO' => 'https']));
        $this->assertSame([false, 'http'], $at('http://10.1.2.3/'));
        $this->assertSame(['address'], array_values(array_diff($this->check('address')['fix']['fill'], ['port'])));
        $this->assertSame([true, 'local'], $at('http://localhost:8080/'));
        config(['app.url' => 'http://df.example.org']);
        $this->assertSame([false, 'http'], $at('http://localhost:8080/'));
        config(['app.url' => 'https://df.example.org']);
        $this->assertSame([true, 'https'], $at('http://localhost:8080/'));
    }

    public function testMail()
    {
        $check = $this->check('mail');
        $this->assertSame([false, 'not_set_up', ['kind' => 'page', 'page' => 'email_service', 'service_id' => null]], [$check['ok'], $check['code'], $check['fix']]);
    }

    public function testMailWhosePasswordCannotBeReadIsNotJudged()
    {
        $id = $this->service('smtp_email');
        DB::table('smtp_config')->insert(['service_id' => $id, 'host' => 'mail.example.org', 'password' => Crypt::encryptString('sample')]);
        $this->key(str_repeat('o', 32));

        $this->assertSame('changed', $this->check('app_key')['code']);
        $check = $this->check('mail');
        $this->assertSame([null, 'not_checked', null], [$check['ok'], $check['code'], $check['fix']]);
    }

    public function testARestrictedAdministratorSeesNoNamesAndNoCommands()
    {
        $this->service('sct_gone');
        $this->lock([]);
        $this->signedIn(true);
        $check = $this->check('packages');
        $this->assertSame([false, 'connector_missing', null, 1], [$check['ok'], $check['code'], $check['fix'], $check['params']['count']]);
        $this->assertArrayNotHasKey('apis', $check['params']);
    }

    public function testCommandsAreForTheInstallation()
    {
        foreach ([SetupChecks::DOCKER => 'docker exec -w ', SetupChecks::SERVER => 'cd "', SetupChecks::WINDOWS => 'cd "'] as $place => $start) {
            SetupChecksWith::$place = $place;
            $fix = $this->check('app_key')['fix'];
            $this->assertSame($place, $fix['installation']);
            $this->assertStringStartsWith($start, $fix['commands'][0]['command']);
        }
    }

    public function testAForgottenPassword()
    {
        Session::flush();
        $info = $this->makeRequest(Verbs::GET, 'environment')->getContent()['authentication']['password_reset'];

        $this->assertSame(['by_mail', 'installation', 'command', 'command_for'], array_keys($info));
        $this->assertSame(['administrators' => false, 'users' => false], $info['by_mail']);
        $this->assertStringEndsWith('php artisan df:reset-password', $info['command']);
        $this->assertStringNotContainsString((string)gethostname(), $info['command']);
    }

    /** What is typed at the command, in the order of the questions. */
    private function reset(string $account, array $typed): array
    {
        $command = $this->app->make(\DreamFactory\Core\System\Commands\ResetPassword::class);
        $command->setLaravel($this->app);
        $tester = new \Symfony\Component\Console\Tester\CommandTester($command);
        $tester->setInputs($typed);

        return [$tester->execute(['account' => $account]), $tester->getDisplay()];
    }

    public function testTheCommandForAForgottenPassword()
    {
        $email = 'sct_a@example.com';
        $user = \Illuminate\Database\Eloquent\Model::unguarded(fn() => User::create(['name' => 'sct', 'email' => $email, 'is_active' => true]));
        $user->password = 'The former password';
        $user->save();
        $new = 'A new password 1';
        $fits = fn(string $password) => \Hash::check($password, DB::table('user')->where('id', $user->id)->value('password'));

        $this->assertSame(1, $this->reset('sct_none@example.com', [])[0]);
        $this->assertSame(1, $this->reset($email, ['short'])[0]);
        $this->assertSame(1, $this->reset($email, [$new, $new . 'x'])[0]);
        $this->assertTrue($fits('The former password'));

        [$code, $shown] = $this->reset($email, [$new, $new]);
        $this->assertSame(0, $code, $shown);
        $this->assertTrue($fits($new));

        // without a terminal nothing is asked and nothing changes
        $this->assertSame(1, Artisan::call('df:reset-password', ['account' => $email, '--no-interaction' => true]));

        DB::table('user')->where('id', $user->id)->update(['oauth_provider' => 'sample']);
        $this->assertSame(1, $this->reset($email, [$new, $new])[0]);
        $this->assertTrue($fits($new));
    }

    public function testDriversOfTheKindsOfApi()
    {
        DriversWith::$loaded = ['pdo_mysql', 'pdo_dblib'];
        $this->assertSame(['loaded' => true, 'needs' => 'pdo_mysql'], DriversWith::of('mariadb'));
        $this->assertSame(['loaded' => false, 'needs' => 'oci8'], DriversWith::of('oracle'));
        $this->assertTrue(DriversWith::of('sqlsrv')['loaded'], 'the other driver does as well');
        $this->assertNull(DriversWith::of('rws'));
        $all = array_merge(...array_values(Drivers::NEEDED));
        $this->assertSame($all, array_unique($all));

        foreach (array_keys(Drivers::NEEDED) as $extension) {
            foreach (Drivers::fix($extension)['commands'] as $step) {
                $this->assertTrue(isset($step['url']) xor isset($step['command']));
                $this->assertLessThanOrEqual(2, substr_count($step['command'] ?? '', "'"), 'one text in quotes');
            }
        }
    }

    public function testServiceTypesSayWhatTheyNeed()
    {
        $types = array_column($this->makeRequest(Verbs::GET, 'service_type')->getContent()['resource'], null, 'name');
        $this->assertSame('pdo_sqlite', $types['sqlite']['driver']['needs']);
        $this->assertArrayNotHasKey('driver', $types['rws']);
        foreach ($types as $type) {
            $this->assertArrayNotHasKey('fix', $type['driver'] ?? []);
        }
        $one = $this->makeRequest(Verbs::GET, 'service_type/sqlite')->getContent();
        $this->assertSame(['loaded' => true, 'needs' => 'pdo_sqlite'], $one['driver']);
    }

    public function testTheAddressDatabasesSee()
    {
        config(['df.outgoing_address' => ' 203.0.113.7 ']);
        $this->assertSame(['address' => '203.0.113.7', 'known' => 'set'], Drivers::outgoing());
        config(['df.outgoing_address' => '']);
        $own = Drivers::outgoing();
        $this->assertSame($own['address'] === null, $own['known'] === null);
        if (SetupChecks::place() === SetupChecks::DOCKER) {
            $this->assertNull($own['address'], 'the address of a container is no help');
        }
    }
}
