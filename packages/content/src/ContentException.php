<?php

declare(strict_types=1);

namespace ChartaVacua\Content;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Raised by the content module for a structural failure (a bad type file, an
 * invalid slug or locale).
 *
 * The context holds names and structure only (a file name, a JSON pointer),
 * never a submitted value.
 */
final class ContentException extends KernelException
{
    /**
     * @param array<string, scalar|null> $context safe, structural diagnostics only
     */
    public function __construct(
        public readonly ContentErrorCode $contentCode,
        string $message,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($contentCode, $message, $context, $previous);
    }
}
