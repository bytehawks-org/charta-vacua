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
 * | `reset.invalid_token`, `audit.invalid_cursor`, `audit.invalid_limit` | 400 |
 * | `auth.reauthentication_required`                         | 403    |
 * | `access.denied`, `mfa.enrolment_required`                 | 403    |
 * | `token.not_found`, `role.not_found`, `user.not_found`    | 404    |
 * | `user.username_taken`, `user.email_taken`, `user.disabled`, `role.last_admin` | 409 |
 * | `user.invalid_username`, `invalid_email`, `invalid_display_name`, `invalid_filter`, `user.self_disable`, `role.unknown` | 422 |
 * | `mfa.invalid_code` (login step; 422 with a field error elsewhere, see `$invalidCodeStatus`) | 401 |
 * | `mfa.already_enabled`, `mfa.not_enrolled`, `mfa.not_pending` | 409 |
 * | `token.invalid_name`, `invalid_expiry`, `invalid_permission`, `audit.invalid_filter` | 422 |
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
            IdentityErrorCode::ResetInvalidToken, IdentityErrorCode::AuditInvalidCursor, IdentityErrorCode::AuditInvalidLimit => 400,
            IdentityErrorCode::AuthReauthenticationRequired, IdentityErrorCode::AccessDenied, IdentityErrorCode::MfaEnrolmentRequired => 403,
            IdentityErrorCode::TokenNotFound, IdentityErrorCode::RoleNotFound, IdentityErrorCode::UserNotFound => 404,
            IdentityErrorCode::UserUsernameTaken, IdentityErrorCode::UserEmailTaken, IdentityErrorCode::UserDisabled, IdentityErrorCode::RoleLastAdmin => 409,
            IdentityErrorCode::UserInvalidUsername, IdentityErrorCode::UserInvalidEmail, IdentityErrorCode::UserInvalidDisplayName, IdentityErrorCode::UserInvalidFilter,
            IdentityErrorCode::UserSelfDisable, IdentityErrorCode::RoleUnknown => 422,
            IdentityErrorCode::TokenInvalidName, IdentityErrorCode::TokenInvalidExpiry, IdentityErrorCode::TokenInvalidPermission, IdentityErrorCode::AuditInvalidFilter => 422,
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
            $field = $e->context()['field'] ?? match ($e->identityCode) {
                IdentityErrorCode::UserInvalidUsername => 'username',
                IdentityErrorCode::UserInvalidEmail => 'email',
                IdentityErrorCode::UserInvalidDisplayName => 'displayName',
                IdentityErrorCode::UserSelfDisable => 'status',
                default => null,
            };
            $errors = is_string($field) ? [new FieldError('/' . $field, $e->identityCode)] : [];
        }

        return new HttpProblem($status, $e->identityCode, 'Identity request failed.', $errors, previous: $e);
    }
}
