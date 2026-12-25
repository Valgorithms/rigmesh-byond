<?php

declare(strict_types=1);

namespace Valgorithms\Rigmesh\Byond;

use RuntimeException;
use Valgorithms\Rigmesh\Protocol\Privacy\PrivacySanitizer;

/**
 * Supervises one persistent DreamDaemon world and 1-to-N DreamSeeker cameras,
 * handling warm-up takes, multi-camera capture on the same beat wave, mid-take
 * disconnect detection with `repro_incident` logging + camera reconnect, and
 * QA-gated spare-take retries.
 */
final class DreamSessionSupervisor
{
    public const string RESULT_SCHEMA = 'rigmesh.byond.session_result.v1';

    public function __construct(private readonly SessionAdapterInterface $adapter)
    {
    }

    /**
     * Execute a sequence of CaptureRequests on a single persistent world (preserving continuity).
     *
     * @param list<CaptureRequest> $requests
     * @return array<string, mixed>
     */
    public function runSession(FilmSessionConfig $config, array $requests): array
    {
        $incidents = [];
        $takeResults = [];
        $allPassed = true;

        $this->adapter->startWorld($config);
        try {
            foreach ($config->cameras as $cam) {
                $this->adapter->startCamera($config, $cam);
            }

            if ($config->warmupTake) {
                $warmReq = new CaptureRequest('take', 'warm', 4, 4.0);
                foreach ($config->cameras as $cam) {
                    if (!$this->adapter->isCameraAlive($config, $cam)) {
                        $this->adapter->startCamera($config, $cam);
                    }
                    $this->adapter->recordTake($config, $cam, $warmReq, 1);
                }
            }

            foreach ($requests as $request) {
                foreach ($config->cameras as $cam) {
                    $maxAttempts = 1 + $config->maxRetriesPerTake;
                    $accepted = false;
                    $attemptsUsed = 0;
                    $lastClip = null;
                    $lastQc = null;

                    for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
                        $attemptsUsed = $attempt;
                        if (!$this->adapter->isWorldAlive($config)) {
                            $incidents[] = [
                                'kind' => 'world_exit',
                                'session_id' => $config->sessionId,
                                'camera_id' => $cam->cameraId,
                                'take' => $request->name,
                                'attempt' => $attempt,
                                'reason' => 'DreamDaemon exited before take started.',
                            ];
                            throw new RuntimeException('DreamDaemon exited unexpectedly during filming session.');
                        }
                        if (!$this->adapter->isCameraAlive($config, $cam)) {
                            $this->adapter->startCamera($config, $cam);
                        }

                        $outcome = $this->adapter->recordTake($config, $cam, $request, $attempt);
                        $lastClip = $outcome['clip_path'];
                        $lastQc = $outcome['qc']->toArray();

                        if ($outcome['disconnected']) {
                            $reason = PrivacySanitizer::sanitizeString(
                                (string) ($outcome['disconnect_reason'] ?? 'DreamSeeker disconnected mid-take.'),
                            );
                            $incidents[] = [
                                'kind' => 'camera_disconnect',
                                'session_id' => $config->sessionId,
                                'camera_id' => $cam->cameraId,
                                'take' => $request->name,
                                'attempt' => $attempt,
                                'reason' => $reason,
                            ];
                            // Reconnect camera before spare retry.
                            $this->adapter->stopCamera($config, $cam);
                            if ($attempt < $maxAttempts) {
                                $this->adapter->startCamera($config, $cam);
                            }
                            continue;
                        }

                        if ($outcome['qc']->passed) {
                            $accepted = true;
                            break;
                        }

                        $incidents[] = [
                            'kind' => 'qc_failed',
                            'session_id' => $config->sessionId,
                            'camera_id' => $cam->cameraId,
                            'take' => $request->name,
                            'attempt' => $attempt,
                            'reason' => implode('; ', $outcome['qc']->failures),
                        ];
                    }

                    if (!$accepted) {
                        $allPassed = false;
                    }

                    $takeResults[] = [
                        'take' => $request->name,
                        'kind' => $request->kind,
                        'camera_id' => $cam->cameraId,
                        'camera_mode' => $cam->mode,
                        'peer_id' => $cam->peerId,
                        'passed' => $accepted,
                        'attempts' => $attemptsUsed,
                        'clip_path' => $lastClip,
                        'qc' => $lastQc,
                    ];
                }
            }
        } finally {
            foreach ($config->cameras as $cam) {
                $this->adapter->stopCamera($config, $cam);
            }
            $this->adapter->stopWorld($config);
        }

        return [
            'schema' => self::RESULT_SCHEMA,
            'session_id' => $config->sessionId,
            'passed' => $allPassed,
            'camera_count' => count($config->cameras),
            'takes' => $takeResults,
            'incidents' => $incidents,
            'provenance' => 'measured',
        ];
    }
}
