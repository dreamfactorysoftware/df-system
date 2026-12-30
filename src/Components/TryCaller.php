<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Utility\AccessStatusCodes;
use DreamFactory\Core\Utility\OwnAddress;
use Illuminate\Support\Facades\DB;

/**
 * Makes one call of the daily tries and says what came of it. The key is read here, is given to the call and to nothing
 * else; of the answer only the status is looked at.
 */
class TryCaller
{
    const AS_IT_SHOULD = 'as_it_should';
    const NOT_REFUSED = 'not_refused';
    const REFUSED = 'refused';
    const BROKEN = 'broken';
    const LIMITED = 'limited';

    /** Results that are not right, the most serious first. */
    const WRONG = [self::NOT_REFUSED, self::REFUSED, self::BROKEN];

    /** Seconds one call may take. */
    const SECONDS = 10.0;

    /**
     * @param array $call one of TryPlan::$calls
     *
     * @return array{status: int, result: string}|null null when it says nothing: who calls or what the role allows is
     *                                                 another one than when the plan was made
     * @throws \RuntimeException when this server does not reach itself any more
     */
    public static function call(array $call): ?array
    {
        $key = $call['app_id'] === null ? null : static::key($call);
        if ($call['app_id'] !== null && $key === null) {
            return null;
        }
        $said = static::once($call, $key);
        if (in_array($said['result'], static::WRONG, true)) {
            if (!static::isStillSo($call)) {
                return null;
            }
            if ($said['result'] !== static::BROKEN) {
                // About rights only what is so twice: a change is known to all parts of a server a moment later.
                $said = static::once($call, $key);
            }
        }

        return $said;
    }

    protected static function once(array $call, #[\SensitiveParameter] ?string $key): array
    {
        $answer = OwnAddress::get(
            rawurlencode($call['service']) . '/_table/' . rawurlencode($call['table']) . '?limit=1',
            $key,
            static::SECONDS
        );
        if ($answer === null) {
            throw new \RuntimeException('This server does not reach itself.');
        }

        return ['status' => $answer['status'], 'result' => static::judge($call['want'], $answer['status'], $call['app_id'] === null)];
    }

    public static function judge(string $want, int $status, bool $withoutKey = false): string
    {
        if ($status === 429) {
            return static::LIMITED;
        }
        if ($want === TryPlan::ANSWER) {
            return match (true) {
                $status >= 200 && $status < 300       => static::AS_IT_SHOULD,
                in_array($status, [401, 403], true)   => static::REFUSED,
                default                               => static::BROKEN,
            };
        }

        return match (true) {
            in_array($status, [401, 403], true),
            // the code of earlier releases for a call without a key
            $withoutKey && $status === 400 && AccessStatusCodes::active() === AccessStatusCodes::CLASSIC => static::AS_IT_SHOULD,
            // whatever else is said about the request was said behind the check of rights
            $status >= 200 && $status < 500 => static::NOT_REFUSED,
            default                         => static::BROKEN,
        };
    }

    /** The key of the caller, null when it does not work with this role any more. */
    protected static function key(array $call): ?string
    {
        $app = DB::table('app')->where('id', $call['app_id'])->first(['api_key', 'role_id', 'is_active']);

        return $app && $app->is_active && (int)$app->role_id === $call['role_id'] ? (string)$app->api_key : null;
    }

    /** Whether the plan still fits: the API is on, and key and role are as they were. */
    protected static function isStillSo(array $call): bool
    {
        if (!DB::table('service')->where('id', $call['service_id'])->where('name', $call['service'])->where('is_active', true)->exists()) {
            return false;
        }
        if ($call['app_id'] === null) {
            return true;
        }
        $rights = RoleRights::ofRoles([$call['role_id']])[$call['role_id']] ?? null;

        return static::key($call) !== null && $rights?->digest() === $call['rights']
            && DB::table('role')->where('id', $call['role_id'])->where('is_active', true)->exists();
    }
}
