<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Raised for an invalid or conflicting route definition, and for a route whose
 * handler service is not usable. The message holds structure (method, template,
 * operation ID), never request data.
 */
final class HttpRouteException extends KernelException
{
    /**
     * @param array<string, scalar|null> $context
     */
    public function __construct(
        public readonly HttpErrorCode $httpCode,
        string $message,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($httpCode, $message, $context, $previous);
    }
}
