<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Database\Connection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Application\IdentityRepositories;
use ChartaVacua\Identity\Application\IdentityRepositoryFactory;
use ChartaVacua\Identity\Application\UserAdminService;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Authz\PermissionDefinition;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Identity\Authz\RbacAuthorizer;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Identity\Application\StoredPermissionGrants;
use ChartaVacua\Kernel\Clock\SystemClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/IdentityDatabase.php';
require_once __DIR__ . '/IdentityKit.php';

/**
 * Unique-violation races and the batched role query of the user admin service (E16_T003) on a real engine.
 *
 * A race is simulated with a connection decorator that runs a conflicting write on the same transaction right before
 * a chosen statement: the pre-check of the service has already passed, so the write reaches the unique index.
 * Concrete classes name the engine.
 */
abstract class IdentityUserAdminRaceCases extends TestCase
{
    private const string PASSWORD = 'correct horse battery staple';

    private static ?IdentityDatabase $db = null;

    /** @var \ArrayObject<int, string> every statement run through the spy connection */
    private \ArrayObject $log;

    /** @var (\Closure(string, Connection): void)|null runs before each statement */
    private ?\Closure $before = null;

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
        $this->log = new \ArrayObject();
        $this->before = null;
    }

    #[Test]
    public function updateMapsAConcurrentEmailDuplicateTo409AndWritesNoAudit(): void
    {
        $victim = $this->createUser('victim', 'victim@example.com');
        $this->createUser('other', 'other@example.com');
        self::db()->connection()->execute('DELETE FROM cv_identity_audit');
        // Right before the UPDATE, a "concurrent request" takes the address.
        $this->before = static function (string $sql, Connection $connection): void {
            if (str_starts_with($sql, 'UPDATE cv_identity_user SET display_name')) {
                $connection->execute("INSERT INTO cv_identity_user (id, username, email, display_name, status, created_at, updated_at) VALUES (gen_random_uuid(), 'racer', 'taken@example.com', 'Racer', 'active', now(), now())");
            }
        };

        try {
            $this->service()->update(Principal::operator(), $victim->id, null, true, 'taken@example.com', null);
            self::fail('A duplicate email must be refused.');
        } catch (IdentityException $e) {
            self::assertSame('identity.user.email_taken', $e->identityCode->value);
        }

        self::assertSame(0, $this->scalar('SELECT count(*) AS n FROM cv_identity_audit'));
        self::assertSame(0, $this->scalar("SELECT count(*) AS n FROM cv_identity_user WHERE username = 'racer'"), 'The transaction rolled back.');
        self::assertSame('victim@example.com', self::db()->connection()->fetchOne("SELECT email FROM cv_identity_user WHERE username = 'victim'")['email'] ?? null);
    }

    #[Test]
    public function createMapsAConcurrentUsernameAndEmailDuplicate(): void
    {
        foreach ([['racer', 'racer@example.com', 'fresh', null, 'identity.user.username_taken'], ['racer', 'racer@example.com', 'fresh', 'racer@example.com', 'identity.user.email_taken']] as [$racerName, $racerEmail, $name, $email, $expected]) {
            $this->log->exchangeArray([]);
            $this->before = static function (string $sql, Connection $connection) use ($racerName, $racerEmail): void {
                if (str_starts_with($sql, 'INSERT INTO cv_identity_user (')) {
                    $connection->execute("INSERT INTO cv_identity_user (id, username, email, display_name, status, created_at, updated_at) VALUES (gen_random_uuid(), '" . $racerName . "', '" . $racerEmail . "', 'Racer', 'active', now(), now()) ON CONFLICT DO NOTHING");
                }
            };
            $username = $expected === 'identity.user.username_taken' ? $racerName : $name;
            try {
                $this->service()->create(Principal::operator(), $username, $email, null, []);
                self::fail('A duplicate must be refused.');
            } catch (IdentityException $e) {
                self::assertSame($expected, $e->identityCode->value);
            }
            self::assertSame(0, $this->scalar('SELECT count(*) AS n FROM cv_identity_audit'));
            self::db()->clear();
        }
    }

    #[Test]
    public function listLoadsTheRolesOfAPageWithOneQuery(): void
    {
        $zero = $this->createUser('zero', null);
        $one = $this->createUser('one', null);
        $many = $this->createUser('many', null);
        $c = self::db()->connection();
        $c->execute("INSERT INTO cv_identity_user_role (user_id, role_key) VALUES (:u, 'admin')", ['u' => $one->id]);
        foreach (['editor', 'admin', 'reader'] as $role) {
            $c->execute('INSERT INTO cv_identity_user_role (user_id, role_key) VALUES (:u, :r)', ['u' => $many->id, 'r' => $role]);
        }
        $this->log->exchangeArray([]);

        $page = $this->service()->list(Principal::operator(), null, null, null, null);

        $roles = [];
        foreach ($page->items as $view) {
            $roles[$view->user->username->value] = $view->roles;
        }
        self::assertSame(['many' => ['admin', 'editor', 'reader'], 'one' => ['admin'], 'zero' => []], $roles);
        self::assertSame($zero->username->value, 'zero');
        $roleQueries = array_filter($this->log->getArrayCopy(), static fn(string $sql): bool => str_contains($sql, 'cv_identity_user_role'));
        self::assertCount(1, $roleQueries, 'One role query for the whole page.');
    }

    #[Test]
    public function listOfAnEmptyPageRunsNoRoleQuery(): void
    {
        $this->service()->list(Principal::operator(), null, null, null, null);

        self::assertSame([], array_filter($this->log->getArrayCopy(), static fn(string $sql): bool => str_contains($sql, 'cv_identity_user_role')));
    }

    private function service(): UserAdminService
    {
        $db = self::db();
        $transactions = new TransactionManager($db->connection());
        $clock = new SystemClock();
        $registry = PermissionRegistry::of(array_map(
            static fn(string $p): PermissionDefinition => new PermissionDefinition($p, 'charta/identity', 'identity.permission.label.x'),
            ['identity.user.read', 'identity.user.manage', 'identity.role.manage'],
        ));
        $inner = new PgRepositoryFactory();
        $factory = new class ($inner, $this) implements IdentityRepositoryFactory {
            public function __construct(private readonly IdentityRepositoryFactory $inner, private readonly IdentityUserAdminRaceCases $test) {}

            public function create(Connection $connection): IdentityRepositories
            {
                return $this->inner->create($this->test->spy($connection));
            }
        };
        $useCases = IdentityKit::useCases($db->connection(), $clock);
        $authorizer = new RbacAuthorizer($registry, new StoredPermissionGrants($transactions, new PgRepositoryFactory()));

        return new UserAdminService($transactions, $factory, $authorizer, $registry, $useCases->issueResetToken, new \ChartaVacua\Identity\Application\NoopCredentialRevoker(), $clock, IdentityKit::audit($transactions, $clock));
    }

    /** @internal used by the anonymous factory of {@see self::service()} */
    public function spy(Connection $connection): Connection
    {
        return new class ($connection, $this->log, $this->before) implements Connection {
            /** @param \ArrayObject<int, string> $log */
            public function __construct(private readonly Connection $inner, private readonly \ArrayObject $log, private readonly ?\Closure $before) {}

            public function execute(string $sql, array $params = []): int
            {
                $this->seen($sql);

                return $this->inner->execute($sql, $params);
            }

            public function fetchAll(string $sql, array $params = []): array
            {
                $this->seen($sql);

                return $this->inner->fetchAll($sql, $params);
            }

            public function fetchOne(string $sql, array $params = []): ?array
            {
                $this->seen($sql);

                return $this->inner->fetchOne($sql, $params);
            }

            private function seen(string $sql): void
            {
                $this->log->append($sql);
                if ($this->before !== null) {
                    ($this->before)(trim($sql), $this->inner);
                }
            }
        };
    }

    private function createUser(string $name, ?string $email): User
    {
        return IdentityKit::useCases(self::db()->connection(), new SystemClock())->createUser->execute($name, $email, ucfirst($name), self::PASSWORD);
    }

    private function scalar(string $sql): int
    {
        return (int) (self::db()->connection()->fetchOne($sql)['n'] ?? -1);
    }

    private static function db(): IdentityDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }
}
