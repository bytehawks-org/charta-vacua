<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\OpenApi;

use ChartaVacua\OpenApi\DocumentAssembler;
use ChartaVacua\OpenApi\DocumentValidator;
use ChartaVacua\OpenApi\FragmentLoader;
use ChartaVacua\OpenApi\OpenApiErrorCode;
use ChartaVacua\OpenApi\SchemaStore;
use ChartaVacua\Tests\Fixtures\OpenApi\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/openapi/Workspace.php';

#[CoversClass(DocumentValidator::class)]
#[CoversClass(SchemaStore::class)]
final class DocumentValidatorTest extends TestCase
{
    private Workspace $workspace;

    protected function setUp(): void
    {
        $this->workspace = new Workspace();
        $this->workspace->fragment('charta/core', 'core.json', Workspace::coreFragment());
        $fragment = Workspace::extensionFragment();
        $fragment['components'] = ['schemas' => ['Note' => ['type' => 'object', 'properties' => ['title' => ['type' => 'string']]]]];
        $this->workspace->fragment('acme/notes', 'n.json', $fragment);
    }

    protected function tearDown(): void
    {
        $this->workspace->remove();
    }

    private function validText(): string
    {
        $roots = ['charta/core' => $this->workspace->packages() . '/charta-core', 'acme/notes' => $this->workspace->packages() . '/acme-notes'];
        $assembler = new DocumentAssembler();

        return $assembler->serialize($assembler->assemble((new FragmentLoader())->load($roots), '0.1.0-dev'));
    }

    #[Test]
    public function acceptsAValidAssembledDocument(): void
    {
        (new DocumentValidator())->validate($this->validText());

        $this->addToAssertionCount(1);
    }

