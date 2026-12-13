<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Application;

use ChartaVacua\Content\ContentErrorCode;
use ChartaVacua\Kernel\Error\KernelException;

/**
 * A content request did not pass validation (`content.validation.failed`).
 *
 * It carries every violation found, as codes and JSON pointers only, so a
 * client sees all problems at once. It never holds a submitted value.
 */
final class ValidationFailedException extends KernelException
{
    /**
     * @param list<ContentViolation> $violations at least one
     */
    public function __construct(public readonly array $violations)
    {
        parent::__construct(ContentErrorCode::ValidationFailed, 'The content request is not valid.', ['violations' => count($violations)]);
    }
}
