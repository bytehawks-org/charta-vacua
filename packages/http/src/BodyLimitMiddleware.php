<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Rejects bodies above the limit with 413 `http.payload_too_large`, before any
 * parsing (ADR-022 threat notes).
 *
 * - `Content-Length` present: it must be a plain decimal (else 400
 *   `http.bad_request`); a value above the limit is rejected without reading
 *   the body.
 * - `Content-Length` absent (chunked or unknown length): the stream is read
 *   for at most limit + 1 bytes. More than the limit gives 413. Otherwise the
 *   bytes read replace the body, because the original stream may not rewind.
 *   Memory use is bounded by the limit.
 */
final class BodyLimitMiddleware implements MiddlewareInterface
{
    private const int CHUNK = 8192;

    public function __construct(
        private readonly int $limit,
        private readonly StreamFactoryInterface $streams,
    ) {
        if ($limit < 0) {
            throw new \InvalidArgumentException('Body limit must not be negative.');
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if ($request->hasHeader('Content-Length')) {
            $declared = $request->getHeaderLine('Content-Length');
            if (preg_match('/\A[0-9]{1,18}\z/D', $declared) !== 1) {
                throw new HttpProblem(400, HttpErrorCode::BadRequest, 'Invalid Content-Length.');
            }
            if ((int) $declared > $this->limit) {
                throw $this->tooLarge();
            }

            return $handler->handle($request);
        }

        $body = $request->getBody();
        $data = '';
        while (strlen($data) <= $this->limit && !$body->eof()) {
            $chunk = $body->read(min(self::CHUNK, $this->limit + 1 - strlen($data)));
            if ($chunk === '') {
                break;
            }
            $data .= $chunk;
        }
        if (strlen($data) > $this->limit) {
            throw $this->tooLarge();
        }

        return $handler->handle($request->withBody($this->streams->createStream($data)));
    }

    private function tooLarge(): HttpProblem
    {
        return new HttpProblem(413, HttpErrorCode::PayloadTooLarge, 'Request body exceeds the limit.');
    }
}
