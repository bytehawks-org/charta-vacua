<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * An administrative lifecycle operation was refused.
 */
final class LifecycleException extends KernelException
{
    /**
     * @param array<string, scalar|null> $context
     */
    public function __construct(LifecycleErrorCode $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, $context);
    }
}
