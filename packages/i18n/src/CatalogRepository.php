<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

/**
 * Loads `<dir>/<locale>.json` lazily, once per (owner, locale).
 *
 * The cache lives as long as the object. Catalogs are immutable files that
 * change only on deploy, so a long-lived process needs no invalidation.
 *
 * A missing file, or an owner without a directory, gives an empty catalog (a
 * locale may be absent: the chain falls back). A file that exists but is
 * invalid is a deployment error: {@see InvalidCatalog} is thrown (fail loud).
 * The repository lint test keeps this from happening in the repository.
 */
final class CatalogRepository
{
    /** @var array<string, string>|null */
    private ?array $directories = null;
    /** @var array<string, Catalog> */
    private array $cache = [];

    public function __construct(
        private readonly CatalogSource $source,
        private readonly CatalogParser $parser = new CatalogParser(),
    ) {}

    /**
     * @throws InvalidCatalog when the file exists and is invalid
     */
    public function get(string $owner, LocaleTag $locale): Catalog
    {
        $cacheKey = $owner . '|' . $locale->value;
        if (isset($this->cache[$cacheKey])) {
            return $this->cache[$cacheKey];
        }

        $this->directories ??= $this->source->catalogDirectories();
        $dir = $this->directories[$owner] ?? null;
        $path = $dir === null ? null : $dir . '/' . $locale->value . '.json';
        if ($path === null || !is_file($path)) {
            return $this->cache[$cacheKey] = new Catalog($owner, $locale, []);
        }

        return $this->cache[$cacheKey] = $this->parser->parseFile($path, $owner, $owner . '/' . $locale->value . '.json', $locale->value);
    }
}
