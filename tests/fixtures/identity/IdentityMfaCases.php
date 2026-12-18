<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Application\AccessTokenService;
use ChartaVacua\Identity\Application\Login;
use ChartaVacua\Identity\Application\MfaService;
use ChartaVacua\Identity\Application\RecentAuthentication;
use ChartaVacua\Identity\Application\SessionService;
use ChartaVacua\Identity\Application\StoredCredentialRevoker;
use ChartaVacua\Identity\Application\ThrottleService;
use ChartaVacua\Identity\Application\TotpMfaRequirement;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Domain\Mfa\RecoveryCodes;
use ChartaVacua\Identity\Domain\Mfa\TotpCodeChecker;
use ChartaVacua\Identity\Domain\Mfa\TotpSecretCipher;
use ChartaVacua\Identity\Domain\Secret\SecretKey;
use ChartaVacua\Identity\Domain\Session\IssuedSession;
use ChartaVacua\Identity\Domain\Session\SessionState;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Identity\Infrastructure\Persistence\PgTotpRepository;
use ChartaVacua\Identity\ThrottledException;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\TestSecretKey;
use OTPHP\InternalClock;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/IdentityDatabase.php';
require_once __DIR__ . '/IdentityKit.php';
require_once __DIR__ . '/../kernel/Support.php';
require_once __DIR__ . '/../../TestSecretKey.php';

/**
 * TOTP multi-factor authentication on a real engine with a controllable clock (ADR-025 section 6): the 0004
 * constraints, the repositories, enrolment, the login step with session rotation, replay protection (also
 * with two connections), recovery codes, throttling, the recent-authentication rule and the operator reset.
 * Concrete classes name the engine.
 */
abstract class IdentityMfaCases extends TestCase
{
    private const string PASSWORD = 'correct horse battery staple';

    private static ?IdentityDatabase $db = null;

