<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Identity\Application\IdentityUseCases;
use ChartaVacua\Identity\IdentityModule;
use ChartaVacua\Identity\PasswordPolicyException;

/**
 * Base of the `user:*` emergency commands (ADR-025 section 2). Shell access
 * to the server is the trust boundary: the commands work without the API.
 *
 * Like the content commands, they get the use cases from a provider that
 * the module resolves at the first run, so listing the commands opens no connection.
 *
 * Failures: a bad command line is a {@see \ChartaVacua\Cli\UsageException} (exit 2).
 * Any other {@see \ChartaVacua\Kernel\Error\KernelException} reaches the
 * dispatcher, which prints its stable code and message on stderr and exits
 * with 1. A password policy failure first prints one line per violated rule.
 * Output never holds a password; a reset token is printed only by the command that issues it.
 */
abstract class UserCommand implements Command
{
    /**
     * @param \Closure(): IdentityUseCases $useCases
     */
    public function __construct(
        private readonly \Closure $useCases,
        protected readonly PasswordSource $passwords = new StdinPasswordSource(),
    ) {}

    final public function run(Input $input, Output $output): int
    {
        try {
            return $this->execute($this->useCases->__invoke(), $input, $output);
        } catch (PasswordPolicyException $e) {
            foreach ($e->violations as $violation) {
                $output->errorMessage(IdentityModule::OWNER, 'identity.cli.label.violation', ['code' => $violation->value]);
            }

            throw $e;
        }
    }

    abstract protected function execute(IdentityUseCases $useCases, Input $input, Output $output): int;

    protected static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * Prints a reset token and its expiry.
     */
    protected static function printToken(Output $output, \ChartaVacua\Identity\Application\IssuedResetToken $token): void
    {
        $output->message(IdentityModule::OWNER, 'identity.cli.info.reset_token', ['token' => $token->token]);
        $output->message(IdentityModule::OWNER, 'identity.cli.info.reset_expires', ['expires' => self::time($token->expiresAt)]);
    }
}
