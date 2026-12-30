<?php

namespace DreamFactory\Core\System\Components;

use Illuminate\Database\Eloquent\Model;

/**
 * Turns the old and the new value of a field into a line of the change log:
 *
 *   {"field":"is_active","old":true,"new":false}
 *   {"field":"api_key","secret":true}                             the value is never written
 *   {"field":"config.headers","secret":true,"entries":["X-Site"]} the entries that differ, by name
 *   {"field":"content","lines":true,"old":12,"new":14}            script and template bodies: number of lines
 *
 * A value counts as a secret when the model encrypts, masks or hides it, when the field is named like one, or when
 * the value itself looks like one. Text in a service configuration is written only for the fields in PLAIN: a field
 * nobody listed there counts as a secret. Of an address that carries a token, only the server is written:
 * https://hooks.example.com/**********
 *
 * Lines carry a digest of both values (WAS and IS) until they are stored, to tell whether anything changed.
 */
class ChangeLogFields
{
    /** Longest text written, in characters. */
    const MAX_LENGTH = 300;

    /** Most names given for the entries of one map or list. */
    const MAX_ENTRIES = 50;

    const WAS = "\0was";
    const IS = "\0is";

    /** Bookkeeping, and values that follow from others. */
    const IGNORED = [
        'id', 'service_id', 'created_date', 'last_modified_date', 'create_date', 'created_by_id', 'last_modified_by_id',
        'created_at', 'updated_at', 'deleted_at', 'mutable', 'deletable',
    ];

    const BODIES = ['content', 'body_text', 'body_html', 'system_prompt', 'function'];

    /** Free-form maps and lists. They hold whatever someone typed, so only the names of their entries are written. */
    const MAPS = [
        'attachment', 'attributes', 'config', 'custom_tools', 'defaults', 'driver_options', 'extra_headers',
        'extra_params', 'headers', 'options', 'parameters', 'payload', 'statements',
    ];

    const SECRET_NAME = '/pass(w|phrase|code|_|$)|pwd|secret|token|key|dsn|connection|credential|cert|private|webhook|' .
        'cookie|bearer|jwt|signature|(^|_)sig$|auth_header|security_(question|answer)/';

    /** Fields whose name reads like a secret and that never hold one. */
    const NOT_SECRET = [
        'key_name', 'keyspace', 'max_tokens', 'oauth_token_url', 'old_key_until',
        'password_email_service_id', 'password_email_template_id', 'token_endpoint',
    ];

    /** Service configuration fields written as they are. */
    const PLAIN = [
        'account', 'account_suffix', 'ai_role_id', 'ai_service_id', 'allowed_models', 'allowed_roles', 'api_id',
        'app_id', 'app_role_map', 'application_name', 'appname', 'audit_webhook_format', 'auth_cache_store',
        'auth_endpoint', 'auth_type', 'authority_url', 'auto_oauth_service', 'base_dn', 'base_uri', 'base_url',
        'cache_ttl', 'capath', 'catalog', 'charset', 'collation', 'container', 'context',
        'cost_per_1k_input', 'cost_per_1k_output', 'custom_login_url', 'database', 'database_index', 'default_app_id',
        'default_data_services', 'default_model', 'default_role', 'default_ttl', 'description', 'disabled_tools',
        'discovery_document', 'domain', 'driver_path', 'encoding', 'encryption', 'environment', 'exposed_services',
        'fallback_service_ids', 'from_email', 'from_name', 'function_schemas', 'grant_type', 'group_role_map',
        'groups_claim', 'host', 'host_fingerprint', 'hostname', 'hosts', 'http_path', 'icon_class', 'idp_entityId',
        'idp_singleSignOnService_url', 'invite_email_service_id', 'invite_email_template_id', 'jwks_uri', 'keyspace',
        'label', 'lazy_mode', 'location', 'max_messages', 'max_records', 'max_tokens', 'max_tool_calls', 'model_rates',
        'modes', 'monthly_budget_usd', 'namenode_rpc_host', 'namenode_rpc_port', 'namespace', 'oauth_auth_method',
        'oauth_grant_type', 'oauth_scope', 'oauth_service_id', 'oauth_token_url', 'odbc_driver',
        'open_reg_email_service_id', 'open_reg_email_template_id', 'open_reg_role_id', 'organization_id',
        'password_email_service_id', 'password_email_template_id', 'port', 'project_id', 'prompt_log_retention_days',
        'protocol', 'provider', 'public_path', 'rate_limit_rpm', 'redirect_uris', 'redirect_url', 'region',
        'region_endpoint', 'relay_state', 'reply_to_email', 'reply_to_name', 'request_overrides', 'resource', 'role',
        'schema', 'scm_reference', 'scm_repository', 'scope_tools', 'scopes', 'server', 'service', 'service_event_map',
        'service_name', 'sp_nameIDFormat', 'sslmode', 'storage_container', 'storage_path', 'storage_service_id',
        'store', 'strict', 'subscription', 'temperature', 'tenant_id', 'tenant_name', 'timeout', 'timezone',
        'token_endpoint', 'tool_style', 'unix_socket', 'uri', 'url', 'user_endpoint', 'vendor', 'version', 'vhost',
        'warehouse', 'wsdl',
    ];

