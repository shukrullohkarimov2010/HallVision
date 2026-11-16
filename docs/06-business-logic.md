# 06. Бизнес-логика (источник истины для алгоритмов)

## 1. Конечный автомат столов
Реализация: чистый класс `App\Services\Tables\TableStateMachine` (без обращения к БД): `apply(TableFsmState $state, Observation $obs, VenueThresholds $t): TransitionResult` + `tick(TableFsmState $state, CarbonImmutable $now, VenueThresholds $t): TransitionResult`. `ObservationProcessor` загружает состояние (строка `tables` + JSON-колонка `tables.fsm_state`), вызывает автомат, применяет результат в транзакции (обновление `tables`, `table_sessions`, `table_events`), после коммита — броадкаст и постановка задач уведомлений. Все переходы по одному столу сериализуются блокировкой строки (`SELECT … FOR UPDATE` по `tables`).

**Состояние FSM (`tables.fsm_state`, JSON):** `presence_since` (начало непрерывного присутствия гостей), `empty_since` (начало непрерывного отсутствия), `staff_since`, `tableware_false_since`, `staff_seen_in_cleaning_at`, `last_obs_at`, `last_guest_seen_at`, `status_before_unknown`.
**Гости** = `people_count − staff_count`. Присутствие: `guests ≥ 1`. Порог времени считается по `occurred_at` наблюдений (не по времени получения), поэтому реплей офлайн-буфера даёт тот же результат.

**Пороги по умолчанию** (`venues.settings.thresholds`): `seat_confirm_sec=20`, `leave_confirm_sec=60`, `free_confirm_sec=30`, `serve_confirm_sec=3`, `wait_threshold_sec=300`, `cleaning_sla_sec=600`, `long_stay_sec=5400`, `unknown_after_sec=45`, `manual_hold_sec=120`.

### Таблица переходов
| № | Из | В | Условие (по наблюдениям/времени) | Действия |
|---|---|---|---|---|
| 1 | `free` | `seated` | `guests ≥ 1` непрерывно ≥ `seat_confirm_sec` (с `presence_since`) | Создать `table_sessions` (`seated_at = presence_since`), событие `table.seated`, таймер ожидания стартует с `seated_at`; запланировать `EvaluateWaitTimer` на `seated_at + wait_threshold` |
| 2 | `seated` | `serving` | `staff_count ≥ 1` непрерывно ≥ `serve_confirm_sec` **или** действие приложения `service-started`/ack `accepted` (если режим не `uniform`-only для приложения: приложение работает всегда) | `first_service_at = время начала staff-присутствия (или now для приложения)`, `wait_seconds = first_service_at − seated_at`, событие `table.service_started` |
| 3 | `seated` | `waiting` | `now − seated_at ≥ wait_threshold` и `first_service_at IS NULL` | Событие `table.wait_exceeded` (+ клип-команда `capture_clip` если включены клипы), флаг `flags.wait_exceeded=true`; триггер правил уведомлений |
| 4 | `waiting` | `serving` | как №2 | как №2; активные уведомления по столу помечаются `resolved` (broadcast `AlertResolved`) |
| 5 | `seated`/`waiting`/`serving` | `cleaning` | `guests = 0` непрерывно ≥ `leave_confirm_sec` (с `empty_since`) **и** (`use_tableware=false` **или** `tableware=true` на последних наблюдениях) | `left_at = empty_since`, `service_seconds = left_at − first_service_at` (если был), событие `table.guests_left`, затем `table.cleaning_started` (`cleaning_started_at = left_at`) |
| 6 | `seated`/`waiting`/`serving` | `free` | `guests = 0` непрерывно ≥ `leave_confirm_sec` **и** `use_tableware=true` **и** `tableware=false` | `left_at = empty_since`; `cleaned_at = left_at`; сессия закрывается (минуя `cleaning`); события `table.guests_left`, `table.cleaned` |
| 7 | `cleaning` | `free` | (`use_tableware=true`) `tableware=false` непрерывно ≥ `free_confirm_sec`, **или** (`use_tableware=false`) официант был в ROI ≥ 10 с и после этого отсутствует ≥ `free_confirm_sec`, **или** действие приложения `cleaned` | `cleaned_at = момент выполнения условия (или now для действия)`, `cleaning_seconds = cleaned_at − cleaning_started_at`, `turnover_seconds = cleaned_at − left_at`, закрыть сессию (`closed_at`), событие `table.cleaned` |
| 8 | `cleaning` | `seated` | `guests ≥ 1` непрерывно ≥ `seat_confirm_sec` | Закрыть текущую сессию как незавершённую уборкой (`cleaned_at = NULL`, `closed_at = now`), создать новую сессию (как №1) |
| 9 | любой, кроме `unknown` | `unknown` | нет наблюдений для стола ≥ `unknown_after_sec` (tick) **или** камера стола `offline` | Запомнить `status_before_unknown`, событие `table.unknown`; уведомления по столу не отправляются |
| 10 | `unknown` | восстановление | первое новое наблюдение | Событие `table.recovered`. Если `status_before_unknown=free` и `guests≥1` → начать отсчёт №1; если был занятой статус (`seated|waiting|serving|cleaning`) → вернуть прежний статус и далее применять правила 5–8 по новым наблюдениям; таймеры сессии продолжаются (не сбрасываются) |
| 11 | любой | `free|serving|cleaning|reserved` | ручное изменение (UI/API) | `status_locked_until = now + manual_hold_sec`; в этот период автоматические переходы **подавляются**, кроме перехода в `unknown`; событие `table.status_manual`; при `→free` из занятого состояния сессия закрывается с `flags.manual=true`; при `→serving` из `seated/waiting` заполняются `first_service_at`, `waiter_user_id` |
| 12 | `serving` | — | `now − seated_at ≥ long_stay_sec` | Один раз событие `table.long_stay` (в `payload`), флаг `flags.long_stay=true`, правило `long_stay` (по умолчанию выключено) |

