# 03. API-спецификация

Базовый URL клиентского API: `/api/v1`. API для edge: `/api/edge/v1`. Формат — JSON, UTF-8. Документация OpenAPI генерируется `dedoc/scramble` (`/docs/api`), контракт ниже — обязательный.

## 1. Общие соглашения
**Заголовки запроса:** `Accept: application/json`, `Authorization: Bearer <token>`, `Accept-Language: ru|kk|en`, `X-Organization-Id: <id>` (для пользователей с несколькими организациями; если организация одна — необязателен).
**Успех:** `{"data": <объект|массив>, "meta": {...}}`. Списки: `meta = {"page":1,"per_page":25,"total":120,"last_page":5}`; параметры `?page=&per_page=` (по умолчанию 25, максимум 100).
**Ошибка:** HTTP-код + 
```json
{"error": {"code": "validation_failed", "message": "Человекочитаемое сообщение (локализовано)", "details": {"field": ["сообщение"]}}}
```
**Коды ошибок (`error.code`)**: `unauthenticated`(401), `forbidden`(403), `not_found`(404), `validation_failed`(422), `conflict`(409), `rate_limited`(429), `plan_limit_reached`(402), `two_factor_required`(403), `invalid_credentials`(401), `device_not_activated`(403, edge), `invalid_activation_code`(422), `table_locked`(409), `server_error`(500).
**Идентификаторы** — числовые `id`. **Даты** — ISO-8601 UTC (`2026-11-15T14:03:22Z`). **Деньги** — в минорных единицах (int).
**Идемпотентность edge:** каждый элемент пачки имеет `uuid`; повторная отправка того же `uuid` не создаёт дубль, ответ 200 с тем же результатом.
**404 вместо 403** для объектов чужой организации (не раскрывать существование).

## 2. Ресурсы данных (формат в ответах)
**Table**
```json
{"id":12,"venue_id":3,"zone_id":2,"number":"T02","seats":4,"kind":"table",
 "status":"waiting","status_since":"2026-11-15T14:03:22Z",
 "timer":{"type":"wait","started_at":"2026-11-15T13:58:22Z","threshold_sec":300,"elapsed_sec":312},
 "session":{"id":981,"seated_at":"2026-11-15T13:58:22Z","guests":3,"first_service_at":null},
 "soon_free":false,"predicted_free_at":null,"layout":{"x":120,"y":300,"w":80,"h":80,"rotation":0},"is_active":true}
```
`timer` = `null`, если статус `free|unknown|reserved`. Для `serving` — `{"type":"stay",...}`, для `cleaning` — `{"type":"cleaning",...}`.
**Event**: `{"id","uuid","type","table_id","table_number","session_id","from_status","to_status","confidence","source","user":{id,name}|null,"occurred_at","clip":{"id","status"}|null,"payload":{}}`.
**Notification**: `{"id","type","title","body","table_id","data":{},"status","sent_at","acknowledged_at","ack_action","repeat_no"}`.
**Camera**: `{"id","name","source_type","rtsp_url_masked","resolution":{"w","h"},"fps_target","status","last_frame_at","snapshot_url"|null,"edge_device_id"}`.

## 3. Матрица прав (клиентский API)
Роли: SA — super admin; O — owner; M — manager; H — host; W — waiter; I — installer. «своё» = только в рамках своих назначений/заведений.
| Действие | SA | O | M | H | W | I |
|---|---|---|---|---|---|---|
| Организации: просмотр/правка/тариф | ✔ | своя | — | — | — | — |
| Заведения: создание/удаление | ✔ | ✔ | — | — | — | — |
| Заведение: настройки, зоны, столы | ✔ | ✔ | своё | — | — | своё (столы) |
| Камеры, ROI, области, edge-устройства | ✔ | ✔ | своё | — | — | своё |
| Карта зала (чтение статусов) | ✔ | ✔ | ✔ | ✔ | ✔ | ✔ |
| Ручная смена статуса стола | ✔ | ✔ | ✔ | ✔ | свои столы* | — |
| Лента событий | ✔ | ✔ | ✔ | ✔ | свои столы | — |
| Клипы (просмотр) | ✔ | ✔ | ✔ | — | — | — |
| Аналитика заведения | ✔ | ✔ | ✔ | только загрузка/прогноз | личные KPI | — |
| KPI официантов (все) | ✔ | ✔ | ✔ | — | — | — |
| Правила уведомлений | ✔ | ✔ | своё | — | — | — |
| Смены/назначения | ✔ | ✔ | ✔ | ✔ | — | — |
| Команда: приглашения, роли | ✔ | ✔ | своё (≤ M) | — | — | — |
| Журнал аудита | ✔ | ✔ | — | — | — | — |
| ИИ-отчёты | ✔ | ✔ | ✔ | — | — | — |
\* официант может менять статус только на `serving` и `cleaning`→`free` («Убрано») для столов своей зоны/назначения.
Реализация: Laravel Policies + Gate; роль считается по `memberships` (с учётом `venue_id`). Тест-матрица — 08 §4.

