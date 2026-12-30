<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Models\App as AppModel;
use DreamFactory\Core\Models\Role as RoleModel;
use DreamFactory\Core\Models\User as UserModel;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/ChangeLogRecords.php';

/**
 * POST system/change_log/{id}/undo, `undo` with GET system/change_log, and GET system/user/{id}/reach.
 */
class ChangeLogUndoTest extends ChangeLogRecords
{
    public function testFieldsOfRecords()
    {
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second', 'is_active' => false]);
        $entry = $this->entry();
        $this->assertSame(['possible' => true, 'reason' => null], $entry['undo']);
        $answer = $this->undo($entry['id']);
        $this->assertSame([true, $entry['id'], 'role', $this->roleId], [$answer['undone'], $answer['id'], $answer['type'], $answer['record_id']]);
        $this->assertSame(['First', true], [$this->role()['description'], $this->role()['is_active']]);

        // It is an entry of its own, which can be taken back too; the first one cannot any more.
        $back = $this->entry();
        $this->assertNotSame($entry['id'], $back['id']);
        $this->assertEqualsCanonicalizing($answer['changes'], $back['changes']);
        $this->assertSame('changed_since', $this->refused($entry['id']));
        $this->undo($back['id']);
        $this->assertSame('Second', $this->role()['description']);
    }

    public function testTheRoleOfAKey()
    {
        $this->send(Verbs::PATCH, "app/$this->appId", ['role_id' => $this->otherRoleId]);
        $entry = $this->entry();
        $this->undo($entry['id']);
        $this->assertSame($this->roleId, (int)DB::table('app')->where('id', $this->appId)->value('role_id'));

        $this->send(Verbs::PATCH, "app/$this->appId", ['role_id' => $this->otherRoleId]);
        $entry = $this->entry();
        DB::table('role')->where('id', $this->roleId)->delete();
        $this->assertSame('gone', $this->refused($entry['id']));
        DB::table('app')->where('id', $this->appId)->delete();
        $this->assertSame('gone', $this->refused($entry['id']));
    }

    public function testAccessRows()
    {
        $service = (int)DB::table('service')->where('name', 'system')->value('id');
        $row = ['service_id' => $service, 'component' => 'app/*', 'verb_mask' => 1, 'requestor_mask' => 1, 'filters' => [], 'filter_op' => 'AND'];
        $related = 'role_service_access_by_role_id';
        $this->send(Verbs::PATCH, "role/$this->roleId", [$related => [$row]]);
        $added = $this->entry();
        $given = $this->access();
        $this->assertCount(1, $given);
        $this->undo($added['id']);
        $this->assertSame([], $this->access());

        // A call that leaves out what has a default.
        $this->send(Verbs::PATCH, "role/$this->roleId", [$related => [array_diff_key(['component' => 'role/*'] + $row, ['filters' => 1, 'filter_op' => 1])]]);
        $this->assertSame(['possible' => true, 'reason' => null], $this->entry()['undo']);
        $this->undo($this->entry()['id']);
        $this->assertSame([], $this->access());
        $this->send(Verbs::PATCH, "role/$this->roleId", [$related => [$row]]);
        $this->undo($this->entry()['id']);
        // Taken out, and put back as a new row.
        $removed = $this->entry();
        $this->undo($removed['id']);
        $this->assertEquals($given, $this->access());

        // Changed and one more: both at once.
        $id = $this->role()[$related][0]['id'];
        $this->send(Verbs::PATCH, "role/$this->roleId", [$related => [['id' => $id, 'verb_mask' => 31], ['component' => 'role/*'] + $row]]);
        $this->assertCount(2, $this->access());
        $both = $this->entry();
        $this->undo($both['id']);
        $this->assertEquals($given, $this->access());

        // Somebody added the same again meanwhile.
        $this->send(Verbs::PATCH, "role/$this->roleId", [$related => [['id' => $id, 'role_id' => null]]]);
        $removed = $this->entry();
        $this->send(Verbs::PATCH, "role/$this->roleId", [$related => [$row]]);
        $this->assertSame('changed_since', $this->refused($removed['id']));
        $this->assertCount(1, $this->access());
    }

