<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\KeyLinks;
use DreamFactory\Core\System\Components\RuleError;
use DreamFactory\Core\System\Components\RuleFeatures;
use DreamFactory\Core\System\Components\RuleParts;
use DreamFactory\Core\System\Contracts\RulePart;
use DreamFactory\Core\System\Models\ServerSetting;
use DreamFactory\Core\System\Resources\RuleResource;
use DreamFactory\Core\System\Resources\RuleTry;
use DreamFactory\Core\Utility\Session;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

/** Something about rules that is set up, for the tests below. */
class RuleThatIsThere extends RuleResource
{
    public static function available(): bool
    {
        return true;
    }

    protected function handleGET()
    {
        $this->requireSetUp();

        return ['app' => $this->may(Verbs::GET, 'app'), 'service' => $this->may(Verbs::GET, 'service'), 'role' => $this->may(Verbs::GET, 'role')];
    }
}

/** What the resources about rules share: who is let in, what is told while something is not set up, and the flags. */
class RuleSeamTest extends \DreamFactory\Core\Testing\TestCase
{
    const RESOURCES = ['rule_sheet', 'contact', 'rule_draft', 'rule_try', 'key_replace', 'config_compare'];

    protected $serviceId = 'system';

    public function setUp(): void
    {
        parent::setUp();
        $this->signIn();
    }