    /** Read-only extras that a configuration shows and nobody edits. */
    const DERIVED = ['registered_redirect_uris'];

    /** Fields that hold a name or a path. A long name may well mix capitals, small letters and digits. */
    const NAMES = [
        'account', 'answered_by', 'application_name', 'appname', 'asked_by', 'base_dn', 'capath', 'catalog', 'component',
        'container', 'database', 'decider', 'deputy',
        'default_data_services', 'disabled_tools', 'driver_path', 'email', 'endpoint', 'exposed_services', 'host',
        'hostname', 'hosts', 'http_path', 'keyspace', 'label', 'ldap_username', 'location', 'name', 'namenode_rpc_host',
        'namespace', 'owner', 'path', 'public_path', 'schema', 'scm_repository', 'scope_tools', 'server', 'service', 'service_name',
        'storage_container', 'storage_path', 'unix_socket', 'username', 'vhost', 'warehouse',
    ];

    /** Fields whose value is a long run of letters and digits and no secret. */
    const ANY_SHAPE = ['host_fingerprint', 'scm_reference'];

    /** Fields that hold an address, also when it is typed without https:// */
    const ADDRESS_NAME = '/(^|_)(ur[il]s?|wsdl)$/';

    const SCHEME = '[a-z][a-z0-9+.-]*://';

    /** The server of an address, with its port. */
    const SERVER = '[^\s/?#:@"\'<>,]*(?::\d{1,5}(?![^/?#\s"\'<>,]))?';

    /** What stands in for a value that is not written. */
    const MASK = '**********';

    /**
     * One line for a field, or null when both values are the same.
     *
     * @param string $field  a prefix ends with a dot: `config.host`
     * @param mixed  $old
     * @param mixed  $new
     * @param bool   $secret true when the model says so; names and values are looked at in any case
     */
    public static function line(string $field, $old, $new, bool $secret = false): ?array
    {
        [$was, $is] = [static::digest($old), static::digest($new)];
        if ($was === $is) {
            return null;
        }
        $name = static::baseName($field);
        $line = ['field' => $field];
        if (in_array($name, static::BODIES, true)) {
            $line += ['lines' => true, 'old' => static::countLines($old), 'new' => static::countLines($new)];
        } elseif (in_array($name, static::MAPS, true)) {
            $line += static::hidden($old, $new);
        } else {
            $old = static::withoutTokens($name, static::decode($old));
            $new = static::withoutTokens($name, static::decode($new));
            if (static::isSecret($name, $old, $secret) || static::isSecret($name, $new, $secret) ||
                static::digest($old) === static::digest($new) // the part that differs was just taken out
            ) {
                $line['secret'] = true;
            } else {
                $line += static::plain($name, $old, $new);
            }
        }

        return $line + [static::WAS => $was, static::IS => $is];
    }

    /**
     * One line for a row that belongs to a record, such as an access row of a role. Null stands for "no such row".
     *
     * @param string|int|null $id
     * @param mixed           $old
     * @param mixed           $new
     */
    public static function row(string $field, $id, $old, $new): ?array
    {
        [$was, $is] = [static::digest($old), static::digest($new)];
        if ($was === $is) {
            return null;
        }
        [$old, $new] = static::clean([$old, $new]);

        return ['field' => $field, 'id' => $id, 'old' => $old, 'new' => $new, static::WAS => $was, static::IS => $is];
    }

