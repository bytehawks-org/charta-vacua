<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Authz;

use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\Auth\PrincipalKind;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Identity\Authz\Decision;
use ChartaVacua\Identity\Authz\DecisionReason;
use ChartaVacua\Identity\Authz\PermissionDefinition;
use ChartaVacua\Identity\Authz\PermissionGrants;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Identity\Authz\RbacAuthorizer;
use ChartaVacua\Identity\Authz\ResourceRef;
use ChartaVacua\Identity\Domain\User\UserId;
use ChartaVacua\Identity\IdentityErrorCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/** Counts the reads and answers from a fixed list. */
final class FixedGrants implements PermissionGrants
{
    public int $reads = 0;

    /** @param list<string> $permissions */
    public function __construct(public array $permissions) {}

    public function permissionsOf(UserId $userId): array
    {
        ++$this->reads;

        return $this->permissions;
    }
}

#[CoversClass(RbacAuthorizer::class)]
#[CoversClass(Decision::class)]
#[CoversClass(AccessDenied::class)]
#[CoversClass(Principal::class)]
final class RbacAuthorizerTest extends TestCase
{
    private const array ACTIVE = [
        'content.item.read', 'content.item.update', 'content.item.update_own', 'content.item.delete', 'content.item.publish',
        'identity.role.manage',
    ];

    private static function registry(): PermissionRegistry
    {
        return PermissionRegistry::of(array_map(
            static fn(string $permission): PermissionDefinition => new PermissionDefinition($permission, 'charta/x', 'x.permission.label.x'),
            self::ACTIVE,
        ));
    }

    /**
     * @param list<string>|null $tokenPermissions
     */
    private static function principal(PrincipalKind $kind = PrincipalKind::User, ?UserId $id = null, ?array $tokenPermissions = null): Principal
    {
        return new Principal($kind, $id ?? UserId::generate(), 'alice', 'Alice', 'cred', new \DateTimeImmutable(), true, null, $tokenPermissions);
    }

    /**
     * @param list<string> $granted
     */
    private static function authorizer(array $granted): RbacAuthorizer
    {
        return new RbacAuthorizer(self::registry(), new FixedGrants($granted));
    }

    #[Test]
    public function aPrincipalWithoutGrantsIsDenied(): void
    {
        $decision = self::authorizer([])->decide(self::principal(), 'content.item.read');

        self::assertFalse($decision->allowed);
        self::assertSame(DecisionReason::NotGranted, $decision->reason);
    }

    #[Test]
    public function aGrantedActivePermissionIsAllowed(): void
    {
        $decision = self::authorizer(['content.item.read'])->decide(self::principal(), 'content.item.read');

        self::assertTrue($decision->allowed);
        self::assertSame(DecisionReason::Granted, $decision->reason);
    }

    #[Test]
    public function theUnionOfTheRolesIsTheEffectiveSet(): void
    {
        // The grants port already returns the union of the roles of the user.
        $authorizer = self::authorizer(['content.item.read', 'content.item.publish']);
        $principal = self::principal();

        self::assertTrue($authorizer->decide($principal, 'content.item.read')->allowed);
        self::assertTrue($authorizer->decide($principal, 'content.item.publish')->allowed);
        self::assertFalse($authorizer->decide($principal, 'content.item.delete')->allowed);
    }

    #[Test]
    public function aListedPermissionOfNoActiveModuleIsNeverGranted(): void
    {
        $authorizer = self::authorizer(['billing.invoice.read', 'content.item.read']);
        $principal = self::principal();

        $decision = $authorizer->decide($principal, 'billing.invoice.read');
        self::assertFalse($decision->allowed);
        self::assertSame(DecisionReason::InactivePermission, $decision->reason);
        self::assertTrue($authorizer->decide($principal, 'content.item.read')->allowed);
    }

    #[Test]
    public function aWildcardIsNotAPermission(): void
    {
        $authorizer = self::authorizer(['*', 'content.item.*', 'content.*.*']);

        foreach (['*', 'content.item.*', 'content.item.read'] as $asked) {
            self::assertFalse($authorizer->decide(self::principal(), $asked)->allowed, $asked);
        }
    }

