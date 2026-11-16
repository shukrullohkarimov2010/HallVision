# 02. База данных (PostgreSQL 16)

Правила: первичные ключи `bigint identity` (кроме указанных uuid); все `timestamptz` в UTC; `created_at`/`updated_at` в каждой таблице, если не сказано иное; enum — строки с CHECK-ограничением (не PG-enum, чтобы проще мигрировать); jsonb — с дефолтом `{}`/`[]`. Внешние ключи с `ON DELETE` как указано (по умолчанию RESTRICT). Каждая бизнес-таблица содержит `organization_id` (FK → organizations, индекс).

Миграции делятся по файлам в порядке разделов ниже. Сидеры: `PlanSeeder` (тарифы), `SuperAdminSeeder` (из env `SUPERADMIN_EMAIL`/`SUPERADMIN_PASSWORD`), `DemoSeeder` (см. 08 §2).

## 1. Идентификация и доступ
**users**
| колонка | тип | примечание |
|---|---|---|
| id | bigint PK | |
| name | varchar(120) | |
| email | varchar(190) null unique | |
| phone | varchar(24) null unique | E.164 |
| password | varchar(255) | |
| locale | varchar(5) default 'ru' | ru/kk/en |
| is_super_admin | boolean default false | |
| two_factor_secret | text null | encrypted |
| two_factor_recovery_codes | text null | encrypted |
| two_factor_confirmed_at | timestamptz null | |
| last_login_at | timestamptz null | |
| deleted_at | timestamptz null | soft delete |
CHECK: `email IS NOT NULL OR phone IS NOT NULL`.

**organizations**: id, name varchar(160), slug varchar(80) unique, status varchar(16) default 'trial' (`trial|active|suspended|cancelled`), plan_id FK plans null, trial_ends_at timestamptz null, settings jsonb, deleted_at.

**memberships**: id, user_id FK (cascade), organization_id FK (cascade), venue_id FK null (null = вся организация), role varchar(16) (`owner|manager|host|waiter|installer`), timestamps. UNIQUE(user_id, organization_id, venue_id, role) — для venue_id NULL использовать уникальный частичный индекс `WHERE venue_id IS NULL`. Роль `owner` допустима только с venue_id NULL.

**invitations**: id, organization_id, venue_id null, email null, phone null, role, token_hash char(64) unique, expires_at, accepted_at null, invited_by FK users, timestamps. CHECK email или phone.

**personal_access_tokens** — стандарт Sanctum.

## 2. Тарифы и подписки
**plans**: id, code varchar(32) unique (`starter|pro|network`), name, price_month_minor int, currency char(3) default 'KZT', limits jsonb, is_active bool.
`limits` = `{"max_venues":1,"max_cameras":4,"max_tables":30,"history_days":30,"ai_reports":false,"api_access":false,"clips":true,"forecast":true,"waiter_kpi":false}`.
Начальные значения (PlanSeeder): starter(1/4/30/30 дн, ai_reports=false), pro(5/20/150/180 дн, ai_reports=true, waiter_kpi=true, api_access=false), network(без лимитов: null = безлимит; api_access=true). Цены в сидере — плейсхолдеры (starter 25000, pro 75000, network 0=по запросу).

**subscriptions**: id, organization_id, plan_id, status (`trialing|active|past_due|canceled`), current_period_start, current_period_end, provider varchar(32) null, provider_ref varchar(120) null, canceled_at null.
**invoices**: id, organization_id, subscription_id null, number varchar(32) unique, amount_minor bigint, currency char(3), status (`draft|issued|paid|void`), issued_at, due_at, paid_at null, pdf_path null.

## 3. Структура заведения
**venues**: id, organization_id, name varchar(160), address varchar(255) null, city varchar(80) null, country char(2) default 'KZ', timezone varchar(64) default 'Asia/Almaty', locale varchar(5) default 'ru', status (`active|paused`), working_hours jsonb, settings jsonb, privacy jsonb, deleted_at.
- `working_hours`: `{"mon":[["10:00","23:00"]],"tue":[...],...,"sun":[...]}` (локальное время заведения; пустой массив = выходной).
- `settings` (значения по умолчанию, см. 06 §1): 
```json
{
 "thresholds": {"seat_confirm_sec":20,"leave_confirm_sec":60,"free_confirm_sec":30,"serve_confirm_sec":3,
                "wait_threshold_sec":300,"cleaning_sla_sec":600,"long_stay_sec":5400,"unknown_after_sec":45,
                "manual_hold_sec":120},
 "staff_detection": {"mode":"both","uniform_hsv":{"h":[0,179],"s":[0,255],"v":[0,255]},"min_ratio":0.25},
 "use_tableware": true,
 "notifications": {"quiet_hours":null}
}
```
- `privacy`: `{"clips_enabled":true,"blur_faces":true,"clip_retention_days":30}`.

