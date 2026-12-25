<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use Valgorithms\Rigmesh\Jobs\CallableJobRunner;
use Valgorithms\Rigmesh\Jobs\JobExecutionContext;
use Valgorithms\Rigmesh\Jobs\RunnerRegistry;

/**
 * Registers BYOND filming and build workloads into a Rigmesh RunnerRegistry:
 *   - `byond.build`
 *   - `byond.film.session`
 *   - `byond.film.batch`
 */
final class ByondJobRunnerRegistrar
{
    /** @var list<string> */
    public const array WORKLOADS = [
        'byond.build',
        'byond.film.session',
        'byond.film.batch',
    ];

    /**
     * @param (callable(JobExecutionContext): array<string, mixed>)|null $buildHandler
     * @param (callable(JobExecutionContext): array<string, mixed>)|null $sessionHandler
     * @param (callable(JobExecutionContext): array<string, mixed>)|null $batchHandler
     */
    public static function register(
        RunnerRegistry $registry,
        ?callable $buildHandler = null,
        ?callable $sessionHandler = null,
        ?callable $batchHandler = null,
    ): void {
        if ($buildHandler !== null) {
            $registry->register('byond.build', new CallableJobRunner($buildHandler));
        }
        if ($sessionHandler !== null) {
            $registry->register('byond.film.session', new CallableJobRunner($sessionHandler));
        }
        if ($batchHandler !== null) {
            $registry->register('byond.film.batch', new CallableJobRunner($batchHandler));
        }
    }
}
