<?php

namespace DreamFactory\Core\System\Resources;

use DreamFactory\Core\Components\Registrar;
use DreamFactory\Core\Contracts\EmailServiceInterface;
use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\InternalServerErrorException;
use DreamFactory\Core\Exceptions\NotFoundException;
use DreamFactory\Core\Exceptions\ServiceUnavailableException;
use DreamFactory\Core\Models\EmailTemplate;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\Resources\BaseRestResource;
use DreamFactory\Core\Utility\LoginAttemptLimiter;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use ServiceManager;

class UserPasswordResource extends BaseRestResource
{
    const RESOURCE_NAME = 'password';

    /**
     * Maximum number of failed security-answer attempts allowed for a given
     * account/client before further attempts are refused.
     */
    const SECURITY_ANSWER_MAX_ATTEMPTS = 5;

    /**
     * Cooldown, in seconds, applied once the failed-attempt limit is reached.
     */
    const SECURITY_ANSWER_DECAY_SECONDS = 900;

    /**
     * Login attempt limit scope of password reset answers, so wrong answers do not count for the logins.
     */
    const RESET_ANSWER_SCOPE = 'reset-answer';

    /**
     * @param array $settings
     */
    public function __construct($settings = [])
    {
        $verbAliases = [
            Verbs::PUT   => Verbs::POST,
            Verbs::PATCH => Verbs::POST
        ];
        $settings["verbAliases"] = $verbAliases;

        parent::__construct($settings);
    }

    /**
     * {@inheritdoc}
     */
    protected function handleGET()
    {
        return false;
    }

    /**
     * Resets user password.
     *
     * @return array|bool
     * @throws BadRequestException
     * @throws \Exception
     */
    protected function handlePOST()
    {
        $oldPassword = $this->getPayloadData('old_password');
        $newPassword = $this->getPayloadData('new_password');
        $login = $this->request->getParameterAsBool('login');

        if (!empty($oldPassword) && Session::isAuthenticated()) {
            $user = Session::user();

            return static::changePassword($user, $oldPassword, $newPassword, $login);
        }

        $email = $this->getPayloadData('email');
        $username = $this->getPayloadData('username');
        $code = $this->getPayloadData('code');
        $answer = $this->getPayloadData('security_answer');
        $loginAttribute = strtolower(config('df.login_attribute', 'email'));

        if ($this->request->getParameterAsBool('reset')) {
            if ($loginAttribute === 'username') {
                return $this->passwordResetWithUsername($username);
            }

            return $this->passwordReset($email);
        }

        if (!empty($code)) {
            if ($loginAttribute === 'username') {
                return static::changePasswordByCodeWithUsername($username, $code, $newPassword, $login);
            }

            return static::changePasswordByCode($email, $code, $newPassword, $login);
        }

        if (!empty($answer)) {
            if ($loginAttribute === 'username') {
                return static::changePasswordBySecurityAnswerWithUsername($username, $answer, $newPassword, $login);
            }

            return static::changePasswordBySecurityAnswer($email, $answer, $newPassword, $login);
        }

        throw new BadRequestException('Not enough information provided to change password.');
    }

    /**
     * @param string $username
     *
     * @return array
     */
    protected function passwordResetWithUsername($username)
    {
        return $this->passwordReset(static::getEmailByUsername($username));
    }

    /**
     * @param string  $username
     * @param string  $code
     * @param string  $newPassword
     * @param boolean $login
     *
     * @return array
     */
    public static function changePasswordByCodeWithUsername($username, $code, $newPassword, $login)
    {
        return static::changePasswordByCode(static::getEmailByUsername($username), $code, $newPassword, $login);
    }

    /**
     * @param string  $username
     * @param string  $answer
     * @param string  $newPassword
     * @param boolean $login
     *
     * @return array
     */
    protected static function changePasswordBySecurityAnswerWithUsername($username, $answer, $newPassword, $login)
    {
        return static::changePasswordBySecurityAnswer(
            static::getEmailByUsername(LoginAttemptLimiter::credential($username, 'username')),
            $answer,
            $newPassword,
            $login
        );
    }

