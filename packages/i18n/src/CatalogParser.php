<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

use ChartaVacua\Kernel\Json\InvalidJson;
use ChartaVacua\Kernel\Json\StrictJsonDecoder;

/**
 * Parses catalog files, format 1 (ADR-021 section 2):
 *
 *     {"catalog": 1, "locale": "it", "messages": {"key": "pattern"}}
 *
 * Strict JSON (no duplicate keys, no BOM, valid UTF-8, at most 1 MiB). Unknown
 * top-level keys are rejected. The locale must be a canonical {@see LocaleTag}
 * and equal the locale of the file name when the caller passes it. Each key
 * must be a {@see MessageKey}, each value a string that `\MessageFormatter`
 * compiles. An empty `messages` object is valid. The parser collects every
 * violation into one {@see InvalidCatalog}.
 *
 * Object-ness: the strict decoder returns arrays, so `{}` and `[]` look
 * equal. The parser decodes the (already validated) document a second time
 * to objects and checks the root and `messages` there.
 *
 * Not checked here: argument names and the `en` source rules; see
 * {@see CatalogSetValidator}.
 */
final class CatalogParser
{
    public const int MAX_BYTES = 1_048_576;

    private const array KEYS = ['catalog', 'locale', 'messages'];

    private readonly StrictJsonDecoder $decoder;

    public function __construct(?StrictJsonDecoder $decoder = null)
    {
        $this->decoder = $decoder ?? new StrictJsonDecoder(self::MAX_BYTES);
    }

    /**
     * @param string $owner module ID of the owner
     * @param string $sourceName diagnostic label (for example a relative path)
     * @param string|null $expectedLocale locale taken from the file name, or null to skip the check
     *
     * @throws \InvalidArgumentException when $owner is not a valid module ID
     * @throws InvalidCatalog with every violation found
     */
    public function parse(string $json, string $owner, string $sourceName, ?string $expectedLocale): Catalog
    {
        // Validates the owner early, before any file content is looked at.
        new Catalog($owner, LocaleTag::fromString('en'), []);

        try {
            $data = $this->decoder->decode($json, $sourceName);
            $objects = json_decode($json, false, 64);
        } catch (InvalidJson $e) {
            throw new InvalidCatalog([new CatalogViolation(I18nErrorCode::InvalidJson, '$')], $sourceName, $owner, $expectedLocale, $e);
        }
        if (!is_array($data) || !$objects instanceof \stdClass) {
            throw new InvalidCatalog([new CatalogViolation(I18nErrorCode::NotAnObject, '$')], $sourceName, $owner, $expectedLocale);
        }

        /** @var list<CatalogViolation> $v */
        $v = [];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                $v[] = new CatalogViolation(I18nErrorCode::UnknownKey, (string) $key);
            }
        }
        foreach (self::KEYS as $key) {
            if (!array_key_exists($key, $data)) {
                $v[] = new CatalogViolation(I18nErrorCode::MissingKey, $key);
            }
        }

        if (array_key_exists('catalog', $data)) {
            if (!is_int($data['catalog'])) {
                $v[] = new CatalogViolation(I18nErrorCode::InvalidType, 'catalog');
            } elseif ($data['catalog'] !== 1) {
                $v[] = new CatalogViolation(I18nErrorCode::UnsupportedVersion, 'catalog');
            }
        }

        $locale = $this->checkLocale($data, $expectedLocale, $v);
        $messages = $this->checkMessages($data, $objects, $v);

        if ($v !== [] || $locale === null || $messages === null) {
            throw new InvalidCatalog($v === [] ? [new CatalogViolation(I18nErrorCode::NotAnObject, '$')] : $v, $sourceName, $owner, $expectedLocale);
        }

        return new Catalog($owner, $locale, $messages);
    }

    /**
     * @throws \InvalidArgumentException when $owner is not a valid module ID
     * @throws InvalidCatalog when the file is unreadable or rejected
     */
    public function parseFile(string $path, string $owner, string $sourceName, ?string $expectedLocale): Catalog
    {
        $json = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, self::MAX_BYTES + 1) : false;
        if ($json === false) {
            try {
                $this->decoder->decodeFile($path);
            } catch (InvalidJson $e) {
                throw new InvalidCatalog([new CatalogViolation(I18nErrorCode::InvalidJson, '$')], $sourceName, $owner, $expectedLocale, $e);
            }
            throw new InvalidCatalog([new CatalogViolation(I18nErrorCode::InvalidJson, '$')], $sourceName, $owner, $expectedLocale);
        }

        return $this->parse($json, $owner, $sourceName, $expectedLocale);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<CatalogViolation> $v
     */
    private function checkLocale(array $data, ?string $expectedLocale, array &$v): ?LocaleTag
    {
        if (!array_key_exists('locale', $data)) {
            return null;
        }
        if (!is_string($data['locale'])) {
            $v[] = new CatalogViolation(I18nErrorCode::InvalidType, 'locale');

            return null;
        }
        $tag = LocaleTag::tryFrom($data['locale']);
        // The file must use the canonical case (ADR-021 section 2).
        if ($tag === null || $tag->value !== $data['locale']) {
            $v[] = new CatalogViolation(I18nErrorCode::InvalidLocale, 'locale');

            return null;
        }
        if ($expectedLocale !== null && $expectedLocale !== $tag->value) {
            $v[] = new CatalogViolation(I18nErrorCode::LocaleMismatch, 'locale');

            return null;
        }

        return $tag;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<CatalogViolation> $v
     *
     * @return array<array-key, string>|null
     */
    private function checkMessages(array $data, \stdClass $objects, array &$v): ?array
    {
        if (!array_key_exists('messages', $data)) {
            return null;
        }
        if (!is_array($data['messages']) || !($objects->messages ?? null) instanceof \stdClass) {
            $v[] = new CatalogViolation(I18nErrorCode::NotAnObject, 'messages');

            return null;
        }

        $ok = true;
        $messages = [];
        foreach ($data['messages'] as $key => $pattern) {
            $key = (string) $key;
            if (!MessageKey::isValid($key)) {
                $v[] = new CatalogViolation(I18nErrorCode::InvalidMessageKey, $key);
                $ok = false;
                continue;
            }
            if (!is_string($pattern)) {
                $v[] = new CatalogViolation(I18nErrorCode::InvalidType, $key);
                $ok = false;
                continue;
            }
            if (!self::compiles($pattern)) {
                $v[] = new CatalogViolation(I18nErrorCode::InvalidPattern, $key);
                $ok = false;
                continue;
            }
            $messages[$key] = $pattern;
        }

        return $ok ? $messages : null;
    }

    /**
     * Compiles a pattern. The constructor throws `\IntlException` on failure,
     * with or without `intl.use_exceptions`.
     */
    private static function compiles(string $pattern): bool
    {
        try {
            new \MessageFormatter('en', $pattern);

            return true;
        } catch (\IntlException) {
            return false;
        }
    }
}
