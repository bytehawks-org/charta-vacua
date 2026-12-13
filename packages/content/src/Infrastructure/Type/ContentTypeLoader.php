<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Infrastructure\Type;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Content\Document\TypeRegistry;
use ChartaVacua\Content\Domain\Type\ContentTypeDefinition;
use ChartaVacua\Content\Domain\Type\ContentTypeRegistry;
use ChartaVacua\Content\Domain\Type\FieldDefinition;
use ChartaVacua\Content\Domain\Type\FieldType;
use ChartaVacua\I18n\MessageKey;
use ChartaVacua\Kernel\Json\InvalidJson;
use ChartaVacua\Kernel\Json\StrictJsonDecoder;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;

/**
 * Reads content type definitions from `<module root>/content-types/*.json`
 * (ADR-024 section 3).
 *
 * A file is read as strict JSON (duplicate keys are an error, ADR-019), then
 * validated against `resources/content-type.schema.json`. On top of the schema it
 * checks what a schema cannot: the ID prefix belongs to the module, the file name is
 * the type name, the labels are message keys of the owner and every listed block is a
 * known block type. Nothing in a file runs as code. The first bad file stops the load:
 * a core type that does not load is an installation error.
 *
 * Diagnostics name the file and the JSON pointer of the first schema failure, never a value.
 */
final class ContentTypeLoader
{
    private const string SCHEMA_FILE = '/resources/content-type.schema.json';

    private readonly StrictJsonDecoder $decoder;
    private readonly Validator $validator;
    private ?\stdClass $schema = null;

    /**
     * @param TypeRegistry $blocks known block types (a type may list only these)
     * @param string $owner ID of the module that ships the files; labels must start with its message module segment
     * @param string $idPrefix the type ID prefix the owner may use (`core` for the core distribution)
     */
    public function __construct(
        private readonly TypeRegistry $blocks,
        private readonly string $owner,
        private readonly string $idPrefix,
        ?StrictJsonDecoder $decoder = null,
    ) {
        $this->decoder = $decoder ?? new StrictJsonDecoder();
        $this->validator = new Validator();
    }

    /**
     * @param string $directory absolute path of a `content-types` directory; a missing one gives an empty registry
     *
     * @throws ContentException
     */
    public function loadDirectory(string $directory): ContentTypeRegistry
    {
        $registry = new ContentTypeRegistry();
        $files = is_dir($directory) ? glob(rtrim($directory, '/') . '/*.json') : [];
        if ($files === false) {
            throw new ContentException(ContentErrorCode::TypeUnreadable, 'The content type directory cannot be read.');
        }
        sort($files, SORT_STRING);
        foreach ($files as $file) {
            $registry->register($this->load($file));
        }

        return $registry;
    }

    /**
     * @throws ContentException with {@see ContentErrorCode::TypeUnreadable} or {@see ContentErrorCode::TypeInvalidDefinition}
     */
    public function load(string $path): ContentTypeDefinition
    {
        $name = basename($path);
        $json = is_file($path) ? @file_get_contents($path, false, null, 0, 1_048_577) : false;
        if ($json === false) {
            throw new ContentException(ContentErrorCode::TypeUnreadable, 'A content type file cannot be read.', ['file' => $name]);
        }
        try {
            // Strict pass first (size, UTF-8, duplicate keys). The second decode keeps {} and [] apart for the schema.
            $this->decoder->decode($json, $name);
            $data = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
        } catch (InvalidJson|\JsonException $e) {
            throw $this->invalid($name, 'The file is not valid strict JSON.', null, $e);
        }

        $result = $this->validator->validate($data, $this->schema());
        if (!$result->isValid()) {
            $leaf = $result->error();
            while ($leaf !== null && ($first = $leaf->subErrors()[0] ?? null) instanceof ValidationError) {
                $leaf = $first;
            }
            $pointer = $leaf === null ? '' : self::pointer($leaf->data()->fullPath());
            throw $this->invalid($name, 'The file does not match the content type schema.', $pointer);
        }
        \assert($data instanceof \stdClass);

        return $this->build($data, $name);
    }

    /**
     * @throws ContentException
     */
    private function build(\stdClass $data, string $file): ContentTypeDefinition
    {
        $id = $data->id;
        $label = $data->label;
        \assert(is_string($id) && is_string($label) && is_int($data->version) && $data->fields instanceof \stdClass && $data->document instanceof \stdClass);

        if (!str_starts_with($id, $this->idPrefix . '/')) {
            throw $this->invalid($file, 'The type ID prefix is not reserved for this module.', '/id');
        }
        if (substr($id, strlen($this->idPrefix) + 1) !== basename($file, '.json')) {
            throw $this->invalid($file, 'The file name must be the type name.', '/id');
        }
        $this->assertOwnLabel($label, $file, '/label');

        $fields = [];
        foreach (get_object_vars($data->fields) as $fieldName => $spec) {
            \assert($spec instanceof \stdClass && is_string($spec->type) && is_string($spec->label));
            $this->assertOwnLabel($spec->label, $file, '/fields/' . $fieldName . '/label');
            $maxLength = $spec->maxLength ?? null;
            \assert($maxLength === null || is_int($maxLength));
            $fields[(string) $fieldName] = new FieldDefinition(
                (string) $fieldName,
                FieldType::from($spec->type),
                ($spec->required ?? false) === true,
                $spec->label,
                $maxLength,
            );
        }

        $blocks = [];
        $listed = $data->document->blocks;
        \assert(is_array($listed));
        foreach ($listed as $index => $blockId) {
            \assert(is_string($blockId));
            if ($this->blocks->block($blockId) === null) {
                throw $this->invalid($file, 'The type lists an unknown block type.', '/document/blocks/' . $index);
            }
            $blocks[] = $blockId;
        }

        return new ContentTypeDefinition($id, $this->owner, $data->version, $label, $fields, $blocks);
    }

    private function assertOwnLabel(string $label, string $file, string $pointer): void
    {
        if (!str_starts_with($label, MessageKey::moduleSegment($this->owner) . '.')) {
            throw $this->invalid($file, 'A label is not a message key of the owner module.', $pointer);
        }
    }

    private function schema(): \stdClass
    {
        if ($this->schema === null) {
            $json = @file_get_contents(dirname(__DIR__, 3) . self::SCHEMA_FILE);
            $schema = $json === false ? null : json_decode($json, false, 32);
            if (!$schema instanceof \stdClass) {
                throw new \RuntimeException('The bundled content type schema is unreadable.');
            }
            $this->schema = $schema;
        }

        return $this->schema;
    }

    /**
     * @param array<int|string> $path
     */
    private static function pointer(array $path): string
    {
        $pointer = '';
        foreach ($path as $segment) {
            $pointer .= '/' . str_replace(['~', '/'], ['~0', '~1'], (string) $segment);
        }

        return $pointer;
    }

    private function invalid(string $file, string $message, ?string $pointer, ?\Throwable $previous = null): ContentException
    {
        return new ContentException(ContentErrorCode::TypeInvalidDefinition, $message, ['file' => $file, 'pointer' => $pointer], $previous);
    }
}
