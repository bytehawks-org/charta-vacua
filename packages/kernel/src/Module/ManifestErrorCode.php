<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Stable manifest error codes. `Invalid` is the aggregate code of
 * {@see InvalidManifest}; the others are per-violation codes.
 */
enum ManifestErrorCode: string implements ErrorCode
{
    case Invalid = 'kernel.manifest.invalid';
    case InvalidJson = 'kernel.manifest.invalid_json';
    case NotAnObject = 'kernel.manifest.not_an_object';
    case MissingKey = 'kernel.manifest.missing_key';
    case UnknownKey = 'kernel.manifest.unknown_key';
    case InvalidType = 'kernel.manifest.invalid_type';
    case InvalidId = 'kernel.manifest.invalid_id';
    case ReservedVendor = 'kernel.manifest.reserved_vendor';
    case InvalidVersion = 'kernel.manifest.invalid_version';
    case InvalidConstraint = 'kernel.manifest.invalid_constraint';
    case InvalidEntrypoint = 'kernel.manifest.invalid_entrypoint';
    case UnsupportedManifestVersion = 'kernel.manifest.unsupported_manifest_version';
    case KindNotSupported = 'kernel.manifest.kind_not_supported';
    case SelfDependency = 'kernel.manifest.self_dependency';

    public function owner(): string
    {
        return 'charta/core';
    }
}
