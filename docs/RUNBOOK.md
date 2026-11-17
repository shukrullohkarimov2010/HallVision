# HallVision — RUNBOOK (эксплуатация)

Для кого: дежурный инженер. Документ описывает прод-стенд на Docker (`docker-compose.prod.yml`). Локальная
разработка на Windows без Docker — в `README.md`. Архитектура — `docs/01-architecture.md`, метрики и алерты —
`infra/observability/README.md`, безопасность — `docs/SECURITY_REPORT.md`.

> Статус проверки: образы и `docker-compose.prod.yml` написаны и проверены статически (синтаксис YAML, структура
> Dockerfile). На машине разработки Docker не установлен, поэтому **образы не собирались и стек не запускался**.
> Первый деплой на стенд — первая проверка; ожидаемые правки описаны в разделе 8.

## 0. Состав стенда

| Сервис | Образ | Роль | Порты |
|---|---|---|---|
| `web` | `hallvision/web` (nginx) | TLS, SPA/PWA, прокси на php-fpm и Reverb | 80, 443 |
| `backend` | `hallvision/backend` | php-fpm (API, edge API) | 9000 (внутри) |
| `queue` (×2) | тот же | `queue:work database --queue=observations,broadcasts,notifications,default` | — |
| `scheduler` | тот же | `schedule:work` (`routes/console.php`) | — |
| `reverb` | тот же | WebSocket (Pusher-протокол) | 8081 (внутри) |
| `ai-service` | `hallvision/ai-service` | прогноз и ИИ-отчёты, только backend → ai | 8001 (внутри) |
| `mysql` | `mysql:8.0` | БД, очереди (`jobs`), кэш, сессии | — |
| `prometheus`, `grafana` | профиль `observability` | метрики, дашборд `hallvision.json` | 3000 (localhost) |

Redis не используется. Медиа (клипы, снимки) — внешний S3-совместимый бакет, видео в облаке не хранится.
Все времена — UTC в БД; `default-time-zone=+00:00` у MySQL обязателен.

## 1. Первый деплой

Требования: Linux x86-64, Docker 24+ с Compose v2, 4 ГБ RAM (стенд до ~50 устройств — 4 vCPU / 8 ГБ), DNS-имя,
TLS-сертификат (`./certs/fullchain.pem`, `./certs/privkey.pem`), S3-бакет и ключи, SMTP, FCM-ключ (service account),
VAPID-пара.

```bash
git clone <repo> hallvision && cd hallvision && git checkout v1.0.0
cp .env.prod.example .env.prod            # заполнить все пустые значения
openssl rand -hex 24                      # для AI_SERVICE_KEY, METRICS_TOKEN, REVERB_APP_KEY/SECRET, DB_PASSWORD, DB_ROOT_PASSWORD
DC="docker compose -f docker-compose.prod.yml --env-file .env.prod"
$DC build backend                         # образ backend нужен, чтобы сгенерировать APP_KEY и VAPID
$DC run --rm --no-deps backend php artisan key:generate --show      # -> APP_KEY в .env.prod
$DC run --rm --no-deps backend php artisan webpush:vapid --show     # -> VAPID_PUBLIC_KEY / VAPID_PRIVATE_KEY в .env.prod
$DC build                                 # остальные образы (web запекает публичные REVERB_APP_KEY и VAPID_PUBLIC_KEY)
$DC up -d mysql
$DC run --rm migrate
$DC run --rm backend php artisan db:seed --force    # планы, суперадмин (SUPERADMIN_EMAIL / SUPERADMIN_PASSWORD)
$DC up -d
```

`.env.prod` никогда не коммитится (`.gitignore`). `METRICS_TOKEN` пустой → `/metrics` отвечает 404; для
Prometheus положить тот же токен в `./secrets/metrics_token` и запускать с `--profile observability`.
Сборка `web` печёт публичные значения `VITE_*` в бандл: после смены `REVERB_APP_KEY`, домена или VAPID пересобрать
образ `web`.

Проверка после деплоя (должно быть всё зелёное):

