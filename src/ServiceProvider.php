<?php

namespace DreamFactory\Core\System;

use DreamFactory\Core\Enums\ServiceTypeGroups;
use DreamFactory\Core\Models\Config;
use DreamFactory\Core\Services\ServiceManager;
use DreamFactory\Core\Services\ServiceType;
use DreamFactory\Core\System\Commands\BackfillAccessUsage;
use DreamFactory\Core\System\Commands\PruneChangeLog;
use DreamFactory\Core\System\Commands\ResetPassword;
use DreamFactory\Core\System\Commands\RuleTry;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\HealthChecks;
use DreamFactory\Core\System\Components\RuleFeatures;
use DreamFactory\Core\System\Components\SystemResourceManager;
use DreamFactory\Core\System\Facades\SystemResourceManager as SystemResourceManagerFacade;
use DreamFactory\Core\System\Http\Middleware\RecordAccessUsage;
use DreamFactory\Core\System\Models\ServerSetting;
use DreamFactory\Core\System\Resources\RuleTry as RuleTryResource;
use DreamFactory\Core\System\Services\System;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\AliasLoader;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

class ServiceProvider extends \Illuminate\Support\ServiceProvider
{
    /**
     * Bootstrap the application events.
     *
     */
    public function boot()
    {
        // add migrations, https://laravel.com/docs/5.4/packages#resources
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        $this->app->alias('df.system.resource', SystemResourceManager::class);
        // DreamFactory Specific Facades...
        $loader = AliasLoader::getInstance();
        $loader->alias('SystemResourceManager', SystemResourceManagerFacade::class);

        // Access-usage tracking. PREPENDED so it wraps auth_check and access_check
        // and sees their 401/403 responses. This relies on df-core having already
        // built df.api in its own boot(): providers boot in package-name order, so
        // df-core runs before df-system. Were that to flip, df-core would merge this
        // entry after access_check and denied requests would go unrecorded.
        Route::aliasMiddleware('df.access_usage', RecordAccessUsage::class);
        Route::prependMiddlewareToGroup('df.api', 'df.access_usage');

        // Runtime server-setting overrides sit on top of config, never inside it.
        // config:cache and optimize boot a fresh app in-process; flag them so it skips the overrides.
        Event::listen(CommandStarting::class, function ($e) {
            if (in_array($e->command, ['config:cache', 'optimize'], true)) {
                ServerSetting::$suspended = true;
            } elseif ($e->command === 'schedule:run') {
                HealthChecks::schedulerRuns();
            }
        });
        if (!ServerSetting::$suspended) {
            ServerSetting::applyAll();
        }

        if ($this->app->runningInConsole()) {
            $this->commands([BackfillAccessUsage::class, PruneChangeLog::class, ResetPassword::class, RuleTry::class]);
            $this->scheduleChangeLogPrune();
            $this->scheduleRuleTries();
        }
    }

    /**
     * Remove old changes and ended links for keys daily. Hooked on Schedule resolution, so it only does anything under
     * schedule:run / schedule:list.
     *
     * Deliberately no withoutOverlapping()/onOneServer(): both take a lock through the cache store, and where that
     * store is unreachable schedule:run silently skips the task. A second run just finds nothing left to delete.
     */
    protected function scheduleChangeLogPrune(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('df:change-log-prune')->daily();
        });
    }

    /**
     * Look every minute whether it is time to try the rules, while daily_tries names a time. In the background: a run
     * may take minutes, and other tasks do not wait for it. Two servers settle by the row of the day who runs.
     */
    protected function scheduleRuleTries(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            if (config('df.daily_tries', 'off') !== 'off' && RuleFeatures::has(RuleTryResource::class)) {
                $schedule->command('df:rule-try')->everyMinute()->runInBackground();
            }
        });
    }

    /**
     * Register the service provider.
     *
     * @return void
     */
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/access_usage.php', 'df-access-usage');
        $this->mergeConfigFrom(__DIR__ . '/../config/change_log.php', 'df-change-log');
        $this->mergeConfigFrom(__DIR__ . '/../config/df.php', 'df');

        // Who changed what (system/change_log). Here and not in boot(), where other providers already use models.
        if (ChangeLog::enabled()) {
            ChangeLog::listen($this->app['events']);
        }

        // The system resource manager is used to resolve various system resource types.
        // It also implements the resolver interface which may be used by other components adding system resource types.
        $this->app->singleton('df.system.resource', function ($app) {
            return new SystemResourceManager($app);
        });

        $this->app->resolving('df.service', function (ServiceManager $df) {
            // Add the system service
            $df->addType(new ServiceType([
                    'name'              => 'system',
                    'label'             => 'System Management',
                    'description'       => 'Service supporting management of the system.',
                    'group'             => ServiceTypeGroups::SYSTEM,
                    'singleton'         => true,
                    'config_handler'    => Config::class,
                    'factory'           => function ($config) {
                        return new System($config);
                    },
                    'access_exceptions' => [
                        [
                            'verb_mask' => 31, //Allow all verbs
                            'resource'  => 'admin/session',
                        ],
                        [
                            'verb_mask' => 2, //Allow POST only
                            'resource'  => 'admin/password',
                        ],
                        [
                            'verb_mask' => 1,
                            'resource'  => 'environment',
                        ],
                        [
                            'verb_mask' => 2, //Allow POST only
                            'resource'  => 'key_link/open',
                        ],
                        // of df-masking: a question to somebody who may have no account, opened with its token
                        [
                            'verb_mask' => 2, //Allow POST only
                            'resource'  => 'data_decision/open',
                        ],
                        [
                            'verb_mask' => 2, //Allow POST only
                            'resource'  => 'data_decision/answer',
                        ],
                    ],
                ]
            ));
        });
    }
}
