<?php

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/RuleSheetRecords.php';

/** What an administrator with a role sees of the sheet: the names it may read elsewhere, and the number of the rest. */
class RuleSheetScopeTest extends \DreamFactory\Core\Testing\TestCase
{
    use RuleSheetRecords;

    protected $serviceId = 'system';

    private int $system;
    private int $claims;
    private int $branch;

    public function setUp(): void
    {
        parent::setUp();
        $this->forget();
        $this->system = (int)DB::table('service')->where('name', 'system')->value('id');
        $this->claims = $this->api('claims', 'sqlite', ['claim', 'policy', 'secret_plan']);
        $lending = $this->api('lending', 'sqlite', ['loan']);
        $this->api('rates', 'rws');
        $this->branch = $this->role('branch', [[$this->claims, '*', 1], [$this->claims, '_proc/payroll', 2], [$this->claims, '_proc/total', 2], [$lending, '*', 31]]);
        $key = $this->key('rsx_Northkey', $this->branch);
        $this->gives($this->person('Dora'), $key, $this->branch);
    }

    public function tearDown(): void
    {
        $this->leave();
        parent::tearDown();
    }

    private function assertNotNamed(array $names, array $sheet): void
    {
        foreach ($names as $name) {
            $this->assertStringNotContainsStringIgnoringCase($name, json_encode($sheet));
        }
    }

    public function testNothingButNumbers()
    {
        $this->signIn();
        $all = $this->sheet(['tables' => true]);
        $this->signIn(true, [[$this->system, 'rule_sheet/*', 1]]);
        foreach ([[], ['tables' => true], ['q' => 'l']] as $ask) {
            $sheet = $this->sheet($ask);
            $this->assertSame([[], [], []], [$sheet['apis'], $sheet['roles'], $sheet['callers']]);
            $this->assertSame([
                'apis' => count($all['apis']), 'roles' => count($all['roles']), 'callers' => count($all['callers']), 'tables' => 0,
            ], $sheet['hidden']);
            $this->assertSame(count($all['admins']), $sheet['admins']);
            $this->assertNotNamed(['rsx', 'claims', 'loan', 'secret_plan', 'payroll', 'Dora', 'Alex Admin'], $sheet);
        }
        foreach ([['service' => 'rsx_claims'], ['role' => $this->branch]] as $ask) {
            try {
                $this->sheet($ask);
                $this->fail('not shown');
            } catch (\DreamFactory\Core\Exceptions\RestException $e) {
                $this->assertSame(404, $e->getStatusCode(), 'the same answer as for one that is not there');
            }
        }
    }

    public function testApisTheOwnRoleCanUse()
    {
        $this->signIn(true, [[$this->system, 'role/*', 1], [$this->claims, '_table/claim/*', 1], [$this->claims, '_proc/total', 2]]);
        $sheet = $this->sheet(['tables' => true]);
        $this->assertSame(['rsx_claims'], array_column($sheet['apis'], 'service'));
        $this->assertSame(['claim'], array_column($sheet['tables'], 'table'));
        $this->assertSame(1, $sheet['apis'][0]['tables']);
        $this->assertSame(1, $sheet['apis'][0]['roles'][$this->branch]['r']);
        $this->assertSame(2, $sheet['hidden']['tables']);
        $this->assertSame(['_proc/total'], array_column($sheet['other'], 'component'));
        $this->assertContains('rsx_branch', array_column($sheet['roles'], 'name'));
        $this->assertNotNamed(['lending', 'loan', 'policy', 'secret_plan', 'payroll', 'Northkey', 'Dora'], $sheet);
    }

    public function testEachListByItself()
    {
        $this->signIn(true, [[$this->system, 'app/*', 1], [$this->system, 'service/', 1]]);
        $sheet = $this->sheet(['tables' => true]);
        $this->assertContains('secret_plan', array_column($sheet['tables'], 'table'));
        $this->assertContains('rsx_Northkey', array_column($sheet['callers'], 'name'));
        $this->assertSame([], $sheet['roles']);
        $this->assertGreaterThan(0, $sheet['hidden']['roles']);
        $this->assertSame([1, 0], [$sheet['hidden']['callers'], $sheet['hidden']['apis']]);
        $this->assertNotNamed(['Dora', 'rsx_branch'], $sheet);

        $this->signIn(true, [[$this->system, '*', 1]]);
        $sheet = $this->sheet();
        $this->assertContains('Dora', array_column($sheet['callers'], 'name'));
        $this->assertSame(['apis' => 0, 'roles' => 0, 'callers' => 0, 'tables' => 0], $sheet['hidden']);
        $this->assertIsInt($sheet['admins']);
    }
}
