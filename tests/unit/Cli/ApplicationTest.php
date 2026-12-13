<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Cli;

use ChartaVacua\Tests\Fixtures\Cli\CliTestCase;
use ChartaVacua\I18n\MessageKey;
use ChartaVacua\Cli\Application;
use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\CliErrorCode;
use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Cli\OptionDefinition;
use ChartaVacua\Kernel\Lifecycle\StateErrorCode;
use ChartaVacua\Kernel\Lifecycle\StateException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

require_once __DIR__ . '/../../fixtures/cli/CliTestCase.php';

#[CoversClass(Application::class)]
#[CoversClass(Output::class)]
final class ApplicationTest extends CliTestCase
{
    /**
     * @param \Closure(Input, Output): int $run
     */
    private function command(string $name, \Closure $run): Command
    {
        return new class ($name, $run) implements Command {
            /**
             * @param \Closure(Input, Output): int $run
             */
            public function __construct(private readonly string $name, private readonly \Closure $run) {}

            public function name(): string
            {
                return $this->name;
            }

            public function definition(): CommandDefinition
            {
                return new CommandDefinition(
                    'core.cli.label.list_summary',
                    arguments: [new ArgumentDefinition('id', 'core.cli.label.argument_component_id')],
                    options: [new OptionDefinition('state', 'core.cli.label.option_state', takesValue: true)],
                );
            }

            public function run(Input $input, Output $output): int
            {
                return ($this->run)($input, $output);
            }
        };
    }

    #[Test]
    public function runsACommandAndReturnsItsExitCode(): void
    {
        $app = new Application([$this->command('demo:run', static function (Input $in, Output $out): int {
            $out->line('id=' . $in->argument('id') . ' state=' . $in->option('state'));

            return 0;
        })]);
        $out = $this->makeOutput();

        self::assertSame(0, $app->run(['demo:run', 'x/y', '--state', 'on'], $out));
        self::assertSame("id=x/y state=on\n", $this->stdout());
    }

    #[Test]
    public function noArgumentsAndListShowTheCommands(): void
    {
        $app = new Application([$this->command('demo:run', static fn(): int => 0)]);

        foreach ([[], ['list'], ['help'], ['--help']] as $argv) {
            $out = $this->makeOutput();
            self::assertSame(0, $app->run($argv, $out));
            self::assertStringContainsString('demo:run', $this->stdout());
            self::assertStringContainsString('Usage: charta', $this->stdout());
        }
    }

    #[Test]
    public function helpOfACommandShowsArgumentsAndOptions(): void
    {
        $app = new Application([$this->command('demo:run', static fn(): int => 99)]);

        foreach ([['help', 'demo:run'], ['demo:run', '--help']] as $argv) {
            $out = $this->makeOutput();
            self::assertSame(0, $app->run($argv, $out));
            self::assertStringContainsString('Usage: charta demo:run <id> [--options]', $this->stdout());
            self::assertStringContainsString('--state=<value>', $this->stdout());
        }
        $out = $this->makeOutput();
        self::assertSame(0, $app->run(['help', 'list'], $out));
    }

    #[Test]
    public function unknownCommandIsAUsageError(): void
    {
        $app = new Application([]);
        $out = $this->makeOutput();

        self::assertSame(ExitCode::Usage->value, $app->run(['nope'], $out));
        self::assertStringContainsString('cli.usage.unknown_command: Unknown command: nope', $this->stderr());

        self::assertSame(ExitCode::Usage->value, $app->run(['help', 'nope'], $this->makeOutput()));
    }

    #[Test]
    public function parseErrorsAreUsageErrorsWithAHint(): void
    {
        $app = new Application([$this->command('demo:run', static fn(): int => 0)]);

        self::assertSame(2, $app->run(['demo:run'], $this->makeOutput()));
        self::assertStringContainsString('cli.usage.missing_argument: The argument id is missing.', $this->stderr());
        self::assertStringContainsString('charta help', $this->stdout());

        self::assertSame(2, $app->run(['demo:run', 'a', '--bad'], $this->makeOutput()));
        self::assertStringContainsString('cli.usage.unknown_option', $this->stderr());
    }

    #[Test]
    public function userInputInErrorsLosesControlCharacters(): void
    {
        $app = new Application([]);
        $app->run(["bad\e[31mname\x07\n"], $this->makeOutput());

        self::assertStringContainsString('Unknown command: bad[31mname', $this->stderr());
        self::assertStringNotContainsString("\e", $this->stderr());
        self::assertStringNotContainsString("\x07", $this->stderr());
        self::assertSame(1, substr_count($this->stderr(), "\n"));
    }

    #[Test]
    public function aThrowableBecomesAnExitCodeWithoutItsMessage(): void
    {
        $app = new Application([$this->command('demo:boom', static function (): int {
            throw new \RuntimeException('secret path /etc/passwd');
        })]);

        self::assertSame(ExitCode::Failure->value, $app->run(['demo:boom', 'a/b'], $this->makeOutput()));
        self::assertSame("cli.internal_error: The command failed.\n", $this->stderr());
        self::assertStringNotContainsString('secret', $this->stderr() . $this->stdout());
    }

    #[Test]
    public function aKernelExceptionPrintsItsCodeAndTranslatedMessageOnly(): void
    {
        $app = new Application([$this->command('demo:conflict', static function (): int {
            throw new StateException(StateErrorCode::Conflict, 'internal detail /var/state');
        })]);

        self::assertSame(1, $app->run(['demo:conflict', 'a/b'], $this->makeOutput()));
        self::assertSame("kernel.state.conflict: The component state changed while the operation ran.\n", $this->stderr());
    }

    #[Test]
    public function rejectsBadCommandNames(): void
    {
        foreach (['Bad', 'a::b', 'list', 'help', ''] as $name) {
            try {
                new Application([$this->command($name, static fn(): int => 0)]);
                self::fail('Name accepted: ' . $name);
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
        $this->expectException(\InvalidArgumentException::class);
        new Application([$this->command('a:b', static fn(): int => 0), $this->command('a:b', static fn(): int => 0)]);
    }

    #[Test]
    public function everyCliErrorCodeHasAMessageInBothLocales(): void
    {
        foreach (['en', 'it'] as $locale) {
            foreach (CliErrorCode::cases() as $code) {
                self::assertNotSame($code->value, $this->makeOutput($locale)->text('charta/core', MessageKey::forError($code)), $locale . ' ' . $code->value);
            }
        }
    }
}
