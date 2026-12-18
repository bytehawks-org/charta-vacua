<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

/**
 * Reads a password from standard input. When input is a terminal, the
 * terminal echo is switched off for the read (`stty`) and restored after it.
 * When input is a pipe or a file, the first line is read as is.
 */
final class StdinPasswordSource implements PasswordSource
{
    /** More than the 1,024-byte policy limit, so that a too long password is seen as too long. */
    private const int MAX_READ = 2050;

    public function read(): ?string
    {
        $interactive = $this->isInteractive();
        $echoOff = $interactive && self::stty('-echo');
        try {
            $line = fgets(\STDIN, self::MAX_READ);
        } finally {
            if ($echoOff) {
                self::stty('echo');
            }
        }
        if ($echoOff) {
            // The user's Enter was not echoed: end the prompt line.
            fwrite(\STDERR, "\n");
        }
        if ($line === false) {
            return null;
        }
        $line = rtrim($line, "\r\n");

        return $line === '' ? null : $line;
    }

    public function isInteractive(): bool
    {
        return stream_isatty(\STDIN);
    }

    private static function stty(string $mode): bool
    {
        $code = 1;
        exec('stty ' . $mode . ' 2>/dev/null', result_code: $code);

        return $code === 0;
    }
}
