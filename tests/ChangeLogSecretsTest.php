<?php

use DreamFactory\Core\Enums\Verbs;
use DreamFactory\Core\System\Components\ChangeLog;
use DreamFactory\Core\System\Components\ChangeLogFields;
use DreamFactory\Core\Utility\Session;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Values that the change log never writes: passwords, keys, tokens and addresses with a login.
 */
class ChangeLogSecretsTest extends \DreamFactory\Core\Testing\TestCase
{
    const PREFIX = 'changelogsecret';

    protected $serviceId = 'system';

    public function setUp(): void
    {
        parent::setUp();
        // the stock test container has no app key and no JWT secret
        config(['app.key' => 'base64:' . base64_encode(str_repeat('k', 32))]);
        app()->forgetInstance('encrypter');
        \Illuminate\Support\Facades\Crypt::clearResolvedInstance('encrypter');
        Session::setUserInfo(['id' => 1, 'name' => 'Alex Admin', 'is_sys_admin' => true]);
        Schema::enableForeignKeyConstraints();
        $this->clean();
    }

    public function tearDown(): void
    {
        $this->clean();
        // database services close their connection when they go, which needs the application
        $this->app->forgetInstance('df.service');
        \ServiceManager::clearResolvedInstance('df.service');
        gc_collect_cycles();
        parent::tearDown();
    }

    protected function clean(): void
    {
        DB::table('service')->where('name', 'like', static::PREFIX . '%')->delete();
        ChangeLog::reset();
        DB::table(ChangeLog::TABLE)->delete();
    }

    /**
     * Every field that a service type has, by handler class.
     *
     * @return array<string, array{0: string, 1: string[], 2: object}> type name, fields, configuration model
     */
    protected function serviceTypes(): array
    {
        $types = [];
        foreach (app('df.service')->getServiceTypes() as $name => $type) {
            if (!($class = $type->getConfigHandler())) {
                continue;
            }
            $model = new $class;
            $fields = method_exists($model, 'getFillable') ? $model->getFillable() : [];
            try {
                $fields = array_merge($fields, array_column((array)$class::getConfigSchema(), 'name'));
            } catch (\Throwable $e) {
                // the table of another package may be missing here; the fillable fields are still checked
            }
            $types[$class . implode($model->getHidden())] = [$name, array_unique($fields), $model];
        }

        return $types;
    }

    /** Each field of each installed service type, filled with a text of its own. */
    public function testNoFieldOfAnyServiceTypeIsWrittenUnlessItIsListed()
    {
        $types = $this->serviceTypes();
        $this->assertGreaterThan(20, count($types));
        $checked = 0;
        foreach ($types as [$name, $fields, $model]) {
            $old = $new = [];
            foreach ($fields as $field) {
                $old[$field] = "Mark<$field>old";
                $new[$field] = "Mark<$field>new";
            }
            $protected = array_merge($model->getEncryptable(), $model->getProtectable());
            foreach ([[null, $new], [$old, $new], [$old, null]] as [$before, $after]) {
                $lines = array_column(ChangeLogFields::config($before, $after, $model), null, 'field');
                $json = json_encode($lines);
                foreach ($fields as $field) {
                    $shown = str_contains($json, "Mark<$field>");
                    $secret = in_array($field, $protected, true) || ChangeLogFields::isSecretName($field) ||
                        !in_array($field, ChangeLogFields::PLAIN, true);
                    $this->assertFalse($shown && $secret, "$name: the value of $field is written");
                    if (!in_array($field, ChangeLogFields::IGNORED, true)) {
                        $this->assertArrayHasKey("config.$field", $lines, "$name: the change of $field is not named");
                    }
                    $checked++;
                }
            }
        }
        $this->assertGreaterThan(1000, $checked);
    }

