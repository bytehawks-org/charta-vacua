<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Kernel\Module;

use ChartaVacua\Kernel\Module\InvalidManifest;
use ChartaVacua\Kernel\Module\ManifestErrorCode;
use ChartaVacua\Kernel\Module\ManifestParser;
use ChartaVacua\Kernel\Module\ModuleId;
use ChartaVacua\Kernel\Module\ModuleKind;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ManifestParser::class)]
#[CoversClass(InvalidManifest::class)]
#[CoversClass(ModuleId::class)]
final class ManifestParserTest extends TestCase
{
    /**
     * @param array<string, mixed> $override
     * @param list<string> $drop
     */
    private static function json(array $override = [], array $drop = []): string
    {
        $base = [
            'manifest' => 1,
            'id' => 'acme/blog',
            'version' => '1.2.3',
            'kind' => 'module',
            'entrypoint' => 'Acme\\Blog\\BlogModule',
        ];
        $data = array_diff_key($override + $base, array_flip($drop));

        return json_encode($data, JSON_THROW_ON_ERROR);
    }

    /**
     * @return list<string> violation codes as "code key"
     */
    private function violations(string $json, ManifestParser $parser = new ManifestParser()): array
    {
        try {
            $parser->parse($json, 'module.json');
        } catch (InvalidManifest $e) {
            self::assertSame(ManifestErrorCode::Invalid, $e->errorCode());

            return array_map(static fn($x): string => $x->code->value . ' ' . $x->key, $e->violations);
        }
        self::fail('Expected InvalidManifest.');
    }

    #[Test]
    public function minimalManifestIsAccepted(): void
    {
        $m = (new ManifestParser())->parse(self::json(), 'module.json');

        self::assertSame('acme/blog', $m->id->value);
        self::assertSame('acme', $m->id->vendor);
        self::assertSame('1.2.3', $m->version);
        self::assertSame(ModuleKind::Module, $m->kind);
        self::assertSame('Acme\\Blog\\BlogModule', $m->entrypoint);
        self::assertSame([], $m->requires);
    }

    #[Test]
    public function requiresAreAcceptedAndSorted(): void
    {
        $json = self::json(['requires' => ['charta/i18n' => '^0.1', 'charta/core' => '^0.1 || ^1.0', 'acme/x' => '>=1.0,<2']]);
        $m = (new ManifestParser(['charta/i18n']))->parse($json, 'module.json');

        self::assertSame(['acme/x' => '>=1.0,<2', 'charta/core' => '^0.1 || ^1.0', 'charta/i18n' => '^0.1'], $m->requires);
    }

    #[Test]
    public function emptyRequiresObjectMeansNone(): void
    {
        $m = (new ManifestParser())->parse('{"manifest":1,"id":"a/b","version":"1.0.0","kind":"module","entrypoint":"A","requires":{}}', 'module.json');

        self::assertSame([], $m->requires);
    }

    #[Test]
    public function prereleaseAndBuildVersionsAreAccepted(): void
    {
        $m = (new ManifestParser())->parse(self::json(['version' => '1.0.0-rc.1+build.5']), 'module.json');

        self::assertSame('1.0.0-rc.1+build.5', $m->version);
    }

