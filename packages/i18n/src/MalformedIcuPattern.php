<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Raised by {@see IcuArguments} when a pattern cannot be scanned. The message
 * gives the reason and the byte offset, never the pattern text.
 */
final class MalformedIcuPattern extends KernelException
{
    public function __construct(
        public readonly string $reason,
        public readonly int $offset,
    ) {
        parent::__construct(
            I18nErrorCode::MalformedPattern,
            sprintf('Malformed ICU pattern at byte %d: %s', $offset, $reason),
            ['offset' => $offset],
        );
    }
}
