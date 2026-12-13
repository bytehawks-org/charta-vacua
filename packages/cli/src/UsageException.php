<?php

declare(strict_types=1);

namespace ChartaVacua\Cli;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * The command line is invalid. The application maps it to exit code 2.
 *
 * The context holds the offending argument or option name (user input, so the
 * output layer sanitizes it), never the exception message.
 */
final class UsageException extends KernelException
{
    /**
     * @param array<string, scalar|null> $context
     */
    public function __construct(CliErrorCode $errorCode, array $context = [])
    {
        parent::__construct($errorCode, 'Invalid command line.', $context);
    }
}