**zones**: id, organization_id, venue_id (cascade), name varchar(80), type (`hall|terrace|bar`), sort smallint default 0. UNIQUE(venue_id, name).

**tables**: id, organization_id, venue_id (cascade), zone_id FK null, number varchar(16), seats smallint default 4 (1..30), kind (`table|bar|sofa`), layout jsonb `{"x":0,"y":0,"w":80,"h":80,"rotation":0}` (план 1000×1000), status varchar(16) default 'unknown', status_since timestamptz, status_locked_until timestamptz null, current_session_id bigint null (FK table_sessions, set null), is_active bool default true, deleted_at. UNIQUE(venue_id, number) WHERE deleted_at IS NULL. Индекс (venue_id, status).

## 4. Камеры и edge
**edge_devices**: id, organization_id, venue_id, name varchar(120), activation_code_hash char(64) null, activation_expires_at null, token_hash char(64) null unique, status (`pending|online|offline|disabled`), agent_version varchar(32) null, model_version varchar(32) null, config_version int default 1, last_heartbeat_at null, metrics jsonb, ip inet null, last_seen_clock_skew_ms int null.

**cameras**: id, organization_id, venue_id, edge_device_id FK, name varchar(120), source_type (`rtsp|file`), rtsp_url_encrypted text null, file_path varchar(255) null (для `file`, путь внутри edge), resolution_w int null, resolution_h int null, fps_target smallint default 3, status (`unknown|online|offline|degraded`), last_frame_at null, snapshot_path varchar(255) null, snapshot_at null, deleted_at.

**table_rois**: id, organization_id, camera_id (cascade), table_id (cascade), polygon jsonb (`[[0.12,0.40],[0.30,0.40],...]`, ≥3 точек, значения 0..1), version int default 1, is_active bool default true. UNIQUE(camera_id, table_id) WHERE is_active.

**camera_areas**: id, organization_id, camera_id (cascade), type (`entrance_line|queue_area|ignore_area`), name varchar(80), geometry jsonb (для `entrance_line`: `{"p1":[x,y],"p2":[x,y],"in_side":"left|right"}`; для остальных: `{"polygon":[[x,y],...]}`).

**edge_commands**: id, organization_id, edge_device_id, type (`restart_camera|refresh_config|snapshot|test_camera|capture_clip|upload_logs|reboot`), payload jsonb, status (`pending|sent|done|failed`), created_by null, sent_at, done_at, result jsonb.

## 5. События, сессии, наблюдения
**table_sessions**: id, organization_id, venue_id, table_id, seated_at timestamptz, first_service_at null, left_at null, cleaning_started_at null, cleaned_at null, closed_at null, guests_peak smallint default 0, guests_avg numeric(4,1) null, wait_seconds int null, service_seconds int null, cleaning_seconds int null, turnover_seconds int null, waiter_user_id FK null, flags jsonb default `{}` (`wait_exceeded`, `long_stay`, `false_alarm`, `manual`), source (`ai|manual`). Индексы: (venue_id, seated_at), (table_id, seated_at). Расчёт полей: 06 §3.

**table_events**: id bigint PK, uuid uuid unique, organization_id, venue_id, table_id null, camera_id null, session_id null, type varchar(40), from_status null, to_status null, confidence numeric(4,3) null, source (`ai|manual|app|system`), user_id null, occurred_at timestamptz, received_at timestamptz default now(), payload jsonb, clip_id null. Индексы: (venue_id, occurred_at desc), (table_id, occurred_at desc), (type, occurred_at). 
`type` ∈ `table.seated, table.wait_exceeded, table.service_started, table.guests_left, table.cleaning_started, table.cleaned, table.status_manual, table.unknown, table.recovered, device.online, device.offline, camera.online, camera.offline, notification.ack`.

**flow_counts**: id, organization_id, venue_id, camera_id, area_id null (FK camera_areas), bucket_start timestamptz (шаг 1 мин), in_count int default 0, out_count int default 0, present_avg numeric(5,2) null, present_max int null, queue_avg numeric(5,2) null, queue_max int null. UNIQUE(camera_id, area_id, bucket_start) — для идемпотентного upsert (suммирование in/out при повторе запрещено: перезапись значением).

Наблюдения (observations) **не хранятся в таблице**; счётчики автомата и последние обработанные uuid наблюдений (для идемпотентности, до 128 на стол) — JSON-колонка `tables.fsm_state`. Redis не используется: очереди (`jobs`, `failed_jobs`), кэш (`cache`, `cache_locks`) и лимиты запросов хранятся в БД. Для отладки включается `OBS_LOG=true` → таблица `observation_logs` (id, table_id, payload jsonb, occurred_at) с автоочисткой 3 дня (по умолчанию выключено).

## 6. Персонал и смены
**shifts**: id, organization_id, venue_id, user_id, started_at, ended_at null. Индекс (venue_id, ended_at).
**staff_assignments**: id, organization_id, shift_id (cascade), user_id, zone_id null, table_id null. CHECK: `zone_id IS NOT NULL OR table_id IS NOT NULL`.

