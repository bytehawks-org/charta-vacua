<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Json;

use Seld\JsonLint\DuplicateKeyException;
use Seld\JsonLint\JsonParser;
use Seld\JsonLint\ParsingException;

/**
 * Decodes JSON strictly for configuration and manifest files.
 *
 * PHP json_decode() silently keeps the last of several duplicate keys, which
 * can hide configuration errors or smuggle values. This class runs
 * seld/jsonlint first with duplicate-key detection (ADR-019), then decodes
 * with json_decode() so the result has native PHP semantics.
 *
 * Checks, in order: size, UTF-8, byte order mark, json_decode() (syntax and
 * nesting depth), duplicate keys. json_decode() runs before jsonlint because
 * its native parser bounds the nesting; the PHP-level jsonlint parser can
 * exhaust memory on deeply nested input. The depth limit follows json_decode(): a scalar leaf counts
 * as one level, so "[[1]]" has depth 3. Objects decode to associative arrays; integers beyond
 * PHP_INT_MAX stay strings.
 */
final class StrictJsonDecoder
{
    /**
     * @param int $maxBytes maximum input size in bytes, at least 1
     * @param int $maxDepth maximum nesting depth, at least 1
     *
     * @throws \InvalidArgumentException when a limit is below 1
     */
    public function __construct(
        private readonly int $maxBytes = 1_048_576,
        private readonly int $maxDepth = 64,
    ) {
        if ($maxBytes < 1 || $maxDepth < 1) {
            throw new \InvalidArgumentException('JSON limits maxBytes and maxDepth must be at least 1.');
        }
    }

    /**
     * Decodes a JSON string.
     *
     * @param string $sourceName diagnostic label (for example a relative file path); never the content
     *
     * @throws InvalidJson when the document is rejected
     */
    public function decode(string $json, string $sourceName): mixed
    {
        if (strlen($json) > $this->maxBytes) {
            throw $this->tooLarge($sourceName);
        }

        return $this->decodeChecked($json, $sourceName);
    }

    /**
     * Reads and decodes a JSON file. The size is checked before the content is read.
     *
     * @throws InvalidJson when the file is unreadable or the document is rejected
     */
    public function decodeFile(string $path): mixed
    {
        $size = is_file($path) ? @filesize($path) : false;
        if ($size === false) {
            throw new InvalidJson(JsonErrorCode::Unreadable, $path, 'File is missing or unreadable');
        }
        if ($size > $this->maxBytes) {
            throw $this->tooLarge($path);
        }
        $json = @file_get_contents($path, false, null, 0, $this->maxBytes + 1);
        if ($json === false) {
            throw new InvalidJson(JsonErrorCode::Unreadable, $path, 'File is missing or unreadable');
        }
        if (strlen($json) > $this->maxBytes) {
            throw $this->tooLarge($path);
        }

        return $this->decodeChecked($json, $path);
    }

    private function tooLarge(string $sourceName): InvalidJson
    {
        return new InvalidJson(
            JsonErrorCode::TooLarge,
            $sourceName,
            sprintf('Document exceeds the limit of %d bytes', $this->maxBytes),
        );
    }

    private function decodeChecked(string $json, string $sourceName): mixed
    {
        if (!mb_check_encoding($json, 'UTF-8')) {
            throw new InvalidJson(JsonErrorCode::InvalidUtf8, $sourceName, 'Invalid UTF-8 sequence');
        }
        if (str_starts_with($json, "\xEF\xBB\xBF")) {
            throw new InvalidJson(JsonErrorCode::ByteOrderMark, $sourceName, 'Unexpected byte order mark');
        }

        // json_decode() runs first: its C parser enforces the depth limit in bounded memory.
        // The PHP-level jsonlint parser would exhaust memory on deeply nested input.
        try {
            $value = json_decode($json, true, max(1, $this->maxDepth), JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (\JsonException $e) {
            if ($e->getCode() === JSON_ERROR_DEPTH) {
                throw new InvalidJson(
                    JsonErrorCode::TooDeep,
                    $sourceName,
                    sprintf('Nesting exceeds the limit of %d levels', $this->maxDepth),
                    null,
                    $e,
                );
            }
            // Syntax error: jsonlint stops at the first error and only reports its line.
            // The nesting before that point is already within maxDepth.
            throw new InvalidJson(JsonErrorCode::Syntax, $sourceName, 'Syntax error', $this->syntaxErrorLine($json), $e);
        }

        // The document is valid and shallow; now detect duplicate keys.
        try {
            (new JsonParser())->parse($json, JsonParser::DETECT_KEY_CONFLICTS);
        } catch (DuplicateKeyException $e) {
            $details = $e->getDetails();
            // The library contract (pinned by JsonLintContractTest) provides both entries.
            throw new InvalidJson(
                JsonErrorCode::DuplicateKey,
                $sourceName,
                sprintf('Duplicate key "%s"', $details['key']),
                $details['line'],
                $e,
            );
        } catch (ParsingException $e) {
            // json_decode accepted what jsonlint rejects: report a syntax error without a line.
            throw new InvalidJson(JsonErrorCode::Syntax, $sourceName, 'Syntax error', null, $e);
        }

        return $value;
    }

    /**
     * Finds the line of the first syntax error, or null when jsonlint gives none.
     * Only called for input json_decode() rejected, so jsonlint stops at the error.
     */
    private function syntaxErrorLine(string $json): ?int
    {
        try {
            (new JsonParser())->parse($json, JsonParser::DETECT_KEY_CONFLICTS);
        } catch (ParsingException $e) {
            $line = $e->getDetails()['line'] ?? null;
            // Lexical errors (comments, single quotes) carry no details; only the message has the line.
            if ($line === null && preg_match('/ on line (\d+)\./', $e->getMessage(), $m) === 1) {
                return (int) $m[1];
            }

            return $line;
        }

        return null;
    }
}
