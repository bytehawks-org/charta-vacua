<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Fatal resolution failure: a core module cannot be loaded, or a core ID is
 * duplicated. Non-core problems never raise this; they appear in
 * {@see Resolution::$excluded}.
 */
final class ModuleResolutionFailed extends KernelException
{
    /**
     * @param array<string, string> $issues module ID => issue code value (or reason) that makes it unresolvable
     */
    public function __construct(
        public readonly ModuleErrorCode $errorCode,
        public readonly array $issues,
    ) {
        $lines = ['Core module resolution failed:'];
        foreach ($issues as $id => $reason) {
            $lines[] = sprintf('%s %s', $id, $reason);
        }
        parent::__construct($errorCode, implode("\n", $lines), ['modules' => count($issues)]);
    }
}
