<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Contracts\ServiceResponseInterface;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\Contacts;
use DreamFactory\Core\System\Components\RuleError;
use DreamFactory\Core\Utility\ResourcesWrapper;
use DreamFactory\Core\Utility\ResponseFactory;

/**
 * system/contact: people who own a key or decide about an API, with or without an account.
 *
 * `contact/app/{id}` says who owns a key. A restricted admin who may change the key may do that; the contacts
 * themselves are changed by administrators without a role.
 */
class Contact extends RuleResource
{
    protected static function getResourceIdentifier()
    {
        return 'id';
    }

    public static function available(): bool
    {
        return Contacts::available();
    }

    protected function handleGET()
    {
        $this->requireSetUp();

        return $this->path() === '' ? ResourcesWrapper::wrapResources(Contacts::listed()) : Contacts::get($this->id());
    }

    protected function handlePOST()
    {
        $this->requireSetUp();
        $this->requireFullAdmin();
        if ($this->path() !== '') {
            throw $this->notThere();
        }

        return ResponseFactory::create(Contacts::create($this->body()), null, ServiceResponseInterface::HTTP_CREATED);
    }

    protected function handlePATCH()
    {
        $this->requireSetUp();
        $this->requireFullAdmin();

        return Contacts::change($this->id(), $this->body());
    }

    protected function handlePUT()
    {
        $this->requireSetUp();
        if (!preg_match('~^app/([1-9]\d{0,9})$~D', $this->path(), $m)) {
            throw $this->notThere();
        }
        if (!$this->may(Verbs::GET, "app/$m[1]") || !$this->may(Verbs::PATCH, "app/$m[1]")) {
            throw RuleError::of(403, 'app', 'Your role does not let you change this key.');
        }
        $body = $this->body();
        $id = $body['contact_id'] ?? null;
        if (!array_key_exists('contact_id', $body) || ($id !== null && (!is_scalar($id) || is_bool($id) || !preg_match('/^[1-9]\d{0,17}$/D', (string)$id)))) {
            throw RuleError::of(400, 'contact_id', "Send 'contact_id', the id of the contact who owns this key, or null for nobody.");
        }

        return Contacts::own((int)$m[1], $id === null ? null : (int)$id);
    }

    protected function handleDELETE()
    {
        $this->requireSetUp();
        $this->requireFullAdmin();

        return Contacts::remove($this->id());
    }

    private function path(): string
    {
        return trim((string)$this->resourcePath, '/');
    }

    private function id(): int
    {
        return preg_match('/^[1-9]\d{0,17}$/D', $this->path()) ? (int)$this->path() : throw $this->notThere();
    }

    private function body(): array
    {
        $body = $this->getPayloadData();

        return is_array($body) ? $body : [];
    }

    private function notThere(): \Throwable
    {
        return RuleError::of(404, 'not_found', "There is nothing at '{$this->name}/{$this->resourcePath}'.");
    }

    protected function getApiDocPaths()
    {
        $capitalized = camelize($this->getServiceName());
        $base = '/' . strtolower($this->name);
        $text = static fn(string $description) => ['type' => 'string', 'nullable' => true, 'description' => $description];
        $number = static fn(string $description) => ['type' => 'integer', 'nullable' => true, 'description' => $description];
        $object = static fn(array $properties) => ['type' => 'object', 'properties' => $properties];
        $answer = static fn(string $description, array $schema) => ['description' => $description, 'content' => ['application/json' => ['schema' => $schema]]];
        $body = static fn(array $schema) => ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]];
        $id = static fn(string $what) => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer'], 'description' => $what]];
        $contact = $object([
            'id'      => ['type' => 'integer'], 'name' => ['type' => 'string'], 'email' => $text('Where to write to.'), 'note' => $text('Such as the department.'),
            'user_id' => $number('The account of this person, if there is one.'),
            'deputy'  => ['nullable' => true] + $object(['id' => ['type' => 'integer'], 'name' => ['type' => 'string']]),
            'apps'    => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'Ids of the apps whose keys this person owns.'],
        ]);
        $given = $object([
            'name'      => ['type' => 'string', 'maxLength' => Contacts::LENGTHS['name']], 'email' => $text('An email address.'),
            'note'      => $text('Up to ' . Contacts::LENGTHS['note'] . ' characters.'), 'user_id' => $number('An account.'),
            'deputy_id' => $number('The contact who stands in.'),
        ]);
        $full = 'For administrators without a role.';

        return [
            $base => [
                'get'  => [
                    'summary' => 'List the contacts.', 'operationId' => 'get' . $capitalized . 'Contacts',
                    'description' => 'For administrators; a restricted admin needs `contact/*` on the system service.',
                    'responses' => ['200' => $answer('Contacts by name', $object(['resource' => ['type' => 'array', 'items' => $contact]]))],
                ],
                'post' => [
                    'summary' => 'Add a contact.', 'operationId' => 'create' . $capitalized . 'Contact', 'description' => $full,
                    'requestBody' => $body(['required' => ['name']] + $given), 'responses' => ['201' => $answer('The contact', $contact)],
                ],
            ],
            "$base/{id}" => [
                'get'    => [
                    'summary' => 'One contact.', 'operationId' => 'get' . $capitalized . 'Contact', 'parameters' => $id('The contact.'),
                    'responses' => ['200' => $answer('The contact', $contact)],
                ],
                'patch'  => [
                    'summary' => 'Change a contact.', 'operationId' => 'update' . $capitalized . 'Contact', 'description' => $full, 'parameters' => $id('The contact.'),
                    'requestBody' => $body($given), 'responses' => ['200' => $answer('The contact', $contact)],
                ],
                'delete' => [
                    'summary' => 'Take a contact out of the lists.', 'operationId' => 'delete' . $capitalized . 'Contact', 'parameters' => $id('The contact.'),
                    'description' => $full . ' Keys of this person have no owner afterwards. Answers this person gave keep the name.',
                    'responses' => [
                        '200' => $answer('Its id', $object(['id' => ['type' => 'integer']])),
                        '409' => ['description' => 'in_use: still decides about an API or has an open question, see `error.context.uses`.'],
                    ],
                ],
            ],
            "$base/app/{id}" => [
                'put' => [
                    'summary' => 'Say who owns a key.', 'operationId' => 'set' . $capitalized . 'AppOwner', 'parameters' => $id('The app whose key it is.'),
                    'description' => 'For administrators who may read and change the app.',
                    'requestBody' => $body(['required' => ['contact_id']] + $object(['contact_id' => $number('null: nobody.')])),
                    'responses' => [
                        '200' => $answer('The owner', $object(['app_id' => ['type' => 'integer'], 'owner' => ['nullable' => true] + $object([
                            'contact_id' => ['type' => 'integer'], 'name' => ['type' => 'string'], 'deputy' => $text('Name of the deputy.'),
                        ])])),
                        '409' => ['description' => 'agent: the key of an AI agent, whose owner is an account.'],
                    ],
                ],
            ],
        ];
    }
}
