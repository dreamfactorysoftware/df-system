<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\System\Components\RuleError;
use DreamFactory\Core\System\Components\RuleSheet as Sheet;
use DreamFactory\Core\System\Components\SheetScope;

/** system/rule_sheet: what every role may do with every API and table, and who calls with it. */
class RuleSheet extends RuleResource
{
    /** It needs no table of its own. */
    public static function available(): bool
    {
        return true;
    }

    protected function handleGET()
    {
        $this->requireSetUp();
        if ((string)$this->resourcePath !== '') {
            throw RuleError::of(404, 'not_found', "There is nothing at '{$this->name}/{$this->resourcePath}'.");
        }
        $service = $this->text('service');
        $refresh = $this->request->getParameterAsBool('refresh');
        if ($refresh && $service === null) {
            throw RuleError::of(400, 'refresh', "'refresh' reads the tables of one API: name it with 'service'.");
        }

        return Sheet::of(SheetScope::ofSession(fn(string $verb, string $resource) => $this->may($verb, $resource)), [
            'tables'  => $this->request->getParameterAsBool('tables'),
            'service' => $service,
            'role'    => $this->number('role', null, 1),
            'q'       => $this->text('q'),
            'limit'   => $this->number('limit', Sheet::TABLES, 1, Sheet::MAX_TABLES),
            'offset'  => $this->number('offset', 0, 0),
            'refresh' => $refresh,
        ]);
    }

    private function text(string $name): ?string
    {
        $given = $this->request->getParameter($name);
        if ($given !== null && !is_string($given)) {
            throw RuleError::of(400, $name, "'$name' is a text.");
        }

        return trim((string)$given) === '' ? null : trim($given);
    }

    private function number(string $name, ?int $default, int $min, int $max = PHP_INT_MAX): ?int
    {
        $given = $this->request->getParameter($name);
        if ($given === null || $given === '') {
            return $default;
        }
        $number = is_scalar($given) ? filter_var($given, FILTER_VALIDATE_INT, ['options' => ['min_range' => $min, 'max_range' => $max]]) : false;

        return $number !== false ? $number
            : throw RuleError::of(400, $name, "'$name' is a whole number from $min" . ($max === PHP_INT_MAX ? ' on.' : " to $max."));
    }

    protected function getApiDocPaths()
    {
        $capitalized = camelize($this->getServiceName());
        $object = ['type' => 'object'];
        $list = ['type' => 'array', 'items' => $object];
        $parameter = static fn(string $name, string $type, string $description) => [
            'name' => $name, 'in' => 'query', 'schema' => ['type' => $type], 'description' => $description,
        ];

        return [
            '/' . strtolower($this->name) => [
                'get' => [
                    'summary'     => 'What every role may do with every API and table, and who calls with it.',
                    'description' => 'For administrators; a restricted admin needs `rule_sheet` on the system service, sees what it may read elsewhere and is ' .
                        'told the number of the rest. r: GET, c: POST, u: PUT or PATCH, d: DELETE. The tables are those of the ' .
                        'last time DreamFactory read them. Without a parameter only the number of tables per role is told.',
                    'operationId' => 'get' . $capitalized . 'RuleSheet',
                    'parameters'  => [
                        $parameter('tables', 'boolean', 'The tables of all APIs, up to ' . Sheet::MAX_CELLS . ' tables times roles; else `meta.too_large`.'),
                        $parameter('service', 'string', 'The tables of this API only.'),
                        $parameter('role', 'integer', 'Only this role.'),
                        $parameter('q', 'string', 'Tables with this in their name, in all APIs.'),
                        $parameter('limit', 'integer', 'Tables with `service` or `q`, up to ' . Sheet::MAX_TABLES . '. Default ' . Sheet::TABLES . '.'),
                        $parameter('offset', 'integer', 'Tables to skip.'),
                        $parameter('refresh', 'boolean', 'With `service`: read the tables from the database again.'),
                    ],
                    'responses'   => [
                        '200' => ['description' => 'The sheet', 'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => [
                            'version' => ['type' => 'string', 'description' => 'Another one when anything in the answer is.'],
                            'apis'    => $list, 'tables' => $list, 'other' => $list, 'roles' => $list, 'callers' => $list,
                            'admins'  => ['description' => 'For a restricted admin their number.'] + $list,
                            'without_role' => ['type' => 'integer', 'description' => 'Keys without a role.'],
                            'hidden'  => $object, 'meta' => $object,
                        ]]]]],
                        '404' => ['description' => 'No such API or role: `error.context.code` is service or role.'],
                        '502' => ['description' => 'With `refresh`: the database could not be read.'],
                    ],
                ],
            ],
        ];
    }
}
