<?php

namespace DreamFactory\Core\System\Components;

use Composer\InstalledVersions;
use DreamFactory\Core\Enums\LicenseLevel;
use DreamFactory\Core\Models\Service;
use DreamFactory\Core\System\Models\ServerSetting;
use DreamFactory\Core\Utility\Environment;
use DreamFactory\Core\Utility\Session;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use ServiceManager;

/**
 * Whether this server is set up as it should be: its packages, its app key, its address and its mail (`setup` of
 * system/health). Everything is read here on the server; nothing is asked from outside.
 *
 * A check has `ok` true, false or null (not known). The commands that help with a failed one are for the kind of
 * installation this is, and only for administrators without restrictions, as are the names of APIs.
 */
class SetupChecks
{
    const NAMES = ['packages', 'app_key', 'address', 'mail'];

    /** Kinds of installation: see place(). */
    const DOCKER = 'docker';
    const WINDOWS = 'windows';
    const SERVER = 'server';

    /** Stands in a command for the name of the container, when the server does not know it. */
    const CONTAINER = '{container}';

    /** Row of server_settings: which app key somebody said is saved, when, and who. See ServerSetting::ALLOWED. */
    const KEY_SAVED = 'app_key:saved';

    /** Most rows with stored passwords that are looked at, per table. */
    const MAX_ROWS = 500;

    /** Most names in an answer. */
    const MAX_NAMES = 20;

    /** How a value that Laravel encrypted begins: {"iv":" in base64. */
    const ENCRYPTED = '#eyJpdiI6[A-Za-z0-9+/]+={0,2}#';

    /** @return array<int, array> */
    public static function run(): array
    {
        $open = Session::isSysAdmin();
        $checks = [];
        foreach (static::NAMES as $name) {
            $start = hrtime(true);
            try {
                $result = static::{static::method($name)}();
            } catch (\Throwable $e) {
                Log::warning("Setup check of the $name failed: " . $e->getMessage());
                $result = [null, 'not_checked', 'Could not be checked. The reason is in the application log.', []];
            }
            [$ok, $code, $detail, $params] = $result;
            $checks[] = [
                'name'   => $name,
                'ok'     => $ok,
                'code'   => $code,
                'detail' => $detail,
                'params' => (object)($open ? $params : array_filter($params, 'is_scalar')),
                'fix'    => $open && $ok !== true ? static::fix($name, $code, $params) : null,
                'ms'     => round((hrtime(true) - $start) / 1e6, 1),
            ];
        }

        return $checks;
    }

    protected static function method(string $name): string
    {
        return $name === 'app_key' ? 'appKey' : $name;
    }

    /**
     * APIs whose connector is gone, packages that are not those of composer.lock, and a licence key without any package
     * that comes with a licence.
     *
     * @return array{bool|null, string, string, array} ok (null: not known), code, detail, params
     */
    protected static function packages(): array
    {
        $level = strtolower((string)Environment::getLicenseLevel());
        $params = ['level' => $level];

        $gone = static::withoutConnector();
        if ($gone) {
            $types = array_values(array_unique(array_column($gone, 'type')));

            return [false, 'connector_missing', count($gone) === 1
                ? '1 API has no connector on this server any more.'
                : count($gone) . ' APIs have no connector on this server any more.',
                $params + ['count' => count($gone), 'types' => array_slice($types, 0, static::MAX_NAMES),
                    'apis' => array_slice($gone, 0, static::MAX_NAMES)]];
        }

        $different = static::notAsLocked();
        if ($different) {
            return [false, 'not_as_locked', count($different) === 1
                ? '1 package is not the one that belongs to this version.'
                : count($different) . ' packages are not those that belong to this version.',
                $params + ['count' => count($different), 'packages' => array_slice($different, 0, static::MAX_NAMES)]];
        }

        $free = $level === strtolower(LicenseLevel::OPEN_SOURCE);
        if ($free && static::hasLicenceKey()) {
            return [false, 'only_free', 'A licence key is set, but no package that comes with a licence is installed.', $params];
        }
        if ($different === null) {
            return [null, 'not_checked', 'The list of packages that belong to this version is not here.', $params];
        }

        return [true, 'complete', 'All packages of this version are installed.', $params];
    }

