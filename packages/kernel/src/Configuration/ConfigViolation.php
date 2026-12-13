<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

/**
 * One configuration problem. It holds the key name and the source only,
 * never a value: values may be secrets and error output ends up in logs.
 */
final readonly class ConfigViolation
{
    /**
     * @param string $key dotted key, or the offending key text for invalid file keys
     * @param ConfigSource|null $source source of the faulty value; null when none applies (for example a missing required key)
     */
    public function __construct(
        public ConfigErrorCode $code,
        public string $key,
        public ?ConfigSource $source,
    ) {}
}
