<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\I18n;

use ChartaVacua\I18n\CatalogRepository;
use ChartaVacua\I18n\CatalogSource;
use ChartaVacua\I18n\I18nErrorCode;
use ChartaVacua\I18n\InvalidCatalog;
use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\MessageFormatTranslator;
use ChartaVacua\I18n\MissingMessageReporter;
use ChartaVacua\I18n\NullMessageReporter;
use ChartaVacua\Kernel\Error\ErrorCode;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

enum BlogError: string implements ErrorCode
{
    case Bad = 'acme.blog.bad';
    case Unlisted = 'acme.blog.unlisted';

    public function owner(): string
    {
        return 'acme/blog';
    }
}

final class RecordingReporter implements MissingMessageReporter
{
    /** @var list<string> */
    public array $reports = [];

    public function report(I18nErrorCode $code, string $owner, ?string $key = null, ?string $locale = null): void
    {
        $this->reports[] = implode(' ', [$code->value, $owner, $key ?? '-', $locale ?? '-']);
    }
}

#[CoversClass(MessageFormatTranslator::class)]
#[CoversClass(CatalogRepository::class)]
#[CoversClass(NullMessageReporter::class)]
final class TranslatorTest extends TestCase
{
    private const string OWNER = 'acme/blog';

    private RecordingReporter $reporter;

    private function translator(string $dir = __DIR__ . '/../../fixtures/i18n/translator', string $default = 'en'): MessageFormatTranslator
    {
        $this->reporter = new RecordingReporter();
        $source = new class ($dir) implements CatalogSource {
            public function __construct(private readonly string $dir) {}

            public function catalogDirectories(): array
            {
                return ['acme/blog' => $this->dir];
            }
        };

        return new MessageFormatTranslator(new CatalogRepository($source), LocaleTag::fromString($default), $this->reporter);
    }

    /**
     * @return iterable<string, array{string, int, string}>
     */
    public static function plurals(): iterable
    {
        yield 'en one' => ['en', 1, '1 post'];
        yield 'en other' => ['en', 5, '5 posts'];
        yield 'en grouping' => ['en', 1234, '1,234 posts'];
        yield 'it one' => ['it', 1, '1 articolo'];
        yield 'it other' => ['it', 2, '2 articoli'];
        yield 'ar zero' => ['ar', 0, 'zero'];
        yield 'ar one' => ['ar', 1, 'one'];
        yield 'ar two' => ['ar', 2, 'two'];
        yield 'ar few' => ['ar', 3, 'few'];
        yield 'ar many' => ['ar', 11, 'many'];
        yield 'ar other' => ['ar', 100, 'other'];
        yield 'pl one' => ['pl', 1, 'one'];
        yield 'pl few' => ['pl', 2, 'few'];
        yield 'pl many' => ['pl', 5, 'many'];
        yield 'pl few for 22' => ['pl', 22, 'few'];
    }

    #[Test]
    #[DataProvider('plurals')]
    public function formatsPluralsWithTheRulesOfTheLocale(string $locale, int $count, string $expected): void
    {
        $text = $this->translator()->translate(self::OWNER, 'blog.ui.info.posts', ['count' => $count], LocaleTag::fromString($locale));

        self::assertSame($expected, $text);
        self::assertSame([], $this->reporter->reports);
    }

    #[Test]
    public function formatsNamedArgumentsAndDates(): void
    {
        $translator = $this->translator();

        self::assertSame('Hello Ada.', $translator->translate(self::OWNER, 'blog.ui.label.greeting', ['name' => 'Ada']));
        self::assertSame('Ciao Ada.', $translator->translate(self::OWNER, 'blog.ui.label.greeting', ['name' => 'Ada'], LocaleTag::fromString('it')));
        $when = new \DateTimeImmutable('2026-12-13T10:00:00+00:00');
        $text = $translator->translate(self::OWNER, 'blog.ui.label.published', ['when' => $when]);
        self::assertStringContainsString('2026', $text);
    }

    #[Test]
    public function usesTheDefaultLocaleWhenNoneIsRequested(): void
    {
        self::assertSame('Ciao Ada.', $this->translator(default: 'it')->translate(self::OWNER, 'blog.ui.label.greeting', ['name' => 'Ada']));
    }

