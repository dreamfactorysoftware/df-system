<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Models\App;
use DreamFactory\Core\Models\Role;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Contracts\RulePart;
use DreamFactory\Core\System\Components\RuleParts;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/ChangeLogRecords.php';

/** A draft with roles, keys, a limit and covered columns, on a server that has df-masking and df-limits: all of it or nothing. */
class DraftWithDataTest extends ChangeLogRecords
{
    const PREFIX = 'draftdata';

    const MASKING = 'DreamFactory\Core\Masking\\';

    const TABLES = ['role', 'role_service_access', 'app', 'limits', 'dm_caller_column', 'dm_role_access', 'dm_activity', 'system_change_log'];

    private int $db;

    public function setUp(): void
    {
        parent::setUp();
        if (!class_exists(static::MASKING . 'Drafts\Apply') || !Schema::hasTable('dm_caller_column') || !Schema::hasTable('limits')) {
            $this->markTestSkipped('df-masking and df-limits are not on this server.');
        }
        (static::MASKING . 'Support\License')::resolveUsing(static fn() => 'GOLD');
        $this->db = (int)DB::table('service')->where('name', 'db')->value('id');
        foreach (['email' => ['email', 'identity'], 'ssn' => ['national_id', 'restricted'], 'note' => [null, null]] as $name => [$class, $tier]) {
            DB::table('dm_column')->insert([
                'service_id' => $this->db, 'table_name' => static::PREFIX . '_claim', 'column_name' => $name, 'verdict' => $class ? 'masked' : 'clear', 'class' => $class,
                'tier' => $tier, 'score' => 90, 'source' => 'detected', 'db_type' => 'varchar(40)', 'ordinal' => 1, 'scanned_at' => now(),
            ]);
        }
        DB::table('dm_scan')->insert(['status' => 'done', 'columns_done' => 3, 'finished_at' => now()]);
        $this->fresh();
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
        Cache::flush();
        if (Schema::hasTable('limits')) {
            DB::table('limits')->where('name', 'like', static::PREFIX . '%')->delete();
        }
        if (Schema::hasTable('dm_column')) {
            foreach (['dm_column', 'dm_caller_column'] as $table) {
                DB::table($table)->where('table_name', 'like', static::PREFIX . '%')->delete();
            }
            DB::table('dm_scan')->delete();
            DB::table('dm_activity')->delete();
        }
        parent::clean();
    }

    /** As a new request would begin: nothing kept in this process. */
    private function fresh(): void
    {
        foreach (['PolicyVersion::forget', 'Settings::flush', 'Access::forget', 'CallerColumns::forget', 'Caller::forget'] as $one) {
            call_user_func(static::MASKING . "Support\\$one");
        }
    }

    private function draft(): array
    {
        $line = fn(string $can) => [['service' => 'db', 'component' => '_table/' . static::PREFIX . '_claim/*', 'can' => $can]];
        $gets = fn(string $role, string $column, string $gets) => ['role' => $role, 'service' => 'db', 'table' => static::PREFIX . '_claim', 'column' => $column, 'gets' => $gets, 'why' => 'Letters'];

        return [
            'name'   => 'Claims for the branches',
            'roles'  => [
                ['ref' => 'r1', 'id' => null, 'name' => static::PREFIX . '_desk', 'access' => $line('r')],
                ['ref' => 'r2', 'id' => null, 'name' => static::PREFIX . '_batch', 'access' => $line('rcu')],
                ['ref' => 'r3', 'id' => $this->roleId, 'access' => $line('r')],
            ],
            'keys'   => [
                ['ref' => 'k1', 'id' => null, 'name' => static::PREFIX . '_deskkey', 'role' => 'r1'], ['ref' => 'k2', 'id' => null, 'name' => static::PREFIX . '_batchkey', 'role' => 'r2'],
            ],
            'limits' => [['role' => 'r2', 'calls' => 60, 'per' => 'minute']],
            'data'   => [$gets('r1', 'ssn', 'covered'), $gets('r2', 'ssn', 'covered'), $gets('r2', 'email', 'covered'), $gets('r3', 'ssn', 'covered')],
        ];
    }

