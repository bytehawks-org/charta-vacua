<?php

declare(strict_types=1);

namespace ChartaVacua\Cli;

/**
 * One long option (`--name`). M0 has no short options and no repeated options:
 * the last occurrence wins.
 */
final readonly class OptionDefinition
{
    /**
     * @param string $name name without the leading dashes, `[a-z][a-z0-9-]*`
     * @param string $descriptionKey message key of the help text, in the catalog of the command owner
     * @param bool $takesValue true for `--name=value` and `--name value`; false for a flag
     */
    public function __construct(
        public string $name,
        public string $descriptionKey,
        public bool $takesValue = false,
    ) {
        if (preg_match('/\A[a-z][a-z0-9-]*\z/D', $name) !== 1) {
            throw new \InvalidArgumentException('Invalid option name.');
        }
    }
}
