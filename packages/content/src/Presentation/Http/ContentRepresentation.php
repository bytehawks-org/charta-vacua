<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Http;

use ChartaVacua\Content\Application\ContentView;
use ChartaVacua\Content\Document\CanonicalJson;
use ChartaVacua\Content\Document\DocumentHasher;
use ChartaVacua\Content\Domain\Content\ContentItem;
use ChartaVacua\Content\Domain\Content\Revision;
use ChartaVacua\Content\Domain\Content\RevisionSummary;
use ChartaVacua\Content\Domain\Type\ContentTypeDefinition;
use ChartaVacua\Content\Domain\Type\FieldDefinition;
use ChartaVacua\Database\Uuid;

/**
 * Turns domain objects into the JSON shapes of the OpenAPI schemas
 * (`ContentItem`, `Revision`, `RevisionSummary`, `Content`, `ContentType`).
 *
 * Stored documents come back from `jsonb` as arrays, which cannot tell an empty
 * object from an empty list. The document is therefore re-encoded through the
 * canonical serializer (an empty `attrs` becomes `{}`) and decoded to objects,
 * and an empty `fields` becomes `{}` (see `DocumentHasher`). All timestamps are UTC with `Z`.
 */
final class ContentRepresentation
{
    private function __construct() {}

    /**
     * @return array<string, mixed>
     */
    public static function content(ContentView $view): array
    {
        return ['item' => self::item($view->item), 'revision' => self::revision($view->revision)];
    }

    /**
     * @return array<string, mixed>
     */
    public static function item(ContentItem $item): array
    {
        return [
            'id' => $item->id->toString(),
            'translationGroupId' => $item->translationGroupId->toString(),
            'type' => $item->type,
            'locale' => $item->locale->value,
            'slug' => $item->slug->value,
            'currentRevisionId' => $item->currentRevisionId?->toString(),
            'publishedRevisionId' => $item->publishedRevisionId?->toString(),
            'lockVersion' => $item->lockVersion,
            'createdAt' => self::time($item->createdAt),
            'updatedAt' => self::time($item->updatedAt),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function revision(Revision $revision): array
    {
        return [
            'id' => $revision->id->toString(),
            'itemId' => $revision->itemId->toString(),
            'number' => $revision->number,
            'title' => $revision->title,
            'fields' => self::object($revision->fields),
            'document' => json_decode(DocumentHasher::canonicalize($revision->document), false, 512, JSON_THROW_ON_ERROR),
            'documentHash' => $revision->documentHash,
            'createdAt' => self::time($revision->createdAt),
            'authorId' => $revision->authorId?->toString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function summary(RevisionSummary $revision): array
    {
        return [
            'id' => $revision->id->toString(),
            'itemId' => $revision->itemId->toString(),
            'number' => $revision->number,
            'title' => $revision->title,
            'documentHash' => $revision->documentHash,
            'createdAt' => self::time($revision->createdAt),
            'authorId' => $revision->authorId instanceof Uuid ? $revision->authorId->toString() : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function type(ContentTypeDefinition $type): array
    {
        $fields = [];
        foreach ($type->fields as $field) {
            $fields[] = self::field($field);
        }

        return [
            'id' => $type->id,
            'owner' => $type->owner,
            'version' => $type->version,
            'label' => $type->label,
            'fields' => $fields,
            'blocks' => $type->blocks,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function field(FieldDefinition $field): array
    {
        $data = ['name' => $field->name, 'type' => $field->type->value, 'required' => $field->required, 'label' => $field->label];
        if ($field->maxLength !== null) {
            $data['maxLength'] = $field->maxLength;
        }

        return $data;
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    private static function object(array $fields): mixed
    {
        return $fields === [] ? new \stdClass() : json_decode(CanonicalJson::encode($fields), false, 512, JSON_THROW_ON_ERROR);
    }

    private static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
