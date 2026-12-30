<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\ChangeLogActions;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/ChangeLogRecords.php';

/**
 * GET system/change_log?grouped=true and POST system/change_log/{id}/undo?whole=true.
 */
class ChangeLogActionsTest extends ChangeLogRecords
{
    protected function action(?string $id): void
    {
        $id === null ? request()->query->remove('change_id') : request()->query->set('change_id', $id);
    }

    public function tearDown(): void
    {
        $this->action(null);
        parent::tearDown();
    }

    /** @return array the actions, newest first */
    protected function actions(array $query = []): array
    {
        return $this->send(Verbs::GET, 'change_log', null, $query + ['grouped' => 'true', 'undo' => 'true'])['resource'];
    }

    protected function undoWhole(int $id): array
    {
        return $this->send(Verbs::POST, "change_log/$id/undo", null, ['whole' => 'true']);
    }

    /** A role with a key and one more access row, in three requests with the same change_id. */
    protected function press(string $id = 'press-0001'): array
    {
        $this->action($id);
        $service = (int)DB::table('service')->where('name', 'system')->value('id');
        $row = ['service_id' => $service, 'component' => 'app/*', 'verb_mask' => 1, 'requestor_mask' => 1];
        $role = $this->send(Verbs::POST, 'role', ['resource' => [['name' => static::PREFIX . '_new', 'is_active' => true]]])['resource'][0]['id'];
        $app = $this->send(Verbs::POST, 'app', ['resource' => [['name' => static::PREFIX . '_newkey', 'type' => 0, 'is_active' => true, 'role_id' => $role]]])['resource'][0]['id'];
        $this->send(Verbs::PATCH, "role/$role", ['role_service_access_by_role_id' => [$row]]);
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second', 'role_service_access_by_role_id' => [$row]]);
        $this->action(null);

        return [$role, $app];
    }

    public function testRequestsWithOneIdAreOneAction()
    {
        [$role, $app] = $this->press();
        $actions = $this->actions();
        $this->assertCount(1, $actions);
        [$action] = $actions;
        $this->assertSame(['press-0001', 4, 1, null, null], [$action['action_id'], $action['count'], $action['actor_id'], $action['undone'], $action['undoes']]);
        $this->assertCount(4, $action['entries']);
        $this->assertSame([true, null], [$action['undo']['possible'], $action['undo']['reason']]);
        $this->assertEqualsCanonicalizing([['key', $app], ['role', $role]], array_map(fn($r) => [$r['type'], $r['record_id']], $action['undo']['removes']));

        // The single entries are as before.
        $this->assertCount(4, $this->send(Verbs::GET, 'change_log')['resource']);
        $answer = $this->undoWhole($action['id']);
        $this->assertSame([200, true, 2], [$this->status, $answer['undone'] ?? $answer, count($answer['removed'])]);
        $this->assertSame([0, 0], [DB::table('role')->where('id', $role)->count(), DB::table('app')->where('id', $app)->count()]);
        $this->assertSame(['First', []], [$this->role()['description'], $this->access()]);

        [$undo, $undone] = $this->actions();
        $this->assertSame('Alex Admin', $undone['undone']['actor']);
        $this->assertSame([false, 'taken_back'], [$undone['undo']['possible'], $undone['undo']['reason']]);
        $this->assertNotNull($undo['undoes']);
        $answer = $this->undoWhole($action['id']);
        $this->assertSame([409, 'taken_back'], [$this->status, $answer['error']['context']['reason']]);
    }

    public function testTakingBackKeepsWhyAndHowLongTheChangeStood()
    {
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
        $id = $this->actions()[0]['id'];
        $this->send(Verbs::POST, "change_log/$id/undo", ['reason' => ['x']]);
        $this->assertSame(400, $this->status);
        $this->send(Verbs::POST, "change_log/$id/undo", ['reason' => "The wrong\nrole"]);
        $this->assertSame(200, $this->status);
        [$undo, $undone] = $this->actions();
        $this->assertSame(['The wrong role', 'The wrong role', true], [$undo['note'], $undone['undone']['note'], $undone['undone']['tried']]);
        $this->assertLessThanOrEqual(60, $undone['undone']['after_seconds']);

        DB::table('system_change_log')->where('id', $id)->update(['at' => gmdate('Y-m-d H:i:s', time() - 3600)]);
        $undone = array_values(array_filter($this->actions(), fn($action) => $action['id'] === $id))[0]['undone'];
        $this->assertSame([false, true], [$undone['tried'], $undone['after_seconds'] >= 3600]);

        // The note of the call does the same.
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Third']);
        $id = $this->actions()[0]['id'];
        $this->send(Verbs::POST, "change_log/$id/undo", null, ['change_note' => 'Too early']);
        $this->assertSame('Too early', $this->actions()[1]['undone']['note']);
    }

