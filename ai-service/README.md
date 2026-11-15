# HallVision ai-service

Internal FastAPI service (port 8001), called **only by the backend**. It has no database: every
endpoint is pure and deterministic and receives all the data it needs in the request body.

* Auth: header `X-Internal-Key` (= env `AI_SERVICE_KEY`) on every endpoint, otherwise `401`.
* Invalid input: `422` (standard FastAPI error body). Unknown JSON fields are ignored.
* Times: ISO-8601, timezone mandatory (`Z` or offset); responses are always UTC with `Z`.
* `dow` everywhere is the ISO weekday of the **venue-local** time: `1` = Monday ... `7` = Sunday.
  `hour`/`seated_hour`/`hour_of_day` are venue-local hours `0..23` (the backend converts).
* Env: `AI_SERVICE_KEY`, `LLM_PROVIDER` (default `anthropic`), `LLM_API_KEY`, `LLM_MODEL`
  (empty = adapter default). The key is never logged.

Dev: `.venv/Scripts/python -m pytest`, `ruff check .`, `mypy app tests`.

## POST /forecast/table-release  (docs/06 section 6)

Request:

```json
{
  "now": "2026-11-16T12:00:00Z",
  "tables": [
    {"table_id": 1, "status": "seated", "seated_at": "2026-11-16T11:15:00Z", "guests": 2,
     "first_service_at": null, "hour_of_day": 16, "dow": 1},
    {"table_id": 2, "status": "cleaning", "cleaning_started_at": "2026-11-16T11:58:00Z"},
    {"table_id": 3, "status": "free"}
  ],
  "history": [
    {"service_seconds": 3600, "guests_peak": 2, "seated_hour": 16, "dow": 1, "cleaning_seconds": 300}
  ]
}
```

* `tables[].status`: `free|seated|waiting|serving|cleaning|unknown|reserved`.
  `seated|waiting|serving` require `seated_at`, `hour_of_day`, `dow` (of `seated_at`, venue-local);
  `cleaning` requires `cleaning_started_at`. `guests` (current guests) selects the guests bucket.
* `history`: closed sessions of the venue for 60 days: `service_seconds` 0..86400,
  `guests_peak`, `seated_hour`, `dow`, optional `cleaning_seconds` (used for `cleaning` tables).
  Sessions with NULL/negative durations must be filtered out by the backend (they would be 422).

Response `200`:

```json
{
  "generated_at": "2026-11-16T12:00:00Z",
  "tables": [
    {"table_id": 1, "status": "seated", "remaining_seconds": 900,
     "predicted_free_at": "2026-11-16T12:15:00Z", "method": "cohort_median",
     "soon_free": false, "cohort_size": 10}
  ],
  "next_free": {"table_id": 1, "predicted_free_at": "2026-11-16T12:15:00Z"}
}
```

* `method`: `cohort_median` | `default` (75 min default for occupied tables, 300 s cleaning default).
* `soon_free` = `remaining_seconds <= 600`; always `false` for `free`, `unknown`, `reserved`
  (a free table is already counted in `free_count`).
* `free` -> `remaining_seconds = 0`, `predicted_free_at = now`. `unknown|reserved` ->
  `remaining_seconds = null`, `predicted_free_at = null`.
* `next_free`: occupied (`seated|waiting|serving`) table with the earliest `predicted_free_at`,
  otherwise `null`.
* `cohort_size`: size of the cohort used (0 for `default`; for `cleaning`, number of cleaning samples).

Algorithm: cohort = same guests bucket (1-2 / 3-4 / 5+) + same day type (Mon-Fri / Sat-Sun) +
`seated_hour` within +-2 h (circular over midnight); fewer than 8 sessions -> drop the hour filter,
then the day-type filter; still fewer than 8 -> default 4500 s. `typical` = median `service_seconds`.
`elapsed < typical` -> `remaining = typical - elapsed`, else `max(300, p25 of (service - elapsed)`
over cohort sessions longer than `elapsed`; 600 s if fewer than 5 such sessions). `cleaning`:
`max(60, median_cleaning - elapsed)`; median over `history[].cleaning_seconds` if >= 3 samples,
else 300 s.

