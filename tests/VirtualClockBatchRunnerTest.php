<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond\Tests;

use PHPUnit\Framework\TestCase;
use React\EventLoop\StreamSelectLoop;
use Valgorithms\Rigmesh\Byond\ByondJobRunnerRegistrar;
use Valgorithms\Rigmesh\Byond\VirtualClockBatchRunner;
use Valgorithms\Rigmesh\Byond\VirtualClockSlotSpec;
use Valgorithms\Rigmesh\Jobs\JobDispatcher;
use Valgorithms\Rigmesh\Jobs\JobManager;
use Valgorithms\Rigmesh\Jobs\RunnerRegistry;

final class VirtualClockBatchRunnerTest extends TestCase
{
    public function testAllocatesDisjointVirtualClockSlots(): void
    {
        $pool = VirtualClockSlotSpec::allocatePool(3, '/opt/rave');
        self::assertCount(3, $pool);
        self::assertSame(':12', $pool[0]->display());
        self::assertSame(':13', $pool[1]->display());
        self::assertSame(':14', $pool[2]->display());
        self::assertSame('2B52', $pool[0]->portHex());
        self::assertSame('2B53', $pool[1]->portHex());
        self::assertSame('2B54', $pool[2]->portHex());
        self::assertSame('/dev/shm/vclock_slot_2', $pool[2]->vclockPath);

        $heavyEnv = $pool[1]->environment(lightShot: false);
        $lightEnv = $pool[1]->environment(lightShot: true);
        self::assertSame('1', $heavyEnv['ADAPT_LEAD']);
        self::assertSame('0', $lightEnv['ADAPT_LEAD']);
        self::assertSame('8', $heavyEnv['LP_NUM_THREADS']);
        self::assertSame('2', $heavyEnv['PARTS']);
    }

    public function testExecutesContinuityBatchWithSingleWorldBootViaJobDispatcher(): void
    {
        $slot = VirtualClockSlotSpec::forSlot(1, '/opt/rave');
        $calls = [];

        $runner = new VirtualClockBatchRunner(
            rigScriptDir: '/opt/rave',
            outputDir: '/tmp/takes',
            slot: $slot,
            executor: static function (array $argv, array $env) use (&$calls): array {
                $calls[] = ['argv' => $argv, 'env' => $env];
                return ['exit_code' => 0, 'stdout' => 'ok', 'stderr' => ''];
            },
        );

        $loop = new StreamSelectLoop();
        $jobs = new JobManager();
        $registry = new RunnerRegistry();
        ByondJobRunnerRegistrar::register($registry, batchHandler: $runner->runBatch(...));

        $dispatcher = new JobDispatcher($jobs, $registry, $loop);
        $dispatcher->start();

        $jobs->submit('byond.film.batch', [
            'batch_id' => 'batch_group_light_act1',
            'continuity_group' => 'light_act1',
            'shots' => [
                ['shot_id' => 's01', 'order' => 'shot_1', 'frames' => 165, 'width' => 2496, 'height' => 1056],
                ['shot_id' => 's02', 'order' => 'shot_2', 'frames' => 115, 'width' => 1920, 'height' => 1152],
            ],
        ], jobId: 'job_vclock_1');

        $loop->addTimer(0.1, static fn () => $loop->stop());
        $loop->run();
        $dispatcher->stop();

        $status = $jobs->status('job_vclock_1');
        self::assertSame(JobManager::STATE_SUCCEEDED, $status['state'] ?? null);
        self::assertSame(1, $status['result_summary']['world_boots'] ?? null);
        self::assertSame(2, $status['result_summary']['shot_count'] ?? null);
        self::assertSame(2, $jobs->artifacts('job_vclock_1')['count']);
        // 1 up.sh + (tidy + film) * 2 = 5 commands
        self::assertCount(5, $calls);
        self::assertSame(':13', $calls[0]['env']['DISPLAY']);
        self::assertSame('2B53', $calls[2]['env']['PORT_HEX']);
        self::assertSame('0', $calls[2]['env']['ADAPT_LEAD']);
    }
}