    /** The same fields, each with an address or a text that contains a login: also the listed ones stay unwritten. */
    public function testNoFieldWritesATextWithALogin()
    {
        $texts = [
            'mongodb://claims:Mark-pw@db.example.test:27017/claims',
            'https://claims:Mark-pw@api.example.test/v1',
            'Server=db;Database=claims;Uid=claims;Pwd=Mark-pw;',
            'host=db port=5432 user=claims password=Mark-pw',
            'https://api.example.test/v1?api_key=Mark-pw',
            'https://files.example.test/x?sv=2026&sig=Mark-pw',
            'Authorization: Bearer Mark-pw-0123456789',
            '{"username":"claims","password":"Mark-pw"}',
            '[{"name":"x","headers":{"X-Api-Key":"Mark-pw"}}]',
            "-----BEGIN PRIVATE KEY-----\nMark-pw\n-----END PRIVATE KEY-----",
        ];
        foreach ($this->serviceTypes() as [$name, $fields, $model]) {
            foreach ($texts as $text) {
                $json = json_encode(ChangeLogFields::config(null, array_fill_keys($fields, $text), $model));
                $this->assertStringNotContainsString('Mark-pw', $json, "$name: $text");
            }
        }
    }

    public function testWhatReadsLikeASecret()
    {
        foreach ([
            'password', 'api_key', 'apiKey', 'key', 'secret', 'client_secret', 'token', 'security_token', 'dsn', 'connection',
            'connection_string', 'credentials', 'application_credentials_json', 'private_key', 'passphrase', 'passcode', 'pwd',
            'sp_privateKey', 'idp_x509cert', 'certificate', 'audit_webhook_url', 'data_chat_api_keys', 'wsse_username_token',
        ] as $name) {
            $this->assertTrue(ChangeLogFields::isSecret($name, 'x'), $name);
        }
        foreach (['name', 'key_name', 'keyspace', 'host', 'passive', 'description', 'token_endpoint', 'max_tokens'] as $name) {
            $this->assertFalse(ChangeLogFields::isSecret($name, 'x'), $name);
        }
        $this->assertFalse(ChangeLogFields::isSecret('allow_api_key_auth', true), 'on or off is no secret');

        foreach ([
            'eyJhbGciOiJIUzI1NiJ9.eyJzdWIiOiIxIn0.abc', 'AKIAIOSFODNN7EXAMPLE', str_repeat('0a1b2c3d', 8),
            'ghp_0123456789abcdefABCDEF0123456789abcd', 'user:pw@host', 'the password: hunter2', 'Basic dXNlcjpwYXNz=',
        ] as $text) {
            $this->assertTrue(ChangeLogFields::looksSecret($text), $text);
        }
        foreach ([
            'Claims database', '_table/customer_transactions_archive_2024_final/*', 'https://api.example.test/v1/claims?page=2',
            'Basic membership data for the 2026 season', '550e8400-e29b-41d4-a716-446655440000', 'cn=claims,dc=example,dc=test',
            'claims@example.test', '/opt/data/files', 'https://service.example.test/x?wsdl', 'internationalisationandlocalisation',
            'urn:example:sp', 'Keys for the partner portal',
        ] as $text) {
            $this->assertFalse(ChangeLogFields::looksSecret($text), $text);
        }
        foreach (['tenant/9f8e7d6c5b4a39281706abcd', 'ghp_0123456789abcdefABCDEF0123456789abcd', str_repeat('0a1b2c3d', 8), 'u:pw@db.example.test'] as $text) {
            $this->assertTrue(ChangeLogFields::isSecret('description', $text), $text);
        }
        $commit = 'a94a8fe5ccb19ba61c4c0873d391e987982fbbd3';
        $this->assertTrue(ChangeLogFields::isSecret('description', $commit));
        $this->assertFalse(ChangeLogFields::isSecret('scm_reference', $commit));
        $this->assertTrue(ChangeLogFields::isSecret('scm_reference', 'https://a:pw@git.example.test'));
    }

