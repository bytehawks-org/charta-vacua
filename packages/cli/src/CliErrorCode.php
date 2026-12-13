<?php

declare(strict_types=1);

namespace ChartaVacua\Cli;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Error codes of the CLI dispatcher. The messages live in the `charta/core`
 * catalogs under the key derived from the code (ADR-021 revision 2).
 */
enum CliErrorCode: string implements ErrorCode
{
    case UnknownCommand = 'cli.usage.unknown_command';
    case UnknownOption = 'cli.usage.unknown_option';
    case MissingArgument = 'cli.usage.missing_argument';
    case UnexpectedArgument = 'cli.usage.unexpected_argument';
    case OptionRequiresValue = 'cli.usage.option_requires_value';
    case OptionTakesNoValue = 'cli.usage.option_takes_no_value';
    case InvalidOptionValue = 'cli.usage.invalid_option_value';
    case InternalError = 'cli.internal_error';

    public function owner(): string
    {
        return 'charta/core';
    }
}
