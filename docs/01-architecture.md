# 01. Архитектура, стек, окружение

## 1. Компоненты и ответственность
| Компонент | Стек | Ответственность |
|---|---|---|
| `backend` | PHP 8.3, Laravel 12, PostgreSQL 16 (без Redis) | REST API, auth, RBAC, мультиарендность, конечный автомат столов, сессии, события, уведомления, аналитика (rollups), биллинг-лимиты, админки |
| `backend` (процессы) | `queue:work` (очереди в БД), Reverb, Scheduler | Очереди, WebSocket, cron-задачи |
| `ai-service` | Python 3.11, FastAPI, pandas, numpy | Прогноз освобождения столов, прогноз потока, генерация ИИ-отчётов (вызов LLM). Вызывается только бэкендом |
| `edge` | Python 3.11, OpenCV, onnxruntime, supervision (ByteTrack), SQLite | Чтение камер, детекция, трекинг, наблюдения, поток людей, клипы, outbox, heartbeat |
| `web` | Vue 3.5 + TypeScript, Vite, Pinia, Vue Router, Tailwind, vue-i18n, ECharts, Laravel Echo + pusher-js, vite-plugin-pwa, Capacitor | Единое приложение с несколькими layout-ами |
| хранилище | MinIO (dev) / S3-совместимое (prod) | Клипы, снимки камер |
| почта (dev) | Mailpit | Письма |

## 2. Схема взаимодействия
```
IP-камеры ──RTSP──▶ [edge агент] ──HTTPS (Bearer device token)──▶ [backend] ──▶ PostgreSQL (данные, очереди, кэш)
                         │  outbox (SQLite)                        │  ├─ Reverb (WS) ──▶ web (hall-screen, dashboard)
                         │  clips ──pre-signed PUT──▶ S3           │  ├─ FCM / WebPush ──▶ мобильное / PWA
                         ◀──── GET /config, /commands (poll 5s) ──┘  └─ HTTP ──▶ [ai-service]
```
- Edge **только исходящие** соединения. Облако не подключается к edge.
- Команды облака к edge — через опрос `GET /api/edge/v1/commands` каждые 5 с (restart_camera, refresh_config, snapshot, test_camera, capture_clip, upload_logs).
- Backend → ai-service: HTTP, заголовок `X-Internal-Key`, таймаут 10 с, ретраи 2.

## 3. Мультиарендность
- Колонка `organization_id` (bigint, NOT NULL, индексирована) во всех бизнес-таблицах (кроме `users`, `plans`, глобальных).
- Трейт `App\Models\Concerns\BelongsToOrganization`: global scope `where organization_id = current` + автозаполнение при создании. Текущая организация берётся из заголовка `X-Organization-Id` (проверяется членство) либо из токена устройства.
- Запросы без текущей организации выполняются только в контексте суперадмина через `withoutGlobalScopes()` в явно отмеченных сервисах.
- Редис-ключи и пути S3 префиксуются `org:{id}:`.

## 4. Docker Compose (dev) — сервисы и порты
| Сервис | Образ/сборка | Порт хоста |
|---|---|---|
| nginx | nginx:1.27 | 8080 → backend php-fpm |
| backend (php-fpm) | backend/Dockerfile | — |
| queue | тот же образ, `php artisan queue:work database --queue=observations,broadcasts,notifications,default` | — |
| scheduler | тот же образ, `php artisan schedule:work` | — |
| reverb | тот же образ, `php artisan reverb:start --host=0.0.0.0 --port=8081` | 8081 |
| postgres | postgres:16 | 5432 |
| minio | minio/minio | 9000 (API), 9001 (консоль) |
| mailpit | axllent/mailpit | 8025 (UI), 1025 (SMTP) |
| ai-service | ai-service/Dockerfile (uvicorn) | 8001 |
| web | node:22, `vite --host` | 5173 |
| edge-sim | edge/Dockerfile, профиль `sim` | — |

