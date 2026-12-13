<?php

declare(strict_types=1);

namespace ChartaVacua\OpenApi;

/**
 * Merges validated fragments into one OpenAPI 3.1 document (ADR-010 revision 2).
 *
 * The generator owns `openapi`, `info`, `jsonSchemaDialect` and the order of
 * keys. Fragments cannot set them: the envelope schema has no such keys.
 *
 * Rules, in order, the first violation stops the run:
 *  1. `x-charta-preboot` on an operation only from `charta/core`; `securitySchemes` only from `charta/core`.
 *  2. Uniqueness of path and method, `operationId`, tag name and component name. There is no override and no merge.
 *  3. Every operation has `responses.default` that references the core problem response.
 *  4. Every `$ref` is a local `#/components/<section>/<name>[/pointer]` that resolves in the document,
 *     and names a component of the same owner or of `charta/core`.
 *
 * The output is deterministic: sorted paths, tags and component names, operations
 * in the fixed order of {@see self::METHODS}, and one serialization format.
 */
final class DocumentAssembler
{
    public const string OPENAPI_VERSION = '3.1.2';
    public const string DIALECT = 'https://spec.openapis.org/oas/3.1/dialect/2024-11-10';
    public const string CORE_OWNER = 'charta/core';
    /** Reference that every operation uses for its `default` response; the `charta/core` fragment defines the component. */
    public const string PROBLEM_RESPONSE_REF = '#/components/responses/Problem';
    public const string PREBOOT_EXTENSION = 'x-charta-preboot';

