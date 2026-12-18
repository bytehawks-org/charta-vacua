<?php

declare(strict_types=1);

namespace ChartaVacua\Identity\Presentation\Cli;

use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Cli\OptionDefinition;
use ChartaVacua\Cli\UsageException;
use ChartaVacua\Cli\CliErrorCode;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Audit\AuditFilter;
use ChartaVacua\Identity\Audit\AuditQueryService;
use ChartaVacua\Identity\Audit\AuditView;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Identity\IdentityModule;

/**
 * `audit:list`: the merged audit log as JSON lines, newest first (ADR-026 section 4). One JSON object per entry
 * (the shape of `GET /api/v1/audit`). When another page exists, the last line is `{"nextCursor":"..."}`.
 * The command acts as the operator principal: shell access is the trust boundary.
 */
final class AuditListCommand implements Command
{
    /**
     * @param \Closure(): AuditQueryService $audit
     */
    public function __construct(private readonly \Closure $audit) {}

    public function name(): string
    {
        return 'audit:list';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition('identity.cli.label.audit_list_summary', IdentityModule::OWNER, [], [
            new OptionDefinition('owner', 'identity.cli.label.opt_audit_owner', true),
            new OptionDefinition('actor', 'identity.cli.label.opt_audit_actor', true),
            new OptionDefinition('resource-type', 'identity.cli.label.opt_audit_resource_type', true),
            new OptionDefinition('resource-id', 'identity.cli.label.opt_audit_resource_id', true),
            new OptionDefinition('action', 'identity.cli.label.opt_audit_action', true),
            new OptionDefinition('from', 'identity.cli.label.opt_audit_from', true),
            new OptionDefinition('to', 'identity.cli.label.opt_audit_to', true),
            new OptionDefinition('limit', 'identity.cli.label.opt_audit_limit', true),
            new OptionDefinition('cursor', 'identity.cli.label.opt_audit_cursor', true),
        ]);
    }

    public function run(Input $input, Output $output): int
    {
        $limit = $input->option('limit');
        if ($limit !== null && preg_match('/\A[0-9]{1,9}\z/D', $limit) !== 1) {
            throw new UsageException(CliErrorCode::InvalidOptionValue, ['name' => '--limit']);
        }
        $actorText = $input->option('actor');
        $actor = $actorText === null ? null : (Uuid::tryParse($actorText) ?? throw new UsageException(CliErrorCode::InvalidOptionValue, ['name' => '--actor']));
        $filter = new AuditFilter(
            $input->option('owner'),
            $actor,
            $input->option('resource-type'),
            $input->option('resource-id'),
            $input->option('action'),
            self::time($input, 'from'),
            self::time($input, 'to'),
            $limit === null ? null : (int) $limit,
            $input->option('cursor'),
        );

        $page = ($this->audit)()->list(Principal::operator(), $filter);
        foreach ($page->items as $item) {
            $output->line(json_encode(AuditView::entry($item['owner'], $item['entry']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        if ($page->nextCursor !== null) {
            $output->line(json_encode(['nextCursor' => $page->nextCursor], JSON_THROW_ON_ERROR));
        }

        return ExitCode::Success->value;
    }

    private static function time(Input $input, string $name): ?\DateTimeImmutable
    {
        $text = $input->option($name);
        if ($text === null) {
            return null;
        }

        $time = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $text);

        return $time === false ? throw new UsageException(CliErrorCode::InvalidOptionValue, ['name' => '--' . $name]) : $time;
    }
}
