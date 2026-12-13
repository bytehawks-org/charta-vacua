<?php

declare(strict_types=1);

namespace ChartaVacua\OpenApi;

use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\CommandDefinition;
use ChartaVacua\Cli\ExitCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\OptionDefinition;
use ChartaVacua\Cli\Output;

/**
 * Command `openapi:generate [--output=<path>] [--check]` (ADR-010 revision 2).
 *
 * It writes the assembled and validated document, by default
 * `docs/api/openapi.json` in the project root. A relative `--output` is
 * relative to the project root. With `--check` it writes nothing and fails
 * with exit code 1 when the file differs from the generated text or is missing.
 * The command boots no module and reads no configuration.
 */
final class GenerateCommand implements Command
{
    public const string DEFAULT_OUTPUT = 'docs/api/openapi.json';

    public function __construct(
        private readonly DocumentGenerator $generator,
        private readonly string $projectRoot,
    ) {}

    public function name(): string
    {
        return 'openapi:generate';
    }

    public function definition(): CommandDefinition
    {
        return new CommandDefinition(
            'core.cli.label.openapi_generate_summary',
            options: [
                new OptionDefinition('output', 'core.cli.label.option_output', takesValue: true),
                new OptionDefinition('check', 'core.cli.label.option_check'),
            ],
        );
    }

    public function run(Input $input, Output $output): int
    {
        $given = $input->option('output') ?? self::DEFAULT_OUTPUT;
        $path = str_starts_with($given, '/') ? $given : rtrim($this->projectRoot, '/') . '/' . $given;
        $text = $this->generator->generate();

        if ($input->has('check')) {
            $current = is_file($path) ? file_get_contents($path) : false;
            if ($current !== $text) {
                throw new OpenApiException(OpenApiErrorCode::OutputOutOfDate, 'The OpenAPI document is out of date.', ['file' => $given]);
            }
            $output->message('charta/core', 'core.cli.info.openapi_up_to_date', ['path' => $given]);

            return ExitCode::Success->value;
        }

        $dir = dirname($path);
        if ((!is_dir($dir) && !@mkdir($dir, 0o775, true) && !is_dir($dir)) || @file_put_contents($path, $text) === false) {
            throw new OpenApiException(OpenApiErrorCode::OutputUnwritable, 'The output file cannot be written.', ['file' => $given]);
        }
        $output->message('charta/core', 'core.cli.info.openapi_written', ['path' => $given]);

        return ExitCode::Success->value;
    }
}
