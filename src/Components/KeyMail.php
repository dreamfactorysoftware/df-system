<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Exceptions\RestException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sends the link of a key to people (system/contact). The message has the link, never the key: whoever opens it first
 * gets the key. A message that could not be sent changes nothing about the link, which can still be copied.
 */
class KeyMail
{
    const CONTACTS = 'system_contact';

    /** Most people a link is sent to at once. */
    const MOST = 5;

    /**
     * The people of `mail_to`, checked before anything is made.
     *
     * @param mixed $ids list of contact ids; null for nobody
     *
     * @return object[] id, name, email
     * @throws RestException
     */
    public static function people($ids): array
    {
        if ($ids === null || $ids === []) {
            return [];
        }
        if (!is_array($ids) || !array_is_list($ids) || array_filter($ids, static fn($id) => !is_int($id) || $id < 1)) {
            throw RuleError::of(400, 'mail_to', "'mail_to' is a list of ids of contacts.");
        }
        $ids = array_values(array_unique($ids));
        if (count($ids) > static::MOST) {
            throw RuleError::of(400, 'mail_to', 'Send a link to at most ' . static::MOST . ' people at once.');
        }
        if (!Schema::hasTable(static::CONTACTS)) {
            throw RuleError::notSetUp();
        }
        $people = DB::table(static::CONTACTS)->whereIn('id', $ids)->whereNull('removed_at')->get(['id', 'name', 'email'])->keyBy('id');
        $gone = array_values(array_filter($ids, static fn(int $id) => !isset($people[$id])));
        if ($gone) {
            throw RuleError::of(404, 'contact', 'There is no contact ' . $gone[0] . '.', ['contacts' => $gone]);
        }

        return array_map(static fn(int $id) => $people[$id], $ids);
    }

    /**
     * Each person gets a message of their own, so nobody sees who else was sent it.
     *
     * @param object[] $people of people()
     *
     * @return array{mailed: int[], not_mailed: int[]} ids of the contacts
     */
    public static function send(array $people, string $keyName, #[\SensitiveParameter] string $token, string $expiresAt, ?string $by): array
    {
        $answer = ['mailed' => [], 'not_mailed' => []];
        $address = $people ? ServerPlace::page("/key/$token") : null;
        $until = gmdate('M j, H:i', strtotime("$expiresAt UTC")) . ' UTC';
        $who = $by ?? 'An administrator';
        foreach ($people as $person) {
            $sent = false;
            if ($address !== null && Post::isAddress($person->email)) {
                try {
                    Post::send(
                        [$person->email],
                        "Your key for $keyName",
                        "Hello $person->name,\n\n$who has made an API key for you: $keyName.\n\nOpen this page to get it:\n$address\n\n"
                        . "The page shows the key once and can be opened until $until. The key is not in this message.\n"
                        . "If you did not expect this, do not open it and tell $who."
                    );
                    $sent = true;
                } catch (\RuntimeException $e) {
                    // the reason is in the log of the application; the link can be copied
                }
            }
            $answer[$sent ? 'mailed' : 'not_mailed'][] = (int)$person->id;
        }

        return $answer;
    }
}
