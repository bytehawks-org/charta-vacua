<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\OpenApi;

use ChartaVacua\OpenApi\DocumentAssembler;
use ChartaVacua\OpenApi\FragmentLoader;
use ChartaVacua\OpenApi\OpenApiErrorCode;
use ChartaVacua\Tests\Fixtures\OpenApi\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/openapi/Workspace.php';

#[CoversClass(DocumentAssembler::class)]
final class DocumentAssemblerTest extends TestCase
{
    private Workspace $workspace;

    protected function setUp(): void
    {
        $this->workspace = new Workspace();
        $this->workspace->fragment('charta/core', 'core.json', Workspace::coreFragment());
    }

    protected function tearDown(): void
    {
        $this->workspace->remove();
    }

    /**
     * @param array<string, mixed> $fragment
     *
     * @return array<string, mixed>
     */
    private function assemble(string $owner = 'acme/notes', array $fragment = [], string $file = 'n.json'): array
    {
        if ($fragment !== []) {
            $this->workspace->fragment($owner, $file, $fragment);
        }

        return $this->assembleAll();
    }

    /**
     * @return array<string, mixed>
     */
    private function assembleAll(): array
    {
        $roots = [];
        $dirs = glob($this->workspace->packages() . '/*');
        foreach ($dirs === false ? [] : $dirs as $dir) {
            $manifest = json_decode((string) file_get_contents($dir . '/module.json'), true);
            $roots[is_array($manifest) && is_string($manifest['id'] ?? null) ? $manifest['id'] : ''] = $dir;
        }

        return (new DocumentAssembler())->assemble((new FragmentLoader())->load($roots), '1.2.3');
    }

    private function failureOf(callable $action): \ChartaVacua\OpenApi\OpenApiException
    {
        return Workspace::failure($action);
    }

    #[Test]
    public function generatorOwnsTheTopLevelFields(): void
    {
        $document = $this->assemble('acme/notes', Workspace::extensionFragment());

        self::assertSame(['openapi', 'info', 'jsonSchemaDialect', 'tags', 'paths', 'components'], array_keys($document));
        self::assertSame('3.1.2', $document['openapi']);
        self::assertSame(['title' => 'Charta Vacua API', 'version' => '1.2.3', 'license' => ['name' => 'Apache-2.0', 'identifier' => 'Apache-2.0']], $document['info']);
        self::assertSame('https://spec.openapis.org/oas/3.1/dialect/2024-11-10', $document['jsonSchemaDialect']);
    }

    #[Test]
    public function sortsPathsTagsAndComponentsAndKeepsEmptyObjects(): void
    {
        $this->workspace->fragment('acme/notes', 'n.json', Workspace::extensionFragment('acme/notes', '/api/v1/a'));
        $this->workspace->fragment('acme/zeta', 'z.json', ['fragment' => 1, 'owner' => 'acme/zeta', 'tags' => [['name' => 'a']], 'paths' => new \stdClass(), 'components' => ['schemas' => ['B' => new \stdClass(), 'A' => new \stdClass()]]]);
        $this->workspace->fragment('acme/zeta', 'y.json', ['fragment' => 1, 'owner' => 'acme/zeta', 'paths' => ['/api/v1/0' => new \stdClass()]]);

        $document = $this->assembleAll();
        $assembler = new DocumentAssembler();
        $text = $assembler->serialize($document);

        self::assertSame(['/api/v1/0', '/api/v1/a', '/healthz'], array_keys((array) $document['paths']));
        self::assertSame(['a', 'system'], array_column((array) $document['tags'], 'name'));
        $components = (array) $document['components'];
        self::assertSame(['A', 'B', 'Note', 'Problem'], array_keys((array) $components['schemas']));
        self::assertStringContainsString('"/api/v1/0": {}', $text);
        self::assertStringContainsString('"A": {}', $text);
        self::assertStringEndsWith("}\n", $text);
        self::assertSame($text, $assembler->serialize($this->assembleAll()));
    }

    #[Test]
    public function serializationDoesNotEscapeSlashesOrUnicode(): void
    {
        $fragment = Workspace::extensionFragment();
        $fragment = Workspace::with($fragment, ['paths', '/api/v1/notes', 'get', 'summary'], 'Elenco di caffè');
        $text = (new DocumentAssembler())->serialize($this->assemble('acme/notes', $fragment));

        self::assertStringContainsString('"/api/v1/notes"', $text);
        self::assertStringContainsString('Elenco di caffè', $text);
        self::assertStringNotContainsString('\\/', $text);
    }

