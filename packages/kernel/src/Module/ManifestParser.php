<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Module;

use ChartaVacua\Kernel\Json\InvalidJson;
use ChartaVacua\Kernel\Json\StrictJsonDecoder;
use Composer\Semver\VersionParser;

/**
 * Parses manifest v1 (ADR-020 section 4). Pure: it never loads the entrypoint
 * class, never calls class_exists() and never touches the autoloader.
 *
 * Root object check: the strict decoder returns associative arrays, so `{}`
 * and `[]` both become `[]`. The parser therefore requires the first
 * non-whitespace byte to be `{` before it accepts the decoded array. A nested
 * empty `requires` (`{}` or `[]`) is accepted as "no requirements"; a
 * non-empty JSON array there fails on its integer keys.
 *
 * Accepted versions: strict SemVer 2.0.0 (`1.2.3`, `1.2.3-rc.1`, `1.2.3+build`),
 * without a `v` prefix, with no leading zeros and exactly three numeric parts.
 */
final class ManifestParser
{
    public const int MAX_BYTES = 65_536;

    private const string SEMVER_PATTERN = '/\A(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)'
        . '(?:-(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*)(?:\.(?:0|[1-9]\d*|\d*[a-zA-Z-][0-9a-zA-Z-]*))*)?'
        . '(?:\+[0-9a-zA-Z-]+(?:\.[0-9a-zA-Z-]+)*)?\z/D';
    private const string ENTRYPOINT_PATTERN = '/\A[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*\z/D';
    private const int MAX_VERSION_LENGTH = 128;
    private const int MAX_ENTRYPOINT_LENGTH = 255;
    private const int MAX_CONSTRAINT_LENGTH = 255;
    private const array KEYS = ['manifest', 'id', 'version', 'kind', 'entrypoint', 'requires'];
    private const array REQUIRED_KEYS = ['manifest', 'id', 'version', 'kind', 'entrypoint'];

    private readonly StrictJsonDecoder $decoder;
    private readonly VersionParser $versions;

    /**
     * @param list<string> $coreIds IDs of core modules, from the composition root; only these may use the vendor `charta`
     */
    public function __construct(
        private readonly array $coreIds = [],
        ?StrictJsonDecoder $decoder = null,
    ) {
        $this->decoder = $decoder ?? new StrictJsonDecoder(self::MAX_BYTES);
        $this->versions = new VersionParser();
    }

    /**
     * @param string $sourceName diagnostic label (for example a relative path)
     *
     * @throws InvalidManifest with every violation found
     */
    public function parse(string $json, string $sourceName): Manifest
    {
        try {
            $data = $this->decoder->decode($json, $sourceName);
        } catch (InvalidJson $e) {
            throw new InvalidManifest([new ManifestViolation(ManifestErrorCode::InvalidJson, '$')], $sourceName, null, $e);
        }
        if (!is_array($data) || !str_starts_with(ltrim($json, " \t\r\n"), '{')) {
            throw new InvalidManifest([new ManifestViolation(ManifestErrorCode::NotAnObject, '$')], $sourceName);
        }

        return $this->build($data, $sourceName);
    }

    /**
     * @throws InvalidManifest when the file is unreadable or the manifest is rejected
     */
    public function parseFile(string $path, string $sourceName): Manifest
    {
        $json = is_file($path) && is_readable($path) ? file_get_contents($path, false, null, 0, self::MAX_BYTES + 1) : false;
        if ($json === false) {
            // Let the decoder produce the precise file error, then wrap it.
            try {
                $this->decoder->decodeFile($path);
            } catch (InvalidJson $e) {
                throw new InvalidManifest([new ManifestViolation(ManifestErrorCode::InvalidJson, '$')], $sourceName, null, $e);
            }
            throw new InvalidManifest([new ManifestViolation(ManifestErrorCode::InvalidJson, '$')], $sourceName);
        }

        return $this->parse($json, $sourceName);
    }

