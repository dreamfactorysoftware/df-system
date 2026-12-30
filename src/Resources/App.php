<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Components\KeyOverlap;
use DreamFactory\Core\Contracts\FileServiceInterface;
use DreamFactory\Core\Enums\ApiOptions;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Models\App as AppModel;
use DreamFactory\Core\System\Components\SsrfValidator;
use DreamFactory\Core\Utility\Packager;
use DreamFactory\Core\Utility\ResourcesWrapper;
use Illuminate\Support\Arr;
use ServiceManager;

class App extends BaseSystemResource
{
    /**
     * @var string DreamFactory\Core\Models\BaseSystemModel Model Class name.
     */
    protected static $model = AppModel::class;

    /** Path below an app, or in place of one: replaced keys that work, or have worked, beside the new key. */
    const OLD_KEY = 'old_key';

    /** Parameter of PATCH app/{id}: hours the replaced key goes on working. */
    const OLD_KEY_HOURS = 'old_key_hours';

    /** Longest time a replaced key goes on working: 7 days. */
    const MAX_HOURS = 168;

    /**
     * Handles GET action
     *
     * @return array|null
     * @throws \DreamFactory\Core\Exceptions\NotFoundException
     * @throws \Exception
     */
    protected function handleGET()
    {
        if (static::OLD_KEY === $this->resource && class_exists(KeyOverlap::class)) {
            return ResourcesWrapper::wrapResources(KeyOverlap::listed());
        }
        if ($this->isForOldKey()) {
            return ResourcesWrapper::wrapResources(KeyOverlap::listed($this->findApp()->id));
        }
        if (!empty($this->resource)) {
            /**
             * Example request:
             *
             * GET http://df.instance.com/api/v2/system/app/9?pkg=true&service=1,2,3&schema={"service":["table1","table2"]}&include_files=true
             *
             * GET http://df.instance.com/api/v2/system/app/9?pkg=true&service=s1,s2,s3&schema={"1":["table1","table2"]}&include_files=true
             */
            if ($this->request->getParameterAsBool('pkg')) {
                $schemaString = $this->request->getParameter('schema');
                $schemas = (!empty($schemaString)) ? json_decode($schemaString, true) : [];
                $serviceString = $this->request->getParameter('service');
                $services = (!empty($serviceString)) ? explode(',', $serviceString) : [];
                $includeFiles = $this->request->getParameterAsBool('include_files');
                $includeData = $this->request->getParameterAsBool('include_data');
                $package = new Packager($this->resource);
                $package->setExportItems($services, $schemas);

                return $package->exportAppAsPackage($includeFiles, $includeData);
            }
        }

        return parent::handleGET();
    }

    /**
     * Handles PATCH action
     *
     * @return \DreamFactory\Core\Utility\ServiceResponse
     * @throws BadRequestException
     * @throws NotFoundException
     * @throws \Exception
     */
    protected function handlePATCH()
    {
        if (!empty($this->resource)) {
            if ($this->isForOldKey()) {
                return $this->changeOldKey();
            }
            $hours = $this->hours($this->request->getParameter(static::OLD_KEY_HOURS));
            if ($this->request->getParameterAsBool(ApiOptions::REGENERATE)) {
                $app = $this->findApp();
                $this->keepOldKey($app, $hours);
                $app->api_key = AppModel::generateApiKey($app->name);
                $app->save();
            } elseif ($hours > 0) {
                $app = $this->findApp();
                $key = $this->getPayloadData('api_key');
                if (!is_string($key) || $key === '' || $key === $app->api_key) {
                    throw new BadRequestException(
                        "'" . static::OLD_KEY_HOURS . "' goes with a new key: send a new api_key or regenerate=true."
                    );
                }
                $this->keepOldKey($app, $hours);
                $app->update(['api_key' => $key]);
            }
        } elseif (null !== $this->request->getParameter(static::OLD_KEY_HOURS)) {
            throw new BadRequestException(
                "'" . static::OLD_KEY_HOURS . "' works for one app at a time: PATCH system/app/{id}."
            );
        }

        return parent::handlePATCH();
    }

    /** The path is app/{id}/old_key. */
    protected function isForOldKey(): bool
    {
        return static::OLD_KEY === strtolower((string)Arr::get($this->resourceArray, 1)) &&
            class_exists(KeyOverlap::class);
    }

    /**
     * @throws NotFoundException
     */
    protected function findApp(): AppModel
    {
        // find() returns the model itself; ->first() on it would query the whole table
        $app = AppModel::find($this->resource);
        if (empty($app)) {
            throw new NotFoundException("Record with identifier '{$this->resource}' not found.");
        }

        return $app;
    }

