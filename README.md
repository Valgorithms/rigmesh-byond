# rigmesh-byond

DreamMaker hermetic build cache, supervised `DreamDaemon` + multi-`DreamSeeker` filming sessions, disconnect detection & auto-retry, backward-compatible `request.txt` director handshake, and continuity-aware storyboard scheduler for **rigmesh** (PHP 8.6).

## Components

- **`ByondToolchain`**: Cross-OS BYOND binary discovery (`dm.exe`/`dd.exe`/`dreamseeker.exe` on Windows, `DreamMaker`/`DreamDaemon` on Linux) with symlink refusal and sanitized summaries.
- **`BuildKey` & `HermeticBuilder`**: Content-addressed build cache keyed by `(git_commit, byond_version, dme_path, probe_sha256, map_override)`. Injects temporary `#include` / map overrides without dirtying the checkout, compiles with `DreamMaker -max_errors 0`, and stores `(probe.dmb, probe.rsc, build-manifest.json)` atomically.
- **`CaptureRequest` & `DirectorHandshake`**: Backward-compatible with existing filming probes (`phase.json`, `request.txt`, `takes/<kind>_<name>.started|done`, `answer.txt`, `result.json`) and safe isolated run-directory preparation (`DAYNIGHT_CLIENT_TINT` toggles, etc.).
- **`CameraEndpointSpec` & `FilmSessionConfig`**: Supports both local `offscreen` `DreamSeeker` clients and cross-PC `remote-tunnel` cameras connected over `rigmesh` AEAD TCP tunnels.
- **`SessionAdapterInterface` & `DreamSessionSupervisor`**: Runs 1-to-N observer cameras on one persistent `DreamDaemon`, detects mid-take disconnects (logging `repro_incident` records for bug triage), reconnects dropped cameras, and retries failed QA / spoiled takes automatically up to `maxRetriesPerTake`.
- **`StoryboardShot`, `StoryboardSpec`, & `StoryboardScheduler`**: Groups continuity-locked shots into sequential single-world batches pinned to one peer while fanning out independent acts/shots across paired `rigmesh` peers (`JobDispatcher` `target_peer`).
- **`ByondJobRunnerRegistrar`**: Registers `byond.build`, `byond.film.session`, and `byond.film.batch` workloads into `RunnerRegistry`.

## Verification

```bash
composer install
composer test
```

## License

MIT — see [LICENSE](LICENSE).