    /**
     * Lines for the attributes of a model.
     *
     * @param array|null $old    stored values before, null for a new record
     * @param array|null $new    stored values after, null for a removed record
     * @param array|null $fields only these; null for every field
     * @param array      $ignore further fields to leave out
     * @param array      $hide   further fields whose value is not written
     */
    public static function model(
        Model $model,
        ?array $old,
        ?array $new,
        ?array $fields = null,
        array $ignore = [],
        array $hide = []
    ): array {
        $before = $old === null ? null : static::unmasked($model, $old);
        $after = $new === null ? null : static::unmasked($model, $new);
        $protected = array_merge(static::protectedBy($model), $hide);
        $lines = [];
        foreach ($fields ?? array_keys((array)$old + (array)$new) as $field) {
            if ((in_array($field, static::IGNORED, true) && $field !== 'service_id') || in_array($field, $ignore, true)) {
                continue;
            }
            $lines[] = static::line(
                $field,
                static::read($before, $field),
                static::read($after, $field),
                in_array($field, $protected, true)
            );
        }

        return array_values(array_filter($lines));
    }

    /**
     * Lines for a service configuration.
     *
     * @param object|null $handler the configuration model, which knows the fields it encrypts or masks
     */
    public static function config(?array $old, ?array $new, ?object $handler = null): array
    {
        [$old, $new] = [static::tidy((array)$old), static::tidy((array)$new)];
        foreach ([&$old, &$new] as &$config) {
            if (($config['max_records'] ?? null) === false) {
                unset($config['max_records']); // how a database service says that it has none
            }
        }
        unset($config);
        $protected = $handler ? static::protectedBy($handler) : [];
        $lines = [];
        foreach (array_keys($old + $new) as $field) {
            $field = (string)$field;
            if (in_array($field, static::IGNORED, true) || in_array($field, static::DERIVED, true)) {
                continue;
            }
            [$was, $is] = [$old[$field] ?? null, $new[$field] ?? null];
            $known = in_array($field, static::PLAIN, true) || (static::isPlainNumber($was) && static::isPlainNumber($is));
            $line = static::line("config.$field", $was, $is, !$known || in_array($field, $protected, true));
            if ($line !== null && isset($line['secret']) && (is_array($was) || is_array($is))) {
                $line += static::hidden($was, $is);
            }
            $lines[] = $line;
        }

        return array_values(array_filter($lines));
    }

    /**
     * Lines for the definition of a column meaning, a metric and the like: one for each of its parts, such as
     * definition.meaning.
     *
     * @param string|array|null $old
     * @param string|array|null $new
     */
    public static function definition($old, $new): array
    {
        [$old, $new] = array_map(static fn($value) => (array)(is_string($value) ? json_decode($value, true) : $value), [$old, $new]);
        $lines = [];
        foreach (array_keys($old + $new) as $part) {
            $lines[] = static::line("definition.$part", $old[$part] ?? null, $new[$part] ?? null);
        }

        return array_values(array_filter($lines));
    }

    /** Fields that the model encrypts, masks or hides. */
    public static function protectedBy(object $model): array
    {
        $fields = [];
        foreach (['getEncryptable', 'getProtectable', 'getHidden'] as $list) {
            if (method_exists($model, $list)) {
                $fields = array_merge($fields, (array)$model->$list());
            }
        }

        return array_diff($fields, static::IGNORED);
    }

    /**
     * @param mixed $value
     * @param bool  $protected the model protects the field
     */
    public static function isSecret(string $name, $value, bool $protected = false): bool
    {
        if ($value === null || is_bool($value)) {
            return false; // on, off or empty says nothing
        }
        if ($protected || static::isSecretName($name)) {
            return true;
        }

        return static::looksSecret($value, $name);
    }

    public static function isSecretName(string $name): bool
    {
        // apiKey and api_key read the same
        $name = strtolower(preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $name));