## 7. Уведомления
**notification_rules**: id, organization_id, venue_id, zone_id null, type (`wait_exceeded|cleaning_exceeded|long_stay|device_offline|camera_offline`), threshold_seconds int null, repeat_seconds int null, max_repeats smallint default 3, recipient_roles jsonb default `["waiter","host"]`, escalate_after_seconds int null, escalate_roles jsonb default `["manager"]`, quiet_hours jsonb null (`{"from":"01:00","to":"09:00"}`), is_active bool default true. При создании заведения создаются правила по умолчанию (06 §4.1).
**notifications**: id uuid PK, organization_id, venue_id, user_id FK, event_id bigint null, table_id null, rule_id null, type varchar(40), title varchar(160), body varchar(400), data jsonb, channel (`fcm|webpush|screen|telegram|sms|email`), status (`queued|sent|delivered|failed|suppressed`), error text null, sent_at, delivered_at, acknowledged_at null, ack_action (`accepted|on_my_way|false_alarm`) null, response_seconds int null, repeat_no smallint default 0. Индексы: (user_id, created_at desc), (table_id, type, created_at).
**push_tokens**: id, user_id (cascade), platform (`ios|android|web`), token text unique, subscription jsonb null (для webpush), device_name null, locale null, last_used_at.
**telegram_links** (V2, не создавать).

## 8. Клипы
**clips**: id, organization_id, venue_id, event_id null, camera_id, storage_path, duration_sec smallint, size_bytes bigint null, faces_blurred bool, status (`pending|ready|failed`), expires_at timestamptz, deleted_at null.
**clip_access_logs**: id, clip_id, user_id, ip inet, user_agent null, accessed_at (без updated_at).

## 9. Аналитика
**metrics_hourly**: id, organization_id, venue_id, zone_id bigint default 0 (0 = всё заведение), bucket_start timestamptz, occupancy_avg numeric(5,4), occupied_tables_avg numeric(6,2), sessions_started int, sessions_closed int, guests_in int, guests_present_max int, wait_avg_sec int null, wait_p90_sec int null, wait_exceeded_count int, turnover_avg_sec int null, cleaning_avg_sec int null, queue_max int null, false_alarm_count int. UNIQUE(venue_id, zone_id, bucket_start). 
**metrics_daily**: те же поля, но `bucket_date date` вместо bucket_start (локальная дата заведения), UNIQUE(venue_id, zone_id, bucket_date).
**waiter_metrics_daily** (план `waiter_kpi`): id, organization_id, venue_id, user_id, bucket_date, alerts_received, alerts_accepted, response_avg_sec null, response_p90_sec null, sessions_served, false_alarms. UNIQUE(venue_id, user_id, bucket_date).
**forecasts**: id, organization_id, venue_id, table_id, session_id, predicted_free_at timestamptz, method varchar(32), created_at. Хранится 7 дней.
**ai_reports**: id, organization_id, venue_id, period_type (`daily|weekly`), period_start date, period_end date, language char(2), text text, structured jsonb, model varchar(80) null, tokens_in int null, tokens_out int null, created_at. UNIQUE(venue_id, period_type, period_start, language).

## 10. Прочее
**audit_logs**: id, organization_id null, user_id null, action varchar(80) (`venue.updated`, `table.status_changed`, `clip.accessed` …), subject_type varchar(60), subject_id bigint null, before jsonb null, after jsonb null, ip inet null, user_agent varchar(255) null, created_at. Индекс (organization_id, created_at desc).
**api_keys**, **webhooks** — V2, не создавать, но оставить заметку в DECISIONS.
Стандартные таблицы Laravel: jobs, failed_jobs, job_batches, cache, sessions, password_reset_tokens.

## 11. Индексы производительности (обязательно)
- `table_events (venue_id, occurred_at desc)`, `(table_id, occurred_at desc)`.
- `table_sessions (venue_id, seated_at)`, `(table_id, seated_at)`, `(table_id) WHERE closed_at IS NULL` (одна открытая сессия на стол — уникальный частичный индекс).
- `notifications (table_id, type, created_at)`, `(user_id, created_at desc)`.
- `metrics_hourly (venue_id, bucket_start)`.
Партиционирование `table_events` по месяцам — V2 (в MVP обычная таблица).

## 12. Хранение и очистка
| Данные | Срок | Механизм |
|---|---|---|
| table_events | `plan.limits.history_days` (мин. 30) | ночной job `events:purge` |
| table_sessions, metrics_* | `history_days` | то же |
| клипы | `privacy.clip_retention_days` (7..90) | `clips:purge` + удаление из S3 |
| forecasts | 7 дней | purge |
| notifications | 90 дней | purge |
| audit_logs | 365 дней | purge |
| flow_counts | `history_days` | purge |
