<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

use ChartaVacua\Kernel\Registry\RegistrySet;

/**
 * Catalog directories of core modules (given by the composition root) plus the
 * ones that active non-core modules contributed to `i18n.catalogs`.
 *
 * The registry holds entries of Failed, Disabled or Incompatible modules never
 * (their buffer is discarded or they are not loaded), so their catalogs are
 * invisible (ADR-003). A module contributes `contribute('i18n.catalogs',
 * 'default', <dir>)`. Other keys are ignored in M0.
 *
 * A contributed path must resolve (`realpath`) inside the module root. The
 * composition root passes the roots, because the kernel does not keep the
 * manifest path. A bad contribution is ignored and reported with
 * {@see I18nErrorCode::CatalogPathOutsideModule}; the module itself stays
 * active (registration is over). A non-core module cannot replace the
 * directory of a core owner.
 *
 * The directories are computed once, at construction.
 */
final class RegistryCatalogSource implements CatalogSource
{
    public const string REGISTRY = 'i18n.catalogs';
    public const string KEY = 'default';

    /** @var array<string, string> */
    private readonly array $directories;

    /**
     * @param array<string, string> $coreDirectories core owner ID => catalog directory
     * @param array<string, string> $moduleRoots non-core module ID => module root (directory of its `module.json`)
     */
    public function __construct(
        array $coreDirectories,
        RegistrySet $registries,
        array $moduleRoots,
        MissingMessageReporter $reporter = new NullMessageReporter(),
    ) {
        $directories = $coreDirectories;
        foreach ($registries->entries(self::REGISTRY) as $fullKey => $value) {
            $separator = strpos($fullKey, ':');
            if ($separator === false) {
                continue;
            }
            $owner = substr($fullKey, 0, $separator);
            if (substr($fullKey, $separator + 1) !== self::KEY || isset($coreDirectories[$owner])) {
                continue;
            }
            $path = self::insideRoot($value, $moduleRoots[$owner] ?? null);
            if ($path === null) {
                $reporter->report(I18nErrorCode::CatalogPathOutsideModule, $owner);
                continue;
            }
            $directories[$owner] = $path;
        }
        $this->directories = $directories;
    }

    /** Defines the registry. Call it before the kernel registers modules. */
    public static function define(RegistrySet $registries): void
    {
        $registries->define(self::REGISTRY);
    }

    public function catalogDirectories(): array
    {
        return $this->directories;
    }

    private static function insideRoot(mixed $path, ?string $root): ?string
    {
        if (!is_string($path) || $path === '' || $root === null || str_contains($path, "\0")) {
            return null;
        }
        $realRoot = realpath($root);
        $realPath = realpath($path);
        if ($realRoot === false || $realPath === false || !is_dir($realPath)) {
            return null;
        }
        $prefix = rtrim($realRoot, '/') . '/';

        return str_starts_with($realPath . '/', $prefix) ? $realPath : null;
    }
}
