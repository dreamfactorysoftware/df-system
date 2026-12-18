<?php

namespace DreamFactory\Core\System\Tests\Components;

use DreamFactory\Core\Database\Schema\ColumnSchema;
use DreamFactory\Core\Enums\DbSimpleTypes;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\System\Resources\BaseSystemResource;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * PATCH and DELETE by filter act on the records the filter in effect selects.
 * Payload options can replace the query's filter; a blank filter in effect
 * returns a 400.
 *
 * These tests need no running application or database: the model and the
 * request are small stand-ins.
 */
class FilterTargetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        FilterTargetModel::$criteria = null;
    }

    public static function blankFilters(): array
    {
        return [
            'empty string' => [['filter' => '']],
            'spaces'       => [['filter' => '   ']],
            'null'         => [['filter' => null]],
        ];
    }

    #[DataProvider('blankFilters')]
    public function testBlankFilterInEffectIsRefused(array $payload)
    {
        $resource = new FilterTargetResource();

        try {
            $resource->idsFromFilter(['filter' => 'id = 7'], $payload);
            $this->fail('A blank filter in effect was accepted.');
        } catch (BadRequestException $ex) {
            $this->assertSame(400, $ex->getStatusCode());
        }
        $this->assertNull(FilterTargetModel::$criteria, 'No records were selected.');
    }

    public function testEmptyFilterInEffectMessage()
    {
        $this->expectException(BadRequestException::class);
        $this->expectExceptionMessage('No filter or records given for the request.');
        (new FilterTargetResource())->idsFromFilter(['filter' => 'id = 7'], ['filter' => '']);
    }

    public function testFilterSelectsIds()
    {
        $resource = new FilterTargetResource();

        $this->assertSame([7], $resource->idsFromFilter(['filter' => 'id = 7', 'limit' => 1], []));
        $this->assertSame('`id` = ?', FilterTargetModel::$criteria['condition']);
        $this->assertSame([7], FilterTargetModel::$criteria['params']);
        $this->assertSame(['id'], FilterTargetModel::$criteria['select']);
        $this->assertArrayNotHasKey('limit', FilterTargetModel::$criteria);
    }

    public function testPayloadFilterInEffect()
    {
        $resource = new FilterTargetResource();

        $this->assertSame([7], $resource->idsFromFilter(['filter' => 'id = 1'], ['filter' => 'id = 7']));
        $this->assertSame([7], FilterTargetModel::$criteria['params']);
    }
}

/** A system resource over the stand-in model, with a settable request. */
class FilterTargetResource extends BaseSystemResource
{
    protected static $model = FilterTargetModel::class;

    public function idsFromFilter(array $parameters, array $payload)
    {
        $this->request = new class($parameters, $payload) {
            public function __construct(private array $parameters, private array $payload)
            {
            }

            public function getParameters()
            {
                return $this->parameters;
            }

            public function setParameters(array $parameters)
            {
                $this->parameters = $parameters;
            }

            public function getParameter($key, $default = null)
            {
                return array_key_exists($key, $this->parameters) ? $this->parameters[$key] : $default;
            }

            public function getPayloadData($key = null, $default = null)
            {
                return null === $key ? $this->payload : ($this->payload[$key] ?? $default);
            }
        };

        return $this->getIdsFromFilter();
    }

    protected function getMaxRecordsReturnedLimit()
    {
        return 1000;
    }
}

/** Stands in for a system model: one integer key column, records from memory. */
class FilterTargetModel
{
    public static $criteria = null;

    public static function getPrimaryKeyStatic()
    {
        return 'id';
    }

    public static function selectByRequest(array $criteria = [])
    {
        static::$criteria = $criteria;

        return [['id' => 7]];
    }

    public function getHidden()
    {
        return [];
    }

    public function getKeyName()
    {
        return 'id';
    }

    public function getTableSchema()
    {
        return new class {
            public function getColumns()
            {
                $id = new ColumnSchema(['name' => 'id', 'type' => DbSimpleTypes::TYPE_ID]);
                $id->quotedName = '`id`';

                return ['id' => $id];
            }
        };
    }
}