    /**
     * PATCH app/{id}/old_key with {"hours": 0} ends the old keys of the app now, with 1 to 168 they end so many hours
     * from now. With "id" only that one.
     *
     * @throws BadRequestException|NotFoundException
     */
    protected function changeOldKey(): array
    {
        $app = $this->findApp();
        $hours = $this->getPayloadData('hours');
        if (null === $hours) {
            throw new BadRequestException("Send 'hours': 0 ends the old key now, 1 to 168 is the time it goes on.");
        }
        $hours = $this->hours($hours);
        $id = $this->getPayloadData('id');
        if (null !== $id && (!is_scalar($id) || (int)$id <= 0)) {
            throw new BadRequestException("'id' is the number of an old key as app/{id}/old_key lists it.");
        }
        if (!KeyOverlap::available() || 0 === KeyOverlap::endIn($app, $hours, null === $id ? null : (int)$id)) {
            throw new NotFoundException('No old key of this app works any more.');
        }

        return ResourcesWrapper::wrapResources(KeyOverlap::listed($app->id));
    }

    /**
     * @throws BadRequestException
     */
    protected function keepOldKey(AppModel $app, int $hours): void
    {
        if ($hours <= 0) {
            return;
        }
        if (preg_match('/^agent:\d+$/', (string)$app->name)) {
            throw new BadRequestException('The key of an agent has no overlap. It is replaced with the agent.');
        }
        if (!class_exists(KeyOverlap::class) || !KeyOverlap::available()) {
            throw new BadRequestException('Run the database migrations first (php artisan migrate).');
        }
        $app->oldKeyHours = $hours;
    }

    /**
     * @param mixed $value
     *
     * @throws BadRequestException
     */
    protected function hours($value): int
    {
        if (null === $value || '' === $value) {
            return 0;
        }
        $hours = is_scalar($value) && !is_bool($value) ? filter_var($value, FILTER_VALIDATE_INT) : false;
        if (false === $hours || $hours < 0 || $hours > static::MAX_HOURS) {
            throw new BadRequestException('Hours must be a whole number from 0 to ' . static::MAX_HOURS . '.');
        }

        return $hours;
    }

    /**
     * Handles POST action
     *
     * @return \DreamFactory\Core\Contracts\ServiceResponseInterface|\DreamFactory\Core\Utility\ServiceResponse|mixed
     * @throws \DreamFactory\Core\Exceptions\BadRequestException
     * @throws \Exception
     */
    protected function handlePOST()
    {
        $uploadedFiles = $this->request->getFile('file');
        $importUrl = $this->request->getPayloadData('import_url');
        $storageServiceId = $this->request->input('storage_service_id');
        $storageContainer = $this->request->input('storage_container');

        if (!empty($uploadedFiles)) {
            $package = new Packager($uploadedFiles);
            $results = $package->importAppFromPackage($storageServiceId, $storageContainer);
        } elseif (!empty($importUrl)) {
            SsrfValidator::validateExternalUrl($importUrl);
            $package = new Packager($importUrl);
            $results = $package->importAppFromPackage($storageServiceId, $storageContainer);
        } else {
            $results = parent::handlePOST();
        }

        return $results;
    }

    /**
     * Handles DELETE action
     *
     * @return \DreamFactory\Core\Utility\ServiceResponse
     * @throws BadRequestException
     * @throws \Exception
     */
    protected function handleDELETE()
    {
        if ($this->isForOldKey()) {
            throw new BadRequestException("To end an old key, PATCH app/{id}/old_key with 'hours': 0.");
        }
        $deleteStorage = $this->request->getParameterAsBool('delete_storage');
        $fields = $this->request->getParameter('fields');

        if ($deleteStorage) {
            if (empty($fields)) {
                $fields = 'id,storage_service_id,storage_container';
            } elseif ($fields !== '*') {
                $fields = explode(',', $fields);

                if (!in_array('id', $fields)) {
                    $fields[] = 'id';
                }
                if (!in_array('storage_service_id', $fields)) {
                    $fields[] = 'storage_service_id';
                }
                if (!in_array('storage_container', $fields)) {
                    $fields[] = 'storage_container';
                }

                $fields = implode(',', $fields);
            }
            $this->request->setParameter('fields', $fields);
        }

        $result = parent::handleDELETE();

        if ($deleteStorage) {
            $temp = $result;
            $wrapper = ResourcesWrapper::getWrapper();
            if (isset($result[$wrapper])) {
                $temp = ResourcesWrapper::unwrapResources($temp);
            }

            if (!Arr::isAssoc($temp)) {
                foreach ($temp as $app) {
                    static::deleteHostedAppStorage(
                        $app['id'],
                        $app['storage_service_id'],
                        $app['storage_container']
                    );
                }
            } else {
                static::deleteHostedAppStorage(
                    $temp['id'],
                    $temp['storage_service_id'],
                    $temp['storage_container']
                );
            }
        }

        return $result;
    }

