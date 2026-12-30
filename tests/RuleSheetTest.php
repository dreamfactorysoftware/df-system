<?php

use DreamFactory\Core\Database\Services\BaseDbService;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Services\ServiceType;
use DreamFactory\Core\System\Components\ApiRights;
use DreamFactory\Core\System\Components\RoleRights;
use DreamFactory\Core\System\Components\RuleFeatures;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/RuleSheetRecords.php';

/** What every role may do, on one sheet. */
class RuleSheetTest extends \DreamFactory\Core\Testing\TestCase
{
    use RuleSheetRecords;

    protected $serviceId = 'system';

    public function setUp(): void
    {
        parent::setUp();
        $this->forget();
        $this->signIn();
    }

    public function tearDown(): void
    {
        $this->leave();
        parent::tearDown();
    }

    /** The interface works out the same cases from the lines of the roles. */
    public function testTheCasesOfTheInterface()
    {
        $given = json_decode(file_get_contents(__DIR__ . '/fixtures/rule-cases.json'), true);
        $ids = $roles = [];
        foreach ($given['services'] as $api) {
            $ids[$api['id']] = $this->api($api['name'], $api['kind'] === 'whole' ? 'rws' : 'sqlite', $api['kind'] === 'whole' ? null : $api['tables']);
        }
        foreach ($given['cases'] as $i => $case) {
            $roles[$i] = $this->role("case$i", array_map(static fn(array $row) => [
                $row['service_id'] === null ? null : $ids[$row['service_id']], $row['component'], $row['verb_mask'], $row['requestor_mask'], $row['filters'],
            ], $case['rows']));
        }
        $sheet = $this->sheet(['tables' => true]);
        $folded = $this->sheet();
        $this->assertSame($sheet['apis'], $folded['apis']);
        $this->assertArrayNotHasKey('tables', $folded);
        foreach ($given['cases'] as $i => $case) {
            $apis = $tables = $filtered = [];
            foreach ($sheet['apis'] as $api) {
                if (str_starts_with($api['service'], 'rsx_') && isset($api['roles'][$roles[$i]])) {
                    $apis[substr($api['service'], 4)] = $api['roles'][$roles[$i]];
                }
            }
            foreach ($sheet['tables'] as $table) {
                $name = substr($table['service'], 4) . '.' . $table['table'];
                if (isset($table['can'][$roles[$i]])) {
                    $tables[$name] = $table['can'][$roles[$i]];
                }
                if (in_array((string)$roles[$i], $table['filtered'], true)) {
                    $filtered[] = $name;
                }
            }
            $this->assertEquals($case['apis'], $apis, $case['name']);
            $this->assertEquals($case['tables'], $tables, $case['name']);
            $this->assertSame($case['filtered'], $filtered, $case['name']);
        }
    }

    /** ApiRights looks at the tables that lines name; RoleRights at each. */
    public function testTheSameForEveryTableOnGeneratedRules()
    {
        mt_srand(14);
        $names = ['claim', 'Claim_Note', 'policy', 'pol', '0', '12', 'a/b', 'a', 'Order(2020)', 'order', 'x{y}', 'tä', 'dbo.claim', '_table', 'other', 'st*r'];
        $tables = array_combine(array_map('strtolower', $names), $names);
        $parts = ['', '*', '_table', '_table/*', '_table/claim', '_table/claim/', '_table/claim/*', '_table/CLAIM*', '_table/cl*', '_table/a/*', '_table/a/b', '_ta*',
            '_ta*le', '_table/*x', '_table/0', '_table/12/*', '_table/pol*', '_table/order', '_table/Order(2020)', '_table/{t}', '_table/tä/*', '_table/dbo.*', '_schema/*', '_table/st*r'];
        for ($i = $some = 0; $i < 700; $i++) {
            $lines = [];
            for ($n = mt_rand(0, 7); $n > 0; $n--) {
                $lines[] = [
                    'service_id' => mt_rand(0, 4) ? 1 : null, 'component' => $parts[array_rand($parts)], 'verb_mask' => [0, 1, 3, 12, 31, 16][mt_rand(0, 5)],
                    'requestor_mask' => [1, 1, 2, 3][mt_rand(0, 3)], 'filters' => mt_rand(0, 2) ? [] : [['name' => 'a']],
                ];
            }
            $rights = RoleRights::of($lines);
            $view = new ApiRights($rights, 1, $tables);
            $sums = ['r' => 0, 'c' => 0, 'u' => 0, 'd' => 0, 'filtered' => 0];
            foreach ($tables as $table => $name) {
                $of = "$name " . json_encode($lines);
                $this->assertSame($can = RoleRights::letters($rights->allowed(1, "_table/$name") | $rights->allowed(1, "_table/$name/17")), $view->can((string)$table), $of);
                $this->assertSame($rights->filtered(1, "_table/$name") || $rights->filtered(1, "_table/$name/17"), $view->filtered((string)$table), $of);
                foreach ($can === '' ? [] : str_split($can) as $letter) {
                    $sums[$letter]++;
                    $some++;
                }
                $sums['filtered'] += $view->filtered((string)$table) ? 1 : 0;
            }
            $this->assertSame($sums, $view->sums(), json_encode($lines));
        }
        $this->assertGreaterThan(3000, $some);
    }

