<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Registry;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * A registry definition or contribution was rejected.
 */
final class RegistryException extends KernelException
{
    /**
     * @param array<string, scalar|null> $context
     */
    public function __construct(RegistryErrorCode $errorCode, string $message, array $context = [])
    {
        parent::__construct($errorCode, $message, $context);
    }
}
