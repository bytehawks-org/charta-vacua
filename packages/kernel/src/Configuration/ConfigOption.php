<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

/**
 * Definition of one configuration option. The constructor validates the
 * definition itself, so a wrong schema fails at once as a programming error.
 */
final readonly class ConfigOption
{
    /** Pattern of one key segment. */
    public const SEGMENT_PATTERN = '/^[a-z][a-z0-9_]*$/';

    /** Most entries of a StringListMap value. */
    public const MAP_MAX_ENTRIES = 64;

    /** Most items in one list of a StringListMap value. */
    public const MAP_MAX_ITEMS = 64;

    /**
     * @param string $key dotted path of at least 2 lowercase segments, for example "database.host"
     * @param string|int|bool|list<string>|array<string, list<string>>|null $default default value; null means the option is required
     * @param bool $secret when true, the value is replaced by "***" in {@see Configuration::redacted()}
     * @param list<string> $allowedValues allowed values; required and non-empty for Enum, empty otherwise
     * @param int|null $min inclusive lower bound, Int only
     * @param int|null $max inclusive upper bound, Int only
     * @param bool $envOnly when true, the value may come from the environment only; a value in the JSON file is a
     *                      {@see ConfigErrorCode::EnvOnly} violation (for secrets that must stay out of files on disk)
     *
     * @throws \InvalidArgumentException when the definition is inconsistent
     */
    public function __construct(
        public string $key,
        public ConfigType $type,
        public string|int|bool|array|null $default = null,
        public bool $secret = false,
        public array $allowedValues = [],
        public ?int $min = null,
        public ?int $max = null,
        public bool $envOnly = false,
    ) {
        $segments = explode('.', $key);
        if (count($segments) < 2) {
            throw new \InvalidArgumentException(sprintf('Config key "%s" needs at least 2 segments.', $key));
        }
        foreach ($segments as $segment) {
            if (preg_match(self::SEGMENT_PATTERN, $segment) !== 1) {
                throw new \InvalidArgumentException(sprintf('Config key "%s" has an invalid segment.', $key));
            }
        }

        if ($type === ConfigType::Enum) {
            if ($allowedValues === []) {
                throw new \InvalidArgumentException(sprintf('Enum option "%s" needs allowed values.', $key));
            }
        } elseif ($allowedValues !== []) {
            throw new \InvalidArgumentException(sprintf('Option "%s": allowed values are for Enum only.', $key));
        }

        if ($type !== ConfigType::Int && ($min !== null || $max !== null)) {
            throw new \InvalidArgumentException(sprintf('Option "%s": min and max are for Int only.', $key));
        }
        if ($min !== null && $max !== null && $min > $max) {
            throw new \InvalidArgumentException(sprintf('Option "%s": min is greater than max.', $key));
        }

        if ($default !== null) {
            $this->assertDefault($default);
        }
    }

    /**
     * Tells whether a PHP value has the PHP type that matches this option.
     * Range and membership are not checked here.
     */
    public function acceptsType(mixed $value): bool
    {
        return match ($this->type) {
            ConfigType::String, ConfigType::Enum => is_string($value),
            ConfigType::Int => is_int($value),
            ConfigType::Bool => is_bool($value),
            ConfigType::StringList => is_array($value) && array_is_list($value) && array_all($value, static fn(mixed $item): bool => is_string($item)),
            ConfigType::StringListMap => self::isStringListMap($value),
        };
    }

    /**
     * Strict shape of a StringListMap: an object (an empty one is allowed,
     * a non-empty list is not), non-empty non-numeric keys, non-empty lists of non-empty strings, and the size limits.
     */
    private static function isStringListMap(mixed $value): bool
    {
        if (!is_array($value) || count($value) > self::MAP_MAX_ENTRIES || ($value !== [] && array_is_list($value))) {
            return false;
        }
        foreach ($value as $key => $items) {
            // PHP turns a numeric key such as "1" into an int: a numeric key is rejected, so every key is a non-empty string.
            if (!is_string($key) || $key === '' || !is_array($items) || $items === [] || count($items) > self::MAP_MAX_ITEMS || !array_is_list($items)) {
                return false;
            }
            if (!array_all($items, static fn(mixed $item): bool => is_string($item) && $item !== '')) {
                return false;
            }
        }

        return true;
    }

    /**
     * Returns the constraint error of a value that already has the right type, or null.
     */
    public function violationFor(mixed $value): ?ConfigErrorCode
    {
        if ($this->type === ConfigType::Enum && !in_array($value, $this->allowedValues, true)) {
            return ConfigErrorCode::NotAllowed;
        }
        if ($this->type === ConfigType::Int && is_int($value)
            && (($this->min !== null && $value < $this->min) || ($this->max !== null && $value > $this->max))) {
            return ConfigErrorCode::OutOfRange;
        }

        return null;
    }

    private function assertDefault(mixed $default): void
    {
        if (!$this->acceptsType($default) || $this->violationFor($default) !== null) {
            throw new \InvalidArgumentException(sprintf('Default of option "%s" does not match its definition.', $this->key));
        }
    }
}
