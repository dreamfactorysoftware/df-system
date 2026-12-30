<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\DraftNotes;
use DreamFactory\Core\System\Components\KeptDraft;
use DreamFactory\Core\System\Components\RuleFeatures;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

require_once __DIR__ . '/ChangeLogRecords.php';

/** system/rule_draft/live: what was said about a draft stays when it is live. */
class DraftNotesTest extends ChangeLogRecords
{
    const PREFIX = 'draftnotes';

    const MIGRATION = __DIR__ . '/../database/migrations/2026_12_30_000001_create_system_draft_note_table.php';

    protected function clean(): void
    {
        DB::table(DraftNotes::TABLE)->delete();
        parent::clean();
    }

    private function draft(string $name = 'new'): array
    {
        return [
            'name'  => 'Partner portal',
            'roles' => [['ref' => 'r1', 'id' => null, 'name' => static::PREFIX . "_$name", 'access' => [['service' => 'system', 'component' => 'app/*', 'can' => 'r']]]],
            'keys'  => [['ref' => 'k1', 'id' => null, 'name' => static::PREFIX . "_{$name}key", 'role' => 'r1']],
        ];
    }

    private function apply(array $draft, array $more = []): array
    {
        $check = $this->send(Verbs::POST, 'rule_draft/check', $draft);
        $answer = $this->send(Verbs::POST, 'rule_draft/apply', $draft + $more + ['seen' => $check['seen'] ?? '']);
        $this->assertSame(200, $this->status, json_encode($answer));

        return $answer;
    }

    private function live(array $query = []): array
    {
        $answer = $this->send(Verbs::GET, 'rule_draft/live', null, $query);
        $this->assertSame(200, $this->status, json_encode($answer));

        return $answer['resource'];
    }

    public function testTheNotesOfADraftAreKept()
    {
        $answer = $this->apply($this->draft(), ['notes' => [
            ['about' => 'leaves', 'text' => "Orders,\nwithout prices."], 'Checked with the partner.', ['about' => 'Not a word', 'text' => 'Limits are not enforced.'], ['about' => 'stays'], '', 7,
        ]]);
        $this->assertTrue($answer['notes_kept']);
        $made = array_merge(...array_values($answer['made'] instanceof stdClass ? (array)$answer['made'] : $answer['made']));
        [$entry] = $this->live();
        $this->assertSame([
            ['about' => 'leaves', 'text' => 'Orders, without prices.'],
            ['about' => null, 'text' => 'Checked with the partner.'],
            ['about' => null, 'text' => 'Limits are not enforced.'],
        ], $entry['notes']);
        $this->assertSame(
            [$answer['change_id'], null, 'Partner portal', 'Alex Admin', [$made['role_id']], [$made['app_id']], null],
            [$entry['change_id'], $entry['draft_id'], $entry['name'], $entry['by'], $entry['role_ids'], $entry['app_ids'], $entry['undone']]
        );
        foreach (['change_id' => $answer['change_id'], 'role_id' => $made['role_id'], 'app_id' => $made['app_id']] as $name => $value) {
            $this->assertCount(1, $this->live([$name => $value]), $name);
            $this->assertCount(0, $this->live([$name => $value . '1']), $name);
        }
        $this->send(Verbs::GET, 'rule_draft/live', null, ['role_id' => '1,2']);
        $this->assertSame(400, $this->status);
    }

    public function testNothingIsKeptWithoutNotes()
    {
        $this->assertFalse($this->apply($this->draft())['notes_kept']);
        $this->assertSame([], $this->live());
    }

    public function testAKeptDraftThatIsLiveHasItsNotesAfterItsDay()
    {
        $id = $this->send(Verbs::POST, 'rule_draft/keep', $this->draft() + [
            'callers' => [['role' => 'r1', 'key' => 'k1', 'kind' => 'agent', 'name' => 'Loan assistant']], 'notes' => ['Payments are left out.'],
        ])['id'];
        $answer = $this->apply($this->draft(), ['kept' => $id]);
        $kept = $this->send(Verbs::GET, "rule_draft/$id");
        $this->assertSame([['about' => null, 'text' => 'Payments are left out.']], $kept['live']['notes']);
        $this->assertArrayNotHasKey('draft', $kept);
        $this->assertSame(['agent', 'Loan assistant', $kept['live']['role_ids'][0], $kept['live']['app_ids'][0]], array_values($kept['live']['callers'][0]));

        $this->travel(KeptDraft::HOURS + 1)->hours();
        Cache::forget('system.rule_draft.kept.' . $id);
        $later = $this->send(Verbs::GET, "rule_draft/$id");
        $this->assertSame([200, 'used', $answer['change_id'], $kept['live']], [$this->status, $later['state'], $later['used']['change_id'], $later['live']]);
        $this->assertSame('Alex Admin', $later['made_by']['name']);
    }

