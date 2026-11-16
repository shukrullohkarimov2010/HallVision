# 07. План сборки (пошаговый, для агента)

Формат задачи: **Tnn. Название** — *Зависит от* · Что сделать · **Приёмка** (проверяемо командой/тестом). Выполнять строго по порядку. После каждой задачи: `make lint && make test`, коммит `Tnn: …`.

---
## Фаза 0. Каркас
**T01. Монорепо и Docker Compose** — Создать структуру из `docs/README.md §3`, `docker-compose.yml` (сервисы `01-architecture §4`), `.env.example` (`§4.1`), `Makefile` (команды из `CLAUDE.md`), `make init`. **Приёмка:** `make up` поднимает postgres, minio (создаёт бакет `hallvision` через `infra/minio-init`), mailpit; `docker compose ps` — все healthy.
**T02. Backend: установка Laravel** — *T01* · Laravel 12, пакеты `01 §5`, конфиг pgsql/s3/reverb/sanctum, очереди и кэш — драйвер `database`, nginx+php-fpm, Pint+Larastan+Pest, `GET /api/v1/health` → `{"data":{"status":"ok","db":true}}`. **Приёмка:** `curl localhost:8080/api/v1/health` = 200; `make test` (Pest) зелёный; `/docs/api` открывается.
**T03. Web: каркас Vue** — *T01* · Vite+Vue3+TS, Pinia, Router, Tailwind, vue-i18n (ru/kk/en заготовки), axios-инстанс, ESLint/Prettier/vue-tsc, Vitest, страницы-заглушки, layouts. **Приёмка:** `npm run build`, `npm run test`, `vue-tsc --noEmit` без ошибок; на `localhost:5173` открывается `/login`.
**T04. Python-сервисы: каркасы** — *T01* · `edge/` (пакет, `hv-edge --help`, settings, structlog), `ai-service/` (FastAPI `GET /health`, `X-Internal-Key` зависимость), Dockerfile’ы, ruff/mypy/pytest. **Приёмка:** `make test` запускает pytest обоих; `curl localhost:8001/health` = 200 с ключом.
**T05. CI** — *T02–T04* · `.github/workflows/ci.yml` по `01 §10`. **Приёмка:** workflow-файл валиден (`actionlint`, если доступен) и локально эквивалентные команды проходят.

## Фаза 1. Ядро backend
**T06. Миграции и модели** — *T02* · Все таблицы `02-database.md` (кроме V2), модели, связи, касты (jsonb→array), enum-проверки, индексы, трейт `BelongsToOrganization`, фабрики, `PlanSeeder`, `SuperAdminSeeder`. **Приёмка:** `php artisan migrate:fresh --seed` без ошибок; тест проверяет наличие ключевых индексов и уникальных ограничений (в т.ч. единственная открытая сессия на стол).
**T07. Аутентификация** — *T06* · `03 §4`: login/logout/me/register, сброс пароля (письмо в Mailpit), 2FA TOTP (enable/confirm/verify/disable, recovery codes), rate limit, i18n ошибок. **Приёмка:** Pest-тесты: успешный/неверный логин, блокировка после 5 попыток, регистрация создаёт org(trial)+owner, 2FA-поток, сброс пароля.
**T08. Мультиарендность и RBAC** — *T07* · Middleware `EnsureOrganization` (заголовок), `memberships`, Policies по матрице `03 §3`, формат ошибок `03 §1`, 404 для чужих объектов. **Приёмка:** Pest `TenancyIsolationTest` (создать 2 организации; для каждого существующего эндпоинта пользователь орг. B получает 404 на объекты орг. A) и `PermissionMatrixTest` (таблица роль×действие из `03 §3`).
**T09. Заведения, зоны, столы** — *T08* · CRUD по `03 §5`, дефолтные настройки и правила уведомлений при создании venue, валидация часов работы/порогов, `bulk-layout`, аудит. **Приёмка:** Pest feature-тесты CRUD, валидации диапазонов, создание venue порождает 5 правил по `06 §4.1`.
**T10. Приглашения и команда** — *T09* · invitations, accept, team, смена ролей, запрет удаления последнего owner. **Приёмка:** Pest: полный цикл приглашения (письмо в Mailpit содержит ссылку), роль ограничена правами приглашающего.
**T11. Аудит** — *T09* · `audit_logs` через сервис `Audit::log()`, подключить к настройкам/статусам/клипам; `GET /audit-logs`. **Приёмка:** тест: изменение порога пишет before/after; чужая организация не видит записи.
**T12. Тарифы и лимиты** — *T09* · `PlanLimits`, `EnsurePlanFeature`, `402 plan_limit_reached`, статусы организации и триал (`06 §8`), `subscriptions:check`. **Приёмка:** тесты на лимит камер/столов, закрытые фичи, истечение триала → `suspended`.