    /** HTTP methods of a Path Item Object, in output order. */
    private const array METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];
    /** Component sections in output order. */
    private const array SECTIONS = ['schemas', 'responses', 'parameters', 'examples', 'requestBodies', 'headers', 'securitySchemes'];

    /**
     * @param list<Fragment> $fragments
     * @param string $coreVersion version of the `charta/core` manifest; becomes `info.version`
     *
     * @return array<string, mixed> the document model (see {@see Fragment})
     *
     * @throws OpenApiException
     */
    public function assemble(array $fragments, string $coreVersion): array
    {
        usort($fragments, static fn(Fragment $a, Fragment $b): int => [$a->owner, $a->file] <=> [$b->owner, $b->file]);

        /** @var array<string, array<string, mixed>> $pathItems */
        $pathItems = [];
        /** @var array<string, string> $itemOwner "path\0key" => owner */
        $itemOwner = [];
        /** @var array<string, string> $operationIds */
        $operationIds = [];
        /** @var array<string, array<string, mixed>> $tags */
        $tags = [];
        /** @var array<string, string> $tagOwner */
        $tagOwner = [];
        /** @var array<string, array<string, mixed>> $components */
        $components = [];
        /** @var array<string, string> $componentOwner "section/name" => owner */
        $componentOwner = [];

        foreach ($fragments as $fragment) {
            $owner = $fragment->owner;
            foreach ($fragment->tags as $tag) {
                $name = is_string($tag['name'] ?? null) ? $tag['name'] : '';
                if (isset($tagOwner[$name])) {
                    throw self::collision(OpenApiErrorCode::CollisionTag, $owner, $tagOwner[$name], $name);
                }
                $tagOwner[$name] = $owner;
                $tags[$name] = $tag;
            }
            foreach ($fragment->paths as $path => $item) {
                foreach ($item as $key => $value) {
                    $isOperation = in_array($key, self::METHODS, true);
                    $slot = $path . "\0" . $key;
                    if (isset($itemOwner[$slot])) {
                        throw self::collision(OpenApiErrorCode::CollisionPath, $owner, $itemOwner[$slot], $isOperation ? strtoupper($key) . ' ' . $path : $path . ' ' . $key);
                    }
                    if ($isOperation) {
                        $this->checkOperation($owner, strtoupper($key) . ' ' . $path, Json::map($value), $operationIds);
                    }
                    $itemOwner[$slot] = $owner;
                    $pathItems[$path][$key] = $value;
                }
                $pathItems[$path] ??= [];
            }
            foreach ($fragment->components as $section => $map) {
                if ($section === 'securitySchemes' && $owner !== self::CORE_OWNER) {
                    throw new OpenApiException(OpenApiErrorCode::SecuritySchemeForbidden, 'Only charta/core may define security schemes.', ['owner' => $owner, 'file' => $fragment->file]);
                }
                foreach ($map as $name => $value) {
                    $key = $section . '/' . $name;
                    if (isset($componentOwner[$key])) {
                        throw self::collision(OpenApiErrorCode::CollisionComponent, $owner, $componentOwner[$key], $key);
                    }
                    $componentOwner[$key] = $owner;
                    $components[$section][$name] = $value;
                }
            }
        }

        $document = $this->build($pathItems, $tags, $components, $coreVersion);
        $this->checkReferences($fragments, $document, $componentOwner);

        return $document;
    }

    /**
     * Serializes the document: pretty-printed, unescaped slashes and Unicode, final newline.
     *
     * @param array<string, mixed> $document
     */
    public function serialize(array $document): string
    {
        return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
    }

    /**
     * @param array<string, mixed> $operation
     * @param array<string, string> $operationIds operationId => owner (updated)
     */
    private function checkOperation(string $owner, string $label, array $operation, array &$operationIds): void
    {
        if (array_key_exists(self::PREBOOT_EXTENSION, $operation) && $owner !== self::CORE_OWNER) {
            throw new OpenApiException(OpenApiErrorCode::PrebootForbidden, 'Only charta/core may use x-charta-preboot.', ['owner' => $owner, 'pointer' => $label]);
        }
        $operationId = $operation['operationId'] ?? null;
        if (is_string($operationId)) {
            if (isset($operationIds[$operationId])) {
                throw self::collision(OpenApiErrorCode::CollisionOperationId, $owner, $operationIds[$operationId], $operationId);
            }
            $operationIds[$operationId] = $owner;
        }
        $responses = $operation['responses'] ?? null;
        $default = is_array($responses) ? ($responses['default'] ?? null) : null;
        if (!is_array($default) || ($default['$ref'] ?? null) !== self::PROBLEM_RESPONSE_REF) {
            throw new OpenApiException(OpenApiErrorCode::DefaultResponseMissing, 'An operation lacks the default problem response.', ['owner' => $owner, 'pointer' => $label]);
        }
    }

    private static function collision(OpenApiErrorCode $code, string $owner, string $other, string $name): OpenApiException
    {
        return new OpenApiException($code, 'Two owners define the same element.', ['owner' => $owner, 'other' => $other, 'name' => $name]);
    }

    /**
     * @param array<string, array<string, mixed>> $pathItems
     * @param array<string, array<string, mixed>> $tags
     * @param array<string, array<string, mixed>> $components
     *
     * @return array<string, mixed>
     */
    private function build(array $pathItems, array $tags, array $components, string $coreVersion): array
    {
        ksort($pathItems, SORT_STRING);
        $paths = [];
        foreach ($pathItems as $path => $item) {
            $ordered = [];
            foreach (self::METHODS as $method) {
                if (array_key_exists($method, $item)) {
                    $ordered[$method] = $item[$method];
                }
            }
            $others = array_diff_key($item, $ordered);
            ksort($others, SORT_STRING);
            $merged = $others + $ordered;
            $paths[$path] = $merged === [] ? new \stdClass() : $merged;
        }
        ksort($tags, SORT_STRING);
        $sorted = [];
        foreach (self::SECTIONS as $section) {
            if (isset($components[$section])) {
                ksort($components[$section], SORT_STRING);
                $sorted[$section] = $components[$section];
            }
        }

        $document = [
            'openapi' => self::OPENAPI_VERSION,
            'info' => [
                'title' => 'Charta Vacua API',
                'version' => $coreVersion,
                'license' => ['name' => 'Apache-2.0', 'identifier' => 'Apache-2.0'],
            ],
            'jsonSchemaDialect' => self::DIALECT,
        ];
        if ($tags !== []) {
            $document['tags'] = array_values($tags);
        }
        $document['paths'] = $paths === [] ? new \stdClass() : $paths;
        $document['components'] = $sorted === [] ? new \stdClass() : $sorted;

        return $document;
    }

    /**
     * @param list<Fragment> $fragments
     * @param array<string, mixed> $document
     * @param array<string, string> $componentOwner
     */
    private function checkReferences(array $fragments, array $document, array $componentOwner): void
    {
        $components = Json::map($document['components']);
        foreach ($fragments as $fragment) {
            $sources = ['paths' => $fragment->paths];
            foreach ($fragment->components as $section => $map) {
                $sources['components/' . $section] = $map;
            }
            foreach ($sources as $base => $tree) {
                $this->walk($tree, '/' . $base, $fragment->owner, $components, $componentOwner);
            }
        }
    }

    /**
     * @param array<string, mixed> $components
     * @param array<string, string> $componentOwner
     */
    private function walk(mixed $node, string $pointer, string $owner, array $components, array $componentOwner): void
    {
        if (!is_array($node)) {
            return;
        }
        $ref = $node['$ref'] ?? null;
        if (is_string($ref)) {
            $this->checkReference($ref, $pointer . '/$ref', $owner, $components, $componentOwner);
        }
        foreach ($node as $key => $child) {
            $this->walk($child, $pointer . '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $key), $owner, $components, $componentOwner);
        }
    }

    /**
     * @param array<string, mixed> $components
     * @param array<string, string> $componentOwner
     */
    private function checkReference(string $ref, string $pointer, string $owner, array $components, array $componentOwner): void
    {
        $context = ['owner' => $owner, 'pointer' => $pointer];
        if (!str_starts_with($ref, '#')) {
            throw new OpenApiException(OpenApiErrorCode::RefExternal, 'A reference points outside the document.', $context);
        }
        $parts = explode('/', rawurldecode(substr($ref, 1)));
        // "#/components/<section>/<name>[/...]": the first part is empty, then "components".
        if (count($parts) < 4 || $parts[0] !== '' || $parts[1] !== 'components') {
            throw new OpenApiException(OpenApiErrorCode::RefUnresolved, 'A reference is not a component reference.', $context);
        }
        $target = $components;
        foreach (array_slice($parts, 2) as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            if (!is_array($target) || !array_key_exists($segment, $target)) {
                throw new OpenApiException(OpenApiErrorCode::RefUnresolved, 'A reference does not resolve in the document.', $context);
            }
            $target = $target[$segment];
        }
        $targetOwner = $componentOwner[$parts[2] . '/' . str_replace(['~1', '~0'], ['/', '~'], $parts[3])] ?? '';
        if ($targetOwner !== $owner && $targetOwner !== self::CORE_OWNER) {
            throw new OpenApiException(OpenApiErrorCode::RefCrossOwner, 'A reference points to a component of another owner.', $context + ['other' => $targetOwner]);
        }
    }
}
