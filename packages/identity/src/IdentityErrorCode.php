<?php

declare(strict_types=1);

namespace ChartaVacua\Identity;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Stable error codes of the identity module (ADR-025).
 *
 * The first segment of a value is the component. The message of a code is in
 * the `charta/identity` catalogs under the key derived by `MessageKey::forError`,
 * for example `identity.identity.error.user_not_found`.
 *
 * `AuthInvalidCredentials` covers an unknown user, a wrong password, a disabled user and a user without a
 * password on purpose: the caller must not learn which case it was.
 * `TokenInvalid` covers a malformed, unknown, expired and revoked token and a token of a disabled user, for the same reason.
 * `MfaInvalidCode` covers a wrong, expired, replayed or malformed TOTP code and an unknown or used recovery code, for the same reason.
 * `MfaSecretUnreadable` is a server-side failure (the stored secret cannot be decrypted, for example after a change of `app.secret_key`); it has no HTTP mapping, so
 * the caller gets a plain 500, and the operator recovers with `user:mfa:reset`.
 * `ResetInvalidToken` covers an unknown, an expired and a used token on
 * purpose: the caller must not learn which case it was.
 */
enum IdentityErrorCode: string implements ErrorCode
{
    case UserNotFound = 'identity.user.not_found';
    case UserUsernameTaken = 'identity.user.username_taken';
    case UserEmailTaken = 'identity.user.email_taken';
    case UserInvalidUsername = 'identity.user.invalid_username';
    case UserInvalidEmail = 'identity.user.invalid_email';
    case UserInvalidDisplayName = 'identity.user.invalid_display_name';
    case UserDisabled = 'identity.user.disabled';
    case ResetInvalidToken = 'identity.reset.invalid_token';
    case PasswordTooShort = 'identity.password.too_short';
    case PasswordTooLong = 'identity.password.too_long';
    case PasswordEqualsUsername = 'identity.password.equals_username';
    case PasswordInvalidEncoding = 'identity.password.invalid_encoding';
    case PasswordCurrentInvalid = 'identity.password.current_invalid';
    case AuthInvalidCredentials = 'identity.auth.invalid_credentials';
    case AuthThrottled = 'identity.auth.throttled';
    case AuthRequired = 'identity.auth.required';
    case AuthAmbiguousCredentials = 'identity.auth.ambiguous_credentials';
    case AuthSessionRequired = 'identity.auth.session_required';
    case AuthMfaRequired = 'identity.auth.mfa_required';
    case AuthReauthenticationRequired = 'identity.auth.reauthentication_required';
    case MfaInvalidCode = 'identity.mfa.invalid_code';
    case MfaAlreadyEnabled = 'identity.mfa.already_enabled';
    case MfaNotEnrolled = 'identity.mfa.not_enrolled';
    case MfaNotPending = 'identity.mfa.not_pending';
    case MfaSecretUnreadable = 'identity.mfa.secret_unreadable';
    case TokenInvalid = 'identity.token.invalid';
    case TokenNotFound = 'identity.token.not_found';
    case TokenInvalidName = 'identity.token.invalid_name';
    case TokenInvalidExpiry = 'identity.token.invalid_expiry';
    case TokenInvalidPermission = 'identity.token.invalid_permission';
    case MfaEnrolmentRequired = 'identity.mfa.enrolment_required';
    case AccessDenied = 'identity.access.denied';
    case RoleNotFound = 'identity.role.not_found';
    case RoleInvalidPermission = 'identity.role.invalid_permission';
    case RoleUnknown = 'identity.role.unknown';
    case RoleLastAdmin = 'identity.role.last_admin';
    case UserSelfDisable = 'identity.user.self_disable';
    case UserInvalidFilter = 'identity.user.invalid_filter';
    case AuditInvalidCursor = 'identity.audit.invalid_cursor';
    case AuditInvalidLimit = 'identity.audit.invalid_limit';
    case AuditInvalidFilter = 'identity.audit.invalid_filter';
    case SessionExpired = 'identity.session.expired';
    case CsrfFailed = 'identity.csrf.failed';
    case ValidationFailed = 'identity.validation.failed';

    public function owner(): string
    {
        return IdentityModule::OWNER;
    }
}