## Фаза 2. Протокол edge и ядро статусов
**T13. Устройства и активация** — *T09* · `edge-devices` CRUD, генерация кода (алфавит без `0O1IL`), `/edge/v1/activate`, guard `edge`, `X-Server-Time`, rate limit. **Приёмка:** Pest: активация одноразовая, просроченный код → 422, disabled-устройство → 403.
**T14. Камеры, ROI, области, снимки** — *T13* · CRUD камер (шифрование RTSP, маска в API), `PUT rois/areas` с геометрической валидацией (самопересечение, диапазон 0..1), команды `snapshot/test_camera`, pre-signed URL снимков, рост `config_version`. **Приёмка:** тесты валидации полигонов, маскирование URL, config_version растёт при изменении.
**T15. `/edge/v1/config` и `/commands`** — *T14* · ConfigBuilder (формат `03 §10`), ETag/304, очередь команд, `/commands/{id}/result`. **Приёмка:** контрактный тест JSON-схемы ответа config; 304 при совпадении ETag.
**T16. Приём наблюдений и конечный автомат** — *T15* · `POST /observations` (валидация, идемпотентность по `uuid`, ответ ≤ 200 мс), `ProcessObservationsBatch`, `TableStateMachine` + `ObservationProcessor` по `06 §1` (все переходы 1–12, антидребезг, поздние наблюдения, ручной лок). **Приёмка:** юнит-тесты автомата по таблице сценариев (`08 §3`, минимум 30 кейсов) + интеграционный тест «реплей пачки офлайн-буфера даёт тот же результат».
**T17. Сессии и события** — *T16* · `SessionService` (расчёт полей `06 §3`), запись `table_events`, события `table.*`, `hall-state`, `tables`, `events`, `sessions`, ручные действия `PATCH status`, `service-started`, `cleaned`, `feedback`. **Приёмка:** Pest: полный жизненный цикл стола через API (из edge-наблюдений и ручных действий) → ожидаемые сессии и метрики; единственная открытая сессия на стол.
**T18. Heartbeat и офлайн** — *T15* · `/heartbeat`, статусы устройств/камер, `devices:check-offline`, события `device.*`/`camera.*`, перевод столов в `unknown` (`tables:tick`). **Приёмка:** тесты: отсутствие heartbeat 5+ мин → offline и событие; возобновление → online; `unknown`/`recovered` по `06 §1 №9–10`.
**T19. Клипы** — *T17* · `/clips` (pre-signed PUT), `complete`, список/выдача (pre-signed GET + `clip_access_logs`), `capture_clip` команда при `table.wait_exceeded`, `clips:purge`, проверка `clips_enabled`. **Приёмка:** тесты: срок хранения, удаление из S3 (MinIO) , лог доступа, 403 при выключенных клипах.

## Фаза 3. Реальное время и уведомления
**T20. Broadcasting** — *T17* · Reverb, каналы и права (`03 §11`), события `TableUpdated`, `HallSummaryUpdated`, `AlertRaised/Resolved`, `NotificationCreated` через очередь `broadcasts`. **Приёмка:** Pest тесты авторизации каналов (чужая организация — отказ); интеграционный тест: наблюдение → событие в канале.
**T21. Смены и назначения** — *T09* · API смен/назначений, `RecipientResolver`. **Приёмка:** юнит-тесты резолвера по цепочке a→e `06 §4.2`.
**T22. Движок правил и каналы** — *T20, T21* · `RuleEngine`, повторы/эскалации/закрытие алертов/дедуп/подавление/лимиты (`06 §4`), `NotificationChannel` (FCM, WebPush, screen, заглушки), шаблоны ru/kk/en, `push-token` API. **Приёмка:** Pest с фейковыми каналами: сценарий «ожидание → push → повтор через 180 с → эскалация через 600 с → закрытие при обслуживании»; квота 30/час; сводное уведомление.
**T23. Ack API** — *T22* · `POST /notifications/{id}/ack` (`accepted|on_my_way|false_alarm`), `response_seconds`, 409 при повторе. **Приёмка:** тесты трёх действий и их побочных эффектов (`03 §7`).

