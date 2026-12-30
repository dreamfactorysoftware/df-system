<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Contracts\ServiceResponseInterface;
use DreamFactory\Core\Exceptions\RestException;
use DreamFactory\Core\Utility\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Links that hand an API key to somebody once (app_key_link, system/key_link).
 *
 * A link holds neither its token nor the key: of the token it keeps a SHA-256 digest, of the key the app and a digest
 * of the key it was made for. A link whose key was replaced, deleted or switched off since gives nothing.
 *
 * What happens to a link is in the change log of its key. All times are UTC, "Y-m-d H:i:s".
 */
class KeyLinks
{
    const TABLE = 'app_key_link';

    /** How long a link can be opened, in seconds. */
    const VALID_FOR = ['1h' => 3600, '24h' => 86400, '7d' => 604800];

    const DEFAULT_VALID_FOR = '24h';

    /** Links are listed for this long after their end. */
    const KEEP_DAYS = 30;

    const OPEN = 'open';
    const OPENED = 'opened';
    const EXPIRED = 'expired';
    const ENDED = 'ended';
    const KEY_CHANGED = 'key_changed';

    /** What the page of a link can show besides the key. */
    const SHOW = ['rows', 'file'];

    /** Longest name of the person a link is for. */
    const MOST_WHOM = 80;

    /** df.key_links: DF_KEY_LINKS, or what system/server_setting/key_links says instead. */
    public static function enabled(): bool
    {
        return filter_var(config('df.key_links', true), FILTER_VALIDATE_BOOLEAN);
    }

    /** The migration has run. */
    public static function available(): bool
    {
        return Schema::hasTable(static::TABLE);
    }

    /** Whether a link can keep what its page shows: the migration for it has run. */
    public static function storesShow(): bool
    {
        return static::available() && Schema::hasColumn(static::TABLE, 'show');
    }

    /** Whether a link can keep for whom it is: the migration for it has run. */
    public static function storesWhom(): bool
    {
        return static::available() && Schema::hasColumn(static::TABLE, 'for_whom');
    }

    /**
     * Checks `for_whom` of a request.
     *
     * @throws RestException
     */
    public static function whom($name): ?string
    {
        if ($name === null || (is_string($name) && trim($name) === '')) {
            return null;
        }
        if (!is_string($name) || mb_strlen($name = trim($name)) > static::MOST_WHOM || preg_match('/[[:cntrl:]]/', $name)) {
            throw RuleError::of(400, 'for_whom', "'for_whom' is a name in one line, with " . static::MOST_WHOM . ' characters at most.');
        }
        if (!static::storesWhom()) {
            throw RuleError::notSetUp();
        }

        return $name;
    }

    /**
     * Checks `show` of a request.
     *
     * @return string[] some of SHOW
     * @throws RestException
     */
    public static function shown($show): array
    {
        if ($show === null || $show === []) {
            return [];
        }
        if (!is_array($show) || !array_is_list($show) || array_filter($show, static fn($one) => !in_array($one, static::SHOW, true))) {
            throw RuleError::of(400, 'show', "'show' is a list with some of: " . implode(', ', static::SHOW) . '.');
        }
        if (!static::storesShow()) {
            throw RuleError::notSetUp();
        }

        return array_values(array_intersect(static::SHOW, $show));
    }

    /**
     * @param object   $app  a row of app: id, name, api_key
     * @param string[] $show shown()
     * @param string|null $forWhom whom()
     *
     * @return array{id: int, token: string, expires_at: string} the only time the token is told
     */
    public static function make(
        object $app,
        string $validFor = self::DEFAULT_VALID_FOR,
        array $show = [],
        ?string $forWhom = null
    ): array
    {
        $token = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
        $expiresAt = static::now(static::VALID_FOR[$validFor]);
        $id = DB::table(static::TABLE)->insertGetId([
            'app_id'        => $app->id,
            'token_digest'  => hash('sha256', $token),
            'key_digest'    => hash('sha256', (string)$app->api_key),
            'created_by_id' => Session::getCurrentUserId(),
            'made_at'       => static::now(),
            'expires_at'    => $expiresAt,
        ] + ($show ? ['show' => implode(',', $show)] : []) + ($forWhom !== null ? ['for_whom' => $forWhom] : []));
        static::note((int)$app->id, $app, $id, null, ['state' => static::OPEN, 'expires_at' => $expiresAt]);

        return ['id' => (int)$id, 'token' => $token, 'expires_at' => $expiresAt];
    }

