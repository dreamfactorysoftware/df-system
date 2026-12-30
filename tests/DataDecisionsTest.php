<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/ChangeLogRecords.php';

/** A question to somebody without an account, on a server that has df-masking: asked, answered, put live, in the change log. */
class DataDecisionsTest extends ChangeLogRecords
{
    const PREFIX = 'decisions';

    const MASKING = 'DreamFactory\Core\Masking\\';

    private int $db;

    private int $contact;

    public function setUp(): void
    {
        parent::setUp();
        if (!class_exists(static::MASKING . 'Decisions\Answers') || !Schema::hasTable('dm_question')) {
            $this->markTestSkipped('df-masking is not on this server.');
        }
        (static::MASKING . 'Support\License')::resolveUsing(static fn() => 'GOLD');
        $this->db = (int)DB::table('service')->where('name', 'db')->value('id');
        foreach (['email' => ['email', 'identity'], 'other_email' => ['email', 'identity'], 'ssn' => ['national_id', 'restricted']] as $name => [$class, $tier]) {
            DB::table('dm_column')->insert([
                'service_id' => $this->db, 'table_name' => static::PREFIX . '_claim', 'column_name' => $name, 'verdict' => 'masked', 'class' => $class,
                'tier' => $tier, 'score' => 90, 'source' => 'detected', 'db_type' => 'varchar(40)', 'ordinal' => 1, 'scanned_at' => now(),
            ]);
        }
        DB::table('role_service_access')->insert(['role_id' => $this->roleId, 'service_id' => $this->db, 'component' => '_table/*', 'verb_mask' => 1, 'requestor_mask' => 1]);
        DB::table('dm_scan')->insert(['status' => 'done', 'columns_done' => 3, 'finished_at' => now()]);
        $this->fresh();
        $this->contact = $this->send(Verbs::POST, 'contact', ['name' => static::PREFIX . ' Anna Berg'])['id'];
        $this->send(Verbs::PUT, 'data_decision/decider', ['service' => 'db', 'contact_ids' => [$this->contact]]);
        $this->assertSame(200, $this->status);
        $this->forget();
    }

    public function tearDown(): void
    {
        if (class_exists(static::MASKING . 'Support\License')) {
            (static::MASKING . 'Support\License')::resolveUsing(null);
        }
        parent::tearDown();
    }

    protected function clean(): void
    {
        \Illuminate\Support\Facades\Cache::flush();
        foreach (['dm_column', 'dm_caller_column'] as $table) {
            Schema::hasTable($table) && DB::table($table)->where('table_name', 'like', static::PREFIX . '%')->delete();
        }
        foreach (['dm_scan', 'dm_activity', 'dm_decider', 'dm_question', 'dm_question_link', 'dm_yes'] as $table) {
            Schema::hasTable($table) && DB::table($table)->delete();
        }
        DB::table('system_contact')->where('name', 'like', static::PREFIX . '%')->delete();
        parent::clean();
    }

    private function fresh(): void
    {
        foreach (['PolicyVersion::forget', 'Settings::flush', 'Access::forget', 'CallerColumns::forget', 'Caller::forget'] as $one) {
            call_user_func(static::MASKING . "Support\\$one");
        }
    }

    protected function send(string $verb, string $path, $payload = null, array $query = []): array
    {
        $this->fresh();

        return parent::send($verb, $path, $payload, $query);
    }

    /** As somebody without a session, for this one request. */
    private function byLink(string $path, array $payload): array
    {
        Session::flush();
        $answer = $this->send(Verbs::POST, "data_decision/$path", $payload);
        $this->signIn();

        return $answer;
    }

    private function gets(string $column): bool
    {
        $this->fresh();

        return (static::MASKING . 'Support\EffectiveValues')::live()->getsColumn(
            (static::MASKING . 'Support\Subject')::role($this->roleId),
            "$this->db\0" . static::PREFIX . "_claim\0$column",
            'identity'
        );
    }

    /** Data masking finds its part by the trace id of the request. A command line has none in the change log. */
    private function traced(): void
    {
        $trace = json_decode((string)DB::table('dm_activity')->where('kind', 'access')->orderByDesc('id')->value('meta'), true)['trace'] ?? null;
        DB::table(ChangeLog::TABLE)->update(['batch' => $trace]);
    }

    private function ask(): array
    {
        $asked = $this->send(Verbs::POST, 'data_decision/question', ['service' => 'db', 'contact_id' => $this->contact, 'what_for' => 'Letters', 'items' => [
            ['who' => "role:$this->roleId", 'kind' => 'email', 'columns' => [static::PREFIX . '_claim.email'], 'ask' => 'real'],
        ]]);
        $this->assertSame(201, $this->status, json_encode($asked));

        return $asked;
    }

    private function cover(): void
    {
        $this->send(Verbs::PATCH, 'data_masking/callers', ['changes' => [['who' => "role:$this->roleId", 'columns' => [
            ['service' => 'db', 'table' => static::PREFIX . '_claim', 'column' => 'email', 'values' => 'masked'], ['service' => 'db', 'table' => static::PREFIX . '_claim', 'column' => 'other_email', 'values' => 'masked'],
        ]]]]);
        $this->assertSame(200, $this->status);
        $this->forget();
        DB::table('dm_activity')->delete(); // all requests of a test have one trace id
    }

