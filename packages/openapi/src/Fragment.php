<?php

declare(strict_types=1);

namespace ChartaVacua\OpenApi;

/**
 * One validated OpenAPI fragment (envelope version 1).
 *
 * Objects are PHP arrays; an empty JSON object stays an empty `\stdClass`, so
 * that serialization does not turn it into `[]`.
 */
final readonly class Fragment
{
    /**
     * @param string $owner module ID, equal to the ID of the manifest in the same module root
     * @param string $file base name of the source file (diagnostics)
     * @param list<array<string, mixed>> $tags Tag Objects
     * @param array<string, array<string, mixed>> $paths Path Item Objects by path template
     * @param array<string, array<string, mixed>> $components component maps by section
     */
    public function __construct(
        public string $owner,
        public string $file,
        public array $tags,
        public array $paths,
        public array $components,
    ) {}
}
