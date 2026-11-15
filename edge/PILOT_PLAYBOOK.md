# Pilot playbook: tuning recognition on a real restaurant

Synthetic tests cannot prove recognition accuracy. Run this protocol once per venue (target metrics:
`docs/08-tests-and-acceptance.md` section 9; results go to `docs/PILOT_REPORT.md`).

1. **Record** 2-3 hours of video at peak time from every camera (the main RTSP stream, e.g.
   `ffmpeg -rtsp_transport tcp -i rtsp://... -c copy -t 10800 cam11.mp4`). Keep the exact start time.
2. **Label by hand**, per table and second: free / occupied / needs cleaning, the moments guests sat
   down and left, waiter visits, and the number of people crossing the entrance line. A spreadsheet
   with one row per state change is enough.
3. **Run calibration** on every recording with the venue's real configuration:
   `hv-edge calibrate --camera <id> --video cam11.mp4 --seconds 7200`.
   Read the table: a ROI with `people% = 0` while the table was used is misplaced; `tableware% = 0`
   means dishes are not detected (move the ROI to include the table top, check the camera angle);
   `conf < 0.5` means poor light or a too small ROI.
4. **Tune** in the cabinet, one change at a time, and re-run step 3: ROI polygons, the uniform colour
   (eyedropper on a snapshot, HSV +-15/+-60/+-60), `min_ratio`, `smoothing_sec`, venue thresholds
   (`unknown_after_sec`, `leave_confirm_sec`, ...). Device-side knobs: detector `conf`/`nms` in the
   model config, `fps_target` per camera.
5. **Replay** the labelled period through the simulator/`hv-edge run --dev` and compare the table
   sessions and events with the labels. Compute: occupied/free accuracy by table-seconds (>= 95 %),
   error of "guests seated" time (<= 30 s in >= 90 % of cases) and "guests left" (<= 60 s), waiter
   visit precision >= 90 % / recall >= 85 % (`uniform` mode), false waiting alerts <= 10 %, entrance
   count deviation <= 10 %.
6. If a metric stays below target after tuning, record the failure cases (timestamps and frames)
   in `docs/PILOT_REPORT.md`; fine-tuning the detector is V2.
