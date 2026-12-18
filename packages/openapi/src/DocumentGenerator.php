<?php

declare(strict_types=1);

namespace ChartaVacua\OpenApi;

use ChartaVacua\Kernel\Module\InvalidManifest;
use ChartaVacua\Kernel\Module\ManifestParser;

/**
 * Runs the whole pipeline for the modules of the core distribution
 * (`<packages dir>/*\/module.json`): discovery, fragment loading, assembly,
 * serialization and validation against the official schema.
 *
 * Discovery reads manifests only. It boots no module and needs no configuration.
 */
final class DocumentGenerator
{
    /**
     * @param list<string> $coreIds core module IDs allowed to use the reserved vendor `charta`;
     *                              the composition root passes its own list, so it is kept in one place
     */
    public function __construct(
        private readonly string $packagesDir,
        private readonly array $coreIds = [DocumentAssembler::CORE_OWNER],
        private readonly FragmentLoader $loader = new FragmentLoader(),
        private readonly DocumentAssembler $assembler = new DocumentAssembler(),
        private readonly DocumentValidator $validator = new DocumentValidator(),
    ) {}

    /**
     * @return string the exact text of `docs/api/openapi.json`
     *
     * @throws OpenApiException
     */
    public function generate(): string
    {
        $text = $this->assemble();
        $this->validator->validate($text);

        return $text;
    }

    /**
     * Same text as {@see self::generate()}, without the validation against the
     * official OpenAPI schema. For runtime use (request schemas): the freshness
     * test proves that the fragments give the committed document, so the
     * validation pass adds cost and no safety there.
     *
     * @throws OpenApiException
     */
    public function assemble(): string
    {
        [$roots, $coreVersion] = $this->coreRoots();

        return $this->assembler->serialize($this->assembler->assemble($this->loader->load($roots), $coreVersion));
    }

    /**
     * The deployment document: the core distribution plus the fragments of the
     * given extensions, validated against the official OpenAPI schema.
     *
     * Quarantine rule (ADR-003, GR-012): extensions are tried in ID order, each
     * together with the core and the extensions accepted so far. An extension
     * whose fragments fail (envelope, owner, collision, forbidden or unresolved
     * `$ref`, or a result that fails the official schema) is excluded and
     * `$onRejected` receives its ID and the stable error code. The other
     * extensions stay. An extension without fragments contributes nothing and is
     * not rejected. Core errors are bugs of the release and still throw.
     *
     * @param array<string, string> $extensionRoots extension ID => module root of the ACTIVE extensions
     * @param (\Closure(string, string): void)|null $onRejected called once per excluded extension (ID, error code value)
     *
     * @throws OpenApiException on a core error only
     */
    public function deploymentDocument(array $extensionRoots, ?\Closure $onRejected = null): string
    {
        [$coreRoots, $coreVersion] = $this->coreRoots();
        $text = $this->assembler->serialize($this->assembler->assemble($this->loader->load($coreRoots), $coreVersion));
        $this->validator->validate($text);
        ksort($extensionRoots);
        $accepted = [];
        foreach ($extensionRoots as $id => $root) {
            try {
                if (isset($coreRoots[$id])) {
                    throw new OpenApiException(OpenApiErrorCode::ModuleManifestInvalid, 'An extension uses a core module ID.', ['owner' => $id]);
                }
                $candidate = $accepted + [$id => $root];
                $candidateText = $this->assembler->serialize($this->assembler->assemble($this->loader->load($coreRoots + $candidate), $coreVersion));
                $this->validator->validate($candidateText);
            } catch (OpenApiException $e) {
                if ($onRejected !== null) {
                    $onRejected($id, $e->errorCode->value);
                }

                continue;
            }
            $accepted = $candidate;
            $text = $candidateText;
        }

        return $text;
    }

    /**
     * @return array{array<string, string>, string} core module ID => root, and the `charta/core` version
     *
     * @throws OpenApiException
     */
    private function coreRoots(): array
    {
        $parser = new ManifestParser($this->coreIds);
        $paths = glob(rtrim($this->packagesDir, '/') . '/*/module.json');
        $paths = $paths === false ? [] : $paths;
        sort($paths);
        $roots = [];
        $coreVersion = null;
        foreach ($paths as $path) {
            try {
                $manifest = $parser->parseFile($path, basename(dirname($path)) . '/module.json');
            } catch (InvalidManifest $e) {
                throw new OpenApiException(OpenApiErrorCode::ModuleManifestInvalid, 'A module manifest is invalid.', ['file' => basename(dirname($path)) . '/module.json'], $e);
            }
            $id = $manifest->id->value;
            if (isset($roots[$id])) {
                throw new OpenApiException(OpenApiErrorCode::ModuleManifestInvalid, 'Two modules have the same ID.', ['owner' => $id]);
            }
            $roots[$id] = dirname($path);
            if ($id === DocumentAssembler::CORE_OWNER) {
                $coreVersion = $manifest->version;
            }
        }
        if ($coreVersion === null) {
            throw new OpenApiException(OpenApiErrorCode::CoreModuleMissing, 'The charta/core manifest was not found.');
        }

        return [$roots, $coreVersion];
    }
}
