<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Database\Uuid;

/**
 * Turns a decoded JSON request body into a request object (ADR-024 sections 6 and 7).
 *
 * It checks the shape only: required keys, JSON types, unknown keys, title
 * length, UUID syntax. The meaning (type known, locale allowed, fields and
 * document valid) belongs to the use cases. The CLI and the HTTP API share this
 * class, so both accept the same body. Every failure is reported at once as
 * {@see ValidationFailedException} with codes and pointers, never values.
 *
 * Bodies:
 *  - create: `type`, `locale`, `title`, `document` required; `slug`, `fields`,
 *    `translationGroupId` optional;
 *  - revision: `title`, `document` required; `fields` optional.
 */
final class ContentRequestParser
{
    public const int MAX_TITLE_CHARACTERS = 500;

    /**
     * @throws ValidationFailedException
     */
    public function parseCreate(mixed $body): NewContent
    {
        $violations = [];
        $object = $this->object($body, ['type', 'locale', 'slug', 'title', 'fields', 'document', 'translationGroupId'], $violations);
        if ($object === null) {
            throw new ValidationFailedException($violations);
        }
        $type = $this->string($object, 'type', true, $violations);
        $locale = $this->string($object, 'locale', true, $violations);
        $slug = $this->string($object, 'slug', false, $violations);
        $title = $this->title($object, $violations);
        $fields = $this->fields($object, $violations);
        $document = $this->document($object, $violations);
        $groupText = $this->string($object, 'translationGroupId', false, $violations);
        $group = null;
        if ($groupText !== null) {
            $group = Uuid::tryParse($groupText);
            if ($group === null) {
                $violations[] = new ContentViolation(ContentViolation::INPUT_FORMAT, '/translationGroupId');
            }
        }
        if ($violations !== [] || $type === null || $locale === null || $title === null || $fields === null || $document === null) {
            throw new ValidationFailedException($violations === [] ? [new ContentViolation(ContentViolation::INPUT_TYPE, '')] : $violations);
        }

        return new NewContent($type, $locale, $slug, $title, $fields, $document, $group);
    }

    /**
     * @throws ValidationFailedException
     */
    public function parseRevision(mixed $body): NewRevision
    {
        $violations = [];
        $object = $this->object($body, ['title', 'fields', 'document'], $violations);
        if ($object === null) {
            throw new ValidationFailedException($violations);
        }
        $title = $this->title($object, $violations);
        $fields = $this->fields($object, $violations);
        $document = $this->document($object, $violations);
        if ($violations !== [] || $title === null || $fields === null || $document === null) {
            throw new ValidationFailedException($violations === [] ? [new ContentViolation(ContentViolation::INPUT_TYPE, '')] : $violations);
        }

        return new NewRevision($title, $fields, $document);
    }

    /**
     * @param list<string> $allowed
     * @param list<ContentViolation> $violations
     *
     * @return array<array-key, mixed>|null null (with one violation at the root) when the body is not an object
     */
    private function object(mixed $body, array $allowed, array &$violations): ?array
    {
        if (!is_array($body) || ($body !== [] && array_is_list($body))) {
            $violations[] = new ContentViolation(ContentViolation::INPUT_TYPE, '');

            return null;
        }
        foreach (array_keys($body) as $key) {
            if (!in_array($key, $allowed, true)) {
                $violations[] = new ContentViolation(ContentViolation::INPUT_UNKNOWN_KEY, '/' . self::escape((string) $key));
            }
        }

        return $body;
    }

    /**
     * @param array<array-key, mixed> $object
     * @param list<ContentViolation> $violations
     */
    private function string(array $object, string $key, bool $required, array &$violations): ?string
    {
        if (!array_key_exists($key, $object)) {
            if ($required) {
                $violations[] = new ContentViolation(ContentViolation::INPUT_REQUIRED, '/' . $key);
            }

            return null;
        }
        if (!is_string($object[$key])) {
            $violations[] = new ContentViolation(ContentViolation::INPUT_TYPE, '/' . $key);

            return null;
        }

        return $object[$key];
    }

    /**
     * @param array<array-key, mixed> $object
     * @param list<ContentViolation> $violations
     */
    private function title(array $object, array &$violations): ?string
    {
        $title = $this->string($object, 'title', true, $violations);
        if ($title === null) {
            return null;
        }
        if (!mb_check_encoding($title, 'UTF-8') || str_contains($title, "\0")) {
            $violations[] = new ContentViolation(ContentViolation::INPUT_FORMAT, '/title');

            return null;
        }
        $normalized = \Normalizer::normalize($title, \Normalizer::FORM_C);
        $title = is_string($normalized) ? $normalized : $title;
        if (trim($title) === '') {
            $violations[] = new ContentViolation(ContentViolation::INPUT_EMPTY, '/title');

            return null;
        }
        if (mb_strlen($title, 'UTF-8') > self::MAX_TITLE_CHARACTERS) {
            $violations[] = new ContentViolation(ContentViolation::INPUT_TOO_LONG, '/title');

            return null;
        }

        return $title;
    }

    /**
     * @param array<array-key, mixed> $object
     * @param list<ContentViolation> $violations
     *
     * @return array<array-key, mixed>|null
     */
    private function fields(array $object, array &$violations): ?array
    {
        if (!array_key_exists('fields', $object)) {
            return [];
        }
        $fields = $object['fields'];
        if (!is_array($fields) || ($fields !== [] && array_is_list($fields))) {
            $violations[] = new ContentViolation(ContentViolation::INPUT_TYPE, '/fields');

            return null;
        }

        return $fields;
    }

    /**
     * @param array<array-key, mixed> $object
     * @param list<ContentViolation> $violations
     *
     * @return array<array-key, mixed>|null
     */
    private function document(array $object, array &$violations): ?array
    {
        if (!array_key_exists('document', $object)) {
            $violations[] = new ContentViolation(ContentViolation::INPUT_REQUIRED, '/document');

            return null;
        }
        $document = $object['document'];
        if (!is_array($document) || ($document !== [] && array_is_list($document))) {
            $violations[] = new ContentViolation(ContentViolation::INPUT_TYPE, '/document');

            return null;
        }

        return $document;
    }

    private static function escape(string $key): string
    {
        return str_replace(['~', '/'], ['~0', '~1'], $key);
    }
}
