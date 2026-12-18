<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Identity\Application\IdentityUseCases;
use ChartaVacua\Identity\Application\ResetTokens;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\PasswordPolicyException;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/IdentityDatabase.php';
require_once __DIR__ . '/IdentityKit.php';
require_once __DIR__ . '/../kernel/Support.php';

/**
 * The identity use cases on a real engine (ADR-025 sections 2 and 9): every use case owns its transaction.
 * Concrete classes name the engine.
 */
abstract class IdentityUseCaseCases extends TestCase
{
    private const string PASSWORD = 'correct horse battery staple';
    private const string NEW_PASSWORD = 'another long passphrase 42';

    private static ?IdentityDatabase $db = null;

    private FixedClock $clock;
    private RecordingRevoker $revoker;
    private IdentityUseCases $uc;

    abstract protected static function dsnVariable(): string;

    public static function setUpBeforeClass(): void
    {
        self::$db = IdentityDatabase::create(static::dsnVariable());
    }

    public static function tearDownAfterClass(): void
    {
        self::$db?->drop();
        self::$db = null;
    }

    protected function setUp(): void
    {
        self::db()->clear();
        $this->clock = new FixedClock(new \DateTimeImmutable('2026-12-15T10:00:00+00:00'));
        $this->revoker = new RecordingRevoker();
        $this->uc = IdentityKit::useCases(self::db()->connection(), $this->clock, $this->revoker);
    }

    private static function db(): IdentityDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    private static function connection(): PdoConnection
    {
        return self::db()->connection();
    }

    private static function failure(\Closure $work): IdentityException
    {
        try {
            $work();
        } catch (IdentityException $e) {
            return $e;
        }
        self::fail('Expected IdentityException.');
    }

    private static function usedAt(): mixed
    {
        $row = self::connection()->fetchOne('SELECT used_at FROM cv_identity_password_reset');
        self::assertNotNull($row);

        return $row['used_at'];
    }

    private static function hashOf(string $username): ?string
    {
        $row = self::connection()->fetchOne('SELECT password_hash FROM cv_identity_user WHERE username = :u', ['u' => $username]);

        return $row === null || $row['password_hash'] === null ? null : (string) $row['password_hash'];
    }

    // ---------------------------------------------------------------- CreateUser

    #[Test]
    public function createUserStoresAnArgon2idHashAndNormalizesInput(): void
    {
        $user = $this->uc->createUser->execute('Alice', 'Alice@Example.COM', 'Alice A.', self::PASSWORD);

        self::assertSame('alice', $user->username->value);
        $row = self::connection()->fetchOne('SELECT username, email, display_name, status, password_hash FROM cv_identity_user WHERE id = :id', ['id' => $user->id]);
        self::assertNotNull($row);
        self::assertSame('alice', $row['username']);
        self::assertSame('alice@example.com', $row['email']);
        self::assertSame('Alice A.', $row['display_name']);
        self::assertSame('active', $row['status']);
        self::assertStringStartsWith('$argon2id$', (string) $row['password_hash']);
        self::assertTrue(password_verify(self::PASSWORD, (string) $row['password_hash']));
        self::assertStringNotContainsString(self::PASSWORD, (string) $row['password_hash']);
    }

    #[Test]
    public function aUserWithoutAPasswordHasNoHash(): void
    {
        $user = $this->uc->createUser->execute('bob');

        self::assertFalse($user->hasPassword());
        self::assertNull(self::hashOf('bob'));
        self::assertSame('bob', $this->uc->getUser->execute('bob')->displayName, 'The display name defaults to the username.');
    }

    #[Test]
    public function aDuplicateUsernameOrEmailIsRejected(): void
    {
        $this->uc->createUser->execute('alice', 'alice@example.com');

        self::assertSame(IdentityErrorCode::UserUsernameTaken, self::failure(fn() => $this->uc->createUser->execute('ALICE'))->identityCode);
        self::assertSame(IdentityErrorCode::UserEmailTaken, self::failure(fn() => $this->uc->createUser->execute('bob', 'ALICE@example.com'))->identityCode);
        self::assertCount(1, $this->uc->listUsers->execute());
    }

    #[Test]
    public function invalidInputIsRejectedBeforeAnyWrite(): void
    {
        self::assertSame(IdentityErrorCode::UserInvalidUsername, self::failure(fn() => $this->uc->createUser->execute('a'))->identityCode);
        self::assertSame(IdentityErrorCode::UserInvalidEmail, self::failure(fn() => $this->uc->createUser->execute('alice', 'nope'))->identityCode);
        self::assertSame(IdentityErrorCode::UserInvalidDisplayName, self::failure(fn() => $this->uc->createUser->execute('alice', null, "bad\x07name"))->identityCode);
        self::assertSame(IdentityErrorCode::UserInvalidDisplayName, self::failure(fn() => $this->uc->createUser->execute('alice', null, str_repeat('x', 201)))->identityCode);
        self::assertSame([], $this->uc->listUsers->execute());
    }

