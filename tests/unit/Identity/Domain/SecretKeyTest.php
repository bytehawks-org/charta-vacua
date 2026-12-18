<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Domain;

use ChartaVacua\Identity\Domain\Secret\SecretKey;
use ChartaVacua\Tests\TestSecretKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(SecretKey::class)]
final class SecretKeyTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidKeys(): iterable
    {
        yield 'empty' => [''];
        yield 'not base64' => ['not base64 at all!!'];
        yield '31 bytes' => [base64_encode(str_repeat('a', 31))];
        yield '33 bytes' => [base64_encode(str_repeat('a', 33))];
        yield 'no padding' => [rtrim(TestSecretKey::BASE64, '=')];
        yield 'url alphabet' => [strtr(base64_encode(str_repeat("\xfb", 32)), '+/', '-_')];
        yield 'surrounding whitespace' => [' ' . TestSecretKey::BASE64];
    }

    #[Test]
    #[DataProvider('invalidKeys')]
    public function anInvalidKeyIsRejectedWithoutEchoingIt(string $text): void
    {
        try {
            SecretKey::fromBase64($text);
            self::fail('Expected InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            self::assertStringNotContainsString($text === '' ? "\0" : $text, $e->getMessage());
        }
    }

    #[Test]
    public function aKeyOf32BytesIsAccepted(): void
    {
        $key = SecretKey::fromBase64(TestSecretKey::BASE64);

        self::assertSame(32, strlen($key->derive('throttle')));
    }

    #[Test]
    public function derivationIsDeterministicAndSeparatedByContext(): void
    {
        $key = SecretKey::fromBase64(TestSecretKey::BASE64);
        $other = SecretKey::fromBase64(base64_encode(str_repeat('z', 32)));

        self::assertSame($key->derive('throttle'), $key->derive('throttle'));
        self::assertNotSame($key->derive('throttle'), $key->derive('totp-secret'));
        self::assertNotSame($key->derive('throttle'), $other->derive('throttle'));
        self::assertNotSame(base64_decode(TestSecretKey::BASE64, true), $key->derive('throttle'));
    }

    #[Test]
    #[DataProvider('invalidContexts')]
    public function aBadContextLabelIsRejected(string $context): void
    {
        $this->expectException(\InvalidArgumentException::class);

        SecretKey::fromBase64(TestSecretKey::BASE64)->derive($context);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidContexts(): iterable
    {
        yield 'empty' => [''];
        yield 'upper case' => ['Throttle'];
        yield 'space' => ['a b'];
        yield 'too long' => [str_repeat('a', 65)];
    }

    #[Test]
    public function theBytesNeverAppearInDumpsOrSerialization(): void
    {
        $key = SecretKey::fromBase64(TestSecretKey::BASE64);
        $raw = base64_decode(TestSecretKey::BASE64, true);

        ob_start();
        var_dump($key);
        $dump = (string) ob_get_clean();
        $printed = print_r($key, true);
        $exported = var_export($key, true);

        foreach ([$dump, $printed, $exported] as $text) {
            self::assertStringNotContainsString($raw, $text);
            self::assertStringNotContainsString(TestSecretKey::BASE64, $text);
        }
        self::assertStringContainsString('***', $dump);

        $this->expectException(\LogicException::class);
        serialize($key);
    }
}
