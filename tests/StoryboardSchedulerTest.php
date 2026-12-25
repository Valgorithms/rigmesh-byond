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
}
