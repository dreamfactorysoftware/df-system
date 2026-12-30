<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\System\Contracts\RulePart;
use Illuminate\Support\Facades\Log;

/** The parts other packages add to the rules (Contracts\RulePart). */
class RuleParts
{
    /**
     * @param string $what RulePart::DRAFT, KEY or FILE
     *
     * @return array<string, RulePart> by name, those that offer it now
     */
    public static function offering(string $what): array
    {
        $parts = [];
        try {
            foreach (app()->tagged(RulePart::TAG) as $part) {
                if ($part instanceof RulePart && $part->offers($what)) {
                    $parts[$part->name()] = $part;
                }
            }
        } catch (\Throwable $e) {
            Log::warning('A part of the rules is left out: ' . $e->getMessage());
        }
        ksort($parts);

        return $parts;
    }
}