    public function testAnActionWithoutAnIdIsOneRequest()
    {
        $this->send(Verbs::PATCH, 'role', ['resource' => [['id' => $this->roleId, 'description' => 'Second'], ['id' => $this->otherRoleId, 'description' => 'Other']]]);
        $this->send(Verbs::PATCH, "role/$this->roleId", ['is_active' => false]);
        $actions = $this->actions();
        $this->assertSame([1, 2], array_column($actions, 'count'));
        $this->undoWhole($actions[1]['id']);
        $this->assertSame(['First', false], [$this->role()['description'], $this->role()['is_active']]);
        $this->assertNotNull($this->actions()[2]['undone']);
    }

    public function testTakingBackIsTakenBack()
    {
        $this->action('press-0002');
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Third', 'is_active' => false]);
        $this->action(null);
        $first = $this->actions()[0]['id'];
        $this->undoWhole($first);
        $this->assertSame(['First', true], [$this->role()['description'], $this->role()['is_active']]);
        $this->undoWhole($this->actions()[0]['id']);
        $this->assertSame(['Third', false], [$this->role()['description'], $this->role()['is_active']]);
        $this->assertSame([null, null], [$this->actions()[2]['undone'], $this->actions()[0]['undone']]);
        $this->assertNotNull($this->actions()[1]['undone']);
    }

    public function testOneEntryTakenBackIsSaidAndTheRestCanFollow()
    {
        $this->action('press-0003');
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
        $this->send(Verbs::PATCH, "role/$this->otherRoleId", ['description' => 'Other']);
        $this->action(null);
        $entries = $this->actions()[0]['entries'];
        $this->undo($entries[0]['id']);
        $action = $this->actions()[1];
        $this->assertSame([null, false, true], [$action['undone'], $action['entries'][0]['undone'] === null, $action['entries'][1]['undone'] === null]);
        $this->undoWhole($action['id']);
        $this->assertSame('First', $this->role()['description']);
        $actions = $this->actions();
        $this->assertNotNull(end($actions)['undone']);
    }

    public function testNothingIsWrittenWhenAPartCannotGoBack()
    {
        $id = $this->press('press-0004')[0];
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Newer']);
        $action = $this->actions()[1];
        $this->assertSame([false, 'changed_since', []], [$action['undo']['possible'], $action['undo']['reason'], $action['undo']['removes']]);
        $answer = $this->undoWhole($action['id']);
        $this->assertSame([409, 'changed_since'], [$this->status, $answer['error']['context']['reason']]);
        $this->assertSame([1, 'Newer'], [DB::table('role')->where('id', $id)->count(), $this->role()['description']]);
    }

    public function testAChangeThatWasTakenBackIsInNobodysWay()
    {
        [$role, $app] = $this->press('press-0010');
        $first = $this->actions()[0]['id'];
        $possible = fn() => collect($this->actions())->firstWhere('id', $first)['undo'];
        $this->send(Verbs::PATCH, "role/$role", ['description' => 'Newer']);
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Newer']);
        $this->assertSame([false, 'changed_since'], [$possible()['possible'], $possible()['reason']]);
        $newer = array_column($this->actions(), 'id');
        $this->undoWhole($newer[0]);
        $this->assertSame('changed_since', $possible()['reason'], 'the other one still stands');
        $this->undo($newer[1]);
        $this->assertSame([true, null], [$possible()['possible'], $possible()['reason']]);

        // Taken back once more, it stands again.
        $this->undoWhole($this->actions()[0]['id']);
        $this->assertSame('changed_since', $possible()['reason']);
        $this->undoWhole($this->actions()[0]['id']);
        $this->assertTrue($possible()['possible']);

        $this->undoWhole($first);
        $this->assertSame([200, 0, 0], [$this->status, DB::table('role')->where('id', $role)->count(), DB::table('app')->where('id', $app)->count()]);
        $this->assertSame(['First', []], [$this->role()['description'], $this->access()]);
    }

