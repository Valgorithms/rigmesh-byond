<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use InvalidArgumentException;

/**
 * Isolated Route C virtual-clock worker slot (`rigmesh.byond.vclock_slot.v1`).
 *
 * Each parallel slot owns an exclusive Xvfb DISPLAY, TCP port, shared vclock file,
 * run directory, and 32-bit Wine prefix so multiple virtual-clock shots can film
 * concurrently on a multi-core host or across Linux/WSL2 peers without colliding.
 */
final readonly class VirtualClockSlotSpec
{
    public const string SCHEMA = 'rigmesh.byond.vclock_slot.v1';

    public function __construct(
        public int $slotIndex,
        public int $displayNumber,
        public int $port,
        public string $vclockPath,
        public string $slotRoot,
        public string $runDir,
        public string $winePrefix,
        public int $lpNumThreads = 8,
        public int $parts = 2,
        public bool $adaptLead = true,
        public float $leadRate = 1.0,
        public float $leadMinRate = 0.35,
    ) {
        if ($this->slotIndex < 0 || $this->slotIndex > 31) {
            throw new InvalidArgumentException('slotIndex must be between 0 and 31.');
        }
        if ($this->displayNumber < 1 || $this->displayNumber > 999) {
            throw new InvalidArgumentException('displayNumber must be between 1 and 999.');
        }
        if ($this->port < 1024 || $this->port > 65535) {
            throw new InvalidArgumentException('port must be between 1024 and 65535.');
        }
        if ($this->lpNumThreads < 1 || $this->lpNumThreads > 16) {
            throw new InvalidArgumentException('lpNumThreads must be between 1 and 16 (8 recommended for 32-bit Wine VA headroom).');
        }
        if ($this->parts < 1 || $this->parts > 33) {
            throw new InvalidArgumentException('parts must be between 1 and 33.');
        }
        if (!is_finite($this->leadRate) || $this->leadRate <= 0.0 || $this->leadRate > 4.0) {
            throw new InvalidArgumentException('leadRate must be between 0 (exclusive) and 4.0.');
        }
        if (!is_finite($this->leadMinRate) || $this->leadMinRate <= 0.0 || $this->leadMinRate > $this->leadRate) {
            throw new InvalidArgumentException('leadMinRate must be positive and <= leadRate.');
        }
        foreach ([$this->vclockPath, $this->slotRoot, $this->runDir, $this->winePrefix] as $path) {
            if (trim($path) === '' || str_contains($path, "\0")) {
                throw new InvalidArgumentException('Slot paths must be non-empty strings without NUL bytes.');
            }
        }
    }

    public static function forSlot(
        int $slotIndex,
        string $rigBaseDir,
        string $vclockDir = '/dev/shm',
        int $baseDisplay = 12,
        int $basePort = 11090,
        int $lpNumThreads = 8,
        int $parts = 2,
        bool $adaptLead = true,
    ): self {
        $base = rtrim($rigBaseDir, '/\\');
        $vdir = rtrim($vclockDir, '/\\');
        $slotRoot = "{$base}/slots/slot_{$slotIndex}";

        return new self(
            slotIndex: $slotIndex,
            displayNumber: $baseDisplay + $slotIndex,
            port: $basePort + $slotIndex,
            vclockPath: "{$vdir}/vclock_slot_{$slotIndex}",
            slotRoot: $slotRoot,
            runDir: "{$slotRoot}/f1",
            winePrefix: "{$slotRoot}/wpx",
            lpNumThreads: $lpNumThreads,
            parts: $parts,
            adaptLead: $adaptLead,
        );
    }

    /**
     * Allocate `$count` disjoint slots starting from `$baseDisplay` and `$basePort`.
     *
     * @return list<self>
     */
    public static function allocatePool(
        int $count,
        string $rigBaseDir,
        string $vclockDir = '/dev/shm',
        int $baseDisplay = 12,
        int $basePort = 11090,
        int $lpNumThreads = 8,
    ): array {
        if ($count < 1 || $count > 16) {
            throw new InvalidArgumentException('count must be between 1 and 16.');
        }

        $pool = [];
        for ($i = 0; $i < $count; $i++) {
            $pool[] = self::forSlot($i, $rigBaseDir, $vclockDir, $baseDisplay, $basePort, $lpNumThreads);
        }

        return $pool;
    }

    public function display(): string
    {
        return ':' . $this->displayNumber;
    }

    public function portHex(): string
    {
        return strtoupper(sprintf('%04X', $this->port));
    }

    /**
     * Build environment variables required by isolated Route C `up.sh`, `tidy.sh`, `step.py`, and `film.py`.
     *
     * @return array<string, string>
     */
    public function environment(bool $lightShot = false): array
    {
        return [
            'ROOT_DIR' => $this->slotRoot,
            'RUN_DIR' => rtrim($this->runDir, '/') . '/',
            'DISPLAY' => $this->display(),
            'PORT_HEX' => $this->portHex(),
            'VCLOCK' => $this->vclockPath,
            'WINEPREFIX' => $this->winePrefix,
            'LP_NUM_THREADS' => (string) $this->lpNumThreads,
            'PARTS' => (string) $this->parts,
            'ADAPT_LEAD' => ($lightShot || !$this->adaptLead) ? '0' : '1',
            'LEAD' => sprintf('%.2f', $this->leadRate),
            'LEAD_MIN' => sprintf('%.2f', $this->leadMinRate),
            'WD' => '-all',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'schema' => self::SCHEMA,
            'slot_index' => $this->slotIndex,
            'display' => $this->display(),
            'port' => $this->port,
            'port_hex' => $this->portHex(),
            'vclock_path' => $this->vclockPath,
            'slot_root' => $this->slotRoot,
            'run_dir' => $this->runDir,
            'wine_prefix' => $this->winePrefix,
            'lp_num_threads' => $this->lpNumThreads,
            'parts' => $this->parts,
            'adapt_lead' => $this->adaptLead,
        ];
    }
}