    public function tearDown(): void
    {
        Session::flush();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    private function signIn(bool $admin = true, ?array $access = null): void
    {
        Session::flush();
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'email' => 'admin@test.com', 'is_sys_admin' => $admin]);
        if ($access !== null) {
            Session::put('has_role', true);
            Session::put('role.services', array_map(
                // without the slash at the end, as Role::getCachedInfo() has them
                static fn(string $component) => ['service' => 'system', 'component' => trim($component, '/'), 'verb_mask' => 31],
                $access
            ));
        }
    }

    public function testNotSetUpIsSaidWithItsOwnCode()
    {
        foreach (self::RESOURCES as $resource) {
            $class = 'DreamFactory\Core\System\Resources\\' . str_replace(' ', '', ucwords(str_replace('_', ' ', $resource)));
            if ($class::available()) {
                continue; // it has tests of its own
            }
            foreach ([Verbs::GET, Verbs::POST, Verbs::PATCH, Verbs::PUT, Verbs::DELETE] as $verb) {
                foreach (['', '/12'] as $path) {
                    $answer = $this->makeRequest($verb, $resource . $path, [], $verb === Verbs::GET ? null : ['x' => 1]);
                    $this->assertSame(404, $answer->getStatusCode(), "$verb $resource$path");
                    $this->assertSame(['code' => 'not_set_up'], $answer->getContent()['error']['context'], "$verb $resource$path");
                }
            }
        }
    }

    public function testARoleAloneIsNotEnough()
    {
        $this->signIn(false, ['*', ...self::RESOURCES]);
        foreach (self::RESOURCES as $resource) {
            $answer = $this->makeRequest(Verbs::GET, $resource);
            $this->assertSame([403, 'admins_only'], [$answer->getStatusCode(), $answer->getContent()['error']['context']['code']], $resource);
        }
    }

    public function testWhatARestrictedAdministratorMay()
    {
        $system = \ServiceManager::getService('system');
        $ask = static function () use ($system) {
            $resource = new RuleThatIsThere(['name' => 'x']);
            $resource->setParent($system);

            return $resource->handleRequest(new \DreamFactory\Core\Testing\TestServiceRequest(Verbs::GET), '');
        };
        $this->assertSame(['app' => true, 'service' => true, 'role' => true], $ask()->getContent());
        foreach ([['app/*', 'service/'], ['app/*', 'service/*']] as $access) {
            $this->signIn(true, $access);
            $this->assertSame(['app' => true, 'service' => true, 'role' => false], $ask()->getContent());
        }
        $this->signIn(false);
        $this->assertSame(403, $ask()->getStatusCode());
    }

    public function testTheFlags()
    {
        $rules = $this->makeRequest(Verbs::GET, 'environment')->getContent()['platform']['rules'];
        $this->assertSame(
            ['charged_rows', 'config_compare', 'contacts', 'daily_tries', 'draft', 'draft_notes', 'link_names', 'mail', 'receiver_page', 'replace_key', 'sheet', 'tries'],
            (static function (array $names) { sort($names); return $names; })(array_keys($rules))
        );
        foreach (RuleFeatures::CLASSES as $name => $class) {
            $this->assertSame(RuleFeatures::has($class), $rules[$name], $name);
        }
        $this->assertContains($rules['daily_tries'], ServerSetting::ALLOWED['daily_tries']['values']);
        $this->assertContains($rules['mail'], ['ready', 'not_set_up', 'no_address']);

        $this->assertTrue(RuleFeatures::has(RuleThatIsThere::class));
        $this->assertFalse(RuleFeatures::has('Not\There'));
        $this->assertFalse(RuleFeatures::has(KeyLinks::class . 'X'));
        $this->assertFalse(RuleFeatures::has(get_class(new class {
            public static function available(): bool
            {
                throw new \RuntimeException('no database');
            }
        })));

        Session::flush();
        $this->assertArrayNotHasKey('rules', $this->makeRequest(Verbs::GET, 'environment')->getContent()['platform'] ?? []);
    }

    public function testTheSettingComesWithTheTries()
    {
        $there = RuleTry::available();
        $this->assertSame($there, ServerSetting::has('daily_tries'));
        $this->assertSame($there, in_array('daily_tries', array_column($this->makeRequest(Verbs::GET, 'server_setting')->getContent()['resource'], 'name'), true));
        $this->assertSame($there ? 200 : 404, $this->makeRequest(Verbs::GET, 'server_setting/daily_tries')->getStatusCode());
        $this->assertTrue(ServerSetting::has('log_level'));
        $this->assertFalse(ServerSetting::has('nothing'));
        $this->assertSame('off', config('df.daily_tries'));
    }

    public function testNothingIsScheduledWhileItIsOff()
    {
        $this->app->forgetInstance(Schedule::class);
        $commands = array_map(static fn($event) => $event->command, $this->app->make(Schedule::class)->events());
        $this->assertSame([], preg_grep('/df:rule-try/', $commands));
        $this->assertSame(0, Artisan::call('df:rule-try'));
    }

    public function testAQuestionIsOpenedWithoutASession()
    {
        foreach (['data_decision/open', 'data_decision/answer', 'key_link/open'] as $path) {
            $this->assertTrue(\ServiceManager::isAccessException('system', $path, Verbs::POST), $path);
            $this->assertFalse(\ServiceManager::isAccessException('system', $path, Verbs::GET), $path);
        }
        foreach (['data_decision', 'data_decision/yes', 'data_decision/question/1/record'] as $path) {
            $this->assertFalse(\ServiceManager::isAccessException('system', $path, Verbs::POST), $path);
        }
    }

    public function testPartsOfOtherPackages()
    {
        $part = static fn(string $name, array $offers) => new class($name, $offers) implements RulePart {
            public function __construct(private string $name, private array $offers)
            {
            }

            public function name(): string
            {
                return $this->name;
            }

            public function offers(string $what): bool
            {
                return in_array($what, $this->offers, true);
            }

            public function check(array $draft, array $roles): array
            {
                return [];
            }

            public function apply(array $draft, array $roles): ?\Closure
            {
                return null;
            }

            public function forKey(int $roleId, array $tables): array
            {
                return [];
            }

            public function export(): array
            {
                return [];
            }

            public function compare(array $part): array
            {
                return [];
            }
        };
        $this->app->instance('rst.b', $part('b', [RulePart::KEY, RulePart::FILE]));
        $this->app->instance('rst.a', $part('a', [RulePart::KEY]));
        $this->app->tag(['rst.b', 'rst.a'], RulePart::TAG);
        $this->assertSame(['a', 'b'], array_values(array_intersect(array_keys(RuleParts::offering(RulePart::KEY)), ['a', 'b'])));
        $this->assertArrayNotHasKey('a', RuleParts::offering(RulePart::FILE));
        $this->assertArrayNotHasKey('b', RuleParts::offering(RulePart::DRAFT));
    }

    public function testErrors()
    {
        $error = RuleError::of(409, 'changed', 'It was changed.', ['roles' => ['r1']]);
        $this->assertSame([409, 'It was changed.', ['code' => 'changed', 'roles' => ['r1']]], [$error->getStatusCode(), $error->getMessage(), $error->getContext()]);
    }
}
