<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Database\ConcurrencyErrorDetector;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Several changes of the system database as one: all of them are there, or none.
 *
 * Roles and keys are cached, and whoever saves one forgets its entry at once. Within a transaction that is too early: a
 * call that comes in before the commit puts the old state back, and what this request read of a change that is undone
 * later stays. So the entries are forgotten again when the transaction is over, whichever way it ended.
 */
class AllOrNothing
{
    /**
     * @param callable $do     gets this object; what it throws undoes everything
     * @param callable $before runs first in the transaction: locks what is about to be changed
     *
     * @return mixed what $do returns
     */
    public static function run(callable $do, ?callable $before = null)
    {
        $all = new static();
        $db = DB::connection();
        $level = $db->transactionLevel();
        $answer = null;
        try {
            $db->transaction(static function () use ($all, $db, $level, $do, $before, &$answer) {
                // First of all that waits for the commit: an alert that is sent then may take its time.
                DB::afterCommit(static function () use ($all) {
                    $all->committed = true;
                    $all->settle();
                });
                if ($db->getDriverName() === 'sqlite') {
                    // Takes the one place of a writer now and waits for it, which it would not do after the first read.
                    DB::table('role')->where('id', 0)->update(['is_active' => false]);
                }
                $before && $before($all);
                $answer = $do($all);
                static::requireWhole($db, $level + 1);
            });
        } catch (\Throwable $e) {
            if ($all->committed) {
                Log::warning('Something that follows a change failed: ' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine());

                return $answer; // the change is made
            }
            throw static::isContention($e)
                ? RuleError::of(409, 'busy', 'Somebody else is changing the same at this moment. Nothing was changed. Try again.')
                : $e;
        } finally {
            $all->settle();
        }

        return $answer;
    }

    private bool $committed = false;

    private function settle(): void
    {
        while ($after = array_shift($this->after)) {
            try {
                $after();
            } catch (\Throwable $e) {
                Log::warning('A cached entry could not be forgotten: ' . get_class($e));
            }
        }
    }

    /** Another writer was in the way. The error may have gone through a call, which keeps its text only. */
    private static function isContention(\Throwable $e): bool
    {
        for ($one = $e; $one !== null; $one = $one->getPrevious()) {
            if ((new ConcurrencyErrorDetector())->causedByConcurrencyError($one) || stripos($one->getMessage(), 'database is locked') !== false) {
                return true;
            }
        }

        return false;
    }

    /** @var callable[] */
    private array $after = [];

    /** Runs $do when the transaction is over, also when it was undone. */
    public function afterwards(callable $do): void
    {
        $this->after[] = $do;
    }

    /** Forgets a role when the transaction is over. */
    public function role(int $id): void
    {
        $this->afterwards(static fn() => Cache::forget("role:$id"));
    }

    /** Forgets a key when the transaction is over. */
    public function app(int $id): void
    {
        $this->afterwards(static fn() => Cache::forget("app:$id"));
    }

    /**
     * A database can end a transaction by itself: PostgreSQL refuses everything after an error and then answers a commit
     * as if it had been one, MySQL undoes all at a deadlock and goes on without a transaction. Somebody between here and
     * there may have caught the error, so it is asked for before the commit.
     *
     * @throws \RuntimeException
     */
    private static function requireWhole($db, int $level): void
    {
        DB::table('role')->where('id', 0)->exists(); // refused where nothing is accepted any more
        if ($db->transactionLevel() !== $level || !$db->getPdo()->inTransaction()) {
            throw new \RuntimeException('The database ended the transaction.');
        }
    }
}
