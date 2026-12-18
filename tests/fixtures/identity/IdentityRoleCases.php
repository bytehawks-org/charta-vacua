<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\Identity;

use ChartaVacua\Database\DatabaseException;
use ChartaVacua\Database\PdoConnection;
use ChartaVacua\Database\TransactionManager;
use ChartaVacua\Identity\Application\MfaEnrolmentPolicy;
use ChartaVacua\Identity\Application\RoleService;
use ChartaVacua\Identity\Application\StoredPermissionGrants;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Authz\PermissionDefinition;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Identity\Authz\RbacAuthorizer;
use ChartaVacua\Identity\Authz\ResourceRef;
use ChartaVacua\Identity\Domain\User\User;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\Infrastructure\Persistence\PgRepositoryFactory;
use ChartaVacua\Kernel\Clock\SystemClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/IdentityDatabase.php';
require_once __DIR__ . '/IdentityKit.php';

/**
 * Roles (migration 0005), the role repository, the role service, the authorizer over stored roles and the
 * MFA enrolment policy on a real engine (ADR-026 sections 1 to 3). Concrete classes name the engine.
 */
abstract class IdentityRoleCases extends TestCase
{
    private const string PASSWORD = 'correct horse battery staple';

    private const array CONTENT_PERMISSIONS = [
        'content.item.read', 'content.item.create', 'content.item.update', 'content.item.update_own', 'content.draft.read',
        'content.draft.read_own', 'content.item.delete', 'content.item.delete_own', 'content.item.publish',
    ];
    private const array IDENTITY_PERMISSIONS = ['identity.user.read', 'identity.user.manage', 'identity.role.manage', 'identity.token.manage', 'identity.audit.read'];

