<?php

declare(strict_types=1);

namespace ChartaVacua\OpenApi;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Raised by the OpenAPI loader, assembler, validator and generator.
 *
 * The context holds owners, file base names, JSON Pointers and names of
 * structure only, never values from the documents.
 */
final class OpenApiException extends KernelException
{
    /**
     * @param array<string, scalar|null> $context safe, structural diagnostics only
     */
    public function __construct(
        public readonly OpenApiErrorCode $errorCode,
        string $detail,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($errorCode, $detail, $context, $previous);
    }
}
