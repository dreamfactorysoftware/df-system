<?php

namespace DreamFactory\Core\System\Components;

use DreamFactory\Core\Models\Service;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use ServiceManager;

/**
 * E-mail about keys, questions and answers, sent through an email service of this server (df-email): the one that
 * sends password e-mails, else the first one that is set up.
 *
 * Nothing here is needed to work with rules: without mail the interface offers the text or the link to copy.
 */
class Post
{
    public const NOT_SET_UP = 'E-mail is not set up on this server. Add an email service such as SMTP.';
    public const NO_SENDER = 'The email service has no sender address. Set from_email in its parameters.';

    /** Of state(). */
    public const READY = 'ready';
    public const NO_SERVICE = 'not_set_up';
    public const NO_ADDRESS = 'no_address';

    /** Types that can send, in order of preference; others need a type that df-email does not support any more. */
    private const TYPES = ['smtp_email', 'mailgun_email', 'local_email'];

    private const TIMEOUT = 10;

    /** Codes a mail server refuses an address with. */
    private const REFUSED = [501, 550, 551, 552, 553, 554];

    /** Laravel's value when nobody set MAIL_FROM_ADDRESS. */
    private const EXAMPLE_SENDER = 'hello@example.com';

    /**
     * Whether a message with a link can be sent: ready, not_set_up (no email service that can send) or no_address
     * (nobody entered the address of this server, so a link would lead nowhere).
     */
    public static function state(): string
    {
        return match (true) {
            !static::status()['ready']     => self::NO_SERVICE,
            ServerPlace::origin() === null => self::NO_ADDRESS,
            default                        => self::READY,
        };
    }

    /** @return array{ready: bool, service_id: ?int, service: ?string, from: ?string, reason: ?string} */
    public static function status(): array
    {
        $none = ['ready' => false, 'service_id' => null, 'service' => null, 'from' => null];
        try {
            $service = static::service();
            if ($service === null) {
                return $none + ['reason' => self::NOT_SET_UP];
            }
            [$from] = static::sender($service);
            $reason = $from === null ? self::NO_SENDER : null;

            return ['ready' => $reason === null, 'service_id' => (int) $service->id, 'service' => $service->name,
                'from' => $from, 'reason' => $reason];
        } catch (\Throwable $e) {
            Log::warning('[df-system] mail settings not read: ' . get_class($e));

            return $none + ['reason' => self::NOT_SET_UP];
        }
    }

    /**
     * Whether the e-mail with a code for a forgotten password can be sent. It goes through the email service chosen for
     * it and no other, one for administrators and one for all other people.
     *
     * @return array{administrators: bool, users: bool}
     */
    public static function forPasswords(): array
    {
        $ready = static function (string $table): bool {
            try {
                $id = Schema::hasTable($table) ? DB::table($table)->value('password_email_service_id') : null;
                $service = $id ? Service::whereKey((int) $id)->where('is_active', true)->first() : null;

                return $service !== null && static::canSend($service);
            } catch (\Throwable $e) {
                Log::warning('[df-system] mail for passwords not read: ' . get_class($e));

                return false;
            }
        };

        return ['administrators' => $ready('system_config'), 'users' => $ready('user_config')];
    }

    /** A type this class does not know is one of an add-on; whoever chose it knows that it sends. */
    private static function canSend(Service $service): bool
    {
        return !in_array($service->type, self::TYPES, true)
            || static::isSetUp((string) $service->type, (array) $service->config);
    }

    /**
     * The email service in use and the mail server that one sends to. host and port are null where the
     * service has none: a sendmail program, or the API of Mailgun.
     *
     * @return array{service_id: int, service: string, label: ?string, type: string, host: ?string, port: ?int}|null
     */
    public static function route(): ?array
    {
        try {
            $service = static::service();
        } catch (\Throwable $e) {
            return null;
        }

        return $service === null ? null : static::routeOf($service);
    }

    protected static function routeOf(Service $service): array
    {
        $settings = (array) $service->config;
        [$host, $port] = match (true) {
            $service->type === 'smtp_email' => [$settings['host'] ?? null, $settings['port'] ?? null],
            $service->type === 'local_email' && empty($settings['command']) && config('mail.driver') === 'smtp'
                => [config('mail.host'), config('mail.port')],
            default => [null, null],
        };

        return [
            'service_id' => (int) $service->id,
            'service'    => (string) $service->name,
            'label'      => ((string) $service->label) ?: null,
            'type'       => (string) $service->type,
            'host'       => is_scalar($host) && (string) $host !== '' ? (string) $host : null,
            'port'       => is_numeric($port) ? (int) $port : null,
        ];
    }