## 4. Аутентификация
**POST `/api/v1/auth/login`** — тело `{"login":"email или телефон","password":"...","device_name":"Chrome"}` → 200
```json
{"data":{"token":"1|abc...","user":{"id":1,"name":"Айдар","email":"a@x.kz","locale":"ru","is_super_admin":false,
  "memberships":[{"organization_id":1,"venue_id":null,"role":"owner"}]},
  "organizations":[{"id":1,"name":"Demo Cafe","plan":"starter","status":"trial"}],
  "requires_two_factor":false}}
```
Если у пользователя включена 2FA: ответ 200 `{"data":{"requires_two_factor":true,"challenge_id":"..."}}`; далее `POST /auth/two-factor/verify` `{"challenge_id","code"}` (TOTP 6 цифр или recovery code) → тот же объект с `token`. Блокировка: 5 неудачных попыток/15 мин.
**POST `/auth/logout`**, **GET `/auth/me`** (тот же объект user + organizations), **PATCH `/auth/me`** (`name, locale, password+current_password`).
**POST `/auth/password/forgot`** `{"login"}` и **`/auth/password/reset`** `{"token","login","password"}` (письмо через Mailpit/SMTP; для телефона — зарезервировано, V2).
**2FA:** `POST /auth/two-factor/enable` (возвращает `secret`, `otpauth_url`), `POST /auth/two-factor/confirm` `{"code"}` (возвращает 8 recovery codes один раз), `DELETE /auth/two-factor` (требует пароль).
**Регистрация организации:** `POST /auth/register` `{"name","email","password","organization_name","country":"KZ","timezone":"Asia/Almaty"}` → создаёт user, organization (status `trial`, `trial_ends_at = now+14d`, plan starter), membership owner, первое venue-заглушку НЕ создаёт. Возвращает как login. 
**Приглашения:** `POST /invitations` `{"venue_id"?,"email|phone","role"}` (письмо со ссылкой `/accept-invite?token=`), `GET /invitations/{token}` (публично: данные приглашения), `POST /invitations/{token}/accept` `{"name","password"}` → токен.

## 5. CRUD-эндпоинты (клиентский API)
Для каждого ресурса: список `GET`, создание `POST`, деталь `GET /{id}`, правка `PATCH /{id}`, удаление `DELETE /{id}`. Правки → `audit_logs`.
| Ресурс | Путь | Поля создания (валидация) |
|---|---|---|
| Организация | `GET/PATCH /organization` | `name` string 2..160, `settings` object |
| Заведения | `/venues` | `name` req 2..160, `address`, `city`, `country` size2, `timezone` req (валидный IANA), `locale` in ru,kk,en, `working_hours` (структура §2 database) |
| Настройки заведения | `GET/PATCH /venues/{id}/settings` | `thresholds.*` int диапазоны: seat_confirm 5..120, leave_confirm 15..600, free_confirm 5..300, serve_confirm 1..30, wait_threshold 60..1800, cleaning_sla 60..3600, long_stay 1800..28800, unknown_after 15..300, manual_hold 30..900; `staff_detection.mode` in uniform,app,both; `use_tableware` bool |
| Приватность | `GET/PATCH /venues/{id}/privacy` | `clips_enabled` bool, `blur_faces` bool (отключение требует `confirm_responsibility=true`), `clip_retention_days` 7..90 |
| Зоны | `/venues/{id}/zones` | `name` req 1..80 unique в venue, `type` in hall,terrace,bar, `sort` int |
| Столы | `/venues/{id}/tables` | `number` req 1..16 unique, `seats` 1..30, `kind`, `zone_id` (из своего venue), `layout{x,y,w,h,rotation}`; `POST /venues/{id}/tables/bulk-layout` `[{"id","layout"}]` |
| Edge-устройства | `/venues/{id}/edge-devices` | `name`; создание возвращает **одноразовый** `activation_code` (8 символов A-Z0-9 без похожих, TTL 24 ч) |
| Камеры | `/venues/{id}/cameras` | `name`, `edge_device_id`, `source_type`, `rtsp_url` (regex `^rtsp(s)?://`; обязателен для rtsp), `file_path` (для file), `fps_target` 1..10 |
| ROI столов | `PUT /cameras/{id}/rois` | полная замена набора: `[{"table_id","polygon":[[x,y]...≥3]}]`; валидация: точки 0..1, полигон простой (без самопересечения), ROI не равны |
| Области камеры | `PUT /cameras/{id}/areas` | `[{"type","name","geometry"}]` |
| Снимок | `POST /cameras/{id}/snapshot` | ставит команду `snapshot`; `GET /cameras/{id}/snapshot` → `{"url","taken_at"}` (pre-signed GET, TTL 5 мин) |
| Проверка камеры | `POST /cameras/{id}/test` | команда edge `test_camera`; результат через событие `camera.online/offline` |
| Правила уведомлений | `/venues/{id}/notification-rules` | поля таблицы `notification_rules` |
| Смены | `POST /venues/{id}/shifts/start`, `POST /shifts/{id}/end`, `GET /venues/{id}/shifts?active=1` | официант запускает свою; менеджер/хост — за других (`user_id`) |
| Назначения | `PUT /shifts/{id}/assignments` | `[{"user_id","zone_id"?,"table_id"?}]` |
| Команда | `GET /team?venue_id=`, `PATCH /team/{membership}` (role), `DELETE /team/{membership}` | нельзя убрать последнего owner |
| Push-токены | `POST /devices/push-token` | `{"platform","token","subscription"?,"device_name"?}` (upsert по token); `DELETE /devices/push-token` |
| Клипы | `GET /venues/{id}/clips`, `GET /clips/{id}` → `{"url","expires_in":300}` (пишет `clip_access_logs`), `DELETE /clips/{id}` | |
| Аудит | `GET /audit-logs?action=&user_id=&from=&to=` | owner/SA |

