<?php

use DreamFactory\Core\System\Components\RuleTries;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/RuleTryRecords.php';

/** system/rule_try */
class RuleTryTest extends \DreamFactory\Core\Testing\TestCase
{
    use RuleTryRecords;

    protected $serviceId = 'system';

    private int $claims;
    private int $lending;
    private int $north;

    public function setUp(): void
    {
        parent::setUp();
        $this->begin();
        $this->claims = $this->api('claims', 'sqlite', ['claim', 'salary']);
        $this->lending = $this->api('lending', 'sqlite', ['loan']);
        $this->north = $this->key('rsx_North', $this->role('branch', [[$this->claims, '_table/claim/*', 1]]));
        $this->serve(static fn(string $api, string $table, ?string $key) => $key === null ? 401 : ($table === 'claim' ? 200 : 403));
        Carbon::setTestNow('2026-12-27 06:00:00');
        RuleTries::run('2026-12-27');
        Carbon::setTestNow('2026-12-28 06:00:00');
        RuleTries::run('2026-12-28');
    }

    public function tearDown(): void
    {
        $this->end();
        parent::tearDown();
    }

    private function ask(array $query = [], int $status = 200): array
    {
        $answer = $this->makeRequest('GET', 'rule_try', $query);
        $this->assertSame($status, $answer->getStatusCode(), json_encode($answer->getContent()));

        return json_decode(json_encode($answer->getContent()), true);
    }

    public function testTheAnswer()
    {
        $answer = $this->ask();
        $results = $answer['results'];
        unset($answer['results']);
        $this->assertSame([
            'day' => '2026-12-28', 'state' => 'done', 'started_at' => '2026-12-28T06:00:00Z', 'ended_at' => '2026-12-28T06:00:00Z', 'not_tried_why' => [],
            'callers' => 1, 'allowed_ok' => 1, 'refusals_ok' => 4, 'wrong' => 0, 'limited' => 0, 'not_tried' => 0, 'hidden' => 0,
        ], $answer);
        $this->assertSame(['caller' => 'nokey', 'service' => 'rsx_claims', 'table' => 'claim', 'want' => 'refusal', 'status' => 401, 'result' => 'as_it_should', 'at' => '2026-12-28T06:00:00Z'], $results[0]);
        $sheet = $this->sheet();
        $this->assertSame(self::by($sheet['roles'], 'name')['rsx_branch']['rights'], $results[4]['rights'], 'the digest the sheet has');
        $this->assertContains($results[4]['caller'], array_column($sheet['callers'], 'id'));
        $this->assertStringContainsString('"not_tried_why":{}', json_encode($this->makeRequest('GET', 'rule_try')->getContent()));
    }

    public function testADay()
    {
        $this->assertSame('2026-12-27', $this->ask(['day' => '2026-12-27'])['day']);
        $error = $this->ask(['day' => '2026-12-26'], 404)['error'];
        $this->assertSame(['code' => 'not_recorded', 'first' => '2026-12-27'], $error['context']);
        $this->assertSame('day', $this->ask(['day' => 'yesterday'], 400)['error']['context']['code']);
        DB::table(RuleTries::RUNS)->delete();
        $this->assertSame(['code' => 'not_recorded', 'first' => null], $this->ask([], 404)['error']['context']);
        $this->assertSame(404, $this->makeRequest('GET', 'rule_try/12')->getStatusCode());
        $this->assertGreaterThanOrEqual(400, $this->makeRequest('POST', 'rule_try', [], ['x' => 1])->getStatusCode());
    }

    public function testARunWithoutAnEnd()
    {
        DB::table(RuleTries::RUNS)->insert(['day' => '2026-12-29', 'state' => 'running', 'started_at' => '2026-12-29 06:00:00']);
        Carbon::setTestNow('2026-12-29 06:01:00');
        $this->assertSame('2026-12-28', $this->ask()['day'], 'the last one that ended');
        $running = $this->ask(['day' => '2026-12-29']);
        $this->assertSame(['running', null, 0], [$running['state'], $running['ended_at'], $running['callers']]);
        Carbon::setTestNow('2026-12-29 06:30:00');
        $this->assertSame(['2026-12-29', 'stopped'], [$this->ask()['day'], $this->ask()['state']]);
    }

    /** Some databases give the number of a deleted key to the next new one. */
    public function testANumberGivenAgain()
    {
        DB::table('app')->where('id', $this->north)->update(['created_date' => '2026-12-28 09:00:00']);
        $this->assertSame(['nokey'], array_values(array_unique(array_column($this->ask()['results'], 'caller'))));
    }

    public function testARestrictedAdministrator()
    {
        $system = (int)DB::table('service')->where('name', 'system')->value('id');
        $this->signIn(true, [[$system, 'rule_try/*', 1]]);
        $answer = $this->ask();
        $this->assertSame([[], 5, 4], [$answer['results'], $answer['hidden'], $answer['refusals_ok']]);

        $this->signIn(true, [[$system, 'rule_try/*', 1], [$this->claims, '_table/claim/*', 1]]);
        $answer = $this->ask();
        $this->assertSame([['nokey', 'claim']], array_map(static fn(array $row) => [$row['caller'], $row['table']], $answer['results']));
        $this->assertSame(4, $answer['hidden']);
        $this->assertStringNotContainsString('salary', json_encode($answer));

        $this->signIn(true, [[$system, 'rule_try/*', 1], [$system, 'service/*', 1], [$system, 'app/*', 1]]);
        $this->assertSame([5, 0], [count($this->ask()['results']), $this->ask()['hidden']]);
        $this->signIn(false, [[$system, '*', 31]]);
        $this->ask([], 403);
    }
}
