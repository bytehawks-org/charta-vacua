<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Integration\Core;

use ChartaVacua\Tests\Fixtures\Database\MigratedDatabase;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/database/MigratedDatabase.php';

/**
 * End-to-end smoke test: `php -S` serves `public/index.php` and a plain PHP
 * stream client calls it. It is the only test that covers the real header
 * and body path of `PhpResponseSink`. The server is a child process of the
 * test, not the compose `web` service, so the suite is self-contained.
 */
#[Group('e2e')]
#[CoversNothing]
final class FrontControllerSmokeTest extends TestCase
{
    private ?MigratedDatabase $database = null;
    /** @var resource|null */
    private $process;
    private int $port = 0;
    private string $stateDir = '';

    protected function setUp(): void
    {
        // `/readyz` needs a migrated database because `charta/content` ships migrations (ADR-023 section 6).
        $database = MigratedDatabase::create();
        $this->database = $database;
        $this->port = self::freePort();
        $this->stateDir = sys_get_temp_dir() . '/charta-e2e-' . bin2hex(random_bytes(6));
        $root = dirname(__DIR__, 3);
        $process = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $this->port, '-t', $root . '/public'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
            $root,
            ['PATH' => (string) getenv('PATH'), 'CHARTA_KERNEL__STATE_DIR' => $this->stateDir, 'CHARTA_I18N__SUPPORTED_LOCALES' => '["en","it"]', ...$database->env()],
        );
        self::assertIsResource($process);
        $this->process = $process;
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $socket = @fsockopen('127.0.0.1', $this->port, $errno, $error, 0.2);
            if ($socket !== false) {
                fclose($socket);

                return;
            }
            usleep(50_000);
        }
        self::fail('The PHP built-in server did not start.');
    }

    protected function tearDown(): void
    {
        $this->database?->drop();
        $this->database = null;
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
        if ($this->stateDir !== '' && is_dir($this->stateDir)) {
            foreach (array_diff((scandir($this->stateDir) !== false ? scandir($this->stateDir) : []), ['.', '..']) as $entry) {
                $path = $this->stateDir . '/' . $entry;
                is_dir($path) ? @rmdir($path) : @unlink($path);
            }
            @rmdir($this->stateDir);
        }
    }

    private static function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        self::assertNotFalse($socket);
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);

        return (int) substr($name, (int) strrpos($name, ':') + 1);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array{status: string, headers: array<string, string>, body: string}
     */
    private function request(string $method, string $path, array $headers = []): array
    {
        $context = stream_context_create(['http' => [
            'method' => $method,
            'ignore_errors' => true,
            'timeout' => 10,
            'header' => implode("\r\n", array_map(static fn(string $k, string $v): string => $k . ': ' . $v, array_keys($headers), $headers)),
        ]]);
        $body = @file_get_contents('http://127.0.0.1:' . $this->port . $path, false, $context);
        self::assertNotFalse($body);
        $lines = http_get_last_response_headers();
        self::assertNotNull($lines);
        $parsed = [];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = array_pad(explode(':', $line, 2), 2, '');
            $parsed[strtolower($name)] = trim($value);
        }

        return ['status' => $lines[0], 'headers' => $parsed, 'body' => $body];
    }

    #[Test]
    public function healthzAnswersOk(): void
    {
        $response = $this->request('GET', '/healthz');

        self::assertStringStartsWith('HTTP/1.1 200', $response['status']);
        self::assertSame('application/json', $response['headers']['content-type']);
        self::assertSame('{"status":"ok"}', $response['body']);
    }

    #[Test]
    public function headRequestHasHeadersAndNoBody(): void
    {
        $response = $this->request('HEAD', '/healthz');

        self::assertStringStartsWith('HTTP/1.1 200', $response['status']);
        self::assertSame('', $response['body']);
    }

    #[Test]
    public function readyzIsReadyAndCarriesTheCorrelationId(): void
    {
        $response = $this->request('GET', '/readyz', ['X-Request-Id' => 'smoke-test-0001']);

        self::assertStringStartsWith('HTTP/1.1 200', $response['status']);
        self::assertSame('{"status":"ready"}', $response['body']);
        self::assertSame('smoke-test-0001', $response['headers']['x-request-id']);
        self::assertSame('en', $response['headers']['content-language']);
    }

    #[Test]
    public function unknownPathGivesLocalizedProblemJson(): void
    {
        $response = $this->request('GET', '/does-not-exist', ['Accept-Language' => 'it']);

        self::assertStringStartsWith('HTTP/1.1 404', $response['status']);
        self::assertSame('application/problem+json', $response['headers']['content-type']);
        self::assertSame('it', $response['headers']['content-language']);
        self::assertSame('no-store', $response['headers']['cache-control']);
        /** @var array{code: string, status: int, correlationId: string} $body */
        $body = json_decode($response['body'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('http.not_found', $body['code']);
        self::assertSame(404, $body['status']);
        self::assertSame($response['headers']['x-request-id'], $body['correlationId']);
    }

    #[Test]
    public function wrongMethodGivesAllowHeader(): void
    {
        $response = $this->request('POST', '/readyz');

        self::assertStringStartsWith('HTTP/1.1 405', $response['status']);
        self::assertStringContainsString('GET', $response['headers']['allow']);
    }
}