        return !in_array($name, static::NOT_SECRET, true) && preg_match(static::SECRET_NAME, $name) === 1;
    }

    /**
     * True for text that carries a login, a token or a private key, wherever it was typed.
     *
     * @param mixed  $value
     * @param string $name the field, or the one that holds the list
     */
    public static function looksSecret($value, string $name = ''): bool
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                if ((is_string($key) && !is_bool($item) && !empty($item) && static::isSecretName($key)) ||
                    static::looksSecret($item, is_string($key) ? $key : $name)
                ) {
                    return true;
                }
            }

            return false;
        }
        if (!is_string($value) || $value === '') {
            return false;
        }
        $patterns = [
            '~://[^/\s?#]*@~',                      // a login in an address
            '~://[^\s/?#:@]*:[^\s@]*[^\s@/]@~',     // one with / ? or # in the password
            '~[^\s/:@]+:[^\s/@]+@[^\s/@]+~',        // the same without a scheme
            '~(pass(word|wd|phrase|code)?|pwd|secret|token|(api|access|account|shared|private)[ _-]?key|signature|credentials?|\bsig)["\']?\s*[=:]\s*\S~i',
            '~[?&][^=&\s]*(key|token|sig|secret|pass|pwd|auth|code|cred)[^=&\s]*=[^&\s]~i',
            '~\b(bearer|basic)\s+(?=\S*[\d=])[a-z0-9+/=._\~-]{8,}~i',
            '~\beyJ[\w-]{8,}\.~',
            '~\b(AKIA|ASIA)[A-Z0-9]{16}\b~',
            '~\b(gh[a-z]_|github_pat_|glpat-|xox[a-z]-|sk[_-]|AIza)[\w-]{16,}~',
            '~-----BEGIN ~',
        ];
        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $value) === 1) {
                return true;
            }
        }
        if (in_array($name, static::ANY_SHAPE, true)) {
            return false;
        }
        // the path of an address is looked at part by part; a server may have any name
        $address = '~' . static::SCHEME . static::SERVER . '([^\s"\'<>,]*)~i';
        preg_match_all($address, $value, $found);
        if (array_filter($found[1], [static::class, 'hasToken'])) {
            return true;
        }
        $value = (string)preg_replace($address, ' ', $value);
        // a long run of letters and digits that is no word; in a name only what no name looks like
        $long = in_array($name, static::NAMES, true)
            ? '~(?<![A-Za-z0-9])[0-9a-f]{32,}(?![A-Za-z0-9])~i'
            : '~[A-Za-z0-9+]{20,}~';
        preg_match_all($long, $value, $runs);

        return (bool)array_filter($runs[0], [static::class, 'isToken']);
    }

    /**
     * Cuts an address that carries a token down to its server. Everything else comes back as it is; an address with a
     * login is left to looksSecret().
     *
     * @param string $name the field, or the one that holds the list
     * @param mixed  $value
     *
     * @return mixed
     */
    protected static function withoutTokens(string $name, $value)
    {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = static::withoutTokens(is_string($key) ? $key : $name, $item);
            }
        } elseif (is_string($value)) {
            $scheme = '(?:' . static::SCHEME . ')' . (preg_match(static::ADDRESS_NAME, $name) ? '?' : '');
            if (preg_match("~^($scheme" . static::SERVER . ')([^\s"\'<>,@]+)$~i', $value, $part) &&
                (static::hasToken($part[2]) || static::looksSecret($part[2], 'path'))
            ) {
                return $part[1] . '/' . static::MASK;
            }
        }

        return $value;
    }

    /**
     * @param string $path what follows the server in an address
     */
    protected static function hasToken(string $path): bool
    {
        foreach (preg_split('~[^\w+-]+~', rawurldecode($path)) as $part) {
            if (static::isToken($part)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A part of a path that does not read like a name. Names are shorter than 16 characters, have no digit, or are made
     * of words with up to three numbers: customer_archive-2024-01, SalesOrder2024Header, claims-processing-v2.
     */
    protected static function isToken(string $part): bool
    {
        $numbers = strlen($part) < 16 ? 0 : preg_match_all('~\d+~', $part);
        $name = implode('|', [
            '[-_+]+',
            '[A-Z]?[a-z]{2,}+',
            '[A-Z]{2,12}(?=[A-Z][a-z]|[^A-Za-z]|$)',
            '(?<![A-Za-z\d])[A-Za-z](?![A-Za-z])',
            '[Vv](?=\d{1,2}(?!\w))',
            '(?<![A-Za-z])\d{1,8}+(?![A-Za-z])',
            '\d{1,4}+(?=[A-Z][a-z]{2}|[Vv]\d|[^A-Za-z\d]|$)',
        ]);

        return $numbers > 3 || ($numbers > 0 && preg_match("~^(?:$name)++$~", $part) !== 1);
    }

    /**
     * Short text that differs when the value differs. Empty values are the same: a form that sends "" for a field
     * without a value changes nothing.
     *
     * @param mixed $value
     */
    public static function digest($value): string
    {
        $value = static::decode($value);
        if ($value === null || $value === '' || $value === []) {
            return '';
        }
        $value = is_int($value) || is_float($value) ? (string)$value : $value; // 5 and "5"

        return md5(serialize(static::sorted($value)));
    }

    /** Shortens a text to MAX_LENGTH characters. */
    public static function cut(string $text, int $length = self::MAX_LENGTH): string
    {
        return mb_strlen($text) > $length ? mb_substr($text, 0, $length - 1) . '…' : $text;
    }

    /** "password is ...": in a sentence no sign has to stand between the two. Only a word with letters and digits. */
    const TOLD = '~\b((?:pass(?:word|wd|phrase|code)|pwd|secret|token)(?:\s+(?:is|was|now|to|from|became))+\s+)' .
        '(?=\S*\d)(?=\S*\p{L})\S{6,}~iu';

    /**
     * A sentence someone typed, on one line: an address with a token keeps its server, a word that reads like a secret
     * is masked. When it still reads like one, nothing of it is written.
     */
    public static function sentence(string $text, int $length = self::MAX_LENGTH): ?string
    {
        $text = mb_substr(mb_scrub($text, 'UTF-8'), 0, 10 * $length);
        // line breaks, control characters and marks that turn the direction of the text
        $text = trim((string)preg_replace('/[\p{Cc}\p{Z}\x{202A}-\x{202E}\x{2066}-\x{2069}]+/u', ' ', $text));
        $text = (string)preg_replace_callback(
            '~' . static::SCHEME . static::SERVER . '[^\s"\'<>,@]*+(?!@)~iu',
            fn($address) => static::withoutTokens('note', $address[0]),
            $text
        );
        $text = (string)preg_replace(static::TOLD, '$1' . static::MASK, $text);
        if (static::looksSecret($text)) {
            $text = (string)preg_replace_callback(
                '~\S+~u',
                fn($word) => static::looksSecret($word[0]) ? static::MASK : $word[0],
                $text
            );
        }

        return $text === '' ? null : (static::looksSecret($text) ? static::MASK : static::cut($text, $length));
    }

    /** The line as it is stored. */
    public static function stored(array $line): array
    {
        unset($line[static::WAS], $line[static::IS]);

        return $line;
    }

    /** `old` and `new` for values that may be shown. */
    protected static function plain(string $name, $old, $new): array
    {
        if (static::isLongList($old) || static::isLongList($new)) {
            // too long to write twice: what was taken out and what was added
            return [
                'old'     => $old === null ? null : static::shortList(array_diff((array)$old, (array)$new)),
                'new'     => $new === null ? null : static::shortList(array_diff((array)$new, (array)$old)),
                'partial' => true,
            ];
        }

        return ['old' => static::show($name, $old), 'new' => static::show($name, $new)];
    }

    /** @param mixed $value */
    protected static function show(string $name, $value)
    {
        if ($value instanceof \DateTimeInterface) {
            return $value->format('Y-m-d H:i:s');
        }
        if (is_array($value)) {
            $value = static::clean($value, $name);
            $json = json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

            return mb_strlen((string)$json) > static::MAX_LENGTH ? static::cut((string)$json) : $value;
        }
        if (is_string($value)) {
            return static::cut($value);
        }

        return is_scalar($value) ? $value : null;
    }

    /**
     * A row or list for display: long text is cut, and what reads like a secret is masked.
     *
     * @param string $name the field that holds the list
     */
    protected static function clean(array $value, string $name = ''): array
    {
        // {"name":"token","value":"..."}: the name tells what the value is
        $named = is_string($value['name'] ?? null) && static::isSecretName($value['name']);
        foreach ($value as $key => $item) {
            $field = is_string($key) ? $key : $name;
            if ($named && $key === 'value' && !is_bool($item) && $item !== null) {
                $value[$key] = static::MASK;
            } elseif (is_array($item)) {
                $value[$key] = static::clean($item, $field);
            } elseif (is_string($item)) {
                $item = static::withoutTokens($field, $item);
                $value[$key] = static::isSecret($field, $item) ? static::MASK : static::cut($item);
            } elseif ($item !== null && !is_scalar($item)) {
                $value[$key] = null;
            }
        }

        return $value;
    }

    /** A value that is not written, with the names of the entries that differ when it is a map or a list of rows. */
    protected static function hidden($old, $new): array
    {
        [$old, $new] = [static::byName($old), static::byName($new)];
        $names = [];
        foreach (array_keys($old + $new) as $name) {
            $name = (string)$name;
            if (static::digest($old[$name] ?? null) !== static::digest($new[$name] ?? null) && !static::looksSecret($name)) {
                $names[] = static::cut($name, 60);
            }
        }

        return ['secret' => true] + ($names ? ['entries' => array_slice($names, 0, static::MAX_ENTRIES)] : []);
    }

    /** The entries of a map, or of a list of rows that have a name. */
    protected static function byName($value): array
    {
        $value = static::decode($value);
        if (!is_array($value)) {
            return [];
        }
        if (!array_is_list($value)) {
            return $value;
        }
        $out = [];
        foreach ($value as $row) {
            if (is_array($row) && is_string($row['name'] ?? null)) {
                $out[$row['name']] = $row;
            }
        }

        return $out;
    }

    /** Rows of a configuration are written anew on every save; without their numbers and dates they compare equal. */
    protected static function tidy(array $config, bool $top = true): array
    {
        foreach ($config as $key => $value) {
            $value = $top ? static::decode($value) : $value;
            $config[$key] = is_array($value) ? static::withoutBookkeeping(static::tidy($value, false)) : $value;
        }

        return $config;
    }

    protected static function withoutBookkeeping(array $value): array
    {
        if (!array_is_list($value)) {
            return $value;
        }

        return array_map(
            fn($row) => is_array($row) && !array_is_list($row) ? array_diff_key($row, array_flip(static::IGNORED)) : $row,
            $value
        );
    }

    /** The model with other stored values, showing them as they are for the comparison. */
    protected static function unmasked(Model $model, array $values): Model
    {
        $copy = clone $model;
        $copy->setRawAttributes($values);
        if (property_exists($copy, 'protectedView')) {
            $copy->protectedView = false;
        }

        return $copy;
    }

    /** @return mixed what the API shows for the field, without masking it */
    protected static function read(?Model $model, string $field)
    {
        $stored = $model === null ? null : ($model->getAttributes()[$field] ?? null);
        try {
            return $stored === null ? null : $model->getAttribute($field);
        } catch (\Throwable $e) {
            return $stored; // not readable with the current app key: still good enough to tell a difference
        }
    }

    /** Text that holds a list or a map counts as one. */
    protected static function decode($value)
    {
        if (is_string($value) && $value !== '' && ($value[0] === '[' || $value[0] === '{')) {
            $decoded = json_decode($value, true);

            return is_array($decoded) ? $decoded : $value;
        }

        return $value;
    }

    protected static function sorted($value)
    {
        if (is_array($value)) {
            if (!array_is_list($value)) {
                ksort($value);
            }

            return array_map([static::class, 'sorted'], $value);
        }

        return $value;
    }

    protected static function countLines($value): int
    {
        $value = is_string($value) ? rtrim($value, "\r\n") : '';

        return $value === '' ? 0 : preg_match_all('/\r\n|\r|\n/', $value) + 1;
    }

    protected static function isPlainNumber($value): bool
    {
        return $value === null || is_bool($value) || is_int($value) || is_float($value);
    }

    protected static function isLongList($value): bool
    {
        return is_array($value) && array_is_list($value) && array_filter($value, 'is_scalar') === $value &&
            mb_strlen((string)json_encode($value, JSON_UNESCAPED_UNICODE)) > static::MAX_LENGTH;
    }

    protected static function shortList(array $list): array
    {
        $out = [];
        $length = 0;
        foreach (array_values($list) as $i => $item) {
            $length += mb_strlen((string)$item) + 3;
            if ($length > static::MAX_LENGTH) {
                $out[] = '… ' . (count($list) - $i) . ' more';
                break;
            }
            $out[] = $item;
        }

        return $out;
    }

    protected static function baseName(string $field): string
    {
        return ltrim((string)strrchr(".$field", '.'), '.');
    }
}