    public function testValues()
    {
        $line = fn($old, $new, $field = 'description') => array_diff_key(
            (array)ChangeLogFields::line($field, $old, $new), [ChangeLogFields::WAS => 1, ChangeLogFields::IS => 1]
        );
        $this->assertNull(ChangeLogFields::line('x', null, ''));
        $this->assertNull(ChangeLogFields::line('x', [], null));
        $this->assertNull(ChangeLogFields::line('x', 5, '5'));
        $this->assertNull(ChangeLogFields::line('x', '{"a":1,"b":2}', ['b' => 2, 'a' => 1]));
        $this->assertSame(['field' => 'description', 'old' => null, 'new' => false], $line(null, false));

        $long = $line('a', str_repeat('é', 500))['new'];
        $this->assertSame(300, mb_strlen($long));
        $this->assertNotEmpty($line(str_repeat('a', 400) . 'x', str_repeat('a', 400) . 'y'), 'a difference after the cut still counts');

        // a list that is too long to write twice: what was taken out and what was added
        $names = array_map(fn($i) => "service_number_$i", range(1, 60));
        $this->assertSame(
            ['field' => 'config.exposed_services', 'old' => ['service_number_7'], 'new' => ['claims'], 'partial' => true],
            $line($names, array_merge(array_diff($names, ['service_number_7']), ['claims']), 'config.exposed_services')
        );
        $all = $line(null, $names, 'config.exposed_services');
        $this->assertNull($all['old']);
        $this->assertLessThan(400, strlen(json_encode($all['new'])));
        $this->assertMatchesRegularExpression('/^… \d+ more$/u', end($all['new']));

        foreach (["a\nb" => 2, "a\r\nb\r\n" => 2, 'a' => 1, '' => 0] as $text => $count) {
            $this->assertSame($count, ($line('x', $text, 'content') ?: ['new' => 0])['new']);
        }
        $rows = ChangeLogFields::row('access', 1, null, ['filters' => [['name' => 'x', 'value' => 'https://a:Mark-pw@b.test']]]);
        $this->assertStringNotContainsString('Mark-pw', json_encode($rows));
        $filters = [['name' => 'api_token', 'operator' => '=', 'value' => 'Mark-t'], ['name' => 'region', 'operator' => '=', 'value' => 'EU']];
        $this->assertSame(
            ['**********', 'EU'],
            array_column(ChangeLogFields::row('access', 1, null, ['filters' => $filters])['new']['filters'], 'value')
        );
    }

    protected function shown(string $field, $old, $new = null): array
    {
        return array_diff_key((array)ChangeLogFields::line($field, $old, $new), [ChangeLogFields::WAS => 1, ChangeLogFields::IS => 1]);
    }

    /** Names and paths may be long and mix capitals, small letters and digits. */
    public function testLongNamesAndPathsAreWritten()
    {
        foreach ([
            'component' => ['_table/CustomerInvoiceLines2023/*', '_table/dbo.SalesOrderHeader2024/*', '_table/tblClaimsHistory2019Archive/*', '_table/TBL2024A1B2C3D4e5f6/*'],
            'endpoint'  => ['_table/CustomerInvoiceLines2023'],
            'name'      => ['ClaimsProcessingApi2024V2', 'X7dept4Claims9Intake2Q'],
            'label'     => ['ClaimsProcessingApi2024V2'],
            'path'      => ['apps/ClaimsPortal2024Production1/*'],
            'config.host'             => ['prodClaimsWarehouse01Primary.example.com'],
            'config.database'         => ['ClaimsWarehouse2024Prod1a'],
            'config.schema'           => ['dboClaimsArchive2019x4b'],
            'config.exposed_services' => [['ClaimsProcessingApi2024V2', 'X7dept4Claims9Intake2Q']],
            'description'             => ['Moved to ClaimsProcessingApi2024V2'],
        ] as $field => $values) {
            foreach ($values as $value) {
                $this->assertSame(['field' => $field, 'old' => $value, 'new' => null], $this->shown($field, $value));
            }
        }
        $row = ['service_id' => 1, 'component' => '_table/TBL2024A1B2C3D4e5f6/*', 'filters' => []];
        $this->assertSame($row, ChangeLogFields::row('access', 1, null, $row)['new']);

        // a name is no place for one of these
        foreach (['ghp_0123456789abcdefABCDEF0123456789abcd', str_repeat('0a1b2c3d', 8), 'x?api_key=abc', 'claims:pw@db.example.test', 'AKIAIOSFODNN7EXAMPLE'] as $text) {
            foreach (['component', 'name', 'config.host'] as $field) {
                $this->assertSame(['field' => $field, 'secret' => true], $this->shown($field, null, $text), $text);
            }
            $this->assertSame('**********', ChangeLogFields::row('access', 1, null, ['component' => $text])['new']['component'], $text);
        }
    }