    /**
     * @param array<array-key, mixed> $data
     */
    private function build(array $data, string $sourceName): Manifest
    {
        /** @var list<ManifestViolation> $v */
        $v = [];
        foreach (array_keys($data) as $key) {
            if (!in_array($key, self::KEYS, true)) {
                $v[] = new ManifestViolation(ManifestErrorCode::UnknownKey, (string) $key);
            }
        }
        foreach (self::REQUIRED_KEYS as $key) {
            if (!array_key_exists($key, $data)) {
                $v[] = new ManifestViolation(ManifestErrorCode::MissingKey, $key);
            }
        }

        if (array_key_exists('manifest', $data)) {
            if (!is_int($data['manifest'])) {
                $v[] = new ManifestViolation(ManifestErrorCode::InvalidType, 'manifest');
            } elseif ($data['manifest'] !== 1) {
                $v[] = new ManifestViolation(ManifestErrorCode::UnsupportedManifestVersion, 'manifest');
            }
        }

        $id = $this->checkId($data, $v);
        $version = $this->checkVersion($data, $v);
        $kind = $this->checkKind($data, $v);
        $entrypoint = $this->checkEntrypoint($data, $v);
        $requires = $this->checkRequires($data, $id, $v);

        if ($v !== [] || $id === null || $version === null || $kind === null || $entrypoint === null) {
            throw new InvalidManifest($v === [] ? [new ManifestViolation(ManifestErrorCode::NotAnObject, '$')] : $v, $sourceName, $id?->value);
        }

        return new Manifest($id, $version, $kind, $entrypoint, $requires);
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<ManifestViolation> $v
     */
    private function checkId(array $data, array &$v): ?ModuleId
    {
        if (!array_key_exists('id', $data)) {
            return null;
        }
        if (!is_string($data['id'])) {
            $v[] = new ManifestViolation(ManifestErrorCode::InvalidType, 'id');

            return null;
        }
        $id = ModuleId::tryFrom($data['id']);
        if ($id === null) {
            $v[] = new ManifestViolation(ManifestErrorCode::InvalidId, 'id');

            return null;
        }
        if ($id->vendor === ModuleId::RESERVED_VENDOR && !in_array($id->value, $this->coreIds, true)) {
            $v[] = new ManifestViolation(ManifestErrorCode::ReservedVendor, 'id');
        }

        return $id;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<ManifestViolation> $v
     */
    private function checkVersion(array $data, array &$v): ?string
    {
        if (!array_key_exists('version', $data)) {
            return null;
        }
        if (!is_string($data['version'])) {
            $v[] = new ManifestViolation(ManifestErrorCode::InvalidType, 'version');

            return null;
        }
        $version = $data['version'];
        if (strlen($version) > self::MAX_VERSION_LENGTH || preg_match(self::SEMVER_PATTERN, $version) !== 1) {
            $v[] = new ManifestViolation(ManifestErrorCode::InvalidVersion, 'version');

            return null;
        }
        try {
            $this->versions->normalize($version);
        } catch (\UnexpectedValueException) {
            // SemVer accepts numbers that Composer cannot represent.
            $v[] = new ManifestViolation(ManifestErrorCode::InvalidVersion, 'version');

            return null;
        }

        return $version;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<ManifestViolation> $v
     */
    private function checkKind(array $data, array &$v): ?ModuleKind
    {
        if (!array_key_exists('kind', $data)) {
            return null;
        }
        $kind = is_string($data['kind']) ? ModuleKind::tryFrom($data['kind']) : null;
        if ($kind === null) {
            $v[] = new ManifestViolation(is_string($data['kind']) ? ManifestErrorCode::KindNotSupported : ManifestErrorCode::InvalidType, 'kind');

            return null;
        }
        if ($kind !== ModuleKind::Module) {
            $v[] = new ManifestViolation(ManifestErrorCode::KindNotSupported, 'kind');

            return null;
        }

        return $kind;
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<ManifestViolation> $v
     */
    private function checkEntrypoint(array $data, array &$v): ?string
    {
        if (!array_key_exists('entrypoint', $data)) {
            return null;
        }
        if (!is_string($data['entrypoint'])) {
            $v[] = new ManifestViolation(ManifestErrorCode::InvalidType, 'entrypoint');

            return null;
        }
        // Syntax only. Never class_exists(): that would run the autoloader.
        if (strlen($data['entrypoint']) > self::MAX_ENTRYPOINT_LENGTH || preg_match(self::ENTRYPOINT_PATTERN, $data['entrypoint']) !== 1) {
            $v[] = new ManifestViolation(ManifestErrorCode::InvalidEntrypoint, 'entrypoint');

            return null;
        }

        return $data['entrypoint'];
    }

    /**
     * @param array<array-key, mixed> $data
     * @param list<ManifestViolation> $v
     *
     * @return array<string, string>
     */
    private function checkRequires(array $data, ?ModuleId $self, array &$v): array
    {
        if (!array_key_exists('requires', $data)) {
            return [];
        }
        if (!is_array($data['requires'])) {
            $v[] = new ManifestViolation(ManifestErrorCode::InvalidType, 'requires');

            return [];
        }
        $requires = [];
        foreach ($data['requires'] as $key => $constraint) {
            $key = (string) $key;
            $path = 'requires.' . $key;
            if ($key !== 'charta/core' && ModuleId::tryFrom($key) === null) {
                $v[] = new ManifestViolation(ManifestErrorCode::InvalidId, $path);
                continue;
            }
            if ($self !== null && $key === $self->value) {
                $v[] = new ManifestViolation(ManifestErrorCode::SelfDependency, $path);
                continue;
            }
            if (!is_string($constraint)) {
                $v[] = new ManifestViolation(ManifestErrorCode::InvalidType, $path);
                continue;
            }
            if (!$this->validConstraint($constraint)) {
                $v[] = new ManifestViolation(ManifestErrorCode::InvalidConstraint, $path);
                continue;
            }
            $requires[$key] = $constraint;
        }
        ksort($requires, SORT_STRING);

        return $requires;
    }

    private function validConstraint(string $constraint): bool
    {
        if ($constraint === '' || strlen($constraint) > self::MAX_CONSTRAINT_LENGTH) {
            return false;
        }
        try {
            $this->versions->parseConstraints($constraint);
        } catch (\UnexpectedValueException) {
            return false;
        }

        return true;
    }
}
