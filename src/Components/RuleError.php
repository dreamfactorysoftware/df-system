<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Exceptions\RestException;

/** Errors of the rules. Callers go by `error.context.code`, people read the message. */
class RuleError
{
    const NOT_SET_UP = 'not_set_up';

    /**
     * @param int    $status HTTP status
     * @param string $code   one word, such as changed
     * @param array  $more   what else belongs into the context
     */
    public static function of(int $status, string $code, string $message, array $more = []): RestException
    {
        return new RestException($status, $message, null, null, ['code' => $code] + $more);
    }

    /** The code is there, its tables are not, or not all of it works yet. */
    public static function notSetUp(): RestException
    {
        return static::of(404, static::NOT_SET_UP, 'This is not set up yet. Run: php artisan migrate');
    }
}