**Антидребезг и особые случаи**
- Кратковременное исчезновение гостей < `leave_confirm_sec` игнорируется (`empty_since` сбрасывается при `guests ≥ 1`). Кратковременное появление < `seat_confirm_sec` в статусе `free` игнорируется.
- Наблюдение с `occurred_at < last_obs_at` отбрасывается (счётчик `late_observations_dropped`), с `occurred_at` старше 10 минут обрабатывается, но **без** уведомлений и без запуска клипов.
- `confidence < 0.4` → наблюдение учитывается только как «нет изменений» (не может переключать статус).
- Если у стола несколько камер (V2) — брать наблюдение с большим `confidence`; в MVP одна камера на стол.
- Столы `is_active=false` не обрабатываются. Вне рабочих часов (`working_hours`) автомат работает, но уведомления подавляются, а метрики аналитики не учитывают такие интервалы.
- Сессия «вечная»: если стол в `serving` > 8 ч без изменений — событие `system` и перевод в `unknown`.

**Цвета и подписи статусов (ru):** `free` — «Свободен» (#22C55E), `seated` — «Гости сели» (#3B82F6), `waiting` — «Ждут официанта» (#EF4444, пульсация), `serving` — «Обслуживается» (#B91C1C), `cleaning` — «Нужна уборка» (#F59E0B), `reserved` — «Бронь» (#9CA3AF), `unknown` — «Нет данных» (#475569). Overlay `soon_free` — фиолетовая обводка (#A855F7) и надпись «следующий».

## 2. Таймеры и планировщик
- `EvaluateWaitTimer(table_id, session_id)` — delayed job на `seated_at + wait_threshold`; проверяет, что сессия открыта, `first_service_at` пуст и статус `seated` → переход №3. Дублирует `tables:tick` (страховка при потере job).
- `tables:tick` каждые 5 с: проходит по столам со статусами `seated|waiting|serving|cleaning` и по таймерам из `tables.fsm_state`, вызывает `TableStateMachine::tick` (переходы №3, №9, №12, повторы и эскалации уведомлений §4). Выполняется батчем по заведениям, не более 500 столов за прогон; блокировка `Cache::lock('tables:tick', 20)`.
- Таймеры для клиента вычисляются на фронте по `timer.started_at` (не через WS каждую секунду).

## 3. Сессия стола и метрики сессии
Поля `table_sessions` заполняются так:
- `seated_at` — `presence_since` (начало устойчивого присутствия) либо время ручного действия.
- `first_service_at` — первый момент устойчивого присутствия персонала или действие приложения.
- `wait_seconds = first_service_at − seated_at`. Если сессия закрыта без обслуживания — `wait_seconds = left_at − seated_at` и флаг `flags.never_served=true`.
- `left_at` — начало устойчивого отсутствия гостей. `service_seconds = left_at − seated_at` (общая длительность пребывания; именно эта величина — «длительность сессии»).
- `cleaning_started_at = left_at` (если был статус `cleaning`), `cleaned_at` — завершение уборки, `cleaning_seconds = cleaned_at − cleaning_started_at`.
- `turnover_seconds = cleaned_at − left_at` (стол «простаивает» от ухода гостей до готовности; для варианта №6 равен 0).
- `guests_peak` — максимум `guests` за сессию; `guests_avg` — среднее по наблюдениям, взвешенное по времени между ними.
- `waiter_user_id` — пользователь, подтвердивший подход в приложении; иначе NULL (определение по камере не идентифицирует личность).
- Все длительности ≥ 0 и ≤ 86400; отрицательные значения (из-за расхождения часов) заменяются на NULL и пишется warning.

## 4. Уведомления
### 4.1. Правила по умолчанию (создаются при создании заведения)
| type | threshold_seconds | repeat_seconds | max_repeats | recipient_roles | escalate_after_seconds | escalate_roles | active |
|---|---|---|---|---|---|---|---|
| `wait_exceeded` | = `wait_threshold_sec` (300) | 180 | 3 | waiter, host | 600 | manager | ✔ |
| `cleaning_exceeded` | 600 | 300 | 2 | waiter, host | null | — | ✔ |
| `long_stay` | 5400 | null | 0 | host | null | — | ✘ |
| `device_offline` | 300 | null | 0 | manager, owner | null | — | ✔ |
| `camera_offline` | 300 | null | 0 | manager | null | — | ✔ |
`threshold_seconds` правила `wait_exceeded` синхронизируется с `settings.thresholds.wait_threshold_sec` (источник — настройки заведения; правило хранит значение для отображения).

### 4.2. Обработка
1. Событие автомата (`table.wait_exceeded`, статус `cleaning` дольше `cleaning_sla_sec`, и т.д.) → `RuleEngine::handle(event)`: находит активные правила заведения (приоритет у правил с `zone_id` стола), проверяет рабочие часы и `quiet_hours` (кроме `device_offline`).
2. `RecipientResolver::resolve(table, roles)`: 
   a) официанты, у которых активная смена и назначение на этот стол (`staff_assignments.table_id`);
   b) иначе — с назначением на зону стола;
   c) иначе — все официанты активных смен заведения;
   d) плюс пользователи ролей `host` с активной сменой (если `host` в `recipient_roles`);
   e) если получателей нет → менеджеры заведения (`escalate_roles`) сразу.