    /**
     * The first fragment is `acme/notes` with the tag `notes`; the provider gives the second owner,
     * its fragment, the expected code and the two owners the error must name.
     *
     * @return iterable<string, array{array<string, mixed>, OpenApiErrorCode, list<string>}>
     */
    public static function collisions(): iterable
    {
        $op = Workspace::extensionFragment();
        $pair = ['acme/notes', 'acme/other'];
        yield 'path and method' => [['fragment' => 1, 'owner' => 'acme/other', 'paths' => $op['paths']], OpenApiErrorCode::CollisionPath, $pair];
        yield 'operationId' => [Workspace::extensionFragment('acme/other', '/api/v1/other'), OpenApiErrorCode::CollisionOperationId, $pair];
        yield 'tag' => [['fragment' => 1, 'owner' => 'acme/other', 'tags' => [['name' => 'notes']]], OpenApiErrorCode::CollisionTag, $pair];
        yield 'component' => [['fragment' => 1, 'owner' => 'acme/other', 'components' => ['schemas' => ['Note' => ['type' => 'object']]]], OpenApiErrorCode::CollisionComponent, $pair];
        yield 'component of the core' => [['fragment' => 1, 'owner' => 'acme/other', 'components' => ['responses' => ['Problem' => ['description' => 'x']]]], OpenApiErrorCode::CollisionComponent, ['acme/other', 'charta/core']];
    }

    /**
     * @param array<string, mixed> $second
     * @param list<string> $owners
     */
    #[Test]
    #[DataProvider('collisions')]
    public function rejectsACollisionAndNamesBothOwners(array $second, OpenApiErrorCode $expected, array $owners): void
    {
        $first = Workspace::extensionFragment();
        $first['tags'] = [['name' => 'notes']];
        $this->workspace->fragment('acme/notes', 'n.json', $first);

        $e = $this->failureOf(fn() => $this->assemble('acme/other', $second, 'o.json'));

        self::assertSame($expected, $e->errorCode);
        $names = [$e->context()['owner'] ?? null, $e->context()['other'] ?? null];
        sort($names);
        self::assertSame($owners, $names);
    }

    #[Test]
    public function rejectsTheSamePathAndMethodFromTwoFilesOfOneOwner(): void
    {
        $this->workspace->fragment('acme/notes', 'a.json', Workspace::extensionFragment());

        $e = $this->failureOf(fn() => $this->assemble('acme/notes', Workspace::extensionFragment(), 'b.json'));

        self::assertSame(OpenApiErrorCode::CollisionPath, $e->errorCode);
    }

    #[Test]
    public function allowsDifferentMethodsOfOnePathFromTwoOwners(): void
    {
        $this->workspace->fragment('acme/notes', 'n.json', Workspace::extensionFragment());
        $post = Workspace::extensionFragment('acme/other', '/api/v1/notes', [
            'operationId' => 'createNote',
            'responses' => ['default' => ['$ref' => '#/components/responses/Problem']],
        ]);
        $post = Workspace::with($post, ['paths', '/api/v1/notes'], ['post' => Workspace::at($post, ['paths', '/api/v1/notes', 'get'])]);
        unset($post['components']);
        $this->workspace->fragment('acme/other', 'o.json', $post);

        $paths = (array) $this->assembleAll()['paths'];

        self::assertSame(['get', 'post'], array_keys((array) $paths['/api/v1/notes']));
    }

    /**
     * @return iterable<string, array{string, OpenApiErrorCode}>
     */
    public static function badReferences(): iterable
    {
        yield 'external file' => ['other.json#/components/schemas/X', OpenApiErrorCode::RefExternal];
        yield 'external url' => ['https://example.com/schema.json', OpenApiErrorCode::RefExternal];
        yield 'missing component' => ['#/components/schemas/Missing', OpenApiErrorCode::RefUnresolved];
        yield 'missing sub-pointer' => ['#/components/schemas/Note/properties/nope', OpenApiErrorCode::RefUnresolved];
        yield 'not a component pointer' => ['#/paths/~1healthz', OpenApiErrorCode::RefUnresolved];
        yield 'component of another owner' => ['#/components/schemas/Secret', OpenApiErrorCode::RefCrossOwner];
    }

    #[Test]
    #[DataProvider('badReferences')]
    public function rejectsABadReference(string $ref, OpenApiErrorCode $expected): void
    {
        $this->workspace->fragment('acme/secret', 's.json', ['fragment' => 1, 'owner' => 'acme/secret', 'components' => ['schemas' => ['Secret' => ['type' => 'object']]]]);
        $fragment = Workspace::extensionFragment();
        $fragment = Workspace::with($fragment, ['components', 'schemas', 'Note', 'properties', 'bad'], ['$ref' => $ref]);

        $e = $this->failureOf(fn() => $this->assemble('acme/notes', $fragment));

        self::assertSame($expected, $e->errorCode);
        self::assertSame('acme/notes', $e->context()['owner'] ?? null);
        self::assertSame('/components/schemas/Note/properties/bad/$ref', $e->context()['pointer'] ?? null);
        if ($expected === OpenApiErrorCode::RefCrossOwner) {
            self::assertSame('acme/secret', $e->context()['other'] ?? null);
        }
    }

