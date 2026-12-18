<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Database\Audit\AuditEntry;
use ChartaVacua\Database\Audit\AuditActorKind;
use ChartaVacua\Database\Audit\AuditOutcome;
use ChartaVacua\Database\Audit\AuditSourceRegistry;
use ChartaVacua\Database\Audit\AuditTable;
use ChartaVacua\Database\Audit\TableAuditSource;
use ChartaVacua\Database\Connection;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Application\AccessTokenService;
use ChartaVacua\Identity\Application\ChangePassword;
use ChartaVacua\Identity\Application\Login;
use ChartaVacua\Identity\Application\Logout;
use ChartaVacua\Identity\Application\MfaService;
use ChartaVacua\Identity\Application\RecentAuthentication;
use ChartaVacua\Identity\Application\RoleService;
use ChartaVacua\Identity\Application\SessionService;
use ChartaVacua\Identity\Application\StoredCredentialRevoker;
use ChartaVacua\Identity\Application\StoredPermissionGrants;
use ChartaVacua\Identity\Application\ThrottleService;
use ChartaVacua\Identity\Application\TotpMfaRequirement;
use ChartaVacua\Identity\Audit\AuditFilter;
use ChartaVacua\Identity\Audit\AuditQueryService;
use ChartaVacua\Identity\Audit\AuditRecorder;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Authz\PermissionDefinition;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Identity\Authz\RbacAuthorizer;
use ChartaVacua\Identity\Domain\Mfa\TotpCodeChecker;
use ChartaVacua\Identity\Domain\Mfa\TotpSecretCipher;
use ChartaVacua\Identity\Domain\Secret\SecretKey;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Tests\Fixtures\Database\AuditSchemaAssertion;
use ChartaVacua\Tests\Fixtures\Kernel\FixedClock;
use ChartaVacua\Tests\TestSecretKey;
use OTPHP\InternalClock;
use OTPHP\TOTP;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/IdentityDatabase.php';
require_once __DIR__ . '/IdentityKit.php';
require_once __DIR__ . '/../database/AuditSchemaAssertion.php';
require_once __DIR__ . '/../kernel/Support.php';
require_once __DIR__ . '/../../TestSecretKey.php';

/**
 * The audit of `charta/identity` on a real engine (ADR-026 section 4): the common schema, the same-transaction rule,
 * every identity event with its actor, denials, the absence of secrets, and the merged reader over two owners with
 * ties on the instant. Concrete classes name the engine.
 */
abstract class IdentityAuditCases extends TestCase
{
    private const string PASSWORD = 'correct horse battery staple';
    private const string NEW_PASSWORD = 'another long synthetic phrase 42';
    private const string NIL_UUID = '00000000-0000-0000-0000-000000000000';

    private static ?IdentityDatabase $db = null;

