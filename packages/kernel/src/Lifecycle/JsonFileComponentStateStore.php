<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Lifecycle;

use ChartaVacua\Kernel\Json\InvalidJson;
use ChartaVacua\Kernel\Json\StrictJsonDecoder;
use ChartaVacua\Kernel\Module\ModuleId;

/**
 * M0 state store: one JSON file `<stateDir>/components.json`.
 *
 * Writes are read-modify-write under an exclusive `flock` on a separate lock
 * file; the new content goes to a temporary file in the same directory and is
 * moved with `rename`, so a reader never sees a partial file. Reads use the
 * strict decoder (duplicate keys are rejected) and need no lock.
 *
 * Fail closed: a missing file means "no states"; an existing file that is
 * empty, malformed or structurally wrong raises `kernel.state.corrupt`.
 *
 * File format: `{"version":1,"components":{"<id>":{"state":"enabled","reason":null,"changedAt":"<ATOM>"}}}`.
 */
final class JsonFileComponentStateStore implements ComponentStateStore
{
    public const string FILE = 'components.json';
    public const string LOCK_FILE = 'components.lock';

    private readonly string $file;
    private readonly string $lockFile;
    private readonly StrictJsonDecoder $decoder;

    public function __construct(private readonly string $stateDir)
    {
        $this->file = $stateDir . '/' . self::FILE;
        $this->lockFile = $stateDir . '/' . self::LOCK_FILE;
        $this->decoder = new StrictJsonDecoder();
    }

    public function all(): array
    {
        return $this->read();
    }

    public function get(string $id): ?ComponentRecord
    {
        return $this->read()[$id] ?? null;
    }

    public function save(ComponentRecord $record): void
    {
        $this->update($record, false, null);
    }

    public function compareAndSave(ComponentRecord $record, ?ComponentState $expected): void
    {
        $this->update($record, true, $expected);
    }

    /**
     * Read-modify-write under the exclusive lock; checks the expected state first when asked.
     */
    private function update(ComponentRecord $record, bool $compare, ?ComponentState $expected): void
    {
        self::ensureDirectory($this->stateDir);
        $lock = fopen($this->lockFile, 'c');
        if ($lock === false) {
            throw new StateException(StateErrorCode::Unwritable, 'State lock file cannot be opened.');
        }
        try {
            if (!flock($lock, LOCK_EX)) {
                throw new StateException(StateErrorCode::Unwritable, 'State lock cannot be acquired.');
            }
            $records = $this->read();
            if ($compare && ($records[$record->id] ?? null)?->state !== $expected) {
                throw new StateException(StateErrorCode::Conflict, 'Component state changed since it was read.', ['component' => $record->id]);
            }
            $records[$record->id] = $record;
            ksort($records, SORT_STRING);
            $this->write($records);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /**
     * Creates a directory with mode 0700 when it is missing.
     *
     * @throws StateException when it cannot be created
     */
    public static function ensureDirectory(string $dir): void
    {
        if (is_dir($dir)) {
            return;
        }
        // A concurrent process may create it between the check and mkdir().
        if (!@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new StateException(StateErrorCode::Unwritable, 'State directory cannot be created.');
        }
    }

    /**
     * @return array<string, ComponentRecord>
     */
    private function read(): array
    {
        if (!file_exists($this->file)) {
            return [];
        }
        try {
            $data = $this->decoder->decodeFile($this->file);
        } catch (InvalidJson $e) {
            throw new StateException(StateErrorCode::Corrupt, 'State file is unreadable or malformed.', ['json' => $e->errorCode()->value], $e);
        }

        return $this->hydrate($data);
    }

    /**
     * @return array<string, ComponentRecord>
     */
    private function hydrate(mixed $data): array
    {
        if (!is_array($data) || array_keys($data) !== ['version', 'components'] || $data['version'] !== 1 || !is_array($data['components'])) {
            throw self::corrupt('root');
        }
        $records = [];
        foreach ($data['components'] as $id => $entry) {
            $id = (string) $id;
            if (ModuleId::tryFrom($id) === null || !is_array($entry) || array_keys($entry) !== ['state', 'reason', 'changedAt']) {
                throw self::corrupt('entry');
            }
            $state = is_string($entry['state']) ? ComponentState::tryFrom($entry['state']) : null;
            $reason = $entry['reason'];
            $changedAt = is_string($entry['changedAt']) ? \DateTimeImmutable::createFromFormat(\DATE_ATOM, $entry['changedAt']) : false;
            if ($state === null || !($reason === null || is_string($reason)) || $changedAt === false) {
                throw self::corrupt('entry');
            }
            $records[$id] = new ComponentRecord($id, $state, $reason, $changedAt);
        }

        return $records;
    }

    private static function corrupt(string $where): StateException
    {
        return new StateException(StateErrorCode::Corrupt, 'State file has an invalid structure.', ['where' => $where]);
    }

    /**
     * @param array<string, ComponentRecord> $records
     */
    private function write(array $records): void
    {
        $components = [];
        foreach ($records as $id => $record) {
            $components[$id] = [
                'state' => $record->state->value,
                'reason' => $record->reasonCode,
                'changedAt' => $record->changedAt->format(\DATE_ATOM),
            ];
        }
        $json = json_encode(['version' => 1, 'components' => $components], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

        $tmp = sprintf('%s.%s.tmp', $this->file, bin2hex(random_bytes(6)));
        $written = @file_put_contents($tmp, $json);
        if ($written !== strlen($json) || !@chmod($tmp, 0600) || !@rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new StateException(StateErrorCode::Unwritable, 'State file cannot be written.');
        }
    }
}