    #[Test]
    public function acceptsReferencesToOwnAndCoreComponentsAcrossFilesOfTheOwner(): void
    {
        $this->workspace->fragment('acme/notes', 'a.json', Workspace::extensionFragment());
        $this->workspace->fragment('acme/notes', 'b.json', ['fragment' => 1, 'owner' => 'acme/notes', 'components' => ['schemas' => ['List' => ['type' => 'array', 'items' => ['$ref' => '#/components/schemas/Note/properties/empty']]]]]);

        $document = $this->assembleAll();

        self::assertArrayHasKey('List', (array) ((array) $document['components'])['schemas']);
    }

    #[Test]
    public function rejectsAReferenceInsidePathsToAnotherOwner(): void
    {
        $this->workspace->fragment('acme/secret', 's.json', ['fragment' => 1, 'owner' => 'acme/secret', 'components' => ['responses' => ['Hidden' => ['description' => 'h']]]]);
        $operation = [
            'operationId' => 'listNotes',
            'responses' => ['200' => ['$ref' => '#/components/responses/Hidden'], 'default' => ['$ref' => '#/components/responses/Problem']],
        ];

        $e = $this->failureOf(fn() => $this->assemble('acme/notes', Workspace::extensionFragment('acme/notes', '/n', $operation)));

        self::assertSame(OpenApiErrorCode::RefCrossOwner, $e->errorCode);
        self::assertSame('/paths/~1n/get/responses/200/$ref', $e->context()['pointer'] ?? null);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function operationsWithoutProblemDefault(): iterable
    {
        yield 'no responses' => [['operationId' => 'a']];
        yield 'no default' => [['operationId' => 'a', 'responses' => ['200' => ['description' => 'ok']]]];
        yield 'inline default' => [['operationId' => 'a', 'responses' => ['default' => ['description' => 'inline']]]];
        yield 'other default reference' => [['operationId' => 'a', 'responses' => ['default' => ['$ref' => '#/components/responses/Own']]]];
    }

    /**
     * @param array<string, mixed> $operation
     */
    #[Test]
    #[DataProvider('operationsWithoutProblemDefault')]
    public function requiresTheCoreProblemResponseAsDefault(array $operation): void
    {
        $fragment = Workspace::extensionFragment('acme/notes', '/n', $operation);
        $fragment['components'] = ['responses' => ['Own' => ['description' => 'own']]];

        $e = $this->failureOf(fn() => $this->assemble('acme/notes', $fragment));

        self::assertSame(OpenApiErrorCode::DefaultResponseMissing, $e->errorCode);
        self::assertSame('GET /n', $e->context()['pointer'] ?? null);
    }

    #[Test]
    public function prebootIsReservedForTheCore(): void
    {
        $operation = ['operationId' => 'a', 'x-charta-preboot' => true, 'responses' => ['default' => ['$ref' => '#/components/responses/Problem']]];

        $e = $this->failureOf(fn() => $this->assemble('acme/notes', Workspace::extensionFragment('acme/notes', '/n', $operation)));

        self::assertSame(OpenApiErrorCode::PrebootForbidden, $e->errorCode);
        self::assertSame('acme/notes', $e->context()['owner'] ?? null);
    }

    #[Test]
    public function securitySchemesAreReservedForTheCore(): void
    {
        $fragment = ['fragment' => 1, 'owner' => 'acme/notes', 'components' => ['securitySchemes' => ['Key' => ['type' => 'apiKey', 'in' => 'header', 'name' => 'X-Key']]]];

        $e = $this->failureOf(fn() => $this->assemble('acme/notes', $fragment));

        self::assertSame(OpenApiErrorCode::SecuritySchemeForbidden, $e->errorCode);
    }

    #[Test]
    public function theCoreMayUsePrebootAndSecuritySchemes(): void
    {
        $core = Workspace::coreFragment();
        $core = Workspace::with($core, ['components', 'securitySchemes'], ['Bearer' => ['type' => 'http', 'scheme' => 'bearer']]);
        $this->workspace->fragment('charta/core', 'core.json', $core);

        $document = $this->assembleAll();

        self::assertArrayHasKey('securitySchemes', (array) $document['components']);
    }
}
