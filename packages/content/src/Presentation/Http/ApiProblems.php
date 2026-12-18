<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Http;

use ChartaVacua\Content\Application\ValidationFailedException;
use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Content\ContentException;
use ChartaVacua\Http\FieldError;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\Authz\AccessDenied;
use ChartaVacua\Content\Application\ContentViolation;

/**
 * Maps content failures to HTTP problems (ADR-022 section 3, ADR-024 section 6).
 *
 * | Failure                                              | Status |
 * |------------------------------------------------------|--------|
 * | `item.not_found`, `revision.not_found`, `translation.missing` | 404 |
 * | `item.stale` (the `If-Match` version is not the current one)  | 412 |
 * | `slug.conflict`, `translation.exists`, `publish.not_published` | 409 |
 * | `identity.access.denied` (the principal can read the item but may not do this) | 403 |
 * | `validation.failed`, `publish.invalid_revision`, `type.unknown`, `locale.*`, `slug.*` (other), `translation.group_unknown` | 422 |
 * | `pagination.*` (query parameters)                              | 400 |
 *
 * Any other code (a broken type file, for example) is not a client error: the
 * method returns null and the caller lets the exception reach the error
 * middleware, which answers 500 without details.
 *
 * Field errors hold a JSON pointer and a stable code, never the submitted value.
 */
final class ApiProblems
{
    private function __construct() {}

    public static function from(\Throwable $e): ?HttpProblem
    {
        if ($e instanceof ValidationFailedException) {
            return new HttpProblem(422, ContentErrorCode::ValidationFailed, 'The content request is not valid.', self::fieldErrors($e->violations), previous: $e);
        }
        if ($e instanceof AccessDenied) {
            return new HttpProblem(403, $e->identityCode, 'Access denied.', previous: $e);
        }
        if (!$e instanceof ContentException) {
            return null;
        }
        $code = $e->contentCode;
        $status = match ($code) {
            ContentErrorCode::ItemNotFound, ContentErrorCode::RevisionNotFound, ContentErrorCode::TranslationMissing => 404,
            ContentErrorCode::ItemStale => 412,
            ContentErrorCode::SlugConflict, ContentErrorCode::TranslationExists, ContentErrorCode::PublishNotPublished => 409,
            ContentErrorCode::PaginationInvalidLimit, ContentErrorCode::PaginationInvalidCursor => 400,
            ContentErrorCode::TypeUnknown, ContentErrorCode::LocaleInvalid, ContentErrorCode::LocaleNotAllowed,
            ContentErrorCode::SlugEmpty, ContentErrorCode::SlugInvalid, ContentErrorCode::SlugTooLong,
            ContentErrorCode::TranslationGroupUnknown, ContentErrorCode::PublishInvalidRevision, ContentErrorCode::ValidationFailed => 422,
            default => null,
        };
        if ($status === null) {
            return null;
        }
        $field = match ($code) {
            ContentErrorCode::TypeUnknown => '/type',
            ContentErrorCode::LocaleInvalid, ContentErrorCode::LocaleNotAllowed => '/locale',
            ContentErrorCode::SlugEmpty, ContentErrorCode::SlugInvalid, ContentErrorCode::SlugTooLong, ContentErrorCode::SlugConflict => '/slug',
            ContentErrorCode::TranslationGroupUnknown, ContentErrorCode::TranslationExists => '/translationGroupId',
            ContentErrorCode::PublishInvalidRevision => '/revision',
            default => null,
        };

        return new HttpProblem($status, $code, 'Content request failed.', $field === null ? [] : [new FieldError($field, $code)], previous: $e);
    }

    /**
     * @param list<ContentViolation> $violations
     *
     * @return list<FieldError>
     */
    public static function fieldErrors(array $violations): array
    {
        $errors = [];
        foreach ($violations as $violation) {
            // A key chosen by the client can hold any character; the field must stay a plain pointer.
            $pointer = preg_replace('/[^A-Za-z0-9_.\[\]\/~-]/', '_', $violation->pointer === '' ? '/' : $violation->pointer) ?? '/';
            $errors[] = new FieldError(substr($pointer, 0, 512), $violation->code);
        }

        return $errors;
    }
}
