<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use InvalidArgumentException;

/**
 * Computes deterministic SHA-256 content-addressed cache keys for hermetic
 * DreamMaker builds.
 */
final class BuildKey
{
    public static function compute(
        string $gitCommit,
        string $byondVersion,
        string $dmeRelativePath,
        string $probeSha256,
        ?string $mapOverride = null,
    ): string {
        $commit = strtolower(trim($gitCommit));
        $version = trim($byondVersion);
        $dme = str_replace('\\', '/', trim($dmeRelativePath));
        $probeHash = strtolower(trim($probeSha256));
        $map = $mapOverride !== null ? str_replace('\\', '/', trim($mapOverride)) : '';

        if ($commit === '' || $version === '' || $dme === '') {
            throw new InvalidArgumentException('gitCommit, byondVersion, and dmeRelativePath are required.');
        }
        if (preg_match('/^[a-f0-9]{64}$/D', $probeHash) !== 1) {
            throw new InvalidArgumentException('probeSha256 must be a 64-character hex SHA-256 digest.');
        }

        $material = json_encode([
            'schema' => 'rigmesh.byond.build_key.v1',
            'git_commit' => $commit,
            'byond_version' => $version,
            'dme' => $dme,
            'probe_sha256' => $probeHash,
            'map_override' => $map,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return hash('sha256', $material);
    }
}
