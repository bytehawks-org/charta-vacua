<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Database;

use ChartaVacua\Database\DatabaseErrorCode;
use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\Dialect;
use ChartaVacua\Database\RetryPolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Dialect::class)]
#[CoversClass(RetryPolicy::class)]
#[CoversClass(DatabaseException::class)]
final class DialectTest extends TestCase
{
    #[Test]
    public function quotesAPlainName(): void
    {
        self::assertSame('"cv_content_item"', (new Dialect())->quoteIdentifier('cv_content_item'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badIdentifiers(): iterable
    {
        yield 'quote' => ['a"b'];
        yield 'semicolon' => ['a;drop table x'];
        yield 'space' => ['a b'];
        yield 'dot' => ['schema.table'];
        yield 'leading digit' => ['1a'];
        yield 'empty' => [''];
        yield 'too long' => [str_repeat('a', 64)];
        yield 'non ascii' => ['città'];
    }

    #[Test]
    #[DataProvider('badIdentifiers')]
    public function rejectsAnythingButAPlainName(string $identifier): void
    {
        try {
            (new Dialect())->quoteIdentifier($identifier);
            self::fail('Expected DatabaseException.');
        } catch (DatabaseException $e) {
            self::assertSame(DatabaseErrorCode::InvalidIdentifier, $e->errorCode);
        }
    }

    #[Test]
    public function retryPolicyDefaultsAndCeilings(): void
    {
        $p = new RetryPolicy();

        self::assertSame([3, 20, 200], [$p->maxAttempts, $p->baseDelayMs, $p->maxDelayMs]);
        self::assertSame([20, 40, 80, 160, 200, 200], array_map($p->delayCeilingMs(...), [1, 2, 3, 4, 5, 6]));
        self::assertSame(200, $p->delayCeilingMs(1000));
    }

    #[Test]
    public function retryPolicyRejectsNonsense(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new RetryPolicy(0);
    }

    /**
     * @return iterable<string, array{?string, DatabaseErrorCode}>
     */
    public static function states(): iterable
    {
        yield 'serialization' => ['40001', DatabaseErrorCode::SerializationFailure];
        yield 'deadlock' => ['40P01', DatabaseErrorCode::Deadlock];
        yield 'timeout' => ['57014', DatabaseErrorCode::StatementTimeout];
        yield 'unique' => ['23505', DatabaseErrorCode::IntegrityViolation];
        yield 'connection' => ['08006', DatabaseErrorCode::ConnectionFailed];
        yield 'syntax' => ['42601', DatabaseErrorCode::QueryFailed];
        yield 'none' => [null, DatabaseErrorCode::QueryFailed];
        yield 'garbage' => ['not a state', DatabaseErrorCode::QueryFailed];
    }

    #[Test]
    #[DataProvider('states')]
    public function mapsSqlStatesToCodes(?string $state, DatabaseErrorCode $expected): void
    {
        $e = DatabaseException::fromSqlState($state);

        self::assertSame($expected, $e->errorCode);
        self::assertSame($state === 'not a state' ? null : $state, $e->sqlState);
        self::assertSame($e->sqlState === null ? [] : ['sqlstate' => $e->sqlState], $e->context());
    }

    #[Test]
    public function onlyTheTwoStatesAreRetryable(): void
    {
        self::assertTrue(DatabaseException::fromSqlState('40001')->isRetryable());
        self::assertTrue(DatabaseException::fromSqlState('40P01')->isRetryable());
        self::assertFalse(DatabaseException::fromSqlState('23505')->isRetryable());
        self::assertFalse(DatabaseException::fromSqlState('08006')->isRetryable());
    }
}
