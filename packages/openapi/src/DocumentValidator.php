<?php

declare(strict_types=1);

namespace ChartaVacua\OpenApi;

use Opis\JsonSchema\Errors\ValidationError;

/**
 * Validates a serialized OpenAPI document against the official OpenAPI 3.1
 * JSON Schema, offline, in two passes (see {@see SchemaStore} for the reason):
 *
 *  1. Structure: the official `schema`, with Schema Objects left open.
 *  2. Schema Objects: every top-level Schema Object (components.schemas, and the
 *     `schema` of parameters, headers and media types in components, path items,
 *     operations, request bodies and responses) against the official dialect
 *     meta-schema, which recurses into nested schemas itself. `jsonSchemaDialect`
 *     and a `$schema` keyword must equal the OAS dialect.
 *
 * Not covered: callbacks and webhooks (the generator does not emit them).
 * The error context holds the JSON Pointer of the first failing location and
 * the failing keyword, never document values.
 */
final class DocumentValidator
{
    private const array METHODS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    public function __construct(private readonly SchemaStore $schemas = new SchemaStore()) {}

    /**
     * @param string $json the exact text that the generator writes
     *
     * @throws OpenApiException {@see OpenApiErrorCode::DocumentInvalid} or {@see OpenApiErrorCode::SchemaUnavailable}
     */
    public function validate(string $json): void
    {
        try {
            $data = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new OpenApiException(OpenApiErrorCode::DocumentInvalid, 'The document is not valid JSON.', ['pointer' => ''], $e);
        }
        $this->structure($data);
        if (!$data instanceof \stdClass) {
            return;
        }
        if (property_exists($data, 'jsonSchemaDialect') && $data->jsonSchemaDialect !== SchemaStore::DIALECT_ID) {
            throw self::invalid('/jsonSchemaDialect', 'const');
        }
        foreach (self::schemaObjects($data) as $pointer => $schema) {
            $this->schemaObject($schema, $pointer);
        }
    }

    private function structure(mixed $data): void
    {
        $error = $this->evaluate($data, SchemaStore::DOCUMENT_ID);
        if ($error !== null) {
            $leaf = self::firstLeaf($error);

            throw self::invalid(self::pointer($leaf->data()->fullPath()), $leaf->keyword());
        }
    }

    private function schemaObject(mixed $schema, string $base): void
    {
        if ($schema instanceof \stdClass && property_exists($schema, '$schema') && $schema->{'$schema'} !== SchemaStore::DIALECT_ID) {
            throw self::invalid($base . '/$schema', 'const');
        }
        $error = $this->evaluate($schema, SchemaStore::DIALECT_ID);
        if ($error !== null) {
            $leaf = self::firstLeaf($error);

            throw self::invalid($base . self::pointer($leaf->data()->fullPath()), $leaf->keyword());
        }
    }

    private function evaluate(mixed $data, string $schemaId): ?ValidationError
    {
        $validator = $this->schemas->validator();
        try {
            return $validator->validate($data, $schemaId)->error();
        } catch (\Throwable $e) {
            // opis raises for an unresolvable schema reference; the cause is the bundled schema set.
            throw new OpenApiException(OpenApiErrorCode::SchemaUnavailable, 'The official schema cannot be evaluated offline.', ['file' => 'oas'], $e);
        }
    }

    private static function invalid(string $pointer, string $keyword): OpenApiException
    {
        return new OpenApiException(OpenApiErrorCode::DocumentInvalid, 'The document does not match the OpenAPI 3.1 schema.', ['pointer' => $pointer, 'name' => $keyword]);
    }

    /**
     * @return \Generator<string, mixed> JSON Pointer => Schema Object
     */
    private static function schemaObjects(\stdClass $document): \Generator
    {
        $components = self::object($document, 'components');
        foreach (self::entries(self::object($components, 'schemas'), '/components/schemas') as $pointer => $schema) {
            yield $pointer => $schema;
        }
        foreach (['parameters', 'headers'] as $section) {
            foreach (self::entries(self::object($components, $section), '/components/' . $section) as $pointer => $item) {
                yield from self::parameterLike($item, $pointer);
            }
        }
        foreach (['requestBodies', 'responses'] as $section) {
            foreach (self::entries(self::object($components, $section), '/components/' . $section) as $pointer => $item) {
                yield from self::bodyLike($item, $pointer);
            }
        }
        foreach (self::entries(self::object($document, 'paths'), '/paths') as $path => $item) {
            if (!$item instanceof \stdClass) {
                continue;
            }
            yield from self::parameterList($item, $path);
            foreach (self::METHODS as $method) {
                $operation = self::object($item, $method);
                $base = $path . '/' . $method;
                yield from self::parameterList($operation, $base);
                yield from self::bodyLike(self::object($operation, 'requestBody'), $base . '/requestBody');
                foreach (self::entries(self::object($operation, 'responses'), $base . '/responses') as $pointer => $response) {
                    yield from self::bodyLike($response, $pointer);
                }
            }
        }
    }

    /**
     * Parameter or Header Object: `schema` and `content`.
     *
     * @return \Generator<string, mixed>
     */
    private static function parameterLike(mixed $item, string $base): \Generator
    {
        if (!$item instanceof \stdClass) {
            return;
        }
        if (property_exists($item, 'schema')) {
            yield $base . '/schema' => $item->schema;
        }
        yield from self::content($item, $base);
    }

    /**
     * Request Body or Response Object: `content` and, for responses, `headers`.
     *
     * @return \Generator<string, mixed>
     */
    private static function bodyLike(mixed $item, string $base): \Generator
    {
        if (!$item instanceof \stdClass) {
            return;
        }
        yield from self::content($item, $base);
        foreach (self::entries(self::object($item, 'headers'), $base . '/headers') as $pointer => $header) {
            yield from self::parameterLike($header, $pointer);
        }
    }

    /**
     * @return \Generator<string, mixed>
     */
    private static function parameterList(?\stdClass $holder, string $base): \Generator
    {
        $parameters = $holder->parameters ?? null;
        if (is_array($parameters)) {
            foreach ($parameters as $index => $parameter) {
                yield from self::parameterLike($parameter, $base . '/parameters/' . $index);
            }
        }
    }

    /**
     * @return \Generator<string, mixed>
     */
    private static function content(\stdClass $holder, string $base): \Generator
    {
        foreach (self::entries(self::object($holder, 'content'), $base . '/content') as $pointer => $mediaType) {
            if ($mediaType instanceof \stdClass && property_exists($mediaType, 'schema')) {
                yield $pointer . '/schema' => $mediaType->schema;
            }
        }
    }

    private static function object(?\stdClass $holder, string $key): ?\stdClass
    {
        $value = $holder->{$key} ?? null;

        return $value instanceof \stdClass ? $value : null;
    }

    /**
     * @return \Generator<string, mixed>
     */
    private static function entries(?\stdClass $map, string $base): \Generator
    {
        foreach (get_object_vars($map ?? new \stdClass()) as $key => $value) {
            yield $base . '/' . self::escape((string) $key) => $value;
        }
    }

    private static function escape(string $segment): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $segment);
    }

    private static function firstLeaf(ValidationError $error): ValidationError
    {
        foreach ($error->subErrors() as $sub) {
            \assert($sub instanceof ValidationError);
            return self::firstLeaf($sub);
        }

        return $error;
    }

    /**
     * @param array<int|string> $path
     */
    private static function pointer(array $path): string
    {
        return implode('', array_map(static fn(int|string $s): string => '/' . self::escape((string) $s), $path));
    }
}
