# 04. Edge-агент и компьютерное зрение

Edge-агент — отдельное Python-приложение (`edge/`). Он **не принимает решений о статусах столов** (это делает облако), а выдаёт сглаженные наблюдения, поток людей, клипы и состояние устройства.

## 1. Структура `edge/`
```
edge/
  pyproject.toml            # пакет hallvision_edge, entrypoint `hv-edge`
  Dockerfile  install.sh  hv-edge.service (systemd)
  src/hallvision_edge/
    cli.py                  # hv-edge run | activate | calibrate | selftest
    settings.py             # pydantic-settings (env + /etc/hallvision/edge.yaml)
    api_client.py           # httpx клиент (Bearer, ретраи, X-Server-Time)
    state.py                # device.json (токен), config cache
    capture/                # RtspSource, FileSource (+ реконнект)
    detect/                 # Detector (ABC), OnnxYoloxDetector
    track/                  # supervision.ByteTrack обёртка
    mapping/                # ROI, geometry (point_in_polygon, line_side)
    classify/               # staff_uniform.py, tableware.py
    observe/                # smoothing.py, emitter.py
    flow/                   # line_counter.py, queue_counter.py, aggregator.py
    clips/                  # ring_buffer.py, recorder.py, blur.py
    outbox.py               # SQLite очередь
    sync.py                 # config poll, heartbeat, commands
    metrics.py              # psutil
  tests/                    # pytest (синтетические кадры, фикстуры)
```
Данные: `DATA_DIR=/var/lib/hallvision` (device.json chmod 600, `outbox.db`, `models/`, `ring/`, `logs/`).

## 2. Настройки запуска (env / yaml)
```
HV_API_URL=https://api.example.com        # база без /api/edge/v1
HV_DATA_DIR=/var/lib/hallvision
HV_LOG_LEVEL=INFO
HV_ONNX_PROVIDERS=CPUExecutionProvider    # или CUDAExecutionProvider,TensorrtExecutionProvider
HV_MAX_PROCESS_FPS_TOTAL=24               # общий бюджет кадров/с на устройство
HV_RING_SECONDS=90
```
Первый запуск: `hv-edge activate --code K7M2QXPD` → `POST /activate`, сохраняет токен. Далее `hv-edge run`.

## 3. Потоки (threads) и жизненный цикл
| Поток | Задача |
|---|---|
| `CaptureWorker` × N камер | Читает кадры (`cv2.VideoCapture` с FFmpeg backend, `OPENCV_FFMPEG_CAPTURE_OPTIONS=rtsp_transport;tcp`). Берёт последний кадр, пропуская лишние, чтобы выдерживать `fps_target`. Реконнект с backoff 1,2,4,8,15,30 с. Кладёт `Frame(camera_id, ts, image)` в очередь инференса (размер 2, старые вытесняются). Пишет в `RingBuffer` |
| `InferenceWorker` (1 на устройство) | Берёт кадры round-robin по камерам, детекция → трекинг → маппинг → наблюдения/flow. Адаптивный FPS (§11) |
| `SyncWorker` | `GET /config` (раз в 30 с, ETag), `GET /commands` каждые 5 с, `POST /heartbeat` каждые 30 с |
| `OutboxSender` | Отправка накопленных `observations`/`flow` пачками ≤ 200 |
| `ClipWorker` | Выполняет команды `capture_clip` (§9) |
Остановка: SIGTERM → дождаться отправки outbox (до 5 с) и закрыть потоки.

