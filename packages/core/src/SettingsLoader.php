<?php

declare(strict_types=1);

namespace ChartaVacua\Core;

use ChartaVacua\Content\ContentSettings;
use ChartaVacua\Database\DatabaseSettings;
use ChartaVacua\Http\HttpSettings;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\Identity\IdentityConfigSchema;
use ChartaVacua\Identity\IdentitySettings;
use ChartaVacua\Kernel\Configuration\ConfigErrorCode;
use ChartaVacua\Kernel\Configuration\ConfigLoader;
use ChartaVacua\Kernel\Configuration\ConfigSchema;
use ChartaVacua\Kernel\Configuration\Configuration;
use ChartaVacua\Kernel\Configuration\ConfigViolation;
use ChartaVacua\Kernel\Configuration\InvalidConfiguration;
use ChartaVacua\Kernel\Configuration\KernelConfigSchema;

/**
 * Loads `config/charta.json` (optional) and the environment, then adds the
 * checks the kernel schema cannot make (see {@see KernelConfigSchema}):
 * a relative `kernel.state_dir` is resolved against the project root, and
 * the locale settings must be valid BCP 47 tags with the default among the
 * supported ones. The content locale settings are checked by
 * {@see ContentSettings::fromConfiguration()}, the origin and proxy lists by
 * {@see HttpSettings::fromConfiguration()}. The identity keys (`app.secret_key`,
 * `identity.password.argon2.*`) are added to the schema and checked by
 * {@see IdentitySettings::fromConfiguration()}.
 */
final class SettingsLoader
{
    /** Configuration file, relative to the project root. */
    public const string FILE = 'config/charta.json';

    private function __construct() {}

    /**
     * @param array<string, string> $env
     *
     * @throws InvalidConfiguration with codes and key names only, never values
     */
    public static function load(string $projectRoot, array $env): Settings
    {
        $file = $projectRoot . '/' . self::FILE;
        $config = (new ConfigLoader())->load(
            new ConfigSchema([...KernelConfigSchema::options(), ...IdentityConfigSchema::options()]),
            is_file($file) ? $file : null,
            $env,
        );

        $default = LocaleTag::tryFrom($config->string(KernelConfigSchema::DEFAULT_LOCALE));
        if ($default === null) {
            throw new InvalidConfiguration([self::invalid($config, KernelConfigSchema::DEFAULT_LOCALE)]);
        }
        $supported = [];
        foreach ($config->stringList(KernelConfigSchema::SUPPORTED_LOCALES) as $raw) {
            $tag = LocaleTag::tryFrom($raw);
            if ($tag === null) {
                throw new InvalidConfiguration([self::invalid($config, KernelConfigSchema::SUPPORTED_LOCALES)]);
            }
            $supported[] = $tag;
        }
        if (!in_array($default->value, array_map(static fn(LocaleTag $t): string => $t->value, $supported), true)) {
            throw new InvalidConfiguration([self::invalid($config, KernelConfigSchema::DEFAULT_LOCALE)]);
        }

        $stateDir = $config->string(KernelConfigSchema::STATE_DIR);

        return new Settings(
            str_starts_with($stateDir, '/') ? rtrim($stateDir, '/') : $projectRoot . '/' . $stateDir,
            $config->int(KernelConfigSchema::MARKER_TTL),
            $default,
            $supported,
            $config->int(KernelConfigSchema::MAX_BODY_BYTES),
            DatabaseSettings::fromConfiguration($config),
            ContentSettings::fromConfiguration($config),
            IdentitySettings::fromConfiguration($config),
            HttpSettings::fromConfiguration($config),
        );
    }

    private static function invalid(Configuration $config, string $key): ConfigViolation
    {
        return new ConfigViolation(ConfigErrorCode::NotAllowed, $key, $config->source($key));
    }
}
