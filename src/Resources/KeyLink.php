<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Contracts\ServiceResponseInterface;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ConflictResourceException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Resources\BaseRestResource;
use DreamFactory\Core\System\Components\KeyLinks;
use DreamFactory\Core\System\Components\KeyMail;
use DreamFactory\Core\System\Components\RuleError;
use DreamFactory\Core\Utility\LoginAttemptLimiter;
use DreamFactory\Core\Utility\ResourcesWrapper;
use DreamFactory\Core\Utility\ResponseFactory;

/**
 * Links that hand an API key to somebody once.
 *
 * Making, listing and ending them is for administrators who may read and change the key. A restricted admin needs
 * `key_link/*` on the system service in its role as well as that right on `app/{id}`. Opening one takes its token and
 * no session (see access_exceptions of the system service type).
 */
class KeyLink extends BaseRestResource
{
    use TellsOnce;

    /** Path below key_link that takes a token. */
    const OPEN = 'open';

    protected static function getResourceIdentifier()
    {
        return 'id';
    }

    /** @throws BadRequestException|ForbiddenException|NotFoundException */
    protected function handleGET()
    {
        $this->requireAdmin();
        if (!empty($this->resource)) {
            throw new NotFoundException("Resource '{$this->resourcePath}' not found for '{$this->name}'.");
        }

        return ResourcesWrapper::wrapResources(KeyLinks::listed($this->app($this->request->getParameter('app_id'))->id));
    }

    /** @throws BadRequestException|ConflictResourceException|ForbiddenException|NotFoundException */
    protected function handlePOST()
    {
        if (!KeyLinks::enabled()) {
            // the answer to a resource that does not exist
            throw new NotFoundException("Resource '{$this->name}' not found for service '{$this->getServiceName()}'.");
        }
        if (static::OPEN === $this->resourcePath) {
            return $this->open();
        }
        $this->requireAdmin();
        if (preg_match('~^([1-9]\d{0,9})/mail$~D', trim((string)$this->resourcePath, '/'), $m)) {
            return $this->mail((int)$m[1]);
        }
        if (!empty($this->resource)) {
            throw new NotFoundException("Resource '{$this->resourcePath}' not found for '{$this->name}'.");
        }
        $app = $this->app($this->getPayloadData('app_id'));
        $validFor = $this->getPayloadData('valid_for') ?? KeyLinks::DEFAULT_VALID_FOR;
        if (!is_string($validFor) || !isset(KeyLinks::VALID_FOR[$validFor])) {
            throw new BadRequestException("'valid_for' is one of: " . implode(', ', array_keys(KeyLinks::VALID_FOR)) . '.');
        }
        if (!$app->is_active) {
            throw new ConflictResourceException('The key is switched off. Switch it on, then make a link.');
        }

        $show = KeyLinks::shown($this->getPayloadData('show'));
        $forWhom = KeyLinks::whom($this->getPayloadData('for_whom'));
        $mail = $this->getPayloadData('mail_to');
        $people = $this->people($mail);
        $link = KeyLinks::make($app, $validFor, $show, $forWhom);
        if ($mail !== null) {
            $link += KeyMail::send($people, (string)$app->name, $link['token'], $link['expires_at'], KeyLinks::me());
        }

        return ResponseFactory::create($link, null, ServiceResponseInterface::HTTP_CREATED);
    }

    /**
     * POST key_link/{id}/mail {token, mail_to}: sends a link to more people. The server keeps only a digest of the token,
     * so whoever still has it sends it along.
     *
     * @throws BadRequestException|ForbiddenException|NotFoundException|RestException
     */
    protected function mail(int $id): array
    {
        if (!$link = KeyLinks::find($id)) {
            throw new NotFoundException("Link '$id' not found.");
        }
        $this->requireRightTo((int)$link->app_id);
        $token = $this->getPayloadData('token');
        if (null !== $this->request->getParameter('token') || !is_string($token) || $token === '') {
            throw new BadRequestException("Send 'token' in the body of the request, not in the address.");
        }
        if (!$people = $this->people($this->getPayloadData('mail_to'))) {
            throw RuleError::of(400, 'mail_to', "'mail_to' is a list of ids of contacts.");
        }
        $app = KeyLinks::requireOpen($link, $token);

        return ['id' => $id] + KeyMail::send($people, (string)$app->name, $token, KeyLinks::expiresAt($link), KeyLinks::me());
    }

    /**
     * @return object[] KeyMail::people()
     * @throws ForbiddenException|RestException
     */
    protected function people($ids): array
    {
        if ($ids !== null && $ids !== []) {
            $this->getService()->checkPermission(Verbs::GET, 'contact');
        }

        return KeyMail::people($ids);
    }

    /** @throws ForbiddenException|NotFoundException */
    protected function handleDELETE()
    {
        $this->requireAdmin();
        if (empty($this->resource)) {
            return false;
        }
        $link = ctype_digit($this->resourcePath) ? KeyLinks::find((int)$this->resourcePath) : null;
        if (!$link) {
            throw new NotFoundException("Link '{$this->resourcePath}' not found.");
        }
        $this->requireRightTo((int)$link->app_id);

        return KeyLinks::end($link);
    }