    /** Of an address with a token only the server is written. */
    public function testAddressesWithAToken()
    {
        foreach ([
            'https://api.telegram.org/bot123456789:AAFakeTok-en_12abC34dEf/send' => 'https://api.telegram.org/**********',
            'https://hooks.slack.com/services/' . implode('/', ['T00000000', 'B00000000', 'abcdefgh1234' . '5678ijklmnop']) => 'https://hooks.slack.com/**********',
            'https://example.test/v1/k/9f8e7d6c5b4a39281706' => 'https://example.test/**********',
            'https://example.test:8443/bot123456789%3AAAFakeTok-en_12abC34dEf' => 'https://example.test:8443/**********',
            'https://example.test/hook/550e8400-e29b-41d4-a716-446655440000' => 'https://example.test/**********',
            'https://example.test/x?id=9f8e7d6c5b4a39281706' => 'https://example.test/**********',
            'https://example.test/x?api_key=abc' => 'https://example.test/**********',
            'https://example.test/x#XK12-AB34-CD56-EF78' => 'https://example.test/**********',
            'example.test/v1/k/9f8e7d6c5b4a39281706' => 'example.test/**********',
        ] as $address => $written) {
            foreach (['config.base_url', 'config.uri', 'url'] as $field) {
                $this->assertSame(['field' => $field, 'old' => null, 'new' => $written], $this->shown($field, null, $address));
            }
            $this->assertSame($written, ChangeLogFields::row('x', 1, null, ['url' => $address])['new']['url']);
            if (str_contains($address, '://')) {
                $this->assertSame(['field' => 'description', 'secret' => true], $this->shown('description', null, "Calls $address, daily"));
            }
        }
        foreach ([
            'https://example.test/v1/customer_transactions_archive_2024_final/SalesOrder2024Header', 'https://example.test/claims-processing-v2/2024-01-31',
            'https://prodClaimsWarehouse01Primary.example.com/v1/claims?page=2', 'http://localhost:8080', 'https://example.test:8080/@scope/x',
            'https://example.test/ClaimsProcessingApi2024V2/internationalisationguide1.html', '/opt/files/ClaimsService2024Production.wsdl',
        ] as $address) {
            $this->assertSame(['field' => 'config.base_url', 'old' => null, 'new' => $address], $this->shown('config.base_url', null, $address));
        }

        // a login is never cut out of an address, whatever its password looks like
        foreach (['https://claims:Mark-pw@example.test', 'https://claims:Mark/9f8e7d6c5b4a39281706@example.test/v1', 'https://claims:12/Mark#x@example.test/v1', 'https://Mark-token@example.test/v1'] as $address) {
            $this->assertSame(['field' => 'config.base_url', 'secret' => true], $this->shown('config.base_url', null, $address), $address);
        }

        // both sides
        [$one, $two] = ['https://a.example.test/k/9f8e7d6c5b4a39281706', 'https://a.example.test/k/0a1b2c3d4e5f60718293'];
        $this->assertSame(['field' => 'config.base_url', 'secret' => true], $this->shown('config.base_url', $one, $two));
        $this->assertSame(
            ['field' => 'config.base_url', 'old' => 'https://a.example.test/**********', 'new' => 'https://b.example.test/v1'],
            $this->shown('config.base_url', $one, 'https://b.example.test/v1')
        );
        $this->assertSame(
            ['field' => 'config.redirect_uris', 'old' => ['https://b.example.test/cb'], 'new' => ['https://b.example.test/cb', 'https://a.example.test/**********']],
            $this->shown('config.redirect_uris', ['https://b.example.test/cb'], ['https://b.example.test/cb', $one])
        );
    }

