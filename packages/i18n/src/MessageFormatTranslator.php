<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * {@see Translator} on `ext-intl` MessageFormatter.
 *
 * Walks the {@see LocaleChain}; the first catalog that holds the key wins and
 * the message is formatted with the rules of that locale. A key missing from
 * the whole chain, or a formatting failure, returns the key and calls the
 * reporter. Argument values never reach the reporter.
 *
 * @throws InvalidCatalog (from the repository) when a catalog file is invalid
 */
final class MessageFormatTranslator implements Translator
{
    public function __construct(
        private readonly CatalogRepository $catalogs,
        private readonly LocaleTag $defaultLocale,
        private readonly MissingMessageReporter $reporter = new NullMessageReporter(),
    ) {}

    public function translate(string $owner, string $key, array $args = [], ?LocaleTag $locale = null): string
    {
        return $this->resolve($owner, $key, $key, $args, $locale ?? $this->defaultLocale);
    }

    public function translateError(ErrorCode $code, array $args = [], ?LocaleTag $locale = null): string
    {
        return $this->resolve($code->owner(), MessageKey::forError($code), (string) $code->value, $args, $locale ?? $this->defaultLocale);
    }

    /**
     * @param array<string, scalar|\DateTimeInterface> $args
     */
    private function resolve(string $owner, string $key, string $fallback, array $args, LocaleTag $requested): string
    {
        foreach (LocaleChain::for($requested, $this->defaultLocale) as $locale) {
            $pattern = $this->catalogs->get($owner, $locale)->messages[$key] ?? null;
            if ($pattern === null) {
                continue;
            }
            $text = $this->format($locale, $pattern, $args);
            if ($text === null) {
                $this->reporter->report(I18nErrorCode::MessageFormatFailed, $owner, $key, $locale->value);

                return $fallback;
            }

            return $text;
        }
        $this->reporter->report(I18nErrorCode::MessageMissing, $owner, $key, $requested->value);

        return $fallback;
    }

    /**
     * @param array<string, scalar|\DateTimeInterface> $args
     */
    private function format(LocaleTag $locale, string $pattern, array $args): ?string
    {
        // A wrong argument type makes ext-intl raise a PHP warning. A composition
        // root may convert warnings to exceptions, so a scoped handler turns them
        // into a plain format failure and the outer handler never sees them.
        set_error_handler(static function (int $severity, string $message): never {
            throw new \ErrorException($message, 0, $severity);
        });
        try {
            // The constructor throws IntlException on a bad pattern; create() would return null.
            $formatter = new \MessageFormatter($locale->value, $pattern);
            $text = $formatter->format($args);
        } catch (\IntlException|\ValueError|\TypeError|\ErrorException) {
            return null;
        } finally {
            restore_error_handler();
        }

        return $text === false ? null : $text;
    }
}
