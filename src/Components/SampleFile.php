<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Database\Connectors\SQLiteConnector;
use Illuminate\Support\Facades\DB;

/**
 * The file of a sample database, which the admin interface makes for people without a database at hand
 * (sample_claims, sample_claims_2 ...). Deleting the API leaves a database file as it is; for the sample, whoever deletes
 * it can ask for the file to go as well: DELETE system/service/{id}?sample_file=true.
 *
 * Only a file that the interface named itself, in the SQLite storage folder, with nothing in it but the tables of the
 * sample, and that no other API uses.
 */
class SampleFile
{
    const NAME = 'sample_claims';

    const TABLES = ['claims', 'members'];

    /** Why the file is still there. */
    const NOT_SAMPLE = 'not_sample';
    const IN_USE = 'in_use';
    const OTHER_TABLES = 'other_tables';
    const FAILED = 'failed';

    /** @var string|null */
    protected $file = null;

    /** @var string|null */
    protected $reason = self::NOT_SAMPLE;

    /** Looks at the file while the service is still there. */
    public static function of(int $serviceId): self
    {
        $sample = new static();
        $service = DB::table('service')->where('id', $serviceId)->first(['name', 'type']);
        $database = $service && $service->type === 'sqlite' ? static::databases()[$serviceId] ?? null : null;
        if (!is_string($database) || !preg_match('/^' . static::NAME . '(_\d+)?$/D', $service->name)
            || !preg_match('/^' . preg_quote($service->name, '/') . '_[0-9a-z]+\.sqlite$/D', $database)) {
            return $sample;
        }
        $sample->file = SQLiteConnector::databaseFile($database);
        $sample->reason = null;

        return $sample;
    }

    /** @return array{deleted: bool, reason: string|null} deleted is true as well when there was no file any more */
    public function delete(): array
    {
        $reason = $this->reason ?? $this->kept();
        if ($reason === null && is_file($this->file)) {
            foreach (['', '-wal', '-shm', '-journal'] as $end) {
                if (is_file($this->file . $end)) {
                    @unlink($this->file . $end);
                }
            }
            clearstatcache();
            $reason = is_file($this->file) ? static::FAILED : null;
        }

        return ['deleted' => $reason === null, 'reason' => $reason];
    }

    protected function kept(): ?string
    {
        foreach (static::databases() as $database) {
            // the same name in another spelling, or with its folder
            if (is_string($database) && strcasecmp(basename($database), basename($this->file)) === 0) {
                return static::IN_USE;
            }
        }
        if (is_link($this->file)) {
            return static::NOT_SAMPLE;
        }
        if (!is_file($this->file)) {
            return null;
        }
        try {
            $found = new \PDO('sqlite:' . $this->file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
            $names = $found->query("select name from sqlite_master where type in ('table', 'view') and name not like 'sqlite\\_%' escape '\\'")
                ->fetchAll(\PDO::FETCH_COLUMN);
        } catch (\Throwable $e) {
            return static::FAILED;
        }

        return array_diff($names, static::TABLES) ? static::OTHER_TABLES : null;
    }

    /** @return array<int, string|null> the database of every SQLite service, by its id */
    protected static function databases(): array
    {
        $ids = DB::table('service')->where('type', 'sqlite')->pluck('id')->all();
        $out = [];
        foreach (DB::table('sql_db_config')->whereIn('service_id', $ids)->pluck('connection', 'service_id') as $id => $connection) {
            $connection = is_string($connection) ? json_decode($connection, true) : null;
            $out[(int)$id] = is_array($connection) ? $connection['database'] ?? null : null;
        }

        return $out;
    }
}
