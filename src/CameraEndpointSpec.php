<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use InvalidArgumentException;
use Valgorithms\Rigmesh\Capture\CaptureSpec;

/**
 * Describes one observer DreamSeeker camera attached to a filming session,
 * either locally (`offscreen` by default) or on another PC via a Rigmesh AEAD TCP tunnel.
 */
final readonly class CameraEndpointSpec
{
    private const string ID_PATTERN = '/^[A-Za-z0-9._-]{1,64}$/D';

    public function __construct(
        public string $cameraId,
        public string $mode = 'local',
        public string $connectAddress = '127.0.0.1:11020',
        public string $windowMode = 'offscreen',
        public ?string $peerId = null,
        public ?CaptureSpec $captureSpec = null,
    ) {
        if (preg_match(self::ID_PATTERN, $this->cameraId) !== 1) {
            throw new InvalidArgumentException("Invalid cameraId: '{$this->cameraId}'.");
        }
        if (!in_array($this->mode, ['local', 'remote-tunnel'], true)) {
            throw new InvalidArgumentException("Unsupported camera mode: '{$this->mode}'.");
        }
        if (!in_array($this->windowMode, CaptureSpec::WINDOW_MODES, true)) {
            throw new InvalidArgumentException("Unsupported windowMode: '{$this->windowMode}'.");
        }
        if ($this->connectAddress === '' || !str_contains($this->connectAddress, ':')) {
            throw new InvalidArgumentException('connectAddress must be host:port.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'camera_id' => $this->cameraId,
            'mode' => $this->mode,
            'connect_address' => $this->connectAddress,
            'window_mode' => $this->windowMode,
            'peer_id' => $this->peerId,
            'capture_spec' => ($this->captureSpec ?? new CaptureSpec(windowMode: $this->windowMode))->toArray(),
        ];
    }
}
