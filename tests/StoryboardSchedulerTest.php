<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond\Tests;

use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Byond\StoryboardScheduler;
use Valgorithms\Rigmesh\Byond\StoryboardSpec;
use Valgorithms\Rigmesh\Jobs\JobManager;

final class StoryboardSchedulerTest extends TestCase
{
    public function testGroupsContinuityAndFansOutIndependentBatches(): void
    {
        $spec = StoryboardSpec::fromArray([
            'schema' => StoryboardSpec::SCHEMA,
            'title' => 'Rave Video',
            'beat_grid' => ['bpm' => 140, 'beats_per_bar' => 4, 'offset_seconds' => 0.0],
            'shots' => [
                ['shot_id' => 's01', 'act' => 'act1', 'start_bar' => 0, 'bars' => 2, 'continuity_group' => 'hall_night'],
                ['shot_id' => 's02', 'act' => 'act1', 'start_bar' => 2, 'bars' => 2, 'continuity_group' => 'hall_night', 'slow_mo_factor' => 0.5],
                ['shot_id' => 's42', 'act' => 'act7', 'start_bar' => 93, 'bars' => 2, 'map_override' => 'street_dawn.dmm'],
            ],
        ]);

        $schedule = StoryboardScheduler::buildSchedule($spec, ['peer_aurora', 'peer_16x']);
        self::assertSame(StoryboardScheduler::SCHEDULE_SCHEMA, $schedule['schema']);
        self::assertSame(2, $schedule['batch_count']);
        // Continuity group stays pinned to one peer with both shots sequential.
        self::assertSame('peer_aurora', $schedule['batches'][0]['target_peer']);
        self::assertSame(2, $schedule['batches'][0]['shot_count']);
        // Independent shot fans out to the second peer.
        self::assertSame('peer_16x', $schedule['batches'][1]['target_peer']);
        self::assertSame(1, $schedule['batches'][1]['shot_count']);

        $jobs = new JobManager();
        $enqueued = StoryboardScheduler::enqueue($spec, $jobs, ['peer_aurora', 'peer_16x']);
        self::assertCount(2, $enqueued);
        self::assertSame('byond.film.batch', $enqueued[0]['workload_id']);
        self::assertSame('peer_aurora', $enqueued[0]['target_peer']);
        self::assertSame('peer_16x', $enqueued[1]['target_peer']);
    }

    public function testLptMakespanBalancesHeavyShotsAcrossExpandedMultiSlotPool(): void
    {
        $spec = StoryboardSpec::fromArray([
            'schema' => StoryboardSpec::SCHEMA,
            'title' => 'Short Reel 11 Shots',
            'beat_grid' => ['bpm' => 140, 'beats_per_bar' => 4, 'offset_seconds' => 0.0],
            'shots' => [
                ['shot_id' => 's01', 'act' => 'act1', 'start_bar' => 0, 'bars' => 3, 'continuity_group' => 'light_act1'],
                ['shot_id' => 's02', 'act' => 'act1', 'start_bar' => 3, 'bars' => 2, 'continuity_group' => 'light_act1'],
                ['shot_id' => 's03', 'act' => 'act1', 'start_bar' => 5, 'bars' => 2, 'continuity_group' => 'light_act1'],
                ['shot_id' => 's04', 'act' => 'act1', 'start_bar' => 7, 'bars' => 2, 'continuity_group' => 'light_act1'],
                ['shot_id' => 's05_06', 'act' => 'act2', 'start_bar' => 9, 'bars' => 6, 'slow_mo_factor' => 0.5],
                ['shot_id' => 's07', 'act' => 'act2', 'start_bar' => 15, 'bars' => 2, 'slow_mo_factor' => 0.5],
                ['shot_id' => 's08', 'act' => 'act2', 'start_bar' => 17, 'bars' => 2, 'slow_mo_factor' => 0.5],
                ['shot_id' => 's09', 'act' => 'act2', 'start_bar' => 19, 'bars' => 2, 'slow_mo_factor' => 0.5],
                ['shot_id' => 's10', 'act' => 'act2', 'start_bar' => 21, 'bars' => 2, 'slow_mo_factor' => 0.5],
                ['shot_id' => 's11', 'act' => 'act2', 'start_bar' => 23, 'bars' => 2, 'slow_mo_factor' => 0.5],
                ['shot_id' => 's12', 'act' => 'act2', 'start_bar' => 25, 'bars' => 2, 'slow_mo_factor' => 0.5],
            ],
        ]);

        $pool = [...StoryboardScheduler::expandWorkerSlots('peer_local', 3), 'peer_linux'];
        self::assertSame(['peer_local#0', 'peer_local#1', 'peer_local#2', 'peer_linux'], $pool);

        $lpt = StoryboardScheduler::buildSchedule($spec, $pool, balanceByDuration: true);
        $rr = StoryboardScheduler::buildSchedule($spec, $pool, balanceByDuration: false);

        self::assertSame('lpt_makespan', $lpt['scheduling_policy']);
        self::assertSame(8, $lpt['batch_count']);
        // LPT must never exceed naive round-robin makespan and must keep heaviest batches on distinct slots.
        self::assertLessThanOrEqual($rr['estimated_makespan_seconds'], $lpt['estimated_makespan_seconds']);
        self::assertNotSame($lpt['batches'][0]['target_peer'], $lpt['batches'][1]['target_peer']);
    }
}
