<?php

declare(strict_types=1);

namespace ChartaVacua\Kernel\Bootstrap;

use ChartaVacua\Kernel\Clock\Clock;
use ChartaVacua\Kernel\Json\InvalidJson;
use ChartaVacua\Kernel\Json\StrictJsonDecoder;
use ChartaVacua\Kernel\Lifecycle\ComponentLifecycle;
use ChartaVacua\Kernel\Lifecycle\ComponentState;
use ChartaVacua\Kernel\Lifecycle\JsonFileComponentStateStore;
use ChartaVacua\Kernel\Lifecycle\LifecycleErrorCode;
use ChartaVacua\Kernel\Lifecycle\StateErrorCode;
use ChartaVacua\Kernel\Lifecycle\StateException;
use ChartaVacua\Kernel\Module\ModuleId;

/**
 * Per-attempt boot markers (ADR-020 section 6, fallback mechanism).
 *
 * One file `<stateDir>/boot/<16 hex>.json` per register or boot attempt of a
 * non-core component: `{"component": id, "phase": "register|boot", "startedAt": ATOM}`.
 * The kernel deletes it when the attempt ends. A crash that skips PHP shutdown
 * functions (segmentation fault, SIGKILL) leaves it behind. On the next boot,
 * {@see recover()} quarantines the component of every marker that is at least
 * `ttl` seconds old. Younger markers belong to a request that is still booting
 * and stay untouched, so concurrent PHP-FPM requests never quarantine each other.
 *
 * A marker whose `startedAt` is more than 60 seconds ahead of the clock cannot
 * be trusted (it would never become stale). Its file modification time is used instead.
 */
final class BootMarkers
{
    /** Clock skew allowance in seconds: a marker start time further ahead is not trusted. */
    private const int FUTURE_SKEW = 60;

    private const string FILE_PATTERN = '/\A[0-9a-f]{16}\.json\z/D';

    private readonly string $dir;
    private readonly StrictJsonDecoder $decoder;

    /**
     * @param int $ttl age in seconds from which a marker is stale; 0 makes every marker stale (tests only)
     */
    public function __construct(
        string $stateDir,
        private readonly Clock $clock,
        private readonly int $ttl,
    ) {
        if ($ttl < 0) {
            throw new \InvalidArgumentException('Marker TTL must not be negative.');
        }
        $this->dir = $stateDir . '/boot';
        $this->decoder = new StrictJsonDecoder(4096, 8);
    }

    /**
     * Writes a marker (temporary file + rename) and returns its path.
     *
     * @throws StateException when it cannot be written; the kernel then cannot
     *                        guarantee fault isolation and stops (fail closed)
     */
    public function create(string $componentId, BootPhase $phase): string
    {
        JsonFileComponentStateStore::ensureDirectory($this->dir);
        $name = bin2hex(random_bytes(8));
        $path = sprintf('%s/%s.json', $this->dir, $name);
        $tmp = sprintf('%s/%s.tmp', $this->dir, $name);
        $json = json_encode(
            ['component' => $componentId, 'phase' => $phase->value, 'startedAt' => $this->clock->now()->format(\DATE_ATOM)],
            JSON_THROW_ON_ERROR,
        );
        if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, $path)) {
            @unlink($tmp);
            throw new StateException(StateErrorCode::Unwritable, 'Boot marker cannot be written.');
        }

        return $path;
    }

    public function delete(string $path): void
    {
        // A concurrent recovery may have removed it already.
        if (is_file($path)) {
            @unlink($path);
        }
    }

    /**
     * Quarantines the components of stale markers and deletes those markers.
     *
     * A marker that names a core component is deleted without any state change
     * (core components are not state-managed; nothing is logged in M0).
     * A marker that cannot be parsed is judged by its file time and deleted when stale.
     * A component that cannot move to Failed (already Failed, or changed by an
     * administrator since) keeps its state; the marker is deleted anyway.
     *
     * @param list<string> $coreIds
     */
    public function recover(ComponentLifecycle $lifecycle, array $coreIds): void
    {
        if (!is_dir($this->dir)) {
            return;
        }
        $names = scandir($this->dir);
        if ($names === false) {
            throw new StateException(StateErrorCode::Unwritable, 'Boot marker directory cannot be read.');
        }
        $now = $this->clock->now()->getTimestamp();
        $limit = $now + self::FUTURE_SKEW;
        foreach ($names as $name) {
            if (preg_match(self::FILE_PATTERN, $name) !== 1) {
                continue;
            }
            $path = $this->dir . '/' . $name;
            [$component, $startedAt] = $this->read($path, $limit);
            if ($startedAt === null || $now - $startedAt < $this->ttl) {
                continue;
            }
            if ($component !== null && !in_array($component, $coreIds, true)
                && $lifecycle->canTransition($component, ComponentState::Failed)) {
                $lifecycle->markFailed($component, LifecycleErrorCode::StaleMarker);
            }
            $this->delete($path);
        }
    }

    /**
     * @param int $limit latest start time that is trusted
     *
     * @return array{string|null, int|null} component ID (null when unreadable) and start time;
     *                                      the start time is null when the file vanished
     */
    private function read(string $path, int $limit): array
    {
        try {
            $data = $this->decoder->decodeFile($path);
        } catch (InvalidJson) {
            $mtime = is_file($path) ? @filemtime($path) : false;

            return [null, $mtime === false ? null : $mtime];
        }
        $component = is_array($data) && isset($data['component']) && is_string($data['component']) && ModuleId::tryFrom($data['component']) !== null
            ? $data['component']
            : null;
        $started = is_array($data) && isset($data['startedAt']) && is_string($data['startedAt'])
            ? \DateTimeImmutable::createFromFormat(\DATE_ATOM, $data['startedAt'])
            : false;
        if ($started === false || $started->getTimestamp() > $limit) {
            $mtime = @filemtime($path);

            return [$component, $mtime === false ? null : $mtime];
        }

        return [$component, $started->getTimestamp()];
    }
}
