<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Identity\Application\RoleService;
use ChartaVacua\Identity\Auth\Principal;

/**
 * Base of the role commands (ADR-026 section 3). They act as the operator principal: shell access is the trust boundary.
 * The service still authorizes `identity.role.manage`, which the operator holds. Failures are
 * {@see \ChartaVacua\Identity\IdentityException}s that the dispatcher prints with their stable code.
 */
abstract class RoleCommand implements Command
{
    /**
     * @param \Closure(): RoleService $roles
     */
    public function __construct(private readonly \Closure $roles) {}

    final public function run(Input $input, Output $output): int
    {
        return $this->execute($this->roles->__invoke(), Principal::operator(), $input, $output);
    }

    abstract protected function execute(RoleService $roles, Principal $operator, Input $input, Output $output): int;
}
