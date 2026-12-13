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
        ];
    }
}