## 6. Столы и события (ядро)
**GET `/venues/{id}/tables`** → массив Table (§2). Фильтры: `zone_id`, `status`.
**GET `/venues/{id}/hall-state`** → `{"tables":[Table...],"summary":{"free":4,"seated":2,"waiting":1,"serving":3,"cleaning":1,"unknown":0},"queue":{"length":3,"est_wait_min":10}|null,"next_free":{"table_id":7,"predicted_free_at":"..."},"devices":{"online":1,"offline":0},"server_time":"..."}`. Это единственный вызов для первичной загрузки карты зала.
**PATCH `/tables/{id}/status`** — тело `{"status":"free|serving|cleaning|reserved","reason":"string?"}` → 200 Table. Правила: меняет статус немедленно, `status_locked_until = now + manual_hold_sec`, пишет `table.status_manual` (+ audit), при ложном срабатывании система сама не отправляет событие в обучение; для кнопки «ИИ ошибся» используется `POST /tables/{id}/feedback` `{"kind":"wrong_status","expected_status":"free","note":""}` → 204 (сохраняется в `table_events` типа `table.status_manual` с `payload.feedback=true`). Ошибка `409 table_locked` не используется для ручных правок (последняя правка побеждает).
**POST `/tables/{id}/service-started`** (официант «Принял/Подошёл») → переводит `seated|waiting` → `serving` с `source=app`, `waiter_user_id=текущий`. 
**POST `/tables/{id}/cleaned`** («Убрано») → `cleaning` → `free`, закрывает сессию.
**GET `/venues/{id}/events`** — фильтры `type[]`, `table_id`, `from`, `to`, `source`, `with_clip=1`; сортировка `occurred_at desc`; пагинация.
**GET `/tables/{id}/sessions`**, **GET `/venues/{id}/sessions?from&to`** — сессии с вычисленными полями.

## 7. Уведомления и подтверждения
**GET `/notifications?unread=1`** — свои (для официанта). **POST `/notifications/{id}/ack`** `{"action":"accepted|on_my_way|false_alarm"}`:
- `accepted` — стол берётся: `table_sessions.waiter_user_id = user`, вызывается логика `service-started`, остановка повторов для стола;
- `on_my_way` — остановка повторов для этого пользователя на 120 с, статус стола не меняется;
- `false_alarm` — помечает событие `payload.false_alarm=true`, остановка повторов, `flags.false_alarm=true` у сессии.
Ответ 200 `{"data":{"id","acknowledged_at","ack_action","response_seconds"}}`. Повторное подтверждение — 409 `conflict`.

