<?php

use DreamFactory\Core\Enums\ServiceRequestorTypes;
use DreamFactory\Core\Enums\VerbsMask;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\System\Components\RoleRights;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;

/** What a role allows, worked out without a call: the same as df-core decides for a call. */
class RoleRightsTest extends \DreamFactory\Core\Testing\TestCase
{
    const SERVICES = [1 => 'claims', 2 => 'rates', 3 => 'files'];

    const COMPONENTS = [
        '', '*', '_table', '_table/*', '_table/claim', '_table/claim/', '_table/claim/*', '_table/Claim', '_table/claim_note/*', '_table/policy',
        '_table/policy/*', '_schema/*', '_proc/*', '_proc/total', '_table/cl*', '_ta*le', '0', '_table/{x}', '_table/ä/*',
    ];

    const ASKED = [
        '', '_table', '_table/claim', '_table/CLAIM', '_table/claim/5', '_table/claim_note', '_table/policy', '_table/policy/{id}', '_table/{table_name}',
        '_table/other', '_schema/claim', '_proc/total', '_proc/total(5)', '_proc/total(5)/x', '/_table/claim', '0', '*', '_table/ä', 'x',
    ];

    public function tearDown(): void
    {
        DB::table('role')->where('name', 'like', 'rrt_%')->delete();
        Session::flush();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    private function generated(int $count): array
    {
        $rows = [];
        for ($i = 0; $i < $count; $i++) {
            $rows[] = [
                'service_id'     => mt_rand(0, 4) ? mt_rand(1, 2) : null,
                'component'      => self::COMPONENTS[array_rand(self::COMPONENTS)],
                'verb_mask'      => [0, 1, 1, 3, 15, 31, 16, 4, 8][mt_rand(0, 8)],
                'requestor_mask' => [1, 1, 3, 2, 7][mt_rand(0, 4)],
                'filters'        => mt_rand(0, 3) ? [] : [['name' => 'branch', 'operator' => '=', 'value' => (string)$i]],
                'filter_op'      => mt_rand(0, 1) ? 'AND' : 'OR',
            ];
        }

        return $rows;
    }

    /** As a session has them after Role::getCachedInfo(). */
    private function signedInWith(array $rows): void
    {
        Session::put('role.services', array_map(static fn(array $row) => [
            'service' => self::SERVICES[$row['service_id']] ?? null, 'component' => trim($row['component'], '/'),
        ] + $row, $rows));
    }

    public function testTheSameAsForACallOnGeneratedRules()
    {
        mt_srand(14);
        $rules = $different = 0;
        while ($rules < 2000) {
            $rows = $this->generated(mt_rand(0, 9));
            $rules += count($rows);
            $this->signedInWith($rows);
            $rights = RoleRights::of($rows);
            foreach (self::SERVICES as $id => $name) {
                foreach (self::ASKED as $asked) {
                    foreach ([ServiceRequestorTypes::API, ServiceRequestorTypes::SCRIPT] as $requestor) {
                        $of = "$name $asked $requestor " . json_encode($rows);
                        $mask = (int)Session::getServicePermissions($name, $asked, $requestor);
                        $this->assertSame($mask, $rights->allowed($id, $asked, $requestor), $of);
                        foreach (['GET' => VerbsMask::GET_MASK, 'PATCH' => VerbsMask::PATCH_MASK] as $verb => $bit) {
                            $filters = Session::getServiceFilters($verb, $name, $asked, $requestor);
                            $this->assertSame($filters, $rights->filters($id, $asked, $bit, $requestor), "$verb $of");
                            if ($filters && $mask & $bit) {
                                $this->assertTrue($rights->filtered($id, $asked, $requestor));
                            }
                        }
                        $different += $mask > 0 ? 1 : 0;
                        if ($mask) {
                            $this->assertSame('', trim($rights->can($id, $asked, $requestor), $rights->somewhere($id, $requestor) . ' '), $of);
                        }
                    }
                }
            }
        }
        $this->assertGreaterThan(5000, $different, 'the rules allow something');
    }

    public function testLetters()
    {
        $this->assertSame('rcud', RoleRights::letters(31));
        $this->assertSame(['u', 'u', 'r', ''], array_map([RoleRights::class, 'letters'], [4, 8, 1, 32]));
        $this->assertSame([0, 1, 12, 31], array_map([RoleRights::class, 'mask'], ['', 'r', 'ux', 'rcud']));
    }

    public function testRankOfTheLines()
    {
        $rights = RoleRights::of([
            ['service_id' => 1, 'component' => '*', 'can' => 'rcud'],
            ['service_id' => 1, 'component' => '_table/salary', 'can' => ''],
            ['service_id' => 1, 'component' => '_table/claim/*', 'can' => 'r'],
            (object)['service_id' => null, 'component' => '*', 'verb_mask' => 1, 'requestor_mask' => 1, 'filters' => null, 'filter_op' => null],
        ]);
        $this->assertSame('', $rights->can(1, '_table/salary'), 'the line for exactly this decides, also when it allows nothing');
        $this->assertSame('rcud', $rights->can(1, '_table/claim'), 'wildcards that fit are added up');
        $this->assertSame('r', $rights->can(2, '_table/x'), 'a line for every API');
        $this->assertSame('rcud', $rights->onTable(1, 'salary'), 'for single records the lines with a star are added up');
        $closed = [['service_id' => 1, 'component' => '_table/salary/*', 'can' => ''], ['service_id' => 1, 'component' => '_table/salary', 'can' => '']];
        $this->assertSame('r', RoleRights::of([['service_id' => 1, 'component' => '_table/*', 'can' => 'r'], ...$closed])->onTable(1, 'salary'));
        $this->assertSame('', RoleRights::of([['service_id' => null, 'component' => '*', 'can' => 'r'], ...$closed])->onTable(1, 'salary'));
        $this->assertSame('', $rights->can(1, '_table/claim', ServiceRequestorTypes::SCRIPT), 'without a kind of caller: calls from outside');
        $this->assertSame([1], $rights->services());
        $this->assertCount(1, $rights->lines(0));
        $this->assertCount(4, $rights->lines());
        $this->assertSame('', RoleRights::of([['service_id' => 1, 'component' => '*', 'can' => ''], ['service_id' => null, 'component' => '*', 'can' => 'r']])->somewhere(1));
        $this->assertSame('rc', RoleRights::of([['service_id' => 1, 'component' => 'x', 'can' => 'c'], ['service_id' => null, 'component' => '*', 'can' => 'r']])->somewhere(1));
    }

    public function testDigest()
    {
        $a = ['service_id' => 1, 'component' => '_table/claim/*', 'verb_mask' => 1, 'requestor_mask' => 3];
        $b = ['service_id' => null, 'component' => '*', 'verb_mask' => 2, 'requestor_mask' => 1];
        $digest = static fn(array ...$rows) => RoleRights::of($rows)->digest();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{16}$/D', $digest());
        $this->assertSame($digest($a, $b), $digest($b, $a));
        $this->assertSame($digest($a, $b), $digest($a, $b, $a));
        $this->assertSame($digest($a), $digest(['component' => '_TABLE/claim/*/'] + $a, ['requestor_mask' => 2] + $a));
        $this->assertSame($digest($a), $digest(['filters' => '[]', 'filter_op' => 'OR'] + $a));
        $all = [
            $digest(), $digest($a), $digest($b), $digest(['verb_mask' => 0] + $a), $digest(['service_id' => 2] + $a), $digest(['requestor_mask' => 1] + $a),
            $digest(['filters' => [['name' => 'x']]] + $a), $digest(['filters' => [['name' => 'x']], 'filter_op' => 'OR'] + $a),
        ];
        $this->assertCount(count($all), array_unique($all));
    }

    public function testStoredRolesWithOneQuery()
    {
        $ids = [];
        foreach (['rrt_a' => ['_table/claim/*', '_table/salary'], 'rrt_b' => [], 'rrt_c' => ['*']] as $name => $components) {
            $ids[] = $id = (int)DB::table('role')->insertGetId(['name' => $name, 'is_active' => false, 'created_date' => now(), 'last_modified_date' => now()]);
            foreach ($components as $i => $component) {
                DB::table('role_service_access')->insert([
                    'role_id' => $id, 'service_id' => 1, 'component' => $component, 'verb_mask' => 1 - $i, 'requestor_mask' => 1,
                    'filters' => '[{"name":"branch","operator":"=","value":"5"}]', 'filter_op' => 'AND', 'created_date' => now(), 'last_modified_date' => now(),
                ]);
            }
        }
        [$a, $b, $c] = $ids;
        DB::enableQueryLog();
        DB::flushQueryLog();
        $rights = RoleRights::ofRoles([$a, $b, $c, $a, 999999]);
        $this->assertCount(1, DB::getQueryLog());
        DB::disableQueryLog();
        $this->assertSame($ids, array_keys($rights));
        $this->assertSame(['r', '', '', 'r'], [$rights[$a]->can(1, '_table/claim'), $rights[$a]->can(1, '_table/salary'), $rights[$b]->can(1, '_table/claim'), $rights[$c]->can(1)]);
        $this->assertTrue($rights[$a]->filtered(1, '_table/claim'));
        $this->assertFalse($rights[$a]->filtered(1, '_table/salary'));
        $this->assertSame('5', $rights[$c]->filters(1, '_table/x')['filters'][0]['value']);
        $all = RoleRights::ofRoles();
        $this->assertSame($rights[$a]->digest(), $all[$a]->digest());
        $this->assertSame([], RoleRights::ofRoles([]));

        // the way a call takes: from the cached role
        foreach ($ids as $id) {
            Session::put('role.services', Role::getCachedInfo($id, 'role_service_access_by_role_id'));
            foreach (['_table/claim', '_table/salary', '_table/claim/5', ''] as $asked) {
                $name = DB::table('service')->where('id', 1)->value('name');
                $this->assertSame((int)Session::getServicePermissions($name, $asked), $rights[$id]->allowed(1, $asked));
            }
            Cache::forget("role:$id");
        }
    }

    public function testFastEnoughForALargeSheet()
    {
        $rights = [];
        for ($i = 0; $i < 41; $i++) {
            $rights[] = RoleRights::of($this->generated(12));
        }
        $at = microtime(true);
        foreach ($rights as $one) {
            for ($t = 0; $t < 212; $t++) {
                $one->can(1 + $t % 2, "_table/table_$t");
            }
        }
        $this->assertLessThan(0.3, microtime(true) - $at);
    }
}
