<?php

declare(strict_types=1);

namespace ChartaVacua\Identity;

use ChartaVacua\Kernel\Configuration\ConfigOption;
use ChartaVacua\Kernel\Configuration\ConfigType;

/**
 * Configuration keys of the identity module (ADR-025 section 9). The
 * composition root adds them to the kernel schema.
 *
 * | Key                                  | Type                | Default | Environment variable                          |
 * |--------------------------------------|---------------------|---------|-----------------------------------------------|
 * | app.secret_key                       | string, secret, env only, required | - | CHARTA_APP__SECRET_KEY            |
 * | identity.password.argon2.memory_cost | int, KiB, 8-1048576 | PHP default | CHARTA_IDENTITY__PASSWORD__ARGON2__MEMORY_COST |
 * | identity.password.argon2.time_cost   | int, 1-20           | PHP default | CHARTA_IDENTITY__PASSWORD__ARGON2__TIME_COST   |
 * | identity.password.argon2.threads     | int, 1-16           | PHP default | CHARTA_IDENTITY__PASSWORD__ARGON2__THREADS     |
 * | identity.session.idle_minutes        | int, 1-1440         | 30      | CHARTA_IDENTITY__SESSION__IDLE_MINUTES         |
 * | identity.session.absolute_hours      | int, 1-720          | 12      | CHARTA_IDENTITY__SESSION__ABSOLUTE_HOURS       |
 * | identity.token.max_days             | int, 1-365          | 365     | CHARTA_IDENTITY__TOKEN__MAX_DAYS               |
 * | identity.mfa.issuer                  | string, 1-64 chars  | Charta Vacua | CHARTA_IDENTITY__MFA__ISSUER              |
 * | identity.mfa.required_roles          | list of strings     | ["admin"] | CHARTA_IDENTITY__MFA__REQUIRED_ROLES         |
 *
 * `identity.mfa.required_roles` is validated here and enforced by the authorization task (roles do not exist yet).
 *
 * In the JSON file the Argon2 options are the object
 * `{"identity": {"password": {"argon2": {"memory_cost": ..., "time_cost": ..., "threads": ...}}}}`.
 * `app.secret_key` is base64 of exactly 32 bytes and is accepted from the
 * environment only: a value in the file is a configuration error. The format
 * is checked by {@see IdentitySettings::fromConfiguration()}.
 */
final class IdentityConfigSchema
{
    public const string SECRET_KEY = 'app.secret_key';
    public const string ARGON2_MEMORY_COST = 'identity.password.argon2.memory_cost';
    public const string ARGON2_TIME_COST = 'identity.password.argon2.time_cost';
    public const string ARGON2_THREADS = 'identity.password.argon2.threads';
    public const string SESSION_IDLE_MINUTES = 'identity.session.idle_minutes';
    public const string SESSION_ABSOLUTE_HOURS = 'identity.session.absolute_hours';

    public const string TOKEN_MAX_DAYS = 'identity.token.max_days';
    public const string MFA_ISSUER = 'identity.mfa.issuer';
    public const string MFA_REQUIRED_ROLES = 'identity.mfa.required_roles';

    private function __construct() {}

    /**
     * @return list<ConfigOption>
     */
    public static function options(): array
    {
        return [
            new ConfigOption(self::SECRET_KEY, ConfigType::String, secret: true, envOnly: true),
            new ConfigOption(self::ARGON2_MEMORY_COST, ConfigType::Int, \PASSWORD_ARGON2_DEFAULT_MEMORY_COST, min: 8, max: 1048576),
            new ConfigOption(self::ARGON2_TIME_COST, ConfigType::Int, \PASSWORD_ARGON2_DEFAULT_TIME_COST, min: 1, max: 20),
            new ConfigOption(self::ARGON2_THREADS, ConfigType::Int, \PASSWORD_ARGON2_DEFAULT_THREADS, min: 1, max: 16),
            new ConfigOption(self::SESSION_IDLE_MINUTES, ConfigType::Int, 30, min: 1, max: 1440),
            new ConfigOption(self::SESSION_ABSOLUTE_HOURS, ConfigType::Int, 12, min: 1, max: 720),
            new ConfigOption(self::TOKEN_MAX_DAYS, ConfigType::Int, 365, min: 1, max: 365),
            new ConfigOption(self::MFA_ISSUER, ConfigType::String, 'Charta Vacua'),
            new ConfigOption(self::MFA_REQUIRED_ROLES, ConfigType::StringList, ['admin']),
        ];
    }
}
