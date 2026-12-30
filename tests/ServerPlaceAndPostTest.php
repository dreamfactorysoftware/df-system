<?php

use DreamFactory\Core\System\Components\Post;
use DreamFactory\Core\System\Components\ServerPlace;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/** Which server this is for people, what a day is here, and mail about rules. */
class ServerPlaceAndPostTest extends \DreamFactory\Core\Testing\TestCase
{
    private ?array $record;

    public function setUp(): void
    {
        parent::setUp();
        $row = DB::table('system_custom')->where('name', 'ui_server_address')->first();
        $this->record = $row ? (array)$row : null;
        $this->place(null);
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32)), 'app.url' => 'http://localhost', 'mail.from.address' => 'hello@example.com']);
        DB::table('service')->where('name', 'like', 'spp_%')->delete();
        DB::table('service')->where('type', 'like', '%_email')->update(['is_active' => false]);
    }

    public function tearDown(): void
    {
        Carbon::setTestNow();
        DB::table('system_custom')->where('name', 'ui_server_address')->delete();
        if ($this->record) {
            DB::table('system_custom')->insert($this->record);
        }
        DB::table('service')->where('name', 'like', 'spp_%')->delete();
        DB::table('service')->where('type', 'like', '%_email')->update(['is_active' => true]);
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    private function place(?array $record): void
    {
        DB::table('system_custom')->where('name', 'ui_server_address')->delete();
        if ($record !== null) {
            DB::table('system_custom')->insert(['name' => 'ui_server_address', 'value' => json_encode($record), 'created_date' => now(), 'last_modified_date' => now()]);
        }
    }

    public function testThePlace()
    {
        $this->assertSame([null, null, 'UTC', null], [ServerPlace::origin(), ServerPlace::name(), ServerPlace::timezone(), ServerPlace::page('/ask/x')]);
        config(['app.url' => 'https://API.example.org/some/path']);
        $this->assertSame(['https://api.example.org', 'api.example.org'], [ServerPlace::origin(), ServerPlace::name()]);
        $this->place(['origin' => 'http://df.example.org:8080', 'name' => " Production\n EU ", 'timezone' => 'Europe/Berlin']);
        $this->assertSame(['http://df.example.org:8080', 'Production EU', 'Europe/Berlin'], [ServerPlace::origin(), ServerPlace::name(), ServerPlace::timezone()]);
        $this->assertSame('http://df.example.org:8080/dreamfactory/dist/#/ask/x', ServerPlace::page('/ask/x'));
        $this->place(['origin' => 'https://u:p@df.example.org', 'timezone' => 'Mars/Base']);
        $this->assertSame(['https://api.example.org', 'UTC'], [ServerPlace::origin(), ServerPlace::timezone()]);
    }

    public function testDays()
    {
        $this->place(['origin' => 'https://df.example.org', 'timezone' => 'Pacific/Auckland']);
        Carbon::setTestNow(Carbon::parse('2026-12-27 12:30:00', 'UTC'));
        $this->assertSame(['2026-12-28', '2026-12-22', '2027-01-04'], [ServerPlace::day(), ServerPlace::day(-6), ServerPlace::day(7)]);
        $this->assertSame('2026-12-27 11:00:00', ServerPlace::startOf('2026-12-28')->format('Y-m-d H:i:s'));
        $this->assertSame('2026-12-28 10:59:59', ServerPlace::endOf('2026-12-28')->format('Y-m-d H:i:s'));
        $this->assertSame('UTC', ServerPlace::endOf('2026-12-28')->timezoneName);
        $this->place(['timezone' => 'Europe/Berlin']); // the day the clocks change has 23 hours
        $this->assertSame(82799, (int)ServerPlace::startOf('2027-03-28')->diffInSeconds(ServerPlace::endOf('2027-03-28')));
        $this->assertSame([true, false, false, false, false], array_map([ServerPlace::class, 'isDay'], ['2028-02-29', '2026-02-29', '2026-1-1', "2026-12-28\n", 20261228]));
    }

    private function mailServer(array $config): void
    {
        $id = DB::table('service')->insertGetId([
            'name' => 'spp_mail', 'label' => 'Mail', 'type' => 'smtp_email', 'is_active' => true, 'mutable' => true, 'deletable' => true,
            'created_date' => now(), 'last_modified_date' => now(),
        ]);
        DreamFactory\Core\Email\Models\SmtpConfig::create(['service_id' => $id] + $config);
        Cache::flush(); // the services by id
    }

    public function testTheStateOfMail()
    {
        $this->assertSame('not_set_up', Post::state());
        try {
            Post::send(['a@example.org'], 'T', 'x');
            $this->fail('nothing can be sent');
        } catch (\RuntimeException $e) {
            $this->assertSame(Post::NOT_SET_UP, $e->getMessage());
        }
        $this->mailServer(['host' => '127.0.0.1', 'port' => 1, 'encryption' => '', 'username' => 'server@example.org', 'password' => 'marker']);
        $this->assertSame('no_address', Post::state());
        $this->place(['origin' => 'https://df.example.org', 'name' => 'Production']);
        $this->assertSame('ready', Post::state());
        $this->assertSame(['spp_mail', 'server@example.org'], [Post::status()['service'], Post::status()['from']]);
        $this->assertSame(['127.0.0.1', 1], [Post::route()['host'], Post::route()['port']]);
        try {
            Post::send(['a@example.org'], 'T', 'x');
            $this->fail('nobody answers there');
        } catch (\RuntimeException $e) {
            $this->assertSame('The mail server 127.0.0.1, port 1 (email service "spp_mail"), could not be reached.', $e->getMessage());
        }
    }

    public function testWhatIsSent()
    {
        $this->place(['origin' => 'https://df.example.org', 'name' => 'Production']);
        $this->mailServer(['host' => 'mail.example.org', 'port' => 587, 'encryption' => 'tls', 'username' => 'server@example.org', 'password' => 'marker']);
        $post = new class extends Post {
            protected static function mailer(int $id)
            {
                return new class {
                    public function sendEmail(array $data, string $text): void
                    {
                        if (array_intersect($data['to'], ServerPlaceAndPostTest::$refuse)) {
                            throw new \Exception('no such user', 550);
                        }
                        ServerPlaceAndPostTest::$sent[] = [$data['to'], strtr($data['subject'], ['{post_subject}' => $data['post_subject']]), strtr($text, ['{post_text}' => $data['post_text']])];
                    }
                };
            }
        };
        self::$sent = [];
        $this->assertSame([], $post::send(['a@example.org', 'a@example.org'], 'A question', "Hello {name}\n"));
        $this->assertSame([[['a@example.org'], '[DreamFactory Production] A question', "Hello {name}\n\nServer: Production"]], self::$sent);
        self::$refuse = ['b@example.org'];
        self::$sent = [];
        $this->assertSame(['b@example.org'], $post::send(['a@example.org', 'b@example.org'], 'T', 'x'));
        $this->assertSame([['a@example.org']], array_column(self::$sent, 0));
        $this->expectExceptionMessage('did not accept the sender or a recipient.');
        $post::send(['b@example.org'], 'T', 'x');
    }

    public static array $sent = [];
    public static array $refuse = [];
}
