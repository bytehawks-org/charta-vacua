<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

use ChartaVacua\I18n\LocaleTag;

/**
 * Registry of block and mark types known to the validator (ADR-006).
 *
 * Each type id is registered once; a collision is rejected. `core()` builds
 * the M1 catalogue of ADR-024 section 5 from the JSON Schemas in
 * `packages/content/resources/document`.
 */
final class TypeRegistry
{
    /** Syntax of a block, mark or node type id: `<prefix>/<name>`. */
    public const string TYPE_PATTERN = '/\A[a-z][a-z0-9-]*\/[a-z][a-z0-9-]*\z/D';

    /** @var array<string, BlockType> */
    private array $blocks = [];

    /** @var array<string, MarkType> */
    private array $marks = [];

    /**
     * @throws \InvalidArgumentException when the type id is malformed or already registered
     */
    public function registerBlock(BlockType $type): void
    {
        $this->assertFree($type->id, isset($this->blocks[$type->id]));
        $this->blocks[$type->id] = $type;
    }

    /**
     * @throws \InvalidArgumentException when the type id is malformed or already registered
     */
    public function registerMark(MarkType $type): void
    {
        $this->assertFree($type->id, isset($this->marks[$type->id]));
        $this->marks[$type->id] = $type;
    }

    public function block(string $id): ?BlockType
    {
        return $this->blocks[$id] ?? null;
    }

    public function mark(string $id): ?MarkType
    {
        return $this->marks[$id] ?? null;
    }

    /**
     * Builds the M1 core catalogue.
     *
     * @throws \RuntimeException when a bundled schema file is unreadable or invalid (installation error)
     */
    public static function core(): self
    {
        $registry = new self();
        $item = 'core/list-item';
        $registry->registerBlock(new BlockType('core/paragraph', 1, self::schema('blocks/core-paragraph'), true, null));
        $registry->registerBlock(new BlockType('core/heading', 1, self::schema('blocks/core-heading'), true, null));
        $registry->registerBlock(new BlockType('core/list', 1, self::schema('blocks/core-list'), false, [$item]));
        $registry->registerBlock(new BlockType($item, 1, self::schema('blocks/core-list-item'), true, null));
        $registry->registerBlock(new BlockType('core/quote', 1, self::schema('blocks/core-quote'), false, ['core/paragraph']));
        $registry->registerBlock(new BlockType('core/code', 1, self::schema('blocks/core-code'), true, null, false));

        foreach (['bold', 'italic', 'code'] as $name) {
            $registry->registerMark(new MarkType('core/' . $name, self::schema('marks/core-' . $name)));
        }
        $registry->registerMark(new MarkType(
            'core/link',
            self::schema('marks/core-link'),
            static fn(array $attrs): ?DocumentViolationCode => is_string($attrs['href'] ?? null) && UrlPolicy::isAllowed($attrs['href'])
                ? null
                : DocumentViolationCode::MarkUnsafeUrl,
        ));
        $registry->registerMark(new MarkType(
            'core/lang',
            self::schema('marks/core-lang'),
            static function (array $attrs): ?DocumentViolationCode {
                $tag = $attrs['tag'] ?? null;
                // Canonical case only, so equal documents have equal hashes.
                $parsed = is_string($tag) ? LocaleTag::tryFrom($tag) : null;

                return $parsed !== null && $parsed->value === $tag ? null : DocumentViolationCode::MarkInvalidLanguage;
            },
        ));

        return $registry;
    }

    private function assertFree(string $id, bool $exists): void
    {
        if (preg_match(self::TYPE_PATTERN, $id) !== 1) {
            throw new \InvalidArgumentException('Malformed type id.');
        }
        if ($exists) {
            throw new \InvalidArgumentException(sprintf('Type "%s" is already registered.', $id));
        }
    }

    private static function schema(string $name): \stdClass
    {
        $path = dirname(__DIR__, 2) . '/resources/document/' . $name . '.json';
        $json = @file_get_contents($path);
        if ($json === false) {
            throw new \RuntimeException(sprintf('Bundled schema "%s" is unreadable.', $name));
        }
        try {
            $schema = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException(sprintf('Bundled schema "%s" is invalid.', $name), 0, $e);
        }
        if (!$schema instanceof \stdClass) {
            throw new \RuntimeException(sprintf('Bundled schema "%s" is not an object.', $name));
        }

        return $schema;
    }
}