3. Для каждого получателя создаётся `notifications` (`repeat_no=0`) и постановка `SendNotification` (канал по токенам: `fcm` для ios/android, `webpush` для web; плюс `screen`-уведомление: broadcast `AlertRaised` в канал заведения).
4. **Повторы:** `tables:tick` каждые 5 с находит неподтверждённые алерты, где `now − last_sent ≥ repeat_seconds` и `repeat_no < max_repeats`, пока стол в состоянии, из-за которого создан алерт (для `wait_exceeded` — статус `waiting`) → новая запись `notifications` с `repeat_no+1`.
5. **Эскалация:** если `escalate_after_seconds` прошло с первого уведомления, а алерт не подтверждён (`accepted`) и стол всё ещё в состоянии алерта — одно уведомление ролям `escalate_roles` (`type` тот же, заголовок «Эскалация: …»).
6. **Закрытие алерта:** при переходе стола из состояния алерта (№4: `waiting→serving`, №5/6) все неподтверждённые уведомления по столу переводятся в `resolved` (`data.resolved_at`), отправляется `AlertResolved`, повторы прекращаются; при необходимости — тихий push «Стол T02: уже обслуживается» не отправляется (только обновление экрана).
7. **Дедупликация:** один активный алерт на пару (`table_id`, `type`). Группировка: если за 60 с создано ≥ 3 алертов одного типа для одного получателя — отправляется одно сводное «3 стола ждут официанта: T02, T05, T07».
8. **Подавление:** события старше 2 минут (реплей офлайн-буфера), вне рабочих часов, при статусе стола `unknown`, при `status_locked_until` в будущем (ручные правки) — уведомление не создаётся (запись `status=suppressed` с причиной в `error`).
9. **Лимиты:** не более 30 push в час на пользователя (сводные считаются как 1).

