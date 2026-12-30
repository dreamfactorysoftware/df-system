<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Components\Registrar;
use DreamFactory\Core\Contracts\ServiceResponseInterface;
use DreamFactory\Core\Contracts\EmailServiceInterface;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Exceptions\InternalServerErrorException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Models\AdminUser;
use DreamFactory\Core\Models\EmailTemplate;
use DreamFactory\Core\Models\NonAdminUser;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\System\Components\PersonReach;
use DreamFactory\Core\Utility\ResourcesWrapper;
use DreamFactory\Core\Utility\ResponseFactory;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Arr;
use Log;
use ServiceManager;

class BaseUserResource extends BaseSystemResource
{
    /**
     * @var string DreamFactory\Core\Models\User Model Class name.
     */
    protected static $model = User::class;

    /** GET user/{id}/reach and admin/{id}/reach: what the person can call, and when they last signed in. */
    const REACH = 'reach';

    /**
     * {@inheritdoc}
     */
    protected function handleGET()
    {
        if (!empty($this->resource) && static::REACH === strtolower((string)Arr::get($this->resourceArray, 1))) {
            return $this->reach();
        }

        return parent::handleGET();
    }

    /**
     * It tells about roles and keys, too: for administrators, and for a restricted one only when the role allows to
     * read these.
     *
     * @throws ForbiddenException|NotFoundException
     */
    protected function reach(): array
    {
        if (!Session::isSysAdmin() && !boolval(session('user.is_sys_admin'))) {
            throw new ForbiddenException('What a person can read is limited to administrators.');
        }
        foreach (['role', 'app'] as $resource) {
            Session::checkServicePermission(Verbs::GET, $this->getServiceName(), $resource, Session::getRequestor());
        }
        // user/{id} is not for administrators, and admin/{id} only for them.
        $user = !ctype_digit((string)$this->resource) ? null : static::$model::where('is_sys_admin', is_a(static::$model, AdminUser::class, true))->find($this->resource);
        if (empty($user)) {
            throw new NotFoundException("Record with identifier '{$this->resource}' not found.");
        }

        return PersonReach::of($user);
    }

    /**
     * {@inheritdoc}
     */
    protected function getApiDocPaths()
    {
        $name = strtolower($this->name);

        return parent::getApiDocPaths() + [
            "/$name/{id}/" . static::REACH => [
                'get' => [
                    'summary'     => 'What a person can call.',
                    'description' =>
                        'The keys the person has a role for, what each role allows (`roles`), when the person last signed in ' .
                        '(`last_sign_in`, null: never), and the keys they made. For administrators.',
                    'operationId' => 'get' . camelize($this->getServiceName()) . camelize($name) . 'Reach',
                    'parameters'  => [
                        ['name' => 'id', 'in' => 'path', 'required' => true, 'schema' => ['type' => 'integer']],
                    ],
                    'responses'   => [
                        '200' => [
                            'description' => 'Keys, roles and what they allow',
                            'content'     => ['application/json' => ['schema' => ['type' => 'object']]],
                        ],
                    ],
                ],
            ],
        ];
    }

    /**
     * {@inheritdoc}
     */
    protected function handlePOST()
    {
        $records = $this->request->getPayloadData();
        $records = static::removeEmptyAttributes($records);
        $this->request->setPayloadData($records);

        $response = parent::handlePOST();
        if ($this->request->getParameterAsBool('send_invite')) {
            if (!$response instanceof ServiceResponseInterface) {
                $response = ResponseFactory::create($response);
            }
            $this->handleInvitation($response, true);
        }

        return $response;
    }

    /**
     * {@inheritdoc}
     */
    protected function handlePUT()
    {
        $response = parent::handlePUT();
        if ($this->request->getParameterAsBool('send_invite')) {
            if (!$response instanceof ServiceResponseInterface) {
                $response = ResponseFactory::create($response);
            }
            $this->handleInvitation($response);
        }

        return $response;
    }

    /**
     * {@inheritdoc}
     */
    protected function handlePATCH()
    {
        $response = parent::handlePATCH();
        if ($this->request->getParameterAsBool('send_invite')) {
            if (!$response instanceof ServiceResponseInterface) {
                $response = ResponseFactory::create($response);
            }
            $this->handleInvitation($response);
        }

        return $response;
    }

