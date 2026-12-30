<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\KeyLinks;
use DreamFactory\Core\System\Components\KeyMail;
use DreamFactory\Core\System\Components\KeyReplacing;
use DreamFactory\Core\System\Components\RuleError;

/**
 * system/key_replace: a new key for an app, the old one ended and a link for the new one.
 *
 * For administrators who may read and change the app. A restricted admin needs `key_replace/*` on the system service in
 * its role as well.
 */
class KeyReplace extends RuleResource
{
    use TellsOnce;

    public static function available(): bool
    {
        return KeyLinks::available();
    }

    protected function handlePOST()
    {
        $this->requireSetUp();
        if (!empty($this->resource)) {
            throw RuleError::of(404, 'not_found', "There is no '{$this->resourcePath}' here.");
        }
        $id = $this->getPayloadData('app_id');
        if (!is_int($id) || $id < 1) {
            throw RuleError::of(400, 'app_id', "Send 'app_id', the id of the app whose key it is.");
        }
        foreach ([Verbs::GET, Verbs::PATCH] as $verb) {
            if (!$this->may($verb, "app/$id")) {
                throw RuleError::of(403, 'not_allowed', 'Your role does not allow changing this key.', ['resource' => "app/$id"]);
            }
        }
        if (!$app = KeyLinks::app($id)) {
            throw RuleError::of(404, 'app', "There is no app $id.");
        }
        $validFor = $this->getPayloadData('valid_for') ?? KeyLinks::DEFAULT_VALID_FOR;
        if (!is_string($validFor) || !isset(KeyLinks::VALID_FOR[$validFor])) {
            throw RuleError::of(400, 'valid_for', "'valid_for' is one of: " . implode(', ', array_keys(KeyLinks::VALID_FOR)) . '.');
        }
        $show = KeyLinks::shown($this->getPayloadData('show'));
        $mail = $this->getPayloadData('mail_to');
        if ($mail && !$this->may(Verbs::GET, 'contact')) {
            throw RuleError::of(403, 'not_allowed', 'Your role does not allow reading contacts.', ['resource' => 'contact']);
        }
        $people = KeyMail::people($mail);
        $note = $this->getPayloadData(ChangeLog::NOTE);

        // Everything a request can get wrong is known before the old key ends.
        $done = KeyReplacing::replace($app, $validFor, $show, is_string($note) && trim($note) !== '' ? $note : null, $this->getServiceName());
        $link = $done['link'];

        return ['app_id' => $id, 'name' => (string)$app->name, 'old_key_ended' => true, 'is_active' => true, 'link' => $link]
            + KeyMail::send($people, (string)$app->name, $link['token'], $link['expires_at'], KeyLinks::me())
            + ['change_id' => $done['change_id']];
    }

    protected function getApiDocPaths()
    {
        $capitalized = camelize($this->getServiceName());
        $object = fn(array $properties) => ['type' => 'object', 'properties' => $properties];
        $ids = ['type' => 'array', 'items' => ['type' => 'integer']];

        return [
            '/' . strtolower($this->name) => [
                'post' => [
                    'summary'     => 'Give an app a new key.',
                    'description' => 'Ends the old key at once, with all earlier ones that still work, switches the key on and makes a ' .
                        'link that shows the new key once (see key_link). All of it or nothing; the old key cannot come back. For ' .
                        'administrators who may read and change the app; a restricted admin also needs `key_replace/*` access on the ' .
                        'system service. The token is in this answer only, the key is not in it. POST requests to this resource raise no events.',
                    'operationId' => 'create' . $capitalized . 'KeyReplacement',
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['required' => ['app_id']] + $object([
                        'app_id'      => ['type' => 'integer'],
                        'valid_for'   => ['type' => 'string', 'enum' => array_keys(KeyLinks::VALID_FOR), 'default' => KeyLinks::DEFAULT_VALID_FOR],
                        'mail_to'     => $ids + ['description' => 'Contacts to send the link to.'],
                        'show'        => ['type' => 'array', 'items' => ['type' => 'string', 'enum' => KeyLinks::SHOW]],
                        'change_note' => ['type' => 'string', 'description' => 'Why, for the change log.'],
                    ])]]],
                    'responses'   => [
                        '200' => ['description' => 'The link', 'content' => ['application/json' => ['schema' => $object([
                            'app_id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'old_key_ended' => ['type' => 'boolean'],
                            'is_active' => ['type' => 'boolean'],
                            'link' => $object(['id' => ['type' => 'integer'], 'token' => ['type' => 'string'], 'expires_at' => ['type' => 'string']]),
                            'mailed' => $ids, 'not_mailed' => $ids, 'change_id' => ['type' => 'string'],
                        ])]]],
                        '409' => ['description' => '`error.context.code`: agent (its key is replaced where the agent is set up), role_off, links_off.'],
                    ],
                ],
            ],
        ];
    }
}