    public function testCallersOfEveryKind()
    {
        $db = $this->api('claims', 'sqlite', ['claim']);
        $role = $this->role('a', [[$db, '*', 1]]);
        $off = $this->role('off', [[$db, '*', 1]], false);
        $empty = $this->role('empty');
        $north = $this->key('rsx_North', $role);
        $south = $this->key('rsx_South', $role, ['is_active' => false]);
        $late = $this->key('rsx_Late', $off);
        $none = $this->key('rsx_None', null);
        $chat = $this->key("ai-agent-app-role-$role", $role);
        $gone = $this->key('agent:987654', $role);
        $dora = $this->person('Dora');
        $this->gives($dora, $north, $role);
        $this->gives($dora, $late, $role);
        $this->gives($dora, $late, $off);
        $left = $this->person('Left', ['is_active' => false]);
        $this->gives($left, $north, $role);
        $this->gives($this->person('Bot', ['email' => "ai-agent-role-$role@dreamfactory.local"]), $chat, $role);
        $limited = $this->person('Limited', ['is_sys_admin' => true]);
        $this->gives($limited, 1, $role);
        $before = $this->sheet()['without_role'];

        $sheet = $this->sheet();
        DB::table('user')->where('email', "ai-agent-role-$role@dreamfactory.local")->delete();
        $callers = self::by($sheet['callers'], 'id');
        $this->assertSame([
            'id' => "key:$north", 'app_id' => $north, 'name' => 'rsx_North', 'role_id' => $role, 'is_active' => true, 'works' => true, 'through' => [],
            'owner' => null, 'made_at' => '2026-12-26T09:10:00Z',
        ], $callers["key:$north"]);
        $this->assertSame([false, false], [$callers["key:$south"]['is_active'], $callers["key:$south"]['works']]);
        $this->assertSame([true, false], [$callers["key:$late"]['is_active'], $callers["key:$late"]['works']]);
        $this->assertArrayHasKey("chat:$chat", $callers);
        $this->assertSame($gone, $callers['agent:987654']['app_id']);
        $this->assertSame([$dora, true, null], [$callers["person:$dora:$role"]['user_id'], $callers["person:$dora:$role"]['works'], $callers["person:$dora:$role"]['made_at']]);
        $this->assertFalse($callers["person:$dora:$off"]['works']);
        $this->assertFalse($callers["person:$left:$role"]['works']);
        $this->assertSame([], preg_grep('/^person:' . $limited . ':/', array_keys($callers)));
        $this->assertNotContains('Bot', array_column($sheet['callers'], 'name'));
        $this->assertArrayNotHasKey("key:$none", $callers);
        $this->assertGreaterThan(0, $before);

        $roles = self::by($sheet['roles'], 'id');
        $this->assertSame([], $roles[$empty]['callers']);
        $this->assertSame([true, false], [$roles[$role]['is_active'], $roles[$off]['is_active']]);
        $this->assertSame($roles[$role]['rights'], $roles[$off]['rights'], 'whether a role is on is no part of its rights');
        $this->assertCount(6, $roles[$role]['callers']);
        $this->assertSame([], array_diff($roles[$role]['callers'], array_keys($callers)));

        $admins = self::by($sheet['admins'], 'user_id');
        $this->assertSame([true, false], [$admins[1]['you'], $admins[1]['restricted']]);
        $this->assertSame([false, true], [$admins[$limited]['you'], $admins[$limited]['restricted']]);
        $this->assertSame(['apis' => 0, 'roles' => 0, 'callers' => 0, 'tables' => 0], $sheet['hidden']);
        $this->assertStringNotContainsString(hash('sha256', 'rsx_North'), json_encode($sheet), 'no key in the answer');
    }

