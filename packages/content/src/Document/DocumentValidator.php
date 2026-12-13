<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Validator;

/**
 * Validates `charta.content` documents (ADR-006, M1 catalogue of ADR-024).
 *
 * Input is a document decoded to PHP arrays, ideally by the strict JSON
 * decoder (ADR-019, so duplicate keys are already rejected). No code runs and
 * nothing is read from the database or the network.
 *
 * Rules: envelope; per block `id` (RFC 9562 UUID, lowercase, unique in the
 * document), `type` syntax, `v`, `attrs` (JSON Schema of the type), `text`
 * spans and marks, `children` types; limits. A block or mark of an unregistered
 * type is preserved: only the envelope rules and the limits apply to it, and
 * it is reported as an `UnknownTypeNotice`.
 *
 * Limits may be lowered with constructor parameters, never raised above the
 * ADR-006 defaults. Violations hold codes and JSON pointers only, never values.
 * The collection stops after `MAX_VIOLATIONS` entries.
 */
final class DocumentValidator
{
    public const int MAX_SIZE_BYTES = 2_097_152;
    public const int MAX_BLOCKS = 10_000;
    public const int MAX_DEPTH = 32;
    public const int MAX_SPANS = 1_000;
    public const int MAX_VIOLATIONS = 100;

    private const string UUID_PATTERN = '/\A[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D';
    private const string HARD_BREAK = 'core/hard-break';

    private readonly Validator $schemaValidator;

    /** @var list<Violation> */
    private array $violations = [];

    /** @var list<UnknownTypeNotice> */
    private array $notices = [];

    /** @var array<string, true> */
    private array $ids = [];

    private int $blockCount = 0;
    private bool $stopped = false;

    /**
     * @throws \InvalidArgumentException when a limit is below 1 or above its ADR-006 default
     */
    public function __construct(
        private readonly TypeRegistry $registry,
        private readonly int $maxSizeBytes = self::MAX_SIZE_BYTES,
        private readonly int $maxBlocks = self::MAX_BLOCKS,
        private readonly int $maxDepth = self::MAX_DEPTH,
        private readonly int $maxSpans = self::MAX_SPANS,
    ) {
        foreach ([[$maxSizeBytes, self::MAX_SIZE_BYTES], [$maxBlocks, self::MAX_BLOCKS], [$maxDepth, self::MAX_DEPTH], [$maxSpans, self::MAX_SPANS]] as [$value, $ceiling]) {
            if ($value < 1 || $value > $ceiling) {
                throw new \InvalidArgumentException('A document limit must be between 1 and its default maximum.');
            }
        }
        $this->schemaValidator = new Validator();
    }

    /**
     * Validates a decoded document. Bad input never throws; it yields violations.
     */
    public function validate(mixed $document): ValidationResult
    {
        $this->violations = [];
        $this->notices = [];
        $this->ids = [];
        $this->blockCount = 0;
        $this->stopped = false;

        $this->run($document);

        return new ValidationResult($this->violations, $this->notices);
    }

    private function run(mixed $document): void
    {
        if (!is_array($document) || ($document !== [] && array_is_list($document))) {
            $this->add(DocumentViolationCode::EnvelopeNotObject, '');

            return;
        }
        foreach (array_keys($document) as $key) {
            if (!in_array($key, ['format', 'version', 'blocks'], true)) {
                $this->add(DocumentViolationCode::EnvelopeUnknownKey, $this->ptr('', (string) $key));
            }
        }
        if (($document['format'] ?? null) !== 'charta.content') {
            $this->add(DocumentViolationCode::EnvelopeFormat, '/format');
        }
        if (($document['version'] ?? null) !== 1) {
            $this->add(DocumentViolationCode::EnvelopeVersion, '/version');
        }
        $blocks = $document['blocks'] ?? null;
        if (!is_array($blocks) || !array_is_list($blocks)) {
            $this->add(DocumentViolationCode::EnvelopeBlocks, '/blocks');

            return;
        }

        $clean = $this->scan($document, '', 0);
        if ($clean) {
            try {
                if (strlen(DocumentHasher::canonicalize($document)) > $this->maxSizeBytes) {
                    $this->add(DocumentViolationCode::LimitSize, '');
                }
            } catch (\InvalidArgumentException) {
                // scan() accepted the value space, so this cannot happen; the document is still checked below.
            }
        }
        $this->walkBlocks($blocks, '/blocks', 1);
    }

