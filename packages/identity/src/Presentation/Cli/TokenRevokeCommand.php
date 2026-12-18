<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Application\AccessTokenService;
use ChartaVacua\Identity\IdentityErrorCode;
use ChartaVacua\Identity\IdentityException;
use ChartaVacua\Identity\IdentityModule;

/**
 * `user:token:revoke <token-id>`: operator recovery. Revokes a token by its ID (see `user:token:list`).
 */
final class TokenRevokeCommand extends TokenCommand
{
    public function name(): string
    {
        return 'user:token:revoke';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.token_revoke_summary', IdentityModule::OWNER, [
            new ArgumentDefinition('token-id', 'identity.cli.label.arg_token_id'),
        ]);
    }

    protected function execute(AccessTokenService $tokens, Input $input, Output $output): int
    {
        $text = (string) $input->argument('token-id');
        $id = Uuid::tryParse($text) ?? throw new IdentityException(IdentityErrorCode::TokenNotFound, 'The token does not exist.');
        $tokens->revokeById($id);
        $output->message(IdentityModule::OWNER, 'identity.cli.info.token_revoked', ['id' => $id->toString()]);

        return ExitCode::Success->value;
    }
}
