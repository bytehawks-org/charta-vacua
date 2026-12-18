<?php

declare(strict_types=1);

namespace ChartaVacua\Identity;

/**
 * A password breaks the policy. The field errors are the violated rules, in
 * a fixed order; the error code of the exception is the first one.
 * The password itself is never in the exception.
 */
final class PasswordPolicyException extends IdentityException
{
    /**
     * @param non-empty-list<IdentityErrorCode> $violations
     */
    public function __construct(public readonly array $violations)
    {
        parent::__construct($violations[0], 'The password does not meet the policy.', ['violations' => count($violations)]);
    }
}
