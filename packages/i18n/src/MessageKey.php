<?php

declare(strict_types=1);

namespace ChartaVacua\I18n;

use ChartaVacua\Kernel\Error\ErrorCode;

/**
 * Message key local to an owner (ADR-021 revision 2): exactly four segments,
 * `<module>.<component>.<kind>.<id>`, each `[a-z0-9_]+`, at most 128 bytes.
 * The kind is `info`, `warning`, `error` or `label`. Example:
 * `core.cli.info.component_enabled`.
 *
 * The derivation of error keys lives here too, so that the translator and the
 * tests use one rule: an error code `<component>.<s1>...<sN>` maps to
 * `<module>.<component>.error.<s1>_..._<sN>`.
 */
final readonly class MessageKey implements \Stringable
{
    public const int MAX_LENGTH = 128;

    public const string KIND_INFO = 'info';
    public const string KIND_WARNING = 'warning';
    public const string KIND_ERROR = 'error';
    public const string KIND_LABEL = 'label';

    private const string PATTERN = '/\A[a-z0-9_]+\.[a-z0-9_]+\.(?:info|warning|error|label)\.[a-z0-9_]+\z/D';

    /**
     * Returns the module segment of an owner ID: the name part with `-`
     * replaced by `_` (`acme/blog-tools` becomes `blog_tools`).
     */
    public static function moduleSegment(string $owner): string
    {
        $slash = strrpos($owner, '/');
        $name = $slash === false ? $owner : substr($owner, $slash + 1);

        return str_replace('-', '_', $name);
    }

    /**
     * Derives the message key of an error code, owned by `$code->owner()`.
     *
     * @throws \InvalidArgumentException when the derived key is not valid
     */
    public static function forError(ErrorCode $code): string
    {
        $parts = explode('.', (string) $code->value);
        $component = array_shift($parts);
        $key = self::moduleSegment($code->owner()) . '.' . $component . '.' . self::KIND_ERROR . '.' . implode('_', $parts);

        if (!self::isValid($key)) {
            throw new \InvalidArgumentException('The error code does not derive a valid message key.');
        }

        return $key;
    }

    /**
     * @throws \InvalidArgumentException when the value is not a valid key
     */
    public function __construct(public string $value)
    {
        if (!self::isValid($value)) {
            throw new \InvalidArgumentException('Invalid message key.');
        }
    }

    public static function tryFrom(string $value): ?self
    {
        return self::isValid($value) ? new self($value) : null;
    }

    public static function isValid(string $value): bool
    {
        return strlen($value) <= self::MAX_LENGTH && preg_match(self::PATTERN, $value) === 1;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