    /**
     * The subject names the server, and so does the last line. Never put an API key into a message.
     *
     * @param string[] $to addresses, see isAddress()
     *
     * @return string[] recipients the mail server did not accept, when others did get the message
     * @throws \RuntimeException with a sentence for the administrator when nobody got it
     */
    public static function send(array $to, string $subject, #[\SensitiveParameter] string $text): array
    {
        $service = static::service();
        if ($service === null) {
            throw new \RuntimeException(self::NOT_SET_UP);
        }
        [$from, $name] = static::sender($service);
        if ($from === null) {
            throw new \RuntimeException(self::NO_SENDER);
        }

        $recipients = array_values(array_unique($to));
        $place = ServerPlace::name();
        if ($place !== null) {
            $text = rtrim($text) . "\n\nServer: $place";
        }
        $before = ini_set('default_socket_timeout', (string) self::TIMEOUT);
        try {
            $mailer = static::mailer((int) $service->id);
            // The email service fills {placeholders} and lookups in its texts. The message is
            // passed as data, so names in it are sent as they are.
            $send = fn (array $to) => $mailer->sendEmail([
                'to'            => $to,
                'from_email'    => $from,
                'from_name'     => $name,
                'subject'       => '{post_subject}',
                'post_text'     => $text,
                'post_subject'  => '[DreamFactory' . ($place === null ? '' : " $place") . '] ' . $subject,
            ], '{post_text}');
            try {
                $send($recipients);

                return [];
            } catch (\Throwable $e) {
                if (count($recipients) < 2 || !in_array($e->getCode(), self::REFUSED, true)) {
                    throw $e;
                }
            }
            // One address that is not accepted stops the message for all, so each gets its own.
            $refused = [];
            foreach ($recipients as $recipient) {
                try {
                    $send([$recipient]);
                } catch (\Throwable $e) {
                    $refused[] = $recipient;
                }
            }

            return count($refused) < count($recipients) ? $refused : throw $e;
        } catch (\Throwable $e) {
            Log::warning('[df-system] e-mail not sent: ' . get_class($e) . ' ' . $e->getCode());
            throw new \RuntimeException(static::explain($e, static::routeOf($service)));
        } finally {
            if ($before !== false) {
                ini_set('default_socket_timeout', $before);
            }
        }
    }

    public static function isAddress(mixed $value): bool
    {
        return is_string($value) && filter_var($value, FILTER_VALIDATE_EMAIL) !== false;
    }

    /** @return object the email service */
    protected static function mailer(int $id)
    {
        return ServiceManager::getServiceById($id) ?? throw new \RuntimeException('No email service.');
    }

    protected static function service(): ?Service
    {
        $services = Service::whereIn('type', self::TYPES)->where('is_active', true)->orderBy('id')->get()
            ->filter(fn (Service $s) => static::isSetUp((string) $s->type, (array) $s->config));

        return $services->firstWhere('id', static::passwordService())
            ?? $services->sortBy(fn (Service $s) => array_search($s->type, self::TYPES))->first();
    }

    protected static function isSetUp(string $type, array $config): bool
    {
        return match ($type) {
            'smtp_email'    => !empty($config['host']) && !empty($config['port']),
            'mailgun_email' => !empty($config['domain']) && !empty($config['key']),
            default         => static::localIsSetUp((string) ($config['command'] ?? '')),
        };
    }

    /** The "local" email service uses MAIL_* when MAIL_DRIVER is smtp, else a sendmail program. */
    private static function localIsSetUp(string $command): bool
    {
        if ($command === '' && config('mail.driver') === 'smtp') {
            return !empty(config('mail.host')) && !empty(config('mail.port'));
        }
        $command = trim($command) ?: trim((string) env('SENDMAIL_DEFAULT_COMMAND')) ?: '/usr/sbin/sendmail';
        $program = strtok($command, ' ');
        if (str_contains($program, '/')) {
            return is_executable($program);
        }
        foreach (explode(PATH_SEPARATOR, (string) getenv('PATH')) as $folder) {
            if ($folder !== '' && is_executable("$folder/$program")) {
                return true;
            }
        }

        return false;
    }

    /** The service chosen for password e-mails, of users or else of administrators. */
    private static function passwordService(): int
    {
        foreach (['user_config', 'system_config'] as $table) {
            if (Schema::hasTable($table)
                && $id = DB::table($table)->whereNotNull('password_email_service_id')->value('password_email_service_id')
            ) {
                return (int) $id;
            }
        }

        return 0;
    }

    /** @return array{0: ?string, 1: string} address and name */
    protected static function sender(Service $service): array
    {
        $settings = (array) $service->config;
        $given = array_column((array) ($settings['parameters'] ?? []), 'value', 'name');
        $laravel = (string) config('mail.from.address');
        $candidates = [
            $given['from_email'] ?? null,
            $laravel === self::EXAMPLE_SENDER ? null : $laravel,
            $settings['username'] ?? null,
        ];
        foreach ($candidates as $address) {
            if (static::isAddress($address)) {
                return [$address, (string) ($given['from_name'] ?? '') ?: 'DreamFactory'];
            }
        }
        // The sender of the e-mails this server sends already.
        $template = DB::table('email_template')->where('name', 'like', 'Password Reset%')->value('from_email');

        return [static::isAddress($template) ? $template : null, 'DreamFactory'];
    }

    /** @param array $route of routeOf() */
    private static function explain(\Throwable $e, array $route): string
    {
        $text = $e->getMessage();
        $service = "email service \"{$route['service']}\"";
        // "The mail server mail.example.org, port 587 (email service "company_mail"), could not be reached."
        $server = 'The mail server ' . ($route['host'] === null ? "of the $service"
            : $route['host'] . ($route['port'] === null ? '' : ", port {$route['port']}") . " ($service),");

        return match (true) {
            in_array($e->getCode(), [530, 534, 535], true), stripos($text, 'authenticat') !== false
                => "$server did not accept the user name or password of the email service.",
            stripos($text, 'Connection could not be established') !== false,
            stripos($text, 'timed out') !== false
                => "$server could not be reached.",
            in_array($e->getCode(), self::REFUSED, true)
                => "$server did not accept the sender or a recipient.",
            default
                => "The $service could not send the message.",
        };
    }
}
