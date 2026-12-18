<?php

declare(strict_types=1);

namespace ChartaVacua\Content;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Stable error codes of the content module (ADR-024).
 *
 * The first segment of a value is the component. The message of a code is in
 * the `charta/content` catalogs under the key derived by `MessageKey::forError`,
 * for example `content.content.error.type_invalid_definition`.
 */
enum ContentErrorCode: string implements ErrorCode
{
    case TypeUnreadable = 'content.type.unreadable';
    case TypeInvalidDefinition = 'content.type.invalid_definition';
    case TypeDuplicate = 'content.type.duplicate';
    case SlugEmpty = 'content.slug.empty';
    case SlugInvalid = 'content.slug.invalid';
    case SlugTooLong = 'content.slug.too_long';
    case LocaleInvalid = 'content.locale.invalid';
    case LocaleNotAllowed = 'content.locale.not_allowed';
    case TypeUnknown = 'content.type.unknown';
    case SlugConflict = 'content.slug.conflict';
    case TranslationExists = 'content.translation.exists';
    case TranslationMissing = 'content.translation.missing';
    case TranslationGroupUnknown = 'content.translation.group_unknown';
    case ItemNotFound = 'content.item.not_found';
    case ItemStale = 'content.item.stale';
    case RevisionNotFound = 'content.revision.not_found';
    case PublishInvalidRevision = 'content.publish.invalid_revision';
    case PublishNotPublished = 'content.publish.not_published';
    case ValidationFailed = 'content.validation.failed';
    case PaginationInvalidLimit = 'content.pagination.invalid_limit';
    case PaginationInvalidCursor = 'content.pagination.invalid_cursor';

    public function owner(): string
    {
        return ContentModule::OWNER;
    }
}