## Фаза 4. Аналитика
**T24. Поток людей** — *T15* · `POST /flow` (upsert), чтение. **Приёмка:** повторная отправка той же корзины не удваивает значения.
**T25. Rollup** — *T17, T24* · `RollupService`, команды `rollup:hourly|daily|rebuild`, `waiter_metrics_daily`, учёт рабочих часов, `demo:history`. **Приёмка:** тесты на фикстурных сессиях сверяют загрузку/ожидание/оборачиваемость с эталонными числами (`08 §5`).
**T26. Эндпоинты аналитики** — *T25* · Все `03 §8`, ограничение глубины по тарифу, экспорт CSV/XLSX, `heatmap` → 501. **Приёмка:** контрактные тесты ответов; права по матрице; экспорт открывается (`maatwebsite`).
**T27. ai-service: прогноз** — *T04, T25* · `POST /forecast/table-release`, `/forecast/flow` по `06 §6` + PHP fallback в `ForecastClient`, кэш 30 с, таблица `forecasts`. **Приёмка:** pytest на детерминированных данных (когорта, расширение когорты, значение по умолчанию); Pest на fallback.
**T28. ИИ-отчёты** — *T25, T27* · `/reports/generate` (LLM при наличии ключа, иначе шаблон), `reports:generate`, API и лимит ручных генераций. **Приёмка:** без `LLM_API_KEY` генерируется шаблонный отчёт на ru/kk/en; тест лимита 5/сутки.

## Фаза 5. Edge-агент
**T29. Источники кадров** — *T04* · `RtspSource`, `FileSource` (loop, скорость), реконнект с backoff, ring buffer кадров. **Приёмка:** pytest: файл читается с нужным FPS; имитация обрыва → реконнект; RTSP проверяется вручную `hv-edge selftest` (документировать).
**T30. Детектор** — *T29* · интерфейс `Detector`, `OnnxYoloxDetector` (пре/постпроцесс), `FakeDetector`, загрузка/кэш/sha256 модели, провайдеры ONNX. **Приёмка:** pytest на синтетическом изображении с `FakeDetector`; скрипт `tools/fetch_model.sh` скачивает YOLOX-s ONNX и проверяет sha256; тест `slow`-маркера прогоняет реальную модель на тестовой картинке (≥1 персона).
**T31. Трекинг и геометрия** — *T30* · ByteTrack-обёртка, `geometry.py`, `assign_roi`, `anchor_point`. **Приёмка:** pytest по `04 §15` (geometry).
**T32. Классификаторы** — *T31* · `staff_uniform`, `tableware`. **Приёмка:** pytest на синтетических кропах; режимы `app/uniform/both`.
**T33. Наблюдения, outbox, отправка** — *T31, T32, T16* · сглаживание, эмиттер, SQLite outbox, `OutboxSender`, `api_client`. **Приёмка:** pytest `smoothing`, `outbox` (офлайн→онлайн, порядок, backoff, TTL, dead-letter); интеграционный тест против поднятого backend: edge шлёт наблюдения → в БД появляется сессия.
**T34. Flow-подсчёт** — *T31, T24* · линия входа, очередь, агрегатор минутных корзин. **Приёмка:** pytest `line_counter` (оба направления, дребезг, повтор), интеграционный тест `/flow`.
**T35. Sync: config, heartbeat, commands** — *T33, T15, T18* · hot-reload конфигурации (ETag), heartbeat по `03 §10`, исполнение команд `restart_camera|refresh_config|snapshot|test_camera`. **Приёмка:** интеграционный тест: изменение ROI в API → edge применил конфиг ≤ 35 с; `test_camera` возвращает результат.
**T36. Клипы и снимки на edge** — *T35, T19* · ring-сегменты, `capture_clip`, размытие лиц YuNet, загрузка. **Приёмка:** pytest: из синтетического видео получается клип нужной длины; лица на тестовом изображении размыты (разница с исходником в области бокса); интеграционный тест полной цепочки с MinIO.
**T37. Адаптивный FPS, selftest, calibrate, install** — *T35* · по `04 §11, 13, 14`. **Приёмка:** `hv-edge selftest` на dev-стенде завершается 0; `calibrate` выводит таблицу ROI.

