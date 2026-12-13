<?php

declare(strict_types=1);

namespace ChartaVacua\Database\Migration;

use ChartaVacua\Database\MigrationErrorCode;
use ChartaVacua\Database\MigrationException;

/**
 * Reads and validates the migration files of one module (ADR-023 section 6).
 *
 * Rules: the name is `<NNNN>_<name>.sql` with four digits and `[a-z0-9_]+`;
 * versions start at 1 and increase by one (no gap, no duplicate); only the
 * directives `charta:no-transaction` and `charta:destructive` are known, and
 * only in the leading comment block. Hidden files (dot files) are ignored;
 * any other entry that does not match the pattern is an error, so a typo
 * never hides a migration. The SQL is never parsed.
 */
final class MigrationDiscovery
{
    private const string NAME_PATTERN = '/^(\d{4})_([a-z0-9_]+)\.sql$/D';

    /**
     * @return list<MigrationFile> sorted by version ascending
     *
     * @throws MigrationException
     */
    public function discover(MigrationModule $module): array
    {
        $directory = $module->directory();
        if (!is_dir($directory)) {
            return [];
        }
        $entries = scandir($directory);
        if ($entries === false) {
            throw new MigrationException(MigrationErrorCode::UnreadableFile, 'A migration directory is not readable.', ['owner' => $module->id]);
        }

        $found = [];
        foreach ($entries as $entry) {
            if (str_starts_with($entry, '.')) {
                continue;
            }
            if (preg_match(self::NAME_PATTERN, $entry, $m) !== 1) {
                throw new MigrationException(MigrationErrorCode::InvalidFileName, 'A migration file name does not match the pattern.', ['owner' => $module->id]);
            }
            $found[(int) $m[1]][] = [$m[2], $directory . '/' . $entry];
        }
        ksort($found);

        $files = [];
        $expected = 1;
        foreach ($found as $version => $candidates) {
            if ($version !== $expected || count($candidates) > 1) {
                throw new MigrationException(MigrationErrorCode::VersionGap, 'Migration versions are not consecutive.', ['owner' => $module->id, 'version' => $version]);
            }
            [$name, $path] = $candidates[0];
            $files[] = $this->parse($module->id, $version, $name, $path);
            ++$expected;
        }

        return $files;
    }

    /**
     * @throws MigrationException
     */
    private function parse(string $owner, int $version, string $name, string $path): MigrationFile
    {
        $sql = is_file($path) ? file_get_contents($path) : false;
        if ($sql === false) {
            throw new MigrationException(MigrationErrorCode::UnreadableFile, 'A migration file is not readable.', ['owner' => $owner, 'version' => $version]);
        }

        $noTransaction = false;
        $destructive = false;
        foreach (explode("\n", str_replace("\r", "\n", $sql)) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            if (!str_starts_with($line, '--')) {
                break;
            }
            $comment = trim(substr($line, 2));
            if (!str_starts_with($comment, 'charta:')) {
                continue;
            }
            match ($comment) {
                'charta:no-transaction' => $noTransaction = true,
                'charta:destructive' => $destructive = true,
                default => throw new MigrationException(MigrationErrorCode::InvalidDirective, 'A migration directive is not known.', ['owner' => $owner, 'version' => $version]),
            };
        }

        return new MigrationFile($owner, $version, $name, hash('sha256', $sql), $sql, $noTransaction, $destructive);
    }
}