## POST /forecast/flow  (docs/06 section 6, "Прогноз потока")

Request:

```json
{
  "now": "2026-11-16T12:30:00Z",
  "timezone": "Asia/Almaty",
  "history": [
    {"bucket_start": "2026-11-16T11:00:00Z", "guests_in": 12, "occupancy": 0.74}
  ]
}
```

`history` = hourly buckets (`metrics_hourly`) of the last 8 weeks (more is ignored); `guests_in`
and `occupancy` (0..1) may be `null`. The incomplete current hour is ignored. `timezone` is an IANA
name used to map `bucket_start` to the local (dow, hour).

Response `200`:

```json
{
  "generated_at": "2026-11-16T12:30:00Z",
  "flow_next_hours": [
    {"hour": "2026-11-16T13:00:00Z", "expected_occupancy": 0.8, "expected_guests_in": 34.0}
  ],
  "trend_k": 1.0412,
  "reason": null
}
```

* 6 entries starting at the next full UTC hour after `now`. A slot with no data gives `null` values.
* `expected_* = mean of the same (local dow, hour) over the last 8 weeks * trend_k`
  (occupancy capped at 1.0). `trend_k = clamp(sum_last_7d / avg(sum of the 7-day windows 1..4 weeks
  earlier), 0.7, 1.3)` using `guests_in` (falls back to `occupancy`); `1.0` if there is no baseline.
* History span < 14 days (or empty) -> `{"flow_next_hours": null, "trend_k": null,
  "reason": "insufficient_history"}`.

## POST /reports/generate  (docs/06 section 7)

Request (the backend aggregates and rounds numbers to at most 1 decimal; the percent changes vs
the previous period are computed by the backend; no video or personal data):

```json
{
  "language": "ru",
  "period_type": "daily",
  "period_start": "2026-11-15",
  "period_end": "2026-11-15",
  "metrics": {"occupancy_pct": 32.5, "wait_avg_min": 3.8, "wait_p90_min": 7.3,
              "wait_exceeded_count": 4, "sessions_closed": 31, "guests_in": 96},
  "comparison": {"occupancy_change_pct": 12.5, "wait_avg_change_pct": -4.0,
                 "wait_exceeded_change_pct": 33.3, "guests_in_change_pct": 8.0},
  "problem_hours": [{"hour": 13, "wait_exceeded_count": 3}],
  "problem_tables": [{"number": "5", "wait_max_min": 12.5}],
  "anomalies": [{"metric": "wait", "label": "2026-11-15 13:00", "z": 2.4}]
}
```

`language`: `ru` (default) | `tg` | `en`. `period_type`: `daily|weekly`. Optional/nullable:
`comparison`, every metric except `wait_exceeded_count`, the lists (default empty).

Response `200`:

```json
{
  "text": "Отчёт за день 2026-11-15\n\nГлавное:\n- ...\n\nПроблемы:\n- ...\n\nРекомендации:\n- ...",
  "structured": {"highlights": ["..."], "problems": ["..."], "recommendations": ["..."]},
  "tokens_in": null, "tokens_out": null, "model": null, "source": "template"
}
```

* Without `LLM_API_KEY` (or when the provider is unsupported / the call fails) a deterministic
  template report is returned: `source = "template"`, `tokens_*` and `model` are `null`. The text
  is at most 1200 characters and contains only numbers present in the request.
* With a key, `LLM_PROVIDER` (`anthropic` is implemented; `LLM_MODEL` empty = adapter default) is
  called through `app/llm.py`; the model answers with JSON `{highlights, problems, recommendations}`
  which is rendered to `text` (<= 1200 chars). `source = "llm"`, `tokens_in/out` and `model` are
  taken from the provider response. A non-JSON answer is returned as raw text with empty lists.
* The persisted `ai_reports` columns map to: `text`, `structured`, `model`, `tokens_in`, `tokens_out`.
