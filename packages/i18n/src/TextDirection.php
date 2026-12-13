<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * Text direction of a locale (ADR-021 section 4).
 *
 * An explicit script subtag wins (`az-Arab` is Rtl, `sd-Deva` is Ltr). Without
 * a script, the language decides through a documented list of languages that
 * are written right to left in their usual script. The list is a deliberate
 * subset: a language that is written in both directions without a clear
 * default (for example `ks`) is Ltr unless the tag carries a script.
 */
enum TextDirection: string
{
    case Ltr = 'ltr';
    case Rtl = 'rtl';

    /** Scripts written right to left (ISO 15924). */
    public const array RTL_SCRIPTS = ['Arab', 'Hebr', 'Thaa', 'Syrc', 'Nkoo', 'Adlm', 'Rohg'];

    /** Languages that are right to left when the tag has no script. */
    public const array RTL_LANGUAGES = ['ar', 'he', 'fa', 'ur', 'ps', 'yi', 'dv', 'ckb', 'sd', 'ug', 'syr'];

    public static function forLocale(LocaleTag $locale): self
    {
        if ($locale->script !== null) {
            return in_array($locale->script, self::RTL_SCRIPTS, true) ? self::Rtl : self::Ltr;
        }

        return in_array($locale->language, self::RTL_LANGUAGES, true) ? self::Rtl : self::Ltr;
    }
}