## 8. Аналитика (чтение)
Общие параметры: `venue_id` (обяз.), `from`, `to` (ISO date в TZ заведения; максимум 366 дней; ограничение глубины по `history_days` тарифа → 402 `plan_limit_reached`), `granularity=hour|day|week`, `zone_id?`.
- **GET `/analytics/occupancy`** → `{"data":{"series":[{"bucket":"2026-11-15T13:00:00Z","occupancy":0.72,"occupied_tables":8.6,"guests_present_max":31}],"peak":{"bucket":"...","occupancy":0.91},"avg_occupancy":0.48}}`
- **GET `/analytics/hourly-profile`** → средняя загрузка по часам суток и дням недели: `{"data":{"matrix":[{"dow":1,"hour":13,"occupancy":0.74}]}}` (график «Загрузка по часам»).
- **GET `/analytics/waiting`** → `{"data":{"avg_sec":210,"p50_sec":180,"p90_sec":420,"exceeded_share":0.12,"exceeded_count":9,"series":[...],"reaction":{"avg_sec":38,"p90_sec":95}}}`
- **GET `/analytics/turnover`** → `{"data":{"sessions":210,"avg_stay_sec":3900,"avg_cleaning_sec":240,"avg_idle_sec":120,"turns_per_table":3.4,"by_table":[{"table_id","number","sessions","avg_stay_sec"}]}}`
- **GET `/analytics/flow`** → `{"data":{"in_total":420,"series":[{"bucket","in","out","present_max","queue_max"}],"queue":{"avg_len":2.1,"max_len":9,"avg_wait_min":6}}}`
- **GET `/analytics/forecast`** → `{"data":{"tables":[{"table_id","number","status","predicted_free_at","minutes_left","method"}],"next_free":{"table_id","predicted_free_at"},"flow_next_hours":[{"hour":"2026-11-15T15:00:00Z","expected_occupancy":0.8,"expected_guests_in":34}]}}` (feature `forecast`).
- **GET `/analytics/heatmap`** (V2, feature) — не реализовывать в MVP; вернуть 501 `not_implemented`.
- **GET `/analytics/waiters`** → KPI официантов (feature `waiter_kpi`; для роли W — только свои).
- **GET `/analytics/export?type=occupancy|waiting|turnover|events|sessions&format=csv|xlsx&from&to`** → файл (поток), для больших — 202 с job. В MVP синхронно до 100 000 строк.
- **GET `/ai-reports?venue_id&period_type`** и **GET `/ai-reports/{id}`**; **POST `/ai-reports/generate`** `{"venue_id","period_type","period_start"}` (feature `ai_reports`, лимит 5 ручных генераций/сутки).

## 9. Администрирование (суперадмин)
Префикс `/api/v1/admin` (только `is_super_admin`):
`GET /admin/organizations`, `PATCH /admin/organizations/{id}` (status, plan_id, trial_ends_at), `GET /admin/edge-devices?status=`, `GET /admin/edge-devices/{id}/metrics`, `POST /admin/edge-devices/{id}/commands`, `GET /admin/stats` (орги, устройства онлайн, камеры, события/сутки, очередь), `POST /admin/impersonate/{user}` (токен на 30 мин, пишет audit; не для super admin).

## 10. API для edge (`/api/edge/v1`)
Аутентификация: `Authorization: Bearer <device_token>` (кроме `activate`). Guard `edge` → `edge_devices.token_hash = sha256(token)`; статус устройства `disabled` → 403. Каждый ответ содержит заголовок `X-Server-Time` (UTC ISO) для оценки смещения часов (edge логирует `clock_skew_ms`; если |skew| > 5 с — heartbeat содержит флаг, в кабинете предупреждение).

**POST `/activate`** (без токена) — `{"activation_code":"K7M2QXPD","hostname":"hv-edge-01","agent_version":"1.0.0","capabilities":{"gpu":false,"onnx_providers":["CPUExecutionProvider"]}}` → 200
```json
{"data":{"device_id":5,"device_token":"hv_5_9f2c...","poll_interval_sec":5,"heartbeat_interval_sec":30}}
```
Код одноразовый, TTL 24 ч; неверный/просроченный → 422 `invalid_activation_code`. Токен возвращается один раз.

