<?php

declare(strict_types=1);

namespace ChartaVacua\Cli;

/**
 * A CLI command. Modules contribute commands through the `cli.commands`
 * registry (ADR-022 section 5); the recovery commands are core and need no boot.
 */
interface Command
{
    /**
     * Name in the form `[a-z][a-z0-9-]*(:[a-z][a-z0-9-]*)*`, for example `component:list`.
     */
    public function name(): string;

    public function definition(): CommandDefinition;

    /**
     * Runs the command. Input is already validated against the definition.
     *
     * An exception that escapes is reported by the application with its error
     * code only (exit code 1); the command must not print exception messages.
     *
     * @return int exit code, normally {@see ExitCode::value}
     */
    public function run(Input $input, Output $output): int;
}
