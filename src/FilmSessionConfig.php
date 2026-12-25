<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use InvalidArgumentException;

/**
 * Configuration for one supervised DreamDaemon + 1..N DreamSeeker filming session.
 */
final readonly class FilmSessionConfig
{
    /**
     * @param array<string, string> $worldParams
     * @param list<CameraEndpointSpec> $cameras
     */
    public function __construct(
        public string $sessionId,
        public string $runDir,
        public int $port = 11020,
        public array $worldParams = [],
        public array $cameras = [],
        public int $maxRetriesPerTake = 2,
        public bool $warmupTake = true,
        public float $qaMinUniqueFps = 22.0,
        public int $qaMaxHoldFrames = 2,
        public float $qaMaxFlashesPerSecond = 3.0,
    ) {
        if ($this->sessionId === '' || preg_match('/^[A-Za-z0-9._-]{1,64}$/D', $this->sessionId) !== 1) {
            throw new InvalidArgumentException("Invalid sessionId: '{$this->sessionId}'.");
        }
        if ($this->port < 1024 || $this->port > 65535) {
            throw new InvalidArgumentException('port must be between 1024 and 65535.');
        }
        if ($this->cameras === []) {
            throw new InvalidArgumentException('FilmSessionConfig requires at least one camera.');
        }
        if ($this->maxRetriesPerTake < 0 || $this->maxRetriesPerTake > 10) {
            throw new InvalidArgumentException('maxRetriesPerTake must be between 0 and 10.');
        }
    }

    public function buildParamsQuery(): string
    {
        return http_build_query($this->worldParams, '', '&', PHP_QUERY_RFC3986);
    }
}
