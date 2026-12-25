<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * Hermetic, content-addressed DreamMaker builder.
 *
 * Injects a temporary probe `#include` (and optional map line override) into a
 * temporary `.dme` inside the checkout, never modifies tracked files, always
 * cleans up temporary build files, and caches `(probe.dmb, probe.rsc, build-manifest.json)`
 * by BuildKey so repeated filming runs and worker PCs reuse identical builds.
 */
final class HermeticBuilder
{
    public const string MANIFEST_SCHEMA = 'rigmesh.byond.build.v1';

    private readonly BuildProcessRunnerInterface $runner;

    public function __construct(
        private readonly string $cacheDir,
        ?BuildProcessRunnerInterface $runner = null,
    ) {
        $trimmed = rtrim($this->cacheDir, '\\/');
        if ($trimmed === '' || str_contains($trimmed, "\0")) {
            throw new InvalidArgumentException('Cache directory must not be empty.');
        }
        if (is_link($trimmed)) {
            throw new RuntimeException('Refusing symlinked BYOND build cache directory.');
        }
        $this->runner = $runner ?? self::defaultRunner();
    }

    /**
     * Build (or return cached) DMB + RSC bundle for a checkout + staging probe.
     *
     * @return array{
     *   schema: string,
     *   cache_key: string,
     *   cache_hit: bool,
     *   dmb_path: string,
     *   rsc_path: ?string,
     *   manifest_path: string,
     *   dmb_sha256: string,
     *   rsc_sha256: ?string,
     *   provenance: string
     * }
     */
    public function build(
        ByondToolchain $toolchain,
        string $repoDir,
        string $dmeRelativePath,
        string $probeFilePath,
        string $gitCommit,
        ?string $mapReplaceFrom = null,
        ?string $mapReplaceTo = null,
    ): array {
        $realRepo = rtrim($repoDir, '\\/');
        if (is_link($realRepo) || !is_dir($realRepo)) {
            throw new RuntimeException('Invalid repository directory for BYOND build.');
        }
        if (is_link($probeFilePath) || !is_file($probeFilePath)) {
            throw new RuntimeException('Probe file does not exist or is a symlink.');
        }

        $dmeRelNorm = str_replace('\\', '/', ltrim($dmeRelativePath, '\\/'));
        if (str_contains($dmeRelNorm, '..')) {
            throw new InvalidArgumentException('dmeRelativePath must not traverse parent directories.');
        }
        $sourceDme = $realRepo . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $dmeRelNorm);
        if (is_link($sourceDme) || !is_file($sourceDme)) {
            throw new RuntimeException("Source DME not found: {$dmeRelNorm}");
        }

        $probeBytes = (string) file_get_contents($probeFilePath);
        $probeSha = hash('sha256', $probeBytes);
        $cacheKey = BuildKey::compute(
            gitCommit: $gitCommit,
            byondVersion: $toolchain->version,
            dmeRelativePath: $dmeRelNorm,
            probeSha256: $probeSha,
            mapOverride: $mapReplaceTo,
        );

        $entryDir = rtrim($this->cacheDir, '\\/') . DIRECTORY_SEPARATOR . $cacheKey;
        $cachedDmb = $entryDir . DIRECTORY_SEPARATOR . 'probe.dmb';
        $cachedRsc = $entryDir . DIRECTORY_SEPARATOR . 'probe.rsc';
        $manifestPath = $entryDir . DIRECTORY_SEPARATOR . 'build-manifest.json';

        if (!is_link($entryDir) && is_file($cachedDmb) && is_file($manifestPath)) {
            return [
                'schema' => self::MANIFEST_SCHEMA,
                'cache_key' => $cacheKey,
                'cache_hit' => true,
                'dmb_path' => $cachedDmb,
                'rsc_path' => is_file($cachedRsc) ? $cachedRsc : null,
                'manifest_path' => $manifestPath,
                'dmb_sha256' => (string) hash_file('sha256', $cachedDmb),
                'rsc_sha256' => is_file($cachedRsc) ? (string) hash_file('sha256', $cachedRsc) : null,
                'provenance' => 'measured',
            ];
        }

        $dmeContent = (string) file_get_contents($sourceDme);
        if ($mapReplaceFrom !== null && $mapReplaceFrom !== '' && $mapReplaceTo !== null && $mapReplaceTo !== '') {
            $dmeContent = str_replace($mapReplaceFrom, $mapReplaceTo, $dmeContent);
        }

        $nonce = bin2hex(random_bytes(5));
        $tmpProbeName = ".rigmesh_probe_{$nonce}.dm";
        $tmpDmeName = ".rigmesh_film_{$nonce}.dme";
        $tmpDmbName = ".rigmesh_film_{$nonce}.dmb";
        $tmpRscName = ".rigmesh_film_{$nonce}.rsc";