    /**
     * @param      $response
     * @param bool $delete_on_error
     *
     * @throws InternalServerErrorException
     * @throws \Exception
     */
    protected function handleInvitation(&$response, $delete_on_error = false)
    {
        if ($response instanceof ServiceResponseInterface) {
            if ($response->getStatusCode() >= 300) {
                return;
            }
            $records = $response->getContent();
            if (is_array($records)) {
                $wrapped = false;
                if (array_key_exists(ResourcesWrapper::DEFAULT_WRAPPER, $records)) {
                    $wrapped = true;
                    $records = array_get($records, ResourcesWrapper::DEFAULT_WRAPPER);
                }
                if (!Arr::isAssoc($records)) {
                    $passed = true;
                    foreach ($records as &$record) {
                        if ($record instanceof User) {
                            $record = $record->toArray();
                        }
                        $id = array_get($record, 'id');

                        try {
                            $code = $this->sendInvite($id, $delete_on_error);
                            if (array_key_exists('confirm_code', $record)) {
                                array_set($record, 'confirm_code', $code);
                            }
                            if (array_key_exists('confirmed', $record)) {
                                array_set($record, 'confirmed', false);
                            }
                        } catch (\Exception $e) {
                            if (count($records) === 1) {
                                throw $e;
                            } else {
                                $passed = false;
                                Log::error('Error processing invitation for user id ' .
                                    $id .
                                    ': ' .
                                    $e->getMessage());
                            }
                        }
                    }
                    if (!$passed) {
                        throw new InternalServerErrorException('Not all users were created successfully. Check log for more details.');
                    }
                } else {
                    $id = array_get($records, 'id');
                    if (empty($id)) {
                        throw new InternalServerErrorException('Invalid user id in response.');
                    }
                    $code = $this->sendInvite($id, $delete_on_error);
                    if (array_key_exists('confirm_code', $records)) {
                        array_set($records, 'confirm_code', $code);
                    }
                    if (array_key_exists('confirmed', $records)) {
                        array_set($records, 'confirmed', false);
                    }
                }
                if ($wrapped) {
                    $records = [ResourcesWrapper::DEFAULT_WRAPPER => $records];
                }
                $response->setContent($records);
            }
        }
    }

    /**
     * @param integer $userId
     * @param bool    $deleteOnError
     *
     * @throws \DreamFactory\Core\Exceptions\BadRequestException
     * @throws \DreamFactory\Core\Exceptions\InternalServerErrorException
     * @throws \DreamFactory\Core\Exceptions\NotFoundException
     * @throws \Exception
     * @return string
     */
    protected function sendInvite($userId, $deleteOnError = false)
    {
        $modelClass = static::$model;
        /** @type User $user */
        /** @noinspection PhpUndefinedMethodInspection */
        if (empty($user = $modelClass::find($userId))) {
            throw new NotFoundException('User not found with id ' . $userId . '.');
        }

        if ('y' === strtolower($user->confirm_code)) {
            throw new BadRequestException('User with this identifier has already confirmed this account.');
        }

        try {
            /** @var \DreamFactory\Core\System\Services\System $service */
            if (NonAdminUser::class === $modelClass) {
                $service = ServiceManager::getService('user');
                if (empty($service)) {
                    throw new InternalServerErrorException('Unable to load user service.');
                }
            } else {
                $service = $this->getService();
            }
            if (empty($service->inviteEmailServiceId)) {
                throw new InternalServerErrorException('No email service configured for user invite.');
            }

            if (empty($service->inviteEmailTemplateId)) {
                throw new InternalServerErrorException("No default email template for user invite.");
            }

            /** @var EmailServiceInterface $emailService */
            $emailService = ServiceManager::getServiceById($service->inviteEmailServiceId);
            /** @var EmailTemplate $emailTemplate */
            /** @noinspection PhpUndefinedMethodInspection */
            $emailTemplate = EmailTemplate::find($service->inviteEmailTemplateId);

            if (empty($emailTemplate)) {
                throw new InternalServerErrorException("No data found in default email template for user invite.");
            }

            try {
                $email = $user->email;
                $user->confirm_code = Registrar::generateConfirmationCode(\Config::get('df.confirm_code_length', 32));
                $user->save();
                $templateData = $emailTemplate->toArray();

                $data = array_merge($templateData, [
                    'to'             => $email,
                    'confirm_code'   => $user->confirm_code,
                    'link'           => url(\Config::get('df.confirm_invite_url')) .
                        '?code=' . $user->confirm_code .
                        '&email=' . $email .
                        '&username=' . strip_tags($user->username) .
                        '&admin=' . $user->is_sys_admin,
                    'first_name'     => strip_tags($user->first_name),
                    'last_name'      => strip_tags($user->last_name),
                    'name'           => strip_tags($user->name),
                    'email'          => $user->email,
                    'phone'          => strip_tags($user->phone),
                    'content_header' => array_get($templateData, 'subject',
                        'You are invited to try DreamFactory.'),
                    'app_name'       => \Config::get('app.name'),
                    'instance_name'  => \Config::get('app.name'), // older templates
                ]);
            } catch (\Exception $e) {
                throw new InternalServerErrorException("Error creating user invite. {$e->getMessage()}",
                    $e->getCode());
            }

            $bodyText = $emailTemplate->body_text;
            if (empty($bodyText)) {
                //Strip all html tags.
                $bodyText = strip_tags($emailTemplate->body_html);
                //Change any multi spaces to a single space for clarity.
                $bodyText = preg_replace('/ +/', ' ', $bodyText);
            }

            $emailService->sendEmail($data, $bodyText, $emailTemplate->body_html);
        } catch (\Exception $e) {
            if ($deleteOnError) {
                $user->delete();
            }
            throw new InternalServerErrorException("Error processing user invite. {$e->getMessage()}", $e->getCode());
        }

        return $user->confirm_code;
    }
}