    /**
     * Rejects floats, out-of-range integers and invalid UTF-8 anywhere in the document.
     *
     * @return bool true when nothing was reported
     */
    private function scan(mixed $value, string $pointer, int $depth): bool
    {
        if (is_float($value)) {
            $this->add(DocumentViolationCode::NumberFloat, $pointer);

            return false;
        }
        if (is_int($value)) {
            if (abs($value) > CanonicalJson::MAX_SAFE_INTEGER) {
                $this->add(DocumentViolationCode::NumberOutOfRange, $pointer);

                return false;
            }

            return true;
        }
        if (is_string($value)) {
            if (!mb_check_encoding($value, 'UTF-8')) {
                $this->add(DocumentViolationCode::StringInvalidUtf8, $pointer);

                return false;
            }

            return true;
        }
        if (!is_array($value)) {
            return true;
        }
        if ($depth > 2 * $this->maxDepth + 8) {
            // Deeper than any valid document; the walk reports the block depth.
            $this->add(DocumentViolationCode::LimitDepth, $pointer);

            return false;
        }
        $clean = true;
        foreach ($value as $key => $item) {
            if (is_string($key) && !mb_check_encoding($key, 'UTF-8')) {
                $this->add(DocumentViolationCode::StringInvalidUtf8, $pointer);
                $clean = false;
            }
            $clean = $this->scan($item, $this->ptr($pointer, (string) $key), $depth + 1) && $clean;
            if ($this->stopped) {
                return false;
            }
        }

        return $clean;
    }

    /**
     * @param array<array-key, mixed> $blocks
     */
    private function walkBlocks(array $blocks, string $pointer, int $depth): void
    {
        foreach ($blocks as $i => $block) {
            if ($this->stopped) {
                return;
            }
            $this->walkBlock($block, $this->ptr($pointer, (string) $i), $depth);
        }
    }

    private function walkBlock(mixed $block, string $pointer, int $depth): void
    {
        if (++$this->blockCount > $this->maxBlocks) {
            $this->add(DocumentViolationCode::LimitBlocks, $pointer);
            $this->stopped = true;

            return;
        }
        if ($depth > $this->maxDepth) {
            $this->add(DocumentViolationCode::LimitDepth, $pointer);

            return;
        }
        if (!is_array($block) || ($block !== [] && array_is_list($block))) {
            $this->add(DocumentViolationCode::BlockNotObject, $pointer);

            return;
        }

        $id = $block['id'] ?? null;
        if (!is_string($id) || preg_match(self::UUID_PATTERN, $id) !== 1) {
            $this->add(DocumentViolationCode::BlockInvalidId, $pointer . '/id');
        } elseif (isset($this->ids[$id])) {
            $this->add(DocumentViolationCode::BlockDuplicateId, $pointer . '/id');
        } else {
            $this->ids[$id] = true;
        }

        $typeId = $block['type'] ?? null;
        $validType = is_string($typeId) && preg_match(TypeRegistry::TYPE_PATTERN, $typeId) === 1;
        if (!$validType) {
            $this->add(DocumentViolationCode::BlockInvalidType, $pointer . '/type');
        }
        $v = $block['v'] ?? null;
        if (!is_int($v) || $v < 1) {
            $this->add(DocumentViolationCode::BlockInvalidVersion, $pointer . '/v');
        }
        if (!$validType) {
            return;
        }

        $type = $this->registry->block($typeId);
        if ($type === null) {
            $this->notices[] = new UnknownTypeNotice('block', $typeId, $pointer);
            $this->walkUnknown($block, $pointer, $depth);

            return;
        }
        $this->walkKnown($block, $type, is_int($v) ? $v : null, $pointer, $depth);
    }

    /**
     * Unknown block: only limits and nested ids apply. Its content is not interpreted.
     *
     * @param array<array-key, mixed> $block
     */
    private function walkUnknown(array $block, string $pointer, int $depth): void
    {
        $text = $block['text'] ?? null;
        if (is_array($text) && array_is_list($text) && count($text) > $this->maxSpans) {
            $this->add(DocumentViolationCode::LimitSpans, $pointer . '/text');
        }
        $children = $block['children'] ?? null;
        if (is_array($children) && array_is_list($children)) {
            $this->walkBlocks($children, $pointer . '/children', $depth + 1);
        }
    }

