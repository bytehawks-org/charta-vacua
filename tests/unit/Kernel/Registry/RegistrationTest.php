<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Registry;

use ChartaVacua\Kernel\Container\ContainerBuilder;
use ChartaVacua\Kernel\Container\ContainerErrorCode;
use ChartaVacua\Kernel\Container\ContainerException;
use ChartaVacua\Kernel\Container\NotFound;
use ChartaVacua\Kernel\Container\Scope;
use ChartaVacua\Kernel\Container\ServiceResolver;
use ChartaVacua\Kernel\Module\ModuleErrorCode;
use ChartaVacua\Kernel\Module\ModuleRegistration;
use ChartaVacua\Kernel\Module\ScopedModuleContext;
use ChartaVacua\Kernel\Registry\Contribution;
use ChartaVacua\Kernel\Registry\RegistryErrorCode;
use ChartaVacua\Kernel\Registry\RegistryException;
use ChartaVacua\Kernel\Registry\RegistrySet;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(RegistrySet::class)]
#[CoversClass(ModuleRegistration::class)]
#[CoversClass(ScopedModuleContext::class)]
#[CoversClass(RegistryException::class)]
final class RegistrationTest extends TestCase
{
    private function plain(): \Closure
    {
        return static fn(ServiceResolver $r): object => new \stdClass();
    }

    private function codeOf(\Closure $call): \ChartaVacua\Kernel\Error\ErrorCode
    {
        try {
            $call();
        } catch (\ChartaVacua\Kernel\Error\KernelException $e) {
            return $e->errorCode();
        }
        self::fail('Expected a KernelException.');
    }

    #[Test]
    public function entriesAreNamespacedByOwnerInContributionOrder(): void
    {
        $set = new RegistrySet();
        $set->define('routes');
        $set->addAll('acme/a', [new Contribution('routes', 'home', 1), new Contribution('routes', 'about', 2)]);
        $set->addAll('acme/b', [new Contribution('routes', 'home', 3)]);

        self::assertSame(['acme/a:home' => 1, 'acme/a:about' => 2, 'acme/b:home' => 3], $set->entries('routes'));
        self::assertTrue($set->has('routes'));
    }

    #[Test]
    public function collisionWithinOneBufferLeavesNoPartialEntries(): void
    {
        $set = new RegistrySet();
        $set->define('routes');
        $set->define('listeners');

        $code = $this->codeOf(fn() => $set->addAll('acme/a', [
            new Contribution('routes', 'one', 1),
            new Contribution('listeners', 'two', 2),
            new Contribution('routes', 'one', 3),
        ]));

        self::assertSame(RegistryErrorCode::Collision, $code);
        self::assertSame([], $set->entries('routes'));
        self::assertSame([], $set->entries('listeners'));
    }

    #[Test]
    public function collisionWithExistingEntryAndUnknownRegistryAreRejectedAtomically(): void
    {
        $set = new RegistrySet();
        $set->define('routes');
        $set->addAll('acme/a', [new Contribution('routes', 'one', 1)]);

        self::assertSame(RegistryErrorCode::Collision, $this->codeOf(
            fn() => $set->addAll('acme/a', [new Contribution('routes', 'two', 2), new Contribution('routes', 'one', 3)]),
        ));
        self::assertSame(RegistryErrorCode::Unknown, $this->codeOf(
            fn() => $set->addAll('acme/a', [new Contribution('routes', 'two', 2), new Contribution('nope', 'x', 3)]),
        ));
        self::assertSame(['acme/a:one' => 1], $set->entries('routes'));
        self::assertSame(RegistryErrorCode::Unknown, $this->codeOf(fn() => $set->entries('nope')));
    }

    #[Test]
    public function invalidNamesAndKeysAreRejected(): void
    {
        $set = new RegistrySet();
        self::assertSame(RegistryErrorCode::InvalidName, $this->codeOf(fn() => $set->define('Bad Name')));
        $set->define('routes');
        self::assertSame(RegistryErrorCode::AlreadyDefined, $this->codeOf(fn() => $set->define('routes')));
        foreach (['', 'a:b', 'a b', str_repeat('k', 129)] as $key) {
            self::assertSame(RegistryErrorCode::InvalidKey, $this->codeOf(fn() => (new ModuleRegistration('acme/a'))->contribute('routes', $key, 1)));
        }
    }