    #[Test]
    public function fallsBackThroughTheChain(): void
    {
        $translator = $this->translator();
        $itIt = LocaleTag::fromString('it-IT');

        // it-IT has its own message.
        self::assertSame('Ciao Ada, da IT.', $translator->translate(self::OWNER, 'blog.ui.label.regional', ['name' => 'Ada'], $itIt));
        // Only `it` has it.
        self::assertSame('Solo italiano.', $translator->translate(self::OWNER, 'blog.ui.label.only_it', [], $itIt));
        // Only `en` has it.
        self::assertSame('English only.', $translator->translate(self::OWNER, 'blog.ui.label.only_en', [], $itIt));
        self::assertSame([], $this->reporter->reports);
    }

    #[Test]
    public function formatsWithTheLocaleThatProvidedTheMessage(): void
    {
        // `fr` has no catalog: the English message is used and formatted with English rules.
        self::assertSame('1,234 posts', $this->translator()->translate(self::OWNER, 'blog.ui.info.posts', ['count' => 1234], LocaleTag::fromString('fr')));
    }

    #[Test]
    public function aMissingKeyReturnsTheKeyAndReports(): void
    {
        $translator = $this->translator();

        self::assertSame('nope.nothing', $translator->translate(self::OWNER, 'nope.nothing', ['secret' => 'VALUE'], LocaleTag::fromString('it')));
        self::assertSame(['i18n.message.missing acme/blog nope.nothing it'], $this->reporter->reports);
        self::assertStringNotContainsString('VALUE', implode(' ', $this->reporter->reports));
    }

    #[Test]
    public function anUnknownOwnerReturnsTheKey(): void
    {
        self::assertSame('blog.ui.label.greeting', $this->translator()->translate('other/mod', 'blog.ui.label.greeting'));
    }

    #[Test]
    public function aWrongArgumentTypeNeverThrowsAndReturnsTheKey(): void
    {
        $translator = $this->translator();

        // A date argument given as a non-date string fails in ICU.
        $text = $translator->translate(self::OWNER, 'blog.ui.label.published', ['when' => 'not a date']);

        self::assertSame('blog.ui.label.published', $text);
        self::assertSame(['i18n.message.format_failed acme/blog blog.ui.label.published en'], $this->reporter->reports);
    }

    #[Test]
    public function aPhpWarningFromTheFormatterNeverEscapesEvenWithAThrowingErrorHandler(): void
    {
        $translator = $this->translator();
        // A composition root may turn warnings into exceptions.
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new \ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            $text = $translator->translate(self::OWNER, 'blog.ui.info.posts', ['count' => new \DateTimeImmutable('2026-12-13')]);
        } finally {
            restore_error_handler();
        }

        self::assertSame('blog.ui.info.posts', $text);
        self::assertSame(['i18n.message.format_failed acme/blog blog.ui.info.posts en'], $this->reporter->reports);
    }

    #[Test]
    public function theScopedErrorHandlerIsRestoredAfterTheFormatCall(): void
    {
        $seen = [];
        set_error_handler(static function (int $severity, string $message) use (&$seen): bool {
            $seen[] = $message;

            return true;
        });
        try {
            $this->translator()->translate(self::OWNER, 'blog.ui.info.posts', ['count' => new \DateTimeImmutable('2026-12-13')]);
            trigger_error('after', E_USER_WARNING);
        } finally {
            restore_error_handler();
        }

        // The warning inside the format call did not reach the outer handler; the later one did.
        self::assertSame(['after'], $seen);
    }

    #[Test]
    public function aMissingArgumentNeverThrows(): void
    {
        $text = $this->translator()->translate(self::OWNER, 'blog.ui.label.greeting', []);

        // ICU leaves an unbound named argument as written.
        self::assertSame('Hello {name}.', $text);
    }

    #[Test]
    public function translatesAnErrorCodeByItsOwner(): void
    {
        $translator = $this->translator();

        self::assertSame('Bad thing, Ada.', $translator->translateError(BlogError::Bad, ['name' => 'Ada']));
    }

    #[Test]
    public function aMissingErrorMessageReturnsTheCodeValue(): void
    {
        $translator = $this->translator();

        self::assertSame('acme.blog.unlisted', $translator->translateError(BlogError::Unlisted));
        self::assertSame(['i18n.message.missing acme/blog blog.acme.error.blog_unlisted en'], $this->reporter->reports);
    }

    #[Test]
    public function anInvalidCatalogFileFailsLoud(): void
    {
        $this->expectException(InvalidCatalog::class);

        $this->translator(__DIR__ . '/../../fixtures/i18n/broken')->translate(self::OWNER, 'blog.ui.label.greeting');
    }

    #[Test]
    public function aMissingLocaleFileIsAnEmptyCatalog(): void
    {
        self::assertSame('English only.', $this->translator()->translate(self::OWNER, 'blog.ui.label.only_en', [], LocaleTag::fromString('ja')));
    }
}
