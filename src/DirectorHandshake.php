<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use InvalidArgumentException;
use JsonException;
use RuntimeException;

/**
 * Backward-compatible file-based filming handshake matching Civ13/PS13 world probes:
 *   - `phase.json`
 *   - `request.txt`
 *   - `takes/<kind>_<name>.started|done`
 *   - `answer.txt`
 *   - `result.json`
 * All writes are atomic and symlink-safe.
 */
final class DirectorHandshake
{
    /**
     * Prepare an isolated run directory with compiled DMB/RSC, optional config copy,
     * line toggles (e.g. `['#DAYNIGHT_CLIENT_TINT' => 'DAYNIGHT_CLIENT_TINT']`),
     * and fresh `takes/` + `setup/` folders.
     *
     * @param array<string, string> $configLineOverrides
     */
    public static function prepareRunDirectory(
        string $runDir,
        string $dmbPath,
        ?string $rscPath = null,
        ?string $configSourceDir = null,
        array $configLineOverrides = [],
    ): void {
        $dir = rtrim($runDir, '\\/');
        if ($dir === '' || str_contains($dir, "\0")) {
            throw new InvalidArgumentException('Run directory must not be empty.');
        }
        if (is_link($dir)) {
            throw new RuntimeException('Refusing symlinked run directory.');
        }
        if (!is_dir($dir) && !@mkdir($dir, 0700, true) && !is_dir($dir)) {
            throw new RuntimeException('Unable to create run directory.');
        }
        foreach (['takes', 'setup'] as $sub) {
            $subPath = $dir . DIRECTORY_SEPARATOR . $sub;
            if (!is_dir($subPath) && !@mkdir($subPath, 0700, true) && !is_dir($subPath)) {
                throw new RuntimeException("Unable to create run subdirectory '{$sub}'.");
            }
        }

        if (is_link($dmbPath) || !is_file($dmbPath)) {
            throw new RuntimeException('DMB artifact does not exist or is a symlink.');
        }
        self::atomicWrite($dir . DIRECTORY_SEPARATOR . 'probe.dmb', (string) file_get_contents($dmbPath));

        if ($rscPath !== null && $rscPath !== '') {
            if (is_link($rscPath) || !is_file($rscPath)) {
                throw new RuntimeException('RSC artifact does not exist or is a symlink.');
            }
            self::atomicWrite($dir . DIRECTORY_SEPARATOR . 'probe.rsc', (string) file_get_contents($rscPath));
        }

        if ($configSourceDir !== null && $configSourceDir !== '') {
            if (is_link($configSourceDir) || !is_dir($configSourceDir)) {
                throw new RuntimeException('Config source directory does not exist or is a symlink.');
            }
            $dstCfg = $dir . DIRECTORY_SEPARATOR . 'config';
            self::copyDirectory($configSourceDir, $dstCfg);
            $cfgFile = $dstCfg . DIRECTORY_SEPARATOR . 'config.txt';
            if ($configLineOverrides !== [] && is_file($cfgFile) && !is_link($cfgFile)) {
                $content = (string) file_get_contents($cfgFile);
                foreach ($configLineOverrides as $search => $replace) {
                    $content = str_replace($search, $replace, $content);
                }
                self::atomicWrite($cfgFile, $content);
            }
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function readPhase(string $runDir): ?array
    {
        return self::readJsonFile(rtrim($runDir, '\\/') . DIRECTORY_SEPARATOR . 'phase.json');
    }

    public static function readRequest(string $runDir): ?CaptureRequest
    {
        $path = rtrim($runDir, '\\/') . DIRECTORY_SEPARATOR . 'request.txt';
        if (is_link($path)) {
            throw new RuntimeException('Refusing symlinked request.txt.');
        }
        if (!is_file($path)) {
            return null;
        }
        $raw = trim((string) file_get_contents($path));
        if ($raw === '') {
            return null;
        }

        return CaptureRequest::parseLine($raw);
    }

    /**
     * @return array<string, mixed>|null
     */
    public static function readResult(string $runDir): ?array
    {
        return self::readJsonFile(rtrim($runDir, '\\/') . DIRECTORY_SEPARATOR . 'result.json');
    }

    public static function writeTakeMarker(string $runDir, string $kind, string $name, string $stage): string
    {
        if (!in_array($kind, ['still', 'take'], true)) {
            throw new InvalidArgumentException("Invalid marker kind: '{$kind}'.");
        }
        if (!in_array($stage, ['started', 'done'], true)) {
            throw new InvalidArgumentException("Invalid marker stage: '{$stage}'.");
        }
        if ($name === '.' || $name === '..' || str_contains($name, '..') || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $name) !== 1) {
            throw new InvalidArgumentException("Invalid marker name: '{$name}'.");
        }
        $takesDir = rtrim($runDir, '\\/') . DIRECTORY_SEPARATOR . 'takes';
        if (is_link($takesDir)) {
            throw new RuntimeException('Refusing symlinked takes directory.');
        }
        if (!is_dir($takesDir) && !@mkdir($takesDir, 0700, true) && !is_dir($takesDir)) {
            throw new RuntimeException('Unable to create takes directory.');
        }
        $marker = $takesDir . DIRECTORY_SEPARATOR . "{$kind}_{$name}.{$stage}";
        self::atomicWrite($marker, (string) time() . "\n");

        return $marker;
    }

    public static function writeDialogAnswer(string $runDir, string $answer): string
    {
        $path = rtrim($runDir, '\\/') . DIRECTORY_SEPARATOR . 'answer.txt';
        self::atomicWrite($path, trim($answer) . "\n");

        return $path;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function readJsonFile(string $path): ?array
    {
        if (is_link($path)) {
            throw new RuntimeException('Refusing symlinked JSON handshake file.');
        }
        if (!is_file($path)) {
            return null;
        }
        $raw = (string) file_get_contents($path);
        if (trim($raw) === '') {
            return null;
        }
        try {
            $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException('Failed to parse handshake JSON.', 0, $e);
        }

        return is_array($data) ? $data : null;
    }

    private static function copyDirectory(string $src, string $dst): void
    {
        if (!is_dir($dst) && !@mkdir($dst, 0700, true) && !is_dir($dst)) {
            throw new RuntimeException('Unable to create config destination directory.');
        }
        $entries = @scandir($src);
        if (!is_array($entries)) {
            return;
        }
        foreach ($entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $s = $src . DIRECTORY_SEPARATOR . $entry;
            $d = $dst . DIRECTORY_SEPARATOR . $entry;
            if (is_link($s)) {
                continue;
            }
            if (is_dir($s)) {
                self::copyDirectory($s, $d);
            } elseif (is_file($s)) {
                self::atomicWrite($d, (string) file_get_contents($s));
            }
        }
    }

    private static function atomicWrite(string $path, string $data): void
    {
        if (is_link($path)) {
            throw new RuntimeException('Refusing symlinked handshake target path.');
        }
        $tmp = $path . '.' . bin2hex(random_bytes(5)) . '.tmp';
        if (@file_put_contents($tmp, $data) !== strlen($data)) {
            @unlink($tmp);

            throw new RuntimeException('Unable to write handshake temp file.');
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);

            throw new RuntimeException('Unable to atomically replace handshake file.');
        }
    }
}
