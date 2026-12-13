<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

/**
 * Module identifier `vendor/name`.
 *
 * Each side matches `[a-z0-9]+(-[a-z0-9]+)*` and has at most 64 characters.
 * The vendor `charta` is reserved for core modules; the value object does not
 * enforce that, because core status comes from the composition root.
 */
final readonly class ModuleId implements \Stringable
{
    public const string RESERVED_VENDOR = 'charta';
    public const int MAX_SIDE_LENGTH = 64;

    private const string SIDE_PATTERN = '[a-z0-9]+(?:-[a-z0-9]+)*';

    public string $vendor;
    public string $name;

    /**
     * @throws \InvalidArgumentException when the value is not a valid module ID
     */
    public function __construct(public string $value)
    {
        $parts = self::split($value);
        if ($parts === null) {
            throw new \InvalidArgumentException('Invalid module ID.');
        }
        [$this->vendor, $this->name] = $parts;
    }

    /**
     * Returns the ID or null when the string is not a valid module ID.
     */
    public static function tryFrom(string $value): ?self
    {
        return self::split($value) === null ? null : new self($value);
    }

    public function __toString(): string
    {
        return $this->value;
    }

    /**
     * @return array{string, string}|null
     */
    private static function split(string $value): ?array
    {
        $pattern = '/\A(' . self::SIDE_PATTERN . ')\/(' . self::SIDE_PATTERN . ')\z/D';
        if (preg_match($pattern, $value, $m) !== 1) {
            return null;
        }
        if (strlen($m[1]) > self::MAX_SIDE_LENGTH || strlen($m[2]) > self::MAX_SIDE_LENGTH) {
            return null;
        }

        return [$m[1], $m[2]];
    }
}
