<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Authz;

/**
 * The outcome of {@see Authorizer::decide()}.
 */
final readonly class Decision
{
    public function __construct(
        public bool $allowed,
        public DecisionReason $reason,
    ) {}

    public static function granted(): self
    {
        return new self(true, DecisionReason::Granted);
    }

    public static function denied(DecisionReason $reason): self
    {
        if ($reason === DecisionReason::Granted) {
            throw new \InvalidArgumentException('A denial cannot have the reason "granted".');
        }

        return new self(false, $reason);
    }
}
