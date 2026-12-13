<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

/**
 * One validation failure of a content request: a stable code and the RFC 6901
 * JSON pointer into the request body (for example `/fields/summary` or
 * `/document/blocks/0/attrs/level`). It never carries the submitted value.
 *
 * The `code` is a string and not a kernel error code: it is one of
 * {@see \ChartaVacua\Content\Domain\Type\FieldViolationCode},
 * {@see \ChartaVacua\Content\Document\DocumentViolationCode} or {@see self::INPUT_*}.
 */
final readonly class ContentViolation
{
    public const string INPUT_REQUIRED = 'input.required';
    public const string INPUT_TYPE = 'input.type';
    public const string INPUT_UNKNOWN_KEY = 'input.unknown_key';
    public const string INPUT_EMPTY = 'input.empty';
    public const string INPUT_TOO_LONG = 'input.too_long';
    public const string INPUT_FORMAT = 'input.format';
    public const string BLOCK_NOT_ALLOWED = 'document.block.not_allowed_in_type';

    public function __construct(
        public string $code,
        public string $pointer,
    ) {}
}
