<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\System\Contracts\SystemResourceTypeInterface;
use DreamFactory\Core\System\Resources\AccessUsage;
use DreamFactory\Core\System\Resources\Admin;
use DreamFactory\Core\System\Resources\App;
use DreamFactory\Core\System\Resources\Cache;
use DreamFactory\Core\System\Resources\ChangeLog;
use DreamFactory\Core\System\Resources\Constant;
use DreamFactory\Core\System\Resources\Cors;
use DreamFactory\Core\System\Resources\ConfigPackage;
use DreamFactory\Core\System\Resources\ConfigCompare;
use DreamFactory\Core\System\Resources\Contact;
use DreamFactory\Core\System\Resources\Custom;
use DreamFactory\Core\System\Resources\EmailTemplate;
use DreamFactory\Core\System\Resources\Environment;
use DreamFactory\Core\System\Resources\Event;
use DreamFactory\Core\System\Resources\Health;
use DreamFactory\Core\System\Resources\Import;
use DreamFactory\Core\System\Resources\KeyLink;
use DreamFactory\Core\System\Resources\ChargedRows;
use DreamFactory\Core\System\Resources\KeyReplace;
use DreamFactory\Core\System\Resources\Lookup;
use DreamFactory\Core\System\Resources\Package;
use DreamFactory\Core\System\Resources\Password;
use DreamFactory\Core\System\Resources\Profile;
use DreamFactory\Core\System\Resources\Role;
use DreamFactory\Core\System\Resources\RuleDraft;
use DreamFactory\Core\System\Resources\RuleSheet;
use DreamFactory\Core\System\Resources\RuleTry;
use DreamFactory\Core\System\Resources\Service;
use DreamFactory\Core\System\Resources\ServiceType;
use DreamFactory\Core\System\Resources\ServerSetting;
use DreamFactory\Core\System\Resources\Session;
use DreamFactory\Core\System\Resources\Statistics;

class SystemResourceManager
{
    /**
     * The application instance.
     *
     * @var \Illuminate\Foundation\Application
     */
    protected $app;

    /**
     * The custom system resource type information.
     *
     * @var SystemResourceTypeInterface[]
     */
    protected $types = [];

