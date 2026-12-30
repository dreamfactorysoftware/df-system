<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\Contacts;
use DreamFactory\Core\System\Components\RuleFeatures;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/RuleSheetRecords.php';

/** People who own a key, with or without an account. */
class ContactTest extends \DreamFactory\Core\Testing\TestCase
{
    use RuleSheetRecords;

    protected $serviceId = 'system';

    public function setUp(): void
    {
        parent::setUp();
        $this->clear();
        $this->signIn();
    }

    public function tearDown(): void
    {
        $this->clear();
        $this->leave();
        parent::tearDown();
    }

    private function clear(): void
    {
        $this->forget();
        DB::table('system_contact')->delete();
        DB::table('app_owner')->delete();
        DB::table('system_change_log')->delete();
    }

    /** @return array{0: int, 1: array} */
    private function contact(string $verb, string $path = '', ?array $body = null): array
    {
        $answer = $this->makeRequest($verb, 'contact' . ($path === '' ? '' : "/$path"), [], $body);

        return [$answer->getStatusCode(), (array)json_decode(json_encode($answer->getContent()), true)];
    }

    private function assertRefused(int $status, string $code, array $answer): array
    {
        $this->assertSame([$status, $code], [$answer[0], $answer[1]['error']['context']['code'] ?? null], json_encode($answer));

        return $answer[1]['error'];
    }

    private function added(array $body): int
    {
        [$status, $contact] = $this->contact(Verbs::POST, '', $body);
        $this->assertSame(201, $status, json_encode($contact));

        return $contact['id'];
    }

    public function testFromTheFirstToTheLast()
    {
        $this->assertTrue(RuleFeatures::all()['contacts']);
        $this->assertSame([200, ['resource' => []]], $this->contact(Verbs::GET));
        $carl = $this->added(['name' => ' Carl  Ode ', 'email' => '', 'note' => null]);
        $this->assertSame(
            [201, ['id' => $carl + 1, 'name' => 'anna Berg', 'email' => 'anna@example.org', 'note' => 'Claims', 'user_id' => 1, 'deputy' => ['id' => $carl, 'name' => 'Carl Ode'], 'apps' => []]],
            $this->contact(Verbs::POST, '', ['name' => 'anna Berg', 'email' => 'anna@example.org', 'note' => 'Claims', 'user_id' => 1, 'deputy_id' => $carl])
        );
        $anna = $carl + 1;
        $this->assertSame([$anna, $carl], array_column($this->contact(Verbs::GET)[1]['resource'], 'id'), 'by name');
        $this->assertSame(['id' => $carl, 'name' => 'Carl Ode', 'email' => null, 'note' => null, 'user_id' => null, 'deputy' => null, 'apps' => []], $this->contact(Verbs::GET, (string)$carl)[1]);

        [$status, $contact] = $this->contact(Verbs::PATCH, (string)$anna, ['email' => null, 'name' => 'Anna Berg', 'user_id' => null]);
        $this->assertSame([200, 'Anna Berg', null, null, 'Claims'], [$status, $contact['name'], $contact['email'], $contact['user_id'], $contact['note']]);

        $this->assertSame([200, ['id' => $carl]], $this->contact(Verbs::DELETE, (string)$carl));
        $this->assertNull($this->contact(Verbs::GET, (string)$anna)[1]['deputy']);
        foreach ([Verbs::GET, Verbs::PATCH, Verbs::DELETE] as $verb) {
            $this->assertRefused(404, 'contact', $this->contact($verb, (string)$carl, $verb === Verbs::PATCH ? ['name' => 'x'] : null));
        }
        $this->assertSame('Carl Ode', DB::table('system_contact')->where('id', $carl)->value('name'), 'the name stays for what this person said');
    }

