<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

/**
 * Canonical serialization (RFC 8785) and SHA-256 identity of a content document.
 *
 * A document decoded to PHP arrays cannot tell `{}` from `[]`. The schema
 * says `attrs` is always an object, so an empty `attrs` of a block or a mark
 * prints as `{}`. Empty objects elsewhere (inside the `attrs` of an unknown type)
 * print as `[]`; see the known limits of the validator task.
 *
 * The result is only meaningful for a valid document. Hash the normalized
 * form (`DocumentNormalizer`) to get a stable identity.
 */
final class DocumentHasher
{
    /**
     * @param array<array-key, mixed> $document
     *
     * @throws \InvalidArgumentException when the document holds a float, an out-of-range integer or invalid UTF-8
     */
    public static function canonicalize(array $document): string
    {
        return CanonicalJson::encode(self::fixBlocks($document, 'blocks'));
    }

    /**
     * SHA-256 of the canonical form, lowercase hexadecimal.
     *
     * @param array<array-key, mixed> $document
     *
     * @throws \InvalidArgumentException as for canonicalize()
     */
    public static function hash(array $document): string
    {
        return hash('sha256', self::canonicalize($document));
    }

    /**
     * @param array<array-key, mixed> $container
     *
     * @return array<array-key, mixed>
     */
    private static function fixBlocks(array $container, string $key): array
    {
        if (isset($container[$key]) && is_array($container[$key])) {
            $blocks = [];
            foreach ($container[$key] as $i => $block) {
                $blocks[$i] = is_array($block) ? self::fixBlock($block) : $block;
            }
            $container[$key] = $blocks;
        }

        return $container;
    }

    /**
     * @param array<array-key, mixed> $block
     *
     * @return array<array-key, mixed>
     */
    private static function fixBlock(array $block): array
    {
        $block = self::fixAttrs($block);
        $block = self::fixBlocks($block, 'children');
        if (isset($block['text']) && is_array($block['text'])) {
            $spans = [];
            foreach ($block['text'] as $i => $span) {
                if (is_array($span) && isset($span['marks']) && is_array($span['marks'])) {
                    $marks = [];
                    foreach ($span['marks'] as $j => $mark) {
                        $marks[$j] = is_array($mark) ? self::fixAttrs($mark) : $mark;
                    }
                    $span['marks'] = $marks;
                }
                $spans[$i] = $span;
            }
            $block['text'] = $spans;
        }

        return $block;
    }

    /**
     * @param array<array-key, mixed> $node
     *
     * @return array<array-key, mixed>
     */
    private static function fixAttrs(array $node): array
    {
        if (isset($node['attrs']) && $node['attrs'] === []) {
            $node['attrs'] = new \stdClass();
        }

        return $node;
    }
}
