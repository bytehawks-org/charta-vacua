<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Configuration;

use ChartaVacua\Kernel\Error\KernelException;

/**
 * Raised when the configuration is invalid. It carries every violation found,
 * so an operator can fix all problems in one pass (fail fast, but complete).
 *
 * The message has one line per violation with code, key and source. It never
 * contains a value, secret or not, because messages reach logs and consoles.
 */
final class InvalidConfiguration extends KernelException
{
    /**
     * @param list<ConfigViolation> $violations at least one violation
     */
    public function __construct(public readonly array $violations)
    {
        $lines = ['Invalid configuration:'];
        foreach ($violations as $violation) {
            $lines[] = sprintf(
                '%s key=%s source=%s',
                $violation->code->value,
                $violation->key,
                $violation->source->value ?? 'none',
            );
        }
        parent::__construct(
            ConfigErrorCode::Invalid,
            implode("\n", $lines),
            ['violations' => count($violations)],
        );
    }
}
