<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

/**
 * Normalizes a valid content document (ADR-006).
 *
 * Two changes only: span text becomes NFC, and the marks of each span are
 * sorted by type, then by the canonical JSON of their attributes. Blocks of
 * unknown types are returned untouched. The input is not modified.
 *
 * Precondition: the document passed `DocumentValidator`. Malformed parts are
 * left as they are. Text that is not valid UTF-8 is also left as it is.
 */
final class DocumentNormalizer
{
    public function __construct(private readonly TypeRegistry $registry) {}

    /**
     * @param array<array-key, mixed> $document
     *
     * @return array<array-key, mixed>
     */
    public function normalize(array $document): array
    {
        if (isset($document['blocks']) && is_array($document['blocks'])) {
            $document['blocks'] = $this->blocks($document['blocks']);
        }

        return $document;
    }

    /**
     * @param array<array-key, mixed> $blocks
     *
     * @return array<array-key, mixed>
     */
    private function blocks(array $blocks): array
    {
        foreach ($blocks as $i => $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null)) {
                continue;
            }
            $type = $this->registry->block($block['type']);
            if ($type === null) {
                continue;
            }
            if ($type->hasText && isset($block['text']) && is_array($block['text'])) {
                $block['text'] = $this->spans($block['text']);
            }
            if (isset($block['children']) && is_array($block['children'])) {
                $block['children'] = $this->blocks($block['children']);
            }
            $blocks[$i] = $block;
        }

        return $blocks;
    }

    /**
     * @param array<array-key, mixed> $spans
     *
     * @return array<array-key, mixed>
     */
    private function spans(array $spans): array
    {
        foreach ($spans as $i => $span) {
            if (!is_array($span)) {
                continue;
            }
            if (isset($span['t']) && is_string($span['t'])) {
                $nfc = \Normalizer::normalize($span['t'], \Normalizer::FORM_C);
                $span['t'] = $nfc === false ? $span['t'] : $nfc;
            }
            if (isset($span['marks']) && is_array($span['marks']) && array_is_list($span['marks'])) {
                $span['marks'] = $this->sortMarks($span['marks']);
            }
            $spans[$i] = $span;
        }

        return $spans;
    }

    /**
     * @param list<mixed> $marks
     *
     * @return list<mixed>
     */
    private function sortMarks(array $marks): array
    {
        $keyed = [];
        foreach ($marks as $mark) {
            $type = is_array($mark) && is_string($mark['type'] ?? null) ? $mark['type'] : '';
            $attrs = is_array($mark) && isset($mark['attrs']) ? CanonicalJson::encode($mark['attrs']) : '';
            $keyed[] = [$type, $attrs, $mark];
        }
        usort($keyed, static fn(array $a, array $b): int => strcmp($a[0], $b[0]) !== 0 ? strcmp($a[0], $b[0]) : strcmp($a[1], $b[1]));

        return array_map(static fn(array $entry): mixed => $entry[2], $keyed);
    }
}
