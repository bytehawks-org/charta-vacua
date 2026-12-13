<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Lifecycle;

use ChartaVacua\Kernel\Lifecycle\ComponentRecord;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Kernel\Lifecycle\StateErrorCode;
use ChartaVacua\Kernel\Lifecycle\StateException;
use ChartaVacua\Kernel\Lifecycle\TransitionPolicy;
use ChartaVacua\Tests\Fixtures\Kernel\Sandbox;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../../fixtures/kernel/Support.php';

#[CoversClass(TransitionPolicy::class)]
#[CoversClass(JsonFileComponentStateStore::class)]
final class StateStoreTest extends TestCase
{
    private Sandbox $sandbox;

    protected function setUp(): void
    {
        $this->sandbox = new Sandbox();
    }

    protected function tearDown(): void
    {
        $this->sandbox->remove();
    }

    /**
     * @return iterable<string, array{string, string, bool}>
     */
    public static function transitionPairs(): iterable
    {
        $allowed = [
            'discovered>validated', 'discovered>rejected', 'rejected>discovered', 'validated>installed',
            'validated>failed', 'installed>enabled', 'installed>uninstalled', 'enabled>disabled',
            'enabled>incompatible', 'enabled>failed', 'disabled>enabled', 'disabled>uninstalled',
            'incompatible>enabled', 'incompatible>disabled', 'failed>disabled', 'failed>enabled',
            'uninstalled>installed',
        ];
        foreach (ComponentState::cases() as $from) {
            foreach (ComponentState::cases() as $to) {
                $key = $from->value . '>' . $to->value;
                yield $key => [$from->value, $to->value, in_array($key, $allowed, true)];
            }
        }
    }

    #[Test]
    #[DataProvider('transitionPairs')]
    public function policyMatchesTheAdr003Diagram(string $from, string $to, bool $expected): void
    {
        self::assertSame($expected, TransitionPolicy::allows(ComponentState::from($from), ComponentState::from($to)));
    }

    #[Test]
    public function aNewComponentCanOnlyBeDiscovered(): void
    {
        foreach (ComponentState::cases() as $to) {
            self::assertSame($to === ComponentState::Discovered, TransitionPolicy::allows(null, $to));
        }
        self::assertSame([ComponentState::Installed], TransitionPolicy::targetsOf(ComponentState::Uninstalled));
    }

    #[Test]
    public function missingFileMeansNoStatesAndCreatesNothing(): void
    {
        $store = new JsonFileComponentStateStore($this->sandbox->stateDir());

        self::assertSame([], $store->all());
        self::assertNull($store->get('acme/a'));
        self::assertDirectoryDoesNotExist($this->sandbox->stateDir());
    }

    #[Test]
    public function roundTripCreatesDirectory0700AndLeavesNoTemporaryFiles(): void
    {
        $store = new JsonFileComponentStateStore($this->sandbox->stateDir());
        $at = new \DateTimeImmutable('2026-12-13T10:00:00+00:00');
        $store->save(new ComponentRecord('acme/b', ComponentState::Failed, 'kernel.lifecycle.boot_failed', $at));
        $store->save(new ComponentRecord('acme/a', ComponentState::Enabled, null, $at));
        $store->save(new ComponentRecord('acme/b', ComponentState::Disabled, null, $at));

        $fresh = new JsonFileComponentStateStore($this->sandbox->stateDir());
        $all = $fresh->all();
        self::assertSame(['acme/a', 'acme/b'], array_keys($all));
        self::assertSame(ComponentState::Disabled, $all['acme/b']->state);
        self::assertNull($all['acme/b']->reasonCode);
        self::assertSame($at->getTimestamp(), $all['acme/a']->changedAt->getTimestamp());
        self::assertSame(ComponentState::Enabled, $fresh->get('acme/a')?->state);

        self::assertSame('0700', substr(sprintf('%o', fileperms($this->sandbox->stateDir())), -4));
        self::assertSame(['components.json', 'components.lock'], Sandbox::entries($this->sandbox->stateDir()));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function corruptContents(): iterable
    {
        $entry = '{"state":"enabled","reason":null,"changedAt":"2026-12-13T10:00:00+00:00"}';
        yield 'empty file' => [''];
        yield 'malformed' => ['{"version":1,'];
        yield 'duplicate key' => ['{"version":1,"components":{"acme/a":' . $entry . ',"acme/a":' . $entry . '}}'];
        yield 'wrong version' => ['{"version":2,"components":{}}'];
        yield 'list root' => ['[]'];
        yield 'unknown state' => ['{"version":1,"components":{"acme/a":{"state":"nope","reason":null,"changedAt":"2026-12-13T10:00:00+00:00"}}}'];
        yield 'bad id' => ['{"version":1,"components":{"Bad ID":' . $entry . '}}'];
        yield 'bad date' => ['{"version":1,"components":{"acme/a":{"state":"enabled","reason":null,"changedAt":"yesterday"}}}'];
        yield 'extra key' => ['{"version":1,"components":{"acme/a":{"state":"enabled","reason":null,"changedAt":"2026-12-13T10:00:00+00:00","x":1}}}'];
    }

    #[Test]
    #[DataProvider('corruptContents')]
    public function corruptFileFailsClosedOnReadAndSave(string $content): void
    {
        mkdir($this->sandbox->stateDir(), 0700);
        file_put_contents($this->sandbox->stateDir() . '/components.json', $content);
        $store = new JsonFileComponentStateStore($this->sandbox->stateDir());

        try {
            $store->all();
            self::fail('Expected StateException.');
        } catch (StateException $e) {
            self::assertSame(StateErrorCode::Corrupt, $e->errorCode());
        }
        try {
            $store->save(new ComponentRecord('acme/c', ComponentState::Enabled, null, new \DateTimeImmutable()));
            self::fail('Expected StateException.');
        } catch (StateException $e) {
            self::assertSame(StateErrorCode::Corrupt, $e->errorCode());
        }
        // The corrupt file is not replaced.
        self::assertSame($content, file_get_contents($this->sandbox->stateDir() . '/components.json'));
    }

    #[Test]
    public function unwritableDirectoryRaisesUnwritable(): void
    {
        $blocker = $this->sandbox->raw('blocker', 'x');
        $store = new JsonFileComponentStateStore($blocker . '/state');

        $this->expectException(StateException::class);
        $store->save(new ComponentRecord('acme/c', ComponentState::Enabled, null, new \DateTimeImmutable()));
    }
}