    #[Test]
    public function freezeBlocksAddAndDefineButDeactivateOwnerStillWorks(): void
    {
        $set = new RegistrySet();
        $set->define('routes');
        $set->addAll('acme/a', [new Contribution('routes', 'one', 1)]);
        $set->addAll('acme/b', [new Contribution('routes', 'one', 2)]);
        $set->freeze();

        self::assertTrue($set->isFrozen());
        self::assertSame(RegistryErrorCode::Frozen, $this->codeOf(fn() => $set->addAll('acme/c', [])));
        self::assertSame(RegistryErrorCode::Frozen, $this->codeOf(fn() => $set->define('other')));

        $set->deactivateOwner('acme/a');
        self::assertSame(['acme/b:one' => 2], $set->entries('routes'));
    }

    #[Test]
    public function registrationBuffersDefinitionsWithTheOwner(): void
    {
        $r = new ModuleRegistration('acme/a');
        $r->singleton('s', $this->plain());
        $r->requestScoped('q', $this->plain());
        $r->transient('t', $this->plain());
        $r->contribute('routes', 'k', 'v');

        $defs = $r->definitions();
        self::assertSame(['s', 'q', 't'], array_keys($defs));
        self::assertSame(Scope::Singleton, $defs['s']->scope);
        self::assertSame(Scope::Request, $defs['q']->scope);
        self::assertSame(Scope::Transient, $defs['t']->scope);
        self::assertSame('acme/a', $defs['t']->owner);
        self::assertSame('k', $r->contributions()[0]->key);
    }

    #[Test]
    public function registrationRejectsEmptyAndDuplicateServiceIds(): void
    {
        $r = new ModuleRegistration('acme/a');
        $r->singleton('s', $this->plain());

        self::assertSame(ContainerErrorCode::InvalidServiceId, $this->codeOf(fn() => $r->singleton('', $this->plain())));
        self::assertSame(ContainerErrorCode::DuplicateService, $this->codeOf(fn() => $r->transient('s', $this->plain())));
    }

    #[Test]
    public function aBufferThatCollidesInTheContainerIsNotMerged(): void
    {
        $builder = new ContainerBuilder();
        $builder->singleton('charta/core', 'taken', $this->plain());
        $r = new ModuleRegistration('acme/a');
        $r->singleton('fresh', $this->plain());
        $r->singleton('taken', $this->plain());

        try {
            $builder->addAll($r->definitions());
            self::fail('Expected ContainerException.');
        } catch (ContainerException $e) {
            self::assertSame(ContainerErrorCode::DuplicateService, $e->errorCode());
        }
        self::assertFalse($builder->has('fresh'));
    }

    #[Test]
    public function contextSeesOwnCoreAndRequiredServicesOnly(): void
    {
        $b = new ContainerBuilder();
        $b->singleton('charta/core', 'kernel.svc', $this->plain());
        $b->singleton('acme/self', 'own.svc', $this->plain());
        $b->singleton('acme/dep', 'dep.svc', $this->plain());
        $b->singleton('acme/other', 'other.svc', $this->plain());
        $context = new ScopedModuleContext('acme/self', ['charta/core' => '^0.1', 'acme/dep' => '^1.0'], $b->build());

        self::assertSame('acme/self', $context->moduleId());
        self::assertInstanceOf(\stdClass::class, $context->service('kernel.svc'));
        self::assertInstanceOf(\stdClass::class, $context->service('own.svc'));
        self::assertInstanceOf(\stdClass::class, $context->service('dep.svc'));
        self::assertSame(ModuleErrorCode::ServiceNotVisible, $this->codeOf(fn() => $context->service('other.svc')));
    }

    #[Test]
    public function contextReportsUnknownServicesAsNotFound(): void
    {
        $context = new ScopedModuleContext('acme/self', [], (new ContainerBuilder())->build());

        $this->expectException(NotFound::class);
        $context->service('missing');
    }
}
