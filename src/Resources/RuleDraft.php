<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\Draft;
use DreamFactory\Core\System\Components\DraftApply;
use DreamFactory\Core\System\Components\DraftCheck;
use DreamFactory\Core\System\Components\DraftNotes;
use DreamFactory\Core\System\Components\KeptDraft;
use DreamFactory\Core\System\Components\RuleError;

/**
 * system/rule_draft: what a planned change of roles, keys and limits means, and all of it at once.
 *
 *   POST rule_draft/check   what it would change and whom it takes something from; writes nothing
 *   POST rule_draft/apply   all of it or nothing, with `seen` of the answer of check
 *   POST rule_draft/keep    keeps a draft for a day, so that somebody else can look at it and make it live
 *   GET  rule_draft/{id}    a draft that was kept
 *   GET  rule_draft/live    what was said about drafts that are live, as long as the change log keeps the change
 *
 * check keeps nothing, and apply only `notes`.
 */
class RuleDraft extends RuleResource
{
    public static function available(): bool
    {
        return true;
    }

    protected function handleGET()
    {
        $this->requireSetUp();
        $id = trim((string)$this->resourcePath, '/');
        if ($id === '') {
            return false;
        }
        if ($id === 'live') {
            return [config('df.resources_wrapper', 'resource') => DraftNotes::find($this->whichLive())];
        }

        return KeptDraft::open($id) ?? throw RuleError::of(404, 'not_found', 'There is no such draft, or not any more. A draft is kept for ' . KeptDraft::HOURS . ' hours.');
    }

    /** @throws \DreamFactory\Core\Exceptions\RestException */
    private function whichLive(): array
    {
        $by = [];
        foreach (['change_id' => '/^[A-Za-z0-9._-]{1,64}$/D', 'role_id' => '/^[1-9]\d{0,9}$/D', 'app_id' => '/^[1-9]\d{0,9}$/D'] as $name => $form) {
            $value = $this->request->getParameter($name);
            if ($value === null || $value === '') {
                continue;
            }
            if (!is_scalar($value) || preg_match($form, (string)$value) !== 1) {
                throw RuleError::of(400, $name, "$name is not valid.");
            }
            $by[$name === 'change_id' ? 'action_id' : $name] = $value;
        }

        return $by;
    }

    protected function handlePOST()
    {
        $this->requireSetUp();
        $body = $this->getPayloadData();
        switch (trim((string)$this->resourcePath, '/')) {
            case 'check':
                $result = (new DraftCheck(Draft::of($body), $this->getServiceName()))->result();

                return $result;
            case 'apply':
                $seen = is_array($body) ? $body['seen'] ?? null : null;
                if (!is_string($seen) || $seen === '') {
                    throw RuleError::of(400, 'seen', "Send 'seen' of the answer of rule_draft/check.");
                }
                $kept = is_string($body['kept'] ?? null) ? $body['kept'] : null;
                if ($kept !== null) {
                    KeptDraft::requireOpen($kept);
                }
                $note = $this->request->getParameter(ChangeLog::NOTE);
                $draft = Draft::of($body);
                $said = $kept === null ? null : KeptDraft::said($kept);
                $answer = DraftApply::run($draft, $seen, is_string($note) ? $note : null, $this->getServiceName());
                $answer['notes_kept'] = DraftNotes::keep($draft, $answer, DraftNotes::of($body['notes'] ?? null), $said);
                if ($kept !== null) {
                    KeptDraft::used($kept, $answer['change_id']);
                }

                return ['made' => (object)$answer['made']] + $answer;
            case 'keep':
                return KeptDraft::keep($body);
        }
        throw RuleError::of(404, 'not_found', 'Use rule_draft/check, rule_draft/apply or rule_draft/keep.');
    }