    /** A form that is saved a second time sends the row it added without the id it has by now. */
    public function testAccessRowsSavedOnceMoreWithoutAChange()
    {
        $row = ['service_id' => 1, 'component' => 'user/', 'verb_mask' => 1, 'requestor_mask' => 1, 'filters' => [], 'filter_op' => 'AND'];
        $this->send(Verbs::PATCH, "role/$this->roleId", ['role_service_access_by_role_id' => [$row]]);
        $entry = $this->entry();
        $first = $this->role()['role_service_access_by_role_id'][0]['id'];
        $again = [['id' => $first, 'role_id' => null], $row];
        $this->send(Verbs::PATCH, "role/$this->roleId", ['role_service_access_by_role_id' => $again]);
        $this->assertNotSame($first, $this->role()['role_service_access_by_role_id'][0]['id']);

        $this->assertSame($entry['id'], $this->entry()['id'], 'a save without a change is no entry');
        $this->assertTrue($this->entry()['undo']['possible']);
        $this->undo($entry['id']);
        $this->assertSame([], $this->access());
    }

    public function testTheRoleOfAPerson()
    {
        $user = UserModel::create(['name' => 'Jordan Lee', 'email' => static::PREFIX . '@test.com', 'is_active' => true]);
        $this->forget();
        $relation = 'user_to_app_to_role_by_user_id';
        $roleOf = fn() => DB::table('user_to_app_to_role')->where('user_id', $user->id)->pluck('role_id')->map(fn($id) => (int)$id)->all();
        $this->send(Verbs::PATCH, "user/$user->id", [$relation => [['app_id' => $this->appId, 'role_id' => $this->roleId]]]);
        $given = $this->entry();
        $row = DB::table('user_to_app_to_role')->where('user_id', $user->id)->value('id');
        $this->send(Verbs::PATCH, "user/$user->id", [$relation => [['id' => $row, 'app_id' => $this->appId, 'role_id' => $this->otherRoleId]]]);
        $this->assertSame('changed_since', $this->refused($given['id']));
        $this->undo($this->entry()['id']);
        $this->assertSame([$this->roleId], $roleOf());
    }

    public function testWhatTheLogDoesNotHold()
    {
        $this->send(Verbs::PATCH, "app/$this->appId", ['api_key' => str_repeat('b', 64)]);
        $this->assertSame([['possible' => false, 'reason' => 'not_kept'], 'not_kept'], [$this->entry()['undo'], $this->refused($this->entry()['id'])]);
        $this->send(Verbs::POST, 'role', ['resource' => [['name' => static::PREFIX . '_new']]]);
        $this->assertSame('not_kept', $this->refused($this->entry()['id']));
        $this->assertArrayNotHasKey('undo', $this->send(Verbs::GET, 'change_log')['resource'][0]);
        $this->undo(999999999);
        $this->assertSame(404, $this->status);
    }

