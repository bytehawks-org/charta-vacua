<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\OpenApi;

use ChartaVacua\Core\Application;
use ChartaVacua\OpenApi\DocumentGenerator;
use ChartaVacua\OpenApi\OpenApiErrorCode;
use ChartaVacua\Tests\Fixtures\OpenApi\Workspace;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../fixtures/openapi/Workspace.php';

/**
 * Deployment document (ADR-010 rev. 2): core plus active extension fragments, with per-extension quarantine.
 * The core part is the real `packages/` tree; the extensions are synthetic modules in a temporary directory.
 */
#[CoversClass(DocumentGenerator::class)]
final class DeploymentDocumentTest extends TestCase
{
    private Workspace $workspace;
    private DocumentGenerator $generator;

    /** @var list<array{string, string}> */
    private array $rejected = [];

    protected function setUp(): void
    {
        $this->workspace = new Workspace();
        $this->generator = new DocumentGenerator(dirname(__DIR__, 3) . '/packages', Application::CORE_IDS);
    }

    protected function tearDown(): void
    {
        $this->workspace->remove();
    }

    /**
     * @param array<string, mixed>|string $fragment
     */
    private function extension(string $id, array|string $fragment): string
    {
        $this->workspace->fragment($id, 'api.json', $fragment);

        return $this->workspace->packages() . '/' . str_replace('/', '-', $id);
    }

    /**
     * @param array<string, string> $roots
     */
    private function deploy(array $roots): string
    {
        $this->rejected = [];

        return $this->generator->deploymentDocument($roots, function (string $id, string $code): void {
            $this->rejected[] = [$id, $code];
        });
    }

    private function core(): string
    {
        return $this->generator->generate();
    }

    /**
     * @return array<string, mixed>
     */
    private static function decode(string $text): array
    {
        $data = json_decode($text, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);

        $result = [];
        foreach ($data as $key => $value) {
            $result[(string) $key] = $value;
        }

        return $result;
    }

    /**
     * @return array<string, string>
     */
    private function notes(): array
    {
        return ['acme/notes' => $this->extension('acme/notes', Workspace::extensionFragment())];
    }

    #[Test]
    public function withoutExtensionsTheDocumentEqualsTheCommittedOne(): void
    {
        $text = $this->deploy([]);

        self::assertSame($this->core(), $text);
        self::assertSame(file_get_contents(dirname(__DIR__, 3) . '/docs/api/openapi.json'), $text);
        self::assertSame([], $this->rejected);
    }

    #[Test]
    public function aValidExtensionIsIncludedAndTheCorePartIsUnchanged(): void
    {
        $core = self::decode($this->core());
        $deployed = self::decode($this->deploy($this->notes()));

        self::assertSame([], $this->rejected);
        self::assertNotNull(Workspace::at($deployed, ['paths', '/api/v1/notes', 'get']));
        self::assertNotNull(Workspace::at($deployed, ['components', 'schemas', 'Note']));
        foreach (self::coreOnly($deployed) as $section => $value) {
            self::assertEquals($core[$section] ?? null, $value, $section);
        }
        $corePaths = $core['paths'];
        self::assertIsArray($corePaths);
        foreach ($corePaths as $path => $item) {
            self::assertEquals($item, Workspace::at($deployed, ['paths', (string) $path]));
        }
    }

    /**
     * @param array<string, mixed> $document
     *
     * @return array<string, mixed> sections that extensions never change
     */
    private static function coreOnly(array $document): array
    {
        return ['openapi' => $document['openapi'], 'info' => $document['info']];
    }

