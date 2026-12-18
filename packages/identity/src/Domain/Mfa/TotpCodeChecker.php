<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Domain\Mfa;

use OTPHP\InternalClock;
use OTPHP\TOTP;

/**
 * Generates and checks TOTP codes (RFC 6238; ADR-025 section 6) with `spomky-labs/otphp`.
 *
 * Parameters are fixed for authenticator app compatibility: HMAC-SHA-1, 6 digits, 30-second steps, one step of
 * clock skew in both directions. otphp only computes the code of a given time; the time comes from the caller
 * (the injected kernel clock), and the search for the matching step is done here so that the caller learns WHICH
 * step matched. The caller needs the step for replay protection ({@see TotpRepository::advanceStep()}).
 * All candidate steps are always compared, with `hash_equals`, so the time of a check does not depend on which one matches.
 */
final class TotpCodeChecker
{
    public const int PERIOD = 30;
    public const int DIGITS = 6;

    /** Accepted steps before and after the current one. */
    public const int SKEW_STEPS = 1;

    /** Number of random bytes of a new secret (160 bits). */
    public const int SECRET_BYTES = 20;

    /**
     * Creates a random secret.
     *
     * @return string the secret as base32 text without padding (32 characters), as authenticator apps expect it
     */
    public function newSecret(): string
    {
        return TOTP::generate(new InternalClock(), self::SECRET_BYTES)->getSecret();
    }

    /**
     * The `otpauth://` URI for the QR code of an authenticator app.
     */
    public function provisioningUri(#[\SensitiveParameter] string $secret, string $label, string $issuer): string
    {
        if ($secret === '' || $label === '' || $issuer === '') {
            throw new \InvalidArgumentException('The secret, the label and the issuer must not be empty.');
        }
        $totp = TOTP::createFromSecret($secret, new InternalClock());
        $totp->setLabel($label);
        $totp->setIssuer($issuer);

        return $totp->getProvisioningUri();
    }

    /**
     * @return int|null the time step of the code (a step within the skew of `$now`), or null when the code is not valid
     */
    public function matchStep(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, \DateTimeImmutable $now): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/\A[0-9]{' . self::DIGITS . '}\z/D', $code) !== 1) {
            return null;
        }
        if ($secret === '') {
            return null;
        }
        $totp = TOTP::createFromSecret($secret, new InternalClock());
        $current = intdiv($now->getTimestamp(), self::PERIOD);
        $match = null;
        for ($step = $current - self::SKEW_STEPS; $step <= $current + self::SKEW_STEPS; ++$step) {
            if ($step < 0) {
                continue;
            }
            if (hash_equals($totp->at($step * self::PERIOD), $code)) {
                $match = $step;
            }
        }

        return $match;
    }
}
