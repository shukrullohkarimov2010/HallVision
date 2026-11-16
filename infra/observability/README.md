# Observability (T50)

- `GET /metrics` on the backend — Prometheus text format, `Authorization: Bearer $METRICS_TOKEN`
  (404 while `METRICS_TOKEN` is empty). Series: `hv_queue_size`, `hv_queue_oldest_job_age_seconds`, `hv_edge_devices`,
  `hv_tables`, `hv_observation_latency_seconds` (histogram), `hv_table_events_last_hour`, `hv_alerts_last_hour`,
  `hv_notifications_failed_last_hour`.
- `prometheus.yml` + `alerts.yml` — scrape config and alert rules (targets of `docs/08 §8`); put the token into
  `/etc/prometheus/metrics_token`.
- `grafana/` — provisioning (Prometheus datasource) and the dashboard `dashboards/hallvision.json`
  (mount to `/etc/grafana/provisioning` and `/var/lib/grafana/dashboards`).

Load test: `tools/load/` (`k6-load.js`, Python twin `load_test.py`, local stand `run_local.ps1`); results in
`docs/LOAD_REPORT.md`.
