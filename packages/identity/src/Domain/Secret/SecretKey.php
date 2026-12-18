<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Secret;

/**
 * The application secret key `app.secret_key` (ADR-025 sections 6, 7, 9): 32
 * random bytes, given as base64 in the environment only.
 *
 * The bytes never leave the object. Other code gets purpose-bound subkeys
 * from {@see self::derive()}, so one leak of a subkey does not expose the
 * key or the other purposes. The object cannot be printed, dumped,
 * serialized or cloned into a readable form: there is no `__toString`,
 * `__debugInfo` hides the bytes, and serialization is refused.
 */
final class SecretKey
{
    public const int LENGTH = 32;

    /** Prefix of every derivation context: it separates this use from any other HMAC use of the key. */
    private const string CONTEXT_PREFIX = 'charta-vacua/identity/v1/';

    /**
     * @var \Closure(): string returns the key bytes. The bytes sit in a closure and not in a property on purpose:
     *                         `var_export()` and `(array)` show properties, but they do not show the variables a closure captured.
     */
    private readonly \Closure $reveal;

    private function __construct(#[\SensitiveParameter] string $bytes)
    {
        $this->reveal = static fn(): string => $bytes;
    }

    /**
     * Parses the canonical base64 text (with padding) of exactly 32 bytes.
     *
     * @throws \InvalidArgumentException when the text is not canonical base64 or has another length; the message never holds the text
     */
    public static function fromBase64(#[\SensitiveParameter] string $encoded): self
    {
        $bytes = base64_decode($encoded, true);
        if ($bytes === false || strlen($bytes) !== self::LENGTH || base64_encode($bytes) !== $encoded) {
            throw new \InvalidArgumentException('The secret key must be base64 text of exactly 32 bytes.');
        }

        return new self($bytes);
    }

    /**
     * Derives a 32-byte subkey bound to a purpose (HMAC-SHA-256 of the context under the key).
     * The same context always gives the same subkey; different contexts give unrelated subkeys.
     *
     * @param string $context purpose label, `[a-z0-9._-]{1,64}`, for example `throttle` or `totp-secret`
     *
     * @return string 32 raw bytes
     *
     * @throws \InvalidArgumentException when the context label is not valid
     */
    public function derive(string $context): string
    {
        if (preg_match('/\A[a-z0-9._-]{1,64}\z/D', $context) !== 1) {
            throw new \InvalidArgumentException('Invalid key derivation context.');
        }

        return hash_hmac('sha256', self::CONTEXT_PREFIX . $context, ($this->reveal)(), true);
    }

    /**
     * @return array<string, string>
     */
    public function __debugInfo(): array
    {
        return ['key' => '***'];
    }

    /**
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        throw new \LogicException('The secret key cannot be serialized.');
    }
}