### 4.3. Шаблоны (i18n, ключи `notifications.*`)
| Тип | Заголовок (ru) | Текст (ru) | kk (проверить носителем) | en |
|---|---|---|---|---|
| `wait_exceeded` | «Стол {table}: нужен официант» | «Гости ждут {minutes} мин. Зона: {zone}» | «{table}-үстел: даяшы керек» / «Қонақтар {minutes} мин күтуде. Аймақ: {zone}» | “Table {table}: waiter needed” / “Guests waiting {minutes} min. Zone: {zone}” |
| `wait_exceeded` (повтор) | «Стол {table}: всё ещё ждут» | «Уже {minutes} мин без обслуживания» | «{table}-үстел: әлі күтуде» / «{minutes} мин қызмет көрсетілмеді» | “Table {table}: still waiting” / “{minutes} min without service” |
| эскалация | «Эскалация: стол {table}» | «Ждут {minutes} мин, официант не подошёл» | «Эскалация: {table}-үстел» / «{minutes} мин күтуде, даяшы келген жоқ» | “Escalation: table {table}” / “Waiting {minutes} min, no waiter yet” |
| `cleaning_exceeded` | «Стол {table}: нужна уборка» | «Стол освободился {minutes} мин назад» | «{table}-үстел: жинау керек» / «Үстел {minutes} мин бұрын босады» | “Table {table}: needs cleaning” / “Table vacated {minutes} min ago” |
| `long_stay` | «Стол {table}: долгое пребывание» | «Гости сидят {minutes} мин» | «{table}-үстел: ұзақ отыр» / «Қонақтар {minutes} мин отыр» | “Table {table}: long stay” / “Guests seated {minutes} min” |
| `device_offline` | «Устройство {name} не на связи» | «Нет связи {minutes} мин. Проверьте интернет и питание» | «{name} құрылғысы желіде емес» / «{minutes} мин байланыс жоқ» | “Device {name} offline” / “No connection for {minutes} min” |
| `camera_offline` | «Камера {name} недоступна» | «Нет кадров {minutes} мин» | «{name} камерасы қолжетімсіз» / «{minutes} мин кадр жоқ» | “Camera {name} unavailable” / “No frames for {minutes} min” |
Язык уведомления — `users.locale`. `data` содержит `{"table_id","table_number","venue_id","type","deep_link":"/waiter/tables/12"}`.

### 4.4. Каналы
- **FCM** (`kreait/laravel-firebase`): `notification {title, body}`, `data` (строки), Android channel `alerts` (importance high, звук `alert.wav`), iOS `apns-priority: 10`, `sound: alert.caf`. Токены, на которые FCM вернул `UNREGISTERED`, удаляются.
- **Web Push** (`laravel-notification-channels/webpush`, VAPID): payload `{title, body, data, tag: "table-{id}-{type}", renotify: true, requireInteraction: true}`; кнопки действий `accept`, `on_my_way`.
- **screen**: broadcast в `venue.{id}.alerts`.
- `telegram|sms|email` — резерв, интерфейс `NotificationChannel` реализован, провайдеры-заглушки возвращают `suppressed`.

