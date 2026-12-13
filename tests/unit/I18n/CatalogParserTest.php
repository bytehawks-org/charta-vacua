<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\Catalog;
use ChartaVacua\I18n\CatalogParser;
use ChartaVacua\I18n\CatalogViolation;
use ChartaVacua\I18n\I18nErrorCode;
use ChartaVacua\I18n\InvalidCatalog;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CatalogParser::class)]
#[CoversClass(Catalog::class)]
#[CoversClass(InvalidCatalog::class)]
#[CoversClass(CatalogViolation::class)]
final class CatalogParserTest extends TestCase
{
    private const string OWNER = 'acme/blog';

    private CatalogParser $parser;

    protected function setUp(): void
    {
        $this->parser = new CatalogParser();
    }

    /**
     * @return list<string> violation codes with keys, as `code key`
     */
    private function violations(string $json, ?string $expected = 'it'): array
    {
        try {
            $this->parser->parse($json, self::OWNER, 'locales/it.json', $expected);
        } catch (InvalidCatalog $e) {
            return array_map(static fn(CatalogViolation $v): string => $v->code->value . ' ' . $v->key, $e->violations);
        }
        self::fail('Expected InvalidCatalog.');
    }

    #[Test]
    public function parsesAValidCatalog(): void
    {
        $catalog = $this->parser->parse(
            '{"catalog":1,"locale":"it","messages":{"blog.ui.label.not_found":"Risorsa non trovata.","blog.ui.info.n":"{count, plural, one {# voce} other {# voci}}"}}',
            self::OWNER,
            'it.json',
            'it',
        );

        self::assertSame(self::OWNER, $catalog->owner);
        self::assertSame('it', $catalog->locale->value);
        self::assertSame('Risorsa non trovata.', $catalog->messages['blog.ui.label.not_found']);
        self::assertCount(2, $catalog->messages);
    }

    #[Test]
    public function acceptsEmptyMessagesAndNoExpectedLocale(): void
    {
        $catalog = $this->parser->parse('{"catalog":1,"locale":"pt-BR","messages":{}}', self::OWNER, 'x', null);

        self::assertSame('pt-BR', $catalog->locale->value);
        self::assertSame([], $catalog->messages);
    }

    #[Test]
    public function parsesAFile(): void
    {
        $catalog = $this->parser->parseFile(__DIR__ . '/../../fixtures/i18n/valid/en.json', 'charta/core', 'en.json', 'en');

        self::assertSame('en', $catalog->locale->value);
        self::assertArrayHasKey('core.ui.label.greeting', $catalog->messages);
    }

    #[Test]
    public function reportsAMissingFile(): void
    {
        $this->expectException(InvalidCatalog::class);
        $this->parser->parseFile(__DIR__ . '/missing.json', self::OWNER, 'missing.json', 'en');
    }

