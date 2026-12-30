<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Statistics\InternalHop;
use Illuminate\Support\Facades\DB;

/**
 * The AI client whose administration tools make the call that is running.
 *
 * An MCP server of type system_mcp calls this server back for the person who signed in with the client. Such a call has
 * the header of an internal call, signed by this server together with the id of the MCP server, and the name the client
 * told when it signed in. Without a valid header it is a call like any other.
 */
final class AiClient
{
    private const TYPE = 'system_mcp';
    private const NAME = 'X-Mcp-Client-Name';
    private const LONGEST = 60;

    /** @return array{name: string|null, service: int}|null the MCP server it comes through; null: no AI client makes this call */
    public static function current(): ?array
    {
        try {
            $request = app()->bound('request') ? app('request') : null;
            if (!$request || !class_exists(InternalHop::class) || !$request->headers->has(InternalHop::HEADER)) {
                return null;
            }
            [$origin, $service] = InternalHop::verify($request) ?? [null, 0];
            if ($origin !== 'mcp' || !$service || DB::table('service')->where('id', $service)->value('type') !== self::TYPE) {
                return null;
            }

            return ['name' => self::named($request->headers->get(self::NAME)), 'service' => $service];
        } catch (\Throwable $e) {
            return null; // who made a change is no reason for it to fail
        }
    }

    /** The client chose the name itself: letters, digits and a few signs of it, on one line. */
    private static function named(mixed $given): ?string
    {
        $name = is_string($given) ? (string)preg_replace('/[^\p{L}\p{N} ._()\/+-]+/u', ' ', mb_scrub($given)) : '';
        $name = trim((string)preg_replace('/\s+/u', ' ', $name));

        return $name === '' ? null : mb_strimwidth($name, 0, self::LONGEST, '…');
    }
}