    /**
     * @param array<array-key, mixed> $block
     */
    private function walkKnown(array $block, BlockType $type, ?int $v, string $pointer, int $depth): void
    {
        foreach (array_keys($block) as $key) {
            if (!in_array($key, ['id', 'type', 'v', 'attrs', 'text', 'children'], true)) {
                $this->add(DocumentViolationCode::BlockUnknownKey, $this->ptr($pointer, (string) $key));
            }
        }
        if ($v !== null && $v !== $type->version) {
            $this->add(DocumentViolationCode::BlockUnsupportedVersion, $pointer . '/v');
        }
        $this->checkAttrs($block['attrs'] ?? [], $type->schema, $pointer . '/attrs', false, null);

        $text = $block['text'] ?? null;
        if (!$type->hasText) {
            if (array_key_exists('text', $block)) {
                $this->add(DocumentViolationCode::BlockTextNotAllowed, $pointer . '/text');
            }
        } elseif (!is_array($text) || !array_is_list($text)) {
            $this->add(DocumentViolationCode::BlockMissingText, $pointer . '/text');
        } else {
            $this->walkSpans($text, $pointer . '/text', $type);
        }

        $children = $block['children'] ?? null;
        if ($type->allowedChildren === null) {
            if (array_key_exists('children', $block)) {
                $this->add(DocumentViolationCode::BlockChildrenNotAllowed, $pointer . '/children');
            }

            return;
        }
        if (!is_array($children) || !array_is_list($children)) {
            $this->add(DocumentViolationCode::BlockMissingChildren, $pointer . '/children');

            return;
        }
        foreach ($children as $i => $child) {
            $childType = is_array($child) ? ($child['type'] ?? null) : null;
            if (is_string($childType) && !in_array($childType, $type->allowedChildren, true)) {
                $this->add(DocumentViolationCode::BlockChildNotAllowed, $this->ptr($pointer . '/children', (string) $i) . '/type');
            }
        }
        $this->walkBlocks($children, $pointer . '/children', $depth + 1);
    }

    /**
     * @param array<array-key, mixed> $spans
     */
    private function walkSpans(array $spans, string $pointer, BlockType $type): void
    {
        if (count($spans) > $this->maxSpans) {
            $this->add(DocumentViolationCode::LimitSpans, $pointer);

            return;
        }
        foreach ($spans as $i => $span) {
            $sp = $this->ptr($pointer, (string) $i);
            if (!is_array($span) || ($span !== [] && array_is_list($span))) {
                $this->add(DocumentViolationCode::SpanNotObject, $sp);

                continue;
            }
            foreach (array_keys($span) as $key) {
                if (!in_array($key, ['t', 'node', 'marks'], true)) {
                    $this->add(DocumentViolationCode::SpanUnknownKey, $this->ptr($sp, (string) $key));
                }
            }
            $hasT = array_key_exists('t', $span);
            $hasNode = array_key_exists('node', $span);
            if ($hasT === $hasNode || ($hasT && !is_string($span['t'])) || ($hasNode && !is_string($span['node']))) {
                $this->add(DocumentViolationCode::SpanInvalid, $sp);

                continue;
            }
            if ($hasNode) {
                if ($span['node'] !== self::HARD_BREAK) {
                    $this->add(DocumentViolationCode::SpanUnknownNode, $sp . '/node');
                }
                if (array_key_exists('marks', $span)) {
                    $this->add(DocumentViolationCode::SpanMarksNotAllowed, $sp . '/marks');
                }

                continue;
            }
            if (array_key_exists('marks', $span)) {
                $this->walkMarks($span['marks'], $sp . '/marks', $type);
            }
        }
    }

