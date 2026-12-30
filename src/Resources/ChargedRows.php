<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\ChargedApis;
use DreamFactory\Core\System\Components\ChargedRows as Rows;
use DreamFactory\Core\System\Components\RuleError;
use DreamFactory\Core\Utility\ResourcesWrapper;
use Illuminate\Support\Facades\DB;

/**
 * system/charged_rows: whether the page of a key link shows rows of an API whose database charges for being read.
 *
 * For administrators who may change the API. A restricted admin needs `charged_rows/*` on the system service in its role
 * as well.
 */
class ChargedRows extends RuleResource
{
    /** The largest id a service can have. */
    private const LARGEST = 2147483647;

    public static function available(): bool
    {
        return Rows::available();
    }

    protected static function getResourceIdentifier()
    {
        return 'service_id';
    }

    protected function handleGET()
    {
        $this->requireSetUp();
        if (!empty($this->resource)) {
            return Rows::described([$this->service(Verbs::GET)])[0];
        }
        $services = static::services()->orderBy('name')->get()->all();
        $charged = ChargedApis::among($services);
        $all = $this->may(Verbs::GET, 'service');

        return ResourcesWrapper::wrapResources(Rows::described(array_values(array_filter(
            $services,
            fn(object $service) => isset($charged[(int)$service->id]) && ($all || $this->may(Verbs::GET, "service/{$service->id}"))
        ))));
    }

    protected function handlePATCH()
    {
        $this->requireSetUp();
        if (empty($this->resource)) {
            throw RuleError::of(400, 'service', 'Say which API: charged_rows/{id}.');
        }
        $service = $this->service(Verbs::PATCH);
        $show = $this->getPayloadData('show_rows');
        if (!is_bool($show)) {
            throw RuleError::of(400, 'show_rows', "Send 'show_rows', true or false.");
        }
        if ($show) {
            if (!isset(ChargedApis::among([$service])[(int)$service->id])) {
                throw RuleError::of(409, 'not_charged', 'Reading this API is not known to cost money. Its rows are shown anyway.');
            }
            if ($this->getPayloadData('acknowledged_cost') !== true) {
                throw RuleError::of(400, Rows::NOT_ACKNOWLEDGED, "Reading rows of '{$service->name}' can cost money each time. Send 'acknowledged_cost': true to switch it on.");
            }
        }
        Rows::set($service, $show);

        return Rows::described([$service])[0];
    }

    /** The API of the address, when the person may do this with it. */
    private function service(string $verb): object
    {
        $id = (string)$this->resourcePath;
        if (!preg_match('/^[1-9]\d{0,9}$/D', $id) || (int)$id > self::LARGEST) {
            throw RuleError::of(404, 'service', "There is no API '$id'. Send its id.");
        }
        if (!$this->may($verb, "service/$id")) {
            throw RuleError::of(403, 'not_allowed', 'Your role does not allow this for this API.', ['resource' => "service/$id"]);
        }

        return static::services()->where('id', (int)$id)->first() ?? throw RuleError::of(404, 'service', "There is no API $id.");
    }

    private static function services(): \Illuminate\Database\Query\Builder
    {
        return DB::table('service')->select(['id', 'name', 'label', 'type']);
    }

    protected function getApiDocPaths()
    {
        $capitalized = camelize($this->getServiceName());
        $text = ['type' => 'string'];
        $flag = ['type' => 'boolean'];
        $one = ['type' => 'object', 'properties' => [
            'service_id' => ['type' => 'integer'],
            'service'    => $text,
            'label'      => $text,
            'type'       => $text,
            'charged'    => $flag + ['description' => 'Reading its database can cost money.'],
            'show_rows'  => $flag + ['description' => 'Whether the page of a key link shows its rows all the same.'],
            'by'         => $text + ['nullable' => true, 'description' => 'Who switched it last, on or off.'],
            'at'         => $text + ['nullable' => true, 'description' => 'When (UTC).'],
        ]];
        $answer = static fn(string $description, array $schema) => ['description' => $description, 'content' => ['application/json' => ['schema' => $schema]]];
        $id = [['name' => 'service_id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']]];
        $who = 'For administrators who may read the API, and to switch it may change it; a restricted admin also needs `charged_rows/*` access on the system service. ';
        $base = '/' . strtolower($this->name);

        return [
            $base                   => [
                'get' => [
                    'summary'     => 'List the APIs whose database charges for being read.',
                    'description' => $who,
                    'operationId' => 'get' . $capitalized . 'ChargedRows',
                    'responses'   => ['200' => $answer('The APIs', ['type' => 'object', 'properties' => ['resource' => ['type' => 'array', 'items' => $one]]])],
                ],
            ],
            $base . '/{service_id}' => [
                'get'   => [
                    'summary'     => 'Whether an API is charged for, and whether its rows are shown.',
                    'description' => $who,
                    'operationId' => 'get' . $capitalized . 'ChargedRowsOfApi',
                    'parameters'  => $id,
                    'responses'   => ['200' => $answer('The API', $one)],
                ],
                'patch' => [
                    'summary'     => 'Show rows of such an API on the page of a key link, or stop it.',
                    'description' => $who . 'Off until somebody switches it on. It counts from the next opening of a link, also for links made before. ' .
                        'The daily tries never read these APIs.',
                    'operationId' => 'update' . $capitalized . 'ChargedRowsOfApi',
                    'parameters'  => $id,
                    'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => ['type' => 'object', 'required' => ['show_rows'], 'properties' => [
                        'show_rows'         => $flag,
                        'acknowledged_cost' => $flag + ['description' => 'Has to be true to switch it on: each time somebody opens such a page, rows are read, and that can cost money.'],
                    ]]]]],
                    'responses'   => [
                        '200' => $answer('The API as it is now', $one),
                        '400' => ['description' => '`error.context.code`: cost_not_acknowledged, show_rows.'],
                        '409' => ['description' => '`error.context.code`: not_charged.'],
                    ],
                ],
            ],
        ];
    }
}