    /**
     * @param string $username
     *
     * @return string
     * @throws \DreamFactory\Core\Exceptions\BadRequestException
     * @throws \DreamFactory\Core\Exceptions\NotFoundException
     */
    protected static function getEmailByUsername($username)
    {
        if (empty($username)) {
            throw new BadRequestException("Missing required username.");
        }

        /** @var User $user */
        $user = User::whereUsername($username)->get(['email'])->first();

        if (empty($user)) {
            throw new NotFoundException('The supplied username was not found in the system.');
        }

        return $user->email;
    }

    /**
     * Changes password.
     *
     * @param User   $user
     * @param string $old
     * @param string $new
     * @param bool   $login
     *
     * @return array
     * @throws BadRequestException
     * @throws InternalServerErrorException
     * @throws NotFoundException
     */
    protected static function changePassword(User $user, $old, $new, $login = true)
    {
        static::isAllowed($user);

        // query with check for old password
        // then update with new password
        if (empty($old) || empty($new)) {
            throw new BadRequestException('Both old and new password are required to change the password.');
        }

        User::validatePassword($new);

        if (null === $user) {
            // bad session
            throw new NotFoundException("The user for the current session was not found in the system.");
        }

        // validate password, within the login attempt limits of the account
        $old = LoginAttemptLimiter::credential($old, 'old_password');
        $isValid = LoginAttemptLimiter::attempt($user->email, function () use ($old, $user) {
            try {
                return \Hash::check($old, $user->password);
            } catch (\Exception $ex) {
                throw new InternalServerErrorException("Error validating old password.\n{$ex->getMessage()}");
            }
        }, null, LoginAttemptLimiter::userScopes());

        if (!$isValid) {
            throw new BadRequestException("The password supplied does not match.");
        }

        try {
            $user->password = $new;
            $user->save();

            if ($login) {
                static::userLogin($user->email, $new);

                return ['success' => true, 'session_token' => Session::getSessionToken()];
            }

            return ['success' => true];
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Error processing password change.\n{$ex->getMessage()}");
        }
    }

    /**
     * Resets password.
     *
     * @param $email
     *
     * @return array
     * @throws BadRequestException
     * @throws InternalServerErrorException
     * @throws NotFoundException
     */
    protected function passwordReset($email)
    {
        if (empty($email)) {
            throw new BadRequestException("Missing required email for password reset confirmation.");
        }

        /** @var User $user */
        $user = User::whereEmail($email)->first();

        if (null === $user) {
            // Unknown email. Return the same envelope shape as a registered
            // account so the response does not reveal which addresses exist.
            return static::resetRequestedResponse();
        }

        static::isAllowed($user);

        // if security question and answer provisioned, start with that
        $question = $user->security_question;
        if (!empty($question)) {
            // The question must be disclosed here so the user can answer it and
            // reset. This branch keeps the same top-level envelope and status
            // code as the other branches; only the question value differs.
            return ['success' => true, 'security_question' => $question];
        }

        // otherwise, is email confirmation required?
        $user->confirm_code = Registrar::generateConfirmationCode(\Config::get('df.confirm_code_length', 32));
        $user->save();

        $this->deliverPasswordResetEmail($user);

        // Same envelope whether or not the email went out. Failing loudly here
        // (it used to be a 500 naming the mail transport) only happens for
        // registered accounts, so it told an unauthenticated caller which
        // addresses exist; on a stock docker install, where there is no
        // sendmail binary, that was every reset. The failure is logged for
        // the administrator instead.
        return static::resetRequestedResponse();
    }

    /**
     * The response to every accepted reset request that does not disclose a
     * security question: unknown addresses, refused accounts and registered
     * accounts alike, whether or not the email could be delivered. Keep it
     * byte-identical across those cases, or the difference becomes an
     * account oracle.
     *
     * @return array
     */
    protected static function resetRequestedResponse()
    {
        return ['success' => true, 'security_question' => null];
    }

    /**
     * Sends the password reset email without letting a delivery problem
     * reach the response. A failure is logged (user id and the transport's
     * message; never the address, the confirmation code or any credential)
     * and reported to the caller as false.
     *
     * @param User $user
     *
     * @return bool true when the email was handed to the email service
     */
    protected function deliverPasswordResetEmail(User $user)
    {
        try {
            $sent = $this->sendPasswordResetEmail($user);
        } catch (\Throwable $ex) {
            Log::error('Password reset email could not be sent for user id ' . $user->getKey() . ': ' .
                $ex->getMessage());

            return false;
        }

        if (true !== $sent) {
            Log::error('Password reset requested for user id ' . $user->getKey() .
                ', but no password reset email service is configured for the ' . $this->getServiceName() .
                ' service and the user has no security question. The user cannot complete the reset.');

            return false;
        }

        return true;
    }