    /** @throws BadRequestException|NotFoundException */
    protected function open(): array
    {
        $token = $this->getPayloadData('token');
        if (null !== $this->request->getParameter('token') || !is_string($token) || $token === '') {
            throw new BadRequestException("Send 'token' in the body of the request, not in the address.");
        }
        // counted per client address, together with failed sign-ins; a link that has ended is no failed attempt
        $key = LoginAttemptLimiter::attempt(null, fn() => KeyLinks::available() ? KeyLinks::open($token) ?? false : false);
        if (!$key) {
            throw new NotFoundException('There is no such link. Check that it was copied as a whole.');
        }

        return $key;
    }

    /**
     * The role check has already run in AccessCheck and decides for a restricted admin. It would also pass any role
     * that grants the system service, so require an admin account here.
     */
    protected function requireAdmin()
    {
        if (!boolval(session('user.is_sys_admin'))) {
            throw new ForbiddenException('Links for keys are limited to administrators.');
        }
        if (!KeyLinks::available()) {
            throw new NotFoundException('Links for keys are not set up yet. Run: php artisan migrate');
        }
    }

    /** @throws ForbiddenException */
    protected function requireRightTo(int $appId): void
    {
        foreach ([Verbs::GET, Verbs::PATCH] as $verb) {
            $this->getService()->checkPermission($verb, "app/$appId");
        }
    }

    /**
     * @param mixed $id
     *
     * @throws BadRequestException|ForbiddenException|NotFoundException
     */
    protected function app($id): object
    {
        $id = is_scalar($id) && !is_bool($id) ? filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;
        if (!$id) {
            throw new BadRequestException("Send 'app_id', the id of the app whose key it is.");
        }
        $this->requireRightTo($id);
        if (!$app = KeyLinks::app($id)) {
            throw new NotFoundException("Record with identifier '$id' not found.");
        }

        return $app;
    }

