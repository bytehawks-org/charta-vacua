<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Mfa;

use ChartaVacua\Identity\Domain\Secret\SecretKey;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;

/**
 * Encrypts TOTP secrets with libsodium `crypto_secretbox` (ADR-025 section 6).
 *
 * The encryption key is the subkey of `app.secret_key` for the purpose `identity.totp`, so the application key
 * itself is never used as a cipher key. Stored value: 24-byte random nonce followed by the box (ciphertext and a
 * 16-byte authentication tag). The key identifier is stored beside it (column `key_id`), so that a later key rotation
 * can find the right key; only {@see self::KEY_ID} exists today.
 *
 * Any failure to open a box (wrong key, tampered or truncated data, unknown key identifier) is one
 * `identity.mfa.secret_unreadable` error that carries no data. The operator recovers with `user:mfa:reset`.
 */
final readonly class TotpSecretCipher
{
    /** Identifier of the current key generation. */
    public const int KEY_ID = 1;

    /** Purpose label of the subkey. */
    public const string CONTEXT = 'identity.totp';

    /** Length of a stored value for a 32-character secret: nonce + secret + tag. */
    public const int STORED_LENGTH = \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + 32 + \SODIUM_CRYPTO_SECRETBOX_MACBYTES;

    public function __construct(private SecretKey $key) {}

    /**
     * @return string nonce followed by the box, binary
     */
    public function encrypt(#[\SensitiveParameter] string $secret): string
    {
        $subkey = $this->key->derive(self::CONTEXT);
        $nonce = random_bytes(\SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $box = sodium_crypto_secretbox($secret, $nonce, $subkey);
        sodium_memzero($subkey);

        return $nonce . $box;
    }

    /**
     * @throws IdentityException `identity.mfa.secret_unreadable`
     */
    public function decrypt(int $keyId, string $stored): string
    {
        $unreadable = new IdentityException(IdentityErrorCode::MfaSecretUnreadable, 'The TOTP secret cannot be read.');
        if ($keyId !== self::KEY_ID || strlen($stored) <= \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + \SODIUM_CRYPTO_SECRETBOX_MACBYTES) {
            throw $unreadable;
        }
        $subkey = $this->key->derive(self::CONTEXT);
        $plain = sodium_crypto_secretbox_open(
            substr($stored, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($stored, 0, \SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $subkey,
        );
        sodium_memzero($subkey);
        if ($plain === false) {
            throw $unreadable;
        }

        return $plain;
    }
}
