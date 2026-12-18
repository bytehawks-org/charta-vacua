<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

/**
 * The start of a TOTP enrolment: the secret as base32 text and the `otpauth://` URI that holds it.
 * Both exist only here and in the response of the enrolment call; they are never stored in clear or logged.
 */
final readonly class TotpEnrolmentStart
{
    public function __construct(
        #[\SensitiveParameter]
        public string $secret,
        #[\SensitiveParameter]
        public string $otpauthUri,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function __debugInfo(): array
    {
        return ['secret' => '***', 'otpauthUri' => '***'];
    }
}