    private static ?IdentityDatabase $db = null;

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
        // Tests change role permissions: put the seed back.
        $c->execute("DELETE FROM cv_identity_role WHERE NOT builtin");
        $c->execute("DELETE FROM cv_identity_role_permission WHERE permission NOT IN ('" . implode("','", [...self::CONTENT_PERMISSIONS, ...self::IDENTITY_PERMISSIONS]) . "')");
    }

    private static function db(): IdentityDatabase
    {
        return self::$db ?? throw new \LogicException('No database.');
    }

    private static function connection(): PdoConnection
    {
        return self::db()->connection();
    }

    private static function createUser(string $name): User
    {
        return IdentityKit::useCases(self::connection(), new SystemClock())->createUser->execute($name, null, ucfirst($name), self::PASSWORD);
    }

    /**
     * @param list<string>|null $tokenPermissions
     */
    private static function principal(User $user, PrincipalKind $kind = PrincipalKind::User, ?array $tokenPermissions = null): Principal
    {
        return new Principal($kind, $user->id, $user->username->value, $user->displayName, 'cred', new \DateTimeImmutable(), true, null, $tokenPermissions);
    }

    /**
     * @param list<string> $permissions
     */
    private static function registry(array $permissions): PermissionRegistry
    {
        return PermissionRegistry::of(array_map(
            static fn(string $p): PermissionDefinition => new PermissionDefinition($p, 'charta/x', 'x.permission.label.x'),
            $permissions,
        ));
    }

    private static function authorizer(?PermissionRegistry $registry = null): RbacAuthorizer
    {
        return new RbacAuthorizer(
            $registry ?? self::registry([...self::CONTENT_PERMISSIONS, ...self::IDENTITY_PERMISSIONS]),
            new StoredPermissionGrants(new TransactionManager(self::connection()), new PgRepositoryFactory()),
        );
    }

    private static function service(?PermissionRegistry $registry = null): RoleService
    {
        $registry ??= self::registry([...self::CONTENT_PERMISSIONS, ...self::IDENTITY_PERMISSIONS]);

        return new RoleService(new TransactionManager(self::connection()), new PgRepositoryFactory(), self::authorizer($registry), $registry, new SystemClock(), IdentityKit::audit(new TransactionManager(self::connection()), new SystemClock()));
    }

    private static function assign(User $user, string $role): void
    {
        self::service()->grant(Principal::operator(), $user->username->value, $role);
    }

    /**
     * @return list<string>
     */
    private static function permissionsOfRole(string $role): array
    {
        return array_map(
            static fn(array $row): string => (string) $row['permission'],
            self::connection()->fetchAll('SELECT permission FROM cv_identity_role_permission WHERE role_key = :r ORDER BY permission', ['r' => $role]),
        );
    }

    // ------------------------------------------------------------- migration

    #[Test]
    public function theFourBuiltInRolesAreSeededWithTheAdr027Mapping(): void
    {
        $rows = self::connection()->fetchAll('SELECT key, label_key, builtin FROM cv_identity_role ORDER BY key');

        self::assertSame(['admin', 'author', 'editor', 'reader'], array_column($rows, 'key'));
        foreach ($rows as $row) {
            self::assertTrue((bool) $row['builtin']);
            self::assertSame('identity.role.label.' . $row['key'], $row['label_key']);
        }
        $reader = ['content.item.read'];
        $author = [...$reader, 'content.item.create', 'content.item.update_own', 'content.draft.read_own', 'content.item.delete_own'];
        $editor = [...$author, 'content.item.update', 'content.draft.read', 'content.item.delete', 'content.item.publish'];
        $admin = [...$editor, ...self::IDENTITY_PERMISSIONS];
        foreach (['reader' => $reader, 'author' => $author, 'editor' => $editor, 'admin' => $admin] as $role => $expected) {
            $expected = array_values(array_unique($expected));
            sort($expected);
            self::assertSame($expected, self::permissionsOfRole($role), $role);
        }
    }

    #[Test]
    public function onlyAdminHoldsTheIdentityPermissions(): void
    {
        $rows = self::connection()->fetchAll("SELECT DISTINCT role_key FROM cv_identity_role_permission WHERE permission LIKE 'identity.%'");

        self::assertSame(['admin'], array_column($rows, 'role_key'));
    }

    #[Test]
    public function aBuiltInRoleCannotBeDeleted(): void
    {
        try {
            self::connection()->execute("DELETE FROM cv_identity_role WHERE key = 'reader'");
            self::fail('Expected the database to refuse the delete.');
        } catch (DatabaseException) {
            // expected
        }
        self::assertSame(4, (int) (self::connection()->fetchOne('SELECT count(*) AS n FROM cv_identity_role')['n'] ?? -1));
    }

    #[Test]
    public function aCustomRoleCanBeDeletedWithItsPermissionsButNotWhileAssigned(): void
    {
        $c = self::connection();
        $c->execute("INSERT INTO cv_identity_role (key, label_key, builtin) VALUES ('custom', 'identity.role.label.custom', false)");
        $c->execute("INSERT INTO cv_identity_role_permission (role_key, permission) VALUES ('custom', 'content.item.read')");
        $user = self::createUser('alice');
        $c->execute("INSERT INTO cv_identity_user_role (user_id, role_key) VALUES (:u, 'custom')", ['u' => $user->id]);

        try {
            $c->execute("DELETE FROM cv_identity_role WHERE key = 'custom'");
            self::fail('A role with assignments must not be deleted.');
        } catch (DatabaseException) {
            // expected: the user_role foreign key restricts
        }
        $c->execute("DELETE FROM cv_identity_user_role WHERE role_key = 'custom'");
        $c->execute("DELETE FROM cv_identity_role WHERE key = 'custom'");

        self::assertSame([], self::permissionsOfRole('custom'));
    }

    #[Test]
    public function badKeysAndPermissionsAreRefusedByTheDatabase(): void
    {
        $c = self::connection();
        $refused = 0;
        foreach ([
            ["INSERT INTO cv_identity_role (key, label_key) VALUES ('Bad Key', 'x.role.label.x')", []],
            ["INSERT INTO cv_identity_role (key, label_key) VALUES ('a', 'x.role.label.x')", []],
            ["INSERT INTO cv_identity_role_permission (role_key, permission) VALUES ('reader', 'content.*.*')", []],
            ["INSERT INTO cv_identity_role_permission (role_key, permission) VALUES ('reader', 'Content.item.read')", []],
            ["INSERT INTO cv_identity_role_permission (role_key, permission) VALUES ('nope', 'content.item.read')", []],
        ] as [$sql, $params]) {
            try {
                $c->execute($sql, $params);
                self::fail('Expected a constraint violation: ' . $sql);
            } catch (DatabaseException) {
                ++$refused;
            }
        }
        self::assertSame(5, $refused);
    }

    #[Test]
    public function aUserRoleNeedsAnExistingRoleAndGoesWithItsUser(): void
    {
        $c = self::connection();
        $user = self::createUser('alice');
        try {
            $c->execute("INSERT INTO cv_identity_user_role (user_id, role_key) VALUES (:u, 'ghost')", ['u' => $user->id]);
            self::fail('Expected a foreign key violation.');
        } catch (DatabaseException) {
            // expected
        }
        self::assign($user, 'editor');
        self::assertSame(1, (int) ($c->fetchOne('SELECT count(*) AS n FROM cv_identity_user_role')['n'] ?? -1));

        $c->execute('DELETE FROM cv_identity_user WHERE id = :u', ['u' => $user->id]);

        self::assertSame(0, (int) ($c->fetchOne('SELECT count(*) AS n FROM cv_identity_user_role')['n'] ?? -1));
        self::assertSame(4, (int) ($c->fetchOne('SELECT count(*) AS n FROM cv_identity_role')['n'] ?? -1));
    }

    // ----------------------------------------------------------- role service

    #[Test]
    public function grantAndRevokeAreIdempotent(): void
    {
        self::createUser('alice');
        $service = self::service();
        $operator = Principal::operator();

        self::assertTrue($service->grant($operator, 'alice', 'author'));
        self::assertFalse($service->grant($operator, 'alice', 'author'));
        self::assertTrue($service->revoke($operator, 'alice', 'author'));
        self::assertFalse($service->revoke($operator, 'alice', 'author'));
    }

    #[Test]
    public function anUnknownUserOrRoleIsNamedByAStableCode(): void
    {
        self::createUser('alice');
        $service = self::service();
        $operator = Principal::operator();
        foreach ([
            [fn() => $service->grant($operator, 'ghost', 'author'), IdentityErrorCode::UserNotFound],
            [fn() => $service->grant($operator, 'alice', 'ghost'), IdentityErrorCode::RoleNotFound],
            [fn() => $service->grant($operator, 'alice', 'Bad Role!'), IdentityErrorCode::RoleNotFound],
            [fn() => $service->revoke($operator, 'ghost', 'author'), IdentityErrorCode::UserNotFound],
            [fn() => $service->revoke($operator, 'alice', 'ghost'), IdentityErrorCode::RoleNotFound],
            [fn() => $service->addPermission($operator, 'ghost', 'content.item.read'), IdentityErrorCode::RoleNotFound],
            [fn() => $service->removePermission($operator, 'ghost', 'content.item.read'), IdentityErrorCode::RoleNotFound],
        ] as [$call, $expected]) {
            try {
                $call();
                self::fail('Expected ' . $expected->value);
            } catch (IdentityException $e) {
                self::assertSame($expected, $e->identityCode);
            }
        }
    }

    #[Test]
    public function aPermissionNoActiveModuleDeclaresCannotBeAdded(): void
    {
        try {
            self::service()->addPermission(Principal::operator(), 'reader', 'billing.invoice.read');
            self::fail('Expected a rejection.');
        } catch (IdentityException $e) {
            self::assertSame(IdentityErrorCode::RoleInvalidPermission, $e->identityCode);
        }
        self::assertNotContains('billing.invoice.read', self::permissionsOfRole('reader'));
    }

    #[Test]
    public function aDeclaredPermissionCanBeAddedAndRemoved(): void
    {
        $service = self::service();
        $operator = Principal::operator();

        self::assertTrue($service->addPermission($operator, 'reader', 'content.item.publish'));
        self::assertFalse($service->addPermission($operator, 'reader', 'content.item.publish'));
        self::assertContains('content.item.publish', self::permissionsOfRole('reader'));
        self::assertTrue($service->removePermission($operator, 'reader', 'content.item.publish'));
        self::assertFalse($service->removePermission($operator, 'reader', 'content.item.publish'));
        self::assertSame(['content.item.read'], self::permissionsOfRole('reader'));
    }

    #[Test]
    public function listMarksPermissionsThatNoActiveModuleDeclares(): void
    {
        // Only the identity module is active: the content permissions of the roles are inactive.
        $registry = self::registry(self::IDENTITY_PERMISSIONS);
        $overviews = self::service($registry)->list(Principal::operator());

        $byKey = [];
        foreach ($overviews as $overview) {
            $byKey[$overview->role->key] = $overview;
        }
        self::assertSame(['admin', 'author', 'editor', 'reader'], array_keys($byKey));
        self::assertSame(['content.item.read'], $byKey['reader']->inactivePermissions);
        self::assertSame([], array_values(array_intersect($byKey['admin']->inactivePermissions, self::IDENTITY_PERMISSIONS)));
        self::assertContains('content.item.publish', $byKey['admin']->inactivePermissions);
    }

    #[Test]
    public function theRoleServiceAuthorizesRoleManage(): void
    {
        $reader = self::createUser('reader1');
        $admin = self::createUser('admin1');
        self::assign($reader, 'reader');
        self::assign($admin, 'admin');
        $service = self::service();
        self::createUser('target');

        try {
            $service->grant(self::principal($reader), 'target', 'admin');
            self::fail('A reader must not manage roles.');
        } catch (AccessDenied $e) {
            self::assertSame('identity.role.manage', $e->permission);
        }
        try {
            $service->list(self::principal($reader));
            self::fail('A reader must not list roles.');
        } catch (AccessDenied) {
            // expected
        }
        self::assertTrue($service->grant(self::principal($admin), 'target', 'editor'));
        self::assertSame(0, (int) (self::connection()->fetchOne("SELECT count(*) AS n FROM cv_identity_user_role WHERE role_key = 'admin' AND user_id <> :a", ['a' => $admin->id])['n'] ?? -1));
    }

    // ----------------------------------------------- authorizer over stored roles

    #[Test]
    public function aRoleChangeShowsOnTheNextPrincipal(): void
    {
        $user = self::createUser('alice');
        $authorizer = self::authorizer();

        self::assertFalse($authorizer->decide(self::principal($user), 'content.item.read')->allowed);
        self::assign($user, 'reader');
        self::assertTrue($authorizer->decide(self::principal($user), 'content.item.read')->allowed);
        self::service()->revoke(Principal::operator(), 'alice', 'reader');
        self::assertFalse($authorizer->decide(self::principal($user), 'content.item.read')->allowed);
    }

    #[Test]
    public function theBuiltInRolesGrantTheAdr027MappingThroughTheAuthorizer(): void
    {
        $authorizer = self::authorizer();
        $own = self::createUser('mine');
        $other = self::createUser('theirs');
        $ownItem = new ResourceRef('content', 'i1', $own->id);
        $otherItem = new ResourceRef('content', 'i2', $other->id);

        $expect = [
            'reader' => ['read' => true, 'create' => false, 'updateOwn' => false, 'updateOther' => false, 'publish' => false, 'users' => false],
            'author' => ['read' => true, 'create' => true, 'updateOwn' => true, 'updateOther' => false, 'publish' => false, 'users' => false],
            'editor' => ['read' => true, 'create' => true, 'updateOwn' => true, 'updateOther' => true, 'publish' => true, 'users' => false],
            'admin' => ['read' => true, 'create' => true, 'updateOwn' => true, 'updateOther' => true, 'publish' => true, 'users' => true],
        ];
        foreach ($expect as $role => $want) {
            self::service()->revoke(Principal::operator(), 'mine', 'reader');
            foreach (array_keys($expect) as $r) {
                self::service()->revoke(Principal::operator(), 'mine', $r);
            }
            self::assign($own, $role);
            $principal = self::principal($own);
            self::assertSame($want['read'], $authorizer->decide($principal, 'content.item.read')->allowed, $role . ' read');
            self::assertSame($want['create'], $authorizer->decide($principal, 'content.item.create')->allowed, $role . ' create');
            self::assertSame($want['updateOwn'], $authorizer->decide($principal, 'content.item.update', $ownItem)->allowed, $role . ' update own');
            self::assertSame($want['updateOther'], $authorizer->decide($principal, 'content.item.update', $otherItem)->allowed, $role . ' update other');
            self::assertSame($want['publish'], $authorizer->decide($principal, 'content.item.publish')->allowed, $role . ' publish');
            self::assertSame($want['users'], $authorizer->decide($principal, 'identity.user.manage')->allowed, $role . ' users');
        }
    }

    #[Test]
    public function severalRolesGiveTheUnion(): void
    {
        $user = self::createUser('alice');
        self::assign($user, 'reader');
        self::connection()->execute("INSERT INTO cv_identity_role (key, label_key, builtin) VALUES ('publisher', 'identity.role.label.publisher', false)");
        self::connection()->execute("INSERT INTO cv_identity_role_permission (role_key, permission) VALUES ('publisher', 'content.item.publish')");
        self::assign($user, 'publisher');
        $authorizer = self::authorizer();
        $principal = self::principal($user);

        self::assertTrue($authorizer->decide($principal, 'content.item.read')->allowed);
        self::assertTrue($authorizer->decide($principal, 'content.item.publish')->allowed);
        self::assertFalse($authorizer->decide($principal, 'content.item.delete')->allowed);
    }

    #[Test]
    public function aPermissionOfAnInactiveModuleIsNeverGrantedEvenWhenARoleListsIt(): void
    {
        $user = self::createUser('alice');
        self::assign($user, 'editor');
        // The content module is not active: its permissions are not in the registry.
        $authorizer = self::authorizer(self::registry(self::IDENTITY_PERMISSIONS));

        self::assertFalse($authorizer->decide(self::principal($user), 'content.item.read')->allowed);
        self::assertFalse($authorizer->decide(self::principal($user), 'content.item.publish')->allowed);
    }

    #[Test]
    public function aTokenPrincipalIsNarrowedByItsListAndEmptyMeansNothing(): void
    {
        $user = self::createUser('alice');
        self::assign($user, 'editor');
        $authorizer = self::authorizer();

        self::assertTrue($authorizer->decide(self::principal($user, PrincipalKind::Token, null), 'content.item.publish')->allowed);
        self::assertTrue($authorizer->decide(self::principal($user, PrincipalKind::Token, ['content.item.read']), 'content.item.read')->allowed);
        self::assertFalse($authorizer->decide(self::principal($user, PrincipalKind::Token, ['content.item.read']), 'content.item.publish')->allowed);
        self::assertFalse($authorizer->decide(self::principal($user, PrincipalKind::Token, []), 'content.item.read')->allowed);
    }

    // ------------------------------------------------------ MFA enrolment policy

    private static function policy(string ...$roles): MfaEnrolmentPolicy
    {
        return new MfaEnrolmentPolicy(new TransactionManager(self::connection()), new PgRepositoryFactory(), array_values($roles));
    }

    private static function confirmTotp(User $user): void
    {
        // Secret contents do not matter here: the policy reads only whether the enrolment is confirmed.
        $repository = (new PgRepositoryFactory())->create(self::connection())->totp;
        $repository->startPending($user->id, str_repeat("\x01", 72), 1, new \DateTimeImmutable());
        $repository->confirm($user->id, new \DateTimeImmutable(), 1);
    }

    #[Test]
    public function aUserWithARequiredRoleAndNoConfirmedTotpMustEnrol(): void
    {
        $user = self::createUser('alice');
        self::assign($user, 'admin');

        self::assertTrue(self::policy('admin')->isEnrolmentRequired(self::principal($user)));
    }

    #[Test]
    public function aPendingEnrolmentStillRequiresEnrolment(): void
    {
        $user = self::createUser('alice');
        self::assign($user, 'admin');
        (new PgRepositoryFactory())->create(self::connection())->totp->startPending($user->id, str_repeat("\x01", 72), 1, new \DateTimeImmutable());

        self::assertTrue(self::policy('admin')->isEnrolmentRequired(self::principal($user)));
    }

    #[Test]
    public function aConfirmedTotpEndsTheRequirement(): void
    {
        $user = self::createUser('alice');
        self::assign($user, 'admin');
        self::confirmTotp($user);

        self::assertFalse(self::policy('admin')->isEnrolmentRequired(self::principal($user)));
    }

    #[Test]
    public function aUserWithoutARequiredRoleNeverMustEnrol(): void
    {
        $editor = self::createUser('editor1');
        $none = self::createUser('plain');
        self::assign($editor, 'editor');

        self::assertFalse(self::policy('admin')->isEnrolmentRequired(self::principal($editor)));
        self::assertFalse(self::policy('admin')->isEnrolmentRequired(self::principal($none)));
    }

    #[Test]
    public function theRequiredRolesComeFromTheSetting(): void
    {
        $editor = self::createUser('editor1');
        self::assign($editor, 'editor');

        self::assertTrue(self::policy('admin', 'editor')->isEnrolmentRequired(self::principal($editor)));
        self::assertFalse(self::policy()->isEnrolmentRequired(self::principal($editor)), 'An empty list disables the rule.');
    }

    #[Test]
    public function theOperatorNeverMustEnrol(): void
    {
        self::assertFalse(self::policy('admin')->isEnrolmentRequired(Principal::operator()));
    }

    #[Test]
    public function theAnswerIsFixedForTheLifeOfAPrincipalObject(): void
    {
        $user = self::createUser('alice');
        self::assign($user, 'admin');
        $policy = self::policy('admin');
        $principal = self::principal($user);

        self::assertTrue($policy->isEnrolmentRequired($principal));
        self::confirmTotp($user);
        self::assertTrue($policy->isEnrolmentRequired($principal), 'Same request, same answer.');
        self::assertFalse($policy->isEnrolmentRequired(self::principal($user)), 'The next request sees the change.');
    }
}
