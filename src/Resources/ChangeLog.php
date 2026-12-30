<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Resources\BaseRestResource;
use DreamFactory\Core\System\Components\ChangeLog as Recorder;
use DreamFactory\Core\System\Components\ChangeLogOlder;
use DreamFactory\Core\System\Components\ChangeLogReport;
use DreamFactory\Core\System\Components\ChangeLogUndo;
use DreamFactory\Core\System\Components\SystemCall;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * Who changed APIs, keys, roles, limits, users and settings, newest first, and taking one of these changes back.
 *
 * Admin accounts only. A restricted admin also needs `change_log/*` on the system service in its role. A role grant
 * alone, for a non-admin user or an API key, is refused.
 */
class ChangeLog extends BaseRestResource
{
    const DEFAULT_LIMIT = 50;

    const MAX_LIMIT = 200;

    protected static function getResourceIdentifier()
    {
        return 'id';
    }

    /**
     * The role check has already run in AccessCheck and decides for a restricted admin. It would also pass any role
     * that grants the system service, so require an admin account here.
     */
    protected function requireAdmin()
    {
        if (!boolval(session('user.is_sys_admin'))) {
            throw new ForbiddenException('The change log is limited to administrators.');
        }
    }

    /**
     * @return array
     * @throws BadRequestException|ForbiddenException|NotFoundException
     */
    protected function handleGET()
    {
        $this->requireAdmin();
        if (!empty($this->resource)) {
            throw new NotFoundException("Change log resource '{$this->resourcePath}' not found.");
        }
        $filter = $this->filter();
        if (!Schema::hasTable(Recorder::TABLE)) {
            throw new NotFoundException('The change log is not set up yet. Run: php artisan migrate');
        }
        $report = ChangeLogReport::build($filter);

        // Always wrapped, since the report carries meta alongside the records.
        return [
            config('df.resources_wrapper', 'resource') => $report['resource'],
            'meta'                                     => $report['meta'],
        ];
    }

    /**
     * POST change_log/{id}/undo takes an entry back, with whole=true all that the same action changed.
     *
     * The old values are put back with a call of the person's own to the resource of the record, so the role of a
     * restricted admin has to allow that change as well.
     *
     * @return array
     * @throws BadRequestException|ForbiddenException|NotFoundException
     */
    protected function handlePOST()
    {
        $this->requireAdmin();
        if (!preg_match('~^change_log/([1-9]\d{0,17})/undo$~', strtolower($this->name) . '/' . trim((string)$this->resourcePath, '/'), $m)) {
            throw new BadRequestException('Entries cannot be added. Use POST change_log/{id}/undo to take one back.');
        }
        if (!Schema::hasTable(Recorder::TABLE)) {
            throw new NotFoundException('The change log is not set up yet. Run: php artisan migrate');
        }

        $body = (array)$this->getPayloadData();
        if (!is_string($body['reason'] ?? '')) {
            throw new BadRequestException('reason must be text.');
        }
        Recorder::because($body['reason'] ?? null);
        $send = fn(...$call) => $this->send(...$call);
        $whole = filter_var($this->text('whole') ?? $body['whole'] ?? false, FILTER_VALIDATE_BOOLEAN);

        return $whole ? ChangeLogUndo::undoAction((int)$m[1], $send) : ChangeLogUndo::undo((int)$m[1], $send);
    }

    /** @throws RestException when the call was refused or failed */
    protected function send(string $resource, string $verb, array $payload): void
    {
        SystemCall::send($resource, $verb, $payload, [], $this->getServiceName());
    }

    /** @throws BadRequestException */
    protected function filter(): array
    {
        $types = $this->text('type');
        $types = $types === null ? [] : array_values(array_filter(array_map('trim', explode(',', strtolower($types))), 'strlen'));
        foreach ($types as $type) {
            if (!preg_match('/^[a-z_]{1,16}$/', $type)) {
                throw new BadRequestException('type must be a comma-separated list of record types, such as role,key.');
            }
        }
        $recordId = $this->text('record_id');
        if ($recordId !== null && count($types) !== 1) {
            throw new BadRequestException('record_id needs exactly one type.');
        }
        $action = $this->text('action');
        if ($action !== null && !in_array($action = strtolower($action), Recorder::ACTIONS, true)) {
            throw new BadRequestException(
                "Invalid action '$action'. Use one of: " . implode(', ', Recorder::ACTIONS) . '.'
            );
        }

        return [
            'limit'     => min($this->number('limit') ?? static::DEFAULT_LIMIT, static::MAX_LIMIT),
            'before'    => $this->number('before'),
            'since'     => $this->date('since'),
            'until'     => $this->date('until'),
            'actor_id'  => $this->number('actor_id', 2147483647),
            'types'     => $types,
            'record_id' => $recordId,
            'action'    => $action,
            'undo'      => filter_var($this->text('undo') ?? false, FILTER_VALIDATE_BOOLEAN),
            'grouped'   => filter_var($this->text('grouped') ?? false, FILTER_VALIDATE_BOOLEAN),
            'older'     => filter_var($this->text('older') ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    /** @throws BadRequestException */
    protected function text(string $name): ?string
    {
        $value = $this->request->getParameter($name);
        if (is_array($value)) {
            throw new BadRequestException("$name must be text.");
        }
        $value = trim((string)$value);

        return $value === '' ? null : $value;
    }

    /** @throws BadRequestException */
    protected function number(string $name, int $max = PHP_INT_MAX): ?int
    {
        $value = $this->text($name);
        if ($value !== null && (!preg_match('/^[1-9]\d{0,17}$/', $value) || (int)$value > $max)) {
            throw new BadRequestException("$name must be a positive integer.");
        }

        return $value === null ? null : (int)$value;
    }

    /** @throws BadRequestException */
    protected function date(string $name): ?string
    {
        $value = $this->text($name);
        if ($value === null) {
            return null;
        }
        // "+" of a time zone arrives as a space when it is not encoded; words like "yesterday" are no dates
        if (preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+ -]\d{2}:?\d{2})?)?$/', $value)) {
            try {
                $value = preg_replace('/(\d{2}:\d{2}(?::\d{2}(?:\.\d+)?)?) (\d{2}:?\d{2})$/', '$1+$2', $value);

                return Carbon::parse($value, 'UTC')->utc()->format('Y-m-d H:i:s');
            } catch (\Throwable $e) {
                // answered below
            }
        }
        throw new BadRequestException("$name must be a date in UTC, such as 2026-01-31 or 2026-01-31 14:30:00.");
    }

