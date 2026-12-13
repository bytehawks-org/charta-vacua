<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Module;

use ChartaVacua\Kernel\Module\DependencyResolver;
use ChartaVacua\Kernel\Module\Manifest;
use ChartaVacua\Kernel\Module\ModuleErrorCode;
use ChartaVacua\Kernel\Module\ModuleId;
use ChartaVacua\Kernel\Module\ModuleKind;
use ChartaVacua\Kernel\Module\ModuleResolutionFailed;
use ChartaVacua\Kernel\Module\Resolution;
use ChartaVacua\Kernel\Module\ResolutionCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(DependencyResolver::class)]
#[CoversClass(Resolution::class)]
#[CoversClass(ModuleResolutionFailed::class)]
final class DependencyResolverTest extends TestCase
{
    private const string KERNEL = '0.1.0';

    /**
     * @param array<string, string> $requires
     */
    private static function m(string $id, array $requires = [], string $version = '1.0.0'): Manifest
    {
        return new Manifest(new ModuleId($id), $version, ModuleKind::Module, 'X\\Y', $requires);
    }

    /**
     * @param list<Manifest> $manifests
     * @param list<string> $core
     * @param list<string> $off
     */
    private function resolve(array $manifests, array $core = [], array $off = []): Resolution
    {
        return (new DependencyResolver())->resolve($manifests, $core, self::KERNEL, $off);
    }

    /**
     * @param list<Manifest> $manifests
     * @param list<string> $core
     *
     * @return array<string, string> issues of the thrown exception
     */
    private function failure(array $manifests, array $core, ModuleErrorCode $code): array
    {
        try {
            $this->resolve($manifests, $core);
        } catch (ModuleResolutionFailed $e) {
            self::assertSame($code, $e->errorCode());

            return $e->issues;
        }
        self::fail('Expected ModuleResolutionFailed.');
    }

    #[Test]
    public function linearChainOrdersDependenciesFirst(): void
    {
        $r = $this->resolve([self::m('a/c', ['a/b' => '^1']), self::m('a/b', ['a/a' => '*']), self::m('a/a')]);

        self::assertSame(['a/a', 'a/b', 'a/c'], $r->order);
        self::assertSame([], $r->excluded);
    }

    #[Test]
    public function diamondIsOrdered(): void
    {
        $r = $this->resolve([
            self::m('a/top', ['a/left' => '*', 'a/right' => '*']),
            self::m('a/right', ['a/base' => '*']),
            self::m('a/left', ['a/base' => '*']),
            self::m('a/base'),
        ]);

        self::assertSame(['a/base', 'a/left', 'a/right', 'a/top'], $r->order);
    }

    #[Test]
    public function coreComesFirstThenIdOrder(): void
    {
        $r = $this->resolve(
            [self::m('a/aaa'), self::m('charta/zeta'), self::m('charta/alpha'), self::m('b/bbb', ['charta/zeta' => '*'])],
            ['charta/zeta', 'charta/alpha'],
        );

        self::assertSame(['charta/alpha', 'charta/zeta', 'a/aaa', 'b/bbb'], $r->order);
    }

    #[Test]
    public function inputOrderDoesNotChangeTheResult(): void
    {
        $set = [
            self::m('charta/core-a'),
            self::m('charta/core-b', ['charta/core-a' => '*']),
            self::m('x/one', ['charta/core-b' => '*', 'x/two' => '*']),
            self::m('x/two'),
            self::m('x/three', ['x/missing' => '*']),
            self::m('x/four', ['x/three' => '*']),
            self::m('x/loop1', ['x/loop2' => '*']),
            self::m('x/loop2', ['x/loop1' => '*']),
            self::m('y/dup'),
            self::m('y/dup'),
        ];
        $core = ['charta/core-a', 'charta/core-b'];
        $expected = $this->resolve($set, $core);

        for ($i = 0; $i < 20; ++$i) {
            $shuffled = $set;
            mt_srand($i);
            shuffle($shuffled);
            self::assertEquals($expected, $this->resolve($shuffled, $core));
        }
        self::assertSame(['charta/core-a', 'charta/core-b', 'x/two', 'x/one'], $expected->order);
    }

    #[Test]
    public function twoModuleCycleExcludesBoth(): void
    {
        $r = $this->resolve([self::m('a/a', ['a/b' => '*']), self::m('a/b', ['a/a' => '*']), self::m('a/ok')]);

        self::assertSame(['a/ok'], $r->order);
        self::assertSame(ResolutionCode::DependencyCycle, $r->excluded['a/a']->code);
        self::assertSame(['a/a', 'a/b'], $r->excluded['a/b']->detail);
    }

    #[Test]
    public function threeModuleCycleExcludesMembersAndDependents(): void
    {
        $r = $this->resolve([
            self::m('a/a', ['a/b' => '*']),
            self::m('a/b', ['a/c' => '*']),
            self::m('a/c', ['a/a' => '*']),
            self::m('a/d', ['a/a' => '*']),
            self::m('a/free'),
        ]);

        self::assertSame(['a/free'], $r->order);
        foreach (['a/a', 'a/b', 'a/c'] as $id) {
            self::assertSame(ResolutionCode::DependencyCycle, $r->excluded[$id]->code);
        }
        self::assertSame(ResolutionCode::DependencyExcluded, $r->excluded['a/d']->code);
        self::assertSame(['a/a'], $r->excluded['a/d']->detail);
    }