    #[Test]
    public function theOwnVariantGrantsWhenTheResourceNamesThePrincipalAsOwner(): void
    {
        $owner = UserId::generate();
        $authorizer = self::authorizer(['content.item.update_own']);
        $principal = self::principal(id: $owner);

        $decision = $authorizer->decide($principal, 'content.item.update', new ResourceRef('content', 'item-1', $owner));

        self::assertTrue($decision->allowed);
        self::assertSame(DecisionReason::Granted, $decision->reason);
    }

    #[Test]
    public function theOwnVariantDeniesForAnotherOwner(): void
    {
        $authorizer = self::authorizer(['content.item.update_own']);

        $decision = $authorizer->decide(self::principal(), 'content.item.update', new ResourceRef('content', 'item-1', UserId::generate()));

        self::assertFalse($decision->allowed);
        self::assertSame(DecisionReason::NotOwner, $decision->reason);
    }

    #[Test]
    public function theOwnVariantDoesNotApplyWithoutAResourceOrWithoutAnOwner(): void
    {
        $authorizer = self::authorizer(['content.item.update_own']);
        $principal = self::principal();

        self::assertFalse($authorizer->decide($principal, 'content.item.update')->allowed);
        self::assertFalse($authorizer->decide($principal, 'content.item.update', new ResourceRef('content', 'item-1'))->allowed);
        self::assertSame(DecisionReason::NotOwner, $authorizer->decide($principal, 'content.item.update', new ResourceRef('content', 'item-1'))->reason);
    }

    #[Test]
    public function theBasePermissionBeatsTheOwnRule(): void
    {
        $authorizer = self::authorizer(['content.item.update', 'content.item.update_own']);

        self::assertTrue($authorizer->decide(self::principal(), 'content.item.update', new ResourceRef('content', 'item-1', UserId::generate()))->allowed);
    }

    #[Test]
    public function aPrincipalWithoutTheOwnPermissionIsNotGrantedEvenAsOwner(): void
    {
        $owner = UserId::generate();
        $decision = self::authorizer(['content.item.read'])->decide(self::principal(id: $owner), 'content.item.update', new ResourceRef('content', 'item-1', $owner));

        self::assertFalse($decision->allowed);
        self::assertSame(DecisionReason::NotGranted, $decision->reason);
    }

    #[Test]
    public function anOwnPermissionAskedDirectlyFollowsTheSameOwnershipRule(): void
    {
        $owner = UserId::generate();
        $authorizer = self::authorizer(['content.item.update_own']);
        $principal = self::principal(id: $owner);

        self::assertTrue($authorizer->decide($principal, 'content.item.update_own', new ResourceRef('content', 'i', $owner))->allowed);
        self::assertFalse($authorizer->decide($principal, 'content.item.update_own')->allowed);
        self::assertFalse($authorizer->decide($principal, 'content.item.update_own', new ResourceRef('content', 'i', UserId::generate()))->allowed);
    }

    #[Test]
    public function aTokenWithoutAListHasTheWholeSetOfTheUser(): void
    {
        $authorizer = self::authorizer(['content.item.read', 'content.item.publish']);
        $token = self::principal(PrincipalKind::Token, tokenPermissions: null);

        self::assertTrue($authorizer->decide($token, 'content.item.read')->allowed);
        self::assertTrue($authorizer->decide($token, 'content.item.publish')->allowed);
    }

    #[Test]
    public function aTokenListNarrowsTheSetOfTheUser(): void
    {
        $authorizer = self::authorizer(['content.item.read', 'content.item.publish']);
        $token = self::principal(PrincipalKind::Token, tokenPermissions: ['content.item.read']);

        self::assertTrue($authorizer->decide($token, 'content.item.read')->allowed);
        self::assertFalse($authorizer->decide($token, 'content.item.publish')->allowed);
    }

    #[Test]
    public function aTokenListNeverAddsAPermissionTheUserLacks(): void
    {
        $authorizer = self::authorizer(['content.item.read']);
        $token = self::principal(PrincipalKind::Token, tokenPermissions: ['content.item.read', 'content.item.publish']);

        self::assertTrue($authorizer->decide($token, 'content.item.read')->allowed);
        self::assertFalse($authorizer->decide($token, 'content.item.publish')->allowed);
    }

