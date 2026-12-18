<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Http;

use ChartaVacua\Http\FieldError;
use ChartaVacua\Http\HttpProblem;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\PasswordPolicyException;
use ChartaVacua\Identity\ThrottledException;

/**
 * Maps identity failures to HTTP problems (ADR-022 section 3, ADR-025).
 *
 * | Failure                                                  | Status |
 * |----------------------------------------------------------|--------|
 * | `auth.invalid_credentials`, `auth.required`              | 401    |
 * | `auth.throttled` (with `Retry-After`)                    | 429    |
 * | `reset.invalid_token`                                    | 400    |
 * | `auth.reauthentication_required`                         | 403    |
 * | `token.not_found`                                        | 404    |
 * | `mfa.invalid_code` (login step; 422 with a field error elsewhere, see `$invalidCodeStatus`) | 401 |
 * | `mfa.already_enabled`, `mfa.not_enrolled`, `mfa.not_pending` | 409 |
 * | `token.invalid_name`, `invalid_expiry`, `invalid_permission` | 422 |
 * | password policy codes, `password.current_invalid`        | 422    |
 *
 * Any other code returns null: it is not a client error, and the error middleware answers 500 without details.
 * Field errors hold a JSON pointer and a stable code, never a submitted value.
 */
final class AuthProblems
{
    private function __construct() {}

    /**
     * @param string $passwordField JSON pointer of the field that holds the password a policy violation names
     * @param int $invalidCodeStatus status of `identity.mfa.invalid_code`: 401 for the login step, 422 for the calls of a signed-in user
     *                               (a 401 there would look like a lost session to a client)
     */
    public static function from(\Throwable $e, string $passwordField = '/newPassword', int $invalidCodeStatus = 401): ?HttpProblem
    {
        if ($e instanceof ThrottledException) {
            return new HttpProblem(429, $e->identityCode, 'Too many failed attempts.', headers: ['Retry-After' => (string) max(1, $e->retryAfter)], previous: $e);
        }
        if ($e instanceof PasswordPolicyException) {
            return new HttpProblem(422, $e->identityCode, 'The password does not meet the policy.', array_map(
                static fn(IdentityErrorCode $code): FieldError => new FieldError($passwordField, $code),
                $e->violations,
            ), previous: $e);
        }
        if (!$e instanceof IdentityException) {
            return null;
        }
        $status = match ($e->identityCode) {
            IdentityErrorCode::AuthInvalidCredentials, IdentityErrorCode::AuthRequired => 401,
            IdentityErrorCode::ResetInvalidToken => 400,
            IdentityErrorCode::AuthReauthenticationRequired => 403,
            IdentityErrorCode::TokenNotFound => 404,
            IdentityErrorCode::TokenInvalidName, IdentityErrorCode::TokenInvalidExpiry, IdentityErrorCode::TokenInvalidPermission => 422,
            IdentityErrorCode::PasswordCurrentInvalid => 422,
            IdentityErrorCode::MfaInvalidCode => $invalidCodeStatus,
            IdentityErrorCode::MfaAlreadyEnabled, IdentityErrorCode::MfaNotEnrolled, IdentityErrorCode::MfaNotPending => 409,
            default => null,
        };
        if ($status === null) {
            return null;
        }
        $errors = [];
        if ($e->identityCode === IdentityErrorCode::PasswordCurrentInvalid) {
            $errors = [new FieldError('/currentPassword', $e->identityCode)];
        } elseif ($status === 422) {
            $field = $e->context()['field'] ?? null;
            $errors = is_string($field) ? [new FieldError('/' . $field, $e->identityCode)] : [];
        }

        return new HttpProblem($status, $e->identityCode, 'Identity request failed.', $errors, previous: $e);
    }
}
