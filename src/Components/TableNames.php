<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Database\Services\BaseDbService;
use Illuminate\Support\Facades\Log;

/**
 * The names of the tables and views of a database API, as they are used in the address: from the list DreamFactory
 * keeps since it last read the database. Only read() asks the database itself.
 */
class TableNames
{
    /**
     * @param string $service name of the API
     *
     * @return string[]|null null while no list is kept
     */
    public static function kept(string $service): ?array
    {
        try {
            $api = \ServiceManager::getService($service);

            return $api instanceof BaseDbService ? static::names($api->getFromCache('tables')) : null;
        } catch (\Throwable $e) {
            // An API whose settings are not complete. The other ones are shown all the same.
            Log::debug("The tables of $service are not known: " . $e->getMessage());

            return null;
        }
    }

    /**
     * Asks the database and keeps the list.
     *
     * @return string[]
     * @throws \Throwable when the database cannot be read
     */
    public static function read(string $service): array
    {
        $api = \ServiceManager::getService($service);
        if (!$api instanceof BaseDbService) {
            throw new \LogicException("'$service' has no tables.");
        }

        return static::names($api->getTableNames(null, true)) ?? [];
    }

    protected static function names(mixed $tables): ?array
    {
        if (!is_array($tables)) {
            return null;
        }
        $names = [];
        foreach ($tables as $table) {
            if (!is_object($table) || !method_exists($table, 'getName')) {
                return null; // kept by another version
            }
            $names[] = (string)$table->getName(true);
        }

        return $names;
    }
}