    /** @return list<array{id: int, name: string, label: string, type: string}> services of a type nothing here offers */
    protected static function withoutConnector(): array
    {
        $known = array_flip(ServiceManager::getServiceTypeNames());

        return DB::table('service')->orderBy('id')->get(['id', 'name', 'label', 'type'])
            ->reject(static fn($service) => isset($known[$service->type]))
            ->map(static fn($service) => ['id' => (int)$service->id, 'name' => (string)$service->name,
                'label' => (string)($service->label ?: $service->name), 'type' => (string)$service->type])
            ->values()->all();
    }

    /** @return string[]|null packages composer.lock names that are missing or of another version; null without the file */
    protected static function notAsLocked(): ?array
    {
        $file = static::lockFile();
        $lock = is_readable($file) ? json_decode((string)file_get_contents($file), true) : null;
        if (!is_array($lock['packages'] ?? null)) {
            return null;
        }
        $different = [];
        foreach ($lock['packages'] as $package) {
            $name = (string)($package['name'] ?? '');
            $wanted = $package['source']['reference'] ?? $package['dist']['reference'] ?? null;
            $is = InstalledVersions::isInstalled($name) ? InstalledVersions::getReference($name) : false;
            // a linked package has no reference, or another one than the lock file on purpose
            if ($is === false || ($wanted !== null && $is !== null && $is !== $wanted)) {
                $different[] = $name;
            }
        }

        return $different;
    }

    protected static function lockFile(): string
    {
        return base_path('composer.lock');
    }

    protected static function hasLicenceKey(): bool
    {
        return !in_array(strtolower(trim((string)(config('app.license_key') ?: env('DF_LICENSE_KEY')))), ['', 'unknown', 'false', 'null'], true);
    }

    /**
     * Whether the passwords stored with the APIs can be read with the app key, and whether somebody said that the key
     * is saved outside this server. The key itself is in no answer.
     */
    protected static function appKey(): array
    {
        [$readable, $unreadable] = static::storedSecrets();
        if ($unreadable) {
            $count = count($unreadable);

            return [false, 'changed', 'The app key is not the one ' . ($count === 1
                    ? 'the password of 1 API was stored with.' : "the passwords of $count APIs were stored with."),
                ['count' => $count, 'readable' => $readable, 'apis' => array_slice($unreadable, 0, static::MAX_NAMES)]];
        }
        $saved = static::savedKey();
        $params = $saved ? ['saved_at' => $saved['at']] : [];
        if (!$saved) {
            return [false, 'not_saved', 'Nobody has confirmed yet that the app key is saved outside this server.', $params];
        }

        return $saved['same']
            ? [true, 'saved', 'Fits what is stored, and is saved outside this server.', $params]
            : [false, 'saved_other', 'Another app key was saved than the one in use.', $params];
    }

    /**
     * @return array{0: int, 1: list<array{id: int, name: string, label: string}>} how many APIs have passwords that
     *         can be read, and those with one that cannot
     */
    protected static function storedSecrets(): array
    {
        $services = DB::table('service')->orderBy('id')->get(['id', 'name', 'label', 'type'])->keyBy('id');
        $tables = [];
        foreach ($services->pluck('type')->unique() as $type) {
            $handler = ServiceManager::getServiceType($type)?->getConfigHandler();
            if (is_string($handler) && is_subclass_of($handler, \Illuminate\Database\Eloquent\Model::class)) {
                $tables[(new $handler)->getTable()] = true;
            }
        }
        $seen = [];
        foreach (array_keys($tables) as $table) {
            if (!Schema::hasColumn($table, 'service_id')) {
                continue;
            }
            foreach (DB::table($table)->orderBy('service_id')->limit(static::MAX_ROWS)->get() as $row) {
                foreach ((array)$row as $value) {
                    if (!is_string($value) || !preg_match_all(static::ENCRYPTED, str_replace('\/', '/', $value), $found)) {
                        continue;
                    }
                    foreach ($found[0] as $secret) {
                        $fits = static::canRead($secret);
                        $id = (int)$row->service_id;
                        $seen[$id] = $fits === null ? ($seen[$id] ?? null) : $fits && ($seen[$id] ?? true);
                    }
                }
            }
        }
        $unreadable = $services->only(array_keys(array_filter($seen, static fn($fits) => $fits === false)))
            ->map(static fn($service) => ['id' => (int)$service->id, 'name' => (string)$service->name,
                'label' => (string)($service->label ?: $service->name)])->values()->all();

        return [count(array_filter($seen)), $unreadable];
    }