## 5. Аналитика: определения и формулы
Все расчёты ведутся в часовом поясе заведения, внутри рабочих часов (интервалы вне `working_hours` исключаются из знаменателей). `active_tables` — столы с `is_active=true` на момент интервала.
- **Загрузка (occupancy):** занятыми считаются столы в статусах `seated|waiting|serving` (гости за столом); уборка — отдельный показатель. За минуту: `occupancy_minute = occupied_tables / active_tables_not_unknown`. Часовая `occupancy_avg` = среднее по минутам; `occupied_tables_avg` — среднее число занятых столов. Источник: `RollupService` реконструирует состояние по `table_events` и сессиям (интервалы `[seated_at, left_at)`), без хранения минутных рядов.
- **Ожидание** (`wait_*`): по сессиям, у которых `seated_at` в интервале: среднее и p90 `wait_seconds` (процентили через `percentile_cont` в Postgres). `exceeded_share = count(flags.wait_exceeded) / count(sessions)`.
- **Реакция на уведомления** `response_seconds = acknowledged_at − sent_at` для первого уведомления (`repeat_no=0`) по `ack_action in (accepted,on_my_way)`; среднее и p90.
- **Оборачиваемость:** `turns_per_table = sessions_closed / active_tables` за период; `avg_stay_sec` — среднее `service_seconds`; `avg_cleaning_sec`, `avg_idle_sec = avg(turnover_seconds)`.
- **Гости:** `guests_in` = сумма `in_count` линии входа (`flow_counts`), если линия настроена; иначе сумма `guests_peak` по начатым сессиям.
- **Очередь:** `queue_max`, `queue_avg`; оценка ожидания очереди `est_wait_min = ceil(queue_length / max(1, free_count + soon_free_count) × median_gap_min)`, где `median_gap_min` — медиана интервалов между освобождениями столов за последние 3 часа (по умолчанию 5 мин); если очередь не настроена — `null`.
- **Профиль «час × день недели»:** среднее `occupancy_avg` из `metrics_hourly` по соответствующим дням за выбранный период (минимум 2 наблюдения, иначе `null`).
- **KPI официантов:** по `notifications` и сессиям с `waiter_user_id`: `alerts_received`, `alerts_accepted`, `response_avg/p90`, `sessions_served`, `false_alarms`. Видимость настраивается: по умолчанию только owner/manager.
- **Rollup:** `rollup:hourly` пересчитывает текущий и предыдущий час заведения (idempotent upsert по UNIQUE), `rollup:daily` агрегирует `metrics_hourly` в `metrics_daily` + `waiter_metrics_daily`. Пересчёт за произвольный период: `php artisan rollup:rebuild --venue=1 --from=2026-11-01 --to=2026-11-15`.

