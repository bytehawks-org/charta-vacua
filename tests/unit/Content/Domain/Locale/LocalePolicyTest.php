<?php

declare(strict_types=1);

namespace ChartaVacua\Tests\Unit\Content\Domain\Locale;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Domain\Locale\ContentLocale;
use ChartaVacua\Content\Domain\Locale\FallbackResolver;
use ChartaVacua\Content\Domain\Locale\LocalePolicy;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

#[CoversClass(ContentLocale::class)]
#[CoversClass(LocalePolicy::class)]
#[CoversClass(FallbackResolver::class)]
final class LocalePolicyTest extends TestCase
{
    private static function l(string $tag): ContentLocale
    {
        return ContentLocale::fromString($tag);
    }

    /**
     * @param list<string> $tags
     *
     * @return list<ContentLocale>
     */
    private static function many(array $tags): array
    {
        return array_map(self::l(...), $tags);
    }

    private static function policy(): LocalePolicy
    {
        return new LocalePolicy(
            self::many(['en', 'it', 'it-CH', 'de']),
            self::l('en'),
            ['it-CH' => self::many(['it', 'en']), 'it' => self::many(['en'])],
        );
    }

    #[Test]
    public function aLocaleIsInCanonicalCase(): void
    {
        self::assertSame('it-CH', self::l('IT-ch')->value);
        self::assertNull(ContentLocale::tryFrom('not a tag'));
        self::assertNull(ContentLocale::tryFrom(''));
        self::assertTrue(self::l('it-ch')->equals(self::l('it-CH')));
    }

    #[Test]
    public function anInvalidLocaleIsAContentException(): void
    {
        try {
            ContentLocale::fromString('en_US');
            self::fail('Expected ContentException.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::LocaleInvalid, $e->contentCode);
        }
    }

    #[Test]
    public function allowsOnlyTheConfiguredLocales(): void
    {
        $policy = self::policy();

        self::assertTrue($policy->isAllowed(self::l('it-ch')));
        self::assertFalse($policy->isAllowed(self::l('fr')));
        $this->expectException(ContentException::class);
        $policy->assertAllowed(self::l('fr'));
    }

    #[Test]
    public function aNotAllowedLocaleCarriesTheStableCode(): void
    {
        try {
            self::policy()->assertAllowed(self::l('fr'));
            self::fail('Expected ContentException.');
        } catch (ContentException $e) {
            self::assertSame(ContentErrorCode::LocaleNotAllowed, $e->contentCode);
        }
    }

    #[Test]
    public function theChainIsTheLocaleThenItsExplicitFallback(): void
    {
        $policy = self::policy();

        self::assertSame(['it-CH', 'it', 'en'], array_map('strval', $policy->chain(self::l('it-CH'))));
        self::assertSame(['de'], array_map('strval', $policy->chain(self::l('de'))));
    }

    /**
     * @return iterable<string, array{list<string>, string, array<string, list<string>>}>
     */
    public static function brokenPolicies(): iterable
    {
        yield 'no locale' => [[], 'en', []];
        yield 'duplicate locale' => [['en', 'en'], 'en', []];
        yield 'default not configured' => [['en'], 'it', []];
        yield 'fallback source not configured' => [['en'], 'en', ['it' => ['en']]];
        yield 'fallback target not configured' => [['en', 'it'], 'en', ['it' => ['de']]];
        yield 'fallback to itself' => [['en', 'it'], 'en', ['it' => ['it']]];
        yield 'duplicate target' => [['en', 'it', 'de'], 'en', ['it' => ['de', 'de']]];
        yield 'empty chain' => [['en', 'it'], 'en', ['it' => []]];
    }

    /**
     * @param list<string> $locales
     * @param array<string, list<string>> $fallback
     */
    #[Test]
    #[\PHPUnit\Framework\Attributes\DataProvider('brokenPolicies')]
    public function rejectsABrokenPolicy(array $locales, string $default, array $fallback): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new LocalePolicy(self::many($locales), self::l($default), array_map(self::many(...), $fallback));
    }

    #[Test]
    public function resolvesTheRequestedLocaleWhenItExists(): void
    {
        $resolver = new FallbackResolver(self::policy());

        $found = $resolver->resolve(self::l('it-CH'), self::many(['en', 'it-CH', 'it']));

        self::assertSame('it-CH', $found?->value);
    }

    #[Test]
    public function followsTheChainInOrder(): void
    {
        $resolver = new FallbackResolver(self::policy());

        self::assertSame('it', $resolver->resolve(self::l('it-CH'), self::many(['en', 'it']))?->value);
        self::assertSame('en', $resolver->resolve(self::l('it-CH'), self::many(['en', 'de']))?->value);
    }

    #[Test]
    public function returnsNullWhenNoLocaleOfTheChainExists(): void
    {
        $resolver = new FallbackResolver(self::policy());

        self::assertNull($resolver->resolve(self::l('it-CH'), self::many(['de'])));
        self::assertNull($resolver->resolve(self::l('de'), self::many(['en', 'it'])), 'No rule for de: no implicit fallback to the default locale.');
        self::assertNull($resolver->resolve(self::l('en'), []));
    }

    #[Test]
    public function theChainIsNotTransitive(): void
    {
        $policy = new LocalePolicy(
            self::many(['en', 'it', 'it-CH']),
            self::l('en'),
            ['it-CH' => self::many(['it']), 'it' => self::many(['en'])],
        );

        self::assertNull((new FallbackResolver($policy))->resolve(self::l('it-CH'), self::many(['en'])));
    }

    #[Test]
    public function aRequestedLocaleThatIsNotConfiguredIsAnError(): void
    {
        $this->expectException(ContentException::class);

        (new FallbackResolver(self::policy()))->resolve(self::l('fr'), self::many(['en']));
    }
}
