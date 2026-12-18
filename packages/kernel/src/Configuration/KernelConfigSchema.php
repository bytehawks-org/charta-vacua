<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

/**
 * Configuration keys owned by the kernel and its entrypoints (ADR-022 section 1).
 *
 * The schema only checks types and ranges. The composition root adds the rest:
 * it resolves a relative `kernel.state_dir` against the project root and
 * validates the locale tags of `i18n.*` (the kernel does not depend on the
 * i18n package).
 *
 * | Key                      | Type        | Default       | Environment variable            |
 * |--------------------------|-------------|---------------|---------------------------------|
 * | kernel.state_dir         | string      | var/state     | CHARTA_KERNEL__STATE_DIR        |
 * | kernel.marker_ttl        | int, >= 1   | 60            | CHARTA_KERNEL__MARKER_TTL       |
 * | i18n.default_locale      | string      | en            | CHARTA_I18N__DEFAULT_LOCALE     |
 * | i18n.supported_locales   | string list | ["en"]        | CHARTA_I18N__SUPPORTED_LOCALES  |
 * | http.max_body_bytes      | int, >= 1   | 1048576       | CHARTA_HTTP__MAX_BODY_BYTES     |
 * | http.allowed_origins     | string list | []            | CHARTA_HTTP__ALLOWED_ORIGINS    |
 * | http.cors.allowed_origins | string list | []           | CHARTA_HTTP__CORS__ALLOWED_ORIGINS |
 * | http.trusted_proxies     | string list | []            | CHARTA_HTTP__TRUSTED_PROXIES    |
 * | http.api_docs.public     | bool        | false         | CHARTA_HTTP__API_DOCS__PUBLIC   |
 * | database.host            | string      | "" (not set)  | CHARTA_DATABASE__HOST           |
 * | database.port            | int, 1-65535| 5432          | CHARTA_DATABASE__PORT           |
 * | database.name            | string      | "" (not set)  | CHARTA_DATABASE__NAME           |
 * | database.user            | string      | "" (not set)  | CHARTA_DATABASE__USER           |
 * | database.password        | string, secret | "" (not set) | CHARTA_DATABASE__PASSWORD     |
 * | database.sslmode         | enum        | prefer        | CHARTA_DATABASE__SSLMODE        |
 * | database.migration_user  | string      | "" (runtime)  | CHARTA_DATABASE__MIGRATION_USER |
 * | database.migration_password | string, secret | "" (runtime) | CHARTA_DATABASE__MIGRATION_PASSWORD |
 * | database.statement_timeout_ms | int, 0-3600000 | 30000 | CHARTA_DATABASE__STATEMENT_TIMEOUT_MS |
 *
 * | content.locales         | string list | ["en"]        | CHARTA_CONTENT__LOCALES         |
 * | content.default_locale   | string      | en            | CHARTA_CONTENT__DEFAULT_LOCALE  |
 * | content.fallback         | string list | []            | CHARTA_CONTENT__FALLBACK        |
 *
 * The content keys (ADR-024 section 4) are separate from the interface locales.
 * `content.fallback` is a list of rules `<locale>=<fallback>[,<fallback>...]`,
 * for example `["it-CH=it,en"]`, because the loader has no map type. The
 * semantic checks (valid tags, default among the locales, fallback only
 * between configured locales) are made by `ContentSettings`.
 *
 * The database keys default to "" instead of being required: a missing host or
 * name must fail only when a connection is requested (ADR-023 section 2).
 * That check lives in the database package. The passwords are secret: they
 * never appear in diagnostics.
 *
 * The three `http.*` list keys (ADR-025 sections 4 and 8) are validated by `HttpSettings`:
 * `http.allowed_origins` and `http.cors.allowed_origins` hold exact origins
 * (`scheme://host[:port]`, never `*`); `http.trusted_proxies` holds IP addresses or CIDR ranges.
 * The M1 exposure guard flag is gone: the API requires authentication (ADR-025).
 *
 * A list in an environment variable is a JSON array, for example `["en","it"]`.
 */
