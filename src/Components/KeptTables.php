<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Database\Schema\TableSchema;
use Illuminate\Support\Facades\Log;
use ServiceManager;

/**
 * What this server remembers of the tables of a database API: their names and columns, as far as somebody asked for them
 * before. The database behind the API is never asked, so a slow one holds nothing up.
 */
class KeptTables
{
    /** @var array<string, string[]|null> */
    private array $names = [];

    public static function isDatabase(string $type): bool
    {
        try {
            return (bool)array_intersect((array)ServiceManager::getServiceType($type)?->getGroup(), RuleSheet::WITH_TABLES);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** @return string[]|null names as calls use them; null: not known */
    public function names(string $service): ?array
    {
        if (!array_key_exists($service, $this->names)) {
            $this->names[$service] = TableNames::kept($service);
        }

        return $this->names[$service];
    }

    /** @return \DreamFactory\Core\Database\Schema\ColumnSchema[]|null */
    public function columns(string $service, string $table): ?array
    {
        $kept = $this->kept($service, 'table:' . strtolower($table));

        return $kept instanceof TableSchema ? array_values($kept->getColumns(true)) : null;
    }

    private function kept(string $service, string $key)
    {
        try {
            $service = ServiceManager::getService($service);

            return method_exists($service, 'getFromCache') ? $service->getFromCache($key) : null;
        } catch (\Throwable $e) {
            Log::info("Tables of $key are not known: " . get_class($e));

            return null;
        }
    }
}
