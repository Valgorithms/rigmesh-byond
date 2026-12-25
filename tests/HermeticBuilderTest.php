<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond\Tests;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Valgorithms\Rigmesh\Byond\BuildKey;
use Valgorithms\Rigmesh\Byond\BuildProcessRunnerInterface;
use Valgorithms\Rigmesh\Byond\ByondToolchain;
use Valgorithms\Rigmesh\Byond\HermeticBuilder;

final class HermeticBuilderTest extends TestCase
{
    /** @var list<string> */
    private array $tempDirs = [];

    protected function tearDown(): void
    {
        foreach ($this->tempDirs as $dir) {
            $this->removeDir($dir);
        }
        $this->tempDirs = [];
    }

    public function testContentAddressedBuildCachesAndCleansTempFiles(): void
    {
        $root = $this->makeTempDir();
        $binDir = $root . DIRECTORY_SEPARATOR . 'byond-bin';
        $repoDir = $root . DIRECTORY_SEPARATOR . 'repo';
        $cacheDir = $root . DIRECTORY_SEPARATOR . 'cache';
        mkdir($binDir, 0700, true);
        mkdir($repoDir, 0700, true);

        file_put_contents($binDir . DIRECTORY_SEPARATOR . 'dm.exe', 'stub');
        file_put_contents($binDir . DIRECTORY_SEPARATOR . 'dd.exe', 'stub');
        file_put_contents($binDir . DIRECTORY_SEPARATOR . 'dreamseeker.exe', 'stub');
        file_put_contents($repoDir . DIRECTORY_SEPARATOR . 'civ13.dme', "#include \"maps\\nomads\\nomads_gaia.dmm\"\n");
        $probe = $root . DIRECTORY_SEPARATOR . 'rave_probe.dm';
        file_put_contents($probe, "// probe\n");

        $toolchain = ByondToolchain::discover($binDir, '516.1694');
        self::assertSame('[REDACTED]', $toolchain->toSanitizedArray()['bin_dir']);

        $compileCalls = 0;
        $runner = new class ($compileCalls) implements BuildProcessRunnerInterface {
            public function __construct(private int &$calls)
            {
            }

            public function run(array $argv, string $cwd): array
            {
                $this->calls++;
                $dme = $argv[3];
                $base = substr($dme, 0, -4);
                file_put_contents($cwd . DIRECTORY_SEPARATOR . $base . '.dmb', 'DMB_BYTES');
                file_put_contents($cwd . DIRECTORY_SEPARATOR . $base . '.rsc', 'RSC_BYTES');

                return ['exit_code' => 0, 'output' => '0 errors, 0 warnings'];
            }
        };

        $builder = new HermeticBuilder($cacheDir, $runner);
        $first = $builder->build($toolchain, $repoDir, 'civ13.dme', $probe, 'abc123');
        self::assertFalse($first['cache_hit']);
        self::assertSame(1, $compileCalls);
        self::assertFileExists($first['dmb_path']);
        self::assertFileExists((string) $first['rsc_path']);

        // Repo checkout stays clean (no temp .dme/.dm/.dmb left behind).
        self::assertSame(['civ13.dme'], array_values(array_diff(scandir($repoDir) ?: [], ['.', '..'])));

        // Second build with identical inputs hits cache without invoking DreamMaker.
        $second = $builder->build($toolchain, $repoDir, 'civ13.dme', $probe, 'abc123');
        self::assertTrue($second['cache_hit']);
        self::assertSame($first['cache_key'], $second['cache_key']);
        self::assertSame(1, $compileCalls);

        // Changing map override produces a distinct cache key.
        $third = $builder->build($toolchain, $repoDir, 'civ13.dme', $probe, 'abc123', 'maps\\nomads\\nomads_gaia.dmm', 'maps\\1903\\verdun.dmm');
        self::assertFalse($third['cache_hit']);
        self::assertNotSame($first['cache_key'], $third['cache_key']);
        self::assertSame(2, $compileCalls);
    }

    public function testBuildKeyIsDeterministicAndRejectsBadSha(): void
    {
        $k1 = BuildKey::compute('ABC', '516.1694', 'civ13.dme', str_repeat('a', 64));
        $k2 = BuildKey::compute('abc', '516.1694', 'civ13.dme', str_repeat('A', 64));
        self::assertSame($k1, $k2);

        $this->expectException(\InvalidArgumentException::class);
        BuildKey::compute('abc', '516.1694', 'civ13.dme', 'short');
    }

    public function testCompilerFailureThrowsAndCleansTempFiles(): void
    {
        $root = $this->makeTempDir();
        $binDir = $root . DIRECTORY_SEPARATOR . 'bin';
        $repoDir = $root . DIRECTORY_SEPARATOR . 'repo';
        mkdir($binDir, 0700, true);
        mkdir($repoDir, 0700, true);
        file_put_contents($binDir . DIRECTORY_SEPARATOR . 'DreamMaker', 'stub');
        file_put_contents($binDir . DIRECTORY_SEPARATOR . 'DreamDaemon', 'stub');
        file_put_contents($repoDir . DIRECTORY_SEPARATOR . 'game.dme', "\n");
        $probe = $root . DIRECTORY_SEPARATOR . 'probe.dm';
        file_put_contents($probe, "// bad\n");

        $toolchain = ByondToolchain::discover($binDir, '516.1694');
        $failing = new class () implements BuildProcessRunnerInterface {
            public function run(array $argv, string $cwd): array
            {
                return ['exit_code' => 1, 'output' => 'error: syntax error'];
            }
        };

        $builder = new HermeticBuilder($root . DIRECTORY_SEPARATOR . 'cache', $failing);
        try {
            $builder->build($toolchain, $repoDir, 'game.dme', $probe, 'deadbeef');
            self::fail('Expected RuntimeException on compiler failure.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('DreamMaker failed', $e->getMessage());
        }
        self::assertSame(['game.dme'], array_values(array_diff(scandir($repoDir) ?: [], ['.', '..'])));
    }

    private function makeTempDir(): string
    {
        $dir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-byond-build-' . bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    private function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $p = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($p) && !is_link($p)) {
                $this->removeDir($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    }
}