    #[Test]
    public function rejectsAnInvalidOwner(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->parser->parse('{}', 'Bad Owner', 'x', null);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function singleViolations(): iterable
    {
        yield 'syntax' => ['{', 'i18n.catalog.invalid_json $'];
        yield 'duplicate key' => ['{"catalog":1,"locale":"it","messages":{"blog.ui.label.a":"x","blog.ui.label.a":"y"}}', 'i18n.catalog.invalid_json $'];
        yield 'bom' => ["\xEF\xBB\xBF" . '{"catalog":1,"locale":"it","messages":{}}', 'i18n.catalog.invalid_json $'];
        yield 'invalid utf8' => ["{\"catalog\":1,\"locale\":\"it\",\"messages\":{\"blog.ui.label.a\":\"\xFF\"}}", 'i18n.catalog.invalid_json $'];
        yield 'list root' => ['[]', 'i18n.catalog.not_an_object $'];
        yield 'scalar root' => ['"x"', 'i18n.catalog.not_an_object $'];
        yield 'unknown key' => ['{"catalog":1,"locale":"it","messages":{},"extra":1}', 'i18n.catalog.unknown_key extra'];
        yield 'missing catalog' => ['{"locale":"it","messages":{}}', 'i18n.catalog.missing_key catalog'];
        yield 'missing locale' => ['{"catalog":1,"messages":{}}', 'i18n.catalog.missing_key locale'];
        yield 'missing messages' => ['{"catalog":1,"locale":"it"}', 'i18n.catalog.missing_key messages'];
        yield 'catalog type' => ['{"catalog":"1","locale":"it","messages":{}}', 'i18n.catalog.invalid_type catalog'];
        yield 'unsupported version' => ['{"catalog":2,"locale":"it","messages":{}}', 'i18n.catalog.unsupported_version catalog'];
        yield 'locale type' => ['{"catalog":1,"locale":5,"messages":{}}', 'i18n.catalog.invalid_type locale'];
        yield 'invalid locale' => ['{"catalog":1,"locale":"it_IT","messages":{}}', 'i18n.catalog.invalid_locale locale'];
        yield 'non canonical locale' => ['{"catalog":1,"locale":"IT","messages":{}}', 'i18n.catalog.invalid_locale locale'];
        yield 'locale mismatch' => ['{"catalog":1,"locale":"fr","messages":{}}', 'i18n.catalog.locale_mismatch locale'];
        yield 'messages list' => ['{"catalog":1,"locale":"it","messages":["a"]}', 'i18n.catalog.not_an_object messages'];
        yield 'messages empty list' => ['{"catalog":1,"locale":"it","messages":[]}', 'i18n.catalog.not_an_object messages'];
        yield 'messages scalar' => ['{"catalog":1,"locale":"it","messages":"x"}', 'i18n.catalog.not_an_object messages'];
        yield 'invalid key' => ['{"catalog":1,"locale":"it","messages":{"Bad.Key":"x"}}', 'i18n.catalog.invalid_message_key Bad.Key'];
        yield 'empty key' => ['{"catalog":1,"locale":"it","messages":{"":"x"}}', 'i18n.catalog.invalid_message_key '];
        yield 'nested messages' => ['{"catalog":1,"locale":"it","messages":{"blog.ui.label.a":{"blog.ui.label.b":"x"}}}', 'i18n.catalog.invalid_type blog.ui.label.a'];
        yield 'value type' => ['{"catalog":1,"locale":"it","messages":{"blog.ui.label.a":5}}', 'i18n.catalog.invalid_type blog.ui.label.a'];
        yield 'invalid pattern' => ['{"catalog":1,"locale":"it","messages":{"blog.ui.label.a":"{unclosed"}}', 'i18n.catalog.invalid_pattern blog.ui.label.a'];
        yield 'plural without other' => ['{"catalog":1,"locale":"it","messages":{"blog.ui.label.a":"{n, plural, one {x}}"}}', 'i18n.catalog.invalid_pattern blog.ui.label.a'];
    }

    #[Test]
    #[DataProvider('singleViolations')]
    public function reportsViolation(string $json, string $expected): void
    {
        self::assertSame([$expected], $this->violations($json));
    }

    #[Test]
    public function collectsEveryViolation(): void
    {
        $violations = $this->violations('{"catalog":3,"locale":"xx_YY","messages":{"Bad":"x","blog.ui.label.ok":"{u","blog.ui.info.n":1},"extra":true}');

        self::assertSame([
            'i18n.catalog.unknown_key extra',
            'i18n.catalog.unsupported_version catalog',
            'i18n.catalog.invalid_locale locale',
            'i18n.catalog.invalid_message_key Bad',
            'i18n.catalog.invalid_pattern blog.ui.label.ok',
            'i18n.catalog.invalid_type blog.ui.info.n',
        ], $violations);
    }

    #[Test]
    public function rejectsTooLargeInput(): void
    {
        $json = '{"catalog":1,"locale":"it","messages":{"blog.ui.label.a":"' . str_repeat('x', CatalogParser::MAX_BYTES) . '"}}';

        self::assertSame(['i18n.catalog.invalid_json $'], $this->violations($json));
    }

    #[Test]
    public function messageHasNoPatternText(): void
    {
        try {
            $this->parser->parse('{"catalog":1,"locale":"it","messages":{"blog.ui.label.k":"SECRET {oops"}}', self::OWNER, "a\nb.json", 'it');
            self::fail('Expected InvalidCatalog.');
        } catch (InvalidCatalog $e) {
            self::assertStringNotContainsString('SECRET', $e->getMessage());
            self::assertStringContainsString('acme/blog', $e->getMessage());
            self::assertStringContainsString('a?b.json', $e->getMessage());
            self::assertSame(I18nErrorCode::Invalid, $e->errorCode());
            self::assertSame(['violations' => 1], $e->context());
        }
    }

    #[Test]
    public function failsWithoutWarningsWhenIntlThrows(): void
    {
        $previous = ini_set('intl.use_exceptions', '1');
        try {
            self::assertSame(['i18n.catalog.invalid_pattern blog.ui.label.a'], $this->violations('{"catalog":1,"locale":"it","messages":{"blog.ui.label.a":"{x"}}'));
        } finally {
            ini_set('intl.use_exceptions', $previous === false ? '0' : $previous);
        }
    }
}
