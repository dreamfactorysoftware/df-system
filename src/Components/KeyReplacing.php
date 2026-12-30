<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\RestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * A new key for an app in one step: the old one ends at once, and so do earlier ones that still work beside it, the key
 * is switched on, and there is a link that shows the new one once. The old key does not come back.
 */
class KeyReplacing
{
    /** Names of the keys that agents (df-agents) and the AI chat use. They are replaced where those are set up. */
    const OF_AGENTS = '/^(agent:\d+|ai-agent-app-role-\d+)$/D';

    /**
     * @param object      $app      KeyLinks::app()
     * @param string[]    $show     KeyLinks::shown()
     * @param string|null $note     why, for the change log
     * @param string      $service  the system service
     *
     * @return array{link: array{id: int, token: string, expires_at: string}, change_id: string}
     * @throws RestException
     */
    public static function replace(object $app, string $validFor, array $show, ?string $note, string $service = 'system'): array
    {
        static::requirePossible($app);
        $id = (int)$app->id;
        $change = ChangeLog::actionId() ?? "replace-$id-" . Str::lower(Str::random(12));
        $link = null;
        $writes = ChangeLog::started(Verbs::POST, 'key_replace', $note); // the note is in the body of the request
        try {
            ChangeLog::by(['action' => $change], static function () use ($app, $id, $validFor, $show, $service, &$link) {
                $link = AllOrNothing::run(static function () use ($app, $id, $validFor, $show, $service) {
                    // The call answers without the new key; it is read for the link. Only another key than the old one
                    // counts: else the call is made once more a moment later.
                    for ($tries = 0; ; $tries++) {
                        SystemCall::send(
                            "app/$id",
                            Verbs::PATCH,
                            ['is_active' => true],
                            ['regenerate' => 'true', 'old_key_hours' => 0, 'fields' => 'id'],
                            $service
                        );
                        $new = KeyLinks::app($id);
                        if (!hash_equals((string)$app->api_key, (string)$new->api_key)) {
                            return KeyLinks::make($new, $validFor, $show);
                        }
                        if ($tries > 1) {
                            throw new \RuntimeException('The app has no new key.');
                        }
                        usleep(1000000 - (int)(1000000 * fmod(microtime(true), 1)) + 5000);
                    }
                }, static function (AllOrNothing $all) use ($app, $id) {
                    DB::table('app')->where('id', $id)->lockForUpdate()->value('id');
                    $all->app($id);
                    $earlier = Schema::hasTable('app_key_overlap') ? DB::table('app_key_overlap')->where('app_id', $id)->pluck('digest')->all() : [];
                    $all->afterwards(static function () use ($app, $id, $earlier) {
                        if (DB::table('app')->where('id', $id)->value('api_key') === $app->api_key) {
                            // Nothing was replaced: what was noted about the end of these keys is not so.
                            Cache::forget('apikey2appid:' . $app->api_key);
                            foreach ($earlier as $digest) {
                                Cache::forget("oldkey2appid:$digest");
                            }
                        } else {
                            // Nobody's key for a minute: a look-up that began before the commit cannot bring it back.
                            Cache::put('apikey2appid:' . $app->api_key, 0, 60);
                        }
                    });
                });
            });
        } finally {
            ChangeLog::finished($writes);
        }

        return ['link' => $link, 'change_id' => $change];
    }

    /** @throws RestException */
    protected static function requirePossible(object $app): void
    {
        if (!KeyLinks::enabled()) {
            throw RuleError::of(409, 'links_off', 'Links for keys are switched off, so nobody could get the new key.');
        }
        if (preg_match(static::OF_AGENTS, (string)$app->name) === 1) {
            throw RuleError::of(409, 'agent', 'This is the key of an AI agent. Replace it where the agent is set up.');
        }
        if (!$app->role_id || !DB::table('role')->where('id', $app->role_id)->where('is_active', true)->exists()) {
            throw RuleError::of(409, 'role_off', 'The role of this key is switched off or missing, so the new key would be refused.');
        }
    }
}
