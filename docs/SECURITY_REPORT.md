# HallVision — отчёт по безопасности (T49)

Дата: 2026-11-16 · Чек-лист: `docs/08-tests-and-acceptance.md §7` · Модель угроз и требования: `docs/01-architecture.md §8`.

## Итог

Все 11 пунктов чек-листа §7 подтверждены тестами (таблица ниже; доказательства перепроверены прогоном 2026-11-17, не взяты из прежней версии отчёта). Аудит зависимостей (composer, npm, pip-audit по venv edge и ai-service) — **0 известных уязвимостей, High/Critical нет**. Сканер секретов по файлам git — **0 находок**.
Повторная проверка 2026-11-17 нашла и закрыла три пробела: (1) в nginx `location /` с собственными `add_header` не наследовал `Referrer-Policy` и `Permissions-Policy` — добавлены, проверяет `tools/security/tests/test_nginx_conf.py`; (2) не было HTTP-теста «роль × маршрут» — добавлен `RoutePermissionsTest`; (3) сканер секретов ложно срабатывал на отслеживаемый `.env.prod.example` — исправлен, тест `test_tracked_env_files`.

## Чек-лист §7 — пункт за пунктом

Команды: `cd backend && php artisan test --filter=<имя>` (Pest), `cd tools/security && ..\..\edge\.venv\Scripts\python.exe -m pytest -q tests`.

| № | Пункт чек-листа | Доказательство (тест / команда) | Результат |
|---|---|---|---|
| 1a | Пароли хэшируются (bcrypt), политика ≥ 10 символов, буквы + цифры | `SecurityTest › stores passwords as bcrypt hashes and enforces the policy…` (8 символов, без цифр, без букв — 422; 10 — ок; хэш `$2y$`); `AuthTest › rejects weak passwords and duplicate emails` | пройден |
| 1b | Блокировка brute-force (5 попыток / 15 мин, шаг 2FA) | `AuthTest › locks out after 5 failed attempts, even for the correct password`, `… locks the second step after repeated wrong codes` | пройден |
| 1c | 2FA обязательна owner / SA | `SecurityTest › mandatory 2FA for owners and super admins` (6 тестов: блок после льготного периода, SA без 2FA на `/admin`, нельзя отключить) | пройден |
| 2 | Все маршруты за `auth:sanctum` / `auth:edge`, кроме белого списка | `EdgeDeviceTest › puts every API route behind auth:sanctum or auth:edge except the public whitelist` (перечисляет `Route::getRoutes()`); `TenancyIsolationTest › super admin routes` (401 анониму на `/admin`) | пройден |
| 3 | IDOR: чужая организация → 404 на каждом маршруте; роль без права → 403 | `TenancyIsolationTest` (70 маршрутов с id + маршруты без id + `X-Organization-Id` + `/admin`), guard реестра; `RoutePermissionsTest` (79 маршрутов × 5 ролей, guard по `Route::getRoutes()`); `PermissionMatrixTest` | пройден |
| 4 | RTSP-пароли не попадают в ответы, ошибки 422, аудит, логи (и Sentry) | `SecurityTest › does not echo the RTSP URL in validation errors, responses or logs` (ответы 201/200/422, `/audit-logs`, перехват всех записей лога); edge: pytest маскирования в `logging_setup.py`. Sentry в проекте не подключён — не применимо | пройден |
| 5 | Pre-signed URL ≤ 5 мин; загрузка клипа проверяет принадлежность устройства | `CameraTest` (снимок, `X-Amz-Expires` ≤ 300), `ClipTest › gives a 5-minute pre-signed link…`, `ClipTest › refuses while nothing has been uploaded and for other devices` (чужое устройство → 404) | пройден |
| 6 | Rate limits: API 120/мин на пользователя, auth 30/мин на IP, edge 600/мин на устройство, активация 10/мин | `SecurityTest › rate limits the authenticated API at 120 requests per minute`, `… rate limits the public auth endpoints at 30 requests per minute per IP`; `EdgeDeviceTest › rate-limits a device at 600 requests per minute…`, `… rate-limits activation attempts per IP` (429 `rate_limited`, `Retry-After`) | пройден |
| 7 | Заголовки безопасности на nginx; CORS ограничен | `SecurityTest › sends security headers on API responses`, `… answers CORS preflight only for allowed origins`; `tools/security/tests/test_nginx_conf.py` (HSTS, nosniff, X-Frame-Options, Referrer-Policy, Permissions-Policy на сервере и в каждом `location` со своими `add_header`; TLS 1.2/1.3; `client_max_body_size 2m`; редирект на https) | пройден |
| 8 | Загрузки только через pre-signed URL; MIME и размер ограничены | `ClipTest › rejects a file that is not an MP4 or is too big, and removes it`; `CameraTest › completes the round trip through real object storage and rejects bad uploads` (не JPEG и > 500 КБ → 422 на `complete`, файл удаляется); nginx `client_max_body_size 2m` | пройден |
| 9 | Impersonate пишет аудит и недоступен для SA | `AdminApiTest › impersonates a user for 30 minutes with audit, never a super admin` (токен 30 мин, `audit_logs`, SA → 403) | пройден |
| 10 | `composer audit`, `npm audit --omit=dev`, `pip-audit` без High/Critical | см. «Аудит зависимостей» | пройден |
| 11 | Секретов в git нет | `python tools/security/secret_scan.py` → `secret scan: 0 finding(s)`; `make lint`; `tools/security/tests/test_secret_scan.py` | пройден |
| 12 | Токены edge / Sanctum не логируются и хранятся хэшем | `SecurityTest › never writes API or device tokens to the log and stores only their hashes`; сканер ищет `id\|token` вне тестов | пройден |

