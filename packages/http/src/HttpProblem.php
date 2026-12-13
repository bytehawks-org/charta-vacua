<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use ChartaVacua\Kernel\Error\ErrorCode;
use ChartaVacua\Kernel\Error\KernelException;

/**
 * An expected failure that maps to an RFC 9457 response (ADR-022 section 3).
 *
 * Handlers and middleware throw it; {@see ErrorMiddleware} renders it. The
 * code may belong to any module (its message comes from the owner's catalog).
 * The developer message is never sent to the client.
 */
final class HttpProblem extends KernelException
{
    /**
     * @param int $status HTTP status, 400 to 599
     * @param list<FieldError> $errors validation problems, if any
     * @param array<string, string> $headers extra response headers (for example `Allow`)
     *
     * @throws \InvalidArgumentException for a status outside 400..599
     */
    public function __construct(
        public readonly int $status,
        ErrorCode $errorCode,
        string $message = 'HTTP problem.',
        public readonly array $errors = [],
        public readonly array $headers = [],
        ?\Throwable $previous = null,
    ) {
        if ($status < 400 || $status > 599) {
            throw new \InvalidArgumentException('Problem status must be 400..599.');
        }
        parent::__construct($errorCode, $message, ['status' => $status], $previous);
    }
}
