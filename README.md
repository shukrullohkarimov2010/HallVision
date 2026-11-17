# HallVision

Мультиарендный SaaS видеоаналитики залов ресторанов. Edge-агент в ресторане читает RTSP-потоки существующих
IP-камер, определяет людей, посуду и официантов и отправляет в облако *наблюдения*. Облако (Laravel) — единственный
источник истины: конечный автомат статусов столов, сессии, уведомления, аналитика. Клиенты — Vue 3 (кабинет, экран
зала, PWA официанта, Capacitor-приложение).

Документы: ТЗ — `docs/README.md` и `docs/01…08`, решения по ходу работы — `docs/DECISIONS.md`, эксплуатация —
`docs/RUNBOOK.md`, подключение ресторана — `docs/ONBOARDING_RESTAURANT.md`, безопасность — `docs/SECURITY_REPORT.md`,
нагрузка — `docs/LOAD_REPORT.md`, edge — `edge/README.md`, правила разработки — `CLAUDE.md`.

```
backend/      Laravel: API, edge API, очереди (в БД), Reverb, планировщик, /metrics
ai-service/   FastAPI: прогноз освобождения столов, ИИ-отчёты (вызывает только backend)
edge/         Python edge-агент (hv-edge), install.sh, образ Docker
web/          Vue 3 + TS: кабинет, экран зала, PWA официанта, Capacitor (web/mobile)
tools/        simulator (эмулятор edge), load (нагрузочный тест), security (сканер секретов)
infra/        local (Windows-раннер), nginx, observability (Prometheus/Grafana)
```

Стек: PHP 8.3 + Laravel, MySQL 8 (очереди, кэш и сессии тоже в БД; Redis не используется), Node 22 + Vue 3, Python 3.11,
S3-совместимое хранилище, Laravel Reverb (WebSocket).

## Быстрый старт: локально на Windows без Docker

Так проект разрабатывается и проверяется. Все команды — из корня репозитория в PowerShell: `.\make.ps1 <цель>`
(`make <цель>` в Makefile делегирует ему же).

### 1. Один раз: инструменты
Инструменты и данные лежат вне репозитория, по умолчанию в `D:\hallvision-tools` (переменная `HV_TOOLS`; если диска D: нет —
`%LOCALAPPDATA%\hallvision-tools`). Пути, PATH и кэши задаёт `infra/local/env.ps1`, он подключается автоматически; в нём же
переопределяются `HV_PHP_DIR` и `HV_MYSQL_BASE` (по умолчанию — папки OSPanel).

| Что | Где ожидается | Где взять |
|---|---|---|
| PHP 8.3 NTS/ZTS (папка с `php.exe` и `ext\`) | `HV_PHP_DIR` = `C:\OSPanel\modules\PHP-8.3\PHP` | OSPanel или любой zip с windows.php.net; `php.ini` с расширениями (sodium, gmp, gd, intl, zip, mbstring, pdo_mysql…) создаёт `make init` (`infra\local\setup_php.ps1`) |
| бинарники MySQL 8.0 (`bin\mysqld.exe`) | `HV_MYSQL_BASE` = `C:\OSPanel\modules\MySQL-8.0` (данные проекта — `%HV_TOOLS%\mysql`, порт 3307) | OSPanel или MySQL 8.0 ZIP с dev.mysql.com |
| `composer.phar`, `uv.exe`, `mailpit.exe` | `%HV_TOOLS%\bin` | getcomposer.org/composer-stable.phar; github.com/astral-sh/uv; github.com/axllent/mailpit |
| Node.js 22 LTS и npm | в PATH | nodejs.org |
| Python 3.11 | `%HV_TOOLS%\python` | ставит `uv` сам (`uv venv --python 3.11`) |
| moto (S3-эмулятор) | venv `%HV_TOOLS%\venv-moto` | команда ниже |

Состояние сервисов (pid-файлы) хранится в `%HV_TOOLS%\run`, поэтому на компьютере работает один стенд: вторая копия репозитория с тем же
`HV_TOOLS` увидит чужие процессы как свои, а `make down` остановит их (порты в `infra/local/services.ps1` заданы жёстко: для второй копии нужны другой `HV_TOOLS` и правка портов).

Зависимости проекта:
```powershell
. .\infra\local\env.ps1
Push-Location backend;    composer install;                                           Pop-Location
Push-Location web;        npm ci;                                                     Pop-Location
Push-Location edge;       uv venv .venv --python 3.11; uv pip install --python .venv -c constraints.txt -e ".[dev]";  Pop-Location
Push-Location ai-service; uv venv .venv --python 3.11; uv pip install --python .venv -c constraints.txt -e ".[dev]";  Pop-Location
uv venv $env:HV_TOOLS\venv-moto --python 3.11; uv pip install --python $env:HV_TOOLS\venv-moto "moto[server]"
```

### 2. Запуск
```powershell
.\make.ps1 init         # .env из .env.example + секреты (APP_KEY, REVERB_*, AI_SERVICE_KEY, METRICS_TOKEN, суперадмин),
                        # MySQL, БД hallvision и hallvision_testing, mailpit, S3, бакет
.\make.ps1 up           # mysql, mailpit, s3, backend :8080, queue, scheduler, reverb :8081, ai :8001, web :5173
.\make.ps1 migrate      # php artisan migrate --seed (планы тарифов, суперадмин)
.\make.ps1 seed-demo    # демо-ресторан: 30 дней истории, столы, пользователи (08 §2)
.\make.ps1 sim          # эмулятор edge: сценарий lunch_rush (или `.\make.ps1 sim scenarios\waiting_alert.yaml`)
.\make.ps1 ps           # статус сервисов;  .\make.ps1 down — остановить всё
```
Открыть `http://localhost:5173`; почта (письма, сброс пароля) — `http://localhost:8025` (mailpit). Логин суперадмина — `SUPERADMIN_EMAIL` / `SUPERADMIN_PASSWORD` из `.env`; демо-пользователи (`owner@demo.test`, `manager@demo.test`,
`host@demo.test`, `waiter1@demo.test`, `waiter2@demo.test`, `installer@demo.test`) — пароль `Password123!`
(`docs/08-tests-and-acceptance.md` §2). Для `owner` и суперадмина обязательна 2FA (TOTP); для демо льготный период 7 дней
(`TWO_FACTOR_GRACE_DAYS`).

