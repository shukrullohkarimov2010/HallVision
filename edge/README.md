# HallVision edge agent (`hv-edge`)

Python 3.11 agent that runs inside the restaurant: reads the existing IP cameras (RTSP) or a video
file, detects people and tableware, and sends *observations* (never table statuses) to the cloud.
Specification: `docs/04-cv-edge.md`, edge API: `docs/03-api.md` section 10.

## Development
```
uv venv .venv --python 3.11
uv pip install --python .venv -e ".[dev]"
.venv/Scripts/python -m pytest -q        # unit tests (no GPU, cameras or network)
.venv/Scripts/python -m pytest -m slow   # real YOLOX-s model (run tools/fetch_model.sh first)
.venv/Scripts/python -m ruff check . && .venv/Scripts/python -m mypy src
```

## Checking an RTSP camera by hand
RTSP cannot be covered by CI (no cameras), so it is checked on the device:
1. Make sure the camera is reachable: `ping <camera-ip>`; the stream URL usually looks like
   `rtsp://user:password@192.168.1.20:554/stream1` (see the camera manual; prefer the main stream,
   at least 1080p and 15 fps).
2. Configure the camera in the cabinet (setup wizard) so that it appears in `GET /config`.
3. Run `hv-edge selftest`: for every camera it reads the stream for 5 s and prints the resolution
   and the measured FPS. Exit code `0` means every check passed. Passwords are never printed
   (`rtsp://***@host`).
4. Unplug the camera network cable while `hv-edge run` works: the log shows `camera_read_failed`
   and reconnect attempts with growing delays (1, 2, 4, 8, 15, 30 s); after the cable is back the
   log shows `camera_opened` and the camera returns to `online` in the cabinet.

Streams are opened through FFmpeg over TCP (`OPENCV_FFMPEG_CAPTURE_OPTIONS=rtsp_transport;tcp`).