    protected function getApiDocPaths()
    {
        $capitalized = camelize($this->getServiceName());
        $base = '/' . strtolower($this->name);
        $text = fn(string $description = '', array $more = []) => array_filter(['type' => 'string', 'description' => $description]) + $more;
        $number = ['type' => 'integer', 'nullable' => true];
        $list = fn(array $properties) => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => $properties]];
        $draft = [
            'name'   => $text('What it is for.'),
            'roles'  => $list([
                'ref'      => $text('Its name within the draft.'),
                'id'       => $number + ['description' => 'null: a new role.'],
                'name'     => $text('Of a new role.'),
                'based_on' => $text('`rights` of the role in rule_sheet when the draft was begun.'),
                'access'   => $list([
                    'service'   => $text('Name of the API; null: every API.', ['nullable' => true]),
                    'component' => $text('Such as _table/claim/*.'),
                    'can'       => $text('Letters of r (GET), c (POST), u (PUT, PATCH) and d (DELETE).'),
                    'filters'   => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'Row conditions. Left out: as they are.'],
                    'filter_op' => $text('', ['enum' => ['AND', 'OR']]),
                ]) + ['description' => 'Replaces the lines of the role for the APIs named in it; other APIs stay as they are.'],
                'remove'   => ['type' => 'array', 'items' => $text(), 'description' => 'APIs the role gets no lines for any more.'],
            ]),
            'keys'   => $list([
                'ref' => $text(), 'id' => $number + ['description' => 'null: a new key.'], 'name' => $text('Of a new key.'), 'role' => $text('ref of its role.'),
                'contact_id' => $number + ['description' => 'Who owns it.'],
            ]),
            'limits' => $list(['role' => $text('ref'), 'calls' => ['type' => 'integer'], 'per' => $text('', ['enum' => Draft::PERIODS])]),
            'data'   => $list([
                'role' => $text('ref'), 'service' => $text(), 'table' => $text(), 'column' => $text(),
                'gets' => $text('real, covered, held or format: with a format of the column. Needs data masking.'),
                'why'  => $text(), 'until' => $text('A day.', ['nullable' => true]),
                'ai'   => ['type' => 'boolean', 'description' => 'For AI sessions of the role as well.'],
            ]),
            'look'   => $list(['role' => $text('ref'), 'service' => $text(), 'table' => $text()]) + ['description' => 'Tables to list the columns of though nothing changes there.'],
            'for'    => ['type' => 'array', 'items' => $text('Such as key:13.'), 'description' => 'Callers the draft is for; they are not in `others`.'],
        ];
        $post = fn(string $summary, string $description, string $id, array $body, string $answer) => ['post' => [
            'summary'     => $summary,
            'description' => $description . ' Administrators only; a restricted admin also needs `rule_draft/*` access on the system service, ' .
                'and the right to each change as if it were made by hand.',
            'operationId' => $id . $capitalized . 'RuleDraft',
            'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => $body]]]],
            'responses'   => ['200' => ['description' => $answer, 'content' => ['application/json' => ['schema' => ['type' => 'object']]]]],
        ]];

        return [
            "$base/check" => $post(
                'What a draft would change.',
                'Writes nothing.',
                'check',
                $draft,
                '`changes` by role and table, `hit`: callers who lose something, `others`: everybody who gets something different, null when that is not known, `data` of data masking, `missing`: parts whose package ' .
                'is not there, `needs`: what your account may not do, `seen` for apply.'
            ),
            "$base/apply" => $post(
                'Make a draft so, all of it or nothing.',
                'One transaction and one action in the change log. Answers 409 with `error.context.code` changed when something it is about ' .
                'was changed since check, package_missing, name_taken or busy, and used or replaced for a kept draft; nothing was changed then.',
                'apply',
                $draft + ['seen' => $text('Of the answer of check.'), 'kept' => $text('`id` of the kept draft it comes from. It is used up then.'),
                    'notes' => ['type' => 'array', 'items' => ['type' => 'object', 'properties' => ['about' => $text('One word of small letters, such as leaves, stays or not_enforced.', ['nullable' => true]), 'text' => $text('A sentence, without values.')]],
                        'description' => 'What was said about the draft, up to ' . DraftNotes::MOST_NOTES . ' notes. Text alone is a note too. Left out: the notes of the kept draft.'],
                ],
                '`change_id`, `made`: ids of new roles and keys by their ref, and `notes_kept`: whether rule_draft/live has its notes.'
            ),
            "$base/keep"  => $post(
                'Keep a draft for somebody who makes it live.',
                'It changes nothing. The draft is kept for ' . KeptDraft::HOURS . ' hours.',
                'keep',
                $draft + [
                    'callers' => $list([
                        'role' => $text('ref'), 'key' => $text('ref'), 'kind' => $text('', ['enum' => ['key', 'agent']]), 'name' => $text(),
                    ]) + ['description' => 'Who the roles of the draft are for.'],
                    'notes'   => ['type' => 'array', 'items' => $text(), 'description' => 'What whoever opens it should know.'],
                    'replaces' => $text('`id` of an earlier draft of yours that does not count any more.'),
                ],
                '`id`, `expires_at`, and `address` of its page when the address of this server is known.'
            ),
            "$base/live"  => ['get' => [
                'summary'     => 'What was said about drafts that were made live.',
                'description' => 'Administrators only. Newest first, up to ' . DraftNotes::MOST . '. The sentences are those of that time and do not follow later changes. They are kept as long as the change log has the change.',
                'operationId' => 'getLive' . $capitalized . 'RuleDrafts',
                'parameters'  => [
                    ['name' => 'change_id', 'in' => 'query', 'schema' => ['type' => 'string'], 'description' => 'Of the answer of apply, or action_id of the change log.'],
                    ['name' => 'role_id', 'in' => 'query', 'schema' => ['type' => 'integer']],
                    ['name' => 'app_id', 'in' => 'query', 'schema' => ['type' => 'integer'], 'description' => 'A key.'],
                ],
                'responses'   => ['200' => [
                    'description' => '`resource`: `change_id`, `draft_id`, `name`, `at`, `by`, `notes` (`about`, `text`), `callers` (`kind`, `name`, `role_id`, `app_id`), `role_ids`, `app_ids`, `made_by` and `made_at` of a kept draft, and `undone` when all of it was taken back.',
                    'content'     => ['application/json' => ['schema' => ['type' => 'object']]],
                ]],
            ]],
            "$base/{id}"  => ['get' => [
                'summary'     => 'A draft that was kept.',
                'description' => 'Administrators only.',
                'operationId' => 'get' . $capitalized . 'RuleDraftById',
                'parameters'  => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string']]],
                'responses'   => ['200' => [
                    'description' => '`draft` as it was sent, `callers`, `notes`, `made_by` (`name`, `client`: the name of the AI client, `ai`), `made_at`, `expires_at`, and `state`: open, used (`used`: `by`, `at`, `change_id`) or ' .
                        'replaced (`replaced_by`). One that is not open comes without what was in it; a used one has in `live` its entry of rule_draft/live, or null, also after its day.',
                    'content'     => ['application/json' => ['schema' => ['type' => 'object']]],
                ]],
            ]],
        ];
    }
}
