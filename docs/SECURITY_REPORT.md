# HallVision — отчёт по безопасности (T49)

Дата: 2026-11-16 · Чек-лист: `docs/08-tests-and-acceptance.md §7` · Модель угроз и требования: `docs/01-architecture.md §8`.

## Итог

Все пункты чек-листа закрыты автоматическими тестами или проверками в `make lint` / `make test`. Аудит зависимостей
(composer, npm, pip) — **0 известных уязвимостей**. Сканер секретов по файлам git — **0 находок**.

## Чек-лист §7

| Пункт | Статус | Чем подтверждено |
|---|---|---|
| Пароли: хэш bcrypt, политика ≥ 10 символов (буквы + цифры) | ✅ | `RegisterRequest`, `ResetPasswordRequest`, `UpdateMeRequest`; `AuthTest` |
| Защита от перебора: 5 неудачных попыток / 15 мин (вход и шаг 2FA) | ✅ | `LoginThrottle`; `AuthTest` «блокировка после 5 попыток» |
| 2FA обязательна для `owner` и супер-админа | ✅ | `EnsureTwoFactor` (`2fa`) на арендных и `/admin` маршрутах, `TwoFactorPolicy`; отключить 2FA этим ролям нельзя (403 `two_factor_required`); `SecurityTest` «mandatory 2FA …» (6 тестов) |
| Все маршруты API за `auth:sanctum` / `auth:edge`, кроме белого списка | ✅ | `EdgeDeviceTest` «puts every API route behind auth…» |
| IDOR / мультиарендность: чужая организация → 404 | ✅ | `BelongsToOrganization` + `TenancyIsolationTest`; реестр `tests/Support/TenantEndpoints.php` — guard-тест падает, если новый эндпоинт не зарегистрирован |
| RTSP-пароли не попадают в ответы, ошибки 422, журнал аудита и логи | ✅ | хранение `rtsp_url_encrypted` (шифрование Laravel), в API только `rtsp_url_masked`; `CameraTest`, `SecurityTest` «RTSP credentials never leave the server» (ответы 201/200/422, `/audit-logs`, перехват всех записей лога); edge — маскирование в `logging_setup.py` + pytest |
| Pre-signed URL живут ≤ 5 мин (GET) | ✅ | `snapshot_ttl`/`clip_url_ttl` = 300 с; `CameraTest`, `ClipTest` |
| Rate limit: API 120/мин на пользователя, auth 30/мин на IP, edge 600/мин на устройство, активация 10/мин | ✅ | `AppServiceProvider`; `SecurityTest` (121-й запрос → 429 `rate_limited` + `Retry-After`), `AuthTest`, `EdgeDeviceTest` |
| Заголовки безопасности | ✅ | `SecurityHeaders` (nosniff, `X-Frame-Options: DENY`, `Referrer-Policy: no-referrer`, CSP `default-src 'none'; frame-ancestors 'none'` для API, HSTS на HTTPS, Permissions-Policy) + `infra/nginx/hallvision.conf` (TLS 1.2/1.3, HSTS, CSP для SPA); `SecurityTest` |
| CORS только для доверенных источников | ✅ | `config/cors.php` ← `CORS_ALLOWED_ORIGINS` (через запятую), без cookies (`supports_credentials=false`); `SecurityTest` (чужой Origin не получает `Access-Control-Allow-Origin`) |
| Загрузки: только через pre-signed PUT, проверка типа/размера | ✅ | снимки `image/jpeg` ≤ 500 KB, клипы ≤ 100 MB, проверка размера после загрузки (`SnapshotStorage`, `ClipStorage`); nginx `client_max_body_size 2m` для API |
| Имперсонация супер-админа пишется в аудит | ✅ | `AdminController::impersonate` → `audit_logs`; `AdminApiTest` |
| Секреты только в `.env`, `.env.example` без значений | ✅ | `tools/security/secret_scan.py` в `make lint` + pytest `tools/security/tests` в `make test` |
| Токены edge / Sanctum не логируются | ✅ | токены хранятся хэшем; сканер секретов ищет `id|token` вне тестов |

## Аудит зависимостей (2026-11-16)

| Компонент | Команда | Результат |
|---|---|---|
| backend (PHP) | `composer audit --locked` | No security vulnerability advisories found |
| web (npm, prod) | `npm audit --omit=dev` | found 0 vulnerabilities |
| edge (Python) | `pip-audit --path edge/.venv/Lib/site-packages` | No known vulnerabilities found (59 пакетов) |
| ai-service (Python) | `pip-audit --path ai-service/.venv/Lib/site-packages` | No known vulnerabilities found (43 пакета) |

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