    #[Test]
    public function parseFileReadsAFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'mf');
        self::assertIsString($path);
        file_put_contents($path, self::json());
        try {
            self::assertSame('acme/blog', (new ManifestParser())->parseFile($path, 'x')->id->value);
        } finally {
            unlink($path);
        }
    }

    #[Test]
    public function missingFileIsInvalidJsonViolation(): void
    {
        try {
            (new ManifestParser())->parseFile('/nonexistent/module.json', 'module.json');
            self::fail('Expected exception.');
        } catch (InvalidManifest $e) {
            self::assertSame(ManifestErrorCode::InvalidJson, $e->violations[0]->code);
            self::assertNotNull($e->getPrevious());
        }
    }

    #[Test]
    public function syntaxErrorAndDuplicateKeyAreWrapped(): void
    {
        self::assertSame(['kernel.manifest.invalid_json $'], $this->violations('{"manifest":'));
        self::assertSame(['kernel.manifest.invalid_json $'], $this->violations('{"manifest":1,"manifest":1}'));
    }

    #[Test]
    public function oversizedDocumentIsRejected(): void
    {
        $json = self::json(['entrypoint' => str_repeat('A', ManifestParser::MAX_BYTES)]);

        self::assertSame(['kernel.manifest.invalid_json $'], $this->violations($json));
    }

    #[Test]
    #[DataProvider('nonObjectRoots')]
    public function nonObjectRootIsRejected(string $json): void
    {
        self::assertSame(['kernel.manifest.not_an_object $'], $this->violations($json));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function nonObjectRoots(): iterable
    {
        yield 'empty array' => ['[]'];
        yield 'list' => ['[1]'];
        yield 'padded empty array' => [" \n[]"];
        yield 'string' => ['"x"'];
        yield 'number' => ['1'];
        yield 'null' => ['null'];
    }

    #[Test]
    public function emptyObjectReportsEveryMissingKey(): void
    {
        self::assertSame([
            'kernel.manifest.missing_key manifest',
            'kernel.manifest.missing_key id',
            'kernel.manifest.missing_key version',
            'kernel.manifest.missing_key kind',
            'kernel.manifest.missing_key entrypoint',
        ], $this->violations('{}'));
    }

    #[Test]
    public function unknownKeyIsRejected(): void
    {
        self::assertSame(['kernel.manifest.unknown_key extra'], $this->violations(self::json(['extra' => 1])));
    }

    /**
     * @param array<string, mixed> $override
     */
    #[Test]
    #[DataProvider('singleViolations')]
    public function eachViolationCode(array $override, string $expected): void
    {
        self::assertSame([$expected], $this->violations(self::json($override)));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, string}>
     */
    public static function singleViolations(): iterable
    {
        yield 'manifest type' => [['manifest' => '1'], 'kernel.manifest.invalid_type manifest'];
        yield 'manifest version 2' => [['manifest' => 2], 'kernel.manifest.unsupported_manifest_version manifest'];
        yield 'id type' => [['id' => 5], 'kernel.manifest.invalid_type id'];
        yield 'id uppercase' => [['id' => 'Acme/blog'], 'kernel.manifest.invalid_id id'];
        yield 'id no vendor' => [['id' => 'blog'], 'kernel.manifest.invalid_id id'];
        yield 'id trailing newline' => [['id' => "a/b\n"], 'kernel.manifest.invalid_id id'];
        yield 'id double dash' => [['id' => 'a--b/c'], 'kernel.manifest.invalid_id id'];
        yield 'id too long' => [['id' => str_repeat('a', 65) . '/b'], 'kernel.manifest.invalid_id id'];
        yield 'reserved vendor' => [['id' => 'charta/evil'], 'kernel.manifest.reserved_vendor id'];
        yield 'version type' => [['version' => 1], 'kernel.manifest.invalid_type version'];
        yield 'version four parts' => [['version' => '1.2.3.4'], 'kernel.manifest.invalid_version version'];
        yield 'version v prefix' => [['version' => 'v1.2.3'], 'kernel.manifest.invalid_version version'];
        yield 'version two parts' => [['version' => '1.2'], 'kernel.manifest.invalid_version version'];
        yield 'version leading zero' => [['version' => '01.2.3'], 'kernel.manifest.invalid_version version'];
        yield 'version huge' => [['version' => '99999999999999999999.0.0'], 'kernel.manifest.invalid_version version'];
        yield 'kind type' => [['kind' => 1], 'kernel.manifest.invalid_type kind'];
        yield 'kind plugin' => [['kind' => 'plugin'], 'kernel.manifest.kind_not_supported kind'];
        yield 'kind theme' => [['kind' => 'theme'], 'kernel.manifest.kind_not_supported kind'];
        yield 'kind custom' => [['kind' => 'custom'], 'kernel.manifest.kind_not_supported kind'];
        yield 'kind unknown' => [['kind' => 'foo'], 'kernel.manifest.kind_not_supported kind'];
        yield 'entrypoint type' => [['entrypoint' => []], 'kernel.manifest.invalid_type entrypoint'];
        yield 'entrypoint leading backslash' => [['entrypoint' => '\\A\\B'], 'kernel.manifest.invalid_entrypoint entrypoint'];
        yield 'entrypoint digit start' => [['entrypoint' => '1A'], 'kernel.manifest.invalid_entrypoint entrypoint'];
        yield 'entrypoint path' => [['entrypoint' => '../x.php'], 'kernel.manifest.invalid_entrypoint entrypoint'];
        yield 'entrypoint empty' => [['entrypoint' => ''], 'kernel.manifest.invalid_entrypoint entrypoint'];
        yield 'requires type' => [['requires' => 'x'], 'kernel.manifest.invalid_type requires'];
        yield 'requires bad id' => [['requires' => ['Bad' => '^1']], 'kernel.manifest.invalid_id requires.Bad'];
        yield 'requires list' => [['requires' => ['^1']], 'kernel.manifest.invalid_id requires.0'];
        yield 'requires constraint type' => [['requires' => ['a/b' => 1]], 'kernel.manifest.invalid_type requires.a/b'];
        yield 'requires bad constraint' => [['requires' => ['a/b' => 'not a constraint']], 'kernel.manifest.invalid_constraint requires.a/b'];
        yield 'requires empty constraint' => [['requires' => ['a/b' => '']], 'kernel.manifest.invalid_constraint requires.a/b'];
        yield 'self dependency' => [['requires' => ['acme/blog' => '^1']], 'kernel.manifest.self_dependency requires.acme/blog'];
    }

    #[Test]
    public function coreIdMayUseReservedVendor(): void
    {
        $m = (new ManifestParser(['charta/content']))->parse(self::json(['id' => 'charta/content']), 'module.json');

        self::assertSame('charta/content', $m->id->value);
    }

    #[Test]
    public function multipleViolationsAreCollectedWithoutValues(): void
    {
        $json = self::json(['version' => 'SECRET-1', 'kind' => 'plugin', 'x' => 1, 'requires' => ['a/b' => 'zzz']]);
        try {
            (new ManifestParser())->parse($json, 'module.json');
            self::fail('Expected exception.');
        } catch (InvalidManifest $e) {
            self::assertCount(4, $e->violations);
            self::assertSame('acme/blog', $e->moduleId);
            self::assertStringContainsString('acme/blog', $e->getMessage());
            self::assertStringNotContainsString('SECRET', $e->getMessage());
            self::assertStringNotContainsString('zzz', $e->getMessage());
        }
    }

    #[Test]
    public function longAndBinaryKeysAreSanitizedInTheMessage(): void
    {
        $key = "k\x01" . str_repeat('x', 500);
        try {
            (new ManifestParser())->parse(self::json([$key => 1]), 'module.json');
            self::fail('Expected exception.');
        } catch (InvalidManifest $e) {
            self::assertLessThan(300, strlen($e->getMessage()));
            self::assertDoesNotMatchRegularExpression('/[\x00-\x09\x0B-\x1F]/', $e->getMessage());
        }
    }

    #[Test]
    public function entrypointClassIsNeverAutoloaded(): void
    {
        $lookups = [];
        $probe = static function (string $class) use (&$lookups): void {
            $lookups[] = $class;
        };
        spl_autoload_register($probe, true, true);
        try {
            $m = (new ManifestParser())->parse(self::json(['entrypoint' => 'Nowhere\\Ghost\\GhostModule']), 'module.json');
            $this->violations(self::json(['entrypoint' => 'Nowhere\\Other\\Bad Name']));
        } finally {
            spl_autoload_unregister($probe);
        }

        self::assertSame('Nowhere\\Ghost\\GhostModule', $m->entrypoint);
        self::assertSame([], array_values(array_filter($lookups, static fn(string $c): bool => str_starts_with($c, 'Nowhere'))));
    }

    #[Test]
    public function moduleIdRejectsInvalidValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new ModuleId('nope');
    }
}