    /**
     * @return array<string, array{string, OpenApiErrorCode}> id => fragment, expected code
     */
    private function brokenCases(): array
    {
        $clashOperation = Workspace::extensionFragment('acme/clashid', '/api/v1/clashid', [
            'operationId' => 'core.healthz',
            'responses' => ['200' => ['description' => 'Ok.'], 'default' => ['$ref' => '#/components/responses/Problem']],
        ]);

        return [
            'acme/badenv' => [json_encode(['fragment' => 2, 'owner' => 'acme/badenv'], JSON_THROW_ON_ERROR), OpenApiErrorCode::FragmentInvalidEnvelope],
            'acme/clashpath' => [json_encode(Workspace::extensionFragment('acme/clashpath', '/healthz'), JSON_THROW_ON_ERROR), OpenApiErrorCode::CollisionPath],
            'acme/clashid' => [json_encode($clashOperation, JSON_THROW_ON_ERROR), OpenApiErrorCode::CollisionOperationId],
            'acme/xref' => [json_encode(Workspace::extensionFragment('acme/xref', '/api/v1/xref', [
                'operationId' => 'xref',
                'responses' => ['200' => ['description' => 'Ok.', 'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/Note']]]], 'default' => ['$ref' => '#/components/responses/Problem']],
            ]), JSON_THROW_ON_ERROR), OpenApiErrorCode::RefCrossOwner],
        ];
    }

    #[Test]
    public function eachBrokenExtensionIsExcludedAndReportedOnce(): void
    {
        foreach ($this->brokenCases() as $id => [$fragment, $code]) {
            // The cross-owner case needs the owner of `Note`; the others stand alone. Drop the schema of the xref fixture itself.
            $roots = $id === 'acme/xref' ? $this->notes() : [];
            $roots[$id] = $this->extension($id, $id === 'acme/xref' ? self::withoutOwnSchema($fragment) : $fragment);
            $expected = $id === 'acme/xref' ? $this->deploy($this->notes()) : $this->core();

            $text = $this->deploy($roots);

            self::assertSame($expected, $text, $id);
            self::assertSame([[$id, $code->value]], $this->rejected, $id);
        }
    }

    private static function withoutOwnSchema(string $json): string
    {
        $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        $data['components'] = new \stdClass();

        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function aBrokenExtensionDoesNotAffectAValidOneInEitherOrder(): void
    {
        $expected = $this->deploy($this->notes());

        // "acme/aaa" sorts before and "acme/zzz" after "acme/notes".
        foreach (['acme/aaa', 'acme/zzz'] as $brokenId) {
            $roots = $this->notes();
            $roots[$brokenId] = $this->extension($brokenId, '{"fragment": 1,');

            self::assertSame($expected, $this->deploy($roots), $brokenId);
            self::assertSame([[$brokenId, OpenApiErrorCode::FragmentInvalidJson->value]], $this->rejected);
        }
    }

    #[Test]
    public function twoCollidingExtensionsKeepTheFirstInIdOrder(): void
    {
        $roots = [
            'acme/zzz' => $this->extension('acme/zzz', Workspace::extensionFragment('acme/zzz', '/api/v1/shared', ['operationId' => 'zzz', 'responses' => ['default' => ['$ref' => '#/components/responses/Problem']]])),
            'acme/aaa' => $this->extension('acme/aaa', Workspace::extensionFragment('acme/aaa', '/api/v1/shared', ['operationId' => 'aaa', 'responses' => ['default' => ['$ref' => '#/components/responses/Problem']]])),
        ];

        $document = self::decode($this->deploy($roots));

        self::assertSame('aaa', Workspace::at($document, ['paths', '/api/v1/shared', 'get', 'operationId']));
        self::assertSame([['acme/zzz', OpenApiErrorCode::CollisionPath->value]], $this->rejected);
    }

    #[Test]
    public function anExtensionWithoutFragmentsContributesNothingAndIsNotRejected(): void
    {
        $dir = $this->workspace->module('acme/empty');

        self::assertSame($this->core(), $this->deploy(['acme/empty' => $dir]));
        self::assertSame([], $this->rejected);
    }

    #[Test]
    public function anExtensionUsingACoreIdIsRejected(): void
    {
        $roots = ['charta/identity' => $this->extension('acme/notes', Workspace::extensionFragment())];

        self::assertSame($this->core(), $this->deploy($roots));
        self::assertSame([['charta/identity', OpenApiErrorCode::ModuleManifestInvalid->value]], $this->rejected);
    }

    #[Test]
    public function aCoreFragmentErrorStillThrows(): void
    {
        $this->workspace->fragment('charta/core', 'core.json', '{"fragment": 1,');
        $generator = new DocumentGenerator($this->workspace->packages(), ['charta/core']);

        $e = Workspace::failure(static fn() => $generator->deploymentDocument([]));

        self::assertSame(OpenApiErrorCode::FragmentInvalidJson, $e->errorCode);
    }
}
