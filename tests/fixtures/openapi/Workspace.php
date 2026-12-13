<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Fixtures\OpenApi;

use ChartaVacua\OpenApi\OpenApiException;
use PHPUnit\Framework\Assert;

/**
 * Temporary `packages/` tree with synthetic modules and OpenAPI fragments.
 */
final class Workspace
{
    public readonly string $root;

    public function __construct()
    {
        $this->root = sys_get_temp_dir() . '/charta-openapi-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/packages', 0o700, true);
    }

    public function packages(): string
    {
        return $this->root . '/packages';
    }

    /**
     * Writes `packages/<dir>/module.json`; returns the module root.
     */
    public function module(string $id, string $version = '0.1.0'): string
    {
        $dir = $this->packages() . '/' . str_replace('/', '-', $id);
        if (!is_dir($dir . '/openapi')) {
            mkdir($dir . '/openapi', 0o700, true);
        }
        file_put_contents($dir . '/module.json', json_encode([
            'manifest' => 1,
            'id' => $id,
            'version' => $version,
            'kind' => 'module',
            'entrypoint' => 'Fixture\\Module',
            'requires' => new \stdClass(),
        ], JSON_THROW_ON_ERROR));

        return $dir;
    }

    /**
     * @param array<string, mixed>|string $fragment an array is encoded; a string is written as is
     */
    public function fragment(string $id, string $file, array|string $fragment): void
    {
        $dir = $this->packages() . '/' . str_replace('/', '-', $id);
        if (!is_file($dir . '/module.json')) {
            $this->module($id);
        }
        file_put_contents($dir . '/openapi/' . $file, is_string($fragment) ? $fragment : json_encode($fragment, JSON_THROW_ON_ERROR));
    }

    /**
     * The `charta/core` fragment: the problem schema and response, and `/healthz`.
     *
     * @return array<string, mixed>
     */
    public static function coreFragment(): array
    {
        return [
            'fragment' => 1,
            'owner' => 'charta/core',
            'tags' => [['name' => 'system']],
            'paths' => [
                '/healthz' => ['get' => [
                    'operationId' => 'healthz',
                    'tags' => ['system'],
                    'x-charta-preboot' => true,
                    'responses' => [
                        '200' => ['description' => 'Alive.'],
                        'default' => ['$ref' => '#/components/responses/Problem'],
                    ],
                ]],
            ],
            'components' => [
                'schemas' => ['Problem' => [
                    'type' => 'object',
                    'required' => ['status', 'code'],
                    'properties' => ['status' => ['type' => 'integer'], 'code' => ['type' => 'string']],
                ]],
                'responses' => ['Problem' => [
                    'description' => 'A problem.',
                    'content' => ['application/problem+json' => ['schema' => ['$ref' => '#/components/schemas/Problem']]],
                ]],
            ],
        ];
    }

    /**
     * A fragment of another module with one operation.
     *
     * @param array<string, mixed> $operation replaces the default operation
     *
     * @return array<string, mixed>
     */
    public static function extensionFragment(string $owner = 'acme/notes', string $path = '/api/v1/notes', ?array $operation = null): array
    {
        return [
            'fragment' => 1,
            'owner' => $owner,
            'paths' => [$path => ['get' => $operation ?? [
                'operationId' => 'listNotes',
                'responses' => [
                    '200' => ['description' => 'Notes.', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Note']]]],
                    'default' => ['$ref' => '#/components/responses/Problem'],
                ],
            ]]],
            'components' => ['schemas' => ['Note' => ['type' => 'object', 'properties' => ['empty' => new \stdClass()]]]],
        ];
    }

    /**
     * Returns a copy of the array with the value set at the key path (keys are created when missing).
     *
     * @param array<string, mixed> $tree
     * @param list<string> $keys
     *
     * @return array<string, mixed>
     */
    public static function with(array $tree, array $keys, mixed $value): array
    {
        $key = array_shift($keys);
        if ($key === null) {
            return $tree;
        }
        if ($keys === []) {
            $tree[$key] = $value;

            return $tree;
        }
        $child = $tree[$key] ?? [];
        $tree[$key] = self::with(self::stringKeys($child), $keys, $value);

        return $tree;
    }

    /**
     * @return array<string, mixed>
     */
    private static function stringKeys(mixed $value): array
    {
        $result = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            $result[(string) $key] = $item;
        }

        return $result;
    }

    /**
     * Reads the value at a key path, or null when a key is missing.
     *
     * @param array<string, mixed> $tree
     * @param list<string> $keys
     */
    public static function at(array $tree, array $keys): mixed
    {
        $node = $tree;
        foreach ($keys as $key) {
            if (!is_array($node) || !array_key_exists($key, $node)) {
                return null;
            }
            $node = $node[$key];
        }

        return $node;
    }

    /**
     * Runs the callable and returns the exception it must throw.
     */
    public static function failure(callable $action): OpenApiException
    {
        try {
            $action();
        } catch (OpenApiException $e) {
            return $e;
        }
        Assert::fail('An OpenApiException was expected.');
    }

    public function remove(): void
    {
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            \assert($item instanceof \SplFileInfo);
            $item->isDir() ? rmdir($item->getPathname()) : unlink($item->getPathname());
        }
        rmdir($this->root);
    }
}
