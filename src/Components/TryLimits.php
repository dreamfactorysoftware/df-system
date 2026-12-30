<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The rate limits the daily tries have to live with. A read that is let in counts like any call of the key, so a run
 * leaves small limits alone and takes only a part of the others. A refused call counts against none.
 */
class TryLimits
{
    /** A limit with fewer calls in its period is left to the caller. */
    const LEAST = ReceiverPage::LEAST_LIMIT;

    /** One run takes a quarter of a limit, or this many calls. */
    const AT_LEAST = 3;

    /** @var array<int, int> calls one run may still make, by the place in $limits */
    private array $left;

    /** @param list<object> $limits rows of the active limits: type, rate, role_id, service_id, endpoint, verb */
    public function __construct(private array $limits)
    {
        $this->left = array_map(
            static fn(object $limit) => $limit->rate < static::LEAST ? 0 : max(static::AT_LEAST, intdiv((int)$limit->rate, 4)),
            $limits
        );
    }

    public static function stored(): static
    {
        return new static(!Schema::hasTable('limits') ? [] : array_values(
            DB::table('limits')->where('is_active', true)->get(['type', 'rate', 'role_id', 'service_id', 'endpoint', 'verb'])->all()
        ));
    }

    /** Takes one read of a table out of every limit it counts against; false, and nothing taken, when one has none left. */
    public function take(int $roleId, int $serviceId, string $table): bool
    {
        $counts = array_keys(array_filter($this->limits, static fn(object $limit) => static::counts($limit, $roleId, $serviceId, "_table/$table")));
        foreach ($counts as $i) {
            if ($this->left[$i] < 1) {
                return false;
            }
        }
        foreach ($counts as $i) {
            $this->left[$i]--;
        }

        return true;
    }

    /** As EvaluateLimits of df-limits decides for a GET with a key and nobody signed in. */
    protected static function counts(object $limit, int $roleId, int $serviceId, string $path): bool
    {
        if ($limit->verb && strtoupper((string)$limit->verb) !== 'GET') {
            return false;
        }
        $endpoint = trim((string)$limit->endpoint, '/');
        $star = strrpos($endpoint, '*');

        return match ($limit->type) {
            'instance'                  => true,
            'instance.role'             => (int)$limit->role_id === $roleId,
            'instance.service'          => (int)$limit->service_id === $serviceId,
            'instance.service.endpoint' => (int)$limit->service_id === $serviceId
                && ($star === false ? strcasecmp($endpoint, $path) === 0 : strncasecmp($endpoint, $path, $star) === 0),
            default                     => false, // those of people
        };
    }
}
