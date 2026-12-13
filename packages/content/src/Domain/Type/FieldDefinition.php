<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Domain\Type;

/**
 * One field of a content type.
 */
final readonly class FieldDefinition
{
    /** Upper bound of `maxLength`, and the limit of a text field without one (characters). */
    public const int MAX_TEXT_LENGTH = 65535;

    /** Integer bounds: the safe range of JSON numbers, as for documents. */
    public const int INTEGER_LIMIT = 9007199254740991;

    /**
     * @param string $name key in the `fields` object of an item
     * @param string $label message key of the owner (`<module>.field.label.<id>`)
     * @param int|null $maxLength text only: maximum length in characters; null means {@see self::MAX_TEXT_LENGTH}
     *
     * @throws \InvalidArgumentException when `maxLength` is out of range or set on a type that is not text
     */
    public function __construct(
        public string $name,
        public FieldType $type,
        public bool $required,
        public string $label,
        public ?int $maxLength = null,
    ) {
        if ($maxLength !== null && ($type !== FieldType::Text || $maxLength < 1 || $maxLength > self::MAX_TEXT_LENGTH)) {
            throw new \InvalidArgumentException('maxLength applies to text fields only, between 1 and 65535.');
        }
    }
}