## 6. Прогноз освобождения стола (MVP — эвристика)
`ForecastClient` вызывает `ai-service` `POST /forecast/table-release`; при недоступности используется встроенный PHP-fallback той же логики.
Вход: список занятых столов (`table_id, seated_at, guests, first_service_at, hour_of_day, dow`) + история закрытых сессий заведения за 60 дней (`service_seconds, guests_peak, seated_hour, dow`).
Алгоритм:
1. Для каждого занятого стола подобрать «когорту» прошлых сессий: те же `guests_bucket` (1–2, 3–4, 5+), тот же тип дня (будни/выходные), `seated_hour` ± 2 ч. Если когорта < 8 сессий — расширять: убрать фильтр по часу, затем по типу дня; если всё равно < 8 — глобальное значение по умолчанию 75 мин.
2. `typical = медиана(service_seconds)` когорты; `elapsed = now − seated_at`.
3. Если `elapsed < typical` → `remaining = typical − elapsed`; иначе `remaining = max(300, p25_remaining)`, где `p25_remaining` — 25-й процентиль остатка среди сессий когорты, которые длились дольше `elapsed` (если таких < 5 → 600 с).
4. Для статуса `cleaning`: `remaining = max(60, median_cleaning − (now − cleaning_started_at))`. Для `free` — `0`.
5. `predicted_free_at = now + remaining`; `method = "cohort_median"` или `"default"`.
6. `soon_free = remaining ≤ 600 с` (10 мин). `next_free` — стол с минимальным `predicted_free_at` среди занятых.
Расчёт выполняется при каждом `hall-state` (кэш 30 с на заведение) и сохраняется в `forecasts`. V2: градиентный бустинг (LightGBM) с признаками (гости, час, день, ожидание, длительность, праздники, погода).
**Прогноз потока** (`/forecast/flow`): ожидаемый `guests_in` и `occupancy` на ближайшие 6 часов = среднее соответствующего (dow, hour) за последние 8 недель, скорректированное коэффициентом тренда `k = clamp(sum_last_7d / avg_prev_4_weeks_same_days, 0.7, 1.3)`; при истории < 2 недель вернуть `null`.

## 7. ИИ-отчёты
- **Данные:** агрегаты за период (`metrics_daily`/`hourly`, топ проблем: часы с max `wait_exceeded_count`, столы с max ожиданием, сравнение с предыдущим периодом ±%, аномалии: |z| ≥ 2 по загрузке/ожиданию). Видео и персональные данные не передаются.
- **ai-service** `POST /reports/generate` → формирует промпт (шаблон ниже) → LLM (`LLM_PROVIDER`, `LLM_MODEL`, `LLM_API_KEY` из env) → возвращает `{"text","structured":{"highlights":[],"problems":[],"recommendations":[]},"tokens_in","tokens_out"}`. Без `LLM_API_KEY` — детерминированный шаблонный отчёт (без LLM), чтобы функция работала в dev.
- **Промпт (system):** «Ты аналитик ресторанного бизнеса. Пиши кратко, по-русски (язык = {language}), без воды. Используй только переданные цифры, ничего не выдумывай. Структура: 1) Главное за период (2–3 пункта), 2) Проблемы (с цифрами), 3) Рекомендации (3 конкретных действия). Не более 1200 символов.» **User:** JSON с агрегатами.
- Расписание: ежедневно 08:00 (по заведению) — за вчера; еженедельно по понедельникам — за прошлую неделю. Ручная генерация — `POST /ai-reports/generate` (≤ 5/сутки).

## 8. Тарифы и лимиты
`PlanLimits::check(organization, 'max_cameras')` вызывается перед созданием venue/camera/table; превышение → 402 `plan_limit_reached` с `details: {limit, current}`. Фичи (`forecast`, `ai_reports`, `waiter_kpi`, `clips`, `api_access`) закрываются middleware `EnsurePlanFeature:<feature>` → 402. История аналитики ограничена `history_days`. Триал: 14 дней с лимитами `pro`; по окончании без подписки — статус организации `suspended`: чтение разрешено 7 дней, приём наблюдений прекращается (edge получает 403 `device_not_activated` с `details.reason="subscription"`). Реальный эквайринг — вне MVP: `PaymentProvider` (interface: `createCheckout`, `handleWebhook`, `cancel`) + `NullProvider`; суперадмин вручную выставляет `status/plan/paid_until` в `/admin/organizations/{id}`; счета `invoices` создаются вручную и скачиваются PDF.

## 9. Приватность и хранение
- Клипы: по умолчанию включены, размытие лиц включено; отключение размытия требует подтверждения ответственности (поле `confirm_responsibility`) и пишется в `audit_logs`.
- Все обращения к клипам логируются (`clip_access_logs`), ссылки действуют 5 минут.
- Удаление организации: soft delete → через 30 дней job `organizations:purge` удаляет все данные и файлы.
- Экспорт данных организации (`GET /organization/export`) — V2.
