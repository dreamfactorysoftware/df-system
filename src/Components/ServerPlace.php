<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Which server this is for people: its public address, its name and its time zone, and what a day is here.
 *
 * An administrator enters the address in the admin interface, which keeps it in system/custom as
 * ui_server_address: {"origin": "https://api.example.org", "name": "Production", "timezone": "Europe/Berlin"}, name
 * and timezone being optional. APP_URL stands in for an address nobody entered, unless it leads to the server itself.
 */
final class ServerPlace
{
    private const RECORD = 'ui_server_address';
    private const MAX_NAME = 60;

    /** Where the admin interface is. */
    private const INTERFACE = '/dreamfactory/dist/#';

    /** "https://api.example.org", or null while the address is not known. */
    public static function origin(): ?string
    {
        return self::originIn(self::record()['origin'] ?? null) ?? self::originIn(config('app.url'));
    }

    /**
     * The address of a page of the interface: page('/ask/x1') is https://api.example.org/dreamfactory/dist/#/ask/x1.
     * Null while the address of the server is not known.
     */
    public static function page(#[\SensitiveParameter] string $route): ?string
    {
        $origin = self::origin();

        return $origin === null ? null : $origin . self::INTERFACE . '/' . ltrim($route, '/');
    }

    /** The name in the record, else the host of the address. Null when neither is known. */
    public static function name(): ?string
    {
        $given = self::record()['name'] ?? null;
        $name = is_string($given) ? trim(preg_replace('/[\s\p{C}]+/u', ' ', mb_scrub($given)) ?? '') : '';
        if ($name !== '') {
            return mb_strimwidth($name, 0, self::MAX_NAME, '…');
        }
        $origin = self::origin();

        return $origin === null ? null : substr($origin, strpos($origin, '://') + 3);
    }

    /** The time zone in the record, else UTC. */
    public static function timezone(): string
    {
        $zone = self::record()['timezone'] ?? null;

        return is_string($zone) && in_array($zone, \DateTimeZone::listIdentifiers(\DateTimeZone::ALL_WITH_BC), true) ? $zone : 'UTC';
    }

    /** "2026-12-28": the day it is here, or was or will be so many days from now. */
    public static function day(int $fromNow = 0): string
    {
        return Carbon::now(self::timezone())->addDays($fromNow)->format('Y-m-d');
    }

    /** When a day begins here, in UTC. */
    public static function startOf(string $day): Carbon
    {
        return Carbon::parse($day, self::timezone())->startOfDay()->utc();
    }

    /** The last second of a day here, in UTC. */
    public static function endOf(string $day): Carbon
    {
        return Carbon::parse($day, self::timezone())->endOfDay()->startOfSecond()->utc();
    }

    /** Whether a value is a day such as 2026-12-28. */
    public static function isDay(mixed $day): bool
    {
        return is_string($day) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $m) === 1
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1]);
    }

    private static function record(): array
    {
        try {
            $record = json_decode((string)DB::table('system_custom')->where('name', self::RECORD)->value('value'), true);
        } catch (\Throwable $e) {
            return [];
        }

        return is_array($record) ? $record : [];
    }

    /** Null when it is no address another computer could open. */
    private static function originIn(mixed $given): ?string
    {
        if (!is_string($given) || preg_match('/[\s\p{C}<>|"\\\\]/u', trim($given)) !== 0) {
            return null;
        }
        $parts = parse_url(trim($given)) ?: [];
        $scheme = strtolower($parts['scheme'] ?? '');
        $host = strtolower($parts['host'] ?? '');
        if (!in_array($scheme, ['http', 'https'], true) || $host === '' || isset($parts['user']) || isset($parts['pass'])
            || preg_match('/^(localhost|127(\.\d+){3}|\[::1\])$/', $host)
        ) {
            return null;
        }

        return "$scheme://$host" . (isset($parts['port']) ? ":{$parts['port']}" : '');
    }
}
