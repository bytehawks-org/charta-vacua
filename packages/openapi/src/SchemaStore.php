<?php

declare(strict_types=1);

namespace ChartaVacua\OpenApi;

use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Parsers\SchemaParser;
use Opis\JsonSchema\Validator;

/**
 * Builds an opis validator whose resolver knows only the schemas stored in the
 * repository (`packages/openapi/resources`), so validation never uses the network.
 *
 * The files of the official OpenAPI 3.1 schema and of the JSON Schema 2020-12
 * meta-schemas that it references (opis does not bundle them) are registered under their `$id`
 * and verified against the SHA-256 recorded in `resources/README.md`. A missing
 * or changed file is an error: the validation must not run with a different schema.
 *
 * Why two passes (ADR-010, maintainer decision): the official `schema-base` uses
 * `$dynamicRef: "#meta"` with a `$dynamicAnchor` inside `$defs`. opis finds a
 * dynamic anchor only at the root of a resource, so it cannot evaluate
 * `schema-base`. The store registers the official `schema` with each
 * `{"$dynamicRef": "#meta"}` replaced in memory by `{"$ref": "#/$defs/schema"}`
 * (the file on disk and its pinned hash stay unchanged). That checks the document
 * structure (pass 1) and accepts any object or boolean as a Schema Object. The
 * Schema Objects are then validated one by one against the official dialect
 * meta-schema (pass 2, {@see DocumentValidator}), which opis evaluates correctly
 * because its anchors sit at resource roots. Together the passes match `schema-base`.
 *
 * The parser runs with `allowDefaults` off: by default opis writes `default` values
 * into the validated data, which breaks `unevaluatedProperties` in the official schema.
 */
final class SchemaStore
{
    public const string FRAGMENT_ID = 'urn:charta-vacua:openapi:fragment:1';
    /** OpenAPI document structure (pass 1); the stored text is transformed, see the class docblock. */
    public const string DOCUMENT_ID = 'https://spec.openapis.org/oas/3.1/schema/2025-09-15';
    /** OpenAPI Schema Object dialect (pass 2). Also the only value allowed for `jsonSchemaDialect`. */
    public const string DIALECT_ID = 'https://spec.openapis.org/oas/3.1/dialect/2024-11-10';

    /** @var array<string, array{file: string, sha256: string}> schema `$id` => file in `resources/` and its SHA-256 */
    private const array RESOURCES = [
        self::FRAGMENT_ID => ['file' => 'fragment.schema.json', 'sha256' => ''],
        self::DOCUMENT_ID => ['file' => 'oas/schema-2025-09-15.json', 'sha256' => 'd0a3955182364c7b5fdebfd0583ecad259a870b4a2fe86a1b0fe8785f8224fed'],
        self::DIALECT_ID => ['file' => 'oas/dialect-2024-11-10.json', 'sha256' => '647f32dfff64949d5020a28ecd1af4ffeffb1e9c695f861a52255a8004e07460'],
        'https://spec.openapis.org/oas/3.1/meta/2024-11-10' => ['file' => 'oas/meta-2024-11-10.json', 'sha256' => '80706a9a404affedbf84ac4dc1328c9ce0d2a00804cdfc4d95c0ddd0053121dd'],
        'https://json-schema.org/draft/2020-12/schema' => ['file' => 'json-schema-2020-12/schema.json', 'sha256' => '41da76f5afb7ce062d248f762463a92f7ca47e4e0f905b224ba6afeef91ded0f'],
        'https://json-schema.org/draft/2020-12/meta/core' => ['file' => 'json-schema-2020-12/meta-core.json', 'sha256' => '21f79d143fab1f180245c331e5657057045b36794d41fe151e6e4fed65035299'],
        'https://json-schema.org/draft/2020-12/meta/applicator' => ['file' => 'json-schema-2020-12/meta-applicator.json', 'sha256' => 'bf273b26f9f735b93ece78f2b61b36676e1d122ce78ab37ad5a2e45dfa1ca2b1'],
        'https://json-schema.org/draft/2020-12/meta/unevaluated' => ['file' => 'json-schema-2020-12/meta-unevaluated.json', 'sha256' => 'fc99f32188da41689a9382af174dd42e8b255e4374965c157b8286556b4ab2bc'],
        'https://json-schema.org/draft/2020-12/meta/validation' => ['file' => 'json-schema-2020-12/meta-validation.json', 'sha256' => 'e921c5b79264d3689af01c1af1ffdf692e09f1c45df90a0f08eb7288c9acdeab'],
        'https://json-schema.org/draft/2020-12/meta/meta-data' => ['file' => 'json-schema-2020-12/meta-meta-data.json', 'sha256' => 'c664d438a84d58889c8edecd248ce2f945a4bc0e3b087323b11303dc136abfbe'],
        'https://json-schema.org/draft/2020-12/meta/format-annotation' => ['file' => 'json-schema-2020-12/meta-format-annotation.json', 'sha256' => '5c79404f831dd905c0f40fefac7c6f3e51bf3729b4a876a5c2020178d97f3bcc'],
        'https://json-schema.org/draft/2020-12/meta/content' => ['file' => 'json-schema-2020-12/meta-content.json', 'sha256' => 'a10456605b2b5bb12a1b4dcfc0300f02f54d3e8bb3646bed7724583866627682'],
    ];

    /**
     * Replaces every `{"$dynamicRef": "#meta"}` by `{"$ref": "#/$defs/schema"}`.
     */
    private static function withoutDynamicRefs(string $json): string
    {
        $tree = json_decode($json, false, 512, JSON_THROW_ON_ERROR);
        $walk = static function (mixed $node) use (&$walk): mixed {
            if (is_array($node)) {
                return array_map($walk, $node);
            }
            if (!$node instanceof \stdClass) {
                return $node;
            }
            $copy = new \stdClass();
            foreach (get_object_vars($node) as $key => $value) {
                if ($key === '$dynamicRef' && $value === '#meta') {
                    $copy->{'$ref'} = '#/$defs/schema';
                } else {
                    $copy->{$key} = $walk($value);
                }
            }

            return $copy;
        };

        return json_encode($walk($tree), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
    }

    private ?Validator $validator = null;

    public function __construct(private readonly string $resourceDir = __DIR__ . '/../resources') {}

    /**
     * @throws OpenApiException when a resource is missing or does not match its recorded hash
     */
    public function validator(): Validator
    {
        if ($this->validator !== null) {
            return $this->validator;
        }
        $resolver = new SchemaResolver();
        foreach (self::RESOURCES as $id => $resource) {
            $path = $this->resourceDir . '/' . $resource['file'];
            $json = is_file($path) ? file_get_contents($path) : false;
            // The fragment schema is project code under review; its hash is not pinned.
            if ($json === false || ($resource['sha256'] !== '' && hash('sha256', $json) !== $resource['sha256'])) {
                throw new OpenApiException(OpenApiErrorCode::SchemaUnavailable, 'A bundled schema is missing or changed.', ['file' => $resource['file']]);
            }
            $resolver->registerRaw($id === self::DOCUMENT_ID ? self::withoutDynamicRefs($json) : $json, $id);
        }

        return $this->validator = new Validator(new SchemaLoader(new SchemaParser([], ['allowDefaults' => false]), $resolver, true));
    }
}
