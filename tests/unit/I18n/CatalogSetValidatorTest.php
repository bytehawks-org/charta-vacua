<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\Catalog;
use ChartaVacua\I18n\CatalogIssue;
use ChartaVacua\I18n\CatalogParser;
use ChartaVacua\I18n\CatalogSetValidator;
use ChartaVacua\I18n\LocaleTag;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(CatalogSetValidator::class)]
#[CoversClass(CatalogIssue::class)]
final class CatalogSetValidatorTest extends TestCase
{
    /**
     * @param array<string, string> $messages
     */
    private static function catalog(string $locale, array $messages, string $owner = 'acme/blog'): Catalog
    {
        return new Catalog($owner, LocaleTag::fromString($locale), $messages);
    }

    /**
     * @param array<string, list<Catalog>> $set
     *
     * @return list<string>
     */
    private function issues(array $set): array
    {
        return array_map(
            static fn(CatalogIssue $i): string => implode(' ', [$i->code->value, $i->owner, $i->locale, $i->key ?? '-']),
            (new CatalogSetValidator())->validate($set),
        );
    }

    #[Test]
    public function acceptsAConsistentSet(): void
    {
        $set = ['acme/blog' => [
            self::catalog('en', ['blog.ui.label.a' => 'Hello {name}', 'blog.ui.info.n' => '{c, plural, one {# post by {name}} other {# posts by {name}}}', 'blog.ui.label.only_en' => 'x']),
            self::catalog('it', ['blog.ui.label.a' => 'Ciao {name}', 'blog.ui.info.n' => '{c, plural, one {# articolo di {name}} other {# articoli di {name}}}']),
            self::catalog('pt-BR', []),
        ]];

        self::assertSame([], $this->issues($set));
        self::assertSame([], $this->issues([]));
    }

    #[Test]
    public function reportsKeysThatDoNotStartWithTheModuleOfTheOwner(): void
    {
        $set = ['acme/blog' => [
            self::catalog('en', ['blog.ui.label.a' => 'x', 'shop.ui.label.b' => 'y']),
            self::catalog('it', ['shop.ui.label.b' => 'z']),
        ]];

        self::assertSame([
            'i18n.catalog.key_owner_mismatch acme/blog en shop.ui.label.b',
            'i18n.catalog.key_owner_mismatch acme/blog it shop.ui.label.b',
        ], $this->issues($set));
    }

    #[Test]
    public function reportsMissingSource(): void
    {
        self::assertSame(
            ['i18n.catalog.source_missing acme/blog en -'],
            $this->issues(['acme/blog' => [self::catalog('it', ['blog.ui.label.a' => 'x'])]]),
        );
        self::assertSame(
            ['i18n.catalog.source_missing acme/blog en -'],
            $this->issues(['acme/blog' => []]),
        );
    }

    #[Test]
    public function reportsExtraKey(): void
    {
        $set = ['acme/blog' => [self::catalog('en', ['blog.ui.label.a' => 'x']), self::catalog('it', ['blog.ui.label.a' => 'x', 'blog.ui.label.b' => 'y'])]];

        self::assertSame(['i18n.catalog.extra_key acme/blog it blog.ui.label.b'], $this->issues($set));
    }

    #[Test]
    public function reportsPlaceholderMismatch(): void
    {
        $set = ['acme/blog' => [
            self::catalog('en', ['blog.ui.label.missing' => 'Hi {a} {b}', 'blog.ui.label.extra' => 'Hi {a}', 'blog.ui.label.renamed' => '{a}', 'blog.ui.info.plural' => '{n, plural, other {{a}}}']),
            self::catalog('it', ['blog.ui.label.missing' => 'Ciao {a}', 'blog.ui.label.extra' => 'Ciao {a} {b}', 'blog.ui.label.renamed' => '{x}', 'blog.ui.info.plural' => '{n, plural, other {{a}}}']),
        ]];

        self::assertSame([
            'i18n.catalog.placeholder_mismatch acme/blog it blog.ui.label.missing',
            'i18n.catalog.placeholder_mismatch acme/blog it blog.ui.label.extra',
            'i18n.catalog.placeholder_mismatch acme/blog it blog.ui.label.renamed',
        ], $this->issues($set));
    }

    #[Test]
    public function reportsPositionalArguments(): void
    {
        $set = ['acme/blog' => [
            self::catalog('en', ['blog.ui.label.a' => 'Hi {0}', 'blog.ui.label.b' => 'Hi {x}']),
            self::catalog('it', ['blog.ui.label.a' => 'Ciao {0}', 'blog.ui.label.b' => 'Ciao {1}']),
        ]];

        self::assertSame([
            'i18n.catalog.positional_argument acme/blog en blog.ui.label.a',
            'i18n.catalog.positional_argument acme/blog it blog.ui.label.a',
            'i18n.catalog.positional_argument acme/blog it blog.ui.label.b',
            'i18n.catalog.placeholder_mismatch acme/blog it blog.ui.label.b',
        ], $this->issues($set));
    }

    #[Test]
    public function reportsDuplicateLocale(): void
    {
        $set = ['acme/blog' => [self::catalog('en', ['blog.ui.label.a' => 'x']), self::catalog('it', []), self::catalog('it', ['blog.ui.label.b' => 'y'])]];

        self::assertSame(['i18n.catalog.duplicate_locale acme/blog it -'], $this->issues($set));
    }

    #[Test]
    public function reportsUnscannablePatterns(): void
    {
        $set = ['acme/blog' => [
            self::catalog('en', ['blog.ui.label.a' => '{broken', 'blog.ui.label.b' => '{x}']),
            self::catalog('it', ['blog.ui.label.a' => 'ok', 'blog.ui.label.b' => '{y, choice, 0#z}']),
        ]];

        self::assertSame([
            'i18n.catalog.invalid_pattern acme/blog en blog.ui.label.a',
            'i18n.catalog.invalid_pattern acme/blog it blog.ui.label.b',
        ], $this->issues($set));
    }

    #[Test]
    public function checksOwnersIndependently(): void
    {
        $set = [
            'acme/blog' => [self::catalog('en', ['blog.ui.label.a' => 'x'])],
            'acme/shop' => [self::catalog('it', ['blog.ui.label.a' => 'x'], 'acme/shop')],
        ];

        self::assertSame(['i18n.catalog.source_missing acme/shop en -'], $this->issues($set));
    }

    #[Test]
    public function validatesTheFixtureSet(): void
    {
        $parser = new CatalogParser();
        $catalogs = [];
        foreach (['en', 'it'] as $locale) {
            $catalogs[] = $parser->parseFile(__DIR__ . "/../../fixtures/i18n/valid/{$locale}.json", 'charta/core', "{$locale}.json", $locale);
        }

        self::assertSame([], $this->issues(['charta/core' => $catalogs]));
    }

    #[Test]
    public function reportsACatalogWhoseOwnerDiffersFromItsGroup(): void
    {
        $set = ['acme/blog' => [
            self::catalog('en', ['blog.ui.label.a' => 'x']),
            self::catalog('it', ['blog.ui.label.a' => 'y'], 'acme/other'),
        ]];

        self::assertSame(['i18n.catalog.owner_mismatch acme/blog it -'], $this->issues($set));
    }
}