    public function testANewerChangeOfTheSameFieldThatEndedAlike()
    {
        foreach (['Second', 'First', 'Second'] as $text) {
            $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => $text]);
        }
        $entries = $this->send(Verbs::GET, 'change_log', null, ['undo' => 'true'])['resource'];
        $this->assertSame([true, false, false], array_column(array_column($entries, 'undo'), 'possible'));
        $this->assertSame('changed_since', $this->refused($entries[2]['id']));

        // Another field of the record is no matter.
        $this->send(Verbs::PATCH, "role/$this->roleId", ['is_active' => false]);
        $this->undo($entries[0]['id']);
        $this->assertSame(['First', false], [$this->role()['description'], $this->role()['is_active']]);
    }

    public function testAnswersWhatTheRecordAnswers()
    {
        // The name is taken by now, so that the record refuses it.
        $this->send(Verbs::PATCH, "role/$this->roleId", ['name' => static::PREFIX . '_renamed']);
        $id = $this->entry()['id'];
        RoleModel::create(['name' => static::PREFIX . '_role', 'is_active' => true]);
        $answer = $this->undo($id);
        $this->assertGreaterThanOrEqual(400, $this->status, json_encode($answer));
        $this->assertArrayNotHasKey('undone', $answer);
        $this->assertSame(static::PREFIX . '_renamed', DB::table('role')->where('id', $this->roleId)->value('name'));
    }

    public function testNeedsTheSameRightAsTheChange()
    {
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
        $id = $this->entry()['id'];
        $service = (int)DB::table('service')->where('name', 'system')->value('id');
        // An administrator who may use the change log and only read roles.
        $rows = [['change_log/*', 3], ['role/*', 1]];
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'email' => 'admin@test.com', 'is_sys_admin' => false]);
        session()->put('user.is_sys_admin', true);
        Session::put('role', ['id' => $this->otherRoleId, 'is_active' => true, 'services' => array_map(fn($r) => [
            'service_id' => $service, 'service' => 'system', 'component' => $r[0], 'verb_mask' => $r[1], 'requestor_mask' => 3, 'filters' => [], 'filter_op' => 'AND',
        ], $rows)]);
        Session::put('has_role', true);
        if (Session::isSysAdmin()) {
            $this->markTestSkipped('This df-core has no restricted administrators.');
        }
        $this->undo($id);
        $this->assertSame([403, 'Second'], [$this->status, DB::table('role')->where('id', $this->roleId)->value('description')]);
    }

    public function testWhatAPersonCanCall()
    {
        $service = (int)DB::table('service')->where('name', 'system')->value('id');
        DB::table('role_service_access')->insert([
            ['role_id' => $this->roleId, 'service_id' => $service, 'component' => '_table/members/*', 'verb_mask' => 1, 'requestor_mask' => 1, 'filters' => '[{"name":"a"}]'],
            ['role_id' => $this->roleId, 'service_id' => $service, 'component' => 'scripts/*', 'verb_mask' => 1, 'requestor_mask' => 2, 'filters' => null],
        ]);
        $user = UserModel::create(['name' => 'Jordan Lee', 'email' => static::PREFIX . '@test.com', 'is_active' => true]);
        $reach = $this->send(Verbs::GET, "user/$user->id/reach");
        $this->assertSame([$user->id, false, false, null, [], []], [$reach['id'], $reach['is_sys_admin'], $reach['full_access'], $reach['last_sign_in'], $reach['keys'], $reach['roles']]);

        DB::table('user_to_app_to_role')->insert(['user_id' => $user->id, 'app_id' => $this->appId, 'role_id' => $this->roleId]);
        DB::table('user')->where('id', $user->id)->update(['last_login_date' => '2026-05-06 07:08:09']);
        $reach = $this->send(Verbs::GET, "user/$user->id/reach");
        $this->assertSame('2026-05-06T07:08:09Z', $reach['last_sign_in']);
        $this->assertSame([[
            'app_id' => $this->appId, 'name' => static::PREFIX . '_key', 'is_active' => true,
            'role_id' => $this->roleId, 'role' => static::PREFIX . '_role', 'role_from' => 'person', 'works' => true,
        ]], $reach['keys']);
        $this->assertCount(1, $reach['roles'][0]['access'], 'what scripts may do is not for a person');
        $this->assertSame(
            ['service' => 'system', 'component' => '_table/members/*', 'table' => 'members', 'verbs' => ['GET'], 'filtered' => true],
            array_intersect_key($reach['roles'][0]['access'][0], ['service' => 1, 'component' => 1, 'table' => 1, 'verbs' => 1, 'filtered' => 1])
        );

        $this->assertArrayHasKey('email', $this->send(Verbs::GET, "user/$user->id"), 'the record as before');
        $this->assertTrue($this->send(Verbs::GET, 'admin/1/reach')['full_access']);
        $this->send(Verbs::GET, "admin/$user->id/reach");
        $this->assertSame(404, $this->status);
        $this->send(Verbs::GET, 'user/1/reach');
        $this->assertSame(404, $this->status);
        $this->send(Verbs::GET, 'user/999999999/reach');
        $this->assertSame(404, $this->status);
    }

    public function testATextIsPutBackOnlyAsItWas()
    {
        foreach (['["a", "b"]', 'Ends with …', "Not a sign: \u{FFFD}"] as $text) {
            $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => $text]);
            $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
            $this->assertSame('not_kept', $this->refused($this->entry()['id']), $text);
            $this->assertSame('Second', DB::table('role')->where('id', $this->roleId)->value('description'));
        }
        $text = "Two lines\nand  a tab\t";
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => $text]);
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
        $this->undo($this->entry()['id']);
        $this->assertSame($text, DB::table('role')->where('id', $this->roleId)->value('description'));
    }

    public function testAnEntryWithAsManyLinesAsAreKept()
    {
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
        $id = $this->entry()['id'];
        $lines = json_encode(array_fill(0, ChangeLog::MAX_LINES, ['field' => 'name', 'old' => 'a', 'new' => 'b']));
        $row = (array)DB::table(ChangeLog::TABLE)->where('id', $id)->first();
        DB::table(ChangeLog::TABLE)->insert(['batch' => 'other', 'changes' => $lines] + array_diff_key($row, ['id' => 1]));
        $this->assertSame('changed_since', $this->refused($id), 'the newer one may have set it, too');
        $this->assertSame('not_kept', $this->refused((int)DB::table(ChangeLog::TABLE)->max('id')));
    }

    public function testOneAfterTheOther()
    {
        config(['cache.default' => 'array']);
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
        $id = $this->entry()['id'];
        $held = null;
        UndoGuard::$do = function () use (&$held) {
            $lock = \Illuminate\Support\Facades\Cache::lock("system.change_log.undo.role/$this->roleId", 5);
            if ($held = !$lock->get()) {
                return;
            }
            $lock->release();
        };
        $this->withGuard(fn() => $this->undo($id));
        $this->assertTrue($held, 'another one has to wait');
        $this->assertSame('First', DB::table('role')->where('id', $this->roleId)->value('description'));
    }

    public function testPassesWhatOtherPackagesAddForARecord()
    {
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
        $id = $this->entry()['id'];
        UndoGuard::$answer = 403;
        $answer = $this->withGuard(fn() => $this->undo($id));
        $this->assertSame([403, 'Ask somebody else.'], [$this->status, $answer['error']['message']]);
        $this->assertSame(['PATCH', "system/role/$this->roleId", ['description' => 'First']], UndoGuard::$seen);
        $this->assertSame('Second', DB::table('role')->where('id', $this->roleId)->value('description'));

        $this->withGuard(fn() => $this->undo($id));
        $this->assertSame([200, 'First'], [$this->status, DB::table('role')->where('id', $this->roleId)->value('description')]);
    }

    /** Runs $do with a middleware in the place of one that another package adds. */
    protected function withGuard(callable $do)
    {
        $router = $this->app['router'];
        $before = $router->getMiddleware()['df.handle_restricted_admin_role'] ?? null;
        $router->aliasMiddleware('df.handle_restricted_admin_role', UndoGuard::class);
        try {
            return $do();
        } finally {
            UndoGuard::$answer = UndoGuard::$do = null;
            $before === null ?: $router->aliasMiddleware('df.handle_restricted_admin_role', $before);
        }
    }

    public function testReachTakesTheNumberOfAPerson()
    {
        foreach (['user/me/reach', 'user/1x/reach', 'admin/1x/reach'] as $path) {
            $this->send(Verbs::GET, $path);
            $this->assertSame(404, $this->status, $path);
        }
    }
}

class UndoGuard
{
    public static ?int $answer = null;
    public static ?\Closure $do = null;
    public static array $seen = [];

    public function handle($request, \Closure $next)
    {
        static::$seen = [$request->getMethod(), \Illuminate\Support\Str::after($request->path(), 'v2/'), $request->json()->all()];
        if (static::$do) {
            (static::$do)();
        }

        return static::$answer
            ? new \Illuminate\Http\JsonResponse(['error' => ['code' => static::$answer, 'message' => 'Ask somebody else.']], static::$answer)
            : $next($request);
    }
}