```bash
curl -fsS https://app.example.com/up                                   # 200
curl -fsS -H "Authorization: Bearer $METRICS_TOKEN" http://web/metrics | head   # изнутри сети; hv_queue_size, hv_edge_devices
docker compose -f docker-compose.prod.yml ps                           # все Up, mysql healthy
docker compose -f docker-compose.prod.yml logs --tail=50 queue scheduler reverb
```
Затем войти суперадмином (2FA обязательна), создать организацию, пройти мастер подключения (`docs/ONBOARDING_RESTAURANT.md`).

## 2. Релиз и обновление без простоя

Порядок (миграции совместимы «назад» — правила в разделе 6):

1. Предрелиз: зелёные `make lint && make test && make test-e2e`, свежий бэкап БД (раздел 3), прочитать diff миграций.
2. Собрать и запушить образы с новым тегом: `HV_VERSION=1.0.1 docker compose -f docker-compose.prod.yml build`.
3. **Expand**: применить миграции старой-совместимой фазы новым образом, пока работает старый код:
   `HV_VERSION=1.0.1 docker compose ... run --rm migrate`.
4. Перекатить сервисы: `HV_VERSION=1.0.1 docker compose ... up -d queue scheduler reverb ai-service backend web`.
   php-fpm и nginx перезапускаются за секунды; edge-устройства при кратком сбое копят наблюдения в outbox и досылают
   (приём идемпотентен по `uuid`), клиенты Reverb переподключаются сами, при недоступности WS работает polling.
5. Дымовая проверка (раздел 1) и просмотр дашборда: очередь `< 1000`, задержка `< 2 с`, p95 наблюдение → статус `< 3 с`.
6. Только через релиз и после того как старый код ушёл из прода: **contract**-миграции (удаление колонок/таблиц).

Режим обслуживания нужен лишь для необратимых операций: `php artisan down --retry=60` (API отвечает 503, edge и
клиенты повторяют запросы) и `php artisan up`.

## 3. Бэкапы и восстановление

| Что | Как | Частота | Хранение |
|---|---|---|---|
| MySQL | `mysqldump --single-transaction --routines --triggers hallvision \| gzip` | ежедневно 02:30 + перед каждым релизом | 14 дней ежедневно, 12 недель еженедельно; копия вне хоста |
| S3-бакет с клипами | версионирование + lifecycle (клипы живут `retention_days`, их чистит `clips:purge`) | постоянно | по политике провайдера |
| `.env.prod`, `certs/` | зашифрованная копия в менеджере секретов | при изменении | — |

Бэкап (cron на хосте, 02:30):

```bash
docker compose -f docker-compose.prod.yml exec -T mysql sh -c \
  'mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines --triggers hallvision' \
  | gzip > /backups/hallvision-$(date +%F).sql.gz
```
Перенести файл за пределы хоста (rclone/S3 с шифрованием), раз в месяц **проверять восстановление** на пустой БД.

Восстановление БД:

```bash
docker compose -f docker-compose.prod.yml stop web backend queue scheduler reverb
gunzip -c /backups/hallvision-YYYY-MM-DD.sql.gz | docker compose -f docker-compose.prod.yml exec -T mysql \
  sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" hallvision'
docker compose -f docker-compose.prod.yml up -d
```
Данные между бэкапом и аварией edge-устройства досылают из outbox (хранение 72 ч): после восстановления подождать
5–10 минут и убедиться, что `hv_queue_size` вернулся к нулю. Потерянными остаются только ручные действия персонала
(кнопки в кабинете и приложении) за этот интервал.

## 4. Откат

1. **Код**: вернуть предыдущий тег — `HV_VERSION=1.0.0 docker compose ... up -d backend queue scheduler reverb ai-service web`.
   Предыдущий код работает с новой схемой, пока нет contract-миграций (раздел 6); поэтому откат безопасен в течение всего окна
   релиза.
2. **Схема**: `migrate:rollback` в проде **не используется**. Миграции идут только вперёд; ошибочную правим новой
   миграцией (fix-forward). Исключение — миграция упала на середине: `migrate` повторяют после исправления, незавершённые
   DDL в MySQL не откатываются автоматически, поэтому каждая миграция должна быть идемпотентной (`hasColumn`/`hasTable`).