## 4.1. `.env.example` (минимальный набор — создать файл)
```
APP_NAME=HallVision
APP_ENV=local
APP_URL=http://localhost:8080
APP_KEY=
DB_CONNECTION=pgsql
DB_HOST=postgres
DB_PORT=5432
DB_DATABASE=hallvision
DB_USERNAME=hallvision
DB_PASSWORD=
QUEUE_CONNECTION=database
CACHE_STORE=database
SESSION_DRIVER=database
BROADCAST_CONNECTION=reverb
REVERB_APP_ID=hallvision
REVERB_APP_KEY=
REVERB_APP_SECRET=
REVERB_HOST=localhost
REVERB_PORT=8081
REVERB_SCHEME=http
FILESYSTEM_DISK=s3
AWS_ACCESS_KEY_ID=
AWS_SECRET_ACCESS_KEY=
AWS_DEFAULT_REGION=us-east-1
AWS_BUCKET=hallvision
AWS_ENDPOINT=http://minio:9000
AWS_USE_PATH_STYLE_ENDPOINT=true
MAIL_MAILER=smtp
MAIL_HOST=mailpit
MAIL_PORT=1025
FCM_CREDENTIALS_PATH=
VAPID_PUBLIC_KEY=
VAPID_PRIVATE_KEY=
VAPID_SUBJECT=mailto:admin@example.com
AI_SERVICE_URL=http://ai-service:8001
AI_SERVICE_KEY=
LLM_PROVIDER=anthropic
LLM_API_KEY=
LLM_MODEL=
PAYMENT_PROVIDER=null
DEFAULT_LOCALE=ru
SANCTUM_STATEFUL_DOMAINS=localhost:5173
```
Скрипт `make init` генерирует секреты (APP_KEY, REVERB_*, AI_SERVICE_KEY, VAPID через `php artisan webpush:vapid`) и копирует `.env.example → .env`.

## 5. Пакеты
**Backend (composer):** `laravel/sanctum`, `laravel/reverb`, `pragmarx/google2fa-laravel` (2FA TOTP), `league/flysystem-aws-s3-v3`, `kreait/laravel-firebase` (FCM), `laravel-notification-channels/webpush`, `spatie/laravel-activitylog` НЕ использовать (свой `audit_logs`), `maatwebsite/excel` (экспорт XLSX), `barryvdh/laravel-dompdf` (PDF), `dedoc/scramble` (OpenAPI), dev: `pestphp/pest`, `pestphp/pest-plugin-laravel`, `larastan/larastan`, `laravel/pint`.
**Web (npm):** `vue`, `vue-router`, `pinia`, `vue-i18n`, `axios`, `laravel-echo`, `pusher-js`, `echarts`, `vue-echarts`, `@vueuse/core`, `tailwindcss`, `vite-plugin-pwa`, `@capacitor/core`, `@capacitor/cli`, `@capacitor/push-notifications`, `zod`, dev: `vitest`, `@vue/test-utils`, `@playwright/test`, `eslint`, `prettier`, `vue-tsc`.
**Edge (pip):** `opencv-python-headless`, `numpy`, `onnxruntime` (или `onnxruntime-gpu`), `supervision`, `httpx`, `pydantic`, `pydantic-settings`, `pyyaml`, `structlog`, `psutil`, dev: `pytest`, `ruff`, `mypy`.
**AI-service (pip):** `fastapi`, `uvicorn`, `pydantic`, `pandas`, `numpy`, `httpx`, `anthropic` (опционально), dev: `pytest`, `ruff`, `mypy`.

