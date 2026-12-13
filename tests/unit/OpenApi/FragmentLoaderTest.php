<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\OpenApi;

use ChartaVacua\OpenApi\FragmentLoader;
use ChartaVacua\OpenApi\OpenApiErrorCode;
use ChartaVacua\Tests\Fixtures\OpenApi\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/openapi/Workspace.php';

#[CoversClass(FragmentLoader::class)]
final class FragmentLoaderTest extends TestCase
{
    private Workspace $workspace;

    protected function setUp(): void
    {
        $this->workspace = new Workspace();
    }

    protected function tearDown(): void
    {
        $this->workspace->remove();
    }

    private function loadCore(): void
    {
        $root = $this->workspace->module('charta/core');
        (new FragmentLoader())->load(['charta/core' => $root]);
    }

    #[Test]
    public function loadsValidFragmentsInModuleAndFileOrder(): void
    {
        $this->workspace->fragment('charta/core', 'b.json', Workspace::coreFragment());
        $second = Workspace::extensionFragment('charta/core');
        $item = Workspace::at($second, ['paths', '/api/v1/notes']);
        $second['paths'] = ['/other' => $item];
        $second['components'] = new \stdClass();
        $second = Workspace::with($second, ['paths', '/other', 'get', 'operationId'], 'other');
        $this->workspace->fragment('charta/core', 'a.json', $second);
        $this->workspace->fragment('acme/notes', 'n.json', Workspace::extensionFragment());

        $roots = ['charta/core' => $this->workspace->packages() . '/charta-core', 'acme/notes' => $this->workspace->packages() . '/acme-notes'];
        $fragments = (new FragmentLoader())->load($roots);

        self::assertSame(['acme/notes:n.json', 'charta/core:a.json', 'charta/core:b.json'], array_map(static fn($f): string => $f->owner . ':' . $f->file, $fragments));
        self::assertSame([], $fragments[1]->components);
    }

    #[Test]
    public function keepsAnEmptyObjectAsAnObject(): void
    {
        $this->workspace->fragment('acme/notes', 'n.json', Workspace::extensionFragment());
        $fragments = (new FragmentLoader())->load(['acme/notes' => $this->workspace->packages() . '/acme-notes']);

        $note = $fragments[0]->components['schemas']['Note'] ?? null;
        self::assertIsArray($note);
        self::assertIsArray($note['properties']);
        self::assertInstanceOf(\stdClass::class, $note['properties']['empty']);
    }

    /**
     * @return iterable<string, array{string, OpenApiErrorCode}>
     */
    public static function invalidFragments(): iterable
    {
        yield 'syntax error' => ['{"fragment": 1,', OpenApiErrorCode::FragmentInvalidJson];
        yield 'duplicate key' => ['{"fragment": 1, "owner": "acme/notes", "owner": "acme/notes"}', OpenApiErrorCode::FragmentInvalidJson];
        yield 'not an object' => ['[]', OpenApiErrorCode::FragmentInvalidEnvelope];
        yield 'wrong fragment version' => ['{"fragment": 2, "owner": "acme/notes"}', OpenApiErrorCode::FragmentInvalidEnvelope];
        yield 'missing owner' => ['{"fragment": 1}', OpenApiErrorCode::FragmentInvalidEnvelope];
        yield 'unknown top-level key' => ['{"fragment": 1, "owner": "acme/notes", "info": {}}', OpenApiErrorCode::FragmentInvalidEnvelope];
        yield 'generator-owned key' => ['{"fragment": 1, "owner": "acme/notes", "openapi": "3.1.2"}', OpenApiErrorCode::FragmentInvalidEnvelope];
        yield 'unknown component section' => ['{"fragment": 1, "owner": "acme/notes", "components": {"callbacks": {}}}', OpenApiErrorCode::FragmentInvalidEnvelope];
        yield 'path without slash' => ['{"fragment": 1, "owner": "acme/notes", "paths": {"notes": {}}}', OpenApiErrorCode::FragmentInvalidEnvelope];
        yield 'bad component name' => ['{"fragment": 1, "owner": "acme/notes", "components": {"schemas": {"a b": {}}}}', OpenApiErrorCode::FragmentInvalidEnvelope];
        yield 'tag without name' => ['{"fragment": 1, "owner": "acme/notes", "tags": [{}]}', OpenApiErrorCode::FragmentInvalidEnvelope];
        yield 'owner differs from the manifest' => ['{"fragment": 1, "owner": "acme/other"}', OpenApiErrorCode::FragmentOwnerMismatch];
    }

    #[Test]
    #[DataProvider('invalidFragments')]
    public function rejectsAnInvalidFragment(string $json, OpenApiErrorCode $expected): void
    {
        $this->workspace->fragment('acme/notes', 'bad.json', $json);

        $e = Workspace::failure($this->loadOne(...));

        self::assertSame($expected, $e->errorCode);
        self::assertSame('acme/notes', $e->context()['owner'] ?? null);
        self::assertSame('bad.json', $e->context()['file'] ?? null);
    }

    #[Test]
    public function rejectsAFileOverTheSizeLimit(): void
    {
        $padding = str_repeat('a', FragmentLoader::MAX_BYTES);
        $this->workspace->fragment('acme/notes', 'big.json', '{"fragment": 1, "owner": "acme/notes", "tags": [{"name": "' . $padding . '"}]}');

        self::assertSame(OpenApiErrorCode::FragmentTooLarge, Workspace::failure($this->loadOne(...))->errorCode);
    }

    #[Test]
    public function rejectsMoreFilesThanTheLimit(): void
    {
        for ($i = 0; $i <= FragmentLoader::MAX_FILES; $i++) {
            $this->workspace->fragment('acme/notes', sprintf('f%03d.json', $i), ['fragment' => 1, 'owner' => 'acme/notes']);
        }

        $e = Workspace::failure($this->loadOne(...));
        self::assertSame(OpenApiErrorCode::FragmentTooMany, $e->errorCode);
        self::assertSame('acme/notes', $e->context()['owner'] ?? null);
    }

    #[Test]
    public function acceptsExactlyTheMaximumNumberOfFiles(): void
    {
        for ($i = 0; $i < FragmentLoader::MAX_FILES; $i++) {
            $this->workspace->fragment('acme/notes', sprintf('f%03d.json', $i), ['fragment' => 1, 'owner' => 'acme/notes']);
        }

        self::assertCount(FragmentLoader::MAX_FILES, $this->loadOne());
    }

    #[Test]
    public function aModuleWithoutFragmentsYieldsNothing(): void
    {
        $this->loadCore();
        $this->addToAssertionCount(1);
        self::assertSame([], (new FragmentLoader())->load(['charta/core' => $this->workspace->packages() . '/charta-core']));
    }

    /**
     * @return list<\ChartaVacua\OpenApi\Fragment>
     */
    private function loadOne(): array
    {
        return (new FragmentLoader())->load(['acme/notes' => $this->workspace->packages() . '/acme-notes']);
    }
}
