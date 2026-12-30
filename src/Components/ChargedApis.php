<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Which APIs read from a database that charges for being read, or that starts a machine for it.
 *
 * The one place that says so: the daily tries (TryPlan), the page of a key link (ReceiverPage), the rule sheet and
 * system/charged_rows all ask here.
 */
class ChargedApis
{
    /** Service types. Some come with packages that are not installed everywhere. */
    const TYPES = [
        'athena', 'aws_dynamodb', 'aws_redshift_db', 'azure_documentdb', 'azure_table', 'bigquery', 'databricks', 'dremio', 'snowflake', 'synapse', 'trino',
    ];

    /** Groups of service types that are charged as a whole. */
    const GROUPS = ['Big Data'];

    /** Databases that are reached with the type of another one: the end of the host, by service type. */
    const HOSTS = [
        'sqlsrv'  => ['.sql.azuresynapse.net', '.datawarehouse.fabric.microsoft.com'],
        'pgsql'   => ['.redshift.amazonaws.com', '.redshift-serverless.amazonaws.com'],
    ];

    /**
     * @param iterable<object> $services rows of service with id and type
     *
     * @return array<int, true> the ids of those that are charged
     */
    public static function among(iterable $services): array
    {
        $groups = $charged = $byHost = [];
        foreach ($services as $service) {
            $type = (string)$service->type;
            $groups[$type] ??= (array)\ServiceManager::getServiceType($type)?->getGroup();
            if (in_array($type, static::TYPES, true) || array_intersect($groups[$type], static::GROUPS)) {
                $charged[(int)$service->id] = true;
            } elseif (isset(static::HOSTS[$type])) {
                $byHost[(int)$service->id] = static::HOSTS[$type];
            }
        }
        foreach (static::hosts(array_keys($byHost)) as $id => $host) {
            if (array_filter($byHost[$id], static fn(string $end) => str_ends_with($host, $end))) {
                $charged[$id] = true;
            }
        }

        return $charged;
    }

    /**
     * @param int[] $ids
     *
     * @return array<int, string> the host of each API as it is stored, without a port
     */
    protected static function hosts(array $ids): array
    {
        if (!$ids || !Schema::hasTable('sql_db_config')) {
            return [];
        }
        $hosts = [];
        foreach (array_chunk($ids, 500) as $some) {
            foreach (DB::table('sql_db_config')->whereIn('service_id', $some)->pluck('connection', 'service_id') as $id => $connection) {
                $host = ((array)json_decode((string)$connection, true))['host'] ?? null;
                // "tcp:name,1433" and "name:5439" are ways to write it, too
                $hosts[(int)$id] = is_string($host) ? rtrim(preg_replace('/^tcp:|[,:]\d+$/', '', strtolower(trim($host))), '.') : '';
            }
        }

        return $hosts;
    }
}
