# DECISIONS — журнал решений по ходу разработки

Формат записи: `YYYY-MM-DD · Tnn · Вопрос → Выбор · Причина`.

- 2026-11-15 · старт · Версии зависимостей фиксируются в lock-файлах при T02–T04 (см. CLAUDE.md п.9).
- 2026-11-15 · старт · Казахские переводы (kk) сделаны машинно и требуют вычитки носителем перед релизом.
- 2026-11-15 · старт · `api_keys` и `webhooks` (публичный API) отложены до V2; префикс `/api/public/v1` зарезервирован.
- 2026-11-15 · T01 · Docker vs локально → всё без Docker (требование пользователя), инструменты в `D:\hallvision-tools` (диск C: переполнен) · `make.ps1` — основной раннер на Windows, `Makefile` делегирует ему. `docker-compose.yml` удалён.
- 2026-11-15 · T01 · БД PostgreSQL 16 → MySQL 8.0 (OSPanel, 127.127.126.26:3306) по решению пользователя · jsonb→json, partial-индексы заменяются генерируемыми колонками + UNIQUE, `percentile_cont` → расчёт p90 в PHP, `inet` → varchar(45), `timestamptz` → timestamp(UTC, сервер `+00:00`).
- 2026-11-15 · T01 · Laravel 12 → Laravel 13 по решению пользователя.
- 2026-11-15 · T01 · MinIO больше не распространяется (dl.min.io: 410) → локальный S3 = `moto_server` (Apache-2.0, порт 9100, данные в памяти) · для prod — любое S3-совместимое хранилище.
- 2026-11-15 · T01 · Redis: OSPanel Redis 7.2 на порту 6390 (отдельный экземпляр, чтобы не конфликтовать). Mailpit — бинарь, SMTP 1025 / UI 8025.
- 2026-11-15 · T01 · Python 3.11 ставится через `uv` (в `D:\hallvision-tools\python`); Node — установленный 24.x (в ТЗ 22 LTS), мажорные версии не меняем по ходу.
- 2026-11-15 · T01 · Horizon требует ext-pcntl/posix (недоступны на Windows) → локально очереди через `queue:work`, Horizon ставится и конфигурируется для Linux/prod (`--ignore-platform-req` на Windows). nginx+php-fpm локально заменён `php artisan serve` (порт 8080).
- 2026-11-15 · T01 · В PHP нет ext-redis → клиент Redis `predis/predis` (MIT).
- 2026-11-16 · T06 · Типы дат: `timestamptz` → MySQL `DATETIME` (UTC, precision 3 для наблюдаемых времён) · `TIMESTAMP` ограничен 2038 годом и имеет неявные defaults.
- 2026-11-16 · T06 · Partial-unique индексы → VIRTUAL generated columns + UNIQUE: `tables.number_active`, `memberships.venue_key`, `table_rois.active_key`, `table_sessions.open_table_id` (единственная открытая сессия на стол), `flow_counts.area_key` (area_id NULL).
- 2026-11-16 · T06 · В CHECK для `table_events.type` добавлен `table.long_stay` (используется в 06 §1 №12, но отсутствует в списке 02) · иначе переход №12 невозможно записать.
- 2026-11-16 · T06 · Закрытие алертов: статус `resolved` в enum `notifications.status` отсутствует → закрытие фиксируется в `data.resolved_at` (как в 06 §4.2.6), enum не расширяем.
- 2026-11-16 · T06 · Tenancy: глобальный scope без текущей организации возвращает пустой результат (`1 = 0`), а не все строки. Кросс-тенантные операции — только явно через `Tenant::withoutScope()`; `User::memberships()` читает без scope.
- 2026-11-16 · T06 · Модель `User` без `Notifiable`: у нас собственная таблица `notifications` (uuid), стандартный Laravel `notifications` morph не используется.
- 2026-11-16 · T06 · Таблицы `observation_logs` (OBS_LOG) создана сразу, но без `organization_id` (в 02 так описана) — модель без tenant-scope, использовать только для отладки.