## 4. Конвейер обработки кадра
```python
def process(frame):                       # frame.ts — UTC время захвата (time.time() в момент чтения)
    dets = detector.detect(frame.image)   # [Detection(cls, conf, xyxy_norm)]
    persons = [d for d in dets if d.cls == PERSON and d.conf >= conf_person]
    persons = [p for p in persons if not in_any_ignore_area(p)]
    tracks = tracker.update(persons)      # tracker_id для каждого
    for t in tracks:
        t.anchor = anchor_point(t.box)    # §5
        t.is_staff = staff_classifier.is_staff(frame.image, t.box, cfg)  # §6
    tableware = [d for d in dets if d.cls in TABLEWARE_CLASSES and d.conf >= 0.30]
    for roi in camera.rois:
        in_roi = [t for t in tracks if assign_roi(t, camera.rois) == roi.table_id]
        sample = RoiSample(ts, people=len(in_roi), staff=sum(t.is_staff for t in in_roi),
                           tableware=any(center(d) in roi.polygon for d in tableware),
                           conf=mean(t.conf for t in in_roi) if in_roi else 1.0)
        smoothers[roi.table_id].add(sample)
    flow_aggregator.update(frame.ts, tracks, camera)   # §8
    for obs in emitter.collect(): outbox.put("observations", obs)
```
Все координаты внутри — нормированные 0..1 (делятся на ширину/высоту кадра), независимо от разрешения.

## 5. Детектор и привязка к ROI
**Интерфейс:** `class Detector(ABC): def detect(self, image: np.ndarray) -> list[Detection]`. Реализация по умолчанию `OnnxYoloxDetector` (YOLOX-s, COCO, Apache-2.0): препроцесс letterbox 640×640, BGR→RGB не требуется (YOLOX ожидает BGR, значения 0..255 float32), декодирование выходов и NMS — по официальному референсу YOLOX (`demo_postprocess`), `conf=0.35`, `nms=0.5` (значения из конфига). Модель и sha256 приходят из `config.model.detector`; кэш в `models/`; при несовпадении sha256 — повторная загрузка; не загружается → агент работает в режиме `degraded` и сообщает об этом в heartbeat.
Классы COCO: `PERSON=0`; посуда `TABLEWARE_CLASSES = {39 bottle, 40 wine glass, 41 cup, 42 fork, 43 knife, 44 spoon, 45 bowl}`; также учитывать `{53 pizza, 55 cake, 54 donut, 52 hot dog, 49 orange}` как «еда на столе».
**Точка привязки персоны:** `anchor = (cx, y_min + 0.75 * h)` — нижняя часть корпуса (устойчиво для сидящих людей при потолочной камере). Персона принадлежит ROI, если anchor внутри полигона, расширенного на `roi_margin = 0.015` (доля кадра, через `shapely`-free offset: масштабирование полигона от центроида на 1.08). Если anchor попадает в несколько ROI — выбрать ROI с ближайшим центроидом; при равенстве — с меньшей площадью.
**Трекер:** `supervision.ByteTrack(track_activation_threshold=0.35, lost_track_buffer=int(2*fps), minimum_matching_threshold=0.8, frame_rate=fps)`. Трекер нужен для (а) подсчёта пересечений линии входа, (б) стабильного staff-классификатора (голосование по треку).

## 6. Классификация персонала
Режим из `settings.staff_detection.mode`:
- `app` — `is_staff` всегда `False` (персонал подтверждает подход кнопкой в приложении).
- `uniform` / `both` — по цвету формы: берём торс-кроп `box` (верхние 15%…55% высоты, центральные 60% ширины), конвертация в HSV (OpenCV: H 0..179), маска `h∈[h0,h1] ∧ s∈[s0,s1] ∧ v∈[v0,v1]`; доля маски ≥ `min_ratio` (0.25) → кадровый голос «staff». Решение по треку — скользящее голосование по последним 10 кадрам (большинство ≥ 60%).
Параметры цвета настраиваются в кабинете (пипетка по снимку камеры → диапазон HSV ±15/±60/±60 вокруг выбранного цвета).
`people_count` включает персонал; **гости = people_count − staff_count**.

## 7. Наблюдения: сглаживание и отправка
Для каждого стола ведётся скользящее окно `smoothing_sec` (по умолчанию 3 с) значений `RoiSample`:
`people_count` = медиана, `staff_count` = медиана (округление вниз), `tableware` = большинство (≥ 50% кадров окна), `confidence` = среднее confidence детекций (1.0 если людей нет и посуды нет).
Наблюдение отправляется (`outbox.put`), если **изменилось** любое из `(people_count, staff_count, tableware)` относительно последнего отправленного **или** прошло `obs_heartbeat_sec` (10 с) с последней отправки. `occurred_at` — время середины окна. `uuid` — `uuid4`. Формат — `03-api.md §10 /observations`.
Если кадры с камеры не поступают > 10 с — наблюдения по её столам не отправляются (облако сам переведёт столы в `unknown` по `unknown_after_sec`). `occluded=true`, если ≥ 50% площади ROI закрыто крупным объектом/блик (оценка по доле saturated пикселей > 0.6 или детекции класса, закрывающего ROI) — необязательно в MVP, поле допускается всегда `false`.

