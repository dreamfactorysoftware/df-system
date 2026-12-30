<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Support\Str;

/**
 * Which kinds of API need an extension of PHP that is not loaded here, and how it is installed.
 *
 * Only what PHP itself has to have. That a program of the database's maker is missing as well, such as the ODBC driver
 * of SAP HANA, shows when a connection is tried.
 */
class Drivers
{
    /** Extension of PHP => kinds of API that cannot connect without it. Kinds that are not here need none. */
    const NEEDED = [
        'pdo_mysql'     => ['mysql', 'mariadb', 'memsql'],
        'pdo_pgsql'     => ['pgsql', 'alloydb', 'aws_redshift_db'],
        'pdo_sqlite'    => ['sqlite'],
        'pdo_sqlsrv'    => ['sqlsrv'],
        'oci8'          => ['oracle'],
        'pdo_ibm'       => ['ibmdb2'],
        'pdo_informix'  => ['informix'],
        'pdo_firebird'  => ['firebird'],
        'pdo_dblib'     => ['sqlanywhere'],
        'pdo_snowflake' => ['snowflake'],
        'odbc'          => ['hana', 'dremio', 'databricks', 'trino', 'apache_hive'],
        'mongodb'       => ['mongodb'],
        'cassandra'     => ['cassandra'],
        'ldap'          => ['ldap', 'adldap'],
    ];

    /** The ones that do as well. */
    const INSTEAD = ['pdo_sqlsrv' => 'pdo_dblib'];

    /** Package of the operating system: Debian and Ubuntu (after php8.5-), Red Hat and Fedora (after php-). */
    const PACKAGES = [
        'pdo_mysql'    => ['mysql', 'mysqlnd'],
        'pdo_pgsql'    => ['pgsql', 'pgsql'],
        'pdo_sqlite'   => ['sqlite3', 'pdo'],
        'pdo_firebird' => ['interbase', 'pdo-firebird'],
        'pdo_dblib'    => ['sybase', 'pdo-dblib'],
        'odbc'         => ['odbc', 'odbc'],
        'ldap'         => ['ldap', 'ldap'],
    ];

    const ORACLE_CLIENT = 'https://www.oracle.com/database/technologies/instant-client/linux-x86-64-downloads.html';
    const SQLSRV_CLIENT = 'https://learn.microsoft.com/sql/connect/odbc/linux-mac/installing-the-microsoft-odbc-driver-for-sql-server';

    /**
     * What a kind of API lacks on this server.
     *
     * @return array{loaded: bool, needs: string}|null null for a kind that needs no extension, or that is not known here
     */
    public static function of(string $type): ?array
    {
        foreach (static::NEEDED as $extension => $types) {
            if (in_array($type, $types, true)) {
                $loaded = static::loaded($extension)
                    || (isset(static::INSTEAD[$extension]) && static::loaded(static::INSTEAD[$extension]));

                return ['loaded' => $loaded, 'needs' => $extension];
            }
        }

        return null;
    }

    protected static function loaded(string $extension): bool
    {
        return extension_loaded($extension);
    }

    /**
     * How to install an extension: steps in order, each a command or an address with a file to fetch first. Without
     * steps, the maker of the database describes it.
     *
     * @return array{kind: string, installation: string, commands: list<array>, fill: string[], until_rebuild: bool}
     */
    public static function fix(string $extension): array
    {
        $steps = static::steps($extension);
        preg_match_all('/{(\w+)}/', implode(' ', array_column($steps, 'command')), $open);

        return [
            'kind'          => 'commands',
            'installation'  => SetupChecks::place(),
            'commands'      => $steps,
            'fill'          => array_values(array_unique($open[1])),
            // a container that is made anew comes without it
            'until_rebuild' => SetupChecks::place() === SetupChecks::DOCKER,
        ];
    }

