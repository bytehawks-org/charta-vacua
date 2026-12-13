<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Container;

use ChartaVacua\Kernel\Container\Container;
use ChartaVacua\Kernel\Container\ContainerBuilder;
use ChartaVacua\Kernel\Container\ContainerErrorCode;
use ChartaVacua\Kernel\Container\ContainerException;
use ChartaVacua\Kernel\Container\Definition;
use ChartaVacua\Kernel\Container\NotFound;
use ChartaVacua\Kernel\Container\Scope;
use ChartaVacua\Kernel\Container\ServiceResolver;
use ChartaVacua\Kernel\Lifecycle\ResetsState;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\NotFoundExceptionInterface;

#[CoversClass(Container::class)]
#[CoversClass(ContainerBuilder::class)]
#[CoversClass(ContainerException::class)]
#[CoversClass(NotFound::class)]
final class ContainerTest extends TestCase
{
    private function plain(): \Closure
    {
        return static fn(ServiceResolver $r): object => new \stdClass();
    }

    #[Test]
    public function singletonReturnsSameInstanceAndIsPsrContainer(): void
    {
        $b = new ContainerBuilder();
        $b->singleton('m/a', 'svc', $this->plain());
        $c = $b->build();

        self::assertTrue($c->has('svc'));
        self::assertSame($c->get('svc'), $c->get('svc'));
        self::assertSame('m/a', $c->ownerOf('svc'));
        self::assertNull($c->ownerOf('nope'));
    }

    #[Test]
    public function transientReturnsNewInstanceEachTime(): void
    {
        $b = new ContainerBuilder();
        $b->transient('m/a', 'svc', $this->plain());
        $c = $b->build();

        self::assertNotSame($c->get('svc'), $c->get('svc'));
    }

    #[Test]
    public function requestInstanceIsDroppedByReset(): void
    {
        $b = new ContainerBuilder();
        $b->requestScoped('m/a', 'svc', $this->plain());
        $c = $b->build();

        $first = $c->get('svc');
        self::assertSame($first, $c->get('svc'));
        $c->resetRequestScope();
        self::assertNotSame($first, $c->get('svc'));
    }

    #[Test]
    public function resetCallsResetsStateOnlyOnInstantiatedSingletons(): void
    {
        $used = new ResetSpy();
        $unused = new ResetSpy();
        $built = [];
        $b = new ContainerBuilder();
        $b->singleton('m/a', 'used', static fn(): object => $used);
        $b->singleton('m/a', 'unused', static function () use ($unused, &$built): object {
            $built[] = 'unused';

            return $unused;
        });
        $c = $b->build();
        $c->get('used');
        $c->get('used');

        $c->resetRequestScope();

        self::assertSame(1, $used->resets);
        self::assertSame(0, $unused->resets);
        self::assertSame([], $built);
    }

    #[Test]
    public function duplicateAndEmptyIdsAreRejected(): void
    {
        $b = new ContainerBuilder();
        $b->singleton('m/a', 'svc', $this->plain());

        try {
            $b->transient('m/b', 'svc', $this->plain());
            self::fail('Expected exception.');
        } catch (ContainerException $e) {
            self::assertSame(ContainerErrorCode::DuplicateService, $e->errorCode);
        }
        $this->expectException(ContainerException::class);
        $b->singleton('m/a', '', $this->plain());
    }

    #[Test]
    public function addAllIsAtomicOnCollision(): void
    {
        $b = new ContainerBuilder();
        $b->singleton('m/a', 'taken', $this->plain());
        $def = new Definition('m/b', Scope::Singleton, $this->plain());

        try {
            $b->addAll(['fresh' => $def, 'taken' => $def]);
            self::fail('Expected exception.');
        } catch (ContainerException $e) {
            self::assertSame(ContainerErrorCode::DuplicateService, $e->errorCode);
        }
        self::assertFalse($b->has('fresh'));

        $b->addAll(['fresh' => $def]);
        self::assertTrue($b->has('fresh'));
    }

    #[Test]
    public function unknownIdThrowsPsrNotFound(): void
    {
        $c = (new ContainerBuilder())->build();

        try {
            $c->get('missing');
            self::fail('Expected exception.');
        } catch (NotFoundExceptionInterface $e) {
            self::assertInstanceOf(NotFound::class, $e);
            self::assertSame(ContainerErrorCode::NotFound, $e->errorCode);
        }
    }

    #[Test]
    public function circularDependencyListsChain(): void
    {
        $b = new ContainerBuilder();
        $b->singleton('m/a', 'A', static fn(ServiceResolver $r): object => $r->get('B'));
        $b->singleton('m/a', 'B', static fn(ServiceResolver $r): object => $r->get('A'));
        $b->singleton('m/a', 'S', static fn(ServiceResolver $r): object => $r->get('S'));
        $c = $b->build();

        foreach ([['A', 'A -> B -> A'], ['S', 'S -> S']] as [$id, $chain]) {
            try {
                $c->get($id);
                self::fail('Expected exception.');
            } catch (ContainerException $e) {
                self::assertSame(ContainerErrorCode::CircularDependency, $e->errorCode);
                self::assertStringContainsString($chain, $e->getMessage());
            }
        }
        // The resolving stack is clean after a failure.
        $this->expectException(ContainerException::class);
        $this->expectExceptionMessage('A -> B -> A');
        $c->get('A');
    }

    #[Test]
    public function nonObjectFactoryResultIsRejected(): void
    {
        $b = new ContainerBuilder();
        $b->singleton('m/a', 'svc', static fn(ServiceResolver $r): mixed => 'text');
        $c = $b->build();

        try {
            $c->get('svc');
            self::fail('Expected exception.');
        } catch (ContainerException $e) {
            self::assertSame(ContainerErrorCode::InvalidFactoryResult, $e->errorCode);
        }
    }

    #[Test]
    public function factoryExceptionIsWrappedWithoutLeakingMessage(): void
    {
        $inner = new \RuntimeException('secret-password-123');
        $b = new ContainerBuilder();
        $b->singleton('m/a', 'svc', static function () use ($inner): object {
            throw $inner;
        });
        $c = $b->build();

        try {
            $c->get('svc');
            self::fail('Expected exception.');
        } catch (ContainerException $e) {
            self::assertSame(ContainerErrorCode::FactoryFailed, $e->errorCode);
            self::assertSame($inner, $e->getPrevious());
            self::assertStringNotContainsString('secret-password-123', $e->getMessage());
        }
    }

    #[Test]
    public function deactivateOwnerRemovesOnlyThatOwnersServices(): void
    {
        $b = new ContainerBuilder();
        $b->singleton('m/a', 'a', $this->plain());
        $b->singleton('m/b', 'b', $this->plain());
        $c = $b->build();
        $heldB = $c->get('b');
        $c->get('a');

        $c->deactivateOwner('m/a');

        self::assertFalse($c->has('a'));
        self::assertSame($heldB, $c->get('b'));
        $this->expectException(NotFound::class);
        $c->get('a');
    }

    #[Test]
    public function containerOffersNoRegistrationApi(): void
    {
        $methods = array_map(
            static fn(\ReflectionMethod $m): string => $m->getName(),
            (new \ReflectionClass(Container::class))->getMethods(\ReflectionMethod::IS_PUBLIC),
        );
        sort($methods);

        self::assertSame(
            ['__construct', 'deactivateOwner', 'get', 'has', 'ownerOf', 'resetRequestScope'],
            $methods,
        );
    }
}

final class ResetSpy implements ResetsState
{
    public int $resets = 0;

    public function reset(): void
    {
        ++$this->resets;
    }
}
