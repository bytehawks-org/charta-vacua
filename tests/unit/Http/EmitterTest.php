<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Http;

use ChartaVacua\Http\Emitter;
use ChartaVacua\Http\EmitterException;
use ChartaVacua\Http\PhpResponseSink;
use ChartaVacua\Http\ResponseSink;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RecordingSink implements ResponseSink
{
    /** @var list<string> */
    public array $calls = [];

    public function __construct(private readonly bool $sent = false) {}

    public function headersSent(): bool
    {
        return $this->sent;
    }

    public function status(int $code, string $reasonPhrase, string $protocolVersion): void
    {
        $this->calls[] = sprintf('status %s %d %s', $protocolVersion, $code, $reasonPhrase);
    }

    public function header(string $name, string $value, bool $replace): void
    {
        $this->calls[] = sprintf('header %s: %s (%s)', $name, $value, $replace ? 'replace' : 'add');
    }

    public function write(string $chunk): void
    {
        $this->calls[] = 'write ' . $chunk;
    }
}

#[CoversClass(Emitter::class)]
#[CoversClass(PhpResponseSink::class)]
final class EmitterTest extends TestCase
{
    private static function sink(bool $sent = false): RecordingSink
    {
        return new RecordingSink($sent);
    }

    /**
     * @return list<string>
     */
    private static function calls(RecordingSink $sink): array
    {
        return $sink->calls;
    }

    #[Test]
    public function emitsStatusHeadersAndBodyInChunks(): void
    {
        $factory = new Psr17Factory();
        $response = $factory->createResponse(201)
            ->withHeader('Content-Type', 'text/plain')
            ->withAddedHeader('X-A', '1')->withAddedHeader('X-A', '2')
            ->withAddedHeader('Set-Cookie', 'a=1')->withAddedHeader('Set-Cookie', 'b=2')
            ->withBody($factory->createStream('abcdefg'));
        $sink = self::sink();

        (new Emitter($sink, 3))->emit($response);

        self::assertSame([
            'status 1.1 201 Created',
            'header Content-Type: text/plain (replace)',
            'header X-A: 1 (replace)',
            'header X-A: 2 (add)',
            'header Set-Cookie: a=1 (add)',
            'header Set-Cookie: b=2 (add)',
            'write abc',
            'write def',
            'write g',
        ], self::calls($sink));
    }

    #[Test]
    public function rewindsABodyThatWasAlreadyRead(): void
    {
        $factory = new Psr17Factory();
        $body = $factory->createStream('hello');
        $body->getContents();
        $sink = self::sink();

        (new Emitter($sink))->emit($factory->createResponse(200)->withBody($body));

        self::assertContains('write hello', self::calls($sink));
    }

    #[Test]
    public function skipsTheBodyForHeadAndBodylessStatuses(): void
    {
        $factory = new Psr17Factory();
        foreach ([[200, false], [204, true], [304, true], [100, true]] as [$status, $sendBody]) {
            $sink = self::sink();
            (new Emitter($sink))->emit($factory->createResponse($status)->withBody($factory->createStream('body')), $sendBody);

            self::assertSame([], array_values(array_filter(self::calls($sink), static fn(string $c): bool => str_starts_with($c, 'write'))), (string) $status);
        }
    }

    #[Test]
    public function refusesToEmitWhenHeadersAreAlreadySent(): void
    {
        $sink = self::sink(sent: true);

        try {
            (new Emitter($sink))->emit((new Psr17Factory())->createResponse(200));
            self::fail('Expected an exception.');
        } catch (EmitterException) {
            self::assertSame([], self::calls($sink));
        }
    }

    #[Test]
    public function psr7RefusesHeaderInjectionBeforeTheEmitterSeesIt(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        (new Psr17Factory())->createResponse(200)->withHeader('X-Evil', "a\r\nSet-Cookie: x=1");
    }

    #[Test]
    public function theNativeSinkWritesToTheOutputBuffer(): void
    {
        $sink = new PhpResponseSink();

        ob_start();
        $sink->write('chunk');
        $out = ob_get_clean();

        self::assertSame('chunk', $out);
        // Under PHPUnit the output has started already: the value is not asserted.
        $sink->headersSent();
    }

    #[Test]
    public function aNonPositiveChunkSizeIsRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new Emitter(self::sink(), 0);
    }
}
