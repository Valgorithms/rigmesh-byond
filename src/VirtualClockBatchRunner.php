<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use Closure;
use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Jobs\JobExecutionContext;

/**
 * Shell-free Route C virtual-clock batch runner for `byond.film.batch` workloads.
 *
 * Translates a `StoryboardScheduler` batch into isolated `up.sh` / `tidy.sh` / `film.py`
 * invocations bound to a dedicated `VirtualClockSlotSpec`, reusing one persistent world
 * for `continuity_group` batches and cleanly isolating heavy standalone shots.
 */
final class VirtualClockBatchRunner
{
    public const string RESULT_SCHEMA = 'rigmesh.byond.vclock_batch_result.v1';

    /** @var Closure(list<string>, array<string, string>): array{exit_code: int, stdout: string, stderr: string} */
    private readonly Closure $executor;

    /**
     * @param callable(list<string>, array<string, string>): array{exit_code: int, stdout: string, stderr: string} $executor
     */
    public function __construct(
        private readonly string $rigScriptDir,
        private readonly string $outputDir,
        private readonly VirtualClockSlotSpec $slot,
        callable $executor,
        private readonly string $pythonBin = 'python3',
        private readonly string $bashBin = 'bash',
    ) {
        if (trim($this->rigScriptDir) === '' || trim($this->outputDir) === '') {
            throw new InvalidArgumentException('rigScriptDir and outputDir must be non-empty.');
        }
        $this->executor = $executor instanceof Closure ? $executor : Closure::fromCallable($executor);
    }

    /**
     * Build shell-free argv for starting the slot's DreamDaemon + Wine world.
     *
     * @return list<string>
     */
    public function buildStartWorldCommand(): array
    {
        return [
            $this->bashBin,
            rtrim($this->rigScriptDir, '/') . '/up.sh',
            $this->slot->runDir,
            '1',
            (string) $this->slot->displayNumber,
            (string) $this->slot->port,
        ];
    }

    /**
     * Build shell-free argv for resizing/tidying the Wine client window on this slot's DISPLAY.
     *
     * @return list<string>
     */
    public function buildTidyCommand(int $width, int $height): array
    {
        return [
            $this->bashBin,
            rtrim($this->rigScriptDir, '/') . '/tidy.sh',
            "{$width}x{$height}",
        ];
    }

    /**
     * Build shell-free argv for filming one virtual-clock shot.
     *
     * @return list<string>
     */
    public function buildFilmShotCommand(
        string $order,
        int $frames,
        string $outputPath,
        int $x,
        int $y,
        int $width,
        int $height,
        int $frameMs = 33,
    ): array {
        if (trim($order) === '' || $frames < 1 || $width < 64 || $height < 64 || $frameMs < 1) {
            throw new InvalidArgumentException('Invalid virtual-clock film shot parameters.');
        }

        return [
            $this->pythonBin,
            '-u',
            rtrim($this->rigScriptDir, '/') . '/film.py',
            $order,
            (string) $frames,
            $outputPath,
            (string) $x,
            (string) $y,
            (string) $width,
            (string) $height,
            (string) $frameMs,
        ];
    }

    /**
     * Execute a `byond.film.batch` job payload on this runner's isolated slot.
     *
     * @return array<string, mixed>
     */
    public function runBatch(JobExecutionContext $context): array
    {
        $params = $context->params;
        $batchId = isset($params['batch_id']) && is_string($params['batch_id']) ? $params['batch_id'] : 'batch_unknown';
        $continuityGroup = isset($params['continuity_group']) && is_string($params['continuity_group']) && $params['continuity_group'] !== ''
            ? $params['continuity_group']
            : null;
        $shots = isset($params['shots']) && is_array($params['shots']) ? $params['shots'] : [];
        if ($shots === []) {
            throw new RuntimeException("Batch '{$batchId}' has no shots.");
        }

        $persistentWorld = $continuityGroup !== null;
        $worldStarted = false;
        $worldBoots = 0;
        $shotResults = [];

        foreach ($shots as $shot) {
            if (!is_array($shot)) {
                throw new RuntimeException("Invalid shot entry in batch '{$batchId}'.");
            }
            $shotId = (string) ($shot['shot_id'] ?? 'shot');
            $order = isset($shot['order']) && is_string($shot['order']) && $shot['order'] !== ''
                ? $shot['order']
                : $shotId;
            $fps = isset($shot['fps']) && is_int($shot['fps']) ? $shot['fps'] : 30;
            $duration = isset($shot['final_duration_seconds']) ? (float) $shot['final_duration_seconds'] : 4.0;
            $frames = isset($shot['frames']) && is_int($shot['frames'])
                ? $shot['frames']
                : max(1, (int) round($duration * $fps));
            $width = isset($shot['width']) && is_int($shot['width']) ? $shot['width'] : 1920;
            $height = isset($shot['height']) && is_int($shot['height']) ? $shot['height'] : 1152;
            $cropX = isset($shot['crop_x']) && is_int($shot['crop_x']) ? $shot['crop_x'] : 0;
            $cropY = isset($shot['crop_y']) && is_int($shot['crop_y']) ? $shot['crop_y'] : 20;
            $frameMs = isset($shot['frame_ms']) && is_int($shot['frame_ms']) ? $shot['frame_ms'] : 33;

            $env = $this->slot->environment(lightShot: $persistentWorld);
            $env['PANE'] = "{$width}x{$height}";

            if (!$persistentWorld || !$worldStarted) {
                $bootRes = ($this->executor)($this->buildStartWorldCommand(), $env);
                if (($bootRes['exit_code'] ?? 1) !== 0) {
                    throw new RuntimeException("Route C world boot failed for '{$shotId}': " . trim((string) ($bootRes['stderr'] ?? '')));
                }
                $worldStarted = true;
                $worldBoots++;
            }

            $tidyRes = ($this->executor)($this->buildTidyCommand($width, $height), $env);
            if (($tidyRes['exit_code'] ?? 1) !== 0) {
                throw new RuntimeException("Route C window tidy failed for '{$shotId}'.");
            }

            $outPath = rtrim($this->outputDir, '/') . "/{$shotId}.mkv";
            $filmRes = ($this->executor)(
                $this->buildFilmShotCommand($order, $frames, $outPath, $cropX, $cropY, $width, $height, $frameMs),
                $env,
            );
            if (($filmRes['exit_code'] ?? 1) !== 0) {
                throw new RuntimeException("Route C filming failed for '{$shotId}': " . trim((string) ($filmRes['stderr'] ?? '')));
            }

            $shotResults[] = [
                'shot_id' => $shotId,
                'order' => $order,
                'frames' => $frames,
                'output_path' => $outPath,
                'reused_world' => $persistentWorld && $worldBoots === 1 && count($shotResults) > 0,
            ];
            $context->attachArtifact([
                'kind' => 'vclock_take',
                'shot_id' => $shotId,
                'slot_index' => $this->slot->slotIndex,
                'output_path' => $outPath,
            ]);
        }

        return [
            'schema' => self::RESULT_SCHEMA,
            'batch_id' => $batchId,
            'continuity_group' => $continuityGroup,
            'slot' => $this->slot->toArray(),
            'world_boots' => $worldBoots,
            'shot_count' => count($shotResults),
            'shots' => $shotResults,
            'provenance' => 'measured',
        ];
    }
}
