<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Identity\Application\AccessTokenService;

/**
 * Base of the operator commands for personal access tokens (ADR-025 section 5). Shell access is the trust
 * boundary, so they skip the recent-authentication rule. They never print a token string or a hash: only
 * the ID, name and 12-character prefix.
 */
abstract class TokenCommand implements Command
{
    /**
     * @param \Closure(): AccessTokenService $tokens
     */
    public function __construct(private readonly \Closure $tokens) {}

    final public function run(Input $input, Output $output): int
    {
        return $this->execute($this->tokens->__invoke(), $input, $output);
    }

    abstract protected function execute(AccessTokenService $tokens, Input $input, Output $output): int;
}
