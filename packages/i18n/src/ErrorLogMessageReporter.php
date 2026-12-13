<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * {@see MissingMessageReporter} that writes one line per report to the PHP
 * error log (`error_log()`), because M0 has no logger.
 *
 * Line format: `charta.i18n <code> owner=<owner> key=<key> locale=<locale>`.
 * Only codes and catalog names are written, never argument values. Characters
 * outside `[A-Za-z0-9._:/@-]` become `?`, so a module cannot forge log lines.
 * Replace it with a logger adapter when logging exists.
 */
final class ErrorLogMessageReporter implements MissingMessageReporter
{
    private readonly \Closure $sink;

    /**
     * @param \Closure|null $sink `Closure(string): void`; default writes with `error_log()`
     */
    public function __construct(?\Closure $sink = null)
    {
        $this->sink = $sink ?? static function (string $line): void {
            error_log($line);
        };
    }

    public function report(I18nErrorCode $code, string $owner, ?string $key = null, ?string $locale = null): void
    {
        $line = 'charta.i18n ' . $code->value . ' owner=' . self::clean($owner);
        if ($key !== null) {
            $line .= ' key=' . self::clean($key);
        }
        if ($locale !== null) {
            $line .= ' locale=' . self::clean($locale);
        }
        ($this->sink)($line);
    }

    private static function clean(string $value): string
    {
        return substr((string) preg_replace('/[^A-Za-z0-9._:\/@-]/', '?', $value), 0, 200);
    }
}
