<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Stable, language-independent configuration error codes.
 */
enum ConfigErrorCode: string implements ErrorCode
{
    case UnknownKey = 'kernel.config.unknown_key';
    case InvalidKey = 'kernel.config.invalid_key';
    case TypeMismatch = 'kernel.config.type_mismatch';
    case MissingRequired = 'kernel.config.missing_required';
    case NotAllowed = 'kernel.config.not_allowed_value';
    case OutOfRange = 'kernel.config.out_of_range';
    case FileNotFound = 'kernel.config.file_not_found';
    case NotAnObject = 'kernel.config.not_an_object';
    /** The key is environment-only and the JSON file set it. */
    case EnvOnly = 'kernel.config.env_only';
    /** Aggregate code of {@see InvalidConfiguration}; per-violation codes are in its violations. */
    case Invalid = 'kernel.config.invalid';

    public function owner(): string
    {
        return 'charta/core';
    }
}