    /** The page has more to say than whoever prepared it. */
    public function testNotesThatAreSentTakeThePlaceOfThoseOfTheKeptDraft()
    {
        $id = $this->send(Verbs::POST, 'rule_draft/keep', $this->draft() + ['notes' => ['First.']])['id'];
        $this->apply($this->draft(), ['kept' => $id, 'notes' => ['First.', 'Second.']]);
        $this->assertSame(['First.', 'Second.'], array_column($this->live()[0]['notes'], 'text'));
    }

    public function testTheySayWhenTheDraftWasTakenBack()
    {
        $answer = $this->apply($this->draft(), ['notes' => ['Once.']]);
        $this->send(Verbs::POST, "change_log/{$this->entry()['id']}/undo", ['whole' => true]);
        $this->assertSame(200, $this->status);
        $undone = $this->live(['change_id' => $answer['change_id']])[0]['undone'];
        $this->assertSame('Alex Admin', $undone['actor']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $undone['at']);
    }

    public function testTakenBackCountsWithWhatWasWrittenDownBesideIt()
    {
        $answer = $this->apply($this->draft(), ['notes' => ['Once.']]);
        $row = (array)DB::table(ChangeLog::TABLE)->where('action_id', $answer['change_id'])->orderBy('id')->first();
        $this->send(Verbs::POST, "change_log/{$this->entry()['id']}/undo", ['whole' => true]);
        $this->assertSame(200, $this->status);
        // Written down along with a change, and has no entry of its own when that is taken back.
        unset($row['id']);
        DB::table(ChangeLog::TABLE)->insert(['record_type' => 'contact', 'record_id' => 1, 'record_name' => 'Pat', 'action' => ChangeLog::CHANGED] + $row);
        $this->assertSame('Alex Admin', $this->live(['change_id' => $answer['change_id']])[0]['undone']['actor'] ?? null);
    }

    public function testTheyGoWithTheChange()
    {
        $this->apply($this->draft('old'), ['notes' => ['Old.']]);
        $long = gmdate('Y-m-d H:i:s', time() - 401 * 86400);
        DB::table(ChangeLog::TABLE)->update(['at' => $long]);
        DB::table(DraftNotes::TABLE)->update(['at' => $long]);
        $this->apply($this->draft('young'), ['notes' => ['Young.']]);
        $this->assertCount(2, $this->live());

        config(['df-change-log.retention_days' => 400]);
        $this->assertSame(0, Artisan::call('df:change-log-prune'));
        $this->assertSame('Young.', $this->live()[0]['notes'][0]['text']);
        $this->assertSame(1, DB::table(DraftNotes::TABLE)->count());
    }

    public function testForAdministratorsOnly()
    {
        $this->apply($this->draft(), ['notes' => ['Once.']]);
        Session::setUserInfo(['id' => 2, 'email' => 'user@test.com', 'is_sys_admin' => false]);
        Session::put('has_role', true);
        Session::put('role.services', [['service' => 'system', 'component' => '*', 'verb_mask' => 31]]);
        $this->send(Verbs::GET, 'rule_draft/live');
        $this->assertSame(403, $this->status);
    }

    public function testADraftGoesLiveBeforeTheMigrationAndWithoutAChangeLog()
    {
        config(['df-change-log.enabled' => false]);
        $this->assertFalse($this->apply($this->draft('off'), ['notes' => ['Once.']])['notes_kept']);
        config(['df-change-log.enabled' => true]);

        $migration = require self::MIGRATION;
        $migration->down();
        $migration->down();
        try {
            $this->assertFalse(RuleFeatures::all()['draft_notes']);
            $this->assertFalse($this->apply($this->draft('before'), ['notes' => ['Once.']])['notes_kept']);
            $this->assertSame([], $this->live());
        } finally {
            $migration->up();
            $migration->up();
        }
        $this->assertTrue(Schema::hasTable(DraftNotes::TABLE));
        $this->assertTrue(RuleFeatures::all()['draft_notes']);
    }
}
