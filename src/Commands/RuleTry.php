<?php

namespace DreamFactory\Core\System\Commands;

use DreamFactory\Core\System\Components\RuleTries;
use DreamFactory\Core\System\Models\ServerSetting;
use Illuminate\Console\Command;

/** Tries the rules once a day, at the time of the server setting daily_tries. Scheduled every minute while that is on. */
class RuleTry extends Command
{
    protected $signature = 'df:rule-try';

    protected $description = 'Try once a day whether every key gets what its role allows, and nothing else';

    public function handle(): int
    {
        $day = RuleTries::available() ? RuleTries::due(ServerSetting::row('daily_tries')['value']) : null;
        $run = $day === null ? null : RuleTries::run($day);
        if ($run === null) {
            $this->info('Nothing to do.');

            return self::SUCCESS;
        }
        RuleTries::prune();
        $this->info("Tried the rules ({$run['state']}): " . ($run['allowed_ok'] + $run['refusals_ok']) . " calls as they should be, {$run['wrong']} wrong, "
            . "{$run['limited']} stopped by a limit, {$run['not_tried']} not tried.");

        return in_array($run['state'], [RuleTries::UNREACHABLE, RuleTries::FAILED], true) ? self::FAILURE : self::SUCCESS;
    }
}
