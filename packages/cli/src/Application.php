<?php

declare(strict_types=1);

namespace ChartaVacua\Cli;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * CLI dispatcher: finds the command, parses the input, runs it and maps the
 * outcome to an exit code (ADR-022 section 5).
 *
 * `help [command]` and `list` are built in and their names are reserved, as
 * is the `--help` option of every command. No command output ever contains an
 * exception message: a failure prints the stable error code and its
 * translated message.
 *
 * | Exit code | Meaning |
 * | --------- | ------- |
 * | 0 | success |
 * | 1 | command failure |
 * | 2 | usage error (unknown command or option, missing argument) |
 * | 78 | configuration error (returned by the composition root) |
 */
final class Application
{
    private const string NAME_PATTERN = '/\A[a-z][a-z0-9-]*(?::[a-z][a-z0-9-]*)*\z/D';
    private const array RESERVED = ['help', 'list'];
    private const string OWNER = 'charta/core';

    /** @var array<string, Command> */
    private array $commands = [];

    /**
     * @param iterable<Command> $commands core commands plus the ones from the `cli.commands` registry
     *
     * @throws \InvalidArgumentException for an invalid, reserved or duplicate command name
     */
    public function __construct(iterable $commands)
    {
        foreach ($commands as $command) {
            $name = $command->name();
            if (preg_match(self::NAME_PATTERN, $name) !== 1 || in_array($name, self::RESERVED, true)) {
                throw new \InvalidArgumentException('Invalid or reserved command name.');
            }
            if (isset($this->commands[$name])) {
                throw new \InvalidArgumentException('Duplicate command name.');
            }
            $this->commands[$name] = $command;
        }
        ksort($this->commands);
    }

    /**
     * @param list<string> $argv the arguments after the script name
     *
     * @return int exit code
     */
    public function run(array $argv, Output $output): int
    {
        $name = $argv[0] ?? 'list';
        $tokens = array_slice($argv, 1);

        try {
            if ($name === 'list' || $name === '--help') {
                return $this->showList($output);
            }
            if ($name === 'help') {
                return $this->showHelp($tokens[0] ?? null, $output);
            }
            $command = $this->commands[$name] ?? null;
            if ($command === null) {
                throw new UsageException(CliErrorCode::UnknownCommand, ['name' => $name]);
            }
            if ($this->wantsHelp($tokens)) {
                return $this->showCommandHelp($command, $output);
            }

            return $command->run(Input::parse($command->definition(), $tokens), $output);
        } catch (UsageException $e) {
            $this->report($e, $output);
            $output->line();
            $output->message(self::OWNER, 'core.cli.label.help_hint');

            return ExitCode::Usage->value;
        } catch (\Throwable $e) {
            $this->report($e, $output);

            return ExitCode::Failure->value;
        }
    }

    /**
     * @param list<string> $tokens
     */
    private function wantsHelp(array $tokens): bool
    {
        $end = array_search('--', $tokens, true);
        $before = $end === false ? $tokens : array_slice($tokens, 0, $end);

        return in_array('--help', $before, true);
    }

    private function report(\Throwable $e, Output $output): void
    {
        if ($e instanceof KernelException) {
            $output->error($e->errorCode(), $e->context());

            return;
        }
        $output->error(CliErrorCode::InternalError);
    }

    private function showList(Output $output): int
    {
        $output->message(self::OWNER, 'core.cli.label.help_usage', ['synopsis' => 'charta <command> [arguments] [--options]']);
        $output->line();
        $output->message(self::OWNER, 'core.cli.label.help_commands');
        $rows = [
            'help' => $output->text(self::OWNER, 'core.cli.label.help_summary'),
            'list' => $output->text(self::OWNER, 'core.cli.label.list_summary'),
        ];
        foreach ($this->commands as $name => $command) {
            $definition = $command->definition();
            $rows[$name] = $output->text($definition->owner, $definition->summaryKey);
        }
        ksort($rows);
        $width = max(array_map('strlen', array_keys($rows)));
        foreach ($rows as $name => $summary) {
            $output->line('  ' . str_pad($name, $width) . '  ' . $summary);
        }

        return ExitCode::Success->value;
    }

    private function showHelp(?string $name, Output $output): int
    {
        if ($name === null) {
            return $this->showList($output);
        }
        if ($name === 'help' || $name === 'list') {
            $output->message(self::OWNER, 'core.cli.label.help_usage', ['synopsis' => 'charta ' . $name]);
            $output->line();
            $output->message(self::OWNER, 'core.cli.label.' . $name . '_summary');

            return ExitCode::Success->value;
        }
        $command = $this->commands[$name] ?? null;
        if ($command === null) {
            throw new UsageException(CliErrorCode::UnknownCommand, ['name' => $name]);
        }

        return $this->showCommandHelp($command, $output);
    }

    private function showCommandHelp(Command $command, Output $output): int
    {
        $definition = $command->definition();
        $synopsis = 'charta ' . $command->name();
        foreach ($definition->arguments as $argument) {
            $synopsis .= $argument->required ? ' <' . $argument->name . '>' : ' [<' . $argument->name . '>]';
        }
        if ($definition->options !== []) {
            $synopsis .= ' [--options]';
        }
        $output->message(self::OWNER, 'core.cli.label.help_usage', ['synopsis' => $synopsis]);
        $output->line();
        $output->message($definition->owner, $definition->summaryKey);
        if ($definition->arguments !== []) {
            $output->line();
            $output->message(self::OWNER, 'core.cli.label.help_arguments');
            foreach ($definition->arguments as $argument) {
                $output->line('  ' . $argument->name . '  ' . $output->text($definition->owner, $argument->descriptionKey));
            }
        }
        if ($definition->options !== []) {
            $output->line();
            $output->message(self::OWNER, 'core.cli.label.help_options');
            foreach ($definition->options as $option) {
                $label = '--' . $option->name . ($option->takesValue ? '=<value>' : '');
                $output->line('  ' . $label . '  ' . $output->text($definition->owner, $option->descriptionKey));
            }
        }

        return ExitCode::Success->value;
    }
}