    private function stored(): array
    {
        $out = [];
        foreach (self::TABLES as $table) {
            $out[$table] = !Schema::hasTable($table) ? [] : DB::table($table)->get()->map(static fn($row) => json_encode($row))->sort()->values()->all();
        }

        return $out;
    }

    /** What calls get of the columns, by the caches in use. */
    private function gets(int $role): string
    {
        $this->fresh();
        $values = (static::MASKING . 'Support\EffectiveValues')::live();
        $who = (static::MASKING . 'Support\Subject')::role($role);
        $out = '';
        foreach (['email' => 'identity', 'ssn' => 'restricted'] as $column => $tier) {
            $out .= $values->getsColumn($who, "$this->db\0" . static::PREFIX . "_claim\0$column", $tier) ? "$column " : "($column) ";
        }

        return trim($out);
    }

    private function calls(): void
    {
        foreach (DB::table('role')->where('name', 'like', static::PREFIX . '%')->pluck('id') as $id) {
            Role::getCachedInfo($id);
            $this->gets((int)$id);
        }
        foreach (DB::table('app')->where('name', 'like', static::PREFIX . '%')->get(['id', 'api_key']) as $app) {
            App::getCachedInfo($app->id, 'role_id');
            App::getAppIdByApiKey($app->api_key);
        }
    }

    /** A column nobody has decided about, given to one role: listed under it, and taken back alone. */
    public function testAColumnDecidedForOneRole()
    {
        DB::table('dm_column')->where('table_name', static::PREFIX . '_claim')->where('column_name', 'note')
            ->update(['verdict' => 'review', 'class' => 'free_text_pii', 'tier' => 'free_text']);
        DB::table('app')->where('role_id', $this->roleId)->update(['is_active' => true]);
        $this->fresh();
        $draft = $this->draft();
        $draft['data'] = [['gets' => 'real', 'column' => 'note'] + $draft['data'][0], ['role' => 'r3', 'gets' => 'covered'] + $draft['data'][0]];
        $check = $this->send(Verbs::POST, 'rule_draft/check', $draft);
        $this->assertSame(200, $this->status, json_encode($check));
        $note = array_values(array_filter($check['data']['columns'], static fn(array $one) => $one['role'] === 'r1' && $one['column'] === 'note'))[0];
        $this->assertSame([true, true, 'real'], [$note['undecided'], $note['decided'], $note['gets']]);
        $this->assertArrayNotHasKey('moved', $check['data']);
        $others = array_column($check['others'], null, 'caller');
        $this->assertSame(["key:$this->appId"], array_values(array_filter(array_keys($others), static fn(string $one) => str_starts_with($one, 'key:'))));
        $draft['for'] = array_keys($others);
        $again = $this->send(Verbs::POST, 'rule_draft/check', $draft);
        $this->assertSame([[], $check['seen']], [$again['others'], $again['seen']], 'whom it is for changes nothing in it');

        $draft['data'] = [$draft['data'][0]];
        $check = $this->send(Verbs::POST, 'rule_draft/check', $draft);
        $made = $this->send(Verbs::POST, 'rule_draft/apply', $draft + ['seen' => $check['seen']]);
        $this->assertSame(200, $this->status, json_encode($made));
        $stored = fn() => DB::table('dm_caller_column')->where('table_name', static::PREFIX . '_claim')->pluck('gets', 'who')->all();
        $role = ((array)$made['made'])['r1']['role_id'];
        $this->assertSame(["role:$role" => 'real'], $stored());
        $entry = DB::table('system_change_log')->where('action_id', $made['change_id'])->where('record_type', 'masking')->first();
        $this->assertStringContainsString('undecided', (string)$entry->changes);
        $trace = json_decode((string)DB::table('dm_activity')->whereNotNull('meta')->orderByDesc('id')->value('meta'), true)['trace'] ?? null;
        DB::table(ChangeLog::TABLE)->where('id', $entry->id)->update(['batch' => $trace]);
        $undone = $this->send(Verbs::POST, "change_log/$entry->id/undo", []);
        $this->assertSame(200, $this->status, json_encode($undone));
        $this->assertSame([], $stored());
    }

