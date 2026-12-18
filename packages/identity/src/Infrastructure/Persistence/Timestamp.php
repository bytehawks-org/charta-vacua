<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Infrastructure\Persistence;

/**
 * Conversion of instants to and from PostgreSQL `timestamptz` text. The
 * runtime session time zone is UTC (see the database package).
 */
final class Timestamp
{
    private function __construct() {}

    /** Text to bind with `CAST(:name AS timestamptz)`; microsecond precision, UTC. */
    public static function toSql(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u') . '+00';
    }

    public static function fromSql(string $text): \DateTimeImmutable
    {
        return new \DateTimeImmutable($text);
    }

    public static function fromNullableSql(string|int|float|bool|null $text): ?\DateTimeImmutable
    {
        return $text === null ? null : new \DateTimeImmutable((string) $text);
    }
}