final class KernelConfigSchema
{
    public const string STATE_DIR = 'kernel.state_dir';
    public const string MARKER_TTL = 'kernel.marker_ttl';
    public const string DEFAULT_LOCALE = 'i18n.default_locale';
    public const string SUPPORTED_LOCALES = 'i18n.supported_locales';
    public const string MAX_BODY_BYTES = 'http.max_body_bytes';
    public const string HTTP_ALLOWED_ORIGINS = 'http.allowed_origins';
    public const string HTTP_CORS_ALLOWED_ORIGINS = 'http.cors.allowed_origins';
    public const string HTTP_TRUSTED_PROXIES = 'http.trusted_proxies';
    public const string HTTP_API_DOCS_PUBLIC = 'http.api_docs.public';
    public const string CONTENT_LOCALES = 'content.locales';
    public const string CONTENT_DEFAULT_LOCALE = 'content.default_locale';
    public const string CONTENT_FALLBACK = 'content.fallback';
    public const string DB_HOST = 'database.host';
    public const string DB_PORT = 'database.port';
    public const string DB_NAME = 'database.name';
    public const string DB_USER = 'database.user';
    public const string DB_PASSWORD = 'database.password';
    public const string DB_SSLMODE = 'database.sslmode';
    public const string DB_MIGRATION_USER = 'database.migration_user';
    public const string DB_MIGRATION_PASSWORD = 'database.migration_password';
    public const string DB_STATEMENT_TIMEOUT_MS = 'database.statement_timeout_ms';

    private function __construct() {}

    public static function create(): ConfigSchema
    {
        return new ConfigSchema(self::options());
    }

    /**
     * The options alone, so an application schema can add its own keys.
     *
     * @return list<ConfigOption>
     */
    public static function options(): array
    {
        return [
            new ConfigOption(self::STATE_DIR, ConfigType::String, 'var/state'),
            new ConfigOption(self::MARKER_TTL, ConfigType::Int, 60, min: 1),
            new ConfigOption(self::DEFAULT_LOCALE, ConfigType::String, 'en'),
            new ConfigOption(self::SUPPORTED_LOCALES, ConfigType::StringList, ['en']),
            new ConfigOption(self::MAX_BODY_BYTES, ConfigType::Int, 1048576, min: 1),
            new ConfigOption(self::HTTP_ALLOWED_ORIGINS, ConfigType::StringList, []),
            new ConfigOption(self::HTTP_CORS_ALLOWED_ORIGINS, ConfigType::StringList, []),
            new ConfigOption(self::HTTP_TRUSTED_PROXIES, ConfigType::StringList, []),
            new ConfigOption(self::HTTP_API_DOCS_PUBLIC, ConfigType::Bool, false),
            new ConfigOption(self::CONTENT_LOCALES, ConfigType::StringList, ['en']),
            new ConfigOption(self::CONTENT_DEFAULT_LOCALE, ConfigType::String, 'en'),
            new ConfigOption(self::CONTENT_FALLBACK, ConfigType::StringListMap, []),
            new ConfigOption(self::DB_HOST, ConfigType::String, ''),
            new ConfigOption(self::DB_PORT, ConfigType::Int, 5432, min: 1, max: 65535),
            new ConfigOption(self::DB_NAME, ConfigType::String, ''),
            new ConfigOption(self::DB_USER, ConfigType::String, ''),
            new ConfigOption(self::DB_PASSWORD, ConfigType::String, '', secret: true),
            new ConfigOption(self::DB_SSLMODE, ConfigType::Enum, 'prefer', allowedValues: ['disable', 'allow', 'prefer', 'require', 'verify-ca', 'verify-full']),
            new ConfigOption(self::DB_MIGRATION_USER, ConfigType::String, ''),
            new ConfigOption(self::DB_MIGRATION_PASSWORD, ConfigType::String, '', secret: true),
            new ConfigOption(self::DB_STATEMENT_TIMEOUT_MS, ConfigType::Int, 30000, min: 0, max: 3600000),
        ];
    }
}