    /** Configurations as people save them, stored for real. Everything that must not be written starts with Mark-. */
    protected function configurations(): array
    {
        $sql = ['host' => 'db.example.test', 'database' => 'claims', 'username' => 'Mark-user', 'password' => 'Mark-pw', 'options' => ['x' => 'Mark-option'], 'statements' => ["set x = 'Mark-sql'"]];
        $aws = ['key' => 'Mark-key', 'secret' => 'Mark-secret', 'region' => 'us-east-1'];
        $git = ['vendor' => 'x', 'base_url' => 'https://git.example.test', 'username' => 'Mark-user', 'password' => 'Mark-pw', 'token' => 'Mark-token'];

        return [
            'mysql'           => $sql,
            'mariadb'         => $sql,
            'pgsql'           => $sql,
            'sqlsrv'          => $sql,
            'oracle'          => $sql,
            'snowflake'       => ['account' => 'acme', 'username' => 'Mark-user', 'password' => 'Mark-pw', 'database' => 'claims', 'warehouse' => 'w', 'schema' => 's'],
            'mongodb'         => ['dsn' => 'mongodb://claims:Mark-pw@db.example.test/claims', 'username' => 'Mark-user', 'password' => 'Mark-pw', 'options' => ['password' => 'Mark-option']],
            'couchdb'         => ['dsn' => 'http://claims:Mark-pw@db.example.test:5984/claims'],
            'databricks'      => ['host' => 'dbx.example.test', 'http_path' => '/sql/1', 'token' => 'Mark-token', 'driver_path' => '/opt/x'],
            'salesforce_db'   => ['username' => 'Mark-user', 'password' => 'Mark-pw', 'security_token' => 'Mark-token', 'wsdl' => '/opt/x.wsdl', 'version' => '50.0'],
            'aws_s3'          => $aws + ['container' => 'claims'],
            'aws_dynamodb'    => $aws,
            'aws_ses'         => $aws,
            'aws_sns'         => $aws,
            'azure_blob'      => ['account_name' => 'Mark-account', 'account_key' => 'Mark-key', 'container' => 'claims', 'protocol' => 'https'],
            'azure_documentdb' => ['uri' => 'https://doc.example.test', 'key' => 'Mark-key', 'database' => 'claims'],
            'sftp_file'       => ['host' => 'files.example.test', 'username' => 'Mark-user', 'password' => 'Mark-pw', 'container' => 'x'],
            'ftp_file'        => ['host' => 'files.example.test', 'username' => 'Mark-user', 'password' => 'Mark-pw', 'container' => 'x'],
            'webdav_file'     => ['base_uri' => 'https://dav.example.test', 'username' => 'Mark-user', 'password' => 'Mark-pw', 'container' => 'x'],
            'smtp_email'      => ['host' => 'mail.example.test', 'port' => 587, 'username' => 'Mark-user', 'password' => 'Mark-pw', 'from_email' => 'claims@example.test', 'parameters' => [['name' => 'sign', 'value' => 'Mark-parameter', 'active' => true]]],
            'mailgun_email'   => ['domain' => 'example.test', 'key' => 'Mark-key', 'region_endpoint' => 'api.mailgun.net'],
            'rws'             => [
                'base_url'   => 'https://claims:Mark-pw@api.example.test/v1',
                'options'    => ['CURLOPT_USERPWD' => 'Mark-login'],
                'headers'    => [['name' => 'X-Api-Key', 'value' => 'Mark-header', 'pass_from_client' => false, 'action' => 31]],
                'parameters' => [['name' => 'token', 'value' => 'Mark-parameter', 'exclude' => false, 'outbound' => true, 'cache_key' => false, 'action' => 31]],
            ],
            'soap'            => ['wsdl' => 'https://claims:Mark-pw@soap.example.test/x?wsdl', 'options' => ['password' => 'Mark-option'], 'headers' => [['type' => 'wsse', 'name' => 'x', 'data' => ['password' => 'Mark-header']]]],
            'github'          => $git,
            'gitlab'          => $git,
            'bitbucket'       => $git,
            'oauth_github'    => ['client_id' => 'Mark-client', 'client_secret' => 'Mark-secret', 'redirect_url' => 'https://df.example.test/x', 'icon_class' => 'x'],
            'oidc'            => ['discovery_document' => 'https://id.example.test/.well-known', 'client_id' => 'Mark-client', 'client_secret' => 'Mark-secret', 'redirect_url' => 'https://df.example.test/x'],
            'adldap'          => ['host' => 'ad.example.test', 'base_dn' => 'dc=example,dc=test', 'account_suffix' => 'example.test', 'username' => 'Mark-user', 'password' => 'Mark-pw'],
            'saml'            => ['sp_nameIDFormat' => 'x', 'sp_x509cert' => 'Mark-cert', 'sp_privateKey' => 'Mark-key', 'idp_entityId' => 'x', 'idp_singleSignOnService_url' => 'https://id.example.test', 'idp_x509cert' => 'Mark-cert'],
            'cache_redis'     => ['host' => 'redis.example.test', 'port' => 6379, 'password' => 'Mark-pw', 'default_ttl' => 300],
            'amqp'            => ['host' => 'mq.example.test', 'port' => 5672, 'username' => 'Mark-user', 'password' => 'Mark-pw', 'vhost' => '/'],
            'mqtt'            => ['host' => 'mq.example.test', 'port' => 1883, 'client_id' => 'x', 'use_tls' => false, 'username' => 'Mark-user', 'password' => 'Mark-pw'],
            'ai_connection'   => ['provider' => 'anthropic', 'api_key' => 'Mark-key', 'default_model' => 'm', 'extra_headers' => '{"X-Token":"Mark-header"}', 'audit_webhook_url' => 'https://hooks.example.test/Mark-hook', 'audit_webhook_auth_header' => 'Bearer Mark-bearer'],
            'php'             => ['content' => "\$password = 'Mark-script';\n// two", 'config' => ['token' => 'Mark-config']],
            'nodejs'          => ['content' => "const key = 'Mark-script';", 'config' => ['token' => 'Mark-config']],
            'mcp'             => ['exposed_services' => ['db'], 'custom_tools' => [['name' => 'ping', 'description' => 'x', 'tool_type' => 'api', 'http_method' => 'GET', 'url' => 'https://x.example.test/?token=Mark-url', 'headers' => ['Authorization' => 'Bearer Mark-bearer'], 'enabled' => true]]],
        ];
    }

