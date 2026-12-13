<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

/**
 * One manifest problem: a code and a key name. Never a value.
 */
final readonly class ManifestViolation
{
    /**
     * @param string $key top-level key, `requires.<id>` for a requirement, or `$` for the document
     */
    public function __construct(
        public ManifestErrorCode $code,
        public string $key,
    ) {}
}
