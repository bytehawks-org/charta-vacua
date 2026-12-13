<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

/**
 * Stable, language-independent configuration error codes.
 */
enum ConfigErrorCode: string
{
    case UnknownKey = 'kernel.config.unknown_key';
    case InvalidKey = 'kernel.config.invalid_key';
    case TypeMismatch = 'kernel.config.type_mismatch';
    case MissingRequired = 'kernel.config.missing_required';
    case NotAllowed = 'kernel.config.not_allowed_value';
    case OutOfRange = 'kernel.config.out_of_range';
    case FileNotFound = 'kernel.config.file_not_found';
    case NotAnObject = 'kernel.config.not_an_object';
}
