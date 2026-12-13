<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Error;

/**
 * Base class of every kernel failure.
 *
 * It carries a stable {@see ErrorCode} and a safe context. The context never
 * holds configuration values, secrets or personal data. The message is an
 * English developer diagnostic, not user-visible text.
 */
abstract class KernelException extends \RuntimeException
{
    /**
     * The code is private on purpose: subclasses expose a public property
     * `$errorCode` with a narrower enum type, and PHP forbids redeclaring it.
     */
    private readonly ErrorCode $kernelCode;

    /**
     * @param array<string, scalar|null> $context safe, structural diagnostics only
     */
    public function __construct(
        ErrorCode $errorCode,
        string $message,
        private readonly array $context = [],
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
        $this->kernelCode = $errorCode;
    }

    public function errorCode(): ErrorCode
    {
        return $this->kernelCode;
    }

    /**
     * @return array<string, scalar|null>
     */
    public function context(): array
    {
        return $this->context;
    }
}
