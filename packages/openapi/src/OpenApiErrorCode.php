<?php

declare(strict_types=1);

namespace ChartaVacua\OpenApi;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Error codes of the OpenAPI pipeline (ADR-010 revision 2). The messages live in
 * the `charta/core` catalogs under the key derived from the code (ADR-021 revision 2).
 *
 * Context keys (never values of the documents): `owner`, `other` (the second owner
 * of a collision), `file` (base name of a fragment), `pointer` (JSON Pointer or
 * `METHOD /path`), `name` (the colliding name), `limit`.
 */
enum OpenApiErrorCode: string implements ErrorCode
{
    case ModuleManifestInvalid = 'openapi.module.manifest_invalid';
    case CoreModuleMissing = 'openapi.module.core_missing';
    case FragmentTooLarge = 'openapi.fragment.too_large';
    case FragmentTooMany = 'openapi.fragment.too_many';
    case FragmentInvalidJson = 'openapi.fragment.invalid_json';
    case FragmentInvalidEnvelope = 'openapi.fragment.invalid_envelope';
    case FragmentOwnerMismatch = 'openapi.fragment.owner_mismatch';
    case CollisionPath = 'openapi.collision.path';
    case CollisionOperationId = 'openapi.collision.operation_id';
    case CollisionTag = 'openapi.collision.tag';
    case CollisionComponent = 'openapi.collision.component';
    case RefCrossOwner = 'openapi.ref.cross_owner';
    case RefExternal = 'openapi.ref.external';
    case RefUnresolved = 'openapi.ref.unresolved';
    case DefaultResponseMissing = 'openapi.operation.default_response_missing';
    case PrebootForbidden = 'openapi.operation.preboot_forbidden';
    case SecuritySchemeForbidden = 'openapi.components.security_scheme_forbidden';
    case DocumentInvalid = 'openapi.document.invalid';
    case SchemaUnavailable = 'openapi.schema.unavailable';
    case OutputUnwritable = 'openapi.output.unwritable';
    case OutputOutOfDate = 'openapi.output.out_of_date';

    public function owner(): string
    {
        return 'charta/core';
    }
}