    public function testWhichApisAreShown()
    {
        $this->api('db', 'sqlite', ['a', 'B', 'c10', 'c9']);
        $this->api('unread', 'sqlite');
        $this->api('remote', 'rws', null, ['is_active' => false]);
        $this->api('ldap', 'ldap');
        $named = $this->role('named', [[(int)DB::table('service')->where('name', 'files')->value('id'), '*', 1]]);
        $sheet = $this->sheet(['tables' => true]);
        $apis = self::by($sheet['apis'], 'service');
        $this->assertSame([4, true, 'tables', []], [$apis['rsx_db']['tables'], $apis['rsx_db']['tables_known'], $apis['rsx_db']['kind'], $apis['rsx_db']['roles']]);
        $this->assertSame([null, false], [$apis['rsx_unread']['tables'], $apis['rsx_unread']['tables_known']]);
        $this->assertSame([null, true, 'whole', false], [$apis['rsx_remote']['tables'], $apis['rsx_remote']['tables_known'], $apis['rsx_remote']['kind'], $apis['rsx_remote']['is_active']]);
        $this->assertArrayNotHasKey('rsx_ldap', $apis);
        $this->assertArrayNotHasKey('system', $apis);
        $this->assertArrayNotHasKey('logs', $apis);
        $this->assertSame([$named => ['can' => 'r']], $apis['files']['roles'], 'what comes with DreamFactory, once a role names it');
        $this->assertSame(['a', 'B', 'c9', 'c10'], array_column(array_filter($sheet['tables'], static fn($t) => $t['service'] === 'rsx_db'), 'table'));
    }

    public function testTablesNobodyHasReadYet()
    {
        $id = $this->api('unread', 'sqlite');
        $all = $this->role('all', [[$id, '*', 3]]);
        $two = $this->role('two', [[$id, '_table/a', 1], [$id, '_table/a/*', 1], [$id, '_table/b/*', 3]]);
        $sheet = $this->sheet(['service' => 'rsx_unread']);
        $none = ['r' => 0, 'c' => 0, 'u' => 0, 'd' => 0, 'filtered' => 0, 'other' => 0];
        $this->assertSame([$all => $none + ['all' => 'rc'], $two => ['r' => 2, 'c' => 1] + $none], $sheet['apis'][0]['roles']);
        $this->assertSame([], $sheet['tables']);
        $this->assertCount(1, $sheet['apis']);
    }

    public function testProceduresAndPages()
    {
        $id = $this->api('claims', 'sqlite', array_map(static fn(int $n) => "t$n", range(1, 30)));
        $a = $this->role('a', [[$id, '_table/t1/*', 1], [$id, '_proc/total/*', 3], [$id, '_proc/none', 0], [$id, '_schema/*', 1], [$id, '_func/x', 1, 2]]);
        $b = $this->role('b', [[$id, '*', 1, 1, [['name' => 'x', 'operator' => '=', 'value' => 1]]]]);
        $sheet = $this->sheet(['service' => 'rsx_claims', 'limit' => 10, 'offset' => 25]);
        $this->assertSame(['t26', 't27', 't28', 't29', 't30'], array_column($sheet['tables'], 'table'));
        $this->assertSame(['count' => 30, 'offset' => 25, 'limit' => 10], array_intersect_key($sheet['meta'], ['count' => 1, 'offset' => 1, 'limit' => 1]));
        $this->assertSame([[$b => 'r'], [(string)$b]], [$sheet['tables'][0]['can'], $sheet['tables'][0]['filtered']]);
        $this->assertSame(1, $sheet['apis'][0]['roles'][$a]['other']);
        $this->assertSame([
            ['service' => 'rsx_claims', 'component' => '_proc/total/*', 'can' => [$a => 'rc', $b => 'r']],
            ['service' => 'rsx_claims', 'component' => '_schema/*', 'can' => [$a => 'r', $b => 'r']],
        ], $sheet['other']);

        $only = $this->sheet(['role' => $a, 'service' => 'rsx_claims']);
        $this->assertSame([[$a], [$a]], [array_column($only['roles'], 'id'), array_keys($only['apis'][0]['roles'])]);
        $found = $this->sheet(['q' => 'T1']);
        $this->assertSame(['t1', 't10', 't11', 't12', 't13', 't14', 't15', 't16', 't17', 't18', 't19'], array_column($found['tables'], 'table'));
        $this->assertNotSame($sheet['version'], $found['version']);
        $this->assertSame($found['version'], $this->sheet(['q' => 'T1'])['version']);
    }

