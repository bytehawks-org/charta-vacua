<?php

declare(strict_types=1);

namespace ChartaVacua\Cli;

/**
 * One positional argument. Optional arguments must come after required ones.
 */
final readonly class ArgumentDefinition
{
    /**
     * @param string $name lowercase name shown in the usage line, `[a-z][a-z0-9-]*`
     * @param string $descriptionKey message key of the help text, in the catalog of the command owner
     */
    public function __construct(
        public string $name,
        public string $descriptionKey,
        public bool $required = true,
    ) {
        if (preg_match('/\A[a-z][a-z0-9-]*\z/D', $name) !== 1) {
            throw new \InvalidArgumentException('Invalid argument name.');
        }
    }
}
