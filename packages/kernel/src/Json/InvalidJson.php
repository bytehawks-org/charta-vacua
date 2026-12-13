<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Json;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Raised when a JSON document is rejected by {@see StrictJsonDecoder}.
 *
 * The message is English developer diagnostics. It never contains document
 * values; only a duplicate key name (structure, not content) may appear.
 */
final class InvalidJson extends KernelException
{
    /**
     * @param JsonErrorCode $errorCode stable machine-readable code
     * @param string $sourceName label of the document (for example a relative path)
     * @param int|null $sourceLine 1-based line of the error, when known
     */
    public function __construct(
        public readonly JsonErrorCode $errorCode,
        public readonly string $sourceName,
        string $detail,
        public readonly ?int $sourceLine = null,
        ?\Throwable $previous = null,
    ) {
        $where = $sourceLine === null ? $sourceName : sprintf('%s at line %d', $sourceName, $sourceLine);
        parent::__construct($errorCode, sprintf('%s in %s.', $detail, $where), [], $previous);
    }
}
