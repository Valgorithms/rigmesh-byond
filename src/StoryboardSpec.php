<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use InvalidArgumentException;
use Valgorithms\Rigmesh\Capture\BeatGrid;

/**
 * Declarative storyboard manifest (`rigmesh.byond.storyboard.v1`).
 */
final readonly class StoryboardSpec
{
    public const string SCHEMA = 'rigmesh.byond.storyboard.v1';

    /**
     * @param list<StoryboardShot> $shots
     */
    public function __construct(
        public string $title,
        public BeatGrid $beatGrid,
        public array $shots,
    ) {
        if (trim($this->title) === '') {
            throw new InvalidArgumentException('Storyboard title must not be empty.');
        }
        if ($this->shots === []) {
            throw new InvalidArgumentException('Storyboard must contain at least one shot.');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        if (($data['schema'] ?? null) !== self::SCHEMA) {
            throw new InvalidArgumentException('Unsupported storyboard schema; expected ' . self::SCHEMA . '.');
        }
        $gridRaw = is_array($data['beat_grid'] ?? null) ? $data['beat_grid'] : [];
        $grid = new BeatGrid(
            bpm: isset($gridRaw['bpm']) ? (float) $gridRaw['bpm'] : 120.0,
            beatsPerBar: isset($gridRaw['beats_per_bar']) && is_int($gridRaw['beats_per_bar']) ? $gridRaw['beats_per_bar'] : 4,
            offsetSeconds: isset($gridRaw['offset_seconds']) ? (float) $gridRaw['offset_seconds'] : 0.0,
        );
        $shotsRaw = is_array($data['shots'] ?? null) ? $data['shots'] : [];
        $shots = [];
        foreach ($shotsRaw as $row) {
            if (!is_array($row)) {
                throw new InvalidArgumentException('Each storyboard shot must be an object.');
            }
            $shots[] = StoryboardShot::fromArray($row);
        }

        return new self(
            title: (string) ($data['title'] ?? ''),
            beatGrid: $grid,
            shots: $shots,
        );
    }
}
