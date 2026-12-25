<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use Valgorithms\Rigmesh\Jobs\JobManager;

/**
 * Compiles a StoryboardSpec into `rigmesh.byond.schedule.v1` batches:
 *   - Continuity-locked shots (`continuityGroup !== null`) stay in sequential
 *     single-world batches pinned to one peer (no resets between takes).
 *   - Independent continuity groups and standalone shots fan out round-robin
 *     across available paired peers via `JobDispatcher`'s `target_peer`.
 */
final class StoryboardScheduler
{
    public const string SCHEDULE_SCHEMA = 'rigmesh.byond.schedule.v1';

    /**
     * @param list<string> $availablePeers Optional ordered list of peer IDs
     * @return array<string, mixed>
     */
    public static function buildSchedule(StoryboardSpec $spec, array $availablePeers = []): array
    {
        /** @var array<string, list<StoryboardShot>> $grouped */
        $grouped = [];
        foreach ($spec->shots as $shot) {
            $key = $shot->continuityGroup !== null
                ? 'group:' . $shot->continuityGroup
                : 'shot:' . $shot->shotId;
            $grouped[$key][] = $shot;
        }

        $peers = array_values(array_filter(array_map('trim', $availablePeers), static fn (string $p): bool => $p !== ''));
        $batches = [];
        $idx = 0;

        foreach ($grouped as $key => $shots) {
            usort($shots, static fn (StoryboardShot $a, StoryboardShot $b): int => $a->startBar <=> $b->startBar);
            $targetPeer = $peers !== [] ? $peers[$idx % count($peers)] : null;
            $first = $shots[0];
            $estimatedSeconds = 0.0;
            $serializedShots = [];

            foreach ($shots as $shot) {
                $finalSec = $spec->beatGrid->barDurationSeconds($shot->bars);
                $capSec = $spec->beatGrid->captureDurationSeconds($finalSec, $shot->slowMoFactor);
                // Budget includes retries and camera reconnect margin.
                $estimatedSeconds += ($capSec * (1 + $shot->retryBudget)) + 15.0;
                $serializedShots[] = [
                    ...$shot->toArray(),
                    'final_duration_seconds' => round($finalSec, 4),
                    'capture_duration_seconds' => round($capSec, 4),
                ];
            }

            $batches[] = [
                'batch_id' => 'batch_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $key),
                'continuity_group' => $first->continuityGroup,
                'target_peer' => $targetPeer,
                'map_override' => $first->mapOverride,
                'probe_id' => $first->probeId,
                'shot_count' => count($shots),
                'timeout_seconds' => max(60, min(86_400, (int) ceil($estimatedSeconds + 60.0))),
                'shots' => $serializedShots,
            ];
            $idx++;
        }

        return [
            'schema' => self::SCHEDULE_SCHEMA,
            'title' => $spec->title,
            'beat_grid' => $spec->beatGrid->toArray(),
            'batch_count' => count($batches),
            'peer_pool_size' => count($peers),
            'batches' => $batches,
        ];
    }

    /**
     * Enqueue every compiled batch into a Rigmesh JobManager as `byond.film.batch`.
     *
     * @param list<string> $availablePeers
     * @return list<array<string, mixed>>
     */
    public static function enqueue(StoryboardSpec $spec, JobManager $jobs, array $availablePeers = []): array
    {
        $schedule = self::buildSchedule($spec, $availablePeers);
        $submitted = [];

        foreach ($schedule['batches'] as $batch) {
            $submitted[] = $jobs->submit(
                workloadId: 'byond.film.batch',
                params: [
                    'title' => $spec->title,
                    'batch_id' => $batch['batch_id'],
                    'continuity_group' => $batch['continuity_group'],
                    'map_override' => $batch['map_override'],
                    'probe_id' => $batch['probe_id'],
                    'shots' => $batch['shots'],
                ],
                timeoutSeconds: (int) $batch['timeout_seconds'],
                targetPeer: is_string($batch['target_peer']) ? $batch['target_peer'] : null,
            );
        }

        return $submitted;
    }
}
