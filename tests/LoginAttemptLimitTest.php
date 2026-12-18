<?php

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\TooManyRequestsException;
use DreamFactory\Core\Models\User;
use DreamFactory\Core\System\Resources\UserPasswordResource;
use DreamFactory\Core\Utility\LoginAttemptLimiter;
use DreamFactory\Core\Utility\Session;
use Illuminate\Database\Eloquent\Model;

/**
 * Current password checks on password change and answers to the password reset question count against
 * the login attempt limits (df-core LoginAttemptLimiter): once a limit is reached, further attempts get 429
 * before the credential is checked.
 */
class LoginAttemptLimitTest extends \DreamFactory\Core\Testing\TestCase
{
    const PREFIX = 'lal_t_';
    const PASSWORD = 'OldPass#123-Limit';
    const NEW_PASSWORD = 'NewPass#456-Limit';

    public function setUp(): void
    {
        parent::setUp();
        $this->cleanup();
        // A client address of its own, so counters of other tests do not interfere.
        $this->app['request']->server->set('REMOTE_ADDR', '198.51.100.' . random_int(1, 254));
    }

    public function tearDown(): void
    {
        $this->cleanup();
        // Release the system database service while the application is still up; its destructor
        // closes its connection through the application.
        $this->app['df.service']->purge('db');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function cleanup()
    {
        User::where('email', 'like', static::PREFIX . '%')->delete();
    }

    protected function makeUser($name, array $extra = [])
    {
        return Model::unguarded(function () use ($name, $extra) {
            return User::create(array_merge([
                'name'      => $name,
                'email'     => static::PREFIX . $name . '@limit.test',
                'password'  => static::PASSWORD,
                'is_active' => true,
            ], $extra));
        });
    }

    protected function changePassword(User $user, $old)
    {
        $method = new ReflectionMethod(UserPasswordResource::class, 'changePassword');

        return $method->invoke(null, $user, $old, static::NEW_PASSWORD, false);
    }

    protected function answer($email, $answer)
    {
        $method = new ReflectionMethod(UserPasswordResource::class, 'changePasswordBySecurityAnswer');

        return $method->invoke(null, $email, $answer, static::NEW_PASSWORD, false);
    }

    protected function failureOf($class, callable $call, $message = null)
    {
        try {
            $call();
        } catch (\Exception $e) {
            $this->assertInstanceOf($class, $e, get_class($e) . ': ' . $e->getMessage());
            if ($message) {
                $this->assertSame($message, $e->getMessage());
            }

            return $e;
        }
        $this->fail('expected ' . $class);
    }

    public function testWrongCurrentPasswordIsLimited()
    {
        $alice = $this->makeUser('alice');
        $bob = $this->makeUser('bob');

        for ($i = 0; $i < 5; $i++) {
            $this->failureOf(BadRequestException::class, function () use ($alice, $i) {
                $this->changePassword($alice, 'wrong-' . $i);
            }, 'The password supplied does not match.');
        }

        $e = $this->failureOf(TooManyRequestsException::class, function () use ($alice) {
            $this->changePassword($alice, static::PASSWORD);
        });
        $this->assertSame(429, $e->getStatusCode());
        $this->assertArrayHasKey('Retry-After', $e->getHeaders());
        $this->assertTrue(\Hash::check(static::PASSWORD, User::find($alice->id)->password), 'password unchanged');

        // Other accounts are not affected.
        $this->assertSame(['success' => true], $this->changePassword($bob, static::PASSWORD));
        $this->assertTrue(\Hash::check(static::NEW_PASSWORD, User::find($bob->id)->password));
    }

    public function testCorrectCurrentPasswordIsNotLimited()
    {
        $alice = $this->makeUser('alice');
        for ($i = 0; $i < 4; $i++) {
            $this->failureOf(BadRequestException::class, function () use ($alice) {
                $this->changePassword($alice, 'wrong');
            });
        }
        $this->assertSame(['success' => true], $this->changePassword($alice, static::PASSWORD));
    }

    public function testWrongResetAnswersCountPerClientAddress()
    {
        $carol = $this->makeUser('carol', ['security_question' => 'Q?', 'security_answer' => 'blue']);

        // One wrong answer each for as many accounts as the client address limit; no account limit is reached.
        for ($i = 0; $i < LoginAttemptLimiter::maxAttemptsPerIp(); $i++) {
            $this->failureOf(BadRequestException::class, function () use ($i) {
                $this->answer(static::PREFIX . "nobody$i@limit.test", 'red');
            }, 'The answer supplied does not match.');
        }

        // The client address has reached its limit: refused before the answer is checked.
        $this->failureOf(TooManyRequestsException::class, function () use ($carol) {
            $this->answer($carol->email, 'blue');
        });
        $this->assertTrue(\Hash::check(static::PASSWORD, User::find($carol->id)->password), 'password unchanged');

        // From another client address the right answer works.
        $this->app['request']->server->set('REMOTE_ADDR', '192.0.2.' . random_int(1, 254));
        $this->assertSame(['success' => true], $this->answer($carol->email, 'blue'));
    }

    public function testCurrentPasswordMustBeText()
    {
        $alice = $this->makeUser('alice');
        for ($i = 0; $i < 10; $i++) {
            $this->failureOf(BadRequestException::class, function () use ($alice) {
                $this->changePassword($alice, [static::PASSWORD]);
            }, 'Invalid value for old_password.');
        }
        // Refused values are not counted.
        $this->assertSame(['success' => true], $this->changePassword($alice, static::PASSWORD));
    }

    public function testWrongCurrentPasswordCountsForTheLogins()
    {
        $alice = $this->makeUser('alice');
        for ($i = 0; $i < 5; $i++) {
            $this->failureOf(BadRequestException::class, function () use ($alice) {
                $this->changePassword($alice, 'wrong');
            });
        }

        // The user login of the same account from the same client is limited too.
        $this->failureOf(TooManyRequestsException::class, function () use ($alice) {
            \DreamFactory\Core\Utility\Session::authenticate(
                ['email' => $alice->email, 'password' => static::PASSWORD, 'is_sys_admin' => false],
                false,
                false
            );
        });
    }

    public function testWrongResetAnswersAreLimitedPerAccountAcrossNameVariants()
    {
        $dave = $this->makeUser('dave', ['security_question' => 'Q?', 'security_answer' => 'blue']);
        $variants = [
            $dave->email,
            strtoupper($dave->email),
            str_replace('dave', "d\u{00E1}ve", $dave->email),
            str_replace('dave', "da\u{0301}ve", $dave->email),
            str_replace('dave', "da\u{200B}ve", $dave->email),
        ];

        // The password reset answer limit counts every variant of the name as the same account.
        $key = new ReflectionMethod(UserPasswordResource::class, 'securityAnswerThrottleKey');
        foreach ($variants as $variant) {
            $this->assertSame($key->invoke(null, $dave->email), $key->invoke(null, $variant), $variant);
        }
        $this->assertNotSame($key->invoke(null, $dave->email), $key->invoke(null, 'other@limit.test'));

        foreach ($variants as $variant) {
            $this->failureOf(BadRequestException::class, function () use ($variant) {
                $this->answer($variant, 'red');
            }, 'The answer supplied does not match.');
        }

        // Refused before the answer is checked, whichever variant is used.
        foreach ([$dave->email, str_replace('dave', "d\u{00C0}VE", $dave->email)] as $variant) {
            $e = $this->failureOf(TooManyRequestsException::class, function () use ($variant) {
                $this->answer($variant, 'blue');
            });
            $this->assertArrayHasKey('Retry-After', $e->getHeaders());
        }
        $this->assertTrue(\Hash::check(static::PASSWORD, User::find($dave->id)->password), 'password unchanged');

        // Other accounts are not affected.
        $erin = $this->makeUser('erin', ['security_question' => 'Q?', 'security_answer' => 'green']);
        $this->assertSame(['success' => true], $this->answer($erin->email, 'green'));
    }

    public function testWrongResetAnswersDoNotLimitTheLogins()
    {
        $frank = $this->makeUser('frank', ['security_question' => 'Q?', 'security_answer' => 'blue']);
        for ($i = 0; $i < 5; $i++) {
            $this->failureOf(BadRequestException::class, function () use ($frank) {
                $this->answer($frank->email, 'red');
            });
        }
        $this->failureOf(TooManyRequestsException::class, function () use ($frank) {
            $this->answer($frank->email, 'blue');
        });

        $this->assertTrue(Session::authenticate(
            ['email' => $frank->email, 'password' => static::PASSWORD, 'is_sys_admin' => false],
            false,
            false
        ));
    }

    public function testResetNameAndAnswerMustBeText()
    {
        $gina = $this->makeUser('gina', ['security_question' => 'Q?', 'security_answer' => 'blue']);
        for ($i = 0; $i < 10; $i++) {
            $this->failureOf(BadRequestException::class, function () use ($gina) {
                $this->answer([$gina->email], 'red');
            }, 'Invalid value for email.');
            $this->failureOf(BadRequestException::class, function () use ($gina) {
                $this->answer($gina->email, ['red']);
            }, 'Invalid value for answer.');
        }
        // Refused values are not counted.
        $this->assertSame(['success' => true], $this->answer($gina->email, 'blue'));
    }
}
