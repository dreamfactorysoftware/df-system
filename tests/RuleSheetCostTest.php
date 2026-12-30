<?php

use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/RuleSheetRecords.php';

/** The sheet of a large server: number of queries and time. */
class RuleSheetCostTest extends \DreamFactory\Core\Testing\TestCase
{
    use RuleSheetRecords;

    const QUERIES = 12;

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

    private function server(int $apis, int $tables, int $roles, int $keysPerRole): void
    {
        DB::transaction(function () use ($apis, $tables, $roles, $keysPerRole) {
            $ids = [];
            for ($i = 0; $i < $apis; $i++) {
                $of = intdiv($tables, $apis) + ($i < $tables % $apis ? 1 : 0);
                $ids[] = $this->api("db$i", 'sqlite', array_map(static fn(int $n) => "table_{$i}_$n", range(1, $of)));
            }
            for ($r = 0; $r < $roles; $r++) {
                $lines = [];
                for ($i = 0; $i < 3; $i++) {
                    $n = ($r + $i) % $apis;
                    $lines[] = [$ids[$n], $i ? '_table/*' : '*', 1];
                    $lines[] = [$ids[$n], "_table/table_{$n}_1", 0];
                    $lines[] = [$ids[$n], "_table/table_{$n}_2/*", 15, 1, [['name' => 'branch', 'operator' => '=', 'value' => $r]]];
                }
                $role = $this->role("r$r", $lines);
                for ($k = 0; $k < $keysPerRole; $k++) {
                    $this->key("rsx_key_{$r}_$k", $role);
                }
            }
        });
        $this->sheet(); // settings of the APIs are kept for a while, as on a server in use
    }

    /** @return array{0: array, 1: float, 2: int} the sheet, the best time of three and the number of queries */
    private function measured(array $ask): array
    {
        $best = INF;
        for ($i = 0; $i < 3; $i++) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $start = microtime(true);
            $sheet = $this->sheet($ask);
            $best = min($best, microtime(true) - $start);
        }
        $queries = count(DB::getQueryLog());
        DB::disableQueryLog();
        fwrite(STDERR, sprintf("\n%s: %.3f s, %d queries, %d kB\n", json_encode($ask), $best, $queries, strlen(json_encode($sheet)) / 1024));

        return [$sheet, $best, $queries];
    }

    public function testFourteenApisWithFortyOneCallers()
    {
        $this->server(14, 212, 41, 1);
        [$sheet, $time, $queries] = $this->measured(['tables' => true]);
        $this->assertCount(212, $sheet['tables']);
        $this->assertCount(41, $sheet['callers']);
        $this->assertSame([8692, false], [$sheet['meta']['cells'], $sheet['meta']['too_large']]);
        $this->assertLessThanOrEqual(self::QUERIES, $queries);
        $this->assertLessThan(0.3, $time);
    }

    public function testALargeOneStaysFolded()
    {
        $this->server(40, 5000, 200, 1);
        [$sheet, $time, $queries] = $this->measured(['tables' => true]);
        $this->assertSame([1000000, true], [$sheet['meta']['cells'], $sheet['meta']['too_large']]);
        $this->assertArrayNotHasKey('tables', $sheet);
        $this->assertCount(200, $sheet['roles']);
        $this->assertLessThanOrEqual(self::QUERIES, $queries);
        $this->assertLessThan(1.5, $time);

        [$sheet, , $queries] = $this->measured(['service' => 'rsx_db3', 'limit' => 1000]);
        $this->assertCount(125, $sheet['tables']);
        $this->assertLessThanOrEqual(self::QUERIES, $queries);
        [$sheet] = $this->measured(['q' => 'table_3']);
        $this->assertCount(200, $sheet['tables'], 'a page');
        $this->assertGreaterThan(200, $sheet['meta']['count']);
    }
}
