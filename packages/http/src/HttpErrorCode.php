<?php

declare(strict_types=1);

namespace ChartaVacua\Http;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Stable, language-independent error codes of the HTTP layer (ADR-022).
 *
 * `Unavailable` keeps the ADR-022 code `kernel.unavailable`: no kernel enum
 * fits (the kernel has no notion of an HTTP 503), and the composition root
 * answers with it before the translator may exist. It lives here so that its
 * catalog message is covered by the repository catalog test.
 */
enum HttpErrorCode: string implements ErrorCode
{
    case BadRequest = 'http.bad_request';
    case NotFound = 'http.not_found';
    case MethodNotAllowed = 'http.method_not_allowed';
    case PayloadTooLarge = 'http.payload_too_large';
    case ApiDisabled = 'http.api_disabled';
    case UnsupportedMediaType = 'http.unsupported_media_type';
    case PreconditionRequired = 'http.precondition_required';
    case InternalError = 'http.internal_error';
    case Unavailable = 'kernel.unavailable';
    case RouteInvalid = 'http.route.invalid';
    case RouteInvalidTemplate = 'http.route.invalid_template';
    case RouteDuplicate = 'http.route.duplicate';
    case RouteDuplicateOperation = 'http.route.duplicate_operation';
    case RouteHandlerInvalid = 'http.route.handler_invalid';

    public function owner(): string
    {
        return 'charta/core';
    }
}