    #[Test]
    public function aPolicyViolationCreatesNothingAndNeverEchoesThePassword(): void
    {
        $e = self::failure(fn() => $this->uc->createUser->execute('alice', null, null, 'short'));

        self::assertInstanceOf(PasswordPolicyException::class, $e);
        self::assertSame([IdentityErrorCode::PasswordTooShort], $e->violations);
        self::assertStringNotContainsString('short', $e->getMessage() . json_encode($e->context()));
        self::assertSame([], $this->uc->listUsers->execute());
    }

    // ----------------------------------------------------------------- SetPassword

    #[Test]
    public function setPasswordReplacesTheHashAndRevokesCredentials(): void
    {
        $user = $this->uc->createUser->execute('alice', null, null, self::PASSWORD);
        $old = self::hashOf('alice');
        $this->clock->advance(60);

        $this->uc->setPassword->execute('alice', self::NEW_PASSWORD);

        $new = self::hashOf('alice');
        self::assertNotSame($old, $new);
        self::assertTrue(password_verify(self::NEW_PASSWORD, (string) $new));
        self::assertSame([$user->id->toString()], $this->revoker->revoked);
        $row = self::connection()->fetchOne("SELECT password_changed_at = TIMESTAMPTZ '2026-12-15 10:01:00+00' AS ok FROM cv_identity_user WHERE username = 'alice'");
        self::assertTrue($row['ok'] ?? false);
    }

    #[Test]
    public function setPasswordChecksThePolicyAndTheUser(): void
    {
        $this->uc->createUser->execute('alice', null, null, self::PASSWORD);
        $old = self::hashOf('alice');

        $e = self::failure(fn() => $this->uc->setPassword->execute('alice', 'alice'));
        self::assertInstanceOf(PasswordPolicyException::class, $e);
        self::assertSame([IdentityErrorCode::PasswordTooShort, IdentityErrorCode::PasswordEqualsUsername], $e->violations);
        self::assertSame($old, self::hashOf('alice'));
        self::assertSame([], $this->revoker->revoked);

        self::assertSame(IdentityErrorCode::UserNotFound, self::failure(fn() => $this->uc->setPassword->execute('ghost', self::NEW_PASSWORD))->identityCode);
    }

    #[Test]
    public function setPasswordGivesAPasswordToAUserWithoutOne(): void
    {
        $this->uc->createUser->execute('alice');

        $this->uc->setPassword->execute('alice', self::PASSWORD);

        self::assertTrue(password_verify(self::PASSWORD, (string) self::hashOf('alice')));
    }

    // ----------------------------------------------------------------- DisableUser

    #[Test]
    public function disableUserSetsTheStatusAndRevokes(): void
    {
        $user = $this->uc->createUser->execute('alice', null, null, self::PASSWORD);

        $this->uc->disableUser->execute('alice');
        $this->uc->disableUser->execute('alice'); // Idempotent.

        self::assertFalse($this->uc->getUser->execute('alice')->isActive());
        self::assertSame([$user->id->toString(), $user->id->toString()], $this->revoker->revoked);
        self::assertSame(IdentityErrorCode::UserNotFound, self::failure(fn() => $this->uc->disableUser->execute('ghost'))->identityCode);
    }

    #[Test]
    public function aFailingRevokerRollsBackTheDisable(): void
    {
        $this->uc->createUser->execute('alice', null, null, self::PASSWORD);
        $failing = IdentityKit::useCases(self::connection(), $this->clock, new RecordingRevoker(fail: true));

        try {
            $failing->disableUser->execute('alice');
            self::fail('Expected the revoker failure.');
        } catch (\RuntimeException) {
            self::assertTrue($this->uc->getUser->execute('alice')->isActive());
        }
    }

    // ----------------------------------------------------- IssuePasswordResetToken

