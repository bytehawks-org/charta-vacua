<?php

declare(strict_types=1);

namespace ChartaVacua\Database;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Raised for every database failure.
 *
 * The context holds the SQLSTATE and nothing else. The SQL text, the parameter
 * values and the message of the driver are never copied: the driver message
 * can contain values (for example "Key (email)=(x) already exists"). The
 * driver exception is therefore not chained as "previous" either.
 */
final class DatabaseException extends KernelException
{
    /**
     * @param string|null $sqlState five-character SQLSTATE, or null when the failure has none
     */
    public function __construct(
        public readonly DatabaseErrorCode $errorCode,
        string $message,
        public readonly ?string $sqlState = null,
    ) {
        parent::__construct($errorCode, $message, $sqlState === null ? [] : ['sqlstate' => $sqlState]);
    }

    /**
     * Maps a SQLSTATE to the most specific code. Only the state is read.
     */
    public static function fromSqlState(?string $sqlState, DatabaseErrorCode $fallback = DatabaseErrorCode::QueryFailed): self
    {
        $state = $sqlState !== null && preg_match('/^[0-9A-Z]{5}$/', $sqlState) === 1 ? $sqlState : null;
        $code = match (true) {
            $state === '40001' => DatabaseErrorCode::SerializationFailure,
            $state === '40P01' => DatabaseErrorCode::Deadlock,
            $state === '57014' => DatabaseErrorCode::StatementTimeout,
            $state !== null && str_starts_with($state, '23') => DatabaseErrorCode::IntegrityViolation,
            $state !== null && str_starts_with($state, '08') => DatabaseErrorCode::ConnectionFailed,
            default => $fallback,
        };

        return new self($code, 'The database operation failed (' . $code->value . ').', $state);
    }

    /** True when the SQLSTATE belongs to class 08 (connection exception). */
    public function isConnectionFailure(): bool
    {
        return $this->sqlState !== null && str_starts_with($this->sqlState, '08');
    }

    /** True for the only two states that a retry can cure: 40001 and 40P01. */
    public function isRetryable(): bool
    {
        return $this->sqlState === '40001' || $this->sqlState === '40P01';
    }
}