    private static function steps(string $extension): array
    {
        $manager = static::packageManager();
        if ($manager === null) {
            return [];
        }
        $php = PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION;
        $apt = $manager === 'apt';
        $install = static fn(string $packages) => $apt
            ? "apt-get update && apt-get install -y $packages"
            : "dnf install -y $packages";
        $package = static::PACKAGES[$extension] ?? null;
        if ($package) {
            return [
                ['do' => 'install_driver', 'command' => SetupChecks::asRoot($install($apt ? "php$php-$package[0]" : "php-$package[1]"))],
                static::restart($php),
            ];
        }

        $tools = $install(($apt ? "php$php-dev php-pear build-essential" : 'php-devel php-pear gcc make')
            . ($extension === 'pdo_sqlsrv' ? ($apt ? ' unixodbc-dev' : ' unixODBC-devel') : ''));
        // answers the question for a folder, or none
        $build = static fn(string $name, string $answer = '') => "printf \"$answer\\n\" | pecl install $name"
            . ($apt
                ? " && echo extension=$name.so > /etc/php/$php/mods-available/$name.ini && phpenmod $name"
                : " && echo extension=$name.so > /etc/php.d/40-$name.ini");
        $steps = match ($extension) {
            'mongodb' => [
                ['do' => 'install_tools', 'command' => SetupChecks::asRoot($tools)],
                ['do' => 'install_driver', 'command' => SetupChecks::asRoot($build('mongodb'))],
            ],
            'pdo_sqlsrv' => [
                ['do' => 'install_client', 'url' => static::SQLSRV_CLIENT],
                ['do' => 'install_tools', 'command' => SetupChecks::asRoot($tools)],
                ['do' => 'install_driver', 'command' => SetupChecks::asRoot($build('pdo_sqlsrv'))],
            ],
            'oci8' => [
                // the packages "basic" and "sdk", unpacked into one folder below /opt/oracle
                ['do' => 'install_client', 'url' => static::ORACLE_CLIENT],
                ['do' => 'install_tools', 'command' => SetupChecks::asRoot($tools)],
                ['do' => 'find_client', 'command' => SetupChecks::asRoot(
                    'echo /opt/oracle/{client_folder} > /etc/ld.so.conf.d/oracle-instantclient.conf && ldconfig')],
                ['do' => 'install_driver', 'command' => SetupChecks::asRoot(
                    $build('oci8', 'instantclient,/opt/oracle/{client_folder}'))],
            ],
            default => [],
        };

        return $steps ? [...$steps, static::restart($php)] : [];
    }

    private static function restart(string $php): array
    {
        $unit = match (true) {
            str_contains(PHP_SAPI, 'apache') => static::packageManager() === 'apt' ? 'apache2' : 'httpd',
            default => static::packageManager() === 'apt' ? "php$php-fpm" : 'php-fpm',
        };

        return ['do' => 'restart', 'command' => SetupChecks::place() === SetupChecks::DOCKER
            ? 'docker restart ' . SetupChecks::container()
            : "sudo systemctl restart $unit"];
    }

    protected static function packageManager(): ?string
    {
        return match (true) {
            is_file('/usr/bin/apt-get') => 'apt',
            is_file('/usr/bin/dnf')     => 'dnf',
            default                     => null,
        };
    }

    /**
     * The address databases see when this server connects to them. Only somebody who knows the network knows it for
     * certain (DF_OUTGOING_ADDRESS): behind a router, or in a container, it is another one than the server's own.
     *
     * @return array{address: ?string, known: string|null} known: "set" by whoever runs the server; "network": its own
     *         address, right for databases in the same network; null: not known
     */
    public static function outgoing(): array
    {
        $set = trim((string)config('df.outgoing_address', ''));
        if ($set !== '') {
            return ['address' => Str::limit($set, 200, ''), 'known' => 'set'];
        }
        $own = SetupChecks::place() === SetupChecks::DOCKER ? null : static::ownAddress();

        return ['address' => $own, 'known' => $own === null ? null : 'network'];
    }

    /** The address of the network card that leads outside. Nothing is sent: a UDP socket only picks its way. */
    protected static function ownAddress(): ?string
    {
        $socket = @stream_socket_client('udp://192.0.2.1:9', $code, $text, 1);
        if (!$socket) {
            return null;
        }
        $name = (string)stream_socket_get_name($socket, false);
        fclose($socket);
        $address = substr($name, 0, (int)strrpos($name, ':'));

        return filter_var($address, FILTER_VALIDATE_IP) && !str_starts_with($address, '127.') ? $address : null;
    }
}
