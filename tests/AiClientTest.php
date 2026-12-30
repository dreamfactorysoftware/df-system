<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Statistics\InternalHop;
use DreamFactory\Core\System\Components\KeptDraft;
use DreamFactory\Core\Utility\Session;
use DreamFactory\Core\Utility\TraceId;
use Illuminate\Support\Facades\DB;

require_once __DIR__ . '/ChangeLogRecords.php';

/** What an AI client does with the administration tools: whose change it is, a draft for a person, taking back an agent. */
class AiClientTest extends ChangeLogRecords
{
    const PREFIX = 'aiclient';

    private const TRACE = 'trace-ai-client-1';

    /** What changed() answers here when no AI client is recorded: the tests run on the command line. */
    private const ANOTHER = ['command_line', null, 'console', 'Alex Admin'];

    protected function clean(): void
    {
        DB::table('service')->where('name', 'like', static::PREFIX . '%')->delete();
        parent::clean();
    }

    public function tearDown(): void
    {
        $this->through(null, null);
        request()->query->remove('change_id');
        parent::tearDown();
    }

    /** The calls that follow come through the MCP server with this id. */
    private function through(?int $service, ?string $client, string $origin = 'mcp', ?int $until = null): void
    {
        $headers = request()->headers;
        array_map($headers->remove(...), [InternalHop::HEADER, TraceId::HEADER, 'X-Mcp-Client-Name']);
        if ($service !== null) {
            $headers->set(TraceId::HEADER, self::TRACE);
            $headers->set(InternalHop::HEADER, InternalHop::mint(self::TRACE, $origin, $service, $until ?? time() + InternalHop::TTL));
        }
        if ($client !== null) {
            $headers->set('X-Mcp-Client-Name', $client);
        }
    }

    private function server(string $type): int
    {
        return (int)DB::table('service')->insertGetId(['name' => static::PREFIX . "_$type", 'label' => $type, 'type' => $type, 'is_active' => true]);
    }