    /**
     * Changes password by confirmation code.
     *
     * @param      $email
     * @param      $code
     * @param      $newPassword
     * @param bool $login
     *
     * @return array
     * @throws BadRequestException
     * @throws InternalServerErrorException
     * @throws NotFoundException
     */
    public static function changePasswordByCode($email, $code, $newPassword, $login = true)
    {
        if (empty($email)) {
            throw new BadRequestException("Missing required email for password reset confirmation.");
        }

        if (empty($newPassword)) {
            throw new BadRequestException("Missing new password for reset.");
        }

        User::validatePassword($newPassword);

        // Strict validation: reject empty, 'y', null, or codes with unprintable characters
        if (empty($code) || 'y' == $code || is_null($code)) {
            throw new BadRequestException("Invalid confirmation code.");
        }

        // Security: Reject confirmation codes containing unprintable/control characters
        // This prevents bypass attacks using NULL bytes (\x00) or substitute characters (\x1a)
        if (!ctype_print($code) || preg_match('/[\x00-\x1F\x7F]/', $code)) {
            throw new BadRequestException("Invalid confirmation code format.");
        }

        // Validate confirmation code length matches expected format
        $expectedLength = \Config::get('df.confirm_code_length', 32);
        if (strlen($code) !== $expectedLength) {
            throw new BadRequestException("Invalid confirmation code format.");
        }

        /** @var User $user */
        // Compare the code in PHP, not SQL: BINARY is MySQL-only (SQL Server rejects it), and
        // default collations elsewhere are case-insensitive. hash_equals is exact and constant-time.
        $user = User::whereEmail($email)->first();
        if (null !== $user && !hash_equals((string)$user->confirm_code, $code)) {
            $user = null;
        }

        if (null === $user) {
            // bad code
            throw new NotFoundException("The supplied email and/or confirmation code were not found in the system.");
        } elseif ($user->isConfirmationExpired()) {
            throw new BadRequestException("Confirmation code expired.");
        }

        static::isAllowed($user);

        try {
            // Set confirm_code to null instead of 'y' to prevent bypass attacks
            // null indicates the code has been used and the account is confirmed
            $user->confirm_code = null;
            $user->password = $newPassword;
            $user->save();
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Error processing password reset.\n{$ex->getMessage()}");
        }

        if ($login) {
            static::userLogin($email, $newPassword);

            return ['success' => true, 'session_token' => Session::getSessionToken()];
        }

        return ['success' => true];
    }

    /**
     * Changes password by security answer.
     *
     * @param      $email
     * @param      $answer
     * @param      $newPassword
     * @param bool $login
     *
     * @return array
     * @throws BadRequestException
     * @throws InternalServerErrorException
     * @throws NotFoundException
     */
    protected static function changePasswordBySecurityAnswer($email, $answer, $newPassword, $login = true)
    {
        $email = LoginAttemptLimiter::credential($email, 'email');
        $answer = LoginAttemptLimiter::credential($answer, 'answer');

        if (empty($email)) {
            throw new BadRequestException("Missing required email for password reset confirmation.");
        }

        if (empty($newPassword)) {
            throw new BadRequestException("Missing new password for reset.");
        }

        User::validatePassword($newPassword);

        if (empty($answer)) {
            throw new BadRequestException("Missing security answer.");
        }

        $throttleKey = null;
        $user = null;

        // Wrong answers count against the login attempt limits, per client address and per account in a scope
        // of their own, so they do not refuse the logins of the account.
        $matches = LoginAttemptLimiter::attempt(
            $email,
            function () use ($email, $answer, &$throttleKey, &$user) {
                $throttleKey = static::securityAnswerThrottleKey($email);

                // Refuse further attempts once the failed-attempt limit is reached.
                if (RateLimiter::tooManyAttempts($throttleKey, static::SECURITY_ANSWER_MAX_ATTEMPTS)) {
                    $seconds = RateLimiter::availableIn($throttleKey);
                    throw new BadRequestException(
                        "Too many failed attempts. Please try again in {$seconds} seconds."
                    );
                }

                /** @var User $user */
                $user = User::whereEmail($email)->first();

                return null !== $user && static::securityAnswerMatches($user, $answer);
            },
            null,
            [static::RESET_ANSWER_SCOPE]
        );

        // Use a single generic message for an unknown account or a wrong
        // answer so the endpoint does not reveal which emails are registered.
        if (!$matches) {
            RateLimiter::hit($throttleKey, static::SECURITY_ANSWER_DECAY_SECONDS);
            throw new BadRequestException("The answer supplied does not match.");
        }

        static::isAllowed($user);

        // Answer accepted; clear the failed-attempt counter for this account.
        RateLimiter::clear($throttleKey);

        try {
            $user->password = $newPassword;
            $user->save();
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Error processing password change.\n{$ex->getMessage()}");
        }

        if ($login) {
            static::userLogin($email, $newPassword);

            return ['success' => true, 'session_token' => Session::getSessionToken()];
        }

        return ['success' => true];
    }