    public function testWhatIsRefused()
    {
        $a = $this->added(['name' => 'A']);
        $b = $this->added(['name' => 'B', 'deputy_id' => $a]);
        $c = $this->added(['name' => 'C', 'deputy_id' => $b]);
        foreach ([
            'name'      => [[], ['name' => ' '], ['name' => str_repeat('ä', 121)], ['name' => ['x']]],
            'email'     => [['name' => 'X', 'email' => 'not an address'], ['name' => 'X', 'email' => "a@example.org\nBcc: b@example.org"]],
            'note'      => [['name' => 'X', 'note' => str_repeat('n', 201)]],
            'user_id'   => [['name' => 'X', 'user_id' => 987654], ['name' => 'X', 'user_id' => 'me']],
            'deputy_id' => [['name' => 'X', 'deputy_id' => 987654], ['name' => 'X', 'deputy_id' => true]],
        ] as $code => $bodies) {
            foreach ($bodies as $body) {
                $this->assertRefused(400, $code, $this->contact(Verbs::POST, '', $body));
            }
        }
        $this->assertRefused(400, 'deputy_id', $this->contact(Verbs::PATCH, (string)$a, ['deputy_id' => $a]));
        $this->assertRefused(400, 'deputy_id', $this->contact(Verbs::PATCH, (string)$a, ['deputy_id' => $c]));
        $this->assertRefused(400, 'name', $this->contact(Verbs::PATCH, (string)$a, ['name' => null]));
        $this->assertSame(200, $this->contact(Verbs::PATCH, (string)$c, ['deputy_id' => $a])[0]);
        $this->assertCount(3, $this->contact(Verbs::GET)[1]['resource']);
        foreach (['x', '0', '1/2', 'app/x', 'app'] as $path) {
            $this->assertRefused(404, 'not_found', $this->contact(Verbs::GET, $path));
            $this->assertRefused(404, 'not_found', $this->contact(Verbs::PUT, $path, ['contact_id' => $a]));
        }
    }

    public function testWhoOwnsAKey()
    {
        $role = $this->role('a');
        $key = $this->key('rsx_North', $role);
        $agent = $this->key('agent:987654', $role);
        $carl = $this->added(['name' => 'Carl Ode']);
        $anna = $this->added(['name' => 'Anna Berg', 'deputy_id' => $carl]);
        $this->assertSame(
            [200, ['app_id' => $key, 'owner' => ['contact_id' => $anna, 'name' => 'Anna Berg', 'deputy' => 'Carl Ode']]],
            $this->contact(Verbs::PUT, "app/$key", ['contact_id' => $anna])
        );
        $owner = fn() => self::by($this->sheet()['callers'], 'id')["key:$key"]['owner'];
        $this->assertSame(['contact_id' => $anna, 'name' => 'Anna Berg', 'deputy' => 'Carl Ode'], $owner());
        $this->assertSame([$key], $this->contact(Verbs::GET, (string)$anna)[1]['apps']);

        $this->contact(Verbs::PUT, "app/$key", ['contact_id' => $carl]);
        $this->assertSame([[$key], []], [$this->contact(Verbs::GET, (string)$carl)[1]['apps'], $this->contact(Verbs::GET, (string)$anna)[1]['apps']]);
        $this->assertSame(1, DB::table('app_owner')->count());
        $this->contact(Verbs::DELETE, (string)$carl);
        $this->assertNull($owner());
        $this->contact(Verbs::PUT, "app/$key", ['contact_id' => $anna]);
        $this->assertSame([200, ['app_id' => $key, 'owner' => null]], $this->contact(Verbs::PUT, "app/$key", ['contact_id' => null]));

        $this->assertRefused(409, 'agent', $this->contact(Verbs::PUT, "app/$agent", ['contact_id' => $anna]));
        $this->assertRefused(404, 'app', $this->contact(Verbs::PUT, 'app/987654', ['contact_id' => $anna]));
        $this->assertRefused(404, 'contact', $this->contact(Verbs::PUT, "app/$key", ['contact_id' => $carl]));
        $this->assertRefused(400, 'contact_id', $this->contact(Verbs::PUT, "app/$key", []));
        $this->assertRefused(400, 'contact_id', $this->contact(Verbs::PUT, "app/$key", ['contact_id' => 'x']));
    }

    public function testANumberThatWasGivenAgain()
    {
        $key = $this->key('rsx_North', $this->role('a'));
        $anna = $this->added(['name' => 'Anna Berg']);
        $this->contact(Verbs::PUT, "app/$key", ['contact_id' => $anna]);
        DB::table('app')->where('id', $key)->update(['created_date' => '2026-12-27 10:00:00']);
        $this->assertNull(self::by($this->sheet()['callers'], 'id')["key:$key"]['owner']);
        $this->assertSame([], $this->contact(Verbs::GET, (string)$anna)[1]['apps']);
        $this->contact(Verbs::PUT, "app/$key", ['contact_id' => $anna]);
        $this->assertSame([$key], $this->contact(Verbs::GET, (string)$anna)[1]['apps']);
    }