    /**
     * Sets (or, with `$remove`, deletes) the value at a JSON Pointer of the valid document and returns the new text.
     */
    private function mutated(string $pointer, mixed $value, bool $remove = false): string
    {
        $document = json_decode($this->validText(), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($document);
        $segments = explode('/', substr($pointer, 1));
        $last = str_replace(['~1', '~0'], ['/', '~'], array_pop($segments));
        $node = &$document;
        foreach ($segments as $segment) {
            $segment = str_replace(['~1', '~0'], ['/', '~'], $segment);
            self::assertIsArray($node);
            self::assertArrayHasKey($segment, $node);
            $node = &$node[$segment];
        }
        self::assertIsArray($node);
        if ($remove) {
            unset($node[$last]);
        } else {
            $node[$last] = $value;
        }
        unset($node);

        return json_encode($document, JSON_THROW_ON_ERROR);
    }

    private function pointerOfFailure(string $text): string
    {
        $e = Workspace::failure(static fn() => (new DocumentValidator())->validate($text));
        self::assertSame(OpenApiErrorCode::DocumentInvalid, $e->errorCode);
        $pointer = $e->context()['pointer'] ?? null;
        self::assertIsString($pointer);

        return $pointer;
    }

    #[Test]
    public function pass1RejectsAResponseWithoutDescriptionWithTheLocation(): void
    {
        $pointer = $this->pointerOfFailure($this->mutated('/paths/~1api~1v1~1notes/get/responses/200/description', null, true));

        self::assertStringStartsWith('/paths/', $pointer);
    }

    #[Test]
    public function pass1RejectsAnotherOpenApiVersion(): void
    {
        self::assertSame('/openapi', $this->pointerOfFailure($this->mutated('/openapi', '3.0.3')));
    }

    #[Test]
    public function pass1RejectsAnUnknownResponseField(): void
    {
        $pointer = $this->pointerOfFailure($this->mutated('/components/responses/Problem/bogus', 1));

        self::assertStringStartsWith('/components/responses/Problem', $pointer);
    }

    #[Test]
    public function rejectsAnotherJsonSchemaDialect(): void
    {
        self::assertSame('/jsonSchemaDialect', $this->pointerOfFailure($this->mutated('/jsonSchemaDialect', 'https://json-schema.org/draft/2020-12/schema')));
    }

    #[Test]
    public function pass2RejectsAnInvalidComponentSchema(): void
    {
        self::assertSame('/components/schemas/Note/type', $this->pointerOfFailure($this->mutated('/components/schemas/Note/type', 5)));
    }

    #[Test]
    public function pass2RejectsAnInvalidSchemaDeepInsideProperties(): void
    {
        $pointer = $this->pointerOfFailure($this->mutated('/components/schemas/Note/properties/title', ['properties' => ['a' => ['items' => ['type' => 5]]]]));

        self::assertSame('/components/schemas/Note/properties/title/properties/a/items/type', $pointer);
    }

    #[Test]
    public function pass2RejectsAnInvalidSchemaInAResponseMediaType(): void
    {
        $pointer = $this->pointerOfFailure($this->mutated('/paths/~1api~1v1~1notes/get/responses/200/content/application~1json/schema', ['type' => 5]));

        self::assertSame('/paths/~1api~1v1~1notes/get/responses/200/content/application~1json/schema/type', $pointer);
    }

    #[Test]
    public function pass2RejectsAnInvalidSchemaInAComponentResponse(): void
    {
        $pointer = $this->pointerOfFailure($this->mutated('/components/responses/Problem/content/application~1problem+json/schema', ['type' => 5]));

        self::assertSame('/components/responses/Problem/content/application~1problem+json/schema/type', $pointer);
    }

    #[Test]
    public function pass2RejectsAnInvalidSchemaInAParameter(): void
    {
        $text = $this->mutated('/components/parameters', ['Limit' => ['name' => 'limit', 'in' => 'query', 'schema' => ['type' => 5]]]);

        self::assertSame('/components/parameters/Limit/schema/type', $this->pointerOfFailure($text));
    }

    #[Test]
    public function pass2RejectsAForeignSchemaKeyword(): void
    {
        $text = $this->mutated('/components/schemas/Note/$schema', 'https://json-schema.org/draft/2020-12/schema');

        self::assertSame('/components/schemas/Note/$schema', $this->pointerOfFailure($text));
    }

    #[Test]
    public function theContextNeverHoldsDocumentValues(): void
    {
        $e = Workspace::failure(fn() => (new DocumentValidator())->validate($this->mutated('/info/title', 12345678)));

        self::assertStringNotContainsString('12345678', json_encode($e->context(), JSON_THROW_ON_ERROR) . $e->getMessage());
    }

    #[Test]
    public function aChangedBundledSchemaIsRejected(): void
    {
        $dir = $this->workspace->root . '/resources';
        mkdir($dir . '/oas', 0o700, true);
        foreach (['fragment.schema.json', 'oas/schema-2025-09-15.json', 'oas/dialect-2024-11-10.json', 'oas/meta-2024-11-10.json'] as $file) {
            copy(dirname(__DIR__, 3) . '/packages/openapi/resources/' . $file, $dir . '/' . $file);
        }
        file_put_contents($dir . '/oas/schema-2025-09-15.json', ' ', FILE_APPEND);

        $e = Workspace::failure(static fn() => (new DocumentValidator(new SchemaStore($dir)))->validate('{}'));

        self::assertSame(OpenApiErrorCode::SchemaUnavailable, $e->errorCode);
    }

    #[Test]
    public function aMissingBundledSchemaIsRejected(): void
    {
        $e = Workspace::failure(fn() => (new DocumentValidator(new SchemaStore($this->workspace->root . '/none')))->validate('{}'));

        self::assertSame(OpenApiErrorCode::SchemaUnavailable, $e->errorCode);
    }

    #[Test]
    public function rejectsTextThatIsNotJson(): void
    {
        $e = Workspace::failure(static fn() => (new DocumentValidator())->validate('{'));

        self::assertSame(OpenApiErrorCode::DocumentInvalid, $e->errorCode);
    }
}
