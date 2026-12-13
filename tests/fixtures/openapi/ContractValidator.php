<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\OpenApi;

use Opis\JsonSchema\Validator;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\ResponseInterface;

/**
 * Checks an observed response against the committed document: status, content type, body schema.
 */
final class ContractValidator
{
    private const string BASE = 'urn:charta-vacua:test:document';

    private readonly Validator $validator;

    /** @var array<array-key, mixed> */
    private readonly array $document;

    public function __construct(string $documentFile)
    {
        $text = (string) file_get_contents($documentFile);
        $decoded = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        Assert::assertIsArray($decoded);
        /** @var array<string, mixed> $decoded */
        $this->document = $decoded;

        $this->validator = new Validator();
        $this->validator->resolver()?->registerRaw($text, self::BASE);
    }

    /**
     * @param string $path documented path template
     * @param bool $checkBody false for HEAD: the response object may hold a body that the emitter drops
     */
    public function assertDocumented(string $method, string $path, ResponseInterface $response, bool $checkBody = true): void
    {
        // A path template holds braces, which are not valid in a URI fragment.
        $pointer = '/paths/' . str_replace(['{', '}'], ['%7B', '%7D'], self::escape($path)) . '/' . strtolower($method) . '/responses';
        $responses = $this->node($this->document, ['paths', $path, strtolower($method), 'responses']);
        $status = (string) $response->getStatusCode();
        $key = array_key_exists($status, $responses) ? $status : 'default';
        $declared = $responses[$key] ?? null;
        Assert::assertIsArray($declared, "No documented response for $method $path $status.");
        $this->assertResponse($declared, $pointer . '/' . $key, $response, $checkBody);
    }

    /**
     * The operation documents this status itself, not only through `default`.
     */
    public function assertStatusDeclared(string $method, string $path, int $status): void
    {
        $responses = $this->node($this->document, ['paths', $path, strtolower($method), 'responses']);
        Assert::assertArrayHasKey((string) $status, $responses, "$method $path does not declare $status.");
    }

    /**
     * A response without a body (for example 204): the status is declared and no body was sent.
     */
    public function assertDocumentedWithoutBody(string $method, string $path, ResponseInterface $response): void
    {
        $this->assertStatusDeclared($method, $path, $response->getStatusCode());
        $responses = $this->node($this->document, ['paths', $path, strtolower($method), 'responses', (string) $response->getStatusCode()]);
        Assert::assertArrayNotHasKey('content', $responses);
        Assert::assertSame('', (string) $response->getBody());
    }

    /**
     * For a response that belongs to no operation (unknown path): the core problem response applies.
     */
    public function assertProblem(ResponseInterface $response): void
    {
        $this->assertResponse($this->node($this->document, ['components', 'responses', 'Problem']), '/components/responses/Problem', $response, true);
    }

    /**
     * @param array<array-key, mixed> $declared a Response Object, possibly a `$ref`
     * @param string $pointer JSON pointer of the Response Object in the document
     */
    private function assertResponse(array $declared, string $pointer, ResponseInterface $response, bool $checkBody): void
    {
        if (isset($declared['$ref']) && is_string($declared['$ref'])) {
            $pointer = substr($declared['$ref'], 1);
            $declared = $this->node($this->document, array_map(
                static fn(string $s): string => str_replace(['~1', '~0'], ['/', '~'], $s),
                array_slice(explode('/', $declared['$ref']), 1),
            ));
        }
        $content = $declared['content'] ?? [];
        Assert::assertIsArray($content);
        $type = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'))[0]));
        Assert::assertArrayHasKey($type, $content, 'Content type is not documented: ' . $type);
        if (!$checkBody) {
            return;
        }
        $media = $content[$type];
        Assert::assertIsArray($media);
        Assert::assertArrayHasKey('schema', $media, 'The media type has no schema.');
        $body = json_decode((string) $response->getBody(), false, 64, JSON_THROW_ON_ERROR);

        $result = $this->validator->validate($body, self::BASE . '#' . $pointer . '/content/' . self::escape($type) . '/schema');
        Assert::assertTrue($result->isValid(), 'Body does not match the documented schema: ' . json_encode($result->error() === null ? null : (new \Opis\JsonSchema\Errors\ErrorFormatter())->format($result->error(), true)));
    }

    private static function escape(string $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $segment);
    }

    /**
     * @param array<array-key, mixed> $tree
     * @param list<string> $keys
     *
     * @return array<array-key, mixed>
     */
    private function node(array $tree, array $keys): array
    {
        $current = $tree;
        foreach ($keys as $key) {
            Assert::assertArrayHasKey($key, $current, 'Document has no ' . $key);
            $current = $current[$key];
            Assert::assertIsArray($current);
        }

        return $current;
    }
}
