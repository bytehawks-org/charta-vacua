<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Raised when a catalog file is rejected. It carries every violation found.
 *
 * The message holds the source name, the owner, the expected locale and
 * violation codes with key names. It never holds a pattern text. Key names
 * come from untrusted files, so they are cut and stripped of control bytes.
 */
final class InvalidCatalog extends KernelException
{
    private const int MAX_KEY_IN_MESSAGE = 80;

    /**
     * @param list<CatalogViolation> $violations at least one violation
     */
    public function __construct(
        public readonly array $violations,
        public readonly string $sourceName,
        public readonly string $owner,
        public readonly ?string $locale = null,
        ?\Throwable $previous = null,
    ) {
        $lines = [sprintf('Invalid catalog %s (owner %s, locale %s):', self::clean($sourceName), self::clean($owner), self::clean($locale ?? 'unknown'))];
        foreach ($violations as $violation) {
            $lines[] = sprintf('%s key=%s', $violation->code->value, self::clean($violation->key));
        }
        parent::__construct(
            I18nErrorCode::Invalid,
            implode("\n", $lines),
            ['violations' => count($violations)],
            $previous,
        );
    }

    private static function clean(string $text): string
    {
        $text = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '?';

        return strlen($text) > self::MAX_KEY_IN_MESSAGE ? substr($text, 0, self::MAX_KEY_IN_MESSAGE) . '...' : $text;
    }
}