## Фаза 6. Frontend
**T38. Ядро web: auth, org, i18n, права** — *T03, T07, T08* · экраны входа/регистрации/2FA/сброса/приглашений, выбор организации, guards, `usePermissions`, полные словари i18n (ru/kk/en), темы. **Приёмка:** Vitest + Playwright: регистрация → вход → выход; переключение языка; guard по роли.
**T39. Мастер подключения** — *T14, T38* · шаги 1–6 `05 §3.6` включая `FloorPlanEditor`, `RoiEditor`, `UniformPicker`. **Приёмка:** Vitest (геометрия ROI, валидации) + Playwright: пройти мастер на симуляторе/моках, ROI сохраняются в API.
**T40. Живая карта зала и экран зала** — *T20, T17, T38* · `/venues/:id/hall`, `/hall/:venueId`, WS, fallback polling, drawer, действия, звук, wakeLock. **Приёмка:** Playwright: симулятор шлёт наблюдения → плитка стола меняет статус ≤ 3 с; отключение WS → индикатор и polling.
**T41. Dashboard и аналитика** — *T26, T38* · `05 §3.2, 3.4`. **Приёмка:** Playwright: графики рендерятся на `demo:history`; экспорт скачивается; закрытая фича показывает апсейл.
**T42. События и клипы** — *T19, T38* · `05 §3.5`. **Приёмка:** Playwright: открыть клип (MinIO), в `clip_access_logs` запись.
**T43. Настройки, команда, смены, организация** — *T21, T22, T12, T38* · `05 §3.7, 3.8, 3.10`. **Приёмка:** Playwright: изменить порог → поведение в симуляторе меняется; приглашение сотрудника; назначение на зону.
**T44. Приложение официанта (PWA)** — *T22, T23, T38* · `05 §3.9`, service worker, Web Push, офлайн-очередь действий. **Приёмка:** Playwright (мобильный viewport): алерт приходит на экран, «Принял» останавливает повторы; в офлайне действие в очереди и уходит после восстановления; Lighthouse PWA installable.
**T45. Capacitor** — *T44* · `capacitor.config.ts`, плагин push, deep links, `web/mobile/README.md` (сборка iOS/Android, ключи FCM/APNs). **Приёмка:** `npx cap sync` проходит; unit-тест регистрации токена с мок-плагином; чек-лист ручной проверки на устройстве — в README.
**T46. ИИ-отчёты и панель суперадмина** — *T28, T38* · `05 §3.11, 3.12`, impersonate. **Приёмка:** Playwright: суперадмин видит организации и устройства; impersonate баннер и аудит.

## Фаза 7. Симулятор, надёжность, выпуск
**T47. Симулятор и демо-данные** — *T16, T25* · `tools/simulator` (`sim_events.py`, `make_test_video.py`, сценарии `lunch_rush.yaml`, `waiting_alert.yaml`), `DemoSeeder` (`08 §2`), `make seed-demo`, `make sim`. **Приёмка:** `make seed-demo && make sim` → через 2 мин в кабинете живая карта с изменяющимися статусами, алерт по ожиданию, непустая аналитика.
**T48. E2E-сценарии** — *T40–T47* · все сценарии `08 §6`. **Приёмка:** `make test-e2e` зелёный.
**T49. Безопасность** — *T48* · чек-лист `08 §7` (IDOR-тесты, rate limit, заголовки, шифрование, секреты, зависимости `composer audit`/`npm audit`/`pip-audit`). **Приёмка:** все пункты отмечены тестами/командами, отчёт в `docs/SECURITY_REPORT.md`.
**T50. Нагрузка и наблюдаемость** — *T48* · `/metrics`, Grafana-дашборды (`infra/`), нагрузочный тест (k6): 50 устройств × 6 камер, наблюдения каждые 2 с. **Приёмка:** `08 §8` цели достигнуты, отчёт в `docs/LOAD_REPORT.md`.
**T51. Документация и релиз** — *T49, T50* · `README` корня (быстрый старт), `docs/RUNBOOK.md` (деплой, бэкапы, откат, инциденты), `docs/ONBOARDING_RESTAURANT.md` (инструкция монтажника), `edge/README.md`, Docker-образы prod, `docker-compose.prod.yml`, миграции без простоя. **Приёмка:** чистая машина: по README за ≤ 30 минут поднимается стенд; релизный тег `v1.0.0`.

---
## Правила выполнения плана
- Если задача требует решения вне ТЗ — `docs/DECISIONS.md` (см. `CLAUDE.md` п.3).
- Не переходить к фазе 5 и 6 с красными тестами предыдущих фаз.
- Реальную точность распознавания нельзя «доказать» синтетикой: после T37 написать `docs/PILOT_PLAYBOOK.md` — как собрать 2–3 часа видео в пилотном ресторане, разметить, прогнать `hv-edge calibrate` и подобрать пороги; метрики — `08 §9`.