    public function testTheRequest()
    {
        $id = $this->api('claims', 'sqlite', ['claim']);
        $role = $this->role('a', [[$id, '*', 1]]);
        $this->assertTrue(RuleFeatures::all()['sheet']);
        $ask = function (array $query, string $path = 'rule_sheet') {
            $answer = $this->makeRequest(Verbs::GET, $path, $query);

            return [$answer->getStatusCode(), json_decode(json_encode($answer->getContent()), true)];
        };
        [$status, $sheet] = $ask(['tables' => '1']);
        $this->assertSame(200, $status);
        $this->assertSame([$role => 'r'], self::by($sheet['tables'], 'service')['rsx_claims']['can']);
        $this->assertSame(['version', 'apis', 'tables', 'other', 'roles', 'callers', 'admins', 'without_role', 'hidden', 'meta'], array_keys($sheet));
        foreach ([
            'limit'   => [['limit' => '1001'], ['limit' => '0'], ['limit' => 'x']], 'offset' => [['offset' => '-1']], 'role' => [['role' => 'x']],
            'refresh' => [['refresh' => '1']],
        ] as $code => $queries) {
            foreach ($queries as $query) {
                [$status, $error] = $ask($query);
                $this->assertSame([400, $code], [$status, $error['error']['context']['code']], json_encode($query));
            }
        }
        $this->assertSame([404, 'service'], [$ask(['service' => 'rsx_no'])[0], $ask(['service' => 'rsx_no'])[1]['error']['context']['code']]);
        $this->assertSame([404, 'role'], [$ask(['role' => '99999'])[0], $ask(['role' => '99999'])[1]['error']['context']['code']]);
        $this->assertSame(404, $ask([], 'rule_sheet/4')[0]);
        $this->assertSame([], $ask(['service' => 'rsx_claims', 'role' => (string)$this->role('b')])[1]['apis'][0]['roles']);
        $this->assertStringContainsString('"roles":{}', json_encode($this->makeRequest(Verbs::GET, 'rule_sheet', ['service' => 'rsx_claims', 'role' => (string)$this->role('c')])->getContent()));
    }

    public function testADatabaseIsOnlyAskedWhenThatIsWishedFor()
    {
        $asked = new \ArrayObject();
        \ServiceManager::addType(new ServiceType([
            'name' => 'rsx_type', 'label' => 'Asleep', 'group' => 'Database',
            'factory' => static fn(array $config) => new class($config, static fn() => $asked->append(1)) extends BaseDbService {
                public function __construct(array $settings, private \Closure $count)
                {
                    parent::__construct($settings);
                }

                protected function initializeConnection()
                {
                    ($this->count)();
                    throw new \RuntimeException('password=hidden no route to host');
                }
            },
        ]));
        $id = $this->api('asleep', 'rsx_type');
        $this->role('a', [[$id, '*', 1]]);
        foreach ([[], ['tables' => true], ['service' => 'rsx_asleep'], ['q' => 'a']] as $ask) {
            $this->assertFalse(self::by($this->sheet($ask)['apis'], 'service')['rsx_asleep']['tables_known']);
        }
        $this->assertCount(0, $asked);

        $answer = $this->makeRequest(Verbs::GET, 'rule_sheet', ['service' => 'rsx_asleep', 'refresh' => 'true']);
        $this->assertSame([502, 'database'], [$answer->getStatusCode(), $answer->getContent()['error']['context']['code']]);
        $this->assertStringNotContainsString('route', json_encode($answer->getContent()));
        $this->assertCount(1, $asked);
    }

    public function testReadingTheTablesAgain()
    {
        $file = tempnam(sys_get_temp_dir(), 'rsx');
        (new \PDO("sqlite:$file"))->exec('CREATE TABLE claim (id INTEGER PRIMARY KEY); CREATE TABLE note (id INTEGER PRIMARY KEY)');
        $id = $this->api('real', 'sqlite');
        DB::table('sql_db_config')->insert(['service_id' => $id, 'connection' => json_encode(['database' => $file])]);
        try {
            $this->assertFalse($this->sheet(['service' => 'rsx_real'])['apis'][0]['tables_known']);
            $this->assertSame(['claim', 'note'], array_column($this->sheet(['service' => 'rsx_real', 'refresh' => true])['tables'], 'table'));
            $this->assertSame(2, $this->sheet(['service' => 'rsx_real'])['apis'][0]['tables']);
        } finally {
            unlink($file);
        }
    }
}