    public function testNothingReachesTheTableWhenServicesAreSaved()
    {
        $wrapper = static::$wrapper;
        $stored = $refused = [];
        foreach ($this->configurations() as $type => $config) {
            if (!app('df.service')->getServiceType($type)) {
                $refused[$type] = 'not installed';
                continue;
            }
            $name = static::PREFIX . "_$type";
            $record = ['name' => $name, 'label' => $name, 'type' => $type, 'is_active' => false, 'config' => $config];
            $rs = $this->makeRequest(Verbs::POST, 'service', [], [$wrapper => [$record]]);
            if ($rs->getStatusCode() >= 300) {
                $refused[$type] = $rs->getContent()['error']['context']['resource'][0]['message'] ?? 'refused';
                continue;
            }
            $id = $rs->getContent()[$wrapper][0]['id'];
            // every secret replaced, then the service removed
            $other = json_decode(str_replace('Mark-', 'Mark-2', json_encode($config)), true);
            $rs = $this->makeRequest(Verbs::PATCH, "service/$id", [], ['config' => $other]);
            $this->assertLessThan(300, $rs->getStatusCode(), "$type: " . json_encode($rs->getContent()));
            $rs = $this->makeRequest(Verbs::DELETE, "service/$id");
            $this->assertLessThan(300, $rs->getStatusCode(), $type);

            $rows = DB::table(ChangeLog::TABLE)->where('record_name', $name)->orderBy('id')->get();
            $this->assertSame(['created', 'changed', 'deleted'], $rows->pluck('action')->all(), $type);
            foreach ($rows as $row) {
                $this->assertStringContainsString('"field":"config.', $row->changes, "$type: $row->action");
            }
            $this->assertStringNotContainsStringIgnoringCase('mark-', $rows->toJson(), $type);
            $stored[] = $type;
        }
        if (getenv('CHANGE_LOG_TEST_VERBOSE')) {
            echo "\nsaved: " . implode(', ', $stored) . "\nnot saved here: " . json_encode($refused) . "\n";
        }
        $this->assertGreaterThanOrEqual(20, count($stored), json_encode($refused));
        $this->assertStringNotContainsStringIgnoringCase('mark-', DB::table(ChangeLog::TABLE)->get()->toJson());
    }
}
