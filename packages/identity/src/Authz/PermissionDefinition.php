<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Authz;

use ChartaVacua\I18n\MessageKey;

/**
 * A permission that a module declares in the registry `auth.permissions` (ADR-026 section 1).
 *
 * The permission is `<module>.<resource>.<action>`; its first segment is the module segment of the owner
 * (the rule that derives error codes and message keys, ADR-021 revision 2). The label key names a message in the
 * owner's catalogs. The constructor does not check the owner segment, because it has no registry context:
 * {@see PermissionRegistry::build()} does, against the contributing module.
 */
final readonly class PermissionDefinition
{
    public const string PATTERN = '/\A[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\.[a-z][a-z0-9_]*\z/D';

    /**
     * @throws \InvalidArgumentException when the permission or the label key has an invalid format
     */
    public function __construct(
        public string $permission,
        public string $owner,
        public string $labelKey,
    ) {
        if (preg_match(self::PATTERN, $permission) !== 1 || strlen($permission) > 128) {
            throw new \InvalidArgumentException('Invalid permission format.');
        }
        if (!MessageKey::isValid($labelKey)) {
            throw new \InvalidArgumentException('Invalid permission label key.');
        }
    }

    public static function isValidFormat(string $permission): bool
    {
        return preg_match(self::PATTERN, $permission) === 1 && strlen($permission) <= 128;
    }

    /** The module segment of the permission (its first part). */
    public function moduleSegment(): string
    {
        return explode('.', $this->permission)[0];
    }
}