    private FixedClock $clock;
    private TransactionManager $transactions;
    private SessionService $sessions;
    private MfaService $mfa;
    private User $user;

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
        $this->clock = new FixedClock();
        $this->transactions = new TransactionManager(self::connection());
        $this->sessions = new SessionService($this->transactions, new PgRepositoryFactory(), $this->clock, 30, 12);
        $this->mfa = $this->service(TestSecretKey::BASE64);
        $this->user = IdentityKit::useCases(self::connection(), $this->clock)->createUser->execute('editor', null, 'Editor', self::PASSWORD);
    }

    private static function db(): IdentityDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    private static function connection(): PdoConnection
    {
        return self::db()->connection();
    }

    private function service(string $keyBase64): MfaService
    {
        $repositories = new PgRepositoryFactory();
        $key = SecretKey::fromBase64($keyBase64);

        return new MfaService(
            $this->transactions,
            $repositories,
            new RecentAuthentication($this->clock, new TotpMfaRequirement($this->transactions, $repositories)),
            new ThrottleService($this->transactions, $repositories, $this->clock, SecretKey::fromBase64(TestSecretKey::BASE64)),
            new TotpSecretCipher($key),
            new TotpCodeChecker(),
            IdentityKit::hasher(),
            $this->sessions,
            new StoredCredentialRevoker($repositories, $this->clock),
            $this->clock,
            'Charta Vacua',
            IdentityKit::audit($this->transactions, $this->clock),
        );
    }

    private function principalOf(IssuedSession $issued, ?User $user = null): Principal
    {
        $user ??= $this->user;
        $session = $issued->session;

        return new Principal(
            PrincipalKind::User,
            $user->id,
            $user->username->value,
            $user->displayName,
            $session->id->toString(),
            $session->authenticatedAt,
            $session->state === SessionState::Active,
            $session->csrfText(),
        );
    }

    private function activePrincipal(?User $user = null): Principal
    {
        return $this->principalOf($this->sessions->start(($user ?? $this->user)->id), $user);
    }

    private function pendingPrincipal(): Principal
    {
        return $this->principalOf($this->sessions->start($this->user->id, SessionState::MfaPending));
    }

    private function codeAt(string $secret, int $offsetSeconds = 0): string
    {
        return TOTP::createFromSecret($secret === '' ? 'A' : $secret, new InternalClock())->at(max(0, $this->clock->now()->getTimestamp() + $offsetSeconds));
    }

    /**
     * Enrols and confirms TOTP for the main user, then moves the clock 10 minutes ahead so that later codes use later steps.
     *
     * @return array{secret: string, recovery: list<string>}
     */
    private function enable(): array
    {
        $principal = $this->activePrincipal();
        $start = $this->mfa->beginEnrolment($principal);
        $recovery = $this->mfa->confirm($principal, $this->codeAt($start->secret));
        $this->clock->advance(600);

        return ['secret' => $start->secret, 'recovery' => $recovery];
    }

    /**
     * @param array<string, scalar|null> $params
     */
    private static function rows(string $sql, array $params = []): int
    {
        $row = self::connection()->fetchOne($sql, $params);

        return (int) (is_scalar($row['n'] ?? null) ? $row['n'] : -1);
    }

    private static function assertCode(IdentityErrorCode $expected, \Closure $work, string ...$secrets): IdentityException
    {
        try {
            $work();
        } catch (IdentityException $e) {
            self::assertSame($expected, $e->identityCode);
            $text = $e->getMessage() . json_encode($e->context(), JSON_THROW_ON_ERROR) . print_r($e->context(), true);
            foreach ($secrets as $secret) {
                self::assertStringNotContainsString($secret, $text, 'A secret or code leaked into the error.');
            }

            return $e;
        }
        self::fail('Expected IdentityException ' . $expected->value . '.');
    }

    /**
     * The stack frames of the production code, with their arguments (the frames of the test itself hold the codes on purpose).
     */
    private static function packageFrames(\Throwable $e): string
    {
        return implode("\n", array_filter(explode("\n", $e->getTraceAsString()), static fn(string $line): bool => str_contains($line, '/packages/')));
    }

    // ------------------------------------------------------------------ 0004 constraints

    #[Test]
    public function theCiphertextAndPendingConstraintsAreEnforced(): void
    {
        $c = self::connection();
        $id = $this->user->id->toString();

        try {
            $c->execute("INSERT INTO cv_identity_mfa_totp (user_id, secret_ciphertext) VALUES (:u, decode('0102', 'hex'))", ['u' => $id]);
            self::fail('A short ciphertext must be refused.');
        } catch (DatabaseException $e) {
            self::assertSame('23514', $e->sqlState);
        }
        try {
            $c->execute("INSERT INTO cv_identity_mfa_totp (user_id, secret_ciphertext, last_used_step) VALUES (:u, decode(:c, 'hex'), 5)", ['u' => $id, 'c' => str_repeat('ab', 72)]);
            self::fail('A pending enrolment with a used step must be refused.');
        } catch (DatabaseException $e) {
            self::assertSame('23514', $e->sqlState);
        }
        try {
            $c->execute("INSERT INTO cv_identity_mfa_totp (user_id, secret_ciphertext, key_id) VALUES (:u, decode(:c, 'hex'), 0)", ['u' => $id, 'c' => str_repeat('ab', 72)]);
            self::fail('Key identifier 0 must be refused.');
        } catch (DatabaseException $e) {
            self::assertSame('23514', $e->sqlState);
        }
        try {
            $c->execute("INSERT INTO cv_identity_mfa_totp (user_id, secret_ciphertext) VALUES ('00000000-0000-4000-8000-000000000000', decode(:c, 'hex'))", ['c' => str_repeat('ab', 72)]);
            self::fail('The foreign key must be enforced.');
        } catch (DatabaseException $e) {
            self::assertSame('23503', $e->sqlState);
        }
    }

    #[Test]
    public function deletingTheUserDeletesTheSecretAndTheRecoveryCodes(): void
    {
        $this->enable();
        self::assertSame(1, self::rows('SELECT count(*) AS n FROM cv_identity_mfa_totp'));
        self::assertSame(10, self::rows('SELECT count(*) AS n FROM cv_identity_recovery_code'));

        self::connection()->execute('DELETE FROM cv_identity_user WHERE id = :id', ['id' => $this->user->id->toString()]);

        self::assertSame(0, self::rows('SELECT count(*) AS n FROM cv_identity_mfa_totp'));
        self::assertSame(0, self::rows('SELECT count(*) AS n FROM cv_identity_recovery_code'));
    }

    // ------------------------------------------------------------------ repositories

    #[Test]
    public function theRepositoryNeverOverwritesAConfirmedEnrolmentAndOnlyAdvancesForward(): void
    {
        $totp = fn(\Closure $work): mixed => $this->transactions->run(fn($db): mixed => $work(new PgTotpRepository($db)));
        $id = $this->user->id;
        $now = $this->clock->now();
        $blob = str_repeat("\x01", 72);

        self::assertTrue($totp(fn(PgTotpRepository $r): bool => $r->startPending($id, $blob, 1, $now)));
        self::assertTrue($totp(fn(PgTotpRepository $r): bool => $r->startPending($id, str_repeat("\x02", 72), 1, $now)), 'A pending enrolment can be replaced.');
        self::assertSame(str_repeat("\x02", 72), $totp(fn(PgTotpRepository $r): ?string => $r->find($id)?->ciphertext));
        self::assertFalse($totp(fn(PgTotpRepository $r): bool => $r->advanceStep($id, 10)), 'A pending enrolment accepts no code.');

        self::assertTrue($totp(fn(PgTotpRepository $r): bool => $r->confirm($id, $now, 100)));
        self::assertFalse($totp(fn(PgTotpRepository $r): bool => $r->confirm($id, $now, 101)), 'Confirming twice does nothing.');
        self::assertFalse($totp(fn(PgTotpRepository $r): bool => $r->startPending($id, $blob, 1, $now)), 'A confirmed enrolment is kept.');
        self::assertSame(str_repeat("\x02", 72), $totp(fn(PgTotpRepository $r): ?string => $r->find($id)?->ciphertext));

        self::assertFalse($totp(fn(PgTotpRepository $r): bool => $r->advanceStep($id, 100)), 'The same step is a replay.');
        self::assertFalse($totp(fn(PgTotpRepository $r): bool => $r->advanceStep($id, 99)), 'An earlier step is a replay.');
        self::assertTrue($totp(fn(PgTotpRepository $r): bool => $r->advanceStep($id, 101)));
        self::assertSame(101, $totp(fn(PgTotpRepository $r): ?int => $r->find($id)?->lastUsedStep));

        self::assertTrue($totp(fn(PgTotpRepository $r): bool => $r->delete($id)));
        self::assertFalse($totp(fn(PgTotpRepository $r): bool => $r->delete($id)));
    }

    #[Test]
    public function twoConnectionsCannotBothAcceptTheSameStep(): void
    {
        $this->enable();
        $step = intdiv($this->clock->now()->getTimestamp(), 30);
        $id = $this->user->id;
        $env = self::db()->env();
        $process = null;
        $pipes = [];

        // This transaction accepts the step and stays open. The peer asks for the same step and must wait for the row lock.
        $accepted = $this->transactions->run(function ($db) use ($id, $step, $env, &$process, &$pipes): bool {
            $first = (new PgTotpRepository($db))->advanceStep($id, $step);
            $process = proc_open(
                [PHP_BINARY, __DIR__ . '/totp_peer.php', $id->toString(), (string) $step],
                [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
                null,
                ['PATH' => (string) getenv('PATH'), ...$env],
            );
            self::assertIsResource($process);
            usleep(800000);
            $status = proc_get_status($process);
            self::assertTrue($status['running'], 'The peer must wait for the uncommitted step.');

            return $first;
        });
        self::assertTrue($accepted);

        stream_set_timeout($pipes[1], 20);
        $out = trim((string) stream_get_contents($pipes[1]));
        $err = trim((string) stream_get_contents($pipes[2]));
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = is_resource($process) ? proc_close($process) : -1;

        self::assertSame(0, $exit, $err);
        self::assertSame('0', $out, 'The second connection must see the committed step and refuse it.');
        self::assertSame($step, (new PgTotpRepository(self::connection()))->find($id)?->lastUsedStep);
    }

    // ------------------------------------------------------------------ enrolment

    #[Test]
    public function enrolmentStoresOnlyEncryptedMaterialAndNeedsAConfirmedCode(): void
    {
        $principal = $this->activePrincipal();
        $start = $this->mfa->beginEnrolment($principal);

        self::assertMatchesRegularExpression('/\A[A-Z2-7]{32}\z/D', $start->secret);
        self::assertStringStartsWith('otpauth://totp/Charta%20Vacua%3Aeditor?', $start->otpauthUri);
        self::assertStringContainsString('secret=' . $start->secret, $start->otpauthUri);

        $row = self::connection()->fetchOne("SELECT encode(secret_ciphertext, 'hex') AS c, key_id, confirmed_at, last_used_step FROM cv_identity_mfa_totp");
        self::assertNotNull($row);
        self::assertSame(144, strlen((string) $row['c']));
        self::assertSame(1, (int) $row['key_id']);
        self::assertNull($row['confirmed_at']);
        self::assertNull($row['last_used_step']);
        self::assertStringNotContainsString(bin2hex($start->secret), (string) $row['c']);
        self::assertFalse($this->mfa->isEnabled($this->user->id), 'A pending enrolment is not MFA.');

        $codes = $this->mfa->confirm($principal, $this->codeAt($start->secret));
        self::assertTrue($this->mfa->isEnabled($this->user->id));
        self::assertCount(10, $codes);
        foreach ($codes as $code) {
            self::assertMatchesRegularExpression('/\A[a-z2-9]{5}-[a-z2-9]{5}\z/D', $code);
        }
        $confirmed = self::connection()->fetchOne('SELECT confirmed_at, last_used_step FROM cv_identity_mfa_totp');
        self::assertSame(intdiv($this->clock->now()->getTimestamp(), 30), (int) ($confirmed['last_used_step'] ?? -1), 'The confirming code is used up.');
    }

    #[Test]
    public function recoveryCodesAreStoredOnlyAsPasswordHashes(): void
    {
        $enabled = $this->enable();

        $hashes = array_column(self::connection()->fetchAll('SELECT code_hash FROM cv_identity_recovery_code'), 'code_hash');
        self::assertCount(10, $hashes);
        foreach ($hashes as $hash) {
            self::assertStringStartsWith('$argon2id$', is_string($hash) ? $hash : '');
        }
        $dump = implode(' ', array_map('strval', $hashes));
        foreach ($enabled['recovery'] as $code) {
            self::assertStringNotContainsString(str_replace('-', '', $code), $dump);
            self::assertTrue(self::anyVerifies($code, $hashes));
        }
    }

    /**
     * @param list<mixed> $hashes
     */
    private static function anyVerifies(string $code, array $hashes): bool
    {
        foreach ($hashes as $hash) {
            if (IdentityKit::hasher()->verify(str_replace('-', '', $code), is_string($hash) ? $hash : '')) {
                return true;
            }
        }

        return false;
    }

    #[Test]
    public function beginningAgainReplacesAPendingSecretButNeverAConfirmedOne(): void
    {
        $principal = $this->activePrincipal();
        $first = $this->mfa->beginEnrolment($principal);
        $second = $this->mfa->beginEnrolment($principal);
        self::assertNotSame($first->secret, $second->secret);

        // The old secret no longer confirms; the new one does.
        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->confirm($principal, $this->codeAt($first->secret)), $first->secret, $second->secret);
        $this->mfa->confirm($principal, $this->codeAt($second->secret));

        self::assertCode(IdentityErrorCode::MfaAlreadyEnabled, fn() => $this->mfa->beginEnrolment($principal), $second->secret);
        self::assertCode(IdentityErrorCode::MfaAlreadyEnabled, fn() => $this->mfa->confirm($principal, $this->codeAt($second->secret)), $second->secret);
        $this->clock->advance(600);
        $login = $this->mfa->completeLogin($this->pendingPrincipal(), $this->codeAt($second->secret), null);
        self::assertSame(SessionState::Active, $login->session->state, 'The confirmed secret is intact.');
    }

    #[Test]
    public function confirmingWithoutAnEnrolmentOrWithAWrongCodeFails(): void
    {
        $principal = $this->activePrincipal();
        self::assertCode(IdentityErrorCode::MfaNotEnrolled, fn() => $this->mfa->confirm($principal, '123456'), '123456');

        $start = $this->mfa->beginEnrolment($principal);
        $wrong = $this->codeAt($start->secret, 300);
        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->confirm($principal, $wrong), $wrong, $start->secret);
        self::assertFalse($this->mfa->isEnabled($this->user->id));
        self::assertSame(0, self::rows('SELECT count(*) AS n FROM cv_identity_recovery_code'));
    }

    // ------------------------------------------------------------------ login step

    #[Test]
    public function loginGivesAPendingSessionOnlyWhenTotpIsConfirmed(): void
    {
        $repositories = new PgRepositoryFactory();
        $throttle = new ThrottleService($this->transactions, $repositories, $this->clock, SecretKey::fromBase64(TestSecretKey::BASE64));
        $login = new Login($this->transactions, $repositories, IdentityKit::hasher(), $throttle, $this->sessions, $this->clock, IdentityKit::audit($this->transactions, $this->clock));

        $plain = $login->execute('editor', self::PASSWORD, '192.0.2.1');
        self::assertFalse($plain->mfaRequired);
        self::assertSame(SessionState::Active, $plain->session->session->state);

        $this->mfa->beginEnrolment($this->activePrincipal());
        $stillPlain = $login->execute('editor', self::PASSWORD, '192.0.2.1');
        self::assertFalse($stillPlain->mfaRequired, 'A pending enrolment does not change the login.');

        $this->enable();
        $pending = $login->execute('editor', self::PASSWORD, '192.0.2.1');
        self::assertTrue($pending->mfaRequired);
        self::assertSame(SessionState::MfaPending, $pending->session->session->state);
    }

    #[Test]
    public function aPendingSessionLivesFiveMinutesWhateverTheSettings(): void
    {
        $issued = $this->sessions->start($this->user->id, SessionState::MfaPending);
        $token = $issued->token();

        self::assertSame(300, $issued->session->absoluteExpiresAt->getTimestamp() - $this->clock->now()->getTimestamp());
        self::assertSame(300, $issued->session->idleExpiresAt->getTimestamp() - $this->clock->now()->getTimestamp());

        $this->clock->advance(299);
        self::assertNotNull($this->sessions->validate($token)->session);
        $this->clock->advance(2);
        self::assertTrue($this->sessions->validate($token)->expired);

        // An active session keeps the configured lifetimes.
        $active = $this->sessions->start($this->user->id);
        self::assertSame(30 * 60, $active->session->idleExpiresAt->getTimestamp() - $this->clock->now()->getTimestamp());
    }

    #[Test]
    public function aValidCodeRotatesThePendingSessionIntoAnActiveOne(): void
    {
        $enabled = $this->enable();
        $pending = $this->sessions->start($this->user->id, SessionState::MfaPending);
        $principal = $this->principalOf($pending);
        $this->clock->advance(60);

        $issued = $this->mfa->completeLogin($principal, $this->codeAt($enabled['secret']), null);

        self::assertSame(SessionState::Active, $issued->session->state);
        self::assertNotSame($pending->token(), $issued->token());
        self::assertNotSame($pending->session->csrfText(), $issued->session->csrfText());
        self::assertNotEquals($pending->session->id, $issued->session->id);
        self::assertSame($this->clock->now()->getTimestamp(), $issued->session->authenticatedAt->getTimestamp(), 'authenticated_at is the MFA proof time.');
        self::assertNull($this->sessions->validate($pending->token())->session, 'The pending token is dead.');
        self::assertNotNull($this->sessions->validate($issued->token())->session);
        self::assertSame(0, self::rows("SELECT count(*) AS n FROM cv_identity_session WHERE user_id = :u AND state = 'mfa_pending'", ['u' => $this->user->id->toString()]), 'The pending session is gone.');
    }

    #[Test]
    public function aSessionThatIsNotWaitingForAFactorIsRefused(): void
    {
        $enabled = $this->enable();

        self::assertCode(IdentityErrorCode::MfaNotPending, fn() => $this->mfa->completeLogin($this->activePrincipal(), $this->codeAt($enabled['secret']), null), $enabled['secret']);
        $token = new Principal(PrincipalKind::Token, $this->user->id, 'editor', 'Editor', 'tid', $this->clock->now(), true);
        self::assertCode(IdentityErrorCode::MfaNotPending, fn() => $this->mfa->completeLogin($token, $this->codeAt($enabled['secret']), null));
    }

    #[Test]
    public function oneStepOfSkewPassesAndTwoStepsFail(): void
    {
        $enabled = $this->enable();
        $secret = $enabled['secret'];

        $past = $this->codeAt($secret, -30);
        self::assertSame(SessionState::Active, $this->mfa->completeLogin($this->pendingPrincipal(), $past, null)->session->state);

        // Fresh step window: advance, then use the future neighbour.
        $this->clock->advance(300);
        $future = $this->codeAt($secret, 30);
        self::assertSame(SessionState::Active, $this->mfa->completeLogin($this->pendingPrincipal(), $future, null)->session->state);

        $this->clock->advance(300);
        foreach ([-60, 60, -90, 90] as $offset) {
            $far = $this->codeAt($secret, $offset);
            self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), $far, null), $far, $secret);
        }
    }

    #[Test]
    public function aTotpCodeWorksOnceAndOlderStepsAreReplays(): void
    {
        $enabled = $this->enable();
        $secret = $enabled['secret'];
        $code = $this->codeAt($secret);

        $this->mfa->completeLogin($this->pendingPrincipal(), $code, null);
        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), $code, null), $code, $secret);

        // The previous step is inside the skew window but not greater than the last used step.
        $older = $this->codeAt($secret, -30);
        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), $older, null), $older, $secret);

        // The next step is accepted.
        $newer = $this->codeAt($secret, 30);
        self::assertSame(SessionState::Active, $this->mfa->completeLogin($this->pendingPrincipal(), $newer, null)->session->state);
    }

    #[Test]
    public function aFailedCheckDoesNotBurnTheStep(): void
    {
        $enabled = $this->enable();
        $code = $this->codeAt($enabled['secret']);
        $before = (int) (self::connection()->fetchOne('SELECT last_used_step AS s FROM cv_identity_mfa_totp')['s'] ?? -1);

        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), '000000', null));
        self::assertSame($before, (int) (self::connection()->fetchOne('SELECT last_used_step AS s FROM cv_identity_mfa_totp')['s'] ?? -1));
        $this->mfa->completeLogin($this->pendingPrincipal(), $code, null);
    }

    // ------------------------------------------------------------------ recovery codes

    #[Test]
    public function aRecoveryCodeWorksOnceInAnyNotation(): void
    {
        $enabled = $this->enable();
        [$first, $second] = $enabled['recovery'];

        $this->mfa->completeLogin($this->pendingPrincipal(), null, $first);
        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), null, $first), $first);
        self::assertSame(1, self::rows('SELECT count(*) AS n FROM cv_identity_recovery_code WHERE used_at IS NOT NULL'));

        // Upper case, no dash, extra spaces.
        $this->mfa->completeLogin($this->pendingPrincipal(), null, '  ' . strtoupper(str_replace('-', '', $second)) . ' ');
        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), null, $second), $second);
        self::assertSame(2, self::rows('SELECT count(*) AS n FROM cv_identity_recovery_code WHERE used_at IS NOT NULL'));
    }

    #[Test]
    public function malformedOrForeignRecoveryCodesAreRefusedAndCounted(): void
    {
        $this->enable();
        $other = IdentityKit::useCases(self::connection(), $this->clock)->createUser->execute('other', null, 'Other', self::PASSWORD);
        $otherPrincipal = $this->activePrincipal($other);
        $otherStart = $this->mfa->beginEnrolment($otherPrincipal);
        $otherCodes = $this->mfa->confirm($otherPrincipal, $this->codeAt($otherStart->secret));

        foreach (['short', 'abcde-2345l', str_repeat('a', 500), $otherCodes[0]] as $bad) {
            self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), null, $bad), $otherCodes[0]);
        }
        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), null, null));
    }

    #[Test]
    public function newRecoveryCodesReplaceTheOldOnesAndNeedAFactor(): void
    {
        $enabled = $this->enable();
        $principal = $this->activePrincipal();

        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->regenerateRecoveryCodes($principal, '000000', null));
        $new = $this->mfa->regenerateRecoveryCodes($principal, $this->codeAt($enabled['secret']), null);

        self::assertCount(10, $new);
        self::assertSame([], array_intersect($new, $enabled['recovery']));
        self::assertSame(10, self::rows('SELECT count(*) AS n FROM cv_identity_recovery_code'));
        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), null, $enabled['recovery'][0]));
        self::assertSame(SessionState::Active, $this->mfa->completeLogin($this->pendingPrincipal(), null, $new[0])->session->state);

        // A recovery code is a valid factor for the next regeneration (it is consumed with the old set).
        $again = $this->mfa->regenerateRecoveryCodes($principal, null, $new[1]);
        self::assertCount(10, $again);
        self::assertSame(10, self::rows('SELECT count(*) AS n FROM cv_identity_recovery_code WHERE used_at IS NULL'));
    }

    // ------------------------------------------------------------------ disable and reset

    #[Test]
    public function disablingNeedsAFactorAndRemovesEverything(): void
    {
        $enabled = $this->enable();
        $principal = $this->activePrincipal();

        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->disable($principal, '000000', null));
        self::assertTrue($this->mfa->isEnabled($this->user->id));

        $this->mfa->disable($principal, null, $enabled['recovery'][3]);

        self::assertFalse($this->mfa->isEnabled($this->user->id));
        self::assertSame(0, self::rows('SELECT count(*) AS n FROM cv_identity_mfa_totp'));
        self::assertSame(0, self::rows('SELECT count(*) AS n FROM cv_identity_recovery_code'));
        self::assertCode(IdentityErrorCode::MfaNotEnrolled, fn() => $this->mfa->disable($principal, '123456', null));
        self::assertCode(IdentityErrorCode::MfaNotEnrolled, fn() => $this->mfa->regenerateRecoveryCodes($principal, '123456', null));
    }

    #[Test]
    public function aTotpCodeDisablesAndCanNotBeReplayed(): void
    {
        $enabled = $this->enable();
        $principal = $this->activePrincipal();
        $code = $this->codeAt($enabled['secret']);

        $this->mfa->regenerateRecoveryCodes($principal, $code, null);
        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->disable($principal, $code, null), $code);
        $this->mfa->disable($principal, $this->codeAt($enabled['secret'], 30), null);
        self::assertFalse($this->mfa->isEnabled($this->user->id));
    }

    #[Test]
    public function theOperatorResetDeletesTheDataAndEndsTheSessions(): void
    {
        $this->enable();
        $this->sessions->start($this->user->id);
        $this->sessions->start($this->user->id, SessionState::MfaPending);

        self::assertTrue($this->mfa->reset('Editor'));

        self::assertSame(0, self::rows('SELECT count(*) AS n FROM cv_identity_mfa_totp'));
        self::assertSame(0, self::rows('SELECT count(*) AS n FROM cv_identity_recovery_code'));
        self::assertSame(0, self::rows('SELECT count(*) AS n FROM cv_identity_session'));
        self::assertFalse($this->mfa->reset('editor'), 'A second reset finds nothing.');
        self::assertCode(IdentityErrorCode::UserNotFound, fn() => $this->mfa->reset('ghost'));
    }

    // ------------------------------------------------------------------ throttle

    #[Test]
    public function fiveFailuresThrottleTheAccountEvenForAValidCode(): void
    {
        $enabled = $this->enable();

        for ($i = 0; $i < 5; ++$i) {
            self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), '000000', null));
        }
        try {
            $this->mfa->completeLogin($this->pendingPrincipal(), $this->codeAt($enabled['secret']), null);
            self::fail('Expected ThrottledException.');
        } catch (ThrottledException $e) {
            self::assertGreaterThan(0, $e->retryAfter);
            self::assertLessThanOrEqual(900, $e->retryAfter);
        }
        // Every second-factor operation of the account is covered by the same counter.
        $principal = $this->activePrincipal();
        $this->expectException(ThrottledException::class);
        $this->mfa->disable($principal, '000000', null);
    }

    #[Test]
    public function theWindowEndsAndASuccessClearsTheCounter(): void
    {
        $enabled = $this->enable();

        for ($i = 0; $i < 4; ++$i) {
            self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), '000000', null));
        }
        $this->mfa->completeLogin($this->pendingPrincipal(), $this->codeAt($enabled['secret']), null);
        self::assertSame(0, self::rows("SELECT count(*) AS n FROM cv_identity_throttle WHERE scope = 'mfa'"), 'Success cleared the counter.');

        for ($i = 0; $i < 5; ++$i) {
            self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), '000000', null));
        }
        $this->expectThrottled(fn() => $this->mfa->completeLogin($this->pendingPrincipal(), '000000', null));

        $this->clock->advance(901);
        self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), '000000', null));
    }

    private function expectThrottled(\Closure $work): void
    {
        try {
            $work();
        } catch (ThrottledException) {
            $this->addToAssertionCount(1);

            return;
        }
        self::fail('Expected ThrottledException.');
    }

    // ------------------------------------------------------------------ recent authentication and the token seam

    #[Test]
    public function managementNeedsARecentAuthentication(): void
    {
        $enabled = $this->enable();
        $stale = $this->activePrincipal();
        $this->clock->advance(11 * 60);
        $code = $this->codeAt($enabled['secret']);

        foreach ([
            fn() => $this->mfa->beginEnrolment($stale),
            fn() => $this->mfa->confirm($stale, $code),
            fn() => $this->mfa->disable($stale, $code, null),
            fn() => $this->mfa->regenerateRecoveryCodes($stale, $code, null),
        ] as $work) {
            self::assertCode(IdentityErrorCode::AuthReauthenticationRequired, $work, $code, $enabled['secret']);
        }
        self::assertTrue($this->mfa->isEnabled($this->user->id));
        self::assertSame(0, self::rows("SELECT count(*) AS n FROM cv_identity_throttle WHERE scope = 'mfa'"), 'A refused call is not a code failure.');
    }

    #[Test]
    public function aBearerPrincipalCannotManageMfa(): void
    {
        $token = new Principal(PrincipalKind::Token, $this->user->id, 'editor', 'Editor', 'tid', $this->clock->now(), true, null, null);

        self::assertCode(IdentityErrorCode::AuthReauthenticationRequired, fn() => $this->mfa->beginEnrolment($token));
    }

    #[Test]
    public function tokenCreationAndRevocationFailForATotpUserWhoseSessionDidNotPassMfa(): void
    {
        $repositories = new PgRepositoryFactory();
        $tokens = new AccessTokenService($this->transactions, $repositories, new RecentAuthentication($this->clock, new TotpMfaRequirement($this->transactions, $repositories)), $this->clock, 365, IdentityKit::audit($this->transactions, $this->clock));

        // Without TOTP, a fresh session is enough.
        $plain = $this->activePrincipal();
        $created = $tokens->issue($plain, 'ci', 30, null, null);

        $this->enable();
        // A fresh session in which the second factor is not satisfied.
        $unsatisfied = new Principal(PrincipalKind::User, $this->user->id, 'editor', 'Editor', Uuid::generate()->toString(), $this->clock->now(), false, 'csrf');
        self::assertCode(IdentityErrorCode::AuthReauthenticationRequired, fn() => $tokens->issue($unsatisfied, 'ci2', 30, null, null));
        self::assertCode(IdentityErrorCode::AuthReauthenticationRequired, fn() => $tokens->revokeOwn($unsatisfied, $created->token->id));
        self::assertCode(IdentityErrorCode::AuthReauthenticationRequired, fn() => $tokens->listOwn($unsatisfied));

        // After the second factor the same user manages tokens.
        $satisfied = new Principal(PrincipalKind::User, $this->user->id, 'editor', 'Editor', Uuid::generate()->toString(), $this->clock->now(), true, 'csrf');
        $tokens->revokeOwn($satisfied, $created->token->id);
        self::assertSame('ci3', $tokens->issue($satisfied, 'ci3', 30, null, null)->token->name);
    }

    // ------------------------------------------------------------------ key problems

    #[Test]
    public function aChangedApplicationKeyMakesTheSecretUnreadableButRecoveryCodesStillWork(): void
    {
        $enabled = $this->enable();
        $wrongKey = $this->service(base64_encode(str_repeat('z', 32)));
        $code = $this->codeAt($enabled['secret']);

        self::assertCode(IdentityErrorCode::MfaSecretUnreadable, fn() => $wrongKey->completeLogin($this->pendingPrincipal(), $code, null), $code, $enabled['secret']);
        self::assertSame(0, self::rows("SELECT count(*) AS n FROM cv_identity_throttle WHERE scope = 'mfa'"), 'A server-side failure is not counted against the user.');

        // Recovery codes need no secret, so the user can still get in and turn MFA off.
        $issued = $wrongKey->completeLogin($this->pendingPrincipal(), null, $enabled['recovery'][0]);
        self::assertSame(SessionState::Active, $issued->session->state);
        $wrongKey->disable($this->principalOf($issued), null, $enabled['recovery'][1]);
        self::assertFalse($wrongKey->isEnabled($this->user->id));
    }

    #[Test]
    public function aTamperedStoredSecretIsUnreadable(): void
    {
        $enabled = $this->enable();
        self::connection()->execute("UPDATE cv_identity_mfa_totp SET secret_ciphertext = set_byte(secret_ciphertext, 40, get_byte(secret_ciphertext, 40) # 1)");
        $code = $this->codeAt($enabled['secret']);

        self::assertCode(IdentityErrorCode::MfaSecretUnreadable, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), $code, null), $code, $enabled['secret']);
        self::connection()->execute('UPDATE cv_identity_mfa_totp SET key_id = 2');
        self::assertCode(IdentityErrorCode::MfaSecretUnreadable, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), $code, null));
    }

    #[Test]
    public function noFailureMentionsAnySecretOrCode(): void
    {
        $enabled = $this->enable();
        $secrets = [$enabled['secret'], ...$enabled['recovery'], ...array_map(static fn(string $c): string => str_replace('-', '', $c), $enabled['recovery'])];
        $code = $this->codeAt($enabled['secret'], 300);

        $e = self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), $code, null), $code, ...$secrets);
        self::assertStringNotContainsString($code, self::packageFrames($e));
        self::assertSame('code', $e->context()['field'] ?? null);
        $e = self::assertCode(IdentityErrorCode::MfaInvalidCode, fn() => $this->mfa->completeLogin($this->pendingPrincipal(), null, 'zzzzz-zzzzz'), ...$secrets);
        self::assertSame('recoveryCode', $e->context()['field'] ?? null);
        self::assertStringNotContainsString('zzzzz', self::packageFrames($e));
    }

    #[Test]
    public function recoveryCodeGenerationUsesTheDocumentedShape(): void
    {
        $enabled = $this->enable();

        self::assertCount(RecoveryCodes::COUNT, $enabled['recovery']);
        self::assertCount(10, array_unique($enabled['recovery']));
    }
}
