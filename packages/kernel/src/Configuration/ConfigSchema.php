<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

/**
 * The set of known configuration options. Immutable after construction.
 */
final class ConfigSchema
{
    /** @var array<string, ConfigOption> */
    private array $options = [];

    /**
     * @param list<ConfigOption> $options
     *
     * @throws \InvalidArgumentException on a duplicate key, or when one key is a dotted prefix of another (for example "a.b" and "a.b.c")
     */
    public function __construct(array $options)
    {
        foreach ($options as $option) {
            if (isset($this->options[$option->key])) {
                throw new \InvalidArgumentException(sprintf('Duplicate config key "%s".', $option->key));
            }
            foreach (array_keys($this->options) as $existing) {
                if (str_starts_with($option->key, $existing . '.') || str_starts_with($existing, $option->key . '.')) {
                    throw new \InvalidArgumentException(sprintf('Config key "%s" conflicts with "%s".', $option->key, $existing));
                }
            }
            $this->options[$option->key] = $option;
        }
    }

    public function option(string $key): ?ConfigOption
    {
        return $this->options[$key] ?? null;
    }

    /**
     * @return array<string, ConfigOption> options indexed by key
     */
    public function options(): array
    {
        return $this->options;
    }
}
