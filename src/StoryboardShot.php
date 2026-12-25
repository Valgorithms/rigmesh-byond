<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use InvalidArgumentException;

/**
 * One shot entry in a declarative storyboard manifest.
 */
final readonly class StoryboardShot
{
    private const string ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    /**
     * @param list<string> $cameras Logical camera IDs (e.g. `['cam_main']` or `['floor', 'gallery']`)
     */
    public function __construct(
        public string $shotId,
        public string $act,
        public float $startBar,
        public float $bars,
        public int $scale = 4,
        public float $slowMoFactor = 1.0,
        public ?string $continuityGroup = null,
        public ?string $mapOverride = null,
        public string $probeId = 'default',
        public array $cameras = ['cam_main'],
        public int $retryBudget = 2,
    ) {
        if (preg_match(self::ID_PATTERN, $this->shotId) !== 1) {
            throw new InvalidArgumentException("Invalid shotId: '{$this->shotId}'.");
        }
        if ($this->startBar < 0.0 || $this->bars <= 0.0) {
            throw new InvalidArgumentException("Shot '{$this->shotId}' has invalid startBar or bars.");
        }
        if ($this->scale < 1 || $this->scale > 8) {
            throw new InvalidArgumentException("Shot '{$this->shotId}' has invalid scale.");
        }
        if (!is_finite($this->slowMoFactor) || $this->slowMoFactor <= 0.0 || $this->slowMoFactor > 16.0) {
            throw new InvalidArgumentException("Shot '{$this->shotId}' has invalid slowMoFactor.");
        }
        if ($this->cameras === []) {
            throw new InvalidArgumentException("Shot '{$this->shotId}' requires at least one camera.");
        }
        if ($this->retryBudget < 0 || $this->retryBudget > 10) {
            throw new InvalidArgumentException("Shot '{$this->shotId}' has invalid retryBudget.");
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $cams = isset($data['cameras']) && is_array($data['cameras']) && $data['cameras'] !== []
            ? array_values(array_map('strval', $data['cameras']))
            : ['cam_main'];

        return new self(
            shotId: (string) ($data['shot_id'] ?? ''),
            act: (string) ($data['act'] ?? 'act1'),
            startBar: (float) ($data['start_bar'] ?? 0),
            bars: (float) ($data['bars'] ?? 0),
            scale: isset($data['scale']) && is_int($data['scale']) ? $data['scale'] : 4,
            slowMoFactor: isset($data['slow_mo_factor']) ? (float) $data['slow_mo_factor'] : 1.0,
            continuityGroup: isset($data['continuity_group']) && is_string($data['continuity_group']) && $data['continuity_group'] !== ''
                ? $data['continuity_group']
                : null,
            mapOverride: isset($data['map_override']) && is_string($data['map_override']) && $data['map_override'] !== ''
                ? $data['map_override']
                : null,
            probeId: isset($data['probe_id']) && is_string($data['probe_id']) && $data['probe_id'] !== ''
                ? $data['probe_id']
                : 'default',
            cameras: $cams,
            retryBudget: isset($data['retry_budget']) && is_int($data['retry_budget']) ? $data['retry_budget'] : 2,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'shot_id' => $this->shotId,
            'act' => $this->act,
            'start_bar' => $this->startBar,
            'bars' => $this->bars,
            'scale' => $this->scale,
            'slow_mo_factor' => $this->slowMoFactor,
            'continuity_group' => $this->continuityGroup,
            'map_override' => $this->mapOverride,
            'probe_id' => $this->probeId,
            'cameras' => $this->cameras,
            'retry_budget' => $this->retryBudget,
        ];
    }
}
