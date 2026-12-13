<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use Psr\Http\Message\ResponseInterface;

/**
 * Sends a PSR-7 response: status line, headers, then the body in chunks.
 *
 * Header names and values are already validated by the PSR-7 implementation,
 * which blocks CR/LF injection. The emitter refuses to run when output has
 * started ({@see EmitterException}), because headers would be silently lost.
 *
 * `Set-Cookie` lines are never merged (`replace = false`); for other headers
 * the first value replaces any earlier line, the next ones are added. The body
 * is skipped when `$sendBody` is false (answer to `HEAD`: the caller passes
 * `$request->getMethod() !== 'HEAD'`) and for 1xx, 204 and 304.
 */
final class Emitter
{
    public function __construct(
        private readonly ResponseSink $sink = new PhpResponseSink(),
        private readonly int $chunkSize = 8192,
    ) {
        if ($chunkSize < 1) {
            throw new \InvalidArgumentException('Chunk size must be positive.');
        }
    }

    /**
     * @throws EmitterException when headers are already sent
     */
    public function emit(ResponseInterface $response, bool $sendBody = true): void
    {
        if ($this->sink->headersSent()) {
            throw new EmitterException('Cannot emit: output has already started.');
        }

        $this->sink->status($response->getStatusCode(), $response->getReasonPhrase(), $response->getProtocolVersion());
        foreach ($response->getHeaders() as $name => $values) {
            $replace = strcasecmp((string) $name, 'Set-Cookie') !== 0;
            foreach ($values as $value) {
                $this->sink->header((string) $name, $value, $replace);
                $replace = false;
            }
        }

        $status = $response->getStatusCode();
        if (!$sendBody || $status < 200 || $status === 204 || $status === 304) {
            return;
        }
        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        while (!$body->eof()) {
            $chunk = $body->read($this->chunkSize);
            if ($chunk === '') {
                break;
            }
            $this->sink->write($chunk);
        }
    }
}
