# HallVision edge agent (`hv-edge`)

Python 3.11 agent that runs inside the restaurant: reads the existing IP cameras (RTSP) or a video
file, detects people and tableware, and sends *observations* (never table statuses) to the cloud.
Specification: `docs/04-cv-edge.md`, edge API: `docs/03-api.md` section 10.

## Development
```
uv venv .venv --python 3.11
uv pip install --python .venv -c constraints.txt -e ".[dev]"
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

## Installation on a device
Requirements: Linux with Docker (Intel N100 / similar x86 mini-PC for up to 6 cameras at 3 fps;
Jetson Orin Nano for up to 8 cameras with TensorRT), 4 GB RAM, 20 GB free disk, NTP enabled.
Cameras: >= 1080p, >= 15 fps on the source stream, ceiling or corner mounting 2.5-4 m high, the whole
table in the frame, illumination >= 100 lux; faces do not have to be visible.
```
sudo ./install.sh --api-url https://api.example.com --code K7M2QXPD
```
`install.sh` installs Docker when missing, creates `/var/lib/hallvision` (token, `outbox.db`,
`models/`, `ring/`, `logs/`), writes `/etc/hallvision/edge.env` and `docker-compose.edge.yml`,
activates the device with the one-time code from the cabinet and starts the container with
`restart: unless-stopped`. Automatic image updates are not installed (OTA is V2). Without Docker use
`hv-edge.service` (systemd) with a virtualenv in `/opt/hallvision/venv`.

Settings (env or `/etc/hallvision/edge.yaml`): `HV_API_URL`, `HV_DATA_DIR`, `HV_LOG_LEVEL`,
`HV_ONNX_PROVIDERS` (`CUDAExecutionProvider,TensorrtExecutionProvider` on GPU devices),
`HV_MAX_PROCESS_FPS_TOTAL` (24), `HV_RING_SECONDS` (90).

## Commands
| Command | Purpose |
|---|---|
| `hv-edge activate --code CODE` | exchange the one-time code for the device token (`device.json`, chmod 600) |
| `hv-edge run [--dev --speed N]` | run the agent; `--dev --speed N` speeds up file cameras |
| `hv-edge selftest` | API, clock skew, model + inference time, every camera for 5 s, disk, ffmpeg; exit code 1 on errors |
| `hv-edge calibrate --camera ID --seconds 60 [--video FILE]` | table with, per ROI, % of frames with people / staff / tableware, mean confidence and warnings |
| `hv-edge logs --tail [-n 100]` | last lines of `DATA_DIR/logs/edge.log` |

Adaptive FPS: when inference takes > 80 % of the frame interval the cameras are lowered by 1 fps
(minimum 1); after 60 s below 50 % they are raised back; the sum never exceeds
`HV_MAX_PROCESS_FPS_TOTAL`. The current FPS of each camera is sent in the heartbeat.
Clips need `ffmpeg` (included in the Docker image) and the YuNet face model, downloaded on first
use (`tools/fetch_face_assets.sh` pre-fetches it for offline devices).

## Image, operation and troubleshooting
Build and publish (release engineer): `docker build -t hallvision/edge:1.0.0 edge/` (CPU image; for NVIDIA Jetson/GPU
use the `BASE` build argument described in the Dockerfile and `HV_ONNX_PROVIDERS`). `install.sh --image` points a device at
another registry or tag. This image is built by the release process (`docs/RUNBOOK.md`), CI does not publish it.

Everyday commands on a device (installed by `install.sh`, compose file in `/etc/hallvision/`):
```
C="docker compose -f /etc/hallvision/docker-compose.edge.yml"
$C ps                              # state
$C logs -f --tail 100 hv-edge      # same as `hv-edge logs --tail` (JSON lines, secrets are masked)
$C run --rm hv-edge selftest       # health check, exit code 0 = ok
$C restart hv-edge                 # restart (the outbox survives)
```
Update: `docker pull hallvision/edge:<new>`, then `HV_EDGE_IMAGE=hallvision/edge:<new> $C up -d`. The device token and the
outbox stay in `/var/lib/hallvision`, no re-activation is needed. Roll back by starting the previous tag.

Data in `/var/lib/hallvision`: `device.json` (token, chmod 600; never copy it to another device), `outbox.db` (unsent
observations, kept up to 72 h without internet and re-sent idempotently by `uuid`), `models/`, `ring/` (the last
`HV_RING_SECONDS` of video for clips, in memory/tmp files only), `logs/` (10 MB x 5 rotation).
Replace a device: delete it in the cabinet, install a new one with a new activation code; do not clone `device.json`.

| Symptom | Check |
|---|---|
| Activation fails with `invalid_activation_code` | the code is one-time and valid for 24 h; create the device again in the cabinet |
| `clock_skew_alert` in the cabinet | NTP: `timedatectl set-ntp true`; the API rejects nothing, but timers get less accurate |
| Camera `offline` | `selftest`, then `ping`, port 554, credentials; the log shows `camera_read_failed` with growing retry delays |
| Low FPS in the heartbeat | CPU is saturated; lower `fps_target` of the cameras or `HV_MAX_PROCESS_FPS_TOTAL` |
| No data in the cloud but device `online` | outbox grows: `outbox_size` in the heartbeat; check the route to the API (HTTPS 443, outbound only) |

Venue onboarding step by step (cabinet wizard, ROI, calibration, acceptance checklist): `docs/ONBOARDING_RESTAURANT.md`.
Recognition tuning on a real venue: `PILOT_PLAYBOOK.md`.