    #[Test]
    public function anEmptyTokenListGrantsNothing(): void
    {
        $authorizer = self::authorizer(['content.item.read', 'content.item.update_own']);
        $token = self::principal(PrincipalKind::Token, tokenPermissions: []);

        self::assertFalse($authorizer->decide($token, 'content.item.read')->allowed);
        self::assertFalse($authorizer->decide($token, 'content.item.update', new ResourceRef('content', 'i', $token->userId))->allowed);
    }

    #[Test]
    public function theTokenListAppliesToTheOwnVariantToo(): void
    {
        $authorizer = self::authorizer(['content.item.update_own']);
        $owner = UserId::generate();
        $resource = new ResourceRef('content', 'i', $owner);

        self::assertFalse($authorizer->decide(self::principal(PrincipalKind::Token, $owner, ['content.item.read']), 'content.item.update', $resource)->allowed);
        self::assertTrue($authorizer->decide(self::principal(PrincipalKind::Token, $owner, ['content.item.update_own']), 'content.item.update', $resource)->allowed);
    }

    #[Test]
    public function theOperatorHoldsEveryActivePermissionButNoInactiveOne(): void
    {
        $authorizer = self::authorizer([]);
        $operator = Principal::operator();

        foreach (self::ACTIVE as $permission) {
            self::assertTrue($authorizer->decide($operator, $permission)->allowed, $permission);
        }
        self::assertTrue($authorizer->decide($operator, 'content.item.update', new ResourceRef('content', 'i', UserId::generate()))->allowed);
        self::assertSame(DecisionReason::InactivePermission, $authorizer->decide($operator, 'billing.invoice.read')->reason);
    }

    #[Test]
    public function theOperatorPrincipalIsACliPrincipalWithoutARealUser(): void
    {
        $operator = Principal::operator();

        self::assertSame(PrincipalKind::Cli, $operator->kind);
        self::assertSame('00000000-0000-0000-0000-000000000000', $operator->userId->toString());
        self::assertFalse($operator->isSession());
        self::assertNull($operator->csrfToken());
    }

    #[Test]
    public function authorizeThrowsAccessDeniedWithTheStableCode(): void
    {
        $authorizer = self::authorizer([]);

        try {
            $authorizer->authorize(self::principal(), 'content.item.read');
            self::fail('Expected AccessDenied.');
        } catch (AccessDenied $e) {
            self::assertSame(IdentityErrorCode::AccessDenied, $e->identityCode);
            self::assertSame('identity.access.denied', $e->errorCode()->value);
            self::assertSame('content.item.read', $e->permission);
            self::assertSame(DecisionReason::NotGranted, $e->reason);
        }
    }

    #[Test]
    public function authorizeReturnsForAGrantedPermission(): void
    {
        $this->expectNotToPerformAssertions();

        self::authorizer(['content.item.read'])->authorize(self::principal(), 'content.item.read');
    }

    #[Test]
    public function thePermissionsOfAPrincipalAreResolvedOncePerPrincipalObject(): void
    {
        $grants = new FixedGrants(['content.item.read']);
        $authorizer = new RbacAuthorizer(self::registry(), $grants);
        $first = self::principal();

        $authorizer->decide($first, 'content.item.read');
        $authorizer->decide($first, 'content.item.update');
        $authorizer->decide($first, 'content.item.publish');
        self::assertSame(1, $grants->reads);

        // A new principal object is a new request: it is resolved again, and a role change shows at once.
        $grants->permissions = [];
        self::assertFalse($authorizer->decide(self::principal(), 'content.item.read')->allowed);
        self::assertSame(2, $grants->reads);
        self::assertTrue($authorizer->decide($first, 'content.item.read')->allowed, 'The first principal keeps its request-scoped answer.');
    }

    #[Test]
    public function aDenialCannotCarryTheGrantedReason(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Decision::denied(DecisionReason::Granted);
    }
}
