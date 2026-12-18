<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Database\Audit;

use ChartaVacua\Database\Audit\AuditCursor;
use ChartaVacua\Database\Uuid;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(AuditCursor::class)]
final class AuditCursorTest extends TestCase
{
    private static function b64(string $json): string
    {
        return rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    }

    #[Test]
    public function aCursorSurvivesAnEncodeDecodeRoundTripWithMicroseconds(): void
    {
        $id = Uuid::generate();
        $cursor = new AuditCursor(new \DateTimeImmutable('2026-12-18T10:00:00.123456+02:00'), $id);

        $decoded = AuditCursor::decode($cursor->encode());

        self::assertSame('2026-12-18T08:00:00.123456Z', $decoded->occurredAt->format('Y-m-d\TH:i:s.u\Z'));
        self::assertTrue($decoded->id->equals($id));
        self::assertMatchesRegularExpression('/\A[A-Za-z0-9_-]+\z/', $cursor->encode());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalid(): iterable
    {
        yield 'empty' => [''];
        yield 'not base64' => ['***'];
        yield 'not json' => [self::b64('plain text')];
        yield 'json list' => [self::b64('[1,2]')];
        yield 'missing id' => [self::b64('{"t":"2026-12-18T10:00:00.000000Z"}')];
        yield 'extra member' => [self::b64('{"t":"2026-12-18T10:00:00.000000Z","i":"0198d5f0-0000-7000-8000-000000000000","x":1}')];
        yield 'bad id' => [self::b64('{"t":"2026-12-18T10:00:00.000000Z","i":"not-a-uuid"}')];
        yield 'bad instant' => [self::b64('{"t":"yesterday","i":"0198d5f0-0000-7000-8000-000000000000"}')];
        yield 'impossible date' => [self::b64('{"t":"2026-02-31T10:00:00.000000Z","i":"0198d5f0-0000-7000-8000-000000000000"}')];
        yield 'numbers' => [self::b64('{"t":1,"i":2}')];
        yield 'too long' => [str_repeat('A', 201)];
        yield 'sql' => ["1'; DROP TABLE x; --"];
    }

    #[Test]
    #[DataProvider('invalid')]
    public function aForgedCursorIsRejected(string $text): void
    {
        $this->expectException(\InvalidArgumentException::class);

        AuditCursor::decode($text);
    }
}
