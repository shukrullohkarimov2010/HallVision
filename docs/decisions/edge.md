# Edge agent decisions (T29–T37)

Format: date · task · question · choice · reason. Merged into `docs/DECISIONS.md` by the lead.

- 2026-11-16 · T29 · `supervision` 0.27+ removed `ByteTrack` (moved to a separate package), but `04 §5` requires `supervision.ByteTrack` · pinned `supervision>=0.25,<0.27` (0.26.1, MIT) · keeps the tracker named in the spec without a new dependency.
- 2026-11-16 · T29 · `supervision` 0.26 depends on `opencv-python`; having it next to `opencv-python-headless` installs two copies of `cv2` that overwrite each other · the edge depends on `opencv-python` only (MIT/Apache-2.0); the Docker image installs `libgl1`/`libglib2.0-0` · avoids a broken `cv2` after upgrades/uninstalls.
- 2026-11-16 · T29 · Dev dependency for config contract tests · `jsonschema` (MIT) · validates `docs/contracts/edge-config.schema.json` in edge tests.
- 2026-11-16 · T29 · Time in workers · every worker takes a `Clock` (`SystemClock` / `FakeClock`) · capture pacing, FPS limiting and reconnect backoff are tested deterministically, without sleeping.
- 2026-11-16 · T29 · "Ring buffer of frames" in T29 vs. ring of video segments in T36 · T29: in-memory `FrameRing` (last ≤ 10 s / 64 frames; used for snapshots and `test_camera`); every decoded frame is pushed to `FrameSink`s, the T36 segment recorder is one more sink · the inference queue only receives frames thinned to `fps_target`, while clips need the source rate.
- 2026-11-16 · T29 · Camera status for heartbeat · `unknown` before the first open attempt, `offline` after a failed open or > 10 s without frames, otherwise `online` · matches the heartbeat enum and the 10 s rule of `04 §7`.
