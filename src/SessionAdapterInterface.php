<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use Valgorithms\Rigmesh\Capture\TakeQualityReport;

/**
 * Injectable adapter supervising DreamDaemon and 1-to-N DreamSeeker camera clients.
 * Allows deterministic offline testing of disconnects, reconnects, multi-cam takes,
 * and QA-triggered retries without launching live GUIs.
 */
interface SessionAdapterInterface
{
    public function startWorld(FilmSessionConfig $config): void;

    public function startCamera(FilmSessionConfig $config, CameraEndpointSpec $camera): void;

    public function isWorldAlive(FilmSessionConfig $config): bool;

    public function isCameraAlive(FilmSessionConfig $config, CameraEndpointSpec $camera): bool;

    /**
     * Record a single take (or warm-up) from one camera.
     *
     * @return array{
     *   clip_path: string,
     *   disconnected: bool,
     *   disconnect_reason?: string,
     *   qc: TakeQualityReport
     * }
     */
    public function recordTake(
        FilmSessionConfig $config,
        CameraEndpointSpec $camera,
        CaptureRequest $request,
        int $attempt,
    ): array;

    public function stopCamera(FilmSessionConfig $config, CameraEndpointSpec $camera): void;

    public function stopWorld(FilmSessionConfig $config): void;
}
