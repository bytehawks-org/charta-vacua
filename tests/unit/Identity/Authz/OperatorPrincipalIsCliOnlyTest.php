<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Authz;

use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PublicOperations;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The operator principal holds every permission, so no HTTP code path may build it (ADR-026 section 3).
 * The check reads the sources: only the CLI presentation layer and the Principal itself may build it; the authorizer, the enrolment policy and the audit actor mapper only compare the kind.
 */
#[CoversClass(Principal::class)]
#[CoversClass(PublicOperations::class)]
final class OperatorPrincipalIsCliOnlyTest extends TestCase
{
    #[Test]
    public function noCodeOutsideTheCliLayerCreatesAnOperatorOrACliPrincipal(): void
    {
        $root = dirname(__DIR__, 4) . '/packages';
        $offenders = [];
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($files as $file) {
            \assert($file instanceof \SplFileInfo);
            $path = $file->getPathname();
            if ($file->getExtension() !== 'php') {
                continue;
            }
            $relative = substr($path, strlen($root) + 1);
            $allowed = in_array($relative, ['identity/src/Auth/Principal.php', 'identity/src/Auth/PrincipalKind.php', 'identity/src/Authz/RbacAuthorizer.php', 'identity/src/Application/MfaEnrolmentPolicy.php', 'identity/src/Audit/AuditActor.php'], true)
                || str_starts_with($relative, 'identity/src/Presentation/Cli/')
                || $relative === 'content/src/Presentation/Cli/ContentCommand.php';
            $code = (string) file_get_contents($path);
            if (!$allowed && preg_match('/Principal::operator\(|PrincipalKind::Cli/', $code) === 1) {
                $offenders[] = $relative;
            }
        }

        self::assertSame([], $offenders);
    }

    #[Test]
    public function theAuthenticatorsBuildUserAndTokenPrincipalsOnly(): void
    {
        $auth = dirname(__DIR__, 4) . '/packages/identity/src/Auth';
        foreach (['SessionAuthenticator.php', 'TokenAuthenticator.php', 'ChainAuthenticator.php'] as $file) {
            $code = (string) file_get_contents($auth . '/' . $file);
            self::assertStringNotContainsString('PrincipalKind::Cli', $code, $file);
            self::assertStringNotContainsString('operator(', $code, $file);
        }
    }

    #[Test]
    public function theEnrolmentAllowListHoldsOnlyEnrolmentSessionLogoutAndPasswordOperations(): void
    {
        self::assertTrue(PublicOperations::isAllowedWhileMfaEnrolmentRequired('POST', '/api/v1/auth/mfa/totp'));
        self::assertTrue(PublicOperations::isAllowedWhileMfaEnrolmentRequired('POST', '/api/v1/auth/mfa/totp/confirm'));
        self::assertTrue(PublicOperations::isAllowedWhileMfaEnrolmentRequired('GET', '/api/v1/auth/session'));
        self::assertTrue(PublicOperations::isAllowedWhileMfaEnrolmentRequired('POST', '/api/v1/auth/logout'));
        self::assertTrue(PublicOperations::isAllowedWhileMfaEnrolmentRequired('POST', '/api/v1/auth/password'));
        self::assertFalse(PublicOperations::isAllowedWhileMfaEnrolmentRequired('GET', '/api/v1/contents'));
        self::assertFalse(PublicOperations::isAllowedWhileMfaEnrolmentRequired('POST', '/api/v1/auth/tokens'));
        self::assertFalse(PublicOperations::isAllowedWhileMfaEnrolmentRequired('POST', '/api/v1/auth/mfa'));
        self::assertFalse(PublicOperations::isAllowedWhileMfaEnrolmentRequired('POST', '/api/v1/auth/logout-all'));
    }
}
