<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\ArgumentDefinition;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Identity\Application\AccessTokenService;
use ChartaVacua\Identity\IdentityModule;

/**
 * `user:token:list <username>`: the tokens of a user, revoked ones included, tab-separated.
 */
final class TokenListCommand extends TokenCommand
{
    public function name(): string
    {
        return 'user:token:list';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.token_list_summary', IdentityModule::OWNER, [
            new ArgumentDefinition('username', 'identity.cli.label.arg_username'),
        ]);
    }

    protected function execute(AccessTokenService $tokens, Input $input, Output $output): int
    {
        $items = $tokens->listForUsername((string) $input->argument('username'));
        if ($items === []) {
            $output->message(IdentityModule::OWNER, 'identity.cli.info.no_tokens');

            return ExitCode::Success->value;
        }
        $output->line(implode("\t", array_map(
            static fn(string $key): string => $output->text(IdentityModule::OWNER, 'identity.cli.label.' . $key),
            ['column_id', 'column_name', 'column_prefix', 'column_expires', 'column_last_used', 'column_revoked'],
        )));
        $time = static fn(?\DateTimeImmutable $t): string => $t === null ? '' : $t->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        foreach ($items as $token) {
            $output->line(implode("\t", [$token->id->toString(), $token->name, $token->prefix, $time($token->expiresAt), $time($token->lastUsedAt), $time($token->revokedAt)]));
        }

        return ExitCode::Success->value;
    }
}