    protected function getApiDocPaths()
    {
        $capitalized = camelize($this->getServiceName());
        $query = fn(string $name, string $description, array $schema) => [
            'name' => $name, 'in' => 'query', 'description' => $description, 'schema' => $schema,
        ];

        return [
            '/' . strtolower($this->name) => [
                'get' => [
                    'summary'     => 'Retrieve who changed APIs, keys, roles, limits, users and settings.',
                    'description' =>
                        'Newest first, one entry per request and record. Admin accounts only; a restricted admin also ' .
                        'needs `change_log/*` access on the system service. Values of secret fields are never recorded: ' .
                        'such a change only names the field. Dates are UTC. Every write to the system service accepts the ' .
                        'query parameter `' . Recorder::NOTE . '` (up to ' . Recorder::NOTE_LENGTH . ' characters), returned ' .
                        'here as `note` with everything that call changed. All writes with the same `' . Recorder::ACTION .
                        '` (query parameter, 8 to 64 letters, digits, dots, hyphens and underscores) are one action. `origin` ' .
                        'says where a change came from: interface, api, command_line, scan, link, answer or ai_client (an AI client ' .
                        'with the administration tools; `client` is its name, `actor` who signed in with it). The log knows nothing from ' .
                        'before meta.since; meta.before_since lists what other records know of that time (created, and ' .
                        'changed or deleted where an alert was sent about it), see `older`.',
                    'operationId' => 'get' . $capitalized . 'ChangeLog',
                    'parameters'  => [
                        $query('limit', 'Entries per page, at most ' . static::MAX_LIMIT . '.', [
                            'type' => 'integer', 'minimum' => 1, 'maximum' => static::MAX_LIMIT,
                            'default' => static::DEFAULT_LIMIT,
                        ]),
                        $query('before', 'Entries older than this id: next_before of the previous page.', ['type' => 'integer']),
                        $query('since', 'Changes made at or after this time (UTC).', ['type' => 'string', 'format' => 'date-time']),
                        $query('until', 'Changes made at or before this time (UTC).', ['type' => 'string', 'format' => 'date-time']),
                        $query('actor_id', 'Changes made by this user.', ['type' => 'integer']),
                        $query(
                            'type',
                            'Comma-separated record types: api, key, role, limit, user, admin, cors, lookup, template, ' .
                            'script, task, mcp, masking, setting, alert_channel, alert_rule, contact, decision, charged_rows, meaning.',
                            ['type' => 'string']
                        ),
                        $query('record_id', 'Changes of one record. Needs exactly one type.', ['type' => 'string']),
                        $query('action', 'What happened to the record.', ['type' => 'string', 'enum' => Recorder::ACTIONS]),
                        $query('undo', 'true: say with each entry whether it can be taken back now (`undo`).', ['type' => 'boolean']),
                        $query(
                            'grouped',
                            'true: one record per action, newest first: all that one request changed, or all requests with the ' .
                            'same change_id (`entries`, `count`), who took it back when and why (`undone`, with `note`, `after_seconds` and `tried`: it stood for ten minutes at most), and with undo=true one ' .
                            '`undo` for all of it, with the records it would remove again (`removes`).',
                            ['type' => 'boolean']
                        ),
                        $query(
                            'older',
                            'true: adds what other records know of the time before this log begins (meta.since), as meta.older: ' .
                            'when the records there are were created, and what the log of alerts has. Newest first, at most ' .
                            ChangeLogOlder::MOST . ' (meta.older_more: there are more), with the same filters but not a part of the pages. ' .
                            '`source` is record or alert_log; `person_recorded` is false where nobody wrote down who it was.',
                            ['type' => 'boolean']
                        ),
                    ],
                    'responses'   => [
                        '200' => [
                            'description' => 'Changes',
                            'content'     => ['application/json' => ['schema' => ['type' => 'object']]],
                        ],
                    ],
                ],
            ],
            '/' . strtolower($this->name) . '/{id}/undo' => [
                'post' => [
                    'summary'     => 'Take back one change.',
                    'description' =>
                        'Puts the old values back, with the same rights and checks as changing them by hand. Only while nothing ' .
                        'newer touched them: otherwise 409, with `context.reason` changed_since, gone (a record it concerns no ' .
                        'longer exists) or not_kept (added and removed records, secrets, long texts, service configurations); with ' .
                        'whole=true also taken_back and in_use (something it made is used by something else).',
                    'operationId' => 'undo' . $capitalized . 'ChangeLog',
                    'parameters'  => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                        $query('whole', 'true: all that the same action changed. Keys, roles and limits it made are removed again.', ['type' => 'boolean']),
                        $query(Recorder::NOTE, 'Why it is taken back; `reason` in the body does the same.', ['type' => 'string', 'maxLength' => Recorder::NOTE_LENGTH]),
                    ],
                    'responses'   => [
                        '200' => [
                            'description' => 'What was put back',
                            'content'     => ['application/json' => ['schema' => ['type' => 'object']]],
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
