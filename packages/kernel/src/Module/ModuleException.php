<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * A module broke a contract: invisible service or invalid entrypoint.
 */
final class ModuleException extends KernelException
{
    /**
     * @param array<string, scalar|null> $context
     */
    public function __construct(ModuleErrorCode $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, $context);
    }
}