    #[Test]
    public function missingDependencyExcludesTransitively(): void
    {
        $r = $this->resolve([self::m('a/a', ['a/gone' => '*']), self::m('a/b', ['a/a' => '*'])]);

        self::assertSame([], $r->order);
        self::assertSame(ResolutionCode::MissingDependency, $r->excluded['a/a']->code);
        self::assertSame(['a/gone'], $r->excluded['a/a']->detail);
        self::assertSame(ResolutionCode::DependencyExcluded, $r->excluded['a/b']->code);
    }

    #[Test]
    public function unavailableDependencySuspendsDependent(): void
    {
        $r = $this->resolve([self::m('a/a'), self::m('a/b', ['a/a' => '*']), self::m('a/c')], [], ['a/a']);

        self::assertSame(['a/c'], $r->order);
        self::assertSame(ResolutionCode::DependencyUnavailable, $r->excluded['a/b']->code);
        self::assertArrayNotHasKey('a/a', $r->excluded);
    }

    #[Test]
    public function incompatibleConstraintIsReported(): void
    {
        $r = $this->resolve([self::m('a/a', version: '1.5.0'), self::m('a/b', ['a/a' => '^2.0'])]);

        self::assertSame(['a/a'], $r->order);
        self::assertSame(ResolutionCode::Incompatible, $r->excluded['a/b']->code);
        self::assertSame(['a/a'], $r->excluded['a/b']->detail);
    }

    #[Test]
    public function kernelConstraintIsCheckedAgainstKernelVersion(): void
    {
        $r = $this->resolve([self::m('a/ok', ['charta/core' => '^0.1']), self::m('a/old', ['charta/core' => '^1.0'])]);

        self::assertSame(['a/ok'], $r->order);
        self::assertSame(ResolutionCode::Incompatible, $r->excluded['a/old']->code);
        self::assertSame(['charta/core'], $r->excluded['a/old']->detail);
    }

    #[Test]
    public function nonCoreDuplicateExcludesBothAndDependents(): void
    {
        $r = $this->resolve([self::m('a/dup'), self::m('a/dup', version: '2.0.0'), self::m('a/user', ['a/dup' => '*'])]);

        self::assertSame([], $r->order);
        self::assertSame(ResolutionCode::DuplicateId, $r->excluded['a/dup']->code);
        self::assertSame(ResolutionCode::DependencyExcluded, $r->excluded['a/user']->code);
    }

    #[Test]
    public function coreDuplicateThrows(): void
    {
        $issues = $this->failure([self::m('charta/a'), self::m('charta/a')], ['charta/a'], ModuleErrorCode::DuplicateCore);

        self::assertSame(['charta/a' => 'duplicate_core'], $issues);
    }

    #[Test]
    public function coreDependingOnNonCoreThrows(): void
    {
        $issues = $this->failure([self::m('charta/a', ['x/y' => '*']), self::m('x/y')], ['charta/a'], ModuleErrorCode::CoreUnresolvable);

        self::assertSame(['charta/a' => ResolutionCode::CoreDependsOnNonCore->value], $issues);
    }

    #[Test]
    public function coreExcludedForAnyReasonThrows(): void
    {
        $missing = $this->failure([self::m('charta/a', ['charta/b' => '*'])], ['charta/a', 'charta/b'], ModuleErrorCode::CoreUnresolvable);
        self::assertSame(['charta/a' => ResolutionCode::MissingDependency->value], $missing);

        $cycle = $this->failure(
            [self::m('charta/a', ['charta/b' => '*']), self::m('charta/b', ['charta/a' => '*'])],
            ['charta/a', 'charta/b'],
            ModuleErrorCode::CoreUnresolvable,
        );
        self::assertSame(
            ['charta/a' => ResolutionCode::DependencyCycle->value, 'charta/b' => ResolutionCode::DependencyCycle->value],
            $cycle,
        );

        $kernel = $this->failure([self::m('charta/a', ['charta/core' => '^9'])], ['charta/a'], ModuleErrorCode::CoreUnresolvable);
        self::assertSame(['charta/a' => ResolutionCode::Incompatible->value], $kernel);
    }

    #[Test]
    public function unavailableCoreThrows(): void
    {
        $this->expectException(ModuleResolutionFailed::class);

        $this->resolve([self::m('charta/a')], ['charta/a'], ['charta/a']);
    }

    #[Test]
    public function nonCoreProblemsNeverThrow(): void
    {
        $r = $this->resolve([self::m('charta/a'), self::m('x/bad', ['x/none' => '*'])], ['charta/a']);

        self::assertSame(['charta/a'], $r->order);
        self::assertSame(['x/bad'], array_keys($r->excluded));
    }

    #[Test]
    public function emptyInputGivesEmptyResolution(): void
    {
        $r = $this->resolve([]);

        self::assertSame([], $r->order);
        self::assertSame([], $r->excluded);
    }
}
