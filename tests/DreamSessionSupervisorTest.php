<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond\Tests;

use PHPUnit\Framework\TestCase;
use Valgorithms\Rigmesh\Byond\CameraEndpointSpec;
use Valgorithms\Rigmesh\Byond\CaptureRequest;
use Valgorithms\Rigmesh\Byond\DreamSessionSupervisor;
use Valgorithms\Rigmesh\Byond\FilmSessionConfig;
use Valgorithms\Rigmesh\Byond\SessionAdapterInterface;
use Valgorithms\Rigmesh\Capture\TakeQualityReport;

final class DreamSessionSupervisorTest extends TestCase
{
    public function testMultiCamDisconnectReconnectAndQcRetry(): void
    {
        $camStarts = [];
        $worldStops = 0;

        $adapter = new class ($camStarts, $worldStops) implements SessionAdapterInterface {
            /** @param array<string, int> $starts */
            public function __construct(
                private array &$starts,
                private int &$stops,
            ) {
            }

            public function startWorld(FilmSessionConfig $config): void
            {
            }

            public function startCamera(FilmSessionConfig $config, CameraEndpointSpec $camera): void
            {
                $this->starts[$camera->cameraId] = ($this->starts[$camera->cameraId] ?? 0) + 1;
            }

            public function isWorldAlive(FilmSessionConfig $config): bool
            {
                return true;
            }

            public function isCameraAlive(FilmSessionConfig $config, CameraEndpointSpec $camera): bool
            {
                return true;
            }

            public function recordTake(FilmSessionConfig $config, CameraEndpointSpec $camera, CaptureRequest $request, int $attempt): array
            {
                // Simulate the 5-in-30 upper-floor disconnect on gallery camera attempt 1.
                if ($request->name === 's19_gallery_turn' && $camera->cameraId === 'gallery' && $attempt === 1) {
                    return [
                        'clip_path' => 'takes/spoiled.mp4',
                        'disconnected' => true,
                        'disconnect_reason' => 'client disconnected turning on upper floor',
                        'qc' => new TakeQualityReport(false, 10, 10, 10.0, 0, 0.0, 0, ['disconnected']),
                    ];
                }
                // Simulate flash-rate QA failure on floor camera attempt 1.
                if ($request->name === 's19_gallery_turn' && $camera->cameraId === 'floor' && $attempt === 1) {
                    return [
                        'clip_path' => 'takes/flash_bad.mp4',
                        'disconnected' => false,
                        'qc' => new TakeQualityReport(false, 50, 50, 25.0, 0, 4.5, 2, ['flash rate > 3 Hz']),
                    ];
                }

                return [
                    'clip_path' => "takes/{$camera->cameraId}_{$request->name}_a{$attempt}.mp4",
                    'disconnected' => false,
                    'qc' => new TakeQualityReport(true, 100, 100, 25.0, 0, 1.5, 0, []),
                ];
            }

            public function stopCamera(FilmSessionConfig $config, CameraEndpointSpec $camera): void
            {
            }

            public function stopWorld(FilmSessionConfig $config): void
            {
                $this->stops++;
            }
        };

        $config = new FilmSessionConfig(
            sessionId: 'rave_act3',
            runDir: 'run',
            port: 11020,
            worldParams: ['film' => 'rave', 'world_fps' => '25'],
            cameras: [
                new CameraEndpointSpec('floor', 'local', '127.0.0.1:11020', 'offscreen'),
                new CameraEndpointSpec('gallery', 'remote-tunnel', '127.0.0.1:21020', 'offscreen', peerId: 'peer_16x'),
            ],
            maxRetriesPerTake: 2,
            warmupTake: true,
        );

        $supervisor = new DreamSessionSupervisor($adapter);
        $report = $supervisor->runSession($config, [new CaptureRequest('take', 's19_gallery_turn', 4, 5.1)]);

        self::assertTrue($report['passed']);
        self::assertSame(2, $report['camera_count']);
        self::assertCount(2, $report['takes']);
        self::assertSame(2, $report['takes'][0]['attempts']); // floor retried after QC failure
        self::assertSame(2, $report['takes'][1]['attempts']); // gallery retried after disconnect
        self::assertSame(2, $camStarts['gallery']); // reconnected after disconnect
        self::assertSame(1, $worldStops);
        self::assertCount(2, $report['incidents']);
        self::assertSame('qc_failed', $report['incidents'][0]['kind']);
        self::assertSame('camera_disconnect', $report['incidents'][1]['kind']);
    }
}
