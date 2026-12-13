<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * The state store or the marker directory is corrupt or not writable.
 *
 * The kernel treats it as a boot error. It never resets states silently.
 */
final class StateException extends KernelException
{
    /**
     * @param array<string, scalar|null> $context
     */
    public function __construct(StateErrorCode $errorCode, string $message, array $context = [], ?\Throwable $previous = null)
    {
        parent::__construct($errorCode, $message, $context, $previous);
    }
}
