<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

/**
 * One exclusion reason with the module IDs involved (sorted, unique).
 */
final readonly class ResolutionIssue
{
    /**
     * @param list<string> $detail IDs that caused the issue (dependencies, cycle members, `charta/core`)
     */
    public function __construct(
        public ResolutionCode $code,
        public array $detail = [],
    ) {}
}