## 6. Структура backend (Laravel)
```
app/
  Models/                       # Eloquent, Concerns/BelongsToOrganization
  Http/Controllers/Api/V1/      # клиентский API
  Http/Controllers/Api/Edge/    # API для edge
  Http/Middleware/              # EnsureOrganization, EdgeDeviceAuth, EnsurePlanFeature, SetLocale
  Http/Requests/                # FormRequest на каждый write-эндпоинт
  Http/Resources/               # JSON-ресурсы (единый формат)
  Policies/                     # по модели
  Services/Tables/              # TableStateMachine, ObservationProcessor, SessionService
  Services/Notifications/       # RuleEngine, RecipientResolver, Channels/
  Services/Analytics/           # RollupService, ForecastClient, ExportService
  Services/Billing/             # PlanLimits, PaymentProvider (interface + NullProvider)
  Services/Edge/                # DeviceActivation, ConfigBuilder, CommandQueue
  Jobs/                         # ProcessObservationsBatch, EvaluateWaitTimer, SendNotification, Rollup*, PurgeExpiredClips
  Events/                       # Broadcast events
  Console/Commands/             # tables:tick, rollup:hourly, rollup:daily, clips:purge, devices:check-offline
database/migrations, seeders (DemoSeeder)
routes/api.php (v1), routes/edge.php, routes/channels.php
tests/Feature, tests/Unit
```

## 7. Планировщик (cron, `routes/console.php`)
| Команда | Расписание | Назначение |
|---|---|---|
| `tables:tick` | каждые 5 секунд (через `schedule:work` + `->everyFiveSeconds()`) | Проверка таймеров: seated→waiting, unknown, повторы и эскалации уведомлений |
| `devices:check-offline` | каждую минуту | Устройства/камеры без heartbeat → offline + алерт |
| `rollup:hourly` | каждые 5 минут (пересчёт текущего часа) + в :05 каждого часа (финализация предыдущего) | metrics_hourly |
| `rollup:daily` | ежедневно 03:00 по времени заведения (запуск каждый час, обрабатывает заведения, у которых сейчас 03:00) | metrics_daily |
| `clips:purge` | ежечасно | Удаление клипов с `expires_at < now()` |
| `reports:generate` | ежедневно 08:00 по времени заведения (по тому же принципу) | ИИ-отчёты (если тариф позволяет) |
| `subscriptions:check` | ежедневно | Окончание триала, past_due |

## 8. Безопасность (сквозные требования)
- Пароли: bcrypt/argon2; политика: ≥ 10 символов. Обязательная 2FA для `owner` и `is_super_admin` (после первой настройки).
- Токены: Sanctum (пользователи, срок 30 дней, обновляемые), отдельный guard `edge` с хэшем токена устройства (sha256, таблица `edge_devices.token_hash`).
- RTSP URL хранится зашифрованно (`Crypt::encryptString`), в API не отдаётся целиком: отдаётся `rtsp://***@host:port/path` (маска логина/пароля). Edge получает полный URL только через `GET /edge/v1/config` по токену устройства.
- Rate limiting: login 5/мин/IP+email; общий API 120/мин/пользователь; edge 600/мин/устройство.
- CORS: только origin из `CORS_ALLOWED_ORIGINS`. Заголовки безопасности (HSTS, X-Content-Type-Options, frame-ancestors) на nginx.
- Все write-операции над настройками → `audit_logs`.
- Клипы — только pre-signed URL (TTL 5 мин), каждое получение ссылки пишет `clip_access_logs`.

## 9. Логирование и мониторинг
- Backend: JSON-логи в stdout, контекст `organization_id`, `venue_id`, `request_id`.
- Метрики (Prometheus endpoint `/metrics`, защищён токеном): очередь (длина, задержка), число онлайн-устройств, задержка приёма наблюдений, число алертов.
- Sentry: опционально через `SENTRY_DSN`.
- Edge: структурные логи + ротация (10 МБ × 5), `GET /commands upload_logs` отправляет архив в S3.

## 10. CI (GitHub Actions, `.github/workflows/ci.yml`)
Jobs: `backend` (pint, larastan, pest, с сервисом postgres), `web` (eslint, vue-tsc, vitest, build), `edge` (ruff, mypy, pytest), `ai-service` (ruff, pytest), `e2e` (docker compose up + Playwright) — e2e только на main/PR с лейблом `e2e`.