    private function walkMarks(mixed $marks, string $pointer, BlockType $type): void
    {
        if (!is_array($marks) || !array_is_list($marks)) {
            $this->add(DocumentViolationCode::SpanInvalid, $pointer);

            return;
        }
        if ($marks !== [] && !$type->allowsMarks) {
            $this->add(DocumentViolationCode::SpanMarksNotAllowed, $pointer);

            return;
        }
        $seen = [];
        foreach ($marks as $i => $mark) {
            $mp = $this->ptr($pointer, (string) $i);
            if (!is_array($mark) || ($mark !== [] && array_is_list($mark))) {
                $this->add(DocumentViolationCode::MarkNotObject, $mp);

                continue;
            }
            $typeId = $mark['type'] ?? null;
            if (!is_string($typeId) || preg_match(TypeRegistry::TYPE_PATTERN, $typeId) !== 1) {
                $this->add(DocumentViolationCode::MarkInvalidType, $mp . '/type');

                continue;
            }
            if (isset($seen[$typeId])) {
                $this->add(DocumentViolationCode::MarkDuplicate, $mp . '/type');
            }
            $seen[$typeId] = true;

            $markType = $this->registry->mark($typeId);
            if ($markType === null) {
                $this->notices[] = new UnknownTypeNotice('mark', $typeId, $mp);

                continue;
            }
            foreach (array_keys($mark) as $key) {
                if ($key !== 'type' && $key !== 'attrs') {
                    $this->add(DocumentViolationCode::MarkUnknownKey, $this->ptr($mp, (string) $key));
                }
            }
            $this->checkAttrs($mark['attrs'] ?? [], $markType->schema, $mp . '/attrs', true, $markType->semanticCheck);
        }
    }

    /**
     * @param (\Closure(array<array-key, mixed>): ?DocumentViolationCode)|null $semanticCheck
     */
    private function checkAttrs(mixed $attrs, \stdClass $schema, string $pointer, bool $mark, ?\Closure $semanticCheck): void
    {
        if (!is_array($attrs) || ($attrs !== [] && array_is_list($attrs))) {
            $this->add($mark ? DocumentViolationCode::MarkAttrsNotObject : DocumentViolationCode::BlockAttrsNotObject, $pointer);

            return;
        }
        try {
            $data = $attrs === [] ? new \stdClass() : json_decode(json_encode($attrs, JSON_THROW_ON_ERROR), false, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->add($mark ? DocumentViolationCode::MarkInvalidAttribute : DocumentViolationCode::BlockInvalidAttribute, $pointer);

            return;
        }
        $result = $this->schemaValidator->validate($data, $schema);
        if (!$result->isValid()) {
            $this->reportSchemaError($result->error(), $pointer, $mark);

            return;
        }
        if ($semanticCheck !== null) {
            $code = $semanticCheck($attrs);
            if ($code !== null) {
                $this->add($code, $pointer);
            }
        }
    }

    private function reportSchemaError(?ValidationError $error, string $pointer, bool $mark): void
    {
        $leaf = $error;
        while ($leaf !== null) {
            $first = $leaf->subErrors()[0] ?? null;
            if (!$first instanceof ValidationError) {
                break;
            }
            $leaf = $first;
        }
        if ($leaf === null) {
            $this->add($mark ? DocumentViolationCode::MarkInvalidAttribute : DocumentViolationCode::BlockInvalidAttribute, $pointer);

            return;
        }
        $path = $pointer;
        foreach ($leaf->data()->fullPath() as $segment) {
            $path = $this->ptr($path, (string) $segment);
        }
        if ($leaf->keyword() === 'additionalProperties') {
            $extra = $leaf->args()['properties'] ?? null; // list of rejected property names
            if (is_array($extra)) {
                foreach ($extra as $name) {
                    if (!is_string($name)) {
                        continue;
                    }
                    $this->add($mark ? DocumentViolationCode::MarkUnknownAttribute : DocumentViolationCode::BlockUnknownAttribute, $this->ptr($path, $name));
                }

                return;
            }
            $code = $mark ? DocumentViolationCode::MarkUnknownAttribute : DocumentViolationCode::BlockUnknownAttribute;
        } elseif ($leaf->keyword() === 'required') {
            $code = $mark ? DocumentViolationCode::MarkMissingAttribute : DocumentViolationCode::BlockMissingAttribute;
        } else {
            $code = $mark ? DocumentViolationCode::MarkInvalidAttribute : DocumentViolationCode::BlockInvalidAttribute;
        }
        $this->add($code, $path);
    }

    private function add(DocumentViolationCode $code, string $pointer): void
    {
        if ($this->stopped) {
            return;
        }
        if (count($this->violations) >= self::MAX_VIOLATIONS) {
            $this->violations[] = new Violation(DocumentViolationCode::LimitViolations, '');
            $this->stopped = true;

            return;
        }
        $this->violations[] = new Violation($code, $pointer);
    }

    private function ptr(string $base, string $segment): string
    {
        return $base . '/' . str_replace(['~', '/'], ['~0', '~1'], $segment);
    }
}
