<?php

declare(strict_types=1);

/**
 * Authorization matrix (ADR-026 section 3, ADR-010): one entry per route operationId.
 *
 * - `public`: no authentication needed.
 * - `authenticated`: self-service, any authenticated principal (the operation acts on the caller only).
 * - `['permission' => ..., 'allowedRole' => ..., 'deniedRole' => ...]`: protected by a permission. The integration
 *   runner calls the operation as a user with `allowedRole` (not 401 and not 403) and with `deniedRole` (403 or 404).
 *
 * `deniedRole` may be `none`: a user without any role. An optional `deniedStatus` replaces 403/404 as the expected
 * denied answer (a list with no read scope answers 200 with an empty page, ADR-027).
 * `pending` lists operations that are not authorized yet. It stays empty since E15_T004.
 *
 * @return array{operations: array<string, string|array{permission: string, allowedRole: string, deniedRole: string, deniedStatus?: int}>, pending: list<string>}
 */
return [
    'operations' => [
        'core.readyz' => 'public',
        'core.api_docs.document' => ['permission' => 'core.api_docs.read', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'core.api_docs.page' => ['permission' => 'core.api_docs.read', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'core.api_docs.bundle' => ['permission' => 'core.api_docs.read', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'core.api_docs.stylesheet' => ['permission' => 'core.api_docs.read', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'core.api_docs.initializer' => ['permission' => 'core.api_docs.read', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'identity.login' => 'public',
        'identity.password.reset' => 'public',
        'identity.session' => 'public',
        'identity.logout' => 'authenticated',
        'identity.logout_all' => 'authenticated',
        'identity.password.change' => 'authenticated',
        'identity.mfa.verify' => 'authenticated',
        'identity.mfa.totp.begin' => 'authenticated',
        'identity.mfa.totp.confirm' => 'authenticated',
        'identity.mfa.totp.disable' => 'authenticated',
        'identity.mfa.recovery_codes.regenerate' => 'authenticated',
        'identity.token.list' => 'authenticated',
        'identity.token.create' => 'authenticated',
        'identity.token.revoke' => 'authenticated',
        'identity.audit.list' => ['permission' => 'identity.audit.read', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'identity.user.list' => ['permission' => 'identity.user.read', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'identity.user.get' => ['permission' => 'identity.user.read', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'identity.user.create' => ['permission' => 'identity.user.manage', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'identity.user.update' => ['permission' => 'identity.user.manage', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'identity.user.password_reset' => ['permission' => 'identity.user.manage', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'identity.user.roles.set' => ['permission' => 'identity.role.manage', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'identity.user.mfa.reset' => ['permission' => 'identity.user.manage', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'identity.user.token.list' => ['permission' => 'identity.token.manage', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'identity.user.token.revoke' => ['permission' => 'identity.token.manage', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'identity.role.list' => ['permission' => 'identity.user.read', 'allowedRole' => 'admin', 'deniedRole' => 'editor'],
        'content.type.list' => ['permission' => 'content.item.read', 'allowedRole' => 'reader', 'deniedRole' => 'none'],
        'content.list' => ['permission' => 'content.item.read', 'allowedRole' => 'reader', 'deniedRole' => 'none', 'deniedStatus' => 200],
        'content.get' => ['permission' => 'content.item.read', 'allowedRole' => 'reader', 'deniedRole' => 'none'],
        'content.create' => ['permission' => 'content.item.create', 'allowedRole' => 'author', 'deniedRole' => 'reader'],
        'content.delete' => ['permission' => 'content.item.delete', 'allowedRole' => 'editor', 'deniedRole' => 'reader'],
        'content.revision.list' => ['permission' => 'content.draft.read', 'allowedRole' => 'editor', 'deniedRole' => 'reader'],
        'content.revision.get' => ['permission' => 'content.draft.read', 'allowedRole' => 'editor', 'deniedRole' => 'reader'],
        'content.revision.create' => ['permission' => 'content.item.update', 'allowedRole' => 'editor', 'deniedRole' => 'reader'],
        'content.publish' => ['permission' => 'content.item.publish', 'allowedRole' => 'editor', 'deniedRole' => 'author'],
        'content.unpublish' => ['permission' => 'content.item.publish', 'allowedRole' => 'editor', 'deniedRole' => 'author'],
        'content.preview' => ['permission' => 'content.draft.read', 'allowedRole' => 'editor', 'deniedRole' => 'reader'],
    ],
    'pending' => [],
];
