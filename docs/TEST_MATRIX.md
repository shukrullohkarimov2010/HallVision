# HallVision — матрица тестов (релизные критерии 1–3)

Связывает таблицы `docs/08-tests-and-acceptance.md` с тестами, которые их проверяют. Имена даны по текущему дереву; запуск: `.\make.ps1 test` (backend `php artisan test`, затем ai, edge, simulator, security, web) и `.\make.ps1 test-e2e`.

## 1. Автомат статусов (§3)

Файл `backend/tests/Unit/TableStateMachineTest.php` (чистая функция `FsmSim`, без БД), если не указано иное.
Property-тест `invariants (property based) › keeps its invariants over 1000 random observation sequences` — 1000 прогонов с фиксированным seed, плюс `is deterministic`.

| Кейс | Тест |
|---|---|
| C01–C04 | `C01` … `C04` в `TableStateMachineTest` |
| C05–C07 | `C05`, `C06`, `C07` (+ «serves immediately when staff was already at the table…», «an interrupted staff visit restarts the 3 s countdown») |
| C08–C11 | `C08`, `C09`, `C10`, `C11` |
| C12–C15 | `C12`, `C13`, `C14`, `C15` |
| C16 | `C16` |
| C17–C20 | `C17`, `C18`, `C19`, `C20` |
| C21 | `C21` (Unit) и `ObservationIngestTest › C21: an observation older than…` (счётчик late в БД) |
| C22 | `C22` |
| C23, C24 | `C23`, `C23b`, `C24` |
| C25–C28 | `ObservationIngestTest › C25 … C28` (нужна БД: uuid-дубли, порядок пачки, реплей 1 ч, неактивный стол) |
| C27 (без уведомлений) | `NotificationRulesTest › records replayed history as suppressed and pushes nothing` |
| C29 | `NotificationRulesTest › C29: a wait outside opening hours is suppressed` |
| C30 | `TableStateMachineTest › C30` (событие один раз) и `NotificationRulesTest › C30: long_stay is off by default and works when switched on` |
| C31 | `C31` |
| C32, C33, C38 | `C32`, `serves immediately … (C33)`, `C38` |
| C34, C35 | `C34`, `C35` |
| C36, C37 | `C36`, `C37` |

## 2. E2E-сценарии (§6)

Playwright (`web/tests/e2e`), API замокан на сетевом уровне (`mock-api.ts`, решение T48); серверные части сценариев (БД, `config_version`, `clip_access_logs`, реальный реплей) покрыты backend-тестами.

| № | Spec › тест | Серверная часть |
|---|---|---|
| E01 | `setup.spec.ts › T39 setup wizard (E01) › device code → file camera → snapshot → two tables → two ROIs saved` | `CameraTest`, `EdgeConfigTest` (рост `config_version`) |
| E02, E03, E05 | `scenarios.spec.ts › E02 E03 E05 hall lifecycle` | `TableStateMachineTest C03/C04/C09/C12` |
| E04 | `waiter.spec.ts › an alert arrives over the socket; "Принял" answers it and clears the badge` | `NotificationAckTest` (`response_seconds`) |
| E06 | `hall.spec.ts › losing the socket shows the indicator and polls hall-state; reconnecting reloads` | `BroadcastingTest` |
| E07 | `scenarios.spec.ts › E07 edge offline` | `HeartbeatTest`, `ObservationIngestTest › C27` |
| E08 | `settings-team.spec.ts › threshold slider saves wait_threshold_sec through the save bar` | `TableStateMachineTest C34` |
| E09 | `analytics.spec.ts › every section renders its charts and tables`, `… › export downloads a file for the chosen type, format and period` | `AnalyticsEndpointsTest`, `RollupServiceTest` |
| E10 | `events.spec.ts › E10: opening a clip plays it, tells the viewer it is logged, delete works` | `ClipTest › gives a 5-minute pre-signed link and writes clip_access_logs` |
| E11 | `auth.spec.ts › E11: a waiter opening /analytics gets the 403 page`; `waiter.spec.ts › a waiter cannot open /analytics (403)` | `RoutePermissionsTest` (403 в API) |
| E12 | `scenarios.spec.ts › E12 isolation` | `TenancyIsolationTest` |
| E13 | `scenarios.spec.ts › E13 plan limits` | `PlanLimitsTest` (402 `plan_limit_reached`) |
| E14 | `auth.spec.ts › language switch ru → tg → en changes the UI and leaves no raw keys`; unit `i18n.spec.ts`, `i18n-usage.spec.ts` | `NotificationRulesTest › writes the alert in the language of each person` (ru/tg/en), `AuthTest › localizes error messages by Accept-Language` |

## 3. Права и изоляция (§4, CLAUDE.md правило 5)

| Что | Тест |
|---|---|
| Роль × действие (Gate), «своё» / чужое заведение, официант: свои столы | `PermissionMatrixTest` |
| Роль × каждый маршрут по HTTP: запрещённая роль получает 403, разрешённая не получает 401/403/404/5xx; матрица из `docs/03 §3` в `tests/Support/RoutePermissions.php` | `RoutePermissionsTest › answers 403 to roles the matrix denies…` (79 маршрутов) |
| Guard: любой маршрут с middleware `org` без записи в матрице — падение | `RoutePermissionsTest › has a role rule for every tenant route`, `… registers a rule for every isolation endpoint…` |
| Чужая организация получает 404 на каждый маршрут с id объекта (70 маршрутов, реестр `TenantEndpoints`) | `TenancyIsolationTest › every registered tenant endpoint › returns 404…` |
| Guard реестра: маршрут с параметром без записи — падение | `TenancyIsolationTest › is listed in tests/Support/TenantEndpoints.php` |
| Маршруты без id в пути: данные только своей организации; чужой `venue_id` в теле (`POST /invitations`, `POST /ai-reports/generate`) → 404/422, ничего не создаётся | `TenancyIsolationTest › endpoints without an object id in the path` |
| `X-Organization-Id`: чужая/мусорная организация → 404 | `TenancyIsolationTest › X-Organization-Id resolution` |
| `/admin/*`: каждый маршрут — 403 ролям организации, 401 анониму | `TenancyIsolationTest › super admin routes`; `AdminApiTest` |
| Edge: чужие команды, клипы, снимки, камеры — 404; чужие столы — `unknown_table`; чужие камеры/области потока отклоняются | `EdgeConfigTest › answers 404 for unknown commands and commands of other devices…`, `ClipTest › refuses while nothing has been uploaded and for other devices`, `CameraTest` (snapshots), `ObservationIngestTest › rejects unknown tables, tables of other venues…`, `FlowIngestTest › rejects bad items one by one…` |
| Все `/api` маршруты за `auth:sanctum` / `edge`, кроме белого списка | `EdgeDeviceTest › puts every API route behind auth:sanctum or auth:edge…` |
