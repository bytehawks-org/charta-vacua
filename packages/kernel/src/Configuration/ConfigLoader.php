<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

use ChartaVacua\Kernel\Json\InvalidJson;
use ChartaVacua\Kernel\Json\StrictJsonDecoder;

/**
 * Builds a {@see Configuration} from a schema, an optional JSON file and an environment map.
 *
 * Precedence, lowest first: schema default, installation JSON file,
 * environment variable. The environment name of a key is "CHARTA_" followed
 * by its segments in upper case joined by "__": "database.host" becomes
 * CHARTA_DATABASE__HOST.
 *
 * Unknown keys in the file are errors: the file belongs to this application,
 * so an unknown key is almost always a typo. Unknown environment variables
 * are ignored: the environment is a namespace shared with other tools (even
 * other CHARTA_* variables, such as test settings).
 *
 * All violations are collected and thrown together. A violation holds key,
 * code and source, never a value: values may be secrets and messages reach logs.
 */
final class ConfigLoader
{
    private const ENV_PREFIX = 'CHARTA_';

    public function __construct(private readonly StrictJsonDecoder $decoder = new StrictJsonDecoder()) {}

    /**
     * @param string|null $filePath installation file; null means no file. A path that does not exist is an error.
     * @param array<string, string> $environment environment variables, passed in by the composition root
     *
     * @throws InvalidConfiguration with every violation found
     * @throws InvalidJson when the file is not valid strict JSON
     */
    public function load(ConfigSchema $schema, ?string $filePath, array $environment): Configuration
    {
        /** @var list<ConfigViolation> $violations */
        $violations = [];
        /** @var array<string, string|int|bool|list<string>|array<string, list<string>>> $values */
        $values = [];
        /** @var array<string, ConfigSource> $sources */
        $sources = [];
        /** @var array<string, true> $failed keys already reported, excluded from later checks */
        $failed = [];

        foreach ($schema->options() as $key => $option) {
            if ($option->default !== null) {
                $values[$key] = $option->default;
                $sources[$key] = ConfigSource::Default;
            }
        }

        if ($filePath !== null) {
            foreach ($this->readFile($schema, $filePath, $violations) as $key => $raw) {
                $option = $schema->option($key);
                if ($option === null) {
                    continue; // Unknown keys are reported by readFile().
                }
                if ($option->envOnly) {
                    // The value is never read or checked: it must not be in the file at all.
                    $violations[] = new ConfigViolation(ConfigErrorCode::EnvOnly, $key, ConfigSource::File);
                    $failed[$key] = true;
                    continue;
                }
                if (!$option->acceptsType($raw)) {
                    $violations[] = new ConfigViolation(ConfigErrorCode::TypeMismatch, $key, ConfigSource::File);
                    $failed[$key] = true;
                    unset($values[$key], $sources[$key]);
                    continue;
                }
                /** @var string|int|bool|list<string>|array<string, list<string>> $raw */
                $values[$key] = $raw;
                $sources[$key] = ConfigSource::File;
            }
        }

        foreach ($schema->options() as $key => $option) {
            $name = self::environmentName($key);
            if (!isset($environment[$name])) {
                continue;
            }
            $parsed = $this->parseEnvironment($option, $environment[$name]);
            if ($parsed === null) {
                $violations[] = new ConfigViolation(ConfigErrorCode::TypeMismatch, $key, ConfigSource::Environment);
                $failed[$key] = true;
                unset($values[$key], $sources[$key]);
                continue;
            }
            $values[$key] = $parsed[0];
            $sources[$key] = ConfigSource::Environment;
            unset($failed[$key]);
        }

        $secrets = [];
        foreach ($schema->options() as $key => $option) {
            if ($option->secret) {
                $secrets[$key] = true;
            }
            if (isset($failed[$key])) {
                continue;
            }
            if (!array_key_exists($key, $values)) {
                $violations[] = new ConfigViolation(ConfigErrorCode::MissingRequired, $key, null);
                continue;
            }
            $code = $option->violationFor($values[$key]);
            if ($code !== null) {
                $violations[] = new ConfigViolation($code, $key, $sources[$key]);
            }
        }

        if ($violations !== []) {
            throw new InvalidConfiguration($violations);
        }

        return new Configuration($values, $sources, $secrets);
    }

    /**
     * Returns the environment variable name of a dotted key.
     */
    public static function environmentName(string $key): string
    {
        return self::ENV_PREFIX . str_replace('.', '__', strtoupper($key));
    }

    /**
     * Reads and flattens the file into dotted keys. Adds file-level violations.
     *
     * @param list<ConfigViolation> $violations
     *
     * @return array<string, mixed>
     */
    private function readFile(ConfigSchema $schema, string $filePath, array &$violations): array
    {
        if (!is_file($filePath)) {
            $violations[] = new ConfigViolation(ConfigErrorCode::FileNotFound, '', ConfigSource::File);

            return [];
        }
        $document = $this->decoder->decodeFile($filePath);
        // json_decode() maps both {} and [] to an empty array; a non-empty list is certainly not an object.
        if (!is_array($document) || ($document !== [] && array_is_list($document))) {
            $violations[] = new ConfigViolation(ConfigErrorCode::NotAnObject, '', ConfigSource::File);

            return [];
        }

        $flat = [];
        $this->flatten($schema, $document, '', $flat, $violations);

        return $flat;
    }

    /**
     * @param array<array-key, mixed> $node
     * @param array<string, mixed> $flat
     * @param list<ConfigViolation> $violations
     */
    private function flatten(ConfigSchema $schema, array $node, string $prefix, array &$flat, array &$violations): void
    {
        foreach ($node as $name => $value) {
            $name = (string) $name;
            $path = $prefix . $name;
            if (preg_match(ConfigOption::SEGMENT_PATTERN, $name) !== 1) {
                $violations[] = new ConfigViolation(ConfigErrorCode::InvalidKey, $path, ConfigSource::File);
                continue;
            }
            if ($schema->option($path) !== null) {
                $flat[$path] = $value; // A leaf, even when the value is an array (StringList, StringListMap).
            } elseif (is_array($value) && $value !== [] && !array_is_list($value)) {
                $this->flatten($schema, $value, $path . '.', $flat, $violations);
            } else {
                $violations[] = new ConfigViolation(ConfigErrorCode::UnknownKey, $path, ConfigSource::File);
            }
        }
    }

    /**
     * Parses an environment string strictly.
     *
     * @return array{string|int|bool|list<string>|array<string, list<string>>}|null the parsed value in a box (so a falsy value is distinct from failure), or null when invalid
     */
    private function parseEnvironment(ConfigOption $option, string $raw): ?array
    {
        switch ($option->type) {
            case ConfigType::String:
            case ConfigType::Enum:
                return [$raw];
            case ConfigType::Bool:
                return match ($raw) {
                    'true', '1' => [true],
                    'false', '0' => [false],
                    default => null,
                };
            case ConfigType::Int:
                if (preg_match('/^-?(0|[1-9][0-9]*)$/', $raw) !== 1) {
                    return null;
                }
                $int = (int) $raw;

                // Overflow saturates in PHP; the round trip detects it ("-0" is rejected too).
                return (string) $int === $raw ? [$int] : null;
            case ConfigType::StringList:
            case ConfigType::StringListMap:
                try {
                    $decoded = $this->decoder->decode($raw, 'environment variable ' . self::environmentName($option->key));
                } catch (InvalidJson) {
                    return null;
                }

                if (!$option->acceptsType($decoded)) {
                    return null;
                }
                /** @var list<string>|array<string, list<string>> $decoded */

                return [$decoded];
        }
    }
}