## 8. Поток людей и очереди
- **Линия входа** (`entrance_line`): для каждого трека хранится знак стороны линии для `anchor` (через знак векторного произведения). Пересечение считается, когда знак меняется с `+` на `−`/обратно **и** трек прожил ≥ 5 кадров **и** смещение за кадр ≤ 0.2 кадра (защита от скачков). Сторона `in_side` определяет `in` vs `out`. Один трек не считается чаще раза в 5 с.
- **Зона очереди** (`queue_area`): каждые `fps` кадров считаем число персон (не персонал) с anchor внутри полигона; в минуту хранится среднее и максимум.
- **present**: число персон в кадре вне `ignore_area` (в минуту: среднее и максимум).
- **Агрегация:** `FlowAggregator` ведёт минутные корзины `(camera_id, area_id, bucket_start)`; в конце минуты корзина кладётся в outbox (`kind="flow"`) и отправляется через `POST /flow`.

## 9. Клипы событий и снимки
**RingBuffer:** по каждой камере непрерывно пишутся сегменты по 10 с в `DATA_DIR/ring/{camera_id}/seg_{unix}.mp4` (ширина 640, 5 fps, mp4v/H.264), хранится `HV_RING_SECONDS` (90) секунд, старые удаляются.
**Команда `capture_clip`** (из `GET /commands`, payload `{"camera_id","event_uuid","occurred_at","pre_sec":10,"post_sec":10}`): `ClipWorker` ждёт, пока в буфере появится материал до `occurred_at + post_sec`, склеивает сегменты (ffmpeg concat) в интервал `[occurred_at − pre, occurred_at + post]`, при `blur_faces=true` размывает лица покадрово (детектор лиц **YuNet** ONNX, лицензия MIT, `cv2.FaceDetectorYN`; размытие Gaussian kernel 31, область расширена на 20%), кодирует H.264 (`ffmpeg -preset veryfast -crf 28`), `POST /clips` → PUT в `upload_url` → `POST /clips/{id}/complete`; отправляет результат команды. Размер клипа ≤ 8 МБ; ошибка → `result.status=failed` с причиной.
**Снимок** (`snapshot` команда или автоматически при смене ROI-редактора): последний кадр → JPEG 1280px ширины quality 80, лица размываются тем же модулем (если `blur_faces`), загрузка через `POST /snapshots`.

## 10. Outbox и работа офлайн
SQLite `outbox.db`: `outbox(id INTEGER PK, uuid TEXT UNIQUE, kind TEXT, payload TEXT, created_at REAL, attempts INTEGER DEFAULT 0, next_try_at REAL)`. Отправщик берёт пачки по `kind` ≤ 200 записей, `next_try_at ≤ now`; при 2xx удаляет; при сетевой ошибке/5xx — `attempts++`, backoff `min(2^attempts, 60)` с ± jitter; при 4xx (кроме 408/429) — запись переносится в `dead_letter` и логируется. TTL записи 72 ч; размер БД ограничен 500 МБ (при превышении удаляются самые старые observations, flow сохраняется). Порядок сохраняется по `created_at`.
Часы: предполагается NTP. Если `|clock_skew_ms| > 5000` (по `X-Server-Time`) — warning в логе + поле в heartbeat; `occurred_at` не корректируется.

## 11. Производительность
- Целевой бюджет: до 6 камер при `fps_target=3` на устройстве класса Intel N100 (CPU) с YOLOX-s INT8/FP32 при входе 640; на Jetson Orin Nano (TensorRT) — до 8 камер.
- Адаптивность: если средняя задержка инференса > 80% интервала кадра → понизить фактический FPS камер на 1 (до минимума 1), повышать обратно при < 50% в течение 60 с. Текущий FPS по камере уходит в heartbeat.
- Память: ≤ 1.5 ГБ; CPU среднее ≤ 85%.

