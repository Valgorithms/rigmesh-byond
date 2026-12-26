<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use Valgorithms\Rigmesh\Jobs\JobManager;

/**
 * Compiles a StoryboardSpec into `rigmesh.byond.schedule.v1` batches:
 *   - Continuity-locked shots (`continuityGroup !== null`) stay in sequential
 *     single-world batches pinned to one peer/worker slot (no resets between takes).
 *   - Independent continuity groups and standalone shots fan out across available
 *     paired peers and/or local worker slots (`local#0`, `local#1`, ...), balanced
 *     by Longest-Processing-Time-First (LPT) makespan scheduling by default.
 */
final class StoryboardScheduler
{
    public const string SCHEDULE_SCHEMA = 'rigmesh.byond.schedule.v1';

    /**
     * Expand one peer ID into `$slots` distinct worker slot IDs (`peer#0`, `peer#1`, ...).
     *
     * @return list<string>
     */
    public static function expandWorkerSlots(string $peerId, int $slots): array
    {
        $trimmed = trim($peerId);
        if ($trimmed === '' || $slots < 1 || $slots > 32) {
            throw new \InvalidArgumentException('peerId must be non-empty and slots must be between 1 and 32.');
        }

        $out = [];
        for ($i = 0; $i < $slots; $i++) {
            $out[] = "{$trimmed}#{$i}";
        }

        return $out;
    }

    /**
     * @param list<string> $availablePeers Optional ordered list of peer/slot IDs
     * @return array<string, mixed>
     */
    public static function buildSchedule(
        StoryboardSpec $spec,
        array $availablePeers = [],
        bool $balanceByDuration = true,
    ): array {
        /** @var array<string, list<StoryboardShot>> $grouped */
        $grouped = [];
        foreach ($spec->shots as $shot) {
            $key = $shot->continuityGroup !== null
                ? 'group:' . $shot->continuityGroup
                : 'shot:' . $shot->shotId;
            $grouped[$key][] = $shot;
        }

        $peers = array_values(array_filter(array_map('trim', $availablePeers), static fn (string $p): bool => $p !== ''));
        $rawBatches = [];
        $order = 0;

        foreach ($grouped as $key => $shots) {
            usort($shots, static fn (StoryboardShot $a, StoryboardShot $b): int => $a->startBar <=> $b->startBar);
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

            $rawBatches[] = [
                '_order' => $order++,
                'batch_id' => 'batch_' . preg_replace('/[^A-Za-z0-9._-]/', '_', $key),
                'continuity_group' => $first->continuityGroup,
                'target_peer' => null,
                'map_override' => $first->mapOverride,
                'probe_id' => $first->probeId,
                'shot_count' => count($shots),
                'estimated_duration_seconds' => round($estimatedSeconds, 3),
                'timeout_seconds' => max(60, min(86_400, (int) ceil($estimatedSeconds + 60.0))),
                'shots' => $serializedShots,
            ];
        }

        /** @var array<string, float> $peerLoads */
        $peerLoads = [];
        foreach ($peers as $peer) {
            $peerLoads[$peer] = 0.0;
        }

        if ($balanceByDuration && $peers !== []) {
            // Longest-Processing-Time-First (LPT): schedule heaviest batches first to minimize makespan.
            usort($rawBatches, static function (array $a, array $b): int {
                $cmp = $b['estimated_duration_seconds'] <=> $a['estimated_duration_seconds'];
                return $cmp !== 0 ? $cmp : ($a['_order'] <=> $b['_order']);
            });
            foreach ($rawBatches as &$batch) {
                $bestPeer = $peers[0];
                $bestLoad = $peerLoads[$bestPeer];
                foreach ($peers as $candidate) {
                    if ($peerLoads[$candidate] < $bestLoad) {
                        $bestPeer = $candidate;
                        $bestLoad = $peerLoads[$candidate];
                    }
                }
                $batch['target_peer'] = $bestPeer;
                $peerLoads[$bestPeer] += (float) $batch['estimated_duration_seconds'];
            }
            unset($batch);
        } elseif ($peers !== []) {
            foreach ($rawBatches as $idx => &$batch) {
                $targetPeer = $peers[$idx % count($peers)];
                $batch['target_peer'] = $targetPeer;
                $peerLoads[$targetPeer] += (float) $batch['estimated_duration_seconds'];
            }
            unset($batch);
        }

        $batches = [];
        foreach ($rawBatches as $batch) {
            unset($batch['_order']);
            $batches[] = $batch;
        }

        $makespan = $peerLoads !== []
            ? max($peerLoads)
            : array_sum(array_column($batches, 'estimated_duration_seconds'));

        return [
            'schema' => self::SCHEDULE_SCHEMA,
            'title' => $spec->title,
            'beat_grid' => $spec->beatGrid->toArray(),
            'scheduling_policy' => $balanceByDuration ? 'lpt_makespan' : 'round_robin',
            'batch_count' => count($batches),
            'peer_pool_size' => count($peers),
            'estimated_makespan_seconds' => round((float) $makespan, 3),
            'peer_loads_seconds' => array_map(static fn (float $v): float => round($v, 3), $peerLoads),
            'batches' => $batches,
        ];
    }

    /**
     * Enqueue every compiled batch into a Rigmesh JobManager as `byond.film.batch`.
     *
     * @param list<string> $availablePeers
     * @return list<array<string, mixed>>
     */
    public static function enqueue(
        StoryboardSpec $spec,
        JobManager $jobs,
        array $availablePeers = [],
        bool $balanceByDuration = true,
    ): array {
        $schedule = self::buildSchedule($spec, $availablePeers, $balanceByDuration);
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