    public function testTakingBackWhatIsPartlyOlderStillCounts()
    {
        $this->action('press-0011');
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
        $this->action(null);
        $this->send(Verbs::PATCH, "role/$this->roleId", ['is_active' => false]);
        $between = $this->entry()['id'];
        $this->action('press-0011');
        $this->send(Verbs::PATCH, "role/$this->roleId", ['is_active' => true, 'name' => static::PREFIX . '_named']);
        $this->action(null);
        $this->assertSame('changed_since', $this->refused($between));
        $this->undoWhole($this->actions()[0]['id']);
        $this->assertSame('changed_since', $this->refused($between));
    }

    public function testWhatIsUsedElsewhereStays()
    {
        [$role] = $this->press('press-0005');
        DB::table('app')->where('id', $this->appId)->update(['role_id' => $role]);
        $answer = $this->undoWhole($this->actions()[0]['id']);
        $this->assertSame([409, 'in_use'], [$this->status, $answer['error']['context']['reason']]);
        $this->assertSame(1, DB::table('role')->where('id', $role)->count());
    }

    public function testAnIdThatIsUsedAgainLaterIsAnotherAction()
    {
        $this->action('press-0006');
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
        DB::table(ChangeLog::TABLE)->update(['at' => gmdate('Y-m-d H:i:s', time() - 7200)]);
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Third']);
        $this->action('no'); // too short
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Fourth']);
        $this->assertSame([[1, null], [1, 'press-0006'], [1, 'press-0006']], array_map(fn($a) => [$a['count'], $a['action_id']], $this->actions()));
    }

    public function testPagesHaveEveryActionOnce()
    {
        foreach (['press-a001', 'press-a002', 'press-a003'] as $id) {
            $this->action($id);
            $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => $id]);
            $this->send(Verbs::PATCH, "app/$this->appId", ['description' => $id]);
        }
        $this->action(null);
        $seen = [];
        $before = null;
        do {
            $answer = $this->send(Verbs::GET, 'change_log', null, ['grouped' => 'true', 'limit' => 1] + ($before ? ['before' => $before] : []));
            array_push($seen, ...array_column($answer['resource'], 'action_id'));
            $before = $answer['meta']['next_before'];
        } while ($before);
        $this->assertSame(['press-a003', 'press-a002', 'press-a001'], $seen);
        $this->assertArrayNotHasKey('undo', $answer['resource'][0]);
        $this->assertContains('created', $answer['meta']['before_since']);
        // a filter chooses the action, which is listed with all it changed
        $this->assertSame([2, 2, 2], array_column($this->actions(['type' => 'key']), 'count'));
    }

    public function testWhereAChangeCameFrom()
    {
        $origin = function (): ?string {
            $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => uniqid()]);

            return $this->entry()['origin'];
        };
        $this->assertSame('command_line', $origin());
        \DreamFactory\Core\Utility\Session::put('app.id', (int)DB::table('app')->where('name', 'admin')->value('id'));
        $this->assertSame('interface', $origin());
        \DreamFactory\Core\Utility\Session::put('app.id', $this->appId);
        $this->assertSame('api', $origin());
    }

    public function testBeforeTheMigrationHasRun()
    {
        $migration = require __DIR__ . '/../database/migrations/2026_12_28_000001_add_action_to_system_change_log_table.php';
        $migration->down();
        ChangeLogActions::reset();
        try {
            $this->action('press-0007');
            $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second'], ['change_note' => 'A note']);
            $this->action(null);
            $action = $this->actions()[0];
            $this->assertSame([1, null, null, 'A note'], [$action['count'], $action['action_id'], $action['undone'], $action['note']]);
            $this->undoWhole($action['id']);
            $this->assertSame('First', $this->role()['description']);
        } finally {
            $migration->up();
            $migration->up();
            ChangeLogActions::reset();
        }
        $this->assertTrue(Schema::hasColumns(ChangeLog::TABLE, ['action_id', 'origin', 'undoes']));
    }

    /** The answers of system/admin/profile to somebody who is signed in and no administrator. */
    public function testStatusCodesForSomebodyWhoIsNoAdministrator()
    {
        if (!class_exists(\DreamFactory\Core\Utility\AccessStatusCodes::class)) {
            $this->markTestSkipped('Needs a df-core with access_status_codes.');
        }
        Session::setUserInfo(['id' => 5, 'name' => 'Rio Reader', 'email' => 'rio@test.com', 'is_sys_admin' => false]);
        foreach (['classic' => 401, 'standard' => 403] as $setting => $status) {
            config(['df.access_status_codes' => $setting]);
            foreach (['admin/profile'] as $resource) {
                $this->send(Verbs::GET, $resource);
                $this->assertSame($status, $this->status, "$resource, $setting");
            }
        }
        config(['df.access_status_codes' => 'classic']);
    }
}
