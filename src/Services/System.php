<?php

namespace DreamFactory\Core\System\Services;

use DreamFactory\Core\Contracts\ServiceRequestInterface;
use DreamFactory\Core\Services\BaseRestService;
use DreamFactory\Core\System\Components\ChangeLog;
use SystemResourceManager;

class System extends BaseRestService
{
    /**
     * @var integer|null Default application Id used for UI
     */
    public $defaultAppId;
    /**
     * @var integer|null Email service Id used for user invite
     */
    public $inviteEmailServiceId;
    /**
     * @var integer|null Email template Id used for user invite
     */
    public $inviteEmailTemplateId;
    /**
     * @var integer|null Email service Id used for password reset
     */
    public $passwordEmailServiceId;
    /**
     * @var integer|null Email template Id used for password reset
     */
    public $passwordEmailTemplateId;

    /**
     * @param array $settings
     */
    public function __construct($settings = [])
    {
        parent::__construct($settings);

        foreach ($this->config as $key => $value) {
            if (!property_exists($this, $key)) {
                // try camel cased
                $camel = camel_case($key);
                if (property_exists($this, $camel)) {
                    $this->{$camel} = $value;
                    continue;
                }
            } else {
                $this->{$key} = $value;
            }
        }
    }

    /**
     * {@inheritdoc}
     */
    public function handleRequest(ServiceRequestInterface $request, $resource = null)
    {
        $writes = ChangeLog::started(
            $request->getMethod(),
            $resource,
            $request->getParameter(ChangeLog::NOTE)
        );
        try {
            return parent::handleRequest($request, $resource);
        } finally {
            ChangeLog::finished($writes);
        }
    }

    /**
     * {@inheritdoc}
     */
    public function getResourceHandlers()
    {
        $resources = [];
        foreach (SystemResourceManager::getResourceTypes() as $type) {
            $resources[] = $type->toArray();
        }

        return $resources;
    }

    /**
     * {@inheritdoc}
     */
    public function getAccessList()
    {
        $list = parent::getAccessList();
        foreach (SystemResourceManager::getResourceTypeNames() as $name) {
            if (!empty($this->getPermissions($name))) {
                // some resources carry additional operations like admin
                if (false === strpos($name, '/')) {
                    $list[] = $name . '/';
                    $list[] = $name . '/*';
                } else {
                    $list[] = $name;
                }
            }
        }

        return $list;
    }

    protected function getApiDocSchemas()
    {
        $base = parent::getApiDocSchemas();
        $add = [
            'Metadata' => [
                'type'       => 'object',
                'properties' => [
                    'schema' => [
                        'type'        => 'array',
                        'description' => 'Array of table schema.',
                        'items'       => [
                            'type' => 'string',
                        ],
                    ],
                    'count'  => [
                        'type'        => 'integer',
                        'format'      => 'int32',
                        'description' => 'Record count returned for GET requests.',
                    ],
                ],
            ],
        ];

        return array_merge($base, $add);
    }
}