    /**
     * Create a new system resource manager instance.
     *
     * @param  \Illuminate\Foundation\Application $app
     */
    public function __construct($app)
    {
        $this->app = $app;
        $types = [
            [
                'name'        => 'access_usage',
                'label'       => 'Access Usage',
                'description' => 'Read-only report of when apps (API keys), roles and users were last used or denied.',
                'class_name'  => AccessUsage::class,
                'singleton'   => true,
                'read_only'   => true,
            ],
            [
                'name'        => 'admin',
                'label'       => 'Administrators',
                'description' => 'Allows configuration of system administrators.',
                'class_name'  => Admin::class,
            ],
            [
                'name'        => 'admin/password',
                'label'       => 'Administrator\'s Password Operations',
                'description' => 'Allows password operations for system administrators.',
                'class_name'  => Password::class,
            ],
            [
                'name'        => 'admin/profile',
                'label'       => 'Administrator\'s Profile Operations',
                'description' => 'Allows profile operations for system administrators.',
                'class_name'  => Profile::class,
            ],
            [
                'name'        => 'admin/session',
                'label'       => 'Administrator\'s Session Operations',
                'description' => 'Allows session operations for system administrators.',
                'class_name'  => Session::class,
            ],
            [
                'name'        => 'app',
                'label'       => 'Apps',
                'description' => 'Allows management of user application(s)',
                'class_name'  => App::class,
            ],
            [
                'name'        => 'cache',
                'label'       => 'Cache Administration',
                'description' => 'Allows administration of system-wide and service cache.',
                'class_name'  => Cache::class
            ],
            [
                'name'        => 'change_log',
                'label'       => 'Change Log',
                'description' => 'Read-only record of who changed APIs, keys, roles, limits, users and settings.',
                'class_name'  => ChangeLog::class,
                'singleton'   => true,
                'read_only'   => true,
            ],
            [
                'name'        => 'server_setting',
                'label'       => 'Server Settings',
                'description' => 'Sys admin view and edit of runtime server settings such as log level.',
                'class_name'  => ServerSetting::class,
            ],
            [
                'name'        => 'constant',
                'label'       => 'Constants',
                'description' => 'Read-only listing of constants available for client use.',
                'class_name'  => Constant::class,
                'read_only'   => true,
            ],
            [
                'name'        => 'cors',
                'label'       => 'CORS Configuration',
                'description' => 'Allows configuration of CORS system settings.',
                'class_name'  => Cors::class,
            ],
            [
                'name'        => 'custom',
                'label'       => 'Custom Settings',
                'description' => 'Allows for creating system-wide custom settings',
                'class_name'  => Custom::class,
            ],
            [
                'name'        => 'email_template',
                'label'       => 'Email Templates',
                'description' => 'Allows configuration of email templates.',
                'class_name'  => EmailTemplate::class,
            ],
            [
                'name'        => 'environment',
                'label'       => 'Environment',
                'description' => 'Read-only system environment configuration.',
                'class_name'  => Environment::class,
                'singleton'   => true,
                'read_only'   => true,
            ],
            [
                'name'        => 'event',
                'label'       => 'Events',
                'description' => 'Provides a list of system generated events.',
                'class_name'  => Event::class,
            ],
            [
                'name'        => 'health',
                'label'       => 'Health',
                'description' => 'Read-only state of the system database, cache, disk and scheduler.',
                'class_name'  => Health::class,
                'singleton'   => true,
                'read_only'   => true,
            ],
            [
                'name'        => 'import',
                'label'       => 'Import',
                'description' => 'Allows importing resources.',
                'class_name'  => Import::class,
            ],
            [
                'name'        => 'key_link',
                'label'       => 'Key Links',
                'description' => 'Allows making links that show an API key once.',
                'class_name'  => KeyLink::class,
            ],
            [
                'name'        => 'lookup',
                'label'       => 'Lookup Keys',
                'description' => 'Allows configuration of lookup keys.',
                'class_name'  => Lookup::class,
            ],
            [
                'name'        => 'package',
                'label'       => 'Package',
                'description' => 'Allows Package import/export',
                'class_name'  => Package::class
            ],
            [
                'name'        => 'config_package',
                'label'       => 'Config Package',
                'description' => 'Allows portable DreamFactory configuration import/export.',
                'class_name'  => ConfigPackage::class
            ],
            [
                'name'        => 'role',
                'label'       => 'Roles',
                'description' => 'Allows role configuration.',
                'class_name'  => Role::class,
            ],
            [
                'name'        => 'rule_sheet',
                'label'       => 'Rule Sheet',
                'description' => 'Read-only: what every role may do with every API and table, and who calls with it.',
                'class_name'  => RuleSheet::class,
                'singleton'   => true,
                'read_only'   => true,
            ],
            [
                'name'        => 'rule_try',
                'label'       => 'Rule Tries',
                'description' => 'Read-only: what the server found when it tried its rules.',
                'class_name'  => RuleTry::class,
                'singleton'   => true,
                'read_only'   => true,
            ],
            [
                'name'        => 'rule_draft',
                'label'       => 'Rule Drafts',
                'description' => 'Checks a planned change of roles, keys and limits, and makes all of it at once.',
                'class_name'  => RuleDraft::class,
            ],
            [
                'name'        => 'contact',
                'label'       => 'Contacts',
                'description' => 'People who own a key or decide about an API, with or without an account.',
                'class_name'  => Contact::class,
            ],
            [
                'name'        => 'key_replace',
                'label'       => 'Key Replacement',
                'description' => 'Gives an app a new key and makes a link that shows it once.',
                'class_name'  => KeyReplace::class,
            ],
            [
                'name'        => 'charged_rows',
                'label'       => 'Charged Rows',
                'description' => 'Whether the page of a key link shows rows of APIs whose database charges for being read.',
                'class_name'  => ChargedRows::class,
            ],
            [
                'name'        => 'config_compare',
                'label'       => 'Configuration Comparison',
                'description' => 'Says what differs between a configuration file and this server.',
                'class_name'  => ConfigCompare::class,
            ],
            [
                'name'        => 'service',
                'label'       => 'Services',
                'description' => 'Allows configuration of services.',
                'class_name'  => Service::class,
            ],
            [
                'name'        => 'service_type',
                'label'       => 'Service Types',
                'description' => 'Read-only system service types.',
                'class_name'  => ServiceType::class,
                'read_only'   => true,
            ],
        ];
        // needs the request statistics classes of df-core, with every method and constant the resource uses
        if (Statistics::supported()) {
            $types[] = [
                'name'        => 'statistics',
                'label'       => 'Statistics',
                'description' => 'Request statistics and inventory for administrators and licence reports.',
                'class_name'  => Statistics::class,
                'singleton'   => true,
                'read_only'   => true,
            ];
        }
        foreach ($types as $type) {
            $this->addType(new SystemResourceType($type));
        }
    }

    /**
     * Register a system resource type extension resolver.
     *
     * @param  SystemResourceTypeInterface|null $type
     *
     * @return void
     */
    public function addType(SystemResourceTypeInterface $type)
    {
        $this->types[$type->getName()] = $type;
    }

    /**
     * Return the service type info.
     *
     * @param string $name
     *
     * @return SystemResourceTypeInterface
     */
    public function getResourceType($name)
    {
        if (isset($this->types[$name])) {
            return $this->types[$name];
        }

        return null;
    }

    /**
     * Return all of the known service types.
     *
     * @return SystemResourceTypeInterface[]
     */
    public function getResourceTypes()
    {
        return $this->types;
    }

    /**
     * Return all of the known service type names.
     *
     * @return string[]
     */
    public function getResourceTypeNames()
    {
        return array_keys($this->types);
    }
}
