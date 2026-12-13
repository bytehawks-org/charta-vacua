<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * Checks the catalogs of all owners against the `en` source (ADR-021 section 3).
 *
 * Per owner: no locale twice (`duplicate_locale`); `en` present
 * (`source_missing`); every other locale uses only keys of `en`
 * (`extra_key`) and, for each shared key, exactly the same argument names
 * (`placeholder_mismatch`); no numbered argument in any pattern
 * (`positional_argument`); every pattern scans (`invalid_pattern`, from
 * {@see IcuArguments}); the first key segment is the module of the owner
 * (`key_owner_mismatch`).
 *
 * Design: the validator returns the list of all issues instead of throwing,
 * so a caller (the repository-wide PHPUnit check, a CLI command) can report
 * everything at once. An empty list means valid. The order follows the input:
 * owners, catalogs, then message keys. Issues never carry pattern text.
 */
final class CatalogSetValidator
{
    private const string SOURCE_LOCALE = 'en';

    /**
     * @param array<string, list<Catalog>> $catalogsByOwner module ID to its catalogs; the array key is the owner of record
     *
     * @return list<CatalogIssue>
     */
    public function validate(array $catalogsByOwner): array
    {
        $issues = [];
        foreach ($catalogsByOwner as $owner => $catalogs) {
            $byLocale = [];
            foreach ($catalogs as $catalog) {
                $locale = $catalog->locale->value;
                if ($catalog->owner !== $owner) {
                    $issues[] = new CatalogIssue(I18nErrorCode::OwnerMismatch, $owner, $locale);
                    continue;
                }
                if (isset($byLocale[$locale])) {
                    $issues[] = new CatalogIssue(I18nErrorCode::DuplicateLocale, $owner, $locale);
                    continue;
                }
                $byLocale[$locale] = $catalog;
            }

            $source = $byLocale[self::SOURCE_LOCALE] ?? null;
            if ($source === null) {
                $issues[] = new CatalogIssue(I18nErrorCode::SourceMissing, $owner, self::SOURCE_LOCALE);
            }

            /** @var array<string, list<string>|null> $sourceNames null when the source pattern is malformed */
            $sourceNames = [];
            if ($source !== null) {
                foreach ($source->messages as $key => $pattern) {
                    $key = (string) $key;
                    if (!$this->hasOwnerModule($key, $owner)) {
                        $issues[] = new CatalogIssue(I18nErrorCode::KeyOwnerMismatch, $owner, self::SOURCE_LOCALE, $key);
                    }
                    $sourceNames[$key] = $this->namesOf($pattern, $owner, self::SOURCE_LOCALE, $key, $issues);
                }
            }

            foreach ($byLocale as $locale => $catalog) {
                if ($locale === self::SOURCE_LOCALE || $source === null) {
                    continue;
                }
                foreach ($catalog->messages as $key => $pattern) {
                    $key = (string) $key;
                    if (!$this->hasOwnerModule($key, $owner)) {
                        $issues[] = new CatalogIssue(I18nErrorCode::KeyOwnerMismatch, $owner, $locale, $key);
                    }
                    if (!array_key_exists($key, $sourceNames)) {
                        $issues[] = new CatalogIssue(I18nErrorCode::ExtraKey, $owner, $locale, $key);
                        continue;
                    }
                    $names = $this->namesOf($pattern, $owner, $locale, $key, $issues);
                    if ($names !== null && $sourceNames[$key] !== null && $names !== $sourceNames[$key]) {
                        $issues[] = new CatalogIssue(I18nErrorCode::PlaceholderMismatch, $owner, $locale, $key);
                    }
                }
            }
        }

        return $issues;
    }

    /**
     * True when the first segment of the key is the module segment of the owner (ADR-021 revision 2).
     */
    private function hasOwnerModule(string $key, string $owner): bool
    {
        $segments = explode('.', $key, 2);

        return $segments[0] === MessageKey::moduleSegment($owner);
    }

    /**
     * @param list<CatalogIssue> $issues
     *
     * @return list<string>|null argument names, or null when the pattern does not scan
     */
    private function namesOf(string $pattern, string $owner, string $locale, string $key, array &$issues): ?array
    {
        try {
            $names = IcuArguments::names($pattern);
        } catch (MalformedIcuPattern) {
            $issues[] = new CatalogIssue(I18nErrorCode::InvalidPattern, $owner, $locale, $key);

            return null;
        }
        foreach ($names as $name) {
            if (preg_match('/\A[0-9]+\z/D', $name) === 1) {
                $issues[] = new CatalogIssue(I18nErrorCode::PositionalArgument, $owner, $locale, $key);
                break;
            }
        }

        return $names;
    }
}