    #[Test]
    public function issuingStoresOnlyTheHashAndExpiresInOneHour(): void
    {
        $user = $this->uc->createUser->execute('alice', null, null, self::PASSWORD);

        $issued = $this->uc->issueResetToken->execute('alice');

        self::assertTrue(ResetTokens::hasValidFormat($issued->token));
        self::assertSame('2026-12-15T11:00:00+00:00', $issued->expiresAt->format(\DATE_ATOM));
        $rows = self::connection()->fetchAll("SELECT encode(token_hash, 'hex') AS h, used_at, issued_by_kind, issued_by, expires_at - created_at = interval '1 hour' AS one_hour FROM cv_identity_password_reset WHERE user_id = :u", ['u' => $user->id]);
        self::assertCount(1, $rows);
        self::assertSame(hash('sha256', $issued->token), $rows[0]['h']);
        self::assertNotSame($issued->token, $rows[0]['h']);
        self::assertNull($rows[0]['used_at']);
        self::assertSame('cli', $rows[0]['issued_by_kind']);
        self::assertNull($rows[0]['issued_by']);
        self::assertTrue($rows[0]['one_hour']);
        $raw = json_encode(self::connection()->fetchAll('SELECT id, user_id, created_at, expires_at, used_at, issued_by_kind, issued_by, encode(token_hash, \'hex\') AS token_hash FROM cv_identity_password_reset'));
        self::assertIsString($raw);
        self::assertStringNotContainsString($issued->token, $raw);
    }

    #[Test]
    public function aTokenIssuedByAnAdministratorRecordsTheIssuer(): void
    {
        $admin = $this->uc->createUser->execute('admin', null, null, self::PASSWORD);
        $this->uc->createUser->execute('alice');

        $this->uc->issueResetToken->execute('alice', $admin->id);

        $row = self::connection()->fetchOne('SELECT issued_by_kind, issued_by FROM cv_identity_password_reset');
        self::assertSame('user', $row['issued_by_kind'] ?? null);
        self::assertSame($admin->id->toString(), $row['issued_by'] ?? null);
    }

