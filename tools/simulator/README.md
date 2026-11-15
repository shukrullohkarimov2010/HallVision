# HallVision simulator

Tools for demos and tests without real cameras (docs/04-cv-edge.md section 12, docs/08 section 2).

| File | What it does |
|---|---|
| `sim_events.py` | Pretends to be an edge device: reads a YAML scenario and sends `/observations`, `/flow` and `/heartbeat` to the backend. |
| `make_test_video.py` | Draws a synthetic hall video with the demo tables and boxes for people. The edge agent can play it as a `file` camera. |
| `scenarios/waiting_alert.yaml` | Guests at T02 wait for more than 5 minutes, so a live alert fires within about 40 s of the start. Then service, leaving and cleaning follow. |
| `scenarios/lunch_rush.yaml` | The last hour of a busy lunch is replayed 30× faster (about 2 minutes), then the hall runs in real time. |

## Quick start (Windows, no Docker)

```powershell
cd backend; php artisan serve --port=8080          # window 1
.\make.ps1 seed-demo                               # demo organisation, users, tables, device, 30 days of history
.\make.ps1 sim                                     # lunch_rush against http://127.0.0.1:8080
.\make.ps1 sim scenarios\waiting_alert.yaml        # or another scenario
```

`sim_events.py` uses the Python environment of the edge agent (`edge/.venv`, which has `httpx`, `PyYAML` and `opencv`).
The demo device token `hv_demo_token` is accepted only when the backend runs with `APP_ENV=local`.
To turn table numbers into ids, the simulator logs in as `owner@demo.test` / `Password123!`. Override this with `--login` and `--password`.

## Time model

The backend measures every threshold on `occurred_at` and refuses observations from the future. Scenario time
therefore never runs ahead of the clock:

```
scenario_time(elapsed) = min(elapsed × speed, start_offset + elapsed)
occurred_at            = run_start − start_offset + scenario_time
```

`start_offset` (seconds) puts the beginning of the scenario in the past. That part plays `speed` times faster until it
catches up with "now", and after that everything happens in real time. Alerts are only raised for live events
(within 120 s of now), so put the moment you want an alert for after the catch-up point.

Every table is observed every 10 scenario seconds, as the real agent does with `obs_heartbeat_sec`. A `random:` block
adds a seeded stream of visits: guests sit down, get served after `wait_min`, stay `stay_min`, and the table is
cleaned after they leave. Entrance flow is reported per minute on the camera that has the `entrance_line` area.

## Tests

```powershell
cd tools\simulator; ..\..\edge\.venv\Scripts\python.exe -m pytest -q tests
```
