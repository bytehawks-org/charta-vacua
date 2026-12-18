<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Application;

/**
 * The use cases of the identity module, for the module wiring and the CLI.
 */
final readonly class IdentityUseCases
{
    public function __construct(
        public CreateUser $createUser,
        public SetPassword $setPassword,
        public DisableUser $disableUser,
        public IssuePasswordResetToken $issueResetToken,
        public RedeemPasswordResetToken $redeemResetToken,
        public GetUser $getUser,
        public ListUsers $listUsers,
    ) {}
}