        $tmpProbePath = $realRepo . DIRECTORY_SEPARATOR . $tmpProbeName;
        $tmpDmePath = $realRepo . DIRECTORY_SEPARATOR . $tmpDmeName;
        $tmpDmbPath = $realRepo . DIRECTORY_SEPARATOR . $tmpDmbName;
        $tmpRscPath = $realRepo . DIRECTORY_SEPARATOR . $tmpRscName;

        $dmeContent = rtrim($dmeContent) . "\n#include \"{$tmpProbeName}\"\n";

        try {
            if (@file_put_contents($tmpProbePath, $probeBytes) !== strlen($probeBytes)) {
                throw new RuntimeException('Unable to write temporary probe DM file.');
            }
            if (@file_put_contents($tmpDmePath, $dmeContent) !== strlen($dmeContent)) {
                throw new RuntimeException('Unable to write temporary film DME file.');
            }

            $res = $this->runner->run([$toolchain->dreamMaker, '-max_errors', '0', $tmpDmeName], $realRepo);
            if ($res['exit_code'] !== 0) {
                $sanitizedOut = PrivacySanitizer::sanitizeString(substr($res['output'], 0, 2000));

                throw new RuntimeException("DreamMaker failed (exit {$res['exit_code']}): {$sanitizedOut}");
            }
            if (!is_file($tmpDmbPath)) {
                throw new RuntimeException('DreamMaker exited 0 but did not produce a .dmb artifact.');
            }

            if (!is_dir($entryDir) && !@mkdir($entryDir, 0700, true) && !is_dir($entryDir)) {
                throw new RuntimeException('Unable to create BYOND build cache directory.');
            }

            $dmbData = (string) file_get_contents($tmpDmbPath);
            self::atomicWrite($cachedDmb, $dmbData);
            $dmbSha = hash('sha256', $dmbData);

            $rscSha = null;
            $rscOut = null;
            if (is_file($tmpRscPath)) {
                $rscData = (string) file_get_contents($tmpRscPath);
                self::atomicWrite($cachedRsc, $rscData);
                $rscSha = hash('sha256', $rscData);
                $rscOut = $cachedRsc;
            }

            $manifest = [
                'schema' => self::MANIFEST_SCHEMA,
                'cache_key' => $cacheKey,
                'git_commit' => strtolower(trim($gitCommit)),
                'byond_version' => $toolchain->version,
                'dme' => $dmeRelNorm,
                'probe_sha256' => $probeSha,
                'map_override' => $mapReplaceTo,
                'dmb_sha256' => $dmbSha,
                'rsc_sha256' => $rscSha,
                'built_at_unix' => time(),
                'provenance' => 'measured',
            ];
            self::atomicWrite($manifestPath, json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");

            return [
                'schema' => self::MANIFEST_SCHEMA,
                'cache_key' => $cacheKey,
                'cache_hit' => false,
                'dmb_path' => $cachedDmb,
                'rsc_path' => $rscOut,
                'manifest_path' => $manifestPath,
                'dmb_sha256' => $dmbSha,
                'rsc_sha256' => $rscSha,
                'provenance' => 'measured',
            ];
        } finally {
            @unlink($tmpProbePath);
            @unlink($tmpDmePath);
            @unlink($tmpDmbPath);
            @unlink($tmpRscPath);
        }
    }

    private static function atomicWrite(string $path, string $data): void
    {
        $tmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
        if (@file_put_contents($tmp, $data) !== strlen($data)) {
            @unlink($tmp);

            throw new RuntimeException('Unable to write cache artifact temp file.');
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);

            throw new RuntimeException('Unable to atomically replace cache artifact.');
        }
    }

    private static function defaultRunner(): BuildProcessRunnerInterface
    {
        return new class () implements BuildProcessRunnerInterface {
            public function run(array $argv, string $cwd): array
            {
                $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rigmesh-dm-' . bin2hex(random_bytes(5));
                @mkdir($tmpDir, 0700, true);
                $outFile = $tmpDir . DIRECTORY_SEPARATOR . 'dm.out';
                $errFile = $tmpDir . DIRECTORY_SEPARATOR . 'dm.err';
                try {
                    $pipes = [];
                    $proc = @proc_open(
                        $argv,
                        [0 => ['pipe', 'r'], 1 => ['file', $outFile, 'wb'], 2 => ['file', $errFile, 'wb']],
                        $pipes,
                        $cwd,
                        null,
                        ['bypass_shell' => true],
                    );
                    if (!is_resource($proc)) {
                        return ['exit_code' => -1, 'output' => 'Failed to spawn DreamMaker process.'];
                    }
                    if (isset($pipes[0]) && is_resource($pipes[0])) {
                        fclose($pipes[0]);
                    }
                    $code = proc_close($proc);
                    $out = (is_file($outFile) ? (string) file_get_contents($outFile) : '')
                        . "\n"
                        . (is_file($errFile) ? (string) file_get_contents($errFile) : '');

                    return ['exit_code' => $code, 'output' => trim($out)];
                } finally {
                    @unlink($outFile);
                    @unlink($errFile);
                    @rmdir($tmpDir);
                }
            }
        };
    }
}