## Аудит зависимостей (2026-11-17)

| Компонент | Команда | Результат |
|---|---|---|
| backend (PHP) | `composer audit --locked` | No security vulnerability advisories found |
| web (npm, prod) | `npm audit --omit=dev` | found 0 vulnerabilities |
| edge (Python) | `pip-audit --path edge/.venv/Lib/site-packages` (pip-audit из временного venv на D:, не из venv проекта) | No known vulnerabilities found (собственный пакет `hallvision-edge` не на PyPI — пропущен) |
| ai-service (Python) | `pip-audit --path ai-service/.venv/Lib/site-packages` | No known vulnerabilities found (`hallvision-ai-service` пропущен по той же причине) |

Лицензии: GPL/AGPL-зависимостей нет (детектор — YOLOX, Apache-2.0; Ultralytics не используется).

## Сканер секретов

`python tools/security/secret_scan.py` — только stdlib, проходит по `git ls-files`:
приватные ключи, AWS/Google/GitHub/Slack-токены, `APP_KEY`, Sanctum-токены, `private_key` из JSON сервисных
аккаунтов, RTSP-URL с логином и паролем (кроме плейсхолдеров `user:pass` и тестовых фикстур), отслеживаемые `.env`,
значения секретных ключей в `.env.example`. Строку с заведомо фальшивым значением можно пометить `secret-scan: allow`.

## Настройки для эксплуатации

| Переменная | По умолчанию | Назначение |
|---|---|---|
| `CORS_ALLOWED_ORIGINS` | `FRONTEND_URL` | домены SPA через запятую |
| `ENFORCE_TWO_FACTOR` | `true` | обязательная 2FA для owner/SA |
| `TWO_FACTOR_GRACE_DAYS` | `7` | льготный период для нового аккаунта, чтобы пройти онбординг |

## Остаточные риски

- Льготный период 2FA (7 дней) — компромисс между требованием и онбордингом; в проде можно поставить `0`.
- Клиенты хранят Bearer-токен в `localStorage` (SPA/PWA); защита — строгий CSP в nginx и отсутствие `v-html` с пользовательскими данными.
- Edge-агент доверяет локальной сети ресторана; RTSP-трафик внутри LAN не шифруется (ограничение камер).