### 3. Проверки
```powershell
.\make.ps1 test         # backend (Pest), ai-service, edge, simulator, security, web unit (Vitest)
.\make.ps1 test-e2e     # Playwright
.\make.ps1 lint         # Pint, PHPStan (6), ESLint/Prettier, vue-tsc, Ruff, mypy, сканер секретов
```
Отдельно: `test-backend`, `test-ai`, `test-edge`, `test-web`. Backend-тесты используют БД `hallvision_testing` и не
рассчитаны на параллельный запуск нескольких копий.

Проверка на чистой копии (`git clone`, 2026-11-17, Windows, без Docker, пустая БД и отдельный порт :8093; кэши composer/npm/uv были тёплыми,
поэтому скачивание пакетов во время не входит): `composer install` 40 с, `init` + `migrate` + `seed-demo` 32 с, venv edge и ai-service 23 с,
`npm ci` 58 с, `build` 12 с, `vitest` (98 тестов) 7 с, демо-цепочка `sim` → стол «waiting» через очередь — работает; backend smoke
(98 тестов), `test-ai` (67), `test-edge` (160) — зелёные. Суммарно ≈ 6 минут работы команд при требовании ≤ 30 минут (холодная
установка с загрузкой пакетов и инструментов не измерялась). Проверка шла на Node 24 (поддерживается, Node 22 LTS — целевая версия).

## Эквивалент для Linux/macOS и «чистой машины»

Цели `make` (`init up down ps migrate seed-demo test test-backend test-ai test-edge test-web test-e2e lint sim`)
вызывают `make.ps1`, то есть PowerShell + Windows-пути. На Linux их заменяют обычные команды (Docker-версии dev-стека в
репозитории нет, `docker-compose.yml` удалён — `docs/DECISIONS.md`):

```bash
cd backend && composer install && php ../infra/scripts/init.php   # .env из .env.example + секреты (APP_KEY, REVERB_*, ...), копия в backend/.env
# в .env: DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD своей MySQL 8 (по умолчанию 127.0.0.1:3307); БД и пользователя создать самому
php artisan migrate --seed && php artisan db:seed --class=DemoSeeder && php artisan demo:history --days=30
php artisan serve --port=8080 & php artisan queue:work --queue=observations,broadcasts,notifications,default &
php artisan schedule:work & php artisan reverb:start --port=8081 &
(cd ../ai-service && pip install -e . && uvicorn app.main:app --port 8001) &
(cd ../web && npm ci && npm run dev)
```
Тесты: `php artisan test`, `pytest` в `edge`, `ai-service`, `tools/simulator`, `tools/security`, `npm test` в `web`.

## Прод-стенд на Docker

Образы: `backend/Dockerfile` (php-fpm, queue, scheduler, reverb из одного образа), `ai-service/Dockerfile`,
`web/Dockerfile` (сборка Vue + nginx с TLS и проксированием), `edge/Dockerfile`; стек — `docker-compose.prod.yml`, переменные —
`.env.prod.example`. Порядок деплоя, бэкапы, откат, инциденты, миграции без простоя — в `docs/RUNBOOK.md`.

```bash
cp .env.prod.example .env.prod            # заполнить
docker compose -f docker-compose.prod.yml --env-file .env.prod build
docker compose -f docker-compose.prod.yml --env-file .env.prod run --rm migrate
docker compose -f docker-compose.prod.yml --env-file .env.prod up -d
```
Статус проверки: Dockerfile и compose-файл проверены статически; образы на машине разработки не собирались (нет Docker).

## Подключение ресторана
Монтажник: `docs/ONBOARDING_RESTAURANT.md` (мастер подключения, код активации, ROI, чек-лист). На edge-устройстве:
`sudo ./install.sh --api-url https://app.example.com --code K7M2QXPD` (`edge/README.md`).

## Нагрузка и мониторинг
`/metrics` (Prometheus, `Authorization: Bearer $METRICS_TOKEN`, при пустом токене — 404), дашборд Grafana и правила алертов —
`infra/observability`. Нагрузочный профиль 50 устройств × 6 камер — `tools/load` (k6 и локальный Python-вариант);
результаты и цели — `docs/LOAD_REPORT.md`.
