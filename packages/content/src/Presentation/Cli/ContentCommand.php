<?php

declare(strict_types=1);

namespace ChartaVacua\Content\Presentation\Cli;

use ChartaVacua\Cli\Command;
use ChartaVacua\Cli\CliErrorCode;
use ChartaVacua\Cli\Input;
use ChartaVacua\Cli\Output;
use ChartaVacua\Cli\UsageException;
use ChartaVacua\Content\Application\ContentUseCases;
use ChartaVacua\Content\Application\ValidationFailedException;
use ChartaVacua\Content\ContentModule;
use ChartaVacua\Database\Uuid;
use ChartaVacua\Identity\Auth\Principal;
use ChartaVacua\Kernel\Json\StrictJsonDecoder;

/**
 * Base of the `content:*` commands (ADR-024 section 7).
 *
 * The commands run the same use cases as the HTTP API. They build nothing at
 * registration: the use cases come from a provider that the module resolves at
 * the first run, so listing the commands needs no database.
 *
 * Failures: a bad command line is a {@see UsageException} (exit code 2). Any
 * other {@see \ChartaVacua\Kernel\Error\KernelException} (domain error, bad
 * JSON file, database error) reaches the dispatcher, which prints its stable
 * code and message on stderr and exits with 1 (ADR-022). A validation failure
 * first prints one `<pointer>: <code>` line per violation on stderr.
 */
abstract class ContentCommand implements Command
{
    /** Largest accepted input file: the document limit of ADR-006 plus room for the other members. */
    private const int MAX_INPUT_BYTES = 4_194_304;

    /**
     * @param \Closure(): ContentUseCases $useCases
     */
    public function __construct(private readonly \Closure $useCases) {}

    final public function run(Input $input, Output $output): int
    {
        try {
            return $this->execute($this->useCases->__invoke(), $input, $output);
        } catch (ValidationFailedException $e) {
            foreach ($e->violations as $violation) {
                $output->errorMessage(ContentModule::OWNER, 'content.cli.label.violation', ['pointer' => $violation->pointer === '' ? '/' : $violation->pointer, 'code' => $violation->code]);
            }

            throw $e;
        }
    }

    /**
     * The principal of every CLI action: the operator (ADR-026 section 3). It holds every active permission, so the commands
     * never meet a denial; shell access is the trust boundary. Its actor and author id are stored as NULL, never as the nil UUID.
     */
    protected static function operator(): Principal
    {
        return Principal::operator();
    }

    abstract protected function execute(ContentUseCases $useCases, Input $input, Output $output): int;

    /**
     * @throws UsageException `cli.usage.invalid_option_value` when the text is not a canonical UUID
     */
    protected static function id(Input $input, string $argument): Uuid
    {
        return Uuid::tryParse((string) $input->argument($argument))
            ?? throw new UsageException(CliErrorCode::InvalidOptionValue, ['name' => $argument]);
    }

    /**
     * Reads the required `--lock-version` option.
     *
     * @throws UsageException
     */
    protected static function lockVersion(Input $input): int
    {
        $text = $input->option('lock-version');
        if ($text === null) {
            throw new UsageException(CliErrorCode::MissingArgument, ['name' => '--lock-version']);
        }
        if (preg_match('/\A(?:0|[1-9][0-9]{0,17})\z/D', $text) !== 1) {
            throw new UsageException(CliErrorCode::InvalidOptionValue, ['name' => '--lock-version']);
        }

        return (int) $text;
    }

    /**
     * Reads a JSON request body with the strict decoder (ADR-019: no duplicate keys).
     *
     * @throws \ChartaVacua\Kernel\Json\InvalidJson when the file is missing, too large or not valid JSON
     */
    protected static function readJson(Input $input, string $argument): mixed
    {
        return (new StrictJsonDecoder(self::MAX_INPUT_BYTES, 256))->decodeFile((string) $input->argument($argument));
    }

    protected static function time(\DateTimeImmutable $time): string
    {
        return $time->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }
}
