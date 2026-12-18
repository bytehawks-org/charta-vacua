<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Domain;

use ChartaVacua\Identity\Domain\Mfa\TotpSecretCipher;
use ChartaVacua\Identity\Domain\Secret\SecretKey;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Tests\TestSecretKey;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TotpSecretCipher::class)]
final class TotpSecretCipherTest extends TestCase
{
    private const string SECRET = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private function cipher(?string $base64 = null): TotpSecretCipher
    {
        return new TotpSecretCipher(SecretKey::fromBase64($base64 ?? TestSecretKey::BASE64));
    }

    private static function assertUnreadable(\Closure $work): void
    {
        try {
            $work();
            self::fail('Expected IdentityException.');
        } catch (IdentityException $e) {
            self::assertSame(IdentityErrorCode::MfaSecretUnreadable, $e->identityCode);
            self::assertStringNotContainsString(self::SECRET, $e->getMessage() . json_encode($e->context(), JSON_THROW_ON_ERROR));
        }
    }

    #[Test]
    public function aSecretSurvivesARoundTripAndTheStoredValueHasTheDocumentedShape(): void
    {
        $stored = $this->cipher()->encrypt(self::SECRET);

        self::assertSame(TotpSecretCipher::STORED_LENGTH, strlen($stored));
        self::assertSame(72, strlen($stored));
        self::assertStringNotContainsString(self::SECRET, $stored);
        self::assertSame(self::SECRET, $this->cipher()->decrypt(TotpSecretCipher::KEY_ID, $stored));
    }

    #[Test]
    public function everyEncryptionUsesAFreshNonce(): void
    {
        $a = $this->cipher()->encrypt(self::SECRET);
        $b = $this->cipher()->encrypt(self::SECRET);

        self::assertNotSame($a, $b);
        self::assertNotSame(substr($a, 0, 24), substr($b, 0, 24));
    }

    #[Test]
    public function aTamperedCiphertextIsRejectedInEveryRegion(): void
    {
        $stored = $this->cipher()->encrypt(self::SECRET);

        foreach ([0, 23, 24, 40, 71] as $offset) {
            $tampered = $stored;
            $tampered[$offset] = chr(ord($tampered[$offset]) ^ 1);
            self::assertUnreadable(fn() => $this->cipher()->decrypt(TotpSecretCipher::KEY_ID, $tampered));
        }
    }

    #[Test]
    public function aDifferentApplicationKeyCannotReadTheSecret(): void
    {
        $stored = $this->cipher()->encrypt(self::SECRET);
        $other = base64_encode(str_repeat('k', 32));

        self::assertUnreadable(fn() => $this->cipher($other)->decrypt(TotpSecretCipher::KEY_ID, $stored));
    }

    #[Test]
    public function anUnknownKeyIdentifierIsRejected(): void
    {
        $stored = $this->cipher()->encrypt(self::SECRET);

        self::assertUnreadable(fn() => $this->cipher()->decrypt(2, $stored));
        self::assertUnreadable(fn() => $this->cipher()->decrypt(0, $stored));
    }

    #[Test]
    public function truncatedOrEmptyValuesAreRejected(): void
    {
        $stored = $this->cipher()->encrypt(self::SECRET);

        self::assertUnreadable(fn() => $this->cipher()->decrypt(TotpSecretCipher::KEY_ID, ''));
        self::assertUnreadable(fn() => $this->cipher()->decrypt(TotpSecretCipher::KEY_ID, substr($stored, 0, 24)));
        self::assertUnreadable(fn() => $this->cipher()->decrypt(TotpSecretCipher::KEY_ID, substr($stored, 0, 40)));
        self::assertUnreadable(fn() => $this->cipher()->decrypt(TotpSecretCipher::KEY_ID, str_repeat("\0", 72)));
    }

    #[Test]
    public function theCipherKeyIsASubkeyAndNotTheApplicationKey(): void
    {
        $key = SecretKey::fromBase64(TestSecretKey::BASE64);
        $stored = (new TotpSecretCipher($key))->encrypt(self::SECRET);

        // Opening with the throttle subkey (another purpose) must fail.
        self::assertFalse(sodium_crypto_secretbox_open(substr($stored, 24), substr($stored, 0, 24), $key->derive('throttle')));
        self::assertSame(self::SECRET, sodium_crypto_secretbox_open(substr($stored, 24), substr($stored, 0, 24), $key->derive(TotpSecretCipher::CONTEXT)));
    }
}
