<?php

declare(strict_types=1);

namespace ChartaVacua\Cli;

/**
 * Process exit codes of the CLI (ADR-022 section 5). Values follow sysexits.h
 * for the configuration error.
 */
enum ExitCode: int
{
    case Success = 0;
    case Failure = 1;
    case Usage = 2;
    case Config = 78;
}