    /** Null for text that only looks like an encrypted value. */
    private static function canRead(#[\SensitiveParameter] string $secret): ?bool
    {
        $parts = json_decode((string)base64_decode($secret, true), true);
        if (!is_array($parts) || !isset($parts['iv'], $parts['value'], $parts['mac'])) {
            return null;
        }
        try {
            Crypt::decryptString($secret);

            return true;
        } catch (DecryptException $e) {
            return false;
        }
    }

    /** Somebody has the key of now in a safe place. */
    public static function confirmKeySaved(): void
    {
        $value = json_encode(['key' => static::keyMark(), 'at' => now()->getTimestamp(), 'by' => Session::getCurrentUserId()]);
        DB::table(ServerSetting::TABLE)->upsert([['name' => static::KEY_SAVED, 'value' => $value]], ['name'], ['value']);
    }

    /** @return array{same: bool, at: string}|null */
    protected static function savedKey(): ?array
    {
        if (!Schema::hasTable(ServerSetting::TABLE)) {
            return null;
        }
        $kept = json_decode((string)DB::table(ServerSetting::TABLE)->where('name', static::KEY_SAVED)->value('value'), true);
        if (!is_array($kept) || !is_string($kept['key'] ?? null)) {
            return null;
        }

        return ['same' => hash_equals($kept['key'], static::keyMark()), 'at' => gmdate('Y-m-d H:i:s', (int)($kept['at'] ?? 0))];
    }

    /** Tells one app key from another and says nothing about it. */
    private static function keyMark(): string
    {
        return substr(hash_hmac('sha256', 'dreamfactory app key saved', (string)config('app.key')), 0, 32);
    }

    /** Whether the administrator, and so everybody else, comes here through https. */
    protected static function address(): array
    {
        $request = request();
        if (!$request->getHost()) {
            return [null, 'not_checked', 'Not known without a call.', []];
        }
        // a proxy in front of the server ends https and says so; only an administrator asks here
        $forwarded = strtolower(trim(explode(',', (string)$request->header('X-Forwarded-Proto'))[0]));
        if ($request->isSecure() || $forwarded === 'https') {
            return [true, 'https', 'Reached through https.', []];
        }
        $host = strtolower($request->getHost());
        $origin = ServerPlace::origin();
        if (preg_match('/^(localhost|127(\.\d+){3}|\[?::1\]?)$/', $host)) {
            return match (true) {
                $origin === null => [true, 'local', 'Used on this computer only.', []],
                str_starts_with($origin, 'https://') => [true, 'https', 'Its address for others begins with https.', []],
                default => [false, 'http', 'Its address for others begins with http: keys and passwords travel readable.',
                    ['host' => (string)parse_url($origin, PHP_URL_HOST)]],
            };
        }

        return [false, 'http', 'Reached through http: keys and passwords travel readable.', ['host' => $host]];
    }

    /** Whether e-mails can be sent, those for a forgotten password included. */
    protected static function mail(): array
    {
        $status = Post::status();
        if (!$status['ready'] && static::mailUnreadable()) {
            return [null, 'not_checked', 'Not known: the app key does not fit the stored password.', []];
        }
        if (!$status['ready']) {
            return $status['reason'] === Post::NO_SENDER
                ? [false, 'no_sender', $status['reason'], ['service_id' => $status['service_id']]]
                : [false, 'not_set_up', $status['reason'], []];
        }
        $reset = Post::forPasswords();

        return $reset['administrators']
            ? [true, 'ready', 'E-mail is set up.', ['service_id' => $status['service_id']]]
            : [false, 'not_for_passwords', 'E-mail is set up, but not for forgotten passwords of administrators.',
                ['service_id' => $status['service_id']]];
    }

    /** An e-mail service has a password that was stored with another app key, which is a matter of the app key. */
    private static function mailUnreadable(): bool
    {
        $ids = array_column(static::storedSecrets()[1], 'id');

        return $ids && DB::table('service')->whereIn('id', $ids)->where('is_active', true)->where('type', 'like', '%_email')->exists();
    }

    /**
     * What to do about a check that is not green: commands to run on the server, in order, or a page of the interface.
     *
     * @return array{kind: string, installation?: string, commands?: list<array{do: string, command: string}>,
     *         fill?: string[], confirm?: string, page?: string, service_id?: int|null}|null
     */
    protected static function fix(string $name, string $code, array $params): ?array
    {
        if ($code === 'not_checked') {
            return null;
        }
        if ($name === 'mail') {
            return ['kind' => 'page', 'page' => $code === 'not_for_passwords' ? 'system_service' : 'email_service',
                'service_id' => $params['service_id'] ?? null];
        }
        $commands = match ($name) {
            'packages' => static::packageCommands(),
            'app_key'  => static::keyCommands($code),
            'address'  => static::addressCommands((string)($params['host'] ?? '')),
            default    => [],
        };
        $all = implode(' ', array_column($commands, 'command'));
        preg_match_all('/{(\w+)}/', $all, $open);

        return ['kind' => 'commands', 'installation' => static::place(), 'commands' => $commands,
            'fill' => array_values(array_unique($open[1]))]
            + (in_array($code, ['not_saved', 'saved_other'], true) ? ['confirm' => 'app_key_saved'] : []);
    }

    /** `do` is a word that does not change, for the sentence beside the command. */
    private static function packageCommands(): array
    {
        $path = base_path();
        $commands = static::place() === static::DOCKER
            ? [
                ['do' => 'copy_licence_files', 'command' => 'docker cp composer.json ' . static::container() . ":$path/composer.json"],
                ['do' => 'copy_licence_files', 'command' => 'docker cp composer.lock ' . static::container() . ":$path/composer.lock"],
            ]
            : [['do' => 'copy_licence_files', 'command' => "cp composer.json composer.lock \"$path/\""]];

        return [...$commands,
            ['do' => 'install_packages', 'command' => static::here('composer install --no-dev --ignore-platform-reqs')],
            ['do' => 'update_database', 'command' => static::here('php artisan migrate --seed --force')],
            ['do' => 'clear_cache', 'command' => static::here('php artisan cache:clear')],
        ];
    }

    private static function keyCommands(string $code): array
    {
        $show = static::place() === static::WINDOWS ? 'findstr /B APP_KEY= .env' : "grep '^APP_KEY=' .env";
        if ($code !== 'changed') {
            return [['do' => 'show_key', 'command' => static::here($show)]];
        }
        $put = static::place() === static::WINDOWS ? 'notepad .env' : "sed -i 's|^APP_KEY=.*|APP_KEY={former_key}|' .env";

        return [
            ['do' => 'put_back_key', 'command' => static::here($put)],
            ['do' => 'clear_config', 'command' => static::here('php artisan config:clear')],
        ];
    }

    private static function addressCommands(string $host): array
    {
        // only a name can have a certificate that browsers know
        $name = $host !== '' && !filter_var(trim($host, '[]'), FILTER_VALIDATE_IP) && str_contains($host, '.') ? $host : '{address}';

        return match (static::place()) {
            static::SERVER => [['do' => 'get_certificate', 'command' => "sudo certbot --nginx -d $name"]],
            default        => [['do' => 'https_in_front', 'command' => "caddy reverse-proxy --from $name --to 127.0.0.1:{port}"]],
        };
    }

    /** What kind of installation this is, for the commands. */
    public static function place(): string
    {
        $given = strtolower((string)env('DF_INSTALL', ''));

        return match (true) {
            str_contains($given, 'docker') || is_file('/.dockerenv') => static::DOCKER,
            str_contains($given, 'windows') || PHP_OS_FAMILY === 'Windows' => static::WINDOWS,
            default => static::SERVER,
        };
    }

    /** A command that runs in the folder of DreamFactory, wherever it is typed. */
    public static function here(string $command, bool $asks = false): string
    {
        return static::place() === static::DOCKER
            ? 'docker exec ' . ($asks ? '-it ' : '') . '-w ' . base_path() . ' ' . static::container() . " $command"
            : 'cd "' . base_path() . "\" && $command";
    }

    /** A command that may use pipes and changes the system itself. It must have no single quote. */
    public static function asRoot(string $command): string
    {
        return (static::place() === static::DOCKER ? 'docker exec -u root ' . static::container() : 'sudo') . " sh -c '$command'";
    }

    /** Docker names a computer after its container, as long as nobody gave it another name. */
    public static function container(): string
    {
        $host = (string)gethostname();

        return preg_match('/^[0-9a-f]{12}$/D', $host) ? $host : static::CONTAINER;
    }
}
