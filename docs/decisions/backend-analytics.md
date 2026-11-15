# Decisions: backend analytics (T24-T28)

Format: date, task, question, choice, reason.

- 2026-11-17 · T24 · Response of `POST /edge/v1/flow` (03 gives only the request). Choice: `200 {"data":{"accepted":N,"rejected":[{"index":i,"reason":"unknown_camera|unknown_area|invalid_payload"}]}}`; the batch is limited to 500 items (422 above); bad items are rejected one by one, the rest is stored. Reason: mirrors `/observations`; flow items have no uuid, so the position in the request identifies them.
- 2026-11-17 · T24 · Bucket alignment. Choice: `bucket_start` is rounded down to the full minute (UTC); a bucket from the future (> 60 s) or older than 72 h is `invalid_payload`; the last occurrence of a key inside one request wins. Reason: docs/02 says the step is 1 minute and re-sending must overwrite, never sum.
- 2026-11-17 · T24 · Camera/area ownership. Choice: the camera must belong to the calling device (`unknown_camera`), the area to that camera (`unknown_area`). Reason: tenant and device isolation (08 section 4).
- 2026-11-17 · T24 · "Reading" of flow. Choice: no separate client endpoint in T24; the read side is `QueueEstimator` (hall-state `queue`) and, in T26, `GET /analytics/flow`. Reason: 03 has no other flow read endpoint.
- 2026-11-17 · T24 · `hall-state.queue`. Choice: `null` if the venue has no `queue_area` or no queue measurement fresher than 5 minutes; otherwise `length` = sum over queue areas of `ceil(queue_avg)` of the latest bucket, `est_wait_min = ceil(length / max(1, free + soon_free) * median_gap_min)` (0 for an empty queue); `median_gap_min` = median gap between `table.cleaned` events of the last 3 hours, default 5. Reason: 06 section 5; "released table" = cleaned (back to `free`); stale data would show a wrong queue, so unknown is `null`.