3. **Данные**: только восстановлением из бэкапа (раздел 3), с согласованием потерь.
4. **Клиенты**: PWA обновляется через `registerType: prompt` (пользователю предлагается обновление); Capacitor-приложение
   откатывается публикацией предыдущей сборки, поэтому API обязан сохранять обратную совместимость текущей и предыдущей
   мажорной версии приложения.

## 5. Инциденты

Во всех случаях: зафиксировать время начала, записать действия в канал дежурных, после — короткий разбор.

| Симптом / алерт | Диагностика | Действие |
|---|---|---|
| `QueueBacklog`, `QueueDelay` (`hv_queue_size > 1000`, возраст > 2 с) | `docker compose logs queue`; `select queue, count(*) from jobs group by queue`; `failed_jobs` | `up -d --scale queue=4`; при зависшем воркере — `restart queue`; упавшие задачи — `php artisan queue:retry all` после устранения причины |
| `ObservationLatencyP95` (> 3 с) | очередь, нагрузка MySQL (`SHOW PROCESSLIST`), CPU хоста | масштабировать `queue`, проверить блокировки строк `tables` (`SELECT … FOR UPDATE` в `ObservationProcessor`) |
| `EdgeDevicesOffline` | кабинет → заведение → устройство; `hv_edge_devices{status="offline"}`; `devices:check-offline` в планировщике | позвонить в заведение: питание/сеть/NTP; на устройстве `hv-edge logs --tail`, `hv-edge selftest`; перезапуск командой `restart_camera` или `docker restart hv-edge` |
| Столы «зависли» в `unknown` | heartbeat камеры, `camera_read_failed` в логе edge | перезапуск камеры, проверка RTSP (`edge/README.md`) |
| Нет живых обновлений на экране зала | `docker compose logs reverb`, `curl -I https://app/app` | `restart reverb`; клиенты тем временем работают на polling (5 с), обработка наблюдений не страдает |
| Нет push | `hv_notifications_failed_last_hour`, таблица `notifications` (`status=failed`), `failed_jobs` | проверить `FCM_CREDENTIALS_PATH`, VAPID, срок действия ключей; токены с `UNREGISTERED` система удаляет сама |
| ИИ-отчёты/прогноз недоступны | `docker compose logs ai-service`, `AI_SERVICE_KEY` совпадает у backend и ai | `restart ai-service`; backend использует PHP-эвристику прогноза (фолбэк) и шаблонный отчёт — данные не теряются |
| 5xx на API | `docker compose logs backend`; MySQL `healthy`? место на диске? | `df -h`, `docker system df`; перезапуск `backend`; при нехватке соединений — `max_connections` MySQL |
| MySQL недоступна | `docker compose logs mysql` | восстановить сервис; edge копит наблюдения в outbox; при порче данных — раздел 3 |
| S3 недоступен | ошибки загрузки клипов/снимков | клипы и снимки деградируют, статусы столов не затронуты; проверить ключи и endpoint |
| Истекает TLS-сертификат | `openssl x509 -enddate -noout -in certs/fullchain.pem` | обновить файлы, `docker compose exec web nginx -s reload` |
| Владелец потерял 2FA | вручную подтвердить личность | `php artisan tinker`: `User::where('email', …)->update(['two_factor_secret'=>null,'two_factor_recovery_codes'=>null,'two_factor_confirmed_at'=>null])`; запись в аудит вручную |
| Подозрение на утечку токена edge | кабинет → удалить устройство | токен перестаёт работать сразу; создать устройство и новый код активации |
| Подозрение на утечку RTSP-пароля камеры | — | сменить пароль камеры, обновить URL в кабинете; в логах пароли не пишутся (проверено `SecurityTest`) |

Эскалация: backend-дежурный → владелец продукта. Уровни: S1 — нет приёма наблюдений у всех или потеря данных, S2 —
деградация (запаздывание, нет push) для части заведений, S3 — косметика.

## 6. Миграции без простоя (expand / contract)

Каждая миграция должна быть совместима со **старым** и **новым** кодом одновременно (во время перекатки работают оба).

