<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use InvalidArgumentException;
use RuntimeException;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * Resolves DreamMaker, DreamDaemon, and optional DreamSeeker binaries inside an
 * explicit BYOND bin directory with symlink refusal and sanitized reporting.
 */
final readonly class ByondToolchain
{
    public function __construct(
        public string $binDir,
        public string $dreamMaker,
        public string $dreamDaemon,
        public ?string $dreamSeeker = null,
        public string $version = 'unknown',
    ) {
    }

    public static function discover(string $byondBinDir, string $version = 'unknown'): self
    {
        $dir = rtrim($byondBinDir, '\\/');
        if ($dir === '' || str_contains($dir, "\0")) {
            throw new InvalidArgumentException('BYOND bin directory must not be empty.');
        }
        if (is_link($dir)) {
            throw new RuntimeException('Refusing symlinked BYOND bin directory.');
        }
        if (!is_dir($dir)) {
            throw new RuntimeException('BYOND bin directory does not exist.');
        }

        $dm = self::findExecutable($dir, ['dm.exe', 'DreamMaker']);
        $dd = self::findExecutable($dir, ['dd.exe', 'DreamDaemon']);
        $ds = self::findExecutable($dir, ['dreamseeker.exe', 'dreamseeker'], required: false);

        return new self(
            binDir: $dir,
            dreamMaker: (string) $dm,
            dreamDaemon: (string) $dd,
            dreamSeeker: $ds,
            version: trim($version) !== '' ? trim($version) : 'unknown',
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toSanitizedArray(): array
    {
        return [
            'bin_dir' => PrivacySanitizer::REDACTED,
            'dream_maker' => basename($this->dreamMaker),
            'dream_daemon' => basename($this->dreamDaemon),
            'dream_seeker' => $this->dreamSeeker !== null ? basename($this->dreamSeeker) : null,
            'version' => $this->version,
        ];
    }

    /**
     * @param list<string> $candidates
     */
    private static function findExecutable(string $dir, array $candidates, bool $required = true): ?string
    {
        foreach ($candidates as $name) {
            $path = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_link($path)) {
                throw new RuntimeException("Refusing symlinked BYOND executable: {$name}.");
            }
            if (is_file($path)) {
                return $path;
            }
        }
        if ($required) {
            throw new RuntimeException('Missing required BYOND executable (' . implode(' / ', $candidates) . ').');
        }

        return null;
    }
}
