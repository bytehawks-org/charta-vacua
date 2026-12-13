<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Raised when a manifest is rejected. It carries every violation found.
 *
 * The message holds the source name, the module ID (when it is valid) and
 * violation codes with key names. It never holds a manifest value. Key names
 * come from untrusted files, so they are cut and stripped of control bytes.
 */
final class InvalidManifest extends KernelException
{
    private const int MAX_KEY_IN_MESSAGE = 80;

    /**
     * @param list<ManifestViolation> $violations at least one violation
     * @param string|null $moduleId the ID when it was readable and valid
     */
    public function __construct(
        public readonly array $violations,
        public readonly string $sourceName,
        public readonly ?string $moduleId = null,
        ?\Throwable $previous = null,
    ) {
        $lines = [sprintf('Invalid manifest %s (module %s):', self::clean($sourceName), $moduleId ?? 'unknown')];
        foreach ($violations as $violation) {
            $lines[] = sprintf('%s key=%s', $violation->code->value, self::clean($violation->key));
        }
        parent::__construct(
            ManifestErrorCode::Invalid,
            implode("\n", $lines),
            ['violations' => count($violations)],
            $previous,
        );
    }

    private static function clean(string $text): string
    {
        $text = preg_replace('/[^\x20-\x7E]/', '?', $text) ?? '?';

        return strlen($text) > self::MAX_KEY_IN_MESSAGE ? substr($text, 0, self::MAX_KEY_IN_MESSAGE) . '...' : $text;
    }
}