    public function testWhoMay()
    {
        $system = (int)DB::table('service')->where('name', 'system')->value('id');
        $key = $this->key('rsx_North', $this->role('a'));
        $anna = $this->added(['name' => 'Anna Berg']);
        $this->signIn(true, [[$system, 'contact/*', 31], [$system, 'app/*', 1]]);
        $this->assertSame(200, $this->contact(Verbs::GET)[0]);
        $this->assertRefused(403, 'full_admins_only', $this->contact(Verbs::POST, '', ['name' => 'X']));
        $this->assertRefused(403, 'full_admins_only', $this->contact(Verbs::PATCH, (string)$anna, ['name' => 'X']));
        $this->assertRefused(403, 'full_admins_only', $this->contact(Verbs::DELETE, (string)$anna));
        $this->assertRefused(403, 'app', $this->contact(Verbs::PUT, "app/$key", ['contact_id' => $anna]));
        $this->signIn(true, [[$system, 'contact/*', 31], [$system, 'app/*', 9]]);
        $this->assertSame(200, $this->contact(Verbs::PUT, "app/$key", ['contact_id' => $anna])[0]);
        $this->signIn(false, [[$system, '*', 31]]);
        $this->assertRefused(403, 'admins_only', $this->contact(Verbs::GET));
    }

    public function testSomebodyWhoIsStillNeeded()
    {
        $anna = $this->added(['name' => 'Anna Berg']);
        $there = \Illuminate\Support\Facades\Schema::hasTable('dm_question');
        $there || \Illuminate\Support\Facades\Schema::create('dm_question', static function ($t) {
            $t->bigIncrements('id');
            $t->unsignedBigInteger('contact_id');
            $t->string('state', 16);
            $t->dateTime('answer_by');
        });
        if ($there) {
            $this->markTestSkipped('df-masking has tests with its own tables');
        }
        try {
            DB::table('dm_question')->insert([
                ['contact_id' => $anna, 'state' => 'answered', 'answer_by' => '2099-01-01 00:00:00'], ['contact_id' => $anna, 'state' => 'open', 'answer_by' => '2099-01-01 00:00:00'],
                ['contact_id' => $anna, 'state' => 'open', 'answer_by' => '2020-01-01 00:00:00'], // its day is over
            ]);
            $this->assertSame(['question' => [2]], $this->assertRefused(409, 'in_use', $this->contact(Verbs::DELETE, (string)$anna))['context']['uses']);
            DB::table('dm_question')->where('id', 2)->update(['state' => 'no_answer']);
            $this->assertSame(200, $this->contact(Verbs::DELETE, (string)$anna)[0]);
        } finally {
            \Illuminate\Support\Facades\Schema::drop('dm_question');
        }
    }

    public function testTheChangeLog()
    {
        $key = $this->key('rsx_North', $this->role('a'));
        $anna = $this->added(['name' => 'Anna Berg', 'email' => 'anna@example.org', 'note' => 'left-handed']);
        $this->contact(Verbs::PATCH, (string)$anna, ['email' => 'berg@example.org', 'name' => 'Anna Berg']);
        $this->contact(Verbs::PATCH, (string)$anna, ['name' => 'Anna Berg']);
        $this->contact(Verbs::PUT, "app/$key", ['contact_id' => $anna]);
        $this->contact(Verbs::PUT, "app/$key", ['contact_id' => $anna]);
        $this->contact(Verbs::DELETE, (string)$anna);
        $log = DB::table('system_change_log')->orderBy('id')->get();
        $this->assertSame(
            [['contact', 'created'], ['contact', 'changed'], ['key', 'changed'], ['contact', 'deleted']],
            $log->map(static fn($row) => [$row->record_type, $row->action])->all()
        );
        $text = json_encode($log);
        $this->assertStringContainsString('Anna Berg', $text);
        $this->assertStringContainsString('owner', (string)$log[2]->changes);
        foreach (['anna@example.org', 'berg@example.org', 'left-handed'] as $private) {
            $this->assertStringNotContainsString($private, $text);
        }
    }

    public function testTheTablesComeAndGo()
    {
        $migration = require __DIR__ . '/../database/migrations/2026_12_29_000001_create_system_contact_tables.php';
        $migration->up();
        $this->assertTrue(Contacts::available());
        $migration->down();
        $this->assertFalse(Contacts::available());
        $this->assertSame([], Contacts::owners());
        $this->assertFalse(RuleFeatures::all()['contacts']);
        $this->assertRefused(404, 'not_set_up', $this->contact(Verbs::GET));
        $this->assertSame([], array_filter(array_column($this->sheet()['callers'], 'owner')));
        $migration->down();
        $migration->up();
        $this->assertTrue(Contacts::available());
    }
}
