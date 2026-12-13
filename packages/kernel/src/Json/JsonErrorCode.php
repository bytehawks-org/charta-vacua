<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Json;

/**
 * Stable, language-independent error codes for strict JSON decoding.
 */
enum JsonErrorCode: string
{
    case TooLarge = 'kernel.json.too_large';
    case InvalidUtf8 = 'kernel.json.invalid_utf8';
    case ByteOrderMark = 'kernel.json.bom';
    case Syntax = 'kernel.json.syntax';
    case DuplicateKey = 'kernel.json.duplicate_key';
    case TooDeep = 'kernel.json.too_deep';
    case Unreadable = 'kernel.json.unreadable';
}
