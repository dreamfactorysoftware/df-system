<?php

namespace DreamFactory\Core\System\Components;

/**
 * An OpenAPI file with what one key may call, for somebody who has the key and no account here. Made of the rights of its
 * role and of the table descriptions this server remembers; tables it does not know are described without columns.
 */
class KeyOpenApi
{
    const MOST_PATHS = 200;

    /** Simple types of columns, by what they are in JSON. */
    const TYPES = [
        'integer' => ['id', 'bigid', 'mediumid', 'smallid', 'integer', 'bigint', 'mediumint', 'smallint', 'tinyint', 'reference', 'user_id',
            'user_id_on_create', 'user_id_on_update'],
        'number'  => ['float', 'double'],
        'boolean' => ['boolean'],
        'object'  => ['json', 'jsonb', 'object'],
        'array'   => ['array'],
    ];

    const NOTES = [
        'covered' => 'Covered: comes as a stand-in. A stand-in that is sent back in a change is ignored.',
        'waiting' => 'Not decided yet: may come empty or covered until somebody decides.',
        'held'    => 'Held back: comes empty or as ***.',
    ];

    /**
     * @param array $places of ReceiverPage
     * @param array $about  by the keys of $places: covered, waiting, held
     */
    public static function of(string $name, array $places, array $about = []): array
    {
        $kept = new KeptTables();
        $origin = ServerPlace::origin() ?? '';
        $prefix = trim((string)config('df.api_route_prefix', 'api'), '/');
        $paths = $schemas = [];
        $left = 0;
        foreach ($places as $i => $place) {
            $schema = null;
            if ($place['table'] === null) {
                $more = static::whole($place);
            } else {
                $schema = static::schemaName($place, $schemas);
                $schemas[$schema] = static::schema($kept->columns($place['service'], $place['table']), $about[$i] ?? []);
                $more = static::table($place, $schema);
            }
            if (count($paths) + count($more) > static::MOST_PATHS) {
                unset($schemas[(string)$schema]);
                $left++;
                continue;
            }
            $paths += $more;
        }
        ksort($schemas);

        return [
            'openapi'    => '3.0.3',
            'info'       => [
                'title'       => $name,
                'version'     => ServerPlace::day(),
                'description' => 'What the key of this app may call. Send it in the header X-DreamFactory-API-Key.'
                    . ($left ? " $left more are left out here." : ''),
            ],
            'servers'    => [['url' => $origin . ($prefix === '' ? '' : "/$prefix") . '/v2']],
            'security'   => [['ApiKey' => []]],
            'paths'      => (object)$paths,
            'components' => [
                'securitySchemes' => ['ApiKey' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-DreamFactory-API-Key']],
                'schemas'         => (object)$schemas,
            ],
        ];
    }

    private static function table(array $place, string $schema): array
    {
        $table = $place['table'];
        $path = '/' . rawurlencode($place['service']) . '/_table/' . rawurlencode($table);
        $one = ['$ref' => "#/components/schemas/$schema"];
        $list = ['type' => 'object', 'properties' => ['resource' => ['type' => 'array', 'items' => $one]]];
        $content = static fn(array $schema) => ['application/json' => ['schema' => $schema]];
        $body = static fn(array $schema) => ['requestBody' => ['required' => true, 'content' => $content($schema)]];
        $call = static fn(string $id, string $summary, array $schema, array $more = []) => [
            'tags' => [$place['service']], 'operationId' => $id . '_' . $schema['id'], 'summary' => $summary,
        ] + $more + ['responses' => [
            '200' => ['description' => 'OK', 'content' => $content($schema['of'])],
            '401' => ['description' => 'The key is missing or not known.'],
            '403' => ['description' => 'The key does not allow this.'],
        ]];
        $query = static fn(string $name, string $type, string $description) => ['name' => $name, 'in' => 'query', 'schema' => ['type' => $type], 'description' => $description];
        $many = ['id' => $schema, 'of' => $list];
        $single = ['id' => $schema, 'of' => $one];
        $can = static fn(string $letter) => str_contains($place['can'], $letter);
        $all = $by = [];
        if ($can('r')) {
            $all['get'] = $call('list', "Read rows of $table", $many, ['parameters' => [
                $query('filter', 'string', 'For example: (status = open) and (amount > 100)'), $query('fields', 'string', 'Columns, with commas between them'),
                $query('order', 'string', 'For example: id desc'), $query('limit', 'integer', 'How many rows at most'), $query('offset', 'integer', 'Rows to leave out at the start'),
            ]]);
            $by['get'] = $call('get', "Read one row of $table", $single);
        }
        if ($can('c')) {
            $all['post'] = $call('create', "Add rows to $table", $many, $body($list));
        }
        if ($can('u')) {
            $by['patch'] = $call('change', "Change one row of $table", $single, $body($one));
        }
        if ($can('d')) {
            $by['delete'] = $call('delete', "Delete one row of $table", $single);
        }
        $id = ['parameters' => [['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'Value of the primary key']]];

        return ($all ? [$path => $all] : []) + ($by ? ["$path/{id}" => $id + $by] : []);
    }

    /** An API without tables: what it answers is not known here. */
    private static function whole(array $place): array
    {
        $calls = [];
        foreach (['r' => ['get'], 'c' => ['post'], 'u' => ['put', 'patch'], 'd' => ['delete']] as $letter => $verbs) {
            foreach (str_contains($place['can'], $letter) ? $verbs : [] as $verb) {
                $calls[$verb] = [
                    'tags' => [$place['service']], 'operationId' => $verb . '_' . preg_replace('/\W/', '_', $place['service']),
                    'summary' => strtoupper($verb) . ' ' . $place['label'], 'responses' => ['200' => ['description' => 'OK']],
                ];
            }
        }
        $path = ['parameters' => [['name' => 'path', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'string'], 'description' => 'As the API behind it has it. Some paths may not be allowed.']]];

        return $calls ? ['/' . rawurlencode($place['service']) . '/{path}' => $path + $calls] : [];
    }

    private static function schemaName(array $place, array $taken): string
    {
        $name = $base = preg_replace('/[^A-Za-z0-9_.-]/', '_', $place['service'] . '.' . $place['table']);
        for ($n = 2; isset($taken[$name]); $n++) {
            $name = "$base.$n";
        }

        return $name;
    }

    /** @param \DreamFactory\Core\Database\Schema\ColumnSchema[]|null $columns */
    private static function schema(?array $columns, array $about): array
    {
        if ($columns === null) {
            $columns = [];
        }
        $notes = [];
        foreach (static::NOTES as $what => $note) {
            $notes += array_fill_keys(array_map('strtolower', $about[$what] ?? []), $note);
        }
        $properties = [];
        foreach ($columns as $column) {
            $name = (string)$column->getName(true);
            $type = 'string';
            foreach (static::TYPES as $json => $simple) {
                $type = in_array($column->type, $simple, true) ? $json : $type;
            }
            $note = $notes[strtolower($name)] ?? $notes[strtolower((string)$column->getName())] ?? null;
            $said = trim((string)$column->getDescription());
            $properties[$name] = array_filter([
                'type'        => $type,
                'format'      => ['date' => 'date', 'datetime' => 'date-time', 'timestamp' => 'date-time'][$column->type] ?? null,
                'items'       => $type === 'array' ? (object)[] : null,
                'nullable'    => (bool)$column->allowNull || $note !== null ?: null,
                'description' => trim($said . ' ' . $note) ?: null,
            ], static fn($value) => $value !== null);
        }

        return ['type' => 'object'] + ($properties ? ['properties' => $properties] : ['description' => 'Its columns are not known here.']);
    }
}
