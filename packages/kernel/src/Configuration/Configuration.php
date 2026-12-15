<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

/**
 * Immutable, validated configuration. Built by {@see ConfigLoader}.
 *
 * Asking for an unknown key or with the wrong typed getter is a programming
 * error and throws \LogicException; the message holds the key only.
 */
final class Configuration
{
    /**
     * @param array<string, string|int|bool|list<string>|array<string, list<string>>> $values effective values by key
     * @param array<string, ConfigSource> $sources winning source by key
     * @param array<string, true> $secretKeys keys whose value must be redacted
     */
    public function __construct(
        private readonly array $values,
        private readonly array $sources,
        private readonly array $secretKeys,
    ) {}

    /** Reads a String or Enum option. */
    public function string(string $key): string
    {
        $value = $this->value($key);
        if (!is_string($value)) {
            throw $this->wrongType($key);
        }

        return $value;
    }

    public function int(string $key): int
    {
        $value = $this->value($key);
        if (!is_int($value)) {
            throw $this->wrongType($key);
        }

        return $value;
    }

    public function bool(string $key): bool
    {
        $value = $this->value($key);
        if (!is_bool($value)) {
            throw $this->wrongType($key);
        }

        return $value;
    }

    /**
     * @return list<string>
     */
    public function stringList(string $key): array
    {
        $value = $this->value($key);
        if (!is_array($value) || !array_is_list($value)) {
            throw $this->wrongType($key);
        }
        /** @var list<string> $value the loader checked the items */

        return $value;
    }

    /**
     * @return array<string, list<string>>
     */
    public function stringListMap(string $key): array
    {
        $value = $this->value($key);
        if (!is_array($value) || ($value !== [] && array_is_list($value))) {
            throw $this->wrongType($key);
        }
        /** @var array<string, list<string>> $value the loader checked keys and lists */

        return $value;
    }

    /** Returns which source won for the key: default, file or environment. */
    public function source(string $key): ConfigSource
    {
        return $this->sources[$key] ?? throw new \LogicException(sprintf('Unknown config key "%s".', $key));
    }

    /**
     * Returns all values for diagnostics. Secret values are replaced by "***".
     *
     * @return array<string, string|int|bool|list<string>|array<string, list<string>>>
     */
    public function redacted(): array
    {
        $result = [];
        foreach ($this->values as $key => $value) {
            $result[$key] = isset($this->secretKeys[$key]) ? '***' : $value;
        }

        return $result;
    }

    /**
     * @return string|int|bool|list<string>|array<string, list<string>>
     */
    private function value(string $key): string|int|bool|array
    {
        return $this->values[$key] ?? throw new \LogicException(sprintf('Unknown config key "%s".', $key));
    }

    private function wrongType(string $key): \LogicException
    {
        return new \LogicException(sprintf('Config key "%s" is read with the wrong typed getter.', $key));
    }
}