    /**
     * Build the rate-limiter key for password-reset answer attempts.
     * Keyed on the target account, compared the way the system database
     * compares names, and the client address of the login attempt limits.
     *
     * @param string $email
     *
     * @return string
     */
    protected static function securityAnswerThrottleKey($email)
    {
        $network = LoginAttemptLimiter::clientNetwork(LoginAttemptLimiter::clientIp());

        return 'pwreset-security-answer:' . sha1(LoginAttemptLimiter::normalizeAccount($email) . '|' . $network);
    }

    /**
     * Check a supplied security answer against the stored hash.
     *
     * @param User   $user
     * @param string $answer
     *
     * @return bool
     * @throws InternalServerErrorException
     */
    protected static function securityAnswerMatches(User $user, $answer)
    {
        try {
            return \Hash::check($answer, $user->security_answer);
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Error validating security answer.\n{$ex->getMessage()}");
        }
    }

    /**
     * Logs user in.
     *
     * @param $email
     * @param $password
     *
     * @return bool
     * @throws InternalServerErrorException
     */
    protected static function userLogin($email, $password)
    {
        try {
            // The password was just set by this request, so earlier failed attempts
            // for this account from this client no longer apply.
            LoginAttemptLimiter::clear($email);
            $credentials = ['email' => $email, 'password' => $password];
            Session::authenticate($credentials);
        } catch (\Exception $ex) {
            throw new InternalServerErrorException("Password set, but failed to login.\n{$ex->getMessage()}");
        }

        return true;
    }

    /**
     * Sends the user an email with password reset link.
     *
     * @param User $user
     *
     * @return bool
     * @throws InternalServerErrorException
     */
    protected function sendPasswordResetEmail(User $user)
    {

        $email = $user->email;

        /** @var \DreamFactory\Core\User\Services\User $parent */
        $parent = $this->getService();

        if (!empty($parent->passwordEmailServiceId)) {
            try {
                /** @var EmailServiceInterface $emailService */
                $emailService = ServiceManager::getServiceById($parent->passwordEmailServiceId);

                if (empty($emailService)) {
                    throw new ServiceUnavailableException("Bad email service identifier.");
                }

                $data = [];
                if (!empty($parent->passwordEmailTemplateId)) {
                    // find template in system db
                    $template = EmailTemplate::whereId($parent->passwordEmailTemplateId)->first();
                    if (empty($template)) {
                        throw new NotFoundException("Email Template id '{$parent->passwordEmailTemplateId}' not found");
                    }

                    $data = $template->toArray();
                }

                if (empty($data) || !is_array($data)) {
                    throw new ServiceUnavailableException("No data found in default email template for password reset.");
                }

                $data['to'] = $email;
                $data['content_header'] = 'Password Reset';
                $data['first_name'] = strip_tags($user->first_name);
                $data['last_name'] = strip_tags($user->last_name);
                $data['name'] = strip_tags($user->name);
                $data['phone'] = strip_tags($user->phone);
                $data['email'] = $user->email;
                $data['link'] = url(\Config::get('df.confirm_reset_url')) .
                    '?code=' . $user->confirm_code .
                    '&email=' . $email .
                    '&username=' . strip_tags($user->username);
                $data['confirm_code'] = $user->confirm_code;

                $bodyHtml = array_get($data, 'body_html');
                $bodyText = array_get($data, 'body_text');

                if (empty($bodyText) && !empty($bodyHtml)) {
                    $bodyText = strip_tags($bodyHtml);
                    $bodyText = preg_replace('/ +/', ' ', $bodyText);
                }

                $emailService->sendEmail($data, $bodyText, $bodyHtml);

                return true;
            } catch (\Exception $ex) {
                throw new InternalServerErrorException("Error processing password reset.\n{$ex->getMessage()}");
            }
        }

        return false;
    }

