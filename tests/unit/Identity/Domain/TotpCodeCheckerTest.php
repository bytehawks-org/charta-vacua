<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Domain;

use ChartaVacua\Identity\Domain\Mfa\TotpCodeChecker;
use OTPHP\InternalClock;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(TotpCodeChecker::class)]
final class TotpCodeCheckerTest extends TestCase
{
    /** RFC 6238 test secret ("12345678901234567890") as base32. */
    private const string RFC_SECRET = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';

    private const int T0 = 1_800_000_000;

    private static function at(int $timestamp): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('UTC'));
    }

    private static function code(string $secret, int $timestamp): string
    {
        return TOTP::createFromSecret($secret === '' ? 'A' : $secret, new InternalClock())->at(max(0, $timestamp));
    }

    #[Test]
    public function theRfc6238VectorIsAccepted(): void
    {
        // RFC 6238 appendix B, SHA-1, T = 59: 94287082 with 8 digits, so 287082 with 6 digits; step 1.
        self::assertSame(1, (new TotpCodeChecker())->matchStep(self::RFC_SECRET, '287082', self::at(59)));
        // T = 1111111109: 07081804 -> 081804; step 37037036.
        self::assertSame(37037036, (new TotpCodeChecker())->matchStep(self::RFC_SECRET, '081804', self::at(1111111109)));
    }

    #[Test]
    public function theCodeOfTheCurrentStepMatchesAndReportsItsStep(): void
    {
        $checker = new TotpCodeChecker();
        $secret = $checker->newSecret();

        self::assertSame(intdiv(self::T0, 30), $checker->matchStep($secret, self::code($secret, self::T0), self::at(self::T0)));
    }

    #[Test]
    public function oneStepOfSkewIsAcceptedInBothDirections(): void
    {
        $checker = new TotpCodeChecker();
        $secret = $checker->newSecret();
        $step = intdiv(self::T0, 30);

        self::assertSame($step - 1, $checker->matchStep($secret, self::code($secret, self::T0 - 30), self::at(self::T0)));
        self::assertSame($step + 1, $checker->matchStep($secret, self::code($secret, self::T0 + 30), self::at(self::T0)));
    }

    #[Test]
    public function twoStepsOfSkewAreRejected(): void
    {
        $checker = new TotpCodeChecker();
        $secret = $checker->newSecret();

        self::assertNull($checker->matchStep($secret, self::code($secret, self::T0 - 60), self::at(self::T0)));
        self::assertNull($checker->matchStep($secret, self::code($secret, self::T0 + 60), self::at(self::T0)));
        self::assertNull($checker->matchStep($secret, self::code($secret, self::T0 - 90), self::at(self::T0)));
    }

    #[Test]
    public function theWindowFollowsTheGivenClockAtTheStepBoundary(): void
    {
        $checker = new TotpCodeChecker();
        $secret = $checker->newSecret();
        $boundary = (intdiv(self::T0, 30) + 1) * 30;
        // The code of step S-1 (S is the step that ends at the boundary) is valid up to the last second of step S, and not from step S+1 on.
        $old = self::code($secret, $boundary - 60);

        self::assertNotNull($checker->matchStep($secret, $old, self::at($boundary - 1)));
        self::assertNull($checker->matchStep($secret, $old, self::at($boundary)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function malformedCodes(): iterable
    {
        yield 'empty' => [''];
        yield 'five digits' => ['12345'];
        yield 'seven digits' => ['1234567'];
        yield 'letters' => ['abcdef'];
        yield 'signed' => ['+12345'];
        yield 'with dash' => ['123-456'];
        yield 'trailing newline' => ["287082\n\n x"];
        yield 'unicode digits' => ['２８７０８２'];
    }

    #[Test]
    #[DataProvider('malformedCodes')]
    public function malformedCodesNeverMatch(string $code): void
    {
        self::assertNull((new TotpCodeChecker())->matchStep(self::RFC_SECRET, $code, self::at(59)));
    }

    #[Test]
    public function spacesInsideAGroupedCodeAreIgnored(): void
    {
        self::assertSame(1, (new TotpCodeChecker())->matchStep(self::RFC_SECRET, '287 082', self::at(59)));
        self::assertSame(1, (new TotpCodeChecker())->matchStep(self::RFC_SECRET, " 287082\t", self::at(59)));
    }

    #[Test]
    public function anEmptySecretNeverMatches(): void
    {
        self::assertNull((new TotpCodeChecker())->matchStep('', '287082', self::at(59)));
    }

    #[Test]
    public function aNewSecretIsTwentyRandomBytesAsBase32(): void
    {
        $checker = new TotpCodeChecker();
        $a = $checker->newSecret();
        $b = $checker->newSecret();

        self::assertNotSame($a, $b);
        self::assertMatchesRegularExpression('/\A[A-Z2-7]{32}\z/D', $a);
    }

    #[Test]
    public function theProvisioningUriUsesTheDocumentedParameters(): void
    {
        $uri = (new TotpCodeChecker())->provisioningUri(self::RFC_SECRET, 'alice', 'Charta Vacua');

        self::assertStringStartsWith('otpauth://totp/Charta%20Vacua%3Aalice?', $uri);
        self::assertStringContainsString('secret=' . self::RFC_SECRET, $uri);
        self::assertStringContainsString('issuer=Charta%20Vacua', $uri);
        // Defaults (SHA-1, 6 digits, 30 seconds) are left out of the URI on purpose: authenticator apps assume them.
        self::assertStringNotContainsString('period=', $uri);
    }

    #[Test]
    public function theEpochHasNoStepBeforeItAndDoesNotThrow(): void
    {
        // At time 0 only steps 0 and 1 exist in the window; step 1 holds the RFC code.
        self::assertSame(1, (new TotpCodeChecker())->matchStep(self::RFC_SECRET, '287082', self::at(0)));
        self::assertNull((new TotpCodeChecker())->matchStep(self::RFC_SECRET, '000000', self::at(0)));
    }
}
