<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

/**
 * {@see ResponseSink} on `header()`, `echo` and `flush()`. Not unit-testable
 * for headers once PHPUnit has written output; `write()` is tested with output
 * buffering and the header path by the `php -S` smoke test (T005).
 */
final class PhpResponseSink implements ResponseSink
{
    public function headersSent(): bool
    {
        return headers_sent();
    }

    public function status(int $code, string $reasonPhrase, string $protocolVersion): void
    {
        header(sprintf('HTTP/%s %d %s', $protocolVersion, $code, $reasonPhrase), true, $code);
    }

    public function header(string $name, string $value, bool $replace): void
    {
        header($name . ': ' . $value, $replace);
    }

    public function write(string $chunk): void
    {
        echo $chunk;
        flush();
    }
}
