<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

/**
 * Injectable process runner contract for HermeticBuilder.
 */
interface BuildProcessRunnerInterface
{
    /**
     * Execute an argv array inside $cwd and return exit code plus combined output.
     *
     * @param list<string> $argv
     * @return array{exit_code: int, output: string}
     */
    public function run(array $argv, string $cwd): array;
}
