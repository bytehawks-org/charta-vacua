<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

/**
 * Where the CLI reads a password from. A password never comes from the
 * command line: arguments are visible in the process list (ADR-025 section 2).
 */
interface PasswordSource
{
    /**
     * Reads one line, without the line ending.
     *
     * @return string|null null when there is no input (end of input, or an empty line)
     */
    public function read(): ?string;

    /** True when a person types at a terminal, so the command may show a prompt. */
    public function isInteractive(): bool;
}