    public function testMoreThanNowIsPutLiveByAnAdministrator()
    {
        $this->cover();
        $asked = $this->ask();
        $open = $this->byLink('open', ['token' => $asked['link']['token']]);
        $this->assertSame([200, static::PREFIX . ' Anna Berg', 'Alex Admin', 'covered'], [$this->status, $open['for'], $open['asked_by'], $open['items'][0]['today']]);
        $said = ['token' => $asked['link']['token'], 'answers' => [['item' => 1, 'answer' => 'real', 'why' => 'Letters need it']]];
        $answer = $this->byLink('answer', $said);
        $this->assertSame([200, false, 'administrator'], [$this->status, $answer['applied'], $answer['waits_for']]);
        $this->assertFalse($this->gets('email'));
        $entry = $this->send(Verbs::GET, 'change_log', null, ['type' => 'decision'])['resource'][0];
        $this->assertSame([null, static::PREFIX . ' Anna Berg', 'answer'], [$entry['actor_id'], $entry['actor'], $entry['origin']]);

        $this->forget();
        $live = $this->send(Verbs::POST, "data_decision/question/{$asked['id']}/apply");
        $this->assertSame([200, true, true, false], [$this->status, $live['applied'], $this->gets('email'), $this->gets('other_email')], json_encode($live));
        $this->traced();
        $log = $this->send(Verbs::GET, 'change_log', null, ['undo' => 'true'])['resource'];
        $this->assertContains('masking', array_column($log, 'type'));
        $this->assertSame(['Alex Admin'], array_values(array_unique(array_column($log, 'actor'))));
        $this->assertStringContainsString('Anna Berg', json_encode($log), 'the log names both');

        $masking = array_values(array_filter($log, static fn($one) => $one['type'] === 'masking'))[0];
        $this->assertTrue($masking['undo']['possible'], json_encode($masking));

        $this->send(Verbs::POST, "change_log/{$masking['id']}/undo");
        $this->assertSame([200, false], [$this->status, $this->gets('email')]);

        $again = $this->byLink('answer', $said);
        $this->assertSame([410, 'answered'], [$this->status, $again['error']['context']['code']]);
        $yes = $this->send(Verbs::GET, 'data_decision')['yes'][0];
        $this->assertSame(['Letters need it', 1, false], [$yes['why'], $yes['columns'], $yes['still_so']]);
    }

    /** Less than now acts at once, in the name of the person, and can be taken back like any change. */
    public function testLessThanNowActsAtOnce()
    {
        $asked = $this->ask();
        $this->forget();
        $answer = $this->byLink('answer', ['token' => $asked['link']['token'], 'answers' => [['item' => 1, 'answer' => 'covered']]]);
        $this->assertSame([200, true, false, true], [$this->status, $answer['applied'], $this->gets('email'), $this->gets('other_email')], json_encode($answer));
        $this->traced();
        $log = $this->send(Verbs::GET, 'change_log', null, ['undo' => 'true'])['resource'];
        $this->assertSame([static::PREFIX . ' Anna Berg'], array_values(array_unique(array_column($log, 'actor'))));
        $this->assertSame(1, count(array_unique(array_column($log, 'action_id'))));
        $masking = array_values(array_filter($log, static fn($one) => $one['type'] === 'masking'))[0];
        $this->assertTrue($masking['undo']['possible'], json_encode($masking));
        $this->send(Verbs::POST, "change_log/{$masking['id']}/undo", null, ['whole' => 'true']);
        $this->assertSame([200, true], [$this->status, $this->gets('email')]);
        $this->assertFalse($this->send(Verbs::GET, 'data_decision')['yes'][0]['still_so'], 'what was said stays, and it is not so any more');
    }

    public function testWithoutASessionOnlyTheLink()
    {
        $asked = $this->ask();
        foreach (['question', "question/{$asked['id']}/link", "question/{$asked['id']}/apply", 'yes', 'decider'] as $path) {
            $this->byLink($path, ['service' => 'db', 'contact_id' => $this->contact]);
            $this->assertSame(403, $this->status, $path);
        }
        $this->byLink('open', ['token' => 'nothing']);
        $this->assertSame(404, $this->status);
        $this->byLink('open', []);
        $this->assertSame(400, $this->status);
        config(['df.login_attempts.max_attempts_per_ip' => 3]);
        foreach ([404, 404, 429] as $status) { // one was wrong above
            $this->byLink('answer', ['token' => 'nothing', 'answers' => []]);
            $this->assertSame($status, $this->status);
        }
        $this->byLink('open', ['token' => $asked['link']['token']]);
        $this->assertSame(429, $this->status);
    }

    /** A draft hands over why somebody gets real values. */
    public function testTheReasonsOfADraft()
    {
        $draft = ['name' => 'Desk', 'roles' => [['ref' => 'r1', 'id' => $this->roleId]], 'data' => [
            ['role' => 'r1', 'service' => 'db', 'table' => static::PREFIX . '_claim', 'column' => 'email', 'gets' => 'covered'],
            ['role' => 'r1', 'service' => 'db', 'table' => static::PREFIX . '_claim', 'column' => 'other_email', 'gets' => 'real', 'why' => 'Letters', 'until' => gmdate('Y-m-d', strtotime('+90 days'))],
        ]];
        $check = $this->send(Verbs::POST, 'rule_draft/check', $draft);
        $this->assertSame(200, $this->status, json_encode($check));
        $made = $this->send(Verbs::POST, 'rule_draft/apply', $draft + ['seen' => $check['seen']]);
        $this->assertSame(200, $this->status, json_encode($made));
        $yes = $this->send(Verbs::GET, 'data_decision')['yes'];
        $this->assertSame([['Letters', 1, 'Alex Admin', true]], array_map(static fn($one) => [$one['why'], $one['columns'], $one['by'], $one['still_so']], $yes));
        $this->assertFalse($this->gets('email'));
    }
}