    protected function getApiDocPaths()
    {
        $capitalized = camelize($this->getServiceName());
        $base = '/' . strtolower($this->name);
        $text = fn(string $description = '', array $more = []) => array_filter(['type' => 'string', 'description' => $description]) + $more;
        $time = fn(string $description) => $text($description . ' (UTC)', ['nullable' => true]);
        $object = fn(array $properties) => ['type' => 'object', 'properties' => $properties];
        $answer = fn(string $description, ?array $schema = null) => ['description' => $description] +
            ($schema ? ['content' => ['application/json' => ['schema' => $schema]]] : []);
        $body = fn(array $schema) => ['required' => true, 'content' => ['application/json' => ['schema' => $schema]]];
        $link = $object([
            'id'         => ['type' => 'integer'],
            'app_id'     => ['type' => 'integer'],
            'state'      => $text('key_changed: the key was replaced, deleted or switched off since.', [
                'enum' => [KeyLinks::OPEN, KeyLinks::OPENED, KeyLinks::EXPIRED, KeyLinks::ENDED, KeyLinks::KEY_CHANGED],
            ]),
            'for_whom'   => $text('For whom it was made.', ['nullable' => true]),
            'made_by'    => $text('Who made it.', ['nullable' => true]),
            'made_at'    => $time('When it was made'),
            'expires_at' => $time('Until when it can be opened'),
            'opened_at'  => $time('When it was opened'),
            'ended_at'   => $time('When somebody ended it'),
        ]);
        $who = 'For administrators who may read and change the app; a restricted admin also needs `key_link/*` access on ' .
            'the system service. ';

        return [
            $base                        => [
                'get'  => [
                    'summary'     => 'List the links of a key.',
                    'description' => $who . 'The latest first, for ' . KeyLinks::KEEP_DAYS . ' days after their end. Never with the token.',
                    'operationId' => 'get' . $capitalized . 'KeyLinks',
                    'parameters'  => [
                        [
                            'name' => 'app_id', 'in' => 'query', 'required' => true, 'schema' => ['type' => 'integer'],
                            'description' => 'The app whose key it is.',
                        ],
                    ],
                    'responses'   => [
                        '200' => $answer('Links', $object(['resource' => ['type' => 'array', 'items' => $link]])),
                    ],
                ],
                'post' => [
                    'summary'     => 'Make a link that shows a key once.',
                    'description' => $who . 'The token is in this answer only. The server setting `key_links` ' .
                        '(DF_KEY_LINKS) turns making and opening links off. POST requests to this resource raise no events.',
                    'operationId' => 'create' . $capitalized . 'KeyLink',
                    'requestBody' => $body(['required' => ['app_id']] + $object([
                        'app_id'    => ['type' => 'integer', 'description' => 'The app whose key it is.'],
                        'valid_for' => $text('How long it can be opened.', [
                            'enum' => array_keys(KeyLinks::VALID_FOR), 'default' => KeyLinks::DEFAULT_VALID_FOR,
                        ]),
                        'for_whom'  => $text('For whom it is, to tell several links of a key apart. Only administrators see it.', [
                            'maxLength' => KeyLinks::MOST_WHOM,
                        ]),
                        'mail_to'   => [
                            'type' => 'array', 'items' => ['type' => 'integer'],
                            'description' => 'Contacts (system/contact) to send the link to by e-mail. The message has the link, never the key.',
                        ],
                        'show'      => [
                            'type' => 'array', 'items' => $text('', ['enum' => KeyLinks::SHOW]),
                            'description' => 'What the page of the link shows besides the key: some rows of up to three tables as ' .
                                'the key gets them, and a file (OpenAPI) that describes what it may call.',
                        ],
                    ])),
                    'responses'   => [
                        '201' => $answer('The link', $object([
                            'id' => ['type' => 'integer'], 'token' => $text(), 'expires_at' => $time('Until when it can be opened'),
                            'mailed' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'With mail_to: contacts it was sent to.'],
                            'not_mailed' => ['type' => 'array', 'items' => ['type' => 'integer'], 'description' => 'With mail_to: contacts it could not be sent to. The link stands and can be copied.'],
                        ])),
                        '409' => $answer('The key is switched off.'),
                    ],
                ],
            ],
            $base . '/{id}'              => [
                'delete' => [
                    'summary'     => 'End a link.',
                    'description' => $who . 'Answers with the link as it is now; one that was opened before stays `opened`.',
                    'operationId' => 'delete' . $capitalized . 'KeyLink',
                    'parameters'  => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'responses'   => ['200' => $answer('The link', $link)],
                ],
            ],
            $base . '/{id}/mail'         => [
                'post' => [
                    'summary'     => 'Send a link to more people.',
                    'description' => $who . 'The server does not keep the token, so it is sent along and has to be the one of this link.',
                    'operationId' => 'mail' . $capitalized . 'KeyLink',
                    'parameters'  => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]],
                    'requestBody' => $body(['required' => ['token', 'mail_to']] + $object([
                        'token' => $text(), 'mail_to' => ['type' => 'array', 'items' => ['type' => 'integer']],
                    ])),
                    'responses'   => [
                        '200' => $answer('Whom it was sent to: mailed, not_mailed.'),
                        '409' => $answer('The token is not the one of this link.'),
                        '410' => $answer('The link gives nothing any more.'),
                    ],
                ],
            ],
            $base . '/' . static::OPEN => [
                'post' => [
                    'summary'     => 'Get the key of a link, once.',
                    'description' => 'Needs no session. Unknown tokens count as failed attempts of the client address, like sign-ins.',
                    'operationId' => 'open' . $capitalized . 'KeyLink',
                    'requestBody' => $body(['required' => ['token']] + $object(['token' => $text()])),
                    'responses'   => [
                        '200' => $answer('The key', $object([
                            'name'       => $text('Name of the app.'),
                            'api_key'    => $text(),
                            'active'     => ['type' => 'boolean', 'description' => 'false: its role is switched off, calls are refused for now.'],
                            'can'        => [
                                'type'        => 'array',
                                'description' => 'What the role of the key allows. Without a service: every API. The entry ' .
                                    'that fits a call best decides; one without verbs allows nothing.',
                                'items'       => $object([
                                    'service'    => $text('', ['nullable' => true]),
                                    'label'      => $text('', ['nullable' => true]),
                                    'type'       => $text('', ['nullable' => true]),
                                    'components' => ['type' => 'array', 'items' => $text()],
                                    'verbs'      => ['type' => 'array', 'items' => $text()],
                                ]),
                            ],
                            'made_by'    => $text('Who made the link.', ['nullable' => true]),
                            'expires_at' => $time('Until when the link could be opened'),
                            'tables'     => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'With show: up to three tables or APIs, with rows as the key gets them. Without rows, `rows_why` says why: ' .
                                'not_a_table, not_read, limited, slow, failed, or charged: reading them can cost money (see charged_rows); then `columns` names its columns.'],
                            'limits'     => ['type' => 'array', 'items' => ['type' => 'object'], 'description' => 'With show: rate limits of the role of the key.'],
                            'openapi'    => ['type' => 'object', 'description' => 'With show: file. An OpenAPI description of what the key may call.'],
                        ])),
                        '404' => $answer('No link has this token.'),
                        '410' => $answer('The link gives nothing any more: `error.context.code` is opened, expired, ended or ' .
                            'key_changed, `at` the time, `made_by` who made it, `key` what happened to the key (replaced, deleted, off).'),
                        '429' => $answer('Too many failed attempts.'),
                    ],
                ],
            ],
        ];
    }

    protected function getApiDocRequests()
    {
        return [];
    }

    protected function getApiDocResponses()
    {
        return [];
    }

    protected function getApiDocSchemas()
    {
        return [];
    }
}