    protected function getApiDocPaths()
    {
        $paths = parent::getApiDocPaths();
        if (!class_exists(KeyOverlap::class)) {
            return $paths;
        }
        $base = '/' . strtolower($this->name);
        $capitalized = camelize($this->getServiceName());
        foreach (['patch', 'put'] as $verb) {
            $paths["$base/{id}"][$verb]['parameters'][] = [
                'name'        => static::OLD_KEY_HOURS,
                'description' => 'With a new api_key or regenerate=true: hours the replaced key goes on working beside ' .
                    'the new one, with the same role, limits and switch. 0, the default, ends it at once.',
                'schema'      => ['type' => 'integer', 'minimum' => 0, 'maximum' => static::MAX_HOURS],
                'in'          => 'query',
            ];
        }
        $text = ['type' => 'string', 'nullable' => true];
        $answer = [
            '200' => [
                'description' => 'Replaced keys that work beside the new one, or have in the last 90 days, the latest ' .
                    'first. Times are UTC. Calls the admin interface makes to try a key are not counted as use.',
                'content'     => [
                    'application/json' => [
                        'schema' => [
                            'type'       => 'object',
                            'properties' => [
                                'resource' => [
                                    'type'  => 'array',
                                    'items' => [
                                        'type'       => 'object',
                                        'properties' => [
                                            'id'                    => ['type' => 'integer'],
                                            'app_id'                => ['type' => 'integer'],
                                            'app_name'              => $text,
                                            'works'                 => ['type' => 'boolean'],
                                            'ended'                 => ['type' => 'boolean'],
                                            'replaced_at'           => $text,
                                            'ends_at'               => $text,
                                            'last_call_at'          => $text,
                                            'last_call_from'        => $text,
                                            'new_key_first_call_at' => $text,
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ],
                ],
            ],
        ];
        $paths["$base/" . static::OLD_KEY] = [
            'get' => [
                'summary'     => 'Retrieve the replaced keys of all apps.',
                'description' => 'Replaced keys that were given time to go on working. The keys themselves are not kept.',
                'operationId' => 'get' . $capitalized . 'OldKeys',
                'responses'   => $answer,
            ],
        ];
        $paths["$base/{id}/" . static::OLD_KEY] = [
            'parameters' => $paths["$base/{id}"]['parameters'],
            'get'        => [
                'summary'     => 'Retrieve the replaced keys of one app.',
                'description' => 'Replaced keys that were given time to go on working. The keys themselves are not kept.',
                'operationId' => 'get' . $capitalized . 'AppOldKeys',
                'responses'   => $answer,
            ],
            'patch'      => [
                'summary'     => 'Change when the replaced keys of an app end.',
                'description' => 'Only keys that still work. Hours count from now; 0 ends them at once.',
                'operationId' => 'update' . $capitalized . 'AppOldKeys',
                'requestBody' => [
                    'content' => [
                        'application/json' => [
                            'schema' => [
                                'type'       => 'object',
                                'required'   => ['hours'],
                                'properties' => [
                                    'hours' => ['type' => 'integer', 'minimum' => 0, 'maximum' => static::MAX_HOURS],
                                    'id'    => ['type' => 'integer', 'description' => 'Only this one.'],
                                ],
                            ],
                        ],
                    ],
                ],
                'responses'   => $answer,
            ],
        ];

        return $paths;
    }

    /**
     * Deletes hosted app files from storage.
     *
     * @param $id
     * @param $storageServiceId
     * @param $storageFolder
     * @throws \DreamFactory\Core\Exceptions\NotFoundException
     */
    protected static function deleteHostedAppStorage($id, $storageServiceId, $storageFolder)
    {
        $app = AppModel::whereId($id)->first();

        if (empty($app) && !empty($storageServiceId) && !empty($storageFolder)) {
            /** @type FileServiceInterface $storageService */
            $storageService = ServiceManager::getServiceById($storageServiceId);

            if ($storageService->folderExists($storageFolder)) {
                $storageService->deleteFolder($storageFolder, true);
            }
        }
    }
}