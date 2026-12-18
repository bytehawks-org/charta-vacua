<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Presentation;

use ChartaVacua\Cli\Application as CliApplication;
use ChartaVacua\Cli\Command;
use ChartaVacua\Content\ContentModule;
use ChartaVacua\Kernel\Module\ModuleRegistration;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContentModule::class)]
final class ContentCommandsTest extends TestCase
{
    /**
     * @return list<Command>
     */
    private static function commands(): array
    {
        $registration = new ModuleRegistration(ContentModule::OWNER);
        (new ContentModule())->register($registration);

        $commands = [];
        foreach ($registration->contributions() as $contribution) {
            if ($contribution->registry === 'cli.commands' && $contribution->value instanceof Command) {
                $commands[] = $contribution->value;
            }
        }

        return $commands;
    }

    #[Test]
    public function theModuleContributesTheSixCommandsOfAdr024(): void
    {
        $names = array_map(static fn(Command $c): string => $c->name(), self::commands());
        sort($names);

        self::assertSame(['content:create', 'content:delete', 'content:list', 'content:publish', 'content:revise', 'content:show', 'content:type:list', 'content:unpublish'], $names);
    }

    #[Test]
    public function theDispatcherAcceptsTheCommandNames(): void
    {
        $this->expectNotToPerformAssertions();

        new CliApplication(self::commands());
    }

    #[Test]
    public function everyCommandHelpTextComesFromTheContentCatalog(): void
    {
        foreach (self::commands() as $command) {
            $definition = $command->definition();
            self::assertSame(ContentModule::OWNER, $definition->owner);
            self::assertStringStartsWith('content.cli.label.', $definition->summaryKey);
        }
    }
}