    /**
     * Gives the key and closes the link.
     *
     * @return array|null null when no link has this token
     * @throws RestException 410 when the link gives nothing any more
     */
    public static function open(#[\SensitiveParameter] string $token): ?array
    {
        $digest = hash('sha256', $token);
        if (!$link = static::links()->where('l.token_digest', $digest)->first()) {
            return null;
        }
        $app = static::app((int)$link->app_id);
        if (static::OPEN === static::state($link, $app)) {
            $answer = [
                'name'       => $app->name,
                'api_key'    => $app->api_key,
                // a role that is switched off refuses every call
                'active'     => !$app->role_id || DB::table('role')->where('id', $app->role_id)->where('is_active', true)->exists(),
                'can'        => static::can((int)$app->role_id),
                'made_by'    => static::maker($link),
                'expires_at' => static::time($link->expires_at),
            ];
            if (static::close((int)$link->id, 'opened_at')) {
                ChangeLog::by(['via' => ChangeLog::LINK], fn() => static::note(
                    (int)$app->id, $app, $link->id, ['state' => static::OPEN], ['state' => static::OPENED]
                ));

                // The link is closed: whatever goes wrong from here on, the key is told.
                return $answer + ReceiverPage::of($app, array_filter(explode(',', (string)($link->show ?? ''))));
            }
            $link = static::links()->where('l.token_digest', $digest)->first(); // somebody else was faster
        }

        throw static::gone($link, $app);
    }

    /** @return array the link as it is now: one that was opened a moment ago cannot be ended any more */
    public static function end(object $link): array
    {
        $app = static::app((int)$link->app_id);
        if (static::close((int)$link->id, 'ended_at')) {
            static::note((int)$link->app_id, $app, $link->id, ['state' => static::OPEN], ['state' => static::ENDED]);
        }

        return static::described(static::find((int)$link->id), $app);
    }

    /**
     * The key of a link that can still be opened, when the token is the one of this link.
     *
     * @throws RestException
     */
    public static function requireOpen(object $link, #[\SensitiveParameter] string $token): object
    {
        if (!hash_equals((string)$link->token_digest, hash('sha256', $token))) {
            throw RuleError::of(409, 'other_link', 'This is not the token of this link. Make another link.');
        }
        $app = static::app((int)$link->app_id);
        if (static::OPEN !== static::state($link, $app)) {
            throw static::gone($link, $app);
        }

        return $app;
    }

    public static function expiresAt(object $link): string
    {
        return (string)static::time($link->expires_at);
    }

    /** The person of this request, as the maker of a link is named. */
    public static function me(): ?string
    {
        $user = DB::table('user')->where('id', Session::getCurrentUserId())->first(['name', 'email']);

        return $user ? ($user->name ?: ($user->email ?: null)) : null;
    }

    public static function find(int $id): ?object
    {
        return static::links()->where('l.id', $id)->first();
    }

    /** The links of a key, the latest first. A link from before the key was made is of a deleted one that had its id. */
    public static function listed(int $appId): array
    {
        $app = static::app($appId);

        return static::links()->where('l.app_id', $appId)->orderByDesc('l.id')->get()
            ->filter(fn($link) => static::isOf($link, $app))
            ->map(fn($link) => static::described($link, $app))->values()->all();
    }

    /** Whether a link was made for this key. The time of a link is UTC, the one of a key is in the time zone of the application. */
    protected static function isOf(object $link, ?object $app): bool
    {
        return empty($app->created_date) || strtotime(static::time($link->made_at) . ' UTC') >= Carbon::parse($app->created_date)->getTimestamp();
    }

    /**
     * The latest link of every key that has one.
     *
     * @return array<int, array> by app id
     */
    public static function latest(): array
    {
        $links = static::links()
            ->whereIn('l.id', DB::table(static::TABLE)->groupBy('app_id')->selectRaw('max(id)'))->get()->keyBy('app_id');
        $out = [];
        foreach ($links->isEmpty() ? [] : DB::table('app')->whereIn('id', DB::table(static::TABLE)->select('app_id'))
            ->get(['id', 'name', 'api_key', 'is_active', 'role_id', 'created_date']) as $app) {
            if (static::isOf($link = $links[$app->id], $app)) {
                $out[(int)$app->id] = static::described($link, $app);
            }
        }

        return $out;
    }

    protected static function described(object $link, ?object $app): array
    {
        return [
            'id'         => (int)$link->id,
            'app_id'     => (int)$link->app_id,
            'state'      => static::state($link, $app),
            'for_whom'   => $link->for_whom ?? null,
            'made_by'    => static::maker($link),
            'made_at'    => static::time($link->made_at),
            'expires_at' => static::time($link->expires_at),
            'opened_at'  => static::time($link->opened_at),
            'ended_at'   => static::time($link->ended_at),
        ];
    }

    public static function app(int $id): ?object
    {
        return DB::table('app')->where('id', $id)->first(['id', 'name', 'api_key', 'is_active', 'role_id', 'created_date']);
    }

    /** Removes what ended more than KEEP_DAYS ago. */
    public static function prune(): int
    {
        $before = static::now(-86400 * static::KEEP_DAYS);

        return DB::table(static::TABLE)->where('expires_at', '<', $before)->orWhere('opened_at', '<', $before)
            ->orWhere('ended_at', '<', $before)->delete();
    }

    /** One statement decides, so that of two at the same time one gets the key. */
    protected static function close(int $id, string $as): bool
    {
        return 1 === DB::table(static::TABLE)->where('id', $id)->whereNull('opened_at')->whereNull('ended_at')
            ->where('expires_at', '>', static::now())->update([$as => static::now()]);
    }

    protected static function links(): Builder
    {
        return DB::table(static::TABLE . ' as l')->leftJoin('user as u', 'u.id', '=', 'l.created_by_id')
            ->select(['l.*', 'u.name as maker_name', 'u.email as maker_email']);
    }

    protected static function state(object $link, ?object $app): string
    {
        return match (true) {
            !empty($link->opened_at)                         => static::OPENED,
            !empty($link->ended_at)                          => static::ENDED,
            static::time($link->expires_at) <= static::now() => static::EXPIRED,
            static::keyChange($link, $app) !== null          => static::KEY_CHANGED,
            default                                          => static::OPEN,
        };
    }

    /** What happened to the key since the link was made: deleted, replaced, off. */
    protected static function keyChange(object $link, ?object $app): ?string
    {
        if (!$app) {
            return 'deleted';
        }

        return hash('sha256', (string)$app->api_key) !== $link->key_digest ? 'replaced' : ($app->is_active ? null : 'off');
    }

    protected static function gone(object $link, ?object $app): RestException
    {
        $state = static::state($link, $app);
        $change = $state === static::KEY_CHANGED ? static::keyChange($link, $app) : null;
        $at = static::time([
            static::OPENED  => $link->opened_at,
            static::ENDED   => $link->ended_at,
            static::EXPIRED => $link->expires_at,
        ][$state] ?? null);
        $on = $at ? gmdate('M j, H:i', strtotime("$at UTC")) . ' UTC' : '';
        $by = static::maker($link);
        $who = $by ?? 'an administrator';
        $message = [
            static::OPENED  => "Opened $on. If that was not you, tell $who.",
            static::ENDED   => "This link was ended $on. Ask $who for a new one.",
            static::EXPIRED => "This link expired $on. Ask $who for a new one.",
            'replaced'      => "The key was replaced after this link was made. Ask $who for a new link.",
            'deleted'       => "The key was deleted after this link was made. Ask $who.",
            'off'           => "The key is switched off. Ask $who.",
        ][$change ?? $state];

        return new RestException(ServiceResponseInterface::HTTP_GONE, $message, null, null, [
            'code'    => $state,
            'at'      => $at,
            'made_by' => $by,
            'key'     => $change,
        ]);
    }

    /** What the role allows calls from outside: for each API the components with the same methods. */
    protected static function can(int $roleId): array
    {
        $can = [];
        foreach (PersonReach::access([$roleId])[$roleId] ?? [] as $row) {
            if ($row['is_active']) {
                $same = $row['service'] . ' ' . implode(',', $row['verbs']);
                $can[$same] ??= array_intersect_key($row, ['service' => 1, 'label' => 1, 'type' => 1]) +
                    ['components' => [], 'verbs' => $row['verbs']];
                $can[$same]['components'][] = (string)$row['component'];
            }
        }

        return array_values($can);
    }

    protected static function note(int $appId, ?object $app, $id, ?array $old, array $new): void
    {
        ChangeLog::record('key', $appId, $app->name ?? null, ChangeLog::CHANGED, [
            ['field' => 'link', 'id' => (int)$id, 'old' => $old, 'new' => $new],
        ]);
    }

    protected static function maker(object $link): ?string
    {
        return $link->maker_name ?: ($link->maker_email ?: null);
    }

    protected static function now(int $plusSeconds = 0): string
    {
        return gmdate('Y-m-d H:i:s', now()->getTimestamp() + $plusSeconds);
    }

    /** Some databases return fractions of a second. */
    protected static function time($value): ?string
    {
        return empty($value) ? null : substr((string)$value, 0, 19);
    }
}
