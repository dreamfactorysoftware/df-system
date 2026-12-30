<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\System\Models\ServerSetting;
use DreamFactory\Core\System\Resources\ChargedRows as ChargedRowsResource;
use DreamFactory\Core\System\Resources\ConfigCompare;
use DreamFactory\Core\System\Resources\Contact;
use DreamFactory\Core\System\Resources\KeyReplace;
use DreamFactory\Core\System\Resources\RuleDraft;
use DreamFactory\Core\System\Resources\RuleSheet;
use DreamFactory\Core\System\Resources\RuleTry;
use Illuminate\Support\Facades\Log;

/**
 * What this server can do about rules (platform.rules of system/environment). An entry is true only when the class says
 * so itself: its code and its tables are there.
 */
class RuleFeatures
{
    /** Entry => class with a static available(). A class that is not there says no. */
    const CLASSES = [
        'sheet'          => RuleSheet::class,
        'contacts'       => Contact::class,
        'draft'          => RuleDraft::class,
        'tries'          => RuleTry::class,
        'replace_key'    => KeyReplace::class,
        'receiver_page'  => 'DreamFactory\Core\System\Components\ReceiverPage',
        'charged_rows'   => ChargedRowsResource::class,
        'config_compare' => ConfigCompare::class,
    ];

    /** @return array<string, bool|string> */
    public static function all(): array
    {
        $rules = array_map([static::class, 'has'], static::CLASSES);

        return $rules + [
            'daily_tries' => $rules['tries'] ? ServerSetting::row('daily_tries')['value'] : 'off',
            // links for keys are sent by mail together with key_replace; until then there is nothing to send
            'mail'        => $rules['replace_key'] ? static::mail() : Post::NO_SERVICE,
            'link_names'  => static::linkNames(),
            'draft_notes' => static::draftNotes(),
        ];
    }

    public static function has(string $class): bool
    {
        try {
            return class_exists($class) && $class::available();
        } catch (\Throwable $e) {
            Log::warning("$class cannot tell whether it is set up: " . $e->getMessage());

            return false;
        }
    }

    /** A link for a key can keep for whom it is. */
    protected static function linkNames(): bool
    {
        try {
            return KeyLinks::storesWhom();
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** What was said about a draft stays when it is live. */
    protected static function draftNotes(): bool
    {
        try {
            return DraftNotes::available();
        } catch (\Throwable $e) {
            return false;
        }
    }

    protected static function mail(): string
    {
        try {
            return Post::state();
        } catch (\Throwable $e) {
            return Post::NO_SERVICE;
        }
    }
}
