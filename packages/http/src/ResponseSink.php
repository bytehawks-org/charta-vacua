<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

/**
 * Output port of the {@see Emitter}: the only place that touches PHP's SAPI
 * functions, so the emitter is testable without real output.
 */
interface ResponseSink
{
    public function headersSent(): bool;

    public function status(int $code, string $reasonPhrase, string $protocolVersion): void;

    /**
     * @param bool $replace false adds a further line with the same name
     */
    public function header(string $name, string $value, bool $replace): void;

    public function write(string $chunk): void;
}
