<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Contracts\ServiceTypeInterface;
use DreamFactory\Core\Enums\ApiOptions;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\System\Components\Drivers;
use DreamFactory\Core\Utility\ResourcesWrapper;
use DreamFactory\Core\Utility\Session;
use ServiceManager;

class ServiceType extends ReadOnlySystemResource
{
    /**
     * {@inheritdoc}
     */
    protected static function getResourceIdentifier()
    {
        return 'name';
    }

    /**
     * Handles GET action
     *
     * @return array
     * @throws \DreamFactory\Core\Exceptions\NotFoundException
     */
    protected function handleGET()
    {
        if (!empty($this->resource)) {
            /** @type ServiceTypeInterface $type */
            if (null === $type = ServiceManager::getServiceType($this->resource)) {
                throw new NotFoundException("Service type '{$this->resource}' not found.");
            }

            return $this->withDriver($type->toArray(), true);
        }

        $resources = [];
        $group = $this->request->getParameter('group');
        $types = ServiceManager::getServiceTypes($group);
        /** @type ServiceTypeInterface $type */
        foreach ($types as $type) {
            $resources[] = $this->withDriver($type->toArray(), false);
        }

        $asList = $this->request->getParameterAsBool(ApiOptions::AS_LIST);
        $idField = $this->request->getParameter(ApiOptions::ID_FIELD, static::getResourceIdentifier());
        $fields = $this->request->getParameter(ApiOptions::FIELDS, ApiOptions::FIELDS_ALL);

        return ResourcesWrapper::cleanResources($resources, $asList, $idField, $fields);
    }

    /**
     * Adds what the kind needs of PHP; one kind alone also says how to install what is missing, to administrators
     * without restrictions.
     */
    protected function withDriver(array $type, bool $one): array
    {
        $driver = Drivers::of((string)$type['name']);
        if ($driver === null) {
            return $type;
        }

        return $type + ['driver' => $driver + ($one && !$driver['loaded'] && Session::isSysAdmin()
            ? ['fix' => Drivers::fix($driver['needs'])] : [])];
    }

    protected function getApiDocSchemas()
    {
        $wrapper = ResourcesWrapper::getWrapper();
        $type = \DreamFactory\Core\Services\ServiceType::getSchema();
        $type['properties']['driver'] = [
            'type'        => 'object',
            'description' => 'Extension of PHP this kind cannot connect without. Not there for kinds that need none.',
            'properties'  => [
                'loaded' => ['type' => 'boolean'],
                'needs'  => ['type' => 'string', 'description' => 'Name of the extension, such as oci8.'],
                'fix'    => ['type' => 'object', 'description' => 'Commands that install it. With one type, for administrators without restrictions.'],
            ],
        ];

        return [
            'ServiceTypesResponse' => [
                'type'       => 'object',
                'properties' => [
                    $wrapper => [
                        'type'        => 'array',
                        'description' => 'Array of registered service types.',
                        'items'       => [
                            '$ref' => '#/components/schemas/ServiceTypeResponse',
                        ],
                    ],
                ],
            ],
            'ServiceTypeResponse'  => $type,
        ];
    }
}