<?php

namespace DreamFactory\Core\System\Commands;

use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\DraftNotes;
use DreamFactory\Core\System\Components\KeyLinks;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removes changes older than df-change-log.retention_days from system_change_log with the notes of their drafts, and
 * links for keys that ended some time ago (KeyLinks::KEEP_DAYS). Scheduled daily.
 */
class PruneChangeLog extends Command
{
    /** Rows per delete, so that no lock is held for long. */
    const CHUNK = 1000;

    protected $signature = 'df:change-log-prune {--days= : Keep this many days instead of the configured number}';

    protected $description = 'Remove old entries from the change log, and links for keys that ended long ago';

    public function handle(): int
    {
        $days = $this->option('days') ?? max(0, (int)config('df-change-log.retention_days', 400));
        if (!is_numeric($days) || (int)$days < 0) {
            $this->error('--days must be 0 or a positive number.');

            return self::FAILURE;
        }
        if (KeyLinks::available() && $links = KeyLinks::prune()) {
            $this->info("Removed {$links} link(s) for keys.");
        }
        if ((int)$days === 0 || !Schema::hasTable(ChangeLog::TABLE)) {
            $this->info('Nothing to remove: every change is kept.');

            return self::SUCCESS;
        }

        $cutoff = gmdate('Y-m-d H:i:s', time() - (int)$days * 86400);
        $removed = 0;
        do {
            $ids = DB::table(ChangeLog::TABLE)->where('at', '<', $cutoff)->orderBy('id')->limit(static::CHUNK)->pluck('id')->all();
            $removed += $ids ? DB::table(ChangeLog::TABLE)->whereIn('id', $ids)->delete() : 0;
        } while (count($ids) === static::CHUNK);
        $this->info("Removed {$removed} change(s) older than {$days} day(s).");
        if ($notes = DraftNotes::prune($cutoff)) {
            $this->info("Removed the notes of {$notes} draft(s).");
        }

        return self::SUCCESS;
    }
}