Expand (первый релиз):
- добавлять таблицы и **nullable**-колонки (или колонки со значением по умолчанию); не менять смысл существующих;
- новые индексы — `ALGORITHM=INPLACE, LOCK=NONE` (MySQL 8 делает так для большинства `ADD INDEX`); для больших таблиц
  (`table_events`, `observations`) создавать индекс отдельной миграцией вне часа пик;
- переименование = добавить новую колонку, писать в обе, копировать данные пакетами (`chunkById`, не одной транзакцией);
- не добавлять `NOT NULL` без default и не ставить `UNIQUE` на колонку с возможными дублями без предварительной чистки;
- enum/CHECK: сначала расширить набор значений, потом начинать писать новые.

Switch (тот же или следующий релиз): код читает новое место, продолжает писать в оба.

Contract (отдельный более поздний релиз, когда старого кода в проде уже нет):
- удалять колонки и таблицы, снимать `NOT NULL`-совместимость, удалять старые enum-значения;
- перед удалением — бэкап и проверка `grep` по коду и запросам аналитики;
- сначала убрать использование колонки из кода и задеплоить, и только в следующем релизе удалить колонку.

Запрещено в одном релизе: `dropColumn` + код, который эту колонку перестал использовать; `renameColumn`; смена типа
колонки с потерей точности; длинные `UPDATE` без `LIMIT`/чанков; `migrate:fresh` и `migrate:rollback` на проде.

Чек-лист ревью миграции: идемпотентна (`hasColumn`), работает на пустой и на заполненной БД, время выполнения на копии
прод-данных известно, откат — fix-forward, версия N-1 кода проходит свои тесты на схеме N.

## 7. Регулярные операции

| Задача | Периодичность | Как |
|---|---|---|
| Проверка дашборда (очередь, устройства, алерты) | ежедневно | Grafana `HallVision` |
| Проверка восстановления бэкапа | ежемесячно | раздел 3 |
| Обновление зависимостей (`composer audit`, `npm audit`, `pip-audit`) | ежемесячно | `docs/SECURITY_REPORT.md` |
| Ротация секретов (`METRICS_TOKEN`, `AI_SERVICE_KEY`, S3-ключи) | раз в год или при инциденте | править `.env.prod`, `up -d` |
| Чистка клипов | ежечасно, автоматически | `clips:purge` в планировщике |
| Перепересчёт аналитики за период | по необходимости | `php artisan rollup:rebuild --venue=ID --from=YYYY-MM-DD --to=YYYY-MM-DD` |
| Отзыв выданных устройств | по запросу клиента | кабинет → устройства → удалить |

## 8. Известные ограничения и что проверить при первом деплое

- Образы не собирались в среде разработки (нет Docker): при первой сборке возможны правки версий базовых образов и
  списка расширений PHP в `backend/Dockerfile`.
- Статический разбор Dockerfile/compose против структуры репозитория (2026-11-17) дал правки: `FCM_CREDENTIALS_PATH`
  читается кодом (раньше код смотрел только `FIREBASE_CREDENTIALS`), файл ключа монтируется из `./secrets` в `/run/secrets`;
  `ai-service` получает только `AI_SERVICE_KEY`/`LLM_*`, а не весь `.env.prod`; healthcheck `web` идёт на `https://127.0.0.1/`
  (порт 80 только редиректит); `chown` в образе backend выполняется после `package:discover`. Не проверено без Docker: сборка
  каждого образа, расширения PHP на `php:8.3-fpm-bookworm` (sodium входит в образ, gd/zip/gmp/intl/bcmath ставит
  `install-php-extensions`), запуск php-fpm от `www-data`, ответ `web` на healthcheck с самоподписанным сертификатом.
- Нагрузочные цифры (`docs/LOAD_REPORT.md`) получены на одной Windows-машине с `php -S` и MySQL; на целевом стенде
  (php-fpm + nginx) нагрузочный тест `tools/load/k6-load.js` нужно повторить и сохранить результат в тот же отчёт.
- Очередь на таблице `jobs` рассчитана на ~50 устройств; при росте (≥ 200 устройств) переходить на Redis/SQS —
  осознанное отступление от `docs/DECISIONS.md` (Redis не используется) потребует решения заказчика.
