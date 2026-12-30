<?php

namespace DreamFactory\Core\System\Commands;

use DreamFactory\Core\Exceptions\BadRequestException;
use DreamFactory\Core\Exceptions\ForbiddenException;
use DreamFactory\Core\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Gives an account a new password, for a server that cannot send the e-mail for it. Whoever can run it has the server
 * already. The password is asked for and never an argument, so that it is in no history and no list of processes.
 */
class ResetPassword extends Command
{
    protected $signature = 'df:reset-password {account? : E-mail address or user name; asked for when it is left out}';

    protected $description = 'Give an administrator or user a new password';

    /**
     * Whether it can change the password of an administrator. An add-on that guards administrators has a list of the
     * commands that may.
     */
    public static function forAdministrators(): bool
    {
        $list = 'DreamFactory\\Core\\Compliance\\Models\\AdminUser::OPERATOR_COMMANDS';

        return !defined($list) || in_array('df:reset-password', constant($list), true);
    }

    public function handle(): int
    {
        if (!$this->input->isInteractive()) {
            $this->error('The new password is asked for. Run this in a terminal; with Docker: docker exec -it.');

            return self::FAILURE;
        }
        $account = trim((string)($this->argument('account') ?? $this->ask('E-mail address or user name')));
        $user = $account === '' ? null : (User::whereEmail($account)->first() ?? User::whereUsername($account)->first());
        if ($user === null) {
            $this->error('No account has this e-mail address or user name.');

            return self::FAILURE;
        }
        if (!empty($user->adldap) || !empty($user->oauth_provider) || !empty($user->saml)) {
            $this->error('This account signs in through another service. Its password is changed there.');

            return self::FAILURE;
        }

        $password = (string)$this->secret('New password (at least 16 characters)');
        try {
            User::validatePassword($password);
        } catch (BadRequestException $e) {
            $this->error('The password must have at least 16 characters. Nothing was changed.');

            return self::FAILURE;
        }
        if ($password !== (string)$this->secret('The same password again')) {
            $this->error('The two passwords are not the same. Nothing was changed.');

            return self::FAILURE;
        }

        $user->password = $password;
        $user->confirm_code = null;
        try {
            $user->save();
        } catch (ForbiddenException $e) {
            $this->error($e->getMessage() . ' Nothing was changed.');

            return self::FAILURE;
        }
        Log::warning('The password of user id ' . $user->getKey() . ' was changed with df:reset-password.');

        $this->info("$account has a new password.");
        if (!$user->is_active) {
            $this->warn('The account is switched off and cannot sign in until an administrator switches it on.');
        }

        return self::SUCCESS;
    }
}
