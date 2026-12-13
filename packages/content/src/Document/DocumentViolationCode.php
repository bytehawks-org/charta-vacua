<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Document;

/**
 * Stable codes of document validation violations (ADR-006).
 *
 * These are not kernel error codes. A caller maps a list of violations to the
 * `errors` member of a 422 response: code and JSON pointer only, never a value
 * (ADR-022). The string values are part of the public contract.
 */
enum DocumentViolationCode: string
{
    case EnvelopeNotObject = 'document.envelope.not_object';
    case EnvelopeUnknownKey = 'document.envelope.unknown_key';
    case EnvelopeFormat = 'document.envelope.format';
    case EnvelopeVersion = 'document.envelope.version';
    case EnvelopeBlocks = 'document.envelope.blocks';

    case LimitSize = 'document.limit.size';
    case LimitBlocks = 'document.limit.blocks';
    case LimitDepth = 'document.limit.depth';
    case LimitSpans = 'document.limit.spans';
    case LimitViolations = 'document.limit.violations';

    case NumberFloat = 'document.number.float';
    case NumberOutOfRange = 'document.number.out_of_range';
    case StringInvalidUtf8 = 'document.string.invalid_utf8';

    case BlockNotObject = 'document.block.not_object';
    case BlockUnknownKey = 'document.block.unknown_key';
    case BlockInvalidId = 'document.block.invalid_id';
    case BlockDuplicateId = 'document.block.duplicate_id';
    case BlockInvalidType = 'document.block.invalid_type';
    case BlockInvalidVersion = 'document.block.invalid_version';
    case BlockUnsupportedVersion = 'document.block.unsupported_version';
    case BlockAttrsNotObject = 'document.block.attrs_not_object';
    case BlockUnknownAttribute = 'document.block.unknown_attribute';
    case BlockMissingAttribute = 'document.block.missing_attribute';
    case BlockInvalidAttribute = 'document.block.invalid_attribute';
    case BlockMissingText = 'document.block.missing_text';
    case BlockTextNotAllowed = 'document.block.text_not_allowed';
    case BlockMissingChildren = 'document.block.missing_children';
    case BlockChildrenNotAllowed = 'document.block.children_not_allowed';
    case BlockChildNotAllowed = 'document.block.child_not_allowed';

    case SpanNotObject = 'document.span.not_object';
    case SpanUnknownKey = 'document.span.unknown_key';
    case SpanInvalid = 'document.span.invalid';
    case SpanUnknownNode = 'document.span.unknown_node';
    case SpanMarksNotAllowed = 'document.span.marks_not_allowed';

    case MarkNotObject = 'document.mark.not_object';
    case MarkUnknownKey = 'document.mark.unknown_key';
    case MarkInvalidType = 'document.mark.invalid_type';
    case MarkDuplicate = 'document.mark.duplicate';
    case MarkAttrsNotObject = 'document.mark.attrs_not_object';
    case MarkUnknownAttribute = 'document.mark.unknown_attribute';
    case MarkMissingAttribute = 'document.mark.missing_attribute';
    case MarkInvalidAttribute = 'document.mark.invalid_attribute';
    case MarkUnsafeUrl = 'document.mark.unsafe_url';
    case MarkInvalidLanguage = 'document.mark.invalid_language';
}