    public function testItIsLiveAsAWholeAndTakenBackAsAWhole()
    {
        $this->assertArrayHasKey('data', RuleParts::offering(RulePart::DRAFT));
        $this->calls();
        $before = $this->stored();
        $check = $this->send(Verbs::POST, 'rule_draft/check', $this->draft());
        $this->assertSame(200, $this->status, json_encode($check));
        $this->assertSame($before, $this->stored(), 'the check stores nothing');
        $this->assertSame([[], []], [$check['missing'], $check['needs']]);
        $this->assertSame(['r1', 'r2'], array_column($check['data']['new_roles'], 'role'));
        $this->assertSame(['r2'], array_column($check['data']['blocks'], 'role'));
        $this->assertFalse($check['ok']);

        $answer = $this->send(Verbs::POST, 'rule_draft/apply', $this->draft() + ['seen' => $check['seen']]);
        $this->assertSame(200, $this->status, json_encode($answer));
        $made = json_decode(json_encode($answer['made']), true);
        $this->assertSame(['email (ssn)', '(email) (ssn)', 'email (ssn)'], [$this->gets($made['r1']['role_id']), $this->gets($made['r2']['role_id']), $this->gets($this->roleId)]);
        $log = DB::table(ChangeLog::TABLE)->get();
        $this->assertSame([], $log->whereNull("action_id")->map(fn($r) => (array)$r)->values()->all());
        $this->assertSame([$answer['change_id']], $log->pluck('action_id')->unique()->values()->all());
        $this->assertContains('masking', $log->pluck('record_type')->map(static fn($type) => str_contains((string)$type, 'mask') ? 'masking' : $type)->all(), json_encode($log));

        // Data masking finds its part by the trace id of the request. A command line has none in the change log.
        $trace = json_decode((string)DB::table('dm_activity')->whereNotNull('meta')->orderByDesc('id')->value('meta'), true)['trace'] ?? null;
        DB::table(ChangeLog::TABLE)->where('action_id', $answer['change_id'])->update(['batch' => $trace]);
        $undone = $this->send(Verbs::POST, 'change_log/' . $log->max('id') . '/undo', null, ['whole' => 'true']);
        $this->assertSame(200, $this->status, json_encode($undone));
        $after = $this->stored();
        foreach (['app', 'limits', 'dm_caller_column', 'dm_role_access'] as $table) {
            $this->assertSame($before[$table], $after[$table], $table);
        }
        $this->assertSame(count($before['role']), count($after['role']));
        $this->assertSame('email ssn', $this->gets($this->roleId));
    }

    /** It breaks after each write in turn, those of data masking as well. */
    public function testWhereverItBreaksNothingIsLeft()
    {
        $draft = $this->draft();
        $draft['seen'] = $this->send(Verbs::POST, 'rule_draft/check', $draft)['seen'];
        $left = 0;
        $last = '';
        $broken = [];
        DB::listen(function (QueryExecuted $query) use (&$left, &$last) {
            if ($left > 0 && preg_match('/^\s*(insert|update|delete)/i', $query->sql) && !preg_match('/cache|system_change_log|alert_log|dm_activity/i', $query->sql) && --$left === 0) {
                $last = $query->sql;
                $this->calls();
                throw new \RuntimeException('It broke here.');
            }
        });
        $this->calls();
        $before = $this->stored();
        for ($n = 1; $n < 200; $n++) {
            $left = $n;
            $this->fresh();
            $answer = $this->send(Verbs::POST, 'rule_draft/apply', $draft);
            $broke = $left === 0;
            $left = 0;
            if (!$broke) {
                break;
            }
            $broken[] = $last;
            $this->assertGreaterThanOrEqual(400, $this->status, "write $n: $last");
            $this->assertSame($before, $this->stored(), "write $n: $last");
            $this->assertSame('email ssn', $this->gets($this->roleId), "write $n: $last");
            $this->assertSame(0, DB::transactionLevel());
        }
        $this->assertSame(200, $this->status, json_encode($answer));
        $this->assertNotEmpty(preg_grep('/dm_caller_column/', $broken));
        $this->assertNotEmpty(preg_grep('/limits/', $broken));
        $this->assertSame('email (ssn)', $this->gets($this->roleId));
    }
}
