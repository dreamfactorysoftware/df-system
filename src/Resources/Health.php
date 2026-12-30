<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Resources\BaseRestResource;
use DreamFactory\Core\System\Components\HealthChecks;
use DreamFactory\Core\System\Components\SetupChecks;
use DreamFactory\Core\Utility\Session;

/**
 * Whether the system database, the cache, the disk and the scheduler of this server work, and whether its packages, app
 * key, address and mail are set up as they should be. POST {"confirm": "app_key_saved"} notes that the app key in use is
 * saved outside the server, which the server cannot know by itself.
 *
 * Admin accounts only. A restricted admin also needs `health/*` on the system service in its role. A role grant
 * alone, for a non-admin user or an API key, is refused. The answer is 200 also when something does not work.
 */
class Health extends BaseRestResource
{
    /** What can be confirmed. */
    const KEY_SAVED = 'app_key_saved';

    protected static function getResourceIdentifier()
    {
        return 'name';
    }

    /**
     * The role check has already run in AccessCheck and decides for a restricted admin. It would also pass any role
     * that grants the system service, so require an admin account here.
     */
    protected function requireAdmin()
    {
        if (!boolval(session('user.is_sys_admin'))) {
            throw new ForbiddenException('The state of the server is limited to administrators.');
        }
    }

    /**
     * @return array
     * @throws ForbiddenException|NotFoundException
     */
    protected function handleGET()
    {
        $this->requireAdmin();
        if (!empty($this->resource)) {
            throw new NotFoundException("Health resource '{$this->resourcePath}' not found.");
        }

        return HealthChecks::run();
    }

    /**
     * @return array the checks as they are now
     * @throws BadRequestException|ForbiddenException|NotFoundException
     */
    protected function handlePOST()
    {
        $this->requireAdmin();
        if (!Session::isSysAdmin()) {
            throw new ForbiddenException('Only an administrator without restrictions can confirm this.');
        }
        if (!empty($this->resource)) {
            throw new NotFoundException("Health resource '{$this->resourcePath}' not found.");
        }
        if ($this->getPayloadData('confirm') !== static::KEY_SAVED) {
            throw new BadRequestException("confirm must be '" . static::KEY_SAVED . "'.");
        }
        SetupChecks::confirmKeySaved();

        return HealthChecks::run();
    }

    protected function getApiDocPaths()
    {
        $capitalized = camelize($this->getServiceName());

        return [
            '/' . strtolower($this->name) => [
                'get' => [
                    'summary'     => 'Retrieve whether the server works.',
                    'description' =>
                        'Checks the system database, the cache, disk space and the scheduler of the node that answers. ' .
                        'Admin accounts only; a restricted admin also needs `health/*` access on the system service. ' .
                        'The status code is 200 also when a check fails. Dates are UTC. `setup` says whether the packages, ' .
                        'the app key, the address and the mail are set up as they should be; `status` does not depend on it.',
                    'operationId' => 'get' . $capitalized . 'Health',
                    'responses'   => [
                        '200' => [
                            'description' => 'State of the server',
                            'content'     => ['application/json' => ['schema' => $this->docSchema()]],
                        ],
                    ],
                ],
                'post' => [
                    'summary'     => 'Confirm what the server cannot know.',
                    'description' => 'Notes that the app key in use is saved outside the server. The key is not sent and not ' .
                        'answered. Administrators without restrictions only.',
                    'operationId' => 'confirm' . $capitalized . 'Health',
                    'requestBody' => [
                        'required' => true,
                        'content'  => ['application/json' => ['schema' => [
                            'type'       => 'object',
                            'required'   => ['confirm'],
                            'properties' => ['confirm' => ['type' => 'string', 'enum' => [static::KEY_SAVED]]],
                        ]]],
                    ],
                    'responses'   => [
                        '200' => [
                            'description' => 'State of the server',
                            'content'     => ['application/json' => ['schema' => $this->docSchema()]],
                        ],
                    ],
                ],
            ],
        ];
    }

    protected function docSchema(): array
    {
        $text = fn(string $description, array $more = []) => ['type' => 'string', 'description' => $description] + $more;

        return [
            'type'       => 'object',
            'properties' => [
                'status'     => $text('`problem` when a check failed.', ['enum' => [HealthChecks::OK, HealthChecks::PROBLEM]]),
                'checked_at' => $text('Time of the checks (UTC).'),
                'checks'     => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'name'   => $text('What was checked.', ['enum' => ['database', 'cache', 'disk', 'scheduler']]),
                            'ok'     => ['type' => 'boolean', 'nullable' => true, 'description' => 'null when it is not known.'],
                            'code'   => $text('The result as a word that does not change.'),
                            'detail' => $text('The result as a sentence.'),
                            'params' => ['type' => 'object', 'description' => 'Figures: free and total bytes, last_at, minutes since the last run.'],
                            'ms'     => ['type' => 'number', 'description' => 'Duration of the check in milliseconds.'],
                            'consequence' => $text('What a failed check means for the people and apps that use the ' .
                                'server; null for the others.', ['nullable' => true]),
                            'affects'     => [
                                'type'        => 'array',
                                'description' => 'What waits for a scheduler that does not run.',
                                'items'       => [
                                    'type'       => 'object',
                                    'properties' => [
                                        'what'  => $text('What it is.', ['enum' => ['alerts', 'scheduled_tasks']]),
                                        'count' => ['type' => 'integer'],
                                    ],
                                ],
                            ],
                            'gone'        => [
                                'type'        => 'object',
                                'nullable'    => true,
                                'description' => 'The last time without scheduled runs, for a day after it ended: ' .
                                    'from, to (UTC), minutes and detail.',
                            ],
                        ],
                    ],
                ],
                'setup'      => [
                    'type'  => 'array',
                    'items' => [
                        'type'       => 'object',
                        'properties' => [
                            'name'   => $text('What was checked.', ['enum' => SetupChecks::NAMES]),
                            'ok'     => ['type' => 'boolean', 'nullable' => true, 'description' => 'null when it is not known.'],
                            'code'   => $text('The result as a word that does not change.'),
                            'detail' => $text('The result as a sentence.'),
                            'params' => ['type' => 'object', 'description' => 'Figures, and for administrators without restrictions names.'],
                            'fix'    => [
                                'type'        => 'object',
                                'nullable'    => true,
                                'description' => 'What helps: `commands` to run on the server in this order, `fill` names what is ' .
                                    'to be filled in between braces, `confirm` what can be sent back with POST; or a `page` of ' .
                                    'the admin interface. For administrators without restrictions.',
                            ],
                            'ms'     => ['type' => 'number', 'description' => 'Duration of the check in milliseconds.'],
                        ],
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
