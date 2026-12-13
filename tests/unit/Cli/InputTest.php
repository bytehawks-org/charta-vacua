<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Cli;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\CliErrorCode;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\OptionDefinition;
use ChartaVacua\Cli\UsageException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(Input::class)]
#[CoversClass(CommandDefinition::class)]
final class InputTest extends TestCase
{
    private function definition(): CommandDefinition
    {
        return new CommandDefinition(
            'k',
            arguments: [new ArgumentDefinition('id', 'k'), new ArgumentDefinition('note', 'k', required: false)],
            options: [new OptionDefinition('force', 'k'), new OptionDefinition('state', 'k', takesValue: true)],
        );
    }

    #[Test]
    public function parsesArgumentsFlagsAndBothValueForms(): void
    {
        $input = Input::parse($this->definition(), ['a/b', '--force', '--state=x', 'n']);
        self::assertSame('a/b', $input->argument('id'));
        self::assertSame('n', $input->argument('note'));
        self::assertTrue($input->has('force'));
        self::assertSame('x', $input->option('state'));

        $spaced = Input::parse($this->definition(), ['--state', 'y', 'a/b']);
        self::assertSame('y', $spaced->option('state'));
        self::assertSame('a/b', $spaced->argument('id'));
        self::assertNull($spaced->argument('note'));
        self::assertFalse($spaced->has('force'));
        self::assertNull($spaced->option('force'));
    }

    #[Test]
    public function doubleDashEndsOptionsAndAllowsEmptyValues(): void
    {
        $input = Input::parse($this->definition(), ['--', '--force', '-']);
        self::assertSame('--force', $input->argument('id'));
        self::assertSame('-', $input->argument('note'));
        self::assertFalse($input->has('force'));

        self::assertSame('', Input::parse($this->definition(), ['id', '--state='])->option('state'));
    }

    #[Test]
    public function lastOccurrenceOfAnOptionWins(): void
    {
        self::assertSame('2', Input::parse($this->definition(), ['id', '--state=1', '--state=2'])->option('state'));
    }

    /**
     * @param list<string> $tokens
     */
    #[Test]
    #[DataProvider('invalid')]
    public function rejectsInvalidInput(array $tokens, CliErrorCode $expected): void
    {
        try {
            Input::parse($this->definition(), $tokens);
            self::fail('A usage error was expected.');
        } catch (UsageException $e) {
            self::assertSame($expected, $e->errorCode());
        }
    }

    /**
     * @return iterable<string, array{list<string>, CliErrorCode}>
     */
    public static function invalid(): iterable
    {
        yield 'missing required' => [[], CliErrorCode::MissingArgument];
        yield 'unknown long option' => [['id', '--nope'], CliErrorCode::UnknownOption];
        yield 'short option' => [['id', '-f'], CliErrorCode::UnknownOption];
        yield 'value missing' => [['id', '--state'], CliErrorCode::OptionRequiresValue];
        yield 'flag with value' => [['id', '--force=1'], CliErrorCode::OptionTakesNoValue];
        yield 'too many arguments' => [['id', 'n', 'extra'], CliErrorCode::UnexpectedArgument];
        yield 'after double dash' => [['id', '--', 'n', 'extra'], CliErrorCode::UnexpectedArgument];
    }

    #[Test]
    public function definitionRejectsBadShapes(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CommandDefinition('k', arguments: [new ArgumentDefinition('a', 'k', required: false), new ArgumentDefinition('b', 'k')]);
    }

    #[Test]
    public function definitionRejectsDuplicateNames(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CommandDefinition('k', options: [new OptionDefinition('a', 'k'), new OptionDefinition('a', 'k')]);
    }

    #[Test]
    public function namesAreValidated(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new OptionDefinition('Bad', 'k');
    }
}
