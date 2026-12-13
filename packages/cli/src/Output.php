<?php

declare(strict_types=1);

namespace ChartaVacua\Cli;

use ChartaVacua\I18n\LocaleTag;
use ChartaVacua\I18n\Translator;
use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Plain-text, localized output on injected streams.
 *
 * Every string that comes from outside the catalogs (message arguments and raw
 * lines) loses its control characters, so a value read from a file cannot
 * inject terminal escape sequences. Newlines are removed from arguments too:
 * one message is one line.
 */
final class Output
{
    /**
     * @param resource $stdout
     * @param resource $stderr
     */
    public function __construct(
        private $stdout,
        private $stderr,
        private readonly Translator $translator,
        private readonly LocaleTag $locale,
    ) {}

    /**
     * Writes a translated message and a newline to stdout.
     *
     * @param array<string, scalar> $args
     */
    public function message(string $owner, string $key, array $args = []): void
    {
        $this->write($this->stdout, $this->text($owner, $key, $args));
    }

    /**
     * Returns the translated text with sanitized arguments, without writing it.
     *
     * @param array<string, scalar> $args
     */
    public function text(string $owner, string $key, array $args = []): string
    {
        return $this->translator->translate($owner, $key, self::sanitizeArguments($args), $this->locale);
    }

    /**
     * Writes one line of already composed text to stdout (sanitized).
     * Tabs stay, so a command can write columns; the parts must not contain a tab
     * themselves, because a tab inside a value would shift the columns.
     */
    public function line(string $text = ''): void
    {
        $this->write($this->stdout, self::sanitize($text, keepTab: true));
    }

    /**
     * Writes a translated message and a newline to stderr, for details that
     * belong to a failure (for example one line per validation violation).
     *
     * @param array<string, scalar> $args
     */
    public function errorMessage(string $owner, string $key, array $args = []): void
    {
        $this->write($this->stderr, $this->text($owner, $key, $args));
    }

    /**
     * Writes `<code>: <message>` to stderr. The code is never translated.
     *
     * @param array<string, scalar|null> $args null values are dropped
     */
    public function error(ErrorCode $code, array $args = []): void
    {
        $message = $this->translator->translateError($code, self::sanitizeArguments($args), $this->locale);
        $this->write($this->stderr, (string) $code->value . ': ' . $message);
    }

    /**
     * Removes control characters (C0, DEL, C1) and replaces non-ASCII bytes of invalid UTF-8.
     */
    public static function sanitize(string $value, bool $keepTab = false): string
    {
        $clean = preg_replace($keepTab ? '/[\x00-\x08\x0A-\x1F\x7F]|\xC2[\x80-\x9F]/' : '/[\x00-\x1F\x7F]|\xC2[\x80-\x9F]/', '', $value);
        if ($clean === null || preg_match('//u', $clean) !== 1) {
            // Invalid UTF-8: keep printable ASCII only.
            return (string) preg_replace('/[^\x20-\x7E]/', '?', $value);
        }

        return $clean;
    }

    /**
     * @param array<string, scalar|null> $args
     *
     * @return array<string, scalar>
     */
    private static function sanitizeArguments(array $args): array
    {
        $clean = [];
        foreach ($args as $name => $value) {
            if ($value !== null) {
                $clean[$name] = is_string($value) ? self::sanitize($value) : $value;
            }
        }

        return $clean;
    }

    /**
     * @param resource $stream
     */
    private function write($stream, string $text): void
    {
        fwrite($stream, $text . "\n");
    }
}
