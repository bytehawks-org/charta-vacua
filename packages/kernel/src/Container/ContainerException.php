<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Container;

use ChartaVacua\Kernel\Error\KernelException;
use Psr\Container\ContainerExceptionInterface;

/**
 * Raised for registration and resolution failures of the container.
 *
 * Messages may contain service IDs (class names, not secrets). They never copy
 * the message of a failed factory, because it may hold values.
 */
class ContainerException extends KernelException implements ContainerExceptionInterface
{
    /**
     * @param array<string, scalar|null> $context
     */
    public function __construct(
        public readonly ContainerErrorCode $errorCode,
        string $message,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($errorCode, $message, $context, $previous);
    }
}