    /**
     * Checks to see if the user is allowed to reset/change password.
     *
     * @param User $user
     *
     * @return bool
     * @throws NotFoundException
     */
    protected static function isAllowed(User $user)
    {
        if (null === $user) {
            throw new NotFoundException("User not found in the system.");
        }

        return true;
    }

    /**
     * {@inheritdoc}
     */
    protected function getApiDocPaths()
    {
        $service = $this->getServiceName();
        $capitalized = camelize($service);
        $resourceName = strtolower($this->name);
        $paths = [
            '/' . $resourceName => [
                'post' => [
                    'summary'     => 'Change or reset the current user\'s password.',
                    'description' =>
                        'A valid current session along with old and new password are required to change ' .
                        'the password directly posting \'old_password\' and \'new_password\'. ' .
                        'To request password reset, post \'email\' and set \'reset\' to true. ' .
                        'To reset the password from an email confirmation, post \'email\', \'code\', and \'new_password\'. ' .
                        'To reset the password from a security question, post \'email\', \'security_answer\', and \'new_password\'.',
                    'operationId' => 'change' . $capitalized . 'Password',
                    'parameters'  => [
                        [
                            'name'        => 'reset',
                            'description' => 'Set to true to perform password reset.',
                            'schema'      => ['type' => 'boolean'],
                            'in'          => 'query',
                        ],
                        [
                            'name'        => 'login',
                            'description' => 'Login and create a session upon successful password reset.',
                            'schema'      => ['type' => 'boolean'],
                            'in'          => 'query',
                        ],
                    ],
                    'requestBody' => [
                        '$ref' => '#/components/requestBodies/PasswordRequest'
                    ],
                    'responses'   => [
                        '200' => ['$ref' => '#/components/responses/PasswordResponse']
                    ],
                ],
            ],
        ];

        return $paths;
    }

    protected function getApiDocRequests()
    {
        $requests = [
            'PasswordRequest' => [
                'description' => 'Request',
                'content'     => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/PasswordRequest']
                    ],
                    'application/xml'  => [
                        'schema' => ['$ref' => '#/components/schemas/PasswordRequest']
                    ],
                ],
            ]
        ];

        return $requests;
    }

    protected function getApiDocResponses()
    {
        $requests = [
            'PasswordResponse' => [
                'description' => 'Response',
                'content'     => [
                    'application/json' => [
                        'schema' => ['$ref' => '#/components/schemas/PasswordResponse']
                    ],
                    'application/xml'  => [
                        'schema' => ['$ref' => '#/components/schemas/PasswordResponse']
                    ],
                ],
            ]
        ];

        return $requests;
    }

    /**
     * {@inheritdoc}
     */
    protected function getApiDocSchemas()
    {
        $models = [
            'PasswordRequest'  => [
                'type'       => 'object',
                'properties' => [
                    'old_password' => [
                        'type'        => 'string',
                        'description' => 'Old password to validate change during a session.',
                    ],
                    'new_password' => [
                        'type'        => 'string',
                        'description' => 'New password to be set.',
                    ],
                    'email'        => [
                        'type'        => 'string',
                        'description' => 'User\'s email to be used with code to validate email confirmation.',
                    ],
                    'code'         => [
                        'type'        => 'string',
                        'description' => 'Code required with new_password when using email confirmation.',
                    ],
                ],
            ],
            'PasswordResponse' => [
                'type'       => 'object',
                'properties' => [
                    'security_question' => [
                        'type'        => 'string',
                        'description' => 'User\'s security question, returned on reset request when no email confirmation required.',
                    ],
                    'success'           => [
                        'type'        => 'boolean',
                        'description' => 'True if password updated or reset request granted via email confirmation.',
                    ],
                ],
            ],
        ];

        return $models;
    }
}