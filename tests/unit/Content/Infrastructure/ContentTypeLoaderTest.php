<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Infrastructure;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\ContentModule;
use ChartaVacua\Content\Document\TypeRegistry;
use ChartaVacua\Content\Domain\Type\ContentTypeDefinition;
use ChartaVacua\Content\Domain\Type\ContentTypeRegistry;
use ChartaVacua\Content\Domain\Type\FieldType;
use ChartaVacua\Content\Infrastructure\Type\ContentTypeLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContentTypeLoader::class)]
#[CoversClass(ContentTypeRegistry::class)]
final class ContentTypeLoaderTest extends TestCase
{
    private string $dir = '';

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/charta-types-' . bin2hex(random_bytes(6));
        mkdir($this->dir, 0700, true);
    }

    protected function tearDown(): void
    {
        $files = glob($this->dir . '/*');
        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }
        rmdir($this->dir);
    }

    private static function loader(): ContentTypeLoader
    {
        return new ContentTypeLoader(TypeRegistry::core(), ContentModule::OWNER, ContentModule::CORE_TYPE_PREFIX);
    }

    private function write(string $name, string $json): string
    {
        $path = $this->dir . '/' . $name;
        file_put_contents($path, $json);

        return $path;
    }

    /**
     * @param array<string, mixed> $override
     */
    private static function definition(array $override = []): string
    {
        $base = [
            'contentType' => 1,
            'id' => 'core/sample',
            'version' => 1,
            'label' => 'content.type.label.sample',
            'fields' => ['summary' => ['type' => 'text', 'required' => false, 'maxLength' => 500, 'label' => 'content.field.label.summary']],
            'document' => ['blocks' => ['core/paragraph']],
        ];

        return json_encode(array_replace($base, $override), JSON_THROW_ON_ERROR);
    }

    #[Test]
    public function loadsTheShippedCoreTypes(): void
    {
        $registry = self::loader()->loadDirectory(dirname(__DIR__, 4) . '/packages/content/content-types');

        self::assertSame(['core/article', 'core/page'], array_map(static fn(ContentTypeDefinition $t): string => $t->id, $registry->all()));
        $article = $registry->get('core/article');
        self::assertNotNull($article);
        self::assertSame('charta/content', $article->owner);
        self::assertSame(1, $article->version);
        self::assertSame('content.type.label.article', $article->label);
        self::assertSame(['core/paragraph', 'core/heading', 'core/list', 'core/quote', 'core/code'], $article->blocks);
        $summary = $article->field('summary');
        self::assertNotNull($summary);
        self::assertSame([FieldType::Text, false, 500], [$summary->type, $summary->required, $summary->maxLength]);
        self::assertNull($registry->get('core/missing'));
    }

    #[Test]
    public function loadsEveryFieldTypeAndAnEmptyFieldSet(): void
    {
        $label = 'content.field.label.x';
        $fields = [
            'a' => ['type' => 'text', 'label' => $label],
            'b' => ['type' => 'integer', 'required' => true, 'label' => $label],
            'c' => ['type' => 'boolean', 'label' => $label],
            'd' => ['type' => 'datetime', 'label' => $label],
            'e' => ['type' => 'reference', 'label' => $label],
        ];
        $path = $this->write('sample.json', self::definition(['fields' => $fields]));

        $type = self::loader()->load($path);

        self::assertSame(['a', 'b', 'c', 'd', 'e'], array_keys($type->fields));
        self::assertTrue($type->fields['b']->required);
        self::assertFalse($type->fields['a']->required);

        $empty = self::loader()->load($this->write('empty.json', self::definition(['id' => 'core/empty', 'fields' => new \stdClass()])));
        self::assertSame([], $empty->fields);
    }

    /**
     * @return iterable<string, array{string, string|null}>
     */
    public static function invalidFiles(): iterable
    {
        $good = ['contentType' => 1, 'id' => 'core/sample', 'version' => 1, 'label' => 'content.type.label.sample', 'fields' => new \stdClass(), 'document' => ['blocks' => ['core/paragraph']]];
        $field = static fn(array $f): array => ['fields' => ['f' => $f]];
        $ok = ['type' => 'text', 'label' => 'content.field.label.x'];
        $variant = static fn(array $over): string => json_encode(array_replace($good, $over), JSON_THROW_ON_ERROR);

        yield 'not json' => ['{not json', null];
        yield 'duplicate key' => ['{"contentType":1,"contentType":1}', null];
        yield 'not an object' => ['[]', ''];
        yield 'unknown top-level key' => [$variant(['extra' => 1]), ''];
        yield 'wrong format number' => [$variant(['contentType' => 2]), '/contentType'];
        yield 'missing id' => [json_encode(array_diff_key($good, ['id' => 1]), JSON_THROW_ON_ERROR), ''];
        yield 'id without prefix' => [$variant(['id' => 'sample']), '/id'];
        yield 'id uppercase' => [$variant(['id' => 'core/Sample']), '/id'];
        yield 'foreign prefix' => [$variant(['id' => 'acme/sample']), '/id'];
        yield 'id differs from the file name' => [$variant(['id' => 'core/other']), '/id'];
        yield 'version zero' => [$variant(['version' => 0]), '/version'];
        yield 'version as string' => [$variant(['version' => '1']), '/version'];
        yield 'label is not a key' => [$variant(['label' => 'Sample']), '/label'];
        yield 'label of another kind' => [$variant(['label' => 'content.type.info.sample']), '/label'];
        yield 'label of another owner' => [$variant(['label' => 'blog.type.label.sample']), '/label'];
        yield 'fields as a list' => [$variant(['fields' => []]), '/fields'];
        yield 'field name uppercase' => [$variant(['fields' => ['Bad' => $ok]]), '/fields'];
        yield 'field type unknown' => [$variant($field([...$ok, 'type' => 'float'])), '/fields/f/type'];
        yield 'field without label' => [$variant($field(['type' => 'text'])), '/fields/f'];
        yield 'field label of another owner' => [$variant($field([...$ok, 'label' => 'blog.field.label.x'])), '/fields/f/label'];
        yield 'field unknown key' => [$variant($field([...$ok, 'default' => 'x'])), '/fields/f'];
        yield 'required as string' => [$variant($field([...$ok, 'required' => 'yes'])), '/fields/f/required'];
        yield 'maxLength zero' => [$variant($field([...$ok, 'maxLength' => 0])), '/fields/f/maxLength'];
        yield 'maxLength too large' => [$variant($field([...$ok, 'maxLength' => 65536])), '/fields/f/maxLength'];
        yield 'maxLength on an integer' => [$variant($field(['type' => 'integer', 'label' => 'content.field.label.x', 'maxLength' => 5])), '/fields/f'];
        yield 'no blocks' => [$variant(['document' => ['blocks' => []]]), '/document/blocks'];
        yield 'duplicate block' => [$variant(['document' => ['blocks' => ['core/paragraph', 'core/paragraph']]]), '/document/blocks'];
        yield 'unknown block' => [$variant(['document' => ['blocks' => ['core/video']]]), '/document/blocks/0'];
        yield 'document unknown key' => [$variant(['document' => ['blocks' => ['core/paragraph'], 'x' => 1]]), '/document'];
    }

    #[Test]
    #[DataProvider('invalidFiles')]
    public function rejectsAnInvalidDefinitionWithItsFileAndPointer(string $json, ?string $pointer): void
    {
        $path = $this->write('sample.json', $json);

        try {
            self::loader()->load($path);
            self::fail('Expected ContentException.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::TypeInvalidDefinition, $e->contentCode);
            self::assertSame('sample.json', $e->context()['file']);
            if ($pointer !== null) {
                self::assertSame($pointer, $e->context()['pointer']);
            }
            self::assertStringNotContainsString($this->dir, $e->getMessage());
        }
    }

    #[Test]
    public function aMissingFileIsUnreadable(): void
    {
        try {
            self::loader()->load($this->dir . '/nope.json');
            self::fail('Expected ContentException.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::TypeUnreadable, $e->contentCode);
        }
    }

    #[Test]
    public function aMissingDirectoryGivesAnEmptyRegistry(): void
    {
        self::assertSame([], self::loader()->loadDirectory($this->dir . '/none')->all());
    }

    #[Test]
    public function oneBadFileStopsTheDirectoryLoad(): void
    {
        $this->write('sample.json', self::definition());
        $this->write('bad.json', '{}');

        $this->expectException(ContentException::class);

        self::loader()->loadDirectory($this->dir);
    }

    #[Test]
    public function aTypeIdIsRegisteredOnce(): void
    {
        $type = new ContentTypeDefinition('core/a', 'charta/content', 1, 'content.type.label.a', [], ['core/paragraph']);
        $registry = new ContentTypeRegistry();
        $registry->register($type);

        try {
            $registry->register($type);
            self::fail('Expected ContentException.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::TypeDuplicate, $e->contentCode);
        }
    }

    #[Test]
    public function aLargeFileIsRejected(): void
    {
        $path = $this->write('sample.json', '{"x":"' . str_repeat('a', 1_100_000) . '"}');

        $this->expectException(ContentException::class);

        self::loader()->load($path);
    }
}