    private FixedClock $clock;
    private TransactionManager $transactions;
    private AuditRecorder $recorder;
    private SessionService $sessions;
    private User $alice;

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
        $c = self::connection();
        $c->execute('DROP TABLE IF EXISTS cv_other_audit');
        $c->execute("DELETE FROM cv_identity_role WHERE NOT builtin");
        $this->clock = new FixedClock();
        $this->transactions = new TransactionManager($c);
        $this->recorder = IdentityKit::audit($this->transactions, $this->clock);
        $this->sessions = new SessionService($this->transactions, new PgRepositoryFactory(), $this->clock, 30, 12);
        $this->alice = IdentityKit::useCases($c, $this->clock)->createUser->execute('alice', null, 'Alice', self::PASSWORD);
        $c->execute('DELETE FROM cv_identity_audit');
    }

    protected function tearDown(): void
    {
        self::connection()->execute('DROP TABLE IF EXISTS cv_other_audit');
    }

    private static function db(): IdentityDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    private static function connection(): PdoConnection
    {
        return self::db()->connection();
    }

    /**
     * @return list<array<string, scalar|null>>
     */
    private static function rows(string $where = 'TRUE', string $table = 'cv_identity_audit'): array
    {
        return self::connection()->fetchAll('SELECT id, occurred_at, actor_id, actor_kind, action, resource_type, resource_id, outcome, correlation_id, details FROM ' . $table . ' WHERE ' . $where . ' ORDER BY occurred_at, id');
    }

    /**
     * @return array<string, scalar|null>
     */
    private static function only(string $action): array
    {
        $rows = self::rows("action = '" . $action . "'");
        self::assertCount(1, $rows, 'Expected exactly one audit row for ' . $action);

        return $rows[0];
    }

    /**
     * @param array<string, scalar|null> $row
     *
     * @return array<string, mixed>
     */
    private static function details(array $row): array
    {
        $decoded = json_decode((string) $row['details'], true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return array_combine(array_map('strval', array_keys($decoded)), array_values($decoded));
    }

    private function userPrincipal(User $user, string $credential = 'session-1'): Principal
    {
        return new Principal(PrincipalKind::User, $user->id, $user->username->value, $user->displayName, $credential, $this->clock->now(), true, 'csrf');
    }

    private function login(): Login
    {
        $repositories = new PgRepositoryFactory();

        return new Login(
            $this->transactions,
            $repositories,
            IdentityKit::hasher(),
            new ThrottleService($this->transactions, $repositories, $this->clock, SecretKey::fromBase64(TestSecretKey::BASE64)),
            $this->sessions,
            $this->clock,
            $this->recorder,
        );
    }

    private function mfa(): MfaService
    {
        $repositories = new PgRepositoryFactory();

        return new MfaService(
            $this->transactions,
            $repositories,
            new RecentAuthentication($this->clock, new TotpMfaRequirement($this->transactions, $repositories)),
            new ThrottleService($this->transactions, $repositories, $this->clock, SecretKey::fromBase64(TestSecretKey::BASE64)),
            new TotpSecretCipher(SecretKey::fromBase64(TestSecretKey::BASE64)),
            new TotpCodeChecker(),
            IdentityKit::hasher(),
            $this->sessions,
            new StoredCredentialRevoker($repositories, $this->clock),
            $this->clock,
            'Charta Vacua',
            $this->recorder,
        );
    }

    private function tokens(): AccessTokenService
    {
        return new AccessTokenService($this->transactions, new PgRepositoryFactory(), new RecentAuthentication($this->clock), $this->clock, 365, $this->recorder);
    }

    private function roles(): RoleService
    {
        $registry = self::registry();

        return new RoleService($this->transactions, new PgRepositoryFactory(), self::authorizer($registry), $registry, $this->clock, $this->recorder);
    }

    private static function registry(): PermissionRegistry
    {
        return PermissionRegistry::of(array_map(
            static fn(string $p): PermissionDefinition => new PermissionDefinition($p, 'charta/x', 'x.permission.label.x'),
            ['content.item.read', 'content.item.create', 'identity.role.manage', 'identity.audit.read', 'identity.user.read'],
        ));
    }

    private static function authorizer(PermissionRegistry $registry): RbacAuthorizer
    {
        return new RbacAuthorizer($registry, new StoredPermissionGrants(new TransactionManager(self::connection()), new PgRepositoryFactory()));
    }

    private function codeAt(string $secret): string
    {
        return TOTP::createFromSecret($secret === '' ? 'A' : $secret, new InternalClock())->at(max(0, $this->clock->now()->getTimestamp()));
    }

    // ---------------------------------------------------------------- schema

    #[Test]
    public function theIdentityAuditTableHasTheCommonSchema(): void
    {
        AuditSchemaAssertion::assertConforms(self::connection(), 'cv_identity_audit');
    }

    #[Test]
    public function theSchemaAssertionFailsForATableThatDeviates(): void
    {
        $c = self::connection();
        $c->execute('CREATE TABLE cv_other_audit (LIKE cv_identity_audit INCLUDING ALL)');
        AuditSchemaAssertion::assertConforms($c, 'cv_other_audit');
        $c->execute('ALTER TABLE cv_other_audit ALTER COLUMN actor_kind DROP NOT NULL');

        $this->expectException(AssertionFailedError::class);
        AuditSchemaAssertion::assertConforms($c, 'cv_other_audit');
    }

    #[Test]
    public function theConstraintsRefuseAnUnknownActorKindOutcomeAndANonObjectDetails(): void
    {
        $c = self::connection();
        foreach ([
            ["'robot'", "'success'", "'{}'"],
            ["'user'", "'maybe'", "'{}'"],
            ["'user'", "'success'", "'[]'"],
        ] as [$kind, $outcome, $details]) {
            try {
                $c->execute("INSERT INTO cv_identity_audit (id, occurred_at, actor_kind, action, outcome, details) VALUES (:id, now(), $kind, 'identity.x.y', $outcome, CAST($details AS jsonb))", ['id' => Uuid::generate()->toString()]);
                self::fail('The constraint must refuse the row.');
            } catch (\ChartaVacua\Database\DatabaseException $e) {
                self::assertSame('23514', $e->sqlState);
            }
        }
    }

    // ------------------------------------------------- same-transaction rule

    #[Test]
    public function anAuditRowWrittenInsideATransactionRollsBackWithIt(): void
    {
        try {
            $this->transactions->run(function (Connection $connection): void {
                $this->recorder->record($connection, \ChartaVacua\Identity\Audit\AuditActor::cli(), 'identity.user.create', 'user', 'x');
                throw new \RuntimeException('The change failed.');
            });
        } catch (\RuntimeException) {
            self::assertSame([], self::rows());
        }
    }

    #[Test]
    public function aFailedChangeLeavesNoAuditRowAndASuccessfulOneLeavesExactlyOne(): void
    {
        $failing = IdentityKit::useCases(self::connection(), $this->clock, new RecordingRevoker(true));

        try {
            $failing->disableUser->execute('alice');
            self::fail('The revoker fails.');
        } catch (\Throwable) {
            self::assertSame([], self::rows(), 'No audit row for a rolled-back change.');
            self::assertSame('active', self::connection()->fetchOne("SELECT status FROM cv_identity_user WHERE username = 'alice'")['status'] ?? null);
        }

        IdentityKit::useCases(self::connection(), $this->clock)->disableUser->execute('alice');
        $row = self::only('identity.user.disable');
        self::assertSame('success', $row['outcome']);
    }

    // ----------------------------------------------------------------- events

    #[Test]
    public function operatorCommandsStoreANullActorNeverTheNilUuid(): void
    {
        $useCases = IdentityKit::useCases(self::connection(), $this->clock);
        $bob = $useCases->createUser->execute('bob', null, 'Bob', self::PASSWORD);
        $useCases->setPassword->execute('bob', self::NEW_PASSWORD);
        $useCases->disableUser->execute('bob');

        $rows = self::rows("resource_id = '" . $bob->id->toString() . "'");
        self::assertSame(['identity.user.create', 'identity.user.password_set', 'identity.user.disable'], array_column($rows, 'action'));
        foreach ($rows as $row) {
            self::assertSame('cli', $row['actor_kind']);
            self::assertNull($row['actor_id']);
            self::assertSame('user', $row['resource_type']);
            self::assertSame('success', $row['outcome']);
            self::assertNull($row['correlation_id']);
        }
        self::assertSame(0, (int) (self::connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_audit WHERE actor_id = CAST(:nil AS uuid)', ['nil' => self::NIL_UUID])['n'] ?? -1));
    }

    #[Test]
    public function theCorrelationIdOfTheRequestIsStored(): void
    {
        $recorder = new AuditRecorder($this->transactions, $this->clock, static fn(): string => 'req-42');

        $this->transactions->run(fn(Connection $c) => $recorder->record($c, \ChartaVacua\Identity\Audit\AuditActor::system(), 'identity.user.create', details: ['a' => 1]));

        $row = self::rows()[0];
        self::assertSame('req-42', $row['correlation_id']);
        self::assertSame('system', $row['actor_kind']);
        self::assertNull($row['actor_id']);
    }

    #[Test]
    public function loginSuccessAndFailureAreAuditedWithTheUserAsActor(): void
    {
        $login = $this->login();

        $login->execute('alice', self::PASSWORD, '192.0.2.1');
        try {
            $login->execute('alice', 'wrong wrong wrong wrong', '192.0.2.1');
            self::fail('Expected a failure.');
        } catch (IdentityException) {
        }
        try {
            $login->execute('nobody', 'wrong wrong wrong wrong', '192.0.2.1');
            self::fail('Expected a failure.');
        } catch (IdentityException) {
        }

        $rows = self::rows("action = 'identity.auth.login'");
        self::assertCount(2, $rows, 'An unknown username has no actor and no row.');
        self::assertSame(['success', 'failure'], array_column($rows, 'outcome'));
        foreach ($rows as $row) {
            self::assertSame($this->alice->id->toString(), $row['actor_id']);
            self::assertSame('user', $row['actor_kind']);
            self::assertSame($this->alice->id->toString(), $row['resource_id']);
        }
        self::assertSame(['mfaRequired' => false], self::details($rows[0]));
        self::assertSame([], self::details($rows[1]));
        $text = json_encode($rows, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('alice"', str_replace($this->alice->id->toString(), '', $text), 'No username in an audit row.');
        self::assertStringNotContainsString('wrong', $text);
        self::assertStringNotContainsString('192.0.2.1', $text, 'No IP address in an audit row.');
    }

    #[Test]
    public function logoutIsAuditedInTheSameTransactionAsTheSessionDelete(): void
    {
        $issued = $this->sessions->start($this->alice->id);
        $principal = $this->userPrincipal($this->alice, $issued->session->id->toString());
        $logout = new Logout($this->transactions, new PgRepositoryFactory(), $this->recorder);

        $logout->execute($principal);

        $row = self::only('identity.auth.logout');
        self::assertSame($this->alice->id->toString(), $row['actor_id']);
        self::assertSame(0, (int) (self::connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_session')['n'] ?? -1));
    }

    #[Test]
    public function passwordChangeAndResetAreAudited(): void
    {
        $repositories = new PgRepositoryFactory();
        $throttle = new ThrottleService($this->transactions, $repositories, $this->clock, SecretKey::fromBase64(TestSecretKey::BASE64));
        $change = new ChangePassword($this->transactions, $repositories, new \ChartaVacua\Identity\Domain\Password\PasswordPolicy(), IdentityKit::hasher(), $throttle, $this->sessions, $this->clock, $this->recorder);
        $session = $this->sessions->start($this->alice->id);

        $change->execute($this->alice->id, $session->session->id, self::PASSWORD, self::NEW_PASSWORD);
        $useCases = IdentityKit::useCases(self::connection(), $this->clock);
        $reset = $useCases->issueResetToken->execute('alice');
        $useCases->redeemResetToken->execute($reset->token, 'third long synthetic phrase 43');

        foreach (['identity.password.change', 'identity.password.reset'] as $action) {
            $row = self::only($action);
            self::assertSame($this->alice->id->toString(), $row['actor_id']);
            self::assertSame('user', $row['actor_kind']);
            self::assertSame([], self::details($row));
        }
        $text = json_encode(self::rows(), JSON_THROW_ON_ERROR);
        foreach ([self::PASSWORD, self::NEW_PASSWORD, 'third long synthetic phrase 43', $reset->token] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
    }

    #[Test]
    public function tokenCreationAndRevocationAreAudited(): void
    {
        $tokens = $this->tokens();
        $principal = $this->userPrincipal($this->alice);

        $issued = $tokens->issue($principal, 'ci', 30, null, ['content.item.read']);
        $tokens->revokeOwn($principal, $issued->token->id);
        $second = $tokens->issue($principal, 'other', 10, null, null);
        $tokens->revokeById($second->token->id);

        $create = self::rows("action = 'identity.token.create'");
        self::assertCount(2, $create);
        self::assertSame('token', $create[0]['resource_type']);
        self::assertSame($issued->token->id->toString(), $create[0]['resource_id']);
        self::assertSame($this->alice->id->toString(), $create[0]['actor_id']);
        $details = self::details($create[0]);
        self::assertSame('ci', $details['name']);
        self::assertSame(['content.item.read'], $details['permissions']);
        self::assertArrayHasKey('expiresAt', $details);

        $revoke = self::rows("action = 'identity.token.revoke'");
        self::assertSame(['user', 'cli'], array_column($revoke, 'actor_kind'));
        self::assertSame($this->alice->id->toString(), $revoke[0]['actor_id']);
        self::assertNull($revoke[1]['actor_id']);

        $text = json_encode(self::rows(), JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($issued->value(), $text);
        self::assertStringNotContainsString(substr($issued->value(), 0, 12), $text, 'Not even the token prefix.');
    }

    #[Test]
    public function aTokenPrincipalIsRecordedWithTheTokenIdInTheDetails(): void
    {
        $tokenId = Uuid::generate()->toString();
        $principal = new Principal(PrincipalKind::Token, $this->alice->id, 'alice', 'Alice', $tokenId, $this->clock->now(), true);

        $this->transactions->run(fn(Connection $c) => $this->recorder->record($c, \ChartaVacua\Identity\Audit\AuditActor::fromPrincipal($principal), 'identity.token.revoke', 'token', 'x'));

        $row = self::rows()[0];
        self::assertSame('token', $row['actor_kind']);
        self::assertSame($this->alice->id->toString(), $row['actor_id']);
        self::assertSame(['tokenId' => $tokenId], self::details($row));
    }

    #[Test]
    public function mfaEventsAreAuditedAndNeverHoldACodeOrASecret(): void
    {
        $mfa = $this->mfa();
        $principal = $this->userPrincipal($this->alice);

        $start = $mfa->beginEnrolment($principal);
        $recovery = $mfa->confirm($principal, $this->codeAt($start->secret));
        $this->clock->advance(600);
        // Each call needs a recent authentication and a later TOTP step, so the session is renewed after the clock moves.
        $principal = $this->userPrincipal($this->alice);
        $regenerated = $mfa->regenerateRecoveryCodes($principal, $this->codeAt($start->secret), null);
        $this->clock->advance(600);
        $principal = $this->userPrincipal($this->alice);
        $mfa->disable($principal, $this->codeAt($start->secret), null);
        // The operator reset needs data to delete, but is audited either way.
        $mfa->reset('alice');

        self::assertSame(
            ['identity.mfa.enable', 'identity.mfa.recovery_regenerate', 'identity.mfa.disable', 'identity.mfa.reset'],
            array_column(self::rows("action LIKE 'identity.mfa.%'"), 'action'),
        );
        foreach (self::rows("action <> 'identity.mfa.reset'") as $row) {
            self::assertSame($this->alice->id->toString(), $row['actor_id']);
        }
        $reset = self::only('identity.mfa.reset');
        self::assertSame('cli', $reset['actor_kind']);
        self::assertNull($reset['actor_id']);

        $text = json_encode(self::rows(), JSON_THROW_ON_ERROR);
        foreach ([$start->secret, ...$recovery, ...$regenerated] as $secret) {
            self::assertStringNotContainsString($secret, $text);
        }
    }

    #[Test]
    public function aWrongMfaCodeLeavesNoSuccessRow(): void
    {
        $mfa = $this->mfa();
        $principal = $this->userPrincipal($this->alice);
        $mfa->beginEnrolment($principal);

        try {
            $mfa->confirm($principal, '000000');
            self::fail('Expected a failure.');
        } catch (IdentityException) {
        }

        self::assertSame([], self::rows("action = 'identity.mfa.enable'"));
    }

    #[Test]
    public function roleChangesAreAuditedOnlyWhenTheyChangeSomething(): void
    {
        $roles = $this->roles();
        $operator = Principal::operator();

        $roles->grant($operator, 'alice', 'editor');
        $roles->grant($operator, 'alice', 'editor');
        $roles->revoke($operator, 'alice', 'editor');
        $roles->revoke($operator, 'alice', 'editor');
        $roles->addPermission($operator, 'reader', 'content.item.create');
        $roles->addPermission($operator, 'reader', 'content.item.create');
        $roles->removePermission($operator, 'reader', 'content.item.create');
        $roles->removePermission($operator, 'reader', 'content.item.create');

        $rows = self::rows("action LIKE 'identity.role.%'");
        self::assertSame(['identity.role.grant', 'identity.role.revoke', 'identity.role.permission_add', 'identity.role.permission_remove'], array_column($rows, 'action'));
        foreach ($rows as $row) {
            self::assertSame('cli', $row['actor_kind']);
            self::assertNull($row['actor_id']);
        }
        self::assertSame('user', $rows[0]['resource_type']);
        self::assertSame($this->alice->id->toString(), $rows[0]['resource_id']);
        self::assertSame(['role' => 'editor'], self::details($rows[0]));
        self::assertSame('role', $rows[2]['resource_type']);
        self::assertSame('reader', $rows[2]['resource_id']);
        self::assertSame(['permission' => 'content.item.create'], self::details($rows[2]));
    }

    #[Test]
    public function aDeniedRoleChangeIsRecordedInItsOwnTransactionWithTheReason(): void
    {
        $roles = $this->roles();
        $principal = $this->userPrincipal($this->alice);

        try {
            $roles->grant($principal, 'alice', 'admin');
            self::fail('Expected a denial.');
        } catch (AccessDenied) {
        }

        $row = self::only('identity.role.manage');
        self::assertSame('denied', $row['outcome']);
        self::assertSame('user', $row['actor_kind']);
        self::assertSame($this->alice->id->toString(), $row['actor_id']);
        self::assertSame(['reason' => 'not_granted'], self::details($row));
        self::assertSame([], self::rows("action = 'identity.role.grant'"), 'The denied change itself left no success row.');
    }

    #[Test]
    public function aDeniedRoleChangeKeepsItsRowEvenInsideACallerThatCatchesTheDenial(): void
    {
        $roles = $this->roles();
        $principal = $this->userPrincipal($this->alice);

        for ($i = 0; $i < 2; ++$i) {
            try {
                $roles->list($principal);
            } catch (AccessDenied) {
            }
        }

        self::assertCount(2, self::rows("outcome = 'denied'"));
    }

    // ---------------------------------------------------------------- reader

    /**
     * A second owner with its own table, in the test database only.
     */
    private function otherOwner(): TableAuditSource
    {
        $c = self::connection();
        $c->execute('CREATE TABLE cv_other_audit (LIKE cv_identity_audit INCLUDING ALL)');
        AuditSchemaAssertion::assertConforms($c, 'cv_other_audit');

        return new TableAuditSource('charta/other', 'cv_other_audit', static fn(): PdoConnection => self::connection());
    }

    private function reader(TableAuditSource $other): AuditQueryService
    {
        $registry = self::registry();

        return new AuditQueryService(
            AuditSourceRegistry::of([new TableAuditSource('charta/identity', 'cv_identity_audit', static fn(): PdoConnection => self::connection()), $other]),
            self::authorizer($registry),
            $this->recorder,
        );
    }

    private function admin(): Principal
    {
        $this->roles()->grant(Principal::operator(), 'alice', 'admin');
        self::connection()->execute('DELETE FROM cv_identity_audit');

        return $this->userPrincipal($this->alice);
    }

    private function insert(string $table, string $at, string $id, string $action = 'identity.auth.login', ?string $actor = null, ?string $resourceType = null, ?string $resourceId = null): void
    {
        AuditTable::append(self::connection(), $table, new AuditEntry(
            Uuid::parse($id),
            new \DateTimeImmutable($at),
            $actor === null ? null : Uuid::parse($actor),
            $actor === null ? AuditActorKind::Cli : AuditActorKind::User,
            $action,
            $resourceType,
            $resourceId,
            AuditOutcome::Success,
            null,
        ));
    }

    #[Test]
    public function theMergedReaderPagesAcrossTwoOwnersWithTiesOnTheInstant(): void
    {
        $other = $this->otherOwner();
        $reader = $this->reader($other);
        $admin = $this->admin();
        $instants = ['2026-12-18 10:00:00.000001+00', '2026-12-18 10:00:00.000002+00', '2026-12-18 10:00:00.000003+00'];
        $n = 0;
        foreach ($instants as $at) {
            // Two entries in each owner share every instant; ids interleave across the owners.
            foreach (['cv_identity_audit', 'cv_other_audit', 'cv_identity_audit', 'cv_other_audit'] as $table) {
                ++$n;
                $this->insert($table, $at, sprintf('0198d5f0-%04x-7000-8000-000000000000', $n));
            }
        }
        $expected = array_column(self::connection()->fetchAll('SELECT id FROM (SELECT id, occurred_at FROM cv_identity_audit UNION ALL SELECT id, occurred_at FROM cv_other_audit) u ORDER BY occurred_at DESC, id DESC'), 'id');
        self::assertCount(12, $expected);

        $seen = [];
        $owners = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $reader->list($admin, new AuditFilter(limit: 5, cursor: $cursor));
            foreach ($page->items as $item) {
                $seen[] = $item['entry']->id->toString();
                $owners[] = $item['owner'];
            }
            $cursor = $page->nextCursor;
            ++$pages;
        } while ($cursor !== null && $pages < 10);

        self::assertSame($expected, $seen, 'The merged order is (occurred_at desc, id desc) with no duplicate and no gap.');
        self::assertSame(3, $pages);
        self::assertContains('charta/identity', $owners);
        self::assertContains('charta/other', $owners);
        // Reading is not audited: the only `identity.audit.read` rows are denials.
        self::assertSame([], self::rows("action = 'identity.audit.read'"));
    }

    #[Test]
    public function theFiltersApplyToEverySource(): void
    {
        $other = $this->otherOwner();
        $reader = $this->reader($other);
        $admin = $this->admin();
        $actor = $this->alice->id->toString();
        $this->insert('cv_identity_audit', '2026-12-18 10:00:00+00', '0198d5f0-0001-7000-8000-000000000000', 'identity.auth.login', $actor, 'user', 'u1');
        $this->insert('cv_identity_audit', '2026-12-18 11:00:00+00', '0198d5f0-0002-7000-8000-000000000000', 'identity.auth.logout', null, 'user', 'u2');
        $this->insert('cv_other_audit', '2026-12-18 12:00:00+00', '0198d5f0-0003-7000-8000-000000000000', 'identity.auth.login', $actor, 'item', 'u1');
        $this->insert('cv_other_audit', '2026-12-18 13:00:00+00', '0198d5f0-0004-7000-8000-000000000000', 'content.item.create', null, 'item', 'u9');
        $ids = static fn(\ChartaVacua\Identity\Audit\AuditPage $page): array => array_map(static fn(array $i): string => substr($i['entry']->id->toString(), 9, 4), $page->items);

        self::assertSame(['0003', '0001'], $ids($reader->list($admin, new AuditFilter(action: 'identity.auth.login'))));
        self::assertSame(['0003', '0001'], $ids($reader->list($admin, new AuditFilter(actorId: Uuid::parse($actor)))));
        self::assertSame(['0002', '0001'], $ids($reader->list($admin, new AuditFilter(resourceType: 'user'))));
        self::assertSame(['0003'], $ids($reader->list($admin, new AuditFilter(resourceType: 'item', resourceId: 'u1'))));
        self::assertSame(['0004', '0003'], $ids($reader->list($admin, new AuditFilter(from: new \DateTimeImmutable('2026-12-18T12:00:00+00:00')))));
        self::assertSame(['0002', '0001'], $ids($reader->list($admin, new AuditFilter(to: new \DateTimeImmutable('2026-12-18T11:00:00+00:00')))));
        self::assertSame(['0004', '0003'], $ids($reader->list($admin, new AuditFilter(owner: 'charta/other'))));
    }

    #[Test]
    public function theReaderDeniesAUserWithoutTheAuditPermissionAndRecordsTheDenial(): void
    {
        $reader = $this->reader($this->otherOwner());
        $this->roles()->grant(Principal::operator(), 'alice', 'editor');
        self::connection()->execute('DELETE FROM cv_identity_audit');

        try {
            $reader->list($this->userPrincipal($this->alice), new AuditFilter());
            self::fail('Expected a denial.');
        } catch (AccessDenied) {
        }

        $row = self::only('identity.audit.read');
        self::assertSame('denied', $row['outcome']);
        self::assertSame($this->alice->id->toString(), $row['actor_id']);
    }

    #[Test]
    public function noAuditRowHoldsASecretAfterEveryFlow(): void
    {
        $this->loginSuccessAndFailureAreAuditedWithTheUserAsActor();
        $this->tokenCreationAndRevocationAreAudited();

        foreach (self::rows() as $row) {
            foreach (array_keys(self::details($row)) as $key) {
                self::assertDoesNotMatchRegularExpression('/password|secret|code|csrf/i', $key);
            }
            self::assertStringNotContainsString(self::PASSWORD, json_encode($row, JSON_THROW_ON_ERROR));
        }
    }
}
