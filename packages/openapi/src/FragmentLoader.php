<?php

declare(strict_types=1);

namespace ChartaVacua\OpenApi;

use ChartaVacua\Kernel\Json\InvalidJson;
use ChartaVacua\Kernel\Json\JsonErrorCode;
use ChartaVacua\Kernel\Json\StrictJsonDecoder;

/**
 * Reads the OpenAPI fragments of module roots (ADR-010 revision 2): the files
 * `<module root>/openapi/*.json`, in file name order.
 *
 * Checks per fragment, in order: number of files per module (64), size of the
 * file (256 KiB), strict JSON (ADR-019), envelope schema, owner equal to the
 * module ID of the manifest in the same root. The loader reads data only and
 * never runs module code.
 */
final class FragmentLoader
{
    public const int MAX_FILES = 64;
    public const int MAX_BYTES = 262_144;
    private const int MAX_DEPTH = 64;

    private readonly StrictJsonDecoder $decoder;

    public function __construct(private readonly SchemaStore $schemas = new SchemaStore())
    {
        $this->decoder = new StrictJsonDecoder(self::MAX_BYTES, self::MAX_DEPTH);
    }

    /**
     * @param array<string, string> $moduleRoots module ID => module root directory
     *
     * @return list<Fragment> ordered by module ID, then file name
     *
     * @throws OpenApiException
     */
    public function load(array $moduleRoots): array
    {
        ksort($moduleRoots);
        $fragments = [];
        foreach ($moduleRoots as $id => $root) {
            $files = glob(rtrim($root, '/') . '/openapi/*.json');
            $files = $files === false ? [] : $files;
            $files = array_values(array_filter($files, is_file(...)));
            sort($files);
            if (count($files) > self::MAX_FILES) {
                throw new OpenApiException(OpenApiErrorCode::FragmentTooMany, 'A module has too many fragments.', ['owner' => $id, 'limit' => self::MAX_FILES]);
            }
            foreach ($files as $file) {
                $fragments[] = $this->loadFile($id, $file);
            }
        }

        return $fragments;
    }

    private function loadFile(string $moduleId, string $path): Fragment
    {
        $name = basename($path);
        $context = ['owner' => $moduleId, 'file' => $name];
        $size = @filesize($path);
        if ($size !== false && $size > self::MAX_BYTES) {
            throw new OpenApiException(OpenApiErrorCode::FragmentTooLarge, 'A fragment is too large.', $context + ['limit' => self::MAX_BYTES]);
        }
        $json = @file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        if ($json === false) {
            throw new OpenApiException(OpenApiErrorCode::FragmentInvalidJson, 'A fragment is unreadable.', $context);
        }
        try {
            // Checks size, UTF-8, syntax, depth and duplicate keys. The value is decoded again below, as objects.
            $this->decoder->decode($json, $name);
        } catch (InvalidJson $e) {
            $code = $e->errorCode === JsonErrorCode::TooLarge ? OpenApiErrorCode::FragmentTooLarge : OpenApiErrorCode::FragmentInvalidJson;

            throw new OpenApiException($code, 'A fragment is not valid strict JSON.', $context, $e);
        }
        $data = json_decode($json, false, self::MAX_DEPTH + 1, JSON_BIGINT_AS_STRING);

        $result = $this->schemas->validator()->validate($data, SchemaStore::FRAGMENT_ID);
        if ($result->error() !== null) {
            throw new OpenApiException(OpenApiErrorCode::FragmentInvalidEnvelope, 'A fragment does not match the envelope schema.', $context);
        }
        $fragment = Json::map(Json::normalize($data));
        $owner = $fragment['owner'];
        if ($owner !== $moduleId) {
            throw new OpenApiException(OpenApiErrorCode::FragmentOwnerMismatch, 'The fragment owner differs from the module ID.', $context + ['other' => is_string($owner) ? $owner : '']);
        }

        $tags = $fragment['tags'] ?? [];
        $paths = $fragment['paths'] ?? [];
        $components = $fragment['components'] ?? [];

        return new Fragment(
            $moduleId,
            $name,
            array_values(array_map(Json::map(...), is_array($tags) ? $tags : [])),
            array_map(Json::map(...), Json::map($paths)),
            array_map(Json::map(...), Json::map($components)),
        );
    }
}