    #[Test]
    public function aTokenIsRefusedForAnUnknownOrDisabledUser(): void
    {
        $this->uc->createUser->execute('alice', null, null, self::PASSWORD);
        $this->uc->disableUser->execute('alice');

        self::assertSame(IdentityErrorCode::UserDisabled, self::failure(fn() => $this->uc->issueResetToken->execute('alice'))->identityCode);
        self::assertSame(IdentityErrorCode::UserNotFound, self::failure(fn() => $this->uc->issueResetToken->execute('ghost'))->identityCode);
        self::assertSame(0, (int) (self::connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_password_reset')['n'] ?? -1));
    }

    // --------------------------------------------------- RedeemPasswordResetToken

    #[Test]
    public function redeemingSetsThePasswordMarksTheTokenUsedAndRevokes(): void
    {
        $user = $this->uc->createUser->execute('alice', null, null, self::PASSWORD);
        $issued = $this->uc->issueResetToken->execute('alice');
        $this->clock->advance(600);

        $this->uc->redeemResetToken->execute($issued->token, self::NEW_PASSWORD);

        self::assertTrue(password_verify(self::NEW_PASSWORD, (string) self::hashOf('alice')));
        self::assertFalse(password_verify(self::PASSWORD, (string) self::hashOf('alice')));
        $row = self::connection()->fetchOne("SELECT used_at = TIMESTAMPTZ '2026-12-15 10:10:00+00' AS ok FROM cv_identity_password_reset");
        self::assertTrue($row['ok'] ?? false);
        self::assertSame([$user->id->toString()], $this->revoker->revoked);
    }

    #[Test]
    public function aTokenWorksOnceOnly(): void
    {
        $this->uc->createUser->execute('alice', null, null, self::PASSWORD);
        $issued = $this->uc->issueResetToken->execute('alice');
        $this->uc->redeemResetToken->execute($issued->token, self::NEW_PASSWORD);

        $e = self::failure(fn() => $this->uc->redeemResetToken->execute($issued->token, 'yet another long passphrase'));

        self::assertSame(IdentityErrorCode::ResetInvalidToken, $e->identityCode);
        self::assertTrue(password_verify(self::NEW_PASSWORD, (string) self::hashOf('alice')));
    }

    #[Test]
    public function aTokenExpiresAfterOneHour(): void
    {
        $this->uc->createUser->execute('alice', null, null, self::PASSWORD);
        $issued = $this->uc->issueResetToken->execute('alice');
        $old = self::hashOf('alice');

        $this->clock->advance(3600); // Exactly the expiry instant: no longer valid.
        self::assertSame(IdentityErrorCode::ResetInvalidToken, self::failure(fn() => $this->uc->redeemResetToken->execute($issued->token, self::NEW_PASSWORD))->identityCode);
        self::assertSame($old, self::hashOf('alice'));

        // One second before the expiry works (a fresh token).
        $this->clock->advance(10);
        $second = $this->uc->issueResetToken->execute('alice');
        $this->clock->advance(3599);
        $this->uc->redeemResetToken->execute($second->token, self::NEW_PASSWORD);
        self::assertTrue(password_verify(self::NEW_PASSWORD, (string) self::hashOf('alice')));
    }

    #[Test]
    public function everyInvalidTokenGivesTheSameFailure(): void
    {
        $this->uc->createUser->execute('alice', null, null, self::PASSWORD);
        $used = $this->uc->issueResetToken->execute('alice');
        $this->uc->redeemResetToken->execute($used->token, self::NEW_PASSWORD);
        $expired = $this->uc->issueResetToken->execute('alice');
        $this->clock->advance(7200);
        $this->uc->createUser->execute('bob', null, null, self::PASSWORD);
        $forDisabled = $this->uc->issueResetToken->execute('bob');
        $this->uc->disableUser->execute('bob');

        $cases = [
            'unknown' => ResetTokens::generate(),
            'malformed' => 'not a token',
            'empty' => '',
            'used' => $used->token,
            'expired' => $expired->token,
            'disabled user' => $forDisabled->token,
        ];
        $seen = [];
        foreach ($cases as $label => $token) {
            $e = self::failure(fn() => $this->uc->redeemResetToken->execute($token, self::NEW_PASSWORD));
            self::assertSame(IdentityErrorCode::ResetInvalidToken, $e->identityCode, $label);
            $seen[] = [$e::class, $e->getMessage(), $e->context()];
            self::assertStringNotContainsString($token === '' ? "\0" : $token, $e->getMessage() . json_encode($e->context()), $label);
            self::assertStringNotContainsString(self::NEW_PASSWORD, $e->getMessage());
        }
        self::assertCount(1, array_unique(array_map(serialize(...), $seen)), 'Messages and contexts are identical.');
    }

    #[Test]
    public function aPolicyFailureOnRedeemKeepsTheTokenUsable(): void
    {
        $this->uc->createUser->execute('alice', null, null, self::PASSWORD);
        $issued = $this->uc->issueResetToken->execute('alice');
        $old = self::hashOf('alice');

        $e = self::failure(fn() => $this->uc->redeemResetToken->execute($issued->token, 'too short'));

        self::assertInstanceOf(PasswordPolicyException::class, $e);
        self::assertSame([IdentityErrorCode::PasswordTooShort], $e->violations);
        self::assertSame($old, self::hashOf('alice'));
        self::assertNull(self::usedAt());
        self::assertSame([], $this->revoker->revoked);

        $this->uc->redeemResetToken->execute($issued->token, self::NEW_PASSWORD);
        self::assertTrue(password_verify(self::NEW_PASSWORD, (string) self::hashOf('alice')));
    }

    #[Test]
    public function theNewPasswordMustDifferFromTheUsername(): void
    {
        $this->uc->createUser->execute('long.user.name');
        $issued = $this->uc->issueResetToken->execute('long.user.name');

        $e = self::failure(fn() => $this->uc->redeemResetToken->execute($issued->token, 'LONG.USER.NAME'));

        self::assertInstanceOf(PasswordPolicyException::class, $e);
        self::assertSame([IdentityErrorCode::PasswordEqualsUsername], $e->violations);
    }

    #[Test]
    public function aFailingRevokerRollsBackTheWholeRedemption(): void
    {
        $this->uc->createUser->execute('alice', null, null, self::PASSWORD);
        $issued = $this->uc->issueResetToken->execute('alice');
        $old = self::hashOf('alice');
        $failing = IdentityKit::useCases(self::connection(), $this->clock, new RecordingRevoker(fail: true));

        try {
            $failing->redeemResetToken->execute($issued->token, self::NEW_PASSWORD);
            self::fail('Expected the revoker failure.');
        } catch (\RuntimeException) {
            self::assertSame($old, self::hashOf('alice'));
            self::assertNull(self::usedAt());
        }
    }

    #[Test]
    public function aDisabledUserCannotRedeemEvenWithAValidToken(): void
    {
        $this->uc->createUser->execute('alice', null, null, self::PASSWORD);
        $issued = $this->uc->issueResetToken->execute('alice');
        $this->uc->disableUser->execute('alice');
        $old = self::hashOf('alice');

        self::assertSame(IdentityErrorCode::ResetInvalidToken, self::failure(fn() => $this->uc->redeemResetToken->execute($issued->token, self::NEW_PASSWORD))->identityCode);
        self::assertSame($old, self::hashOf('alice'));
    }

    // ----------------------------------------------------------------- Read

    #[Test]
    public function listAndGetReadWhatWasStored(): void
    {
        $this->uc->createUser->execute('bob');
        $this->uc->createUser->execute('alice', 'alice@example.com', 'Alice');

        $users = $this->uc->listUsers->execute();

        self::assertSame(['alice', 'bob'], array_map(static fn($u): string => $u->username->value, $users));
        $alice = $this->uc->getUser->execute('Alice');
        self::assertSame('alice@example.com', (string) $alice->email);
        self::assertNull($alice->lastLoginAt);
        self::assertSame(IdentityErrorCode::UserNotFound, self::failure(fn() => $this->uc->getUser->execute('ghost'))->identityCode);
    }
}