    /** @return array{0: ?string, 1: ?string, 2: ?string, 3: ?string} origin, client, via and actor of the newest change */
    private function changed(): array
    {
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => uniqid('d')]);
        $entry = $this->entry();
        $action = $this->send(Verbs::GET, 'change_log', null, ['grouped' => 'true'])['resource'][0];
        $this->assertSame([$entry['origin'], $entry['client'], $entry['via']], [$action['origin'], $action['client'], $action['via']]);

        return [$entry['origin'], $entry['client'], $entry['via'], $entry['actor']];
    }

    public function testAChangeOfAnAiClientSaysSo()
    {
        $this->assertSame(self::ANOTHER, $this->changed());
        $admin = $this->server('system_mcp');
        $this->through($admin, 'Claude');
        $this->assertSame(['ai_client', 'Claude', null, 'Alex Admin'], $this->changed());
        $this->through($admin, null);
        $this->assertSame(['ai_client', null, null, 'Alex Admin'], $this->changed());
        $this->through($admin, "<b>Claude</b>\n " . str_repeat('x', 100));
        $this->assertSame('b Claude /b xxx', substr($this->changed()[1], 0, 15));
        $this->assertLessThanOrEqual(60, mb_strlen($this->entry()['client']));
    }

    public function testOnlyAnAdministrationServerWithAValidMarkCounts()
    {
        $admin = $this->server('system_mcp');
        $this->through(null, 'Claude');
        $this->assertSame(self::ANOTHER, $this->changed());
        $this->through($this->server('mcp'), 'Claude');
        $this->assertSame(self::ANOTHER, $this->changed());
        $this->through($admin, 'Claude', 'agent');
        $this->assertSame(self::ANOTHER, $this->changed());
        $this->through($admin, 'Claude', 'mcp', time() - 600);
        $this->assertSame(self::ANOTHER, $this->changed());
        $this->through($admin, 'Claude');
        request()->headers->set(TraceId::HEADER, 'another-trace');
        $this->assertSame(self::ANOTHER, $this->changed());
    }

    private function draft(): array
    {
        return [
            'name'    => 'Partner portal',
            'roles'   => [['ref' => 'r1', 'id' => null, 'name' => static::PREFIX . '_new', 'access' => [['service' => 'system', 'component' => 'app/*', 'can' => 'r']]]],
            'keys'    => [['ref' => 'k1', 'id' => null, 'name' => static::PREFIX . '_newkey', 'role' => 'r1']],
            'callers' => [['role' => 'r1', 'key' => 'k1', 'kind' => 'agent', 'name' => "Loan\nassistant"], ['role' => 'r9'], 'x'],
            'notes'   => ['Payments are left out.', '', 7],
            'seen'    => 'abc',
        ];
    }

    public function testADraftIsKeptForAPerson()
    {
        $this->through($this->server('system_mcp'), 'Claude');
        $answer = $this->send(Verbs::POST, 'rule_draft/keep', $this->draft());
        $this->assertSame(200, $this->status, json_encode($answer));
        $this->assertMatchesRegularExpression('/^[a-z0-9]{20}$/D', $answer['id']);
        $this->assertSame(0, DB::table('role')->where('name', static::PREFIX . '_new')->count());

        $this->through(null, null);
        $kept = $this->send(Verbs::GET, "rule_draft/{$answer['id']}");
        $this->assertSame(['state', 'draft', 'callers', 'notes', 'made_by', 'made_at', 'expires_at'], array_values(array_diff(array_keys($kept), ['id'])));
        $this->assertSame('open', $kept['state']);
        $this->assertSame(array_diff_key($this->draft(), ['callers' => 1, 'notes' => 1, 'seen' => 1]), $kept['draft']);
        $this->assertSame([['role' => 'r1', 'key' => 'k1', 'kind' => 'agent', 'name' => 'Loan assistant']], $kept['callers']);
        $this->assertSame(['Payments are left out.'], $kept['notes']);
        $this->assertSame(['name' => 'Alex Admin', 'client' => 'Claude', 'ai' => true], $kept['made_by']);

        // What was kept can be checked and made live as it is.
        $check = $this->send(Verbs::POST, 'rule_draft/check', $kept['draft']);
        $this->assertTrue($check['ok'] ?? null, json_encode($check));
        $this->send(Verbs::POST, 'rule_draft/apply', $kept['draft'] + ['seen' => $check['seen']]);
        $this->assertSame([200, 1], [$this->status, DB::table('role')->where('name', static::PREFIX . '_new')->count()]);

        $this->travel(KeptDraft::HOURS + 1)->hours();
        $this->send(Verbs::GET, "rule_draft/{$answer['id']}");
        $this->assertSame(404, $this->status);
    }

    public function testADraftIsUsedOnce()
    {
        $id = $this->send(Verbs::POST, 'rule_draft/keep', $this->draft())['id'];
        $draft = $this->send(Verbs::GET, "rule_draft/$id")['draft'];
        $check = $this->send(Verbs::POST, 'rule_draft/check', $draft);
        // Something was refused: it is still there to be made live.
        $this->send(Verbs::POST, 'rule_draft/apply', $draft + ['seen' => 'another', 'kept' => $id]);
        $this->assertSame([409, 'open'], [$this->status, $this->send(Verbs::GET, "rule_draft/$id")['state']]);
        $answer = $this->send(Verbs::POST, 'rule_draft/apply', $draft + ['seen' => $check['seen'], 'kept' => $id]);
        $this->assertSame(200, $this->status, json_encode($answer));

        $kept = $this->send(Verbs::GET, "rule_draft/$id");
        $this->assertSame(['used', 'Alex Admin', $answer['change_id']], [$kept['state'], $kept['used']['by'], $kept['used']['change_id']]);
        $this->assertSame([], array_intersect(['draft', 'notes', 'by'], array_keys($kept)));
        $again = ['name' => 'Another'] + $draft;
        $again['roles'][0]['name'] = static::PREFIX . '_new2';
        $again['keys'][0]['name'] = static::PREFIX . '_newkey2';
        $check = $this->send(Verbs::POST, 'rule_draft/check', $again);
        $refused = $this->send(Verbs::POST, 'rule_draft/apply', $again + ['seen' => $check['seen'], 'kept' => $id]);
        $this->assertSame([409, 'used'], [$this->status, $refused['error']['context']['code'] ?? null], json_encode($refused));
        $this->assertSame(0, DB::table('role')->where('name', static::PREFIX . '_new2')->count());
    }

    public function testALaterDraftTakesThePlaceOfOneOfTheSamePerson()
    {
        $first = $this->send(Verbs::POST, 'rule_draft/keep', $this->draft())['id'];
        $second = $this->send(Verbs::POST, 'rule_draft/keep', $this->draft() + ['replaces' => $first])['id'];
        $kept = $this->send(Verbs::GET, "rule_draft/$first");
        $this->assertSame(['replaced', $second], [$kept['state'], $kept['replaced_by']]);
        $this->assertArrayNotHasKey('draft', $kept);
        $kept = $this->send(Verbs::GET, "rule_draft/$second");
        $this->assertSame('open', $kept['state']);
        $this->assertArrayNotHasKey('replaces', $kept['draft']);

        // Another administrator opens it, and cannot put something else in its place.
        Session::setUserInfo(['id' => 987654, 'name' => 'Pat', 'email' => 'pat@test.com', 'is_sys_admin' => true]);
        $this->send(Verbs::POST, 'rule_draft/keep', $this->draft() + ['replaces' => $second]);
        $this->assertSame('open', $this->send(Verbs::GET, "rule_draft/$second")['state']);
    }

    public function testWhatIsNoDraftIsNotKeptAndOthersDoNotSeeIt()
    {
        $this->send(Verbs::POST, 'rule_draft/keep', ['roles' => 'x']);
        $this->assertSame(400, $this->status);
        $this->send(Verbs::POST, 'rule_draft/keep', ['name' => str_repeat('x', 400000)] + $this->draft());
        $this->assertSame(400, $this->status);
        foreach (['aaaaaaaaaaaaaaaaaaaa', 'no-id', '..'] as $id) {
            $this->send(Verbs::GET, "rule_draft/$id");
            $this->assertSame(404, $this->status);
        }
        $id = $this->send(Verbs::POST, 'rule_draft/keep', $this->draft())['id'];
        Session::flush();
        Session::setUserInfo(['id' => 2, 'name' => 'Pat', 'email' => 'pat@test.com', 'is_sys_admin' => false]);
        $this->send(Verbs::GET, "rule_draft/$id");
        $this->assertContains($this->status, [401, 403]);
    }

    /** @return array{0: int, 1: int, 2: int} ids of the MCP server, the role and the key, made in one action */
    private function agent(string $action): array
    {
        request()->query->set('change_id', $action);
        $role = $this->send(Verbs::POST, 'role', ['resource' => [['name' => static::PREFIX . '_new', 'is_active' => true]]])['resource'][0]['id'];
        $app = $this->send(Verbs::POST, 'app', ['resource' => [['name' => static::PREFIX . '_newkey', 'type' => 0, 'is_active' => true, 'role_id' => $role]]])['resource'][0]['id'];
        $made = $this->send(Verbs::POST, 'service', ['resource' => [['name' => static::PREFIX . '-server', 'label' => 'Loans', 'type' => 'mcp', 'is_active' => true, 'config' => []]]]);
        $server = $made['resource'][0]['id'] ?? $this->markTestSkipped('df-mcp-server is not here');
        $this->send(Verbs::PATCH, "role/$role", ['role_service_access_by_role_id' => [['service_id' => $server, 'component' => '*', 'verb_mask' => 1, 'requestor_mask' => 3]]]);
        request()->query->remove('change_id');

        return [$server, $role, $app];
    }

    private function newest(): array
    {
        return $this->send(Verbs::GET, 'change_log', null, ['grouped' => 'true', 'undo' => 'true'])['resource'][0];
    }

    public function testAnAgentGoesBackWithItsServer()
    {
        [$server, $role, $app] = $this->agent('agent-00001');
        $action = $this->newest();
        $this->assertSame([true, null], [$action['undo']['possible'], $action['undo']['reason']]);
        $this->assertEqualsCanonicalizing(['mcp', 'role', 'key'], array_column($action['undo']['removes'], 'type'));
        $this->send(Verbs::POST, "change_log/{$action['id']}/undo", null, ['whole' => 'true']);
        $this->assertSame(200, $this->status);
        $this->assertSame([0, 0, 0], [
            DB::table('service')->where('id', $server)->count(), DB::table('role')->where('id', $role)->count(), DB::table('app')->where('id', $app)->count(),
        ]);
    }

    public function testAClientDoesNotTakeBackTheServerItComesThrough()
    {
        $made = $this->send(Verbs::POST, 'service', ['resource' => [['name' => static::PREFIX . '-admin', 'label' => 'Admin', 'type' => 'system_mcp', 'is_active' => true, 'config' => []]]]);
        $server = $made['resource'][0]['id'] ?? $this->markTestSkipped('df-mcp-server is not here');
        $this->assertTrue($this->newest()['undo']['possible']);
        $this->through($server, 'Claude');
        $this->assertSame([false, 'in_use'], [$this->newest()['undo']['possible'], $this->newest()['undo']['reason']]);
    }

    public function testAServerThatOthersUseByNowStays()
    {
        [$server] = $this->agent('agent-00002');
        $action = $this->newest()['id'];
        $this->send(Verbs::PATCH, "role/$this->otherRoleId", ['role_service_access_by_role_id' => [['service_id' => $server, 'component' => '*', 'verb_mask' => 1, 'requestor_mask' => 3]]]);
        $answer = $this->send(Verbs::POST, "change_log/$action/undo", null, ['whole' => 'true']);
        $this->assertSame([409, 'in_use'], [$this->status, $answer['error']['context']['reason']]);
        $this->assertSame(1, DB::table('service')->where('id', $server)->count());
    }
}
