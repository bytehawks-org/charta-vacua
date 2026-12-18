<?php

declare(strict_types=1);

namespace ChartaVacua\Identity;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Raised by the identity module for a domain failure.
 *
 * The context holds structure only, never a password, a token, a key or
 * personal data (a username or an email address is personal data).
 */
class IdentityException extends KernelException
{
    /**
     * @param array<string, scalar|null> $context safe, structural diagnostics only
     */
    public function __construct(
        public readonly IdentityErrorCode $identityCode,
        string $message,
        array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($identityCode, $message, $context, $previous);
    }
}