## 12. Режимы разработки и симуляция
**Источник-файл:** камера с `source_type=file` читает видеофайл (`file_path`) циклично с реальной скоростью (`--speed` множитель в `cli run --dev`). Для CI используется короткий синтетический видеофайл, генерируемый скриптом `tools/simulator/make_test_video.py` (OpenCV рисует прямоугольники-«людей» в известных ROI по сценарию; детектор в тестах подменяется `FakeDetector`, возвращающим боксы из сценария — это проверяет весь конвейер без ML).
**Эмулятор событий для облака** (`tools/simulator/sim_events.py`): имитирует edge-устройство без видео. Использует токен устройства и шлёт `/observations`, `/flow`, `/heartbeat` по сценарию YAML:
```yaml
venue_id: 1
device_token: hv_5_xxx        # или --activation-code для автоматической активации
speed: 20                     # ускорение времени (1 = реальное)
steps:                        # at — секунды от старта сценария (сценарного времени)
  - {at: 0,    table: T02, people: 3, staff: 0, tableware: false}   # гости сели
  - {at: 30,   table: T02, people: 3, staff: 0, tableware: true}
  - {at: 330,  table: T02, people: 4, staff: 1, tableware: true}    # официант подошёл
  - {at: 1800, table: T02, people: 0, staff: 0, tableware: true}    # гости ушли -> cleaning
  - {at: 2100, table: T02, people: 0, staff: 0, tableware: false}   # убрано -> free
random:                       # дополнительно сгенерировать случайный поток
  tables: all
  arrivals_per_hour: 20
  stay_min: [30, 90]          # длительность сидения, минут
  wait_min: [1, 8]            # до подхода официанта, минут
  seed: 42
```
Эмулятор между шагами шлёт heartbeat-наблюдения каждые 10 сценарных секунд (как настоящий edge), а также `/heartbeat` каждые 30 с и `/flow` по минутам (поток `in` ≈ arrivals_per_hour/60 на минуту). Опция `--fill-history DAYS` не обращается к API, а запускает `php artisan demo:history --days=30` (сервис `DemoHistoryGenerator` в backend генерирует сессии, события, метрики за прошлые дни напрямую в БД, чтобы аналитика была не пустой).
Команда `make sim` запускает сценарий `scenarios/lunch_rush.yaml` против локального бэкенда.

## 13. CLI-утилиты
- `hv-edge selftest` — проверка: связь с API, загрузка модели, чтение каждой камеры 5 с, FPS, время инференса, свободное место. Выход ≠ 0 при ошибках.
- `hv-edge calibrate --camera 11 --seconds 60` — выводит по каждому ROI: сколько кадров с людьми/посудой/персоналом, среднее confidence, предупреждения (ROI слишком мал/велик, людей в ROI нет совсем, посуда не детектируется).
- `hv-edge logs --tail`.

## 14. Установка на устройство
`install.sh`: ставит Docker (если нет), создаёт `/var/lib/hallvision`, кладёт `docker-compose.edge.yml`, настраивает автозапуск (`restart: unless-stopped`), `watchtower`-подобное обновление отключено (OTA — V2). Документация `edge/README.md`: требования к камерам (≥ 1080p, ≥ 15 fps источника, потолочная/угловая установка 2.5–4 м, стол полностью в кадре, лица людей не обязательны, освещённость ≥ 100 lux), рекомендации по железу, схема подключения.

## 15. Тесты edge (обязательные)
- `geometry`: point_in_polygon, масштабирование полигона, выбор ROI при перекрытии.
- `smoothing`: медиана/большинство, правило отправки (изменение/heartbeat).
- `line_counter`: пересечение линии в обе стороны, дребезг, повторный счёт одного трека.
- `outbox`: сохранение при офлайне, порядок, backoff, TTL, dead_letter.
- `staff_uniform`: синтетические кропы нужного/ненужного цвета.
- `pipeline` на `FakeDetector` + синтетическом видео: сценарий «гости сели → ушли» даёт ожидаемую последовательность наблюдений.
- `api_client`: ретраи, 304 на конфиге, обработка 401/403 (остановка с понятным сообщением).
