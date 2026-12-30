<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\ChangeLogWatches;

require_once __DIR__ . '/ChangeLogRecords.php';

/** Who owns a key and who said yes to what, in the change log. */
class ChangeLogDecisionsTest extends ChangeLogRecords
{
    public function tearDown(): void
    {
        request()->query->remove('change_id');
        parent::tearDown();
    }

    public function testAnAnswerCarriesTheNameOfWhoGaveIt()
    {
        ChangeLog::by(['id' => null, 'name' => 'Anna Berg', 'via' => ChangeLog::ANSWER, 'action' => 'answer-17-abcd'], static function (): void {
            ChangeLog::record('decision', 17, 'claims, email', ChangeLog::CHANGED, [
                ['field' => 'answer', 'old' => null, 'new' => 'real'], ['field' => 'asked_by', 'old' => null, 'new' => 'Ben Okoro'],
            ]);
        });
        ChangeLog::flush();
        $entry = $this->send(Verbs::GET, 'change_log', null, ['type' => 'decision'])['resource'][0];
        $this->assertSame([null, 'Anna Berg', 'answer', 'answer-17-abcd'], [$entry['actor_id'], $entry['actor'], $entry['origin'], $entry['action_id']]);
        $this->assertSame([['field' => 'answer', 'old' => null, 'new' => 'real'], ['field' => 'asked_by', 'old' => null, 'new' => 'Ben Okoro']], $entry['changes']);
        $this->assertSame('not_kept', $this->refused($entry['id']));
    }

    public function testDetailsOfAContactAreNotWritten()
    {
        ChangeLog::record('contact', 3, 'Anna Berg', ChangeLog::CHANGED, [
            ['field' => 'email', 'old' => 'anna@example.org', 'new' => 'berg@example.org'], ['field' => 'note', 'old' => null, 'new' => 'Room 5'],
            ['field' => 'deputy', 'old' => null, 'new' => 'Carl Ode'],
        ]);
        ChangeLog::flush();
        $changes = $this->send(Verbs::GET, 'change_log', null, ['type' => 'contact'])['resource'][0]['changes'];
        $this->assertSame([['field' => 'email', 'secret' => true], ['field' => 'note', 'secret' => true], ['field' => 'deputy', 'old' => null, 'new' => 'Carl Ode']], $changes);
    }

    public function testWhatWasSaidDoesNotKeepAnActionFromGoingBack()
    {
        request()->query->set('change_id', 'draft-0001');
        $this->send(Verbs::PATCH, "role/$this->roleId", ['description' => 'Second']);
        ChangeLog::record('contact', 3, 'Anna Berg', ChangeLog::CHANGED, [['field' => 'owner', 'old' => null, 'new' => 'Branch app']]);
        ChangeLog::record('decision', 31, 'claims, email', ChangeLog::CREATED, [['field' => 'answer', 'old' => null, 'new' => 'real']]);
        ChangeLog::flush();
        request()->query->remove('change_id');
        $ask = fn() => $this->send(Verbs::GET, 'change_log', null, ['grouped' => 'true', 'undo' => 'true'])['resource'];
        [$action] = $ask();
        $this->assertSame([3, true, []], [$action['count'], $action['undo']['possible'], $action['undo']['removes']]);
        $answer = $this->send(Verbs::POST, "change_log/{$action['id']}/undo", null, ['whole' => 'true']);
        $this->assertSame([200, ['role']], [$this->status, array_column($answer['records'] ?? [], 'type')], json_encode($answer));
        $this->assertSame('First', $this->role()['description']);
        $of = $ask();
        $first = end($of);
        $this->assertSame('Alex Admin', $first['undone']['actor']);
        $this->assertSame([false, 'taken_back'], [$first['undo']['possible'], $first['undo']['reason']]);

        // alone there is nothing that could go back
        ChangeLog::record('decision', 32, 'claims, email', ChangeLog::CREATED, [['field' => 'answer', 'old' => null, 'new' => 'real']]);
        ChangeLog::flush();
        $action = $ask()[0];
        $this->assertSame([false, 'not_kept'], [$action['undo']['possible'], $action['undo']['reason']]);
        $this->send(Verbs::POST, "change_log/{$action['id']}/undo", null, ['whole' => 'true']);
        $this->assertSame(409, $this->status);
    }

    public function testWhereDataMaskingMayChange()
    {
        foreach (['data_decision/yes', 'data_decision/yes/31', 'data_decision/question/17/apply', 'data_decision/question/17/record'] as $path) {
            $this->assertSame(1, preg_match(ChangeLogWatches::MAY_MASK, $path), $path);
        }
        foreach (['rule_draft/check', 'rule_draft/apply', 'data_decision/question', 'data_decision/open', 'data_decision/answer', 'data_decision/decider', 'data_decision/question/17/remind'] as $path) {
            $this->assertSame(0, preg_match(ChangeLogWatches::MAY_MASK, $path), $path);
        }
    }
}
