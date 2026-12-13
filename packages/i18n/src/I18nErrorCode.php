<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Stable error codes of the i18n package (ADR-021).
 *
 * The package ships with the kernel, so its owner is `charta/core`. `Invalid`
 * is the aggregate code of {@see InvalidCatalog}; the other `catalog.*` codes
 * are per-violation codes, shared by the parser and the set validator.
 */
enum I18nErrorCode: string implements ErrorCode
{
    case Invalid = 'i18n.catalog.invalid';
    case InvalidJson = 'i18n.catalog.invalid_json';
    case NotAnObject = 'i18n.catalog.not_an_object';
    case MissingKey = 'i18n.catalog.missing_key';
    case UnknownKey = 'i18n.catalog.unknown_key';
    case InvalidType = 'i18n.catalog.invalid_type';
    case InvalidLocale = 'i18n.catalog.invalid_locale';
    case LocaleMismatch = 'i18n.catalog.locale_mismatch';
    case InvalidMessageKey = 'i18n.catalog.invalid_message_key';
    case InvalidPattern = 'i18n.catalog.invalid_pattern';
    case UnsupportedVersion = 'i18n.catalog.unsupported_version';
    case SourceMissing = 'i18n.catalog.source_missing';
    case ExtraKey = 'i18n.catalog.extra_key';
    case PlaceholderMismatch = 'i18n.catalog.placeholder_mismatch';
    case PositionalArgument = 'i18n.catalog.positional_argument';
    case KeyOwnerMismatch = 'i18n.catalog.key_owner_mismatch';
    case DuplicateLocale = 'i18n.catalog.duplicate_locale';
    case OwnerMismatch = 'i18n.catalog.owner_mismatch';
    case CatalogPathOutsideModule = 'i18n.catalog.path_outside_module';
    case MessageMissing = 'i18n.message.missing';
    case MessageFormatFailed = 'i18n.message.format_failed';
    case MalformedPattern = 'i18n.pattern.malformed';

    public function owner(): string
    {
        return 'charta/core';
    }
}
