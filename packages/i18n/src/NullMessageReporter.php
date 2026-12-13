<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/** Default reporter: drops every report. */
final class NullMessageReporter implements MissingMessageReporter
{
    public function report(I18nErrorCode $code, string $owner, ?string $key = null, ?string $locale = null): void {}
}
