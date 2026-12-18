<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Identity\Authz;

use ChartaVacua\Identity\Authz\PermissionDefinition;
use ChartaVacua\Identity\Authz\PermissionRegistry;
use ChartaVacua\Kernel\Registry\Contribution;
use ChartaVacua\Kernel\Registry\RegistrySet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(PermissionRegistry::class)]
#[CoversClass(PermissionDefinition::class)]
final class PermissionRegistryTest extends TestCase
{
    /**
     * @param array<string, list<array{string, mixed}>> $byOwner owner => list of [key, value]
     *
     * @return array{PermissionRegistry, list<string>} the registry and the rejections as "key reason"
     */
    private static function build(array $byOwner): array
    {
        $registries = new RegistrySet();
        PermissionRegistry::define($registries);
        foreach ($byOwner as $owner => $entries) {
            $registries->addAll($owner, array_map(static fn(array $e): Contribution => new Contribution(PermissionRegistry::REGISTRY, $e[0], $e[1]), $entries));
        }
        $rejected = [];

        return [PermissionRegistry::build($registries, static function (string $key, string $reason) use (&$rejected): void {
            $rejected[] = $key . ' ' . $reason;
        }), $rejected];
    }

    private static function def(string $permission, string $owner, string $label = 'content.permission.label.x'): PermissionDefinition
    {
        return new PermissionDefinition($permission, $owner, $label);
    }

    #[Test]
    public function declaredPermissionsOfActiveModulesAreActive(): void
    {
        [$registry, $rejected] = self::build([
            'charta/identity' => [['identity.user.read', self::def('identity.user.read', 'charta/identity')]],
            'charta/content' => [['content.item.read', self::def('content.item.read', 'charta/content')]],
        ]);

        self::assertSame([], $rejected);
        self::assertTrue($registry->isActive('identity.user.read'));
        self::assertTrue($registry->isActive('content.item.read'));
        self::assertSame(['content.item.read', 'identity.user.read'], $registry->permissions());
        self::assertSame('charta/content', $registry->get('content.item.read')?->owner);
    }

    #[Test]
    public function aPermissionNobodyDeclaresIsInactive(): void
    {
        [$registry] = self::build(['charta/identity' => [['identity.user.read', self::def('identity.user.read', 'charta/identity')]]]);

        self::assertFalse($registry->isActive('content.item.read'));
        self::assertFalse($registry->isActive('identity.user'));
        self::assertFalse($registry->isActive('*'));
        self::assertNull($registry->get('content.item.read'));
    }

    #[Test]
    public function aDeclarationOfAnotherModuleSegmentIsRejected(): void
    {
        [$registry, $rejected] = self::build(['acme/blog' => [['content.item.read', self::def('content.item.read', 'acme/blog')]]]);

        self::assertFalse($registry->isActive('content.item.read'));
        self::assertSame(['acme/blog:content.item.read segment'], $rejected);
    }

    #[Test]
    public function theModuleSegmentFollowsTheMessageKeyRule(): void
    {
        [$registry, $rejected] = self::build(['acme/blog-tools' => [['blog_tools.post.edit', self::def('blog_tools.post.edit', 'acme/blog-tools')]]]);

        self::assertSame([], $rejected);
        self::assertTrue($registry->isActive('blog_tools.post.edit'));
    }

    #[Test]
    public function aDuplicatePermissionIsRejectedAndTheFirstWins(): void
    {
        // Two owners share the module segment "content": the second declaration is a collision.
        [$registry, $rejected] = self::build([
            'charta/content' => [['content.item.read', self::def('content.item.read', 'charta/content')]],
            'acme/content' => [['content.item.read', self::def('content.item.read', 'acme/content')]],
        ]);

        self::assertSame(['acme/content:content.item.read duplicate'], $rejected);
        self::assertSame('charta/content', $registry->get('content.item.read')?->owner);
    }

    #[Test]
    public function aValueThatIsNotADefinitionAnOwnerMismatchAndAKeyMismatchAreRejected(): void
    {
        [$registry, $rejected] = self::build([
            'charta/content' => [
                ['content.item.read', 'not a definition'],
                ['content.item.create', self::def('content.item.create', 'charta/identity')],
                ['content.item.delete', self::def('content.item.update', 'charta/content')],
            ],
        ]);

        self::assertSame([], $registry->permissions());
        self::assertSame(['charta/content:content.item.read invalid', 'charta/content:content.item.create owner', 'charta/content:content.item.delete key'], $rejected);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badPermissions(): iterable
    {
        yield 'two segments' => ['content.read'];
        yield 'four segments' => ['content.item.read.x'];
        yield 'uppercase' => ['Content.item.read'];
        yield 'wildcard' => ['content.item.*'];
        yield 'empty' => [''];
        yield 'leading digit' => ['content.1item.read'];
        yield 'space' => ['content.item.read '];
    }

    #[Test]
    #[DataProvider('badPermissions')]
    public function aMalformedPermissionIsNotADefinition(string $permission): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PermissionDefinition($permission, 'charta/content', 'content.permission.label.x');
    }

    #[Test]
    public function aMalformedLabelKeyIsNotADefinition(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new PermissionDefinition('content.item.read', 'charta/content', 'not a key');
    }
}