**GET `/config`** (поддержка `If-None-Match: "<config_version>"` → 304) → 200 с `ETag: "<config_version>"`:
```json
{"data":{"config_version":7,"venue":{"id":3,"timezone":"Asia/Almaty"},
 "settings":{"use_tableware":true,"staff_detection":{"mode":"both","uniform_hsv":{"h":[100,130],"s":[80,255],"v":[40,255]},"min_ratio":0.25},
             "smoothing_sec":3,"obs_heartbeat_sec":10,"clip":{"enabled":true,"pre_sec":10,"post_sec":10,"blur_faces":true}},
 "model":{"detector":{"name":"yolox-s","version":"1.0.0","url":"https://.../yolox_s.onnx","sha256":"...","input":[640,640],"conf":0.35,"nms":0.5}},
 "cameras":[{"id":11,"name":"Зал-1","source_type":"rtsp","url":"rtsp://user:pass@192.168.1.20:554/stream1","fps_target":3,
   "rois":[{"table_id":12,"polygon":[[0.10,0.40],[0.30,0.40],[0.30,0.70],[0.10,0.70]]}],
   "areas":[{"id":4,"type":"entrance_line","geometry":{"p1":[0.1,0.9],"p2":[0.4,0.9],"in_side":"left"}}]}]}}
```
`config_version` увеличивается при любом изменении камер/ROI/областей/настроек заведения/привязки.

**POST `/heartbeat`** — каждые 30 с: `{"agent_version","model_version","uptime_sec","cpu_pct","mem_pct","gpu_pct":null,"temp_c":null,"disk_free_gb":120.5,"outbox_size":0,"clock_skew_ms":40,"cameras":[{"id":11,"status":"online","fps":2.9,"last_frame_at":"...","latency_ms":180}]}` → 200 `{"data":{"config_version":7,"commands_pending":0}}`. Обновляет `edge_devices` и `cameras.status/last_frame_at`; переход online/offline порождает события `device.*`/`camera.*`.

**POST `/observations`** — тело `{"items":[...]}` ≤ 200 элементов:
```json
{"items":[{"uuid":"6b1e...-v4","camera_id":11,"table_id":12,"occurred_at":"2026-11-15T13:58:22.400Z",
  "people_count":3,"staff_count":0,"tableware":true,"confidence":0.91,"occluded":false}]}
```
Ответ 200: `{"data":{"accepted":198,"duplicates":2,"rejected":[{"uuid":"..","reason":"unknown_table|inactive_table|invalid_payload"}]}}`. Валидация: `people_count` 0..30, `staff_count` ≤ people_count, `occurred_at` не позже now+60 с и не старше 72 ч. Обработка асинхронная: контроллер кладёт задачу `ProcessObservationsBatch` (группировка по столу, порядок по `occurred_at`), отвечает ≤ 200 мс.

**POST `/flow`** — `{"items":[{"camera_id","area_id","bucket_start":"2026-11-15T13:58:00Z","in":2,"out":1,"present_avg":4.2,"present_max":6,"queue_avg":1.5,"queue_max":3}]}`; upsert по (camera_id, area_id, bucket_start).

**POST `/clips`** — `{"camera_id","event_uuid","duration_sec":20,"faces_blurred":true,"size_bytes":4200000}` → `{"data":{"clip_id":77,"upload_url":"<pre-signed PUT>","expires_in":900}}`; после загрузки edge вызывает `POST /clips/{id}/complete` → статус `ready`. Если у заведения `clips_enabled=false` → 403.

**POST `/snapshots`** — `{"camera_id"}` → `{"upload_url"}` (PUT jpeg ≤ 500 КБ), затем `POST /snapshots/complete` `{"camera_id"}`.

**GET `/commands`** → `{"data":[{"id":9,"type":"restart_camera","payload":{"camera_id":11}}]}`; результат: **POST `/commands/{id}/result`** `{"status":"done|failed","result":{}}`.

**GET `/updates`** (V2) — вернуть `{"data":{"agent":null,"model":null}}`.

## 11. WebSocket (Laravel Reverb, Echo)
Приватные каналы, авторизация по Sanctum-токену (`/broadcasting/auth`):
- `private-org.{orgId}.venue.{venueId}.tables` — событие `TableUpdated` (`{"table": <Table>, "event": {"type","id"}|null}`), `HallSummaryUpdated` (`{"summary":{...},"next_free":{...}}`).
- `private-org.{orgId}.venue.{venueId}.alerts` — `AlertRaised`/`AlertResolved` (`{"notification": {...}}`) для администратора/менеджера.
- `private-user.{userId}` — `NotificationCreated` для официанта (дублирует push, когда приложение открыто).
Права на каналы — в `routes/channels.php` по тем же политикам (участник организации/заведения). События отправляются через очередь `broadcasts` с приоритетом high.

## 12. Webhooks / публичный API (V2)
Не реализовывать. Зарезервировать префикс `/api/public/v1` и заголовок `X-Api-Key`.
