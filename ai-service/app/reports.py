"""AI report generation: deterministic template (no LLM key) and LLM post-processing."""

from __future__ import annotations

import json
import re
from dataclasses import dataclass
from typing import Any

from .schemas import ReportRequest, ReportStructured

MAX_TEXT_CHARS = 1200
MAX_ITEMS_PER_SECTION = 5
MAX_ITEM_CHARS = 300


@dataclass(frozen=True)
class _Strings:
    title_daily: str
    title_weekly: str
    h_highlights: str
    h_problems: str
    h_recommendations: str
    occupancy: str  # {v}
    guests_in: str  # {v}
    sessions: str  # {v}
    wait: str  # {a} {b}
    wait_avg_only: str  # {a}
    vs_prev: str  # {p}
    exceeded: str  # {n}
    peak_hours: str  # {items}
    tables: str  # {items}
    table_item: str  # {n} {v}
    anomaly: str  # {metric} {label} {z}
    metric_occupancy: str
    metric_wait: str
    no_problems: str
    no_data: str
    rec_staff: str
    rec_tables: str
    rec_anomalies: str
    rec_busy: str
    rec_quiet: str
    rec_threshold: str
    rec_team: str
    rec_next: str


_RU = _Strings(
    title_daily="Отчёт за день {start}",
    title_weekly="Отчёт за неделю {start} - {end}",
    h_highlights="Главное",
    h_problems="Проблемы",
    h_recommendations="Рекомендации",
    occupancy="Загрузка зала: {v}%{cmp}",
    guests_in="Гостей на входе: {v}{cmp}",
    sessions="Закрыто визитов: {v}",
    wait="Ожидание официанта: в среднем {a} мин, в долгих случаях до {b} мин{cmp}",
    wait_avg_only="Ожидание официанта: в среднем {a} мин{cmp}",
    vs_prev=" ({p}% к прошлому периоду)",
    exceeded="Превышений порога ожидания: {n}{cmp}",
    peak_hours="Часы с наибольшим числом превышений: {items}",
    tables="Столы с самым долгим ожиданием: {items}",
    table_item="стол {n} (до {v} мин)",
    anomaly="Аномалия ({metric}, {label}): отклонение z = {z}",
    metric_occupancy="загрузка",
    metric_wait="ожидание",
    no_problems="Значимых проблем не обнаружено.",
    no_data="Данных за период недостаточно.",
    rec_staff="Усилить зал персоналом в пиковые часы и закрепить официантов за зонами.",
    rec_tables="Проверить обслуживание и расположение столов с самым долгим ожиданием.",
    rec_anomalies="Выяснить причину аномалий: событие, акция или сбой оборудования.",
    rec_busy="Загрузка высокая: подготовить резерв столов и ускорить уборку.",
    rec_quiet="Загрузка низкая: рассмотреть акции в непиковые часы.",
    rec_threshold="Сверить порог ожидания в настройках с реальным темпом обслуживания.",
    rec_team="Обсудить результаты с командой зала на планёрке.",
    rec_next="Сравнить показатели со следующим отчётом.",
)

_TG = _Strings(
    title_daily="Ҳисобот барои рӯз {start}",
    title_weekly="Ҳисобот барои ҳафта {start} - {end}",
    h_highlights="Асосӣ",
    h_problems="Мушкилот",
    h_recommendations="Тавсияҳо",
    occupancy="Бандии толор: {v}%{cmp}",
    guests_in="Меҳмонон дар даромадгоҳ: {v}{cmp}",
    sessions="Мулоқотҳои баста: {v}",
    wait="Интизории пешхизмат: ба ҳисоби миёна {a} дақиқа, дар ҳолатҳои дароз то {b} дақиқа{cmp}",
    wait_avg_only="Интизории пешхизмат: ба ҳисоби миёна {a} дақиқа{cmp}",
    vs_prev=" ({p}% нисбат ба давраи гузашта)",
    exceeded="Зиёдшавии ҳадди интизорӣ: {n}{cmp}",
    peak_hours="Соатҳои бештарин зиёдшавӣ: {items}",
    tables="Мизҳо бо интизории дарозтарин: {items}",
    table_item="миз {n} (то {v} дақиқа)",
    anomaly="Аномалия ({metric}, {label}): фарқият z = {z}",
    metric_occupancy="бандӣ",
    metric_wait="интизорӣ",
    no_problems="Мушкилоти назаррас ёфт нашуд.",
    no_data="Маълумот барои давра кофӣ нест.",
    rec_staff="Дар соатҳои авҷ кормандонро зиёд кунед ва пешхизматҳоро ба минтақаҳо тақсим кунед.",
    rec_tables="Хизматрасонӣ ва ҷойгиршавии мизҳоро бо интизории дарозтарин санҷед.",
    rec_anomalies="Сабаби аномалияҳоро муайян кунед: чорабинӣ, аксия ё вайроншавии таҷҳизот.",
    rec_busy="Бандӣ баланд аст: захираи мизҳоро омода кунед ва тозакуниро тезонед.",
    rec_quiet="Бандӣ паст аст: барои соатҳои камгурӯҳ аксияҳоро баррасӣ кунед.",
    rec_threshold="Ҳадди интизориро дар танзимот бо суръати воқеии хизмат муқоиса кунед.",
    rec_team="Натиҷаҳоро бо дастаи толор муҳокима кунед.",
    rec_next="Нишондиҳандаҳоро бо ҳисоботи оянда муқоиса кунед.",
)

_EN = _Strings(
    title_daily="Report for {start}",
    title_weekly="Report for the week {start} - {end}",
    h_highlights="Highlights",
    h_problems="Problems",
    h_recommendations="Recommendations",
    occupancy="Hall occupancy: {v}%{cmp}",
    guests_in="Guests at the entrance: {v}{cmp}",
    sessions="Visits closed: {v}",
    wait="Waiter wait: {a} min on average, up to {b} min in the long cases{cmp}",
    wait_avg_only="Waiter wait: {a} min on average{cmp}",
    vs_prev=" ({p}% vs previous period)",
    exceeded="Wait threshold exceeded: {n}{cmp}",
    peak_hours="Hours with the most exceedances: {items}",
    tables="Tables with the longest wait: {items}",
    table_item="table {n} (up to {v} min)",
    anomaly="Anomaly ({metric}, {label}): deviation z = {z}",
    metric_occupancy="occupancy",
    metric_wait="wait",
    no_problems="No significant problems found.",
    no_data="Not enough data for the period.",
    rec_staff="Add floor staff in peak hours and assign waiters to zones.",
    rec_tables="Review service and layout of the tables with the longest wait.",
    rec_anomalies="Find the cause of the anomalies: an event, a promotion or an equipment fault.",
    rec_busy="Occupancy is high: prepare spare tables and speed up cleaning.",
    rec_quiet="Occupancy is low: consider promotions for off-peak hours.",
    rec_threshold="Check the wait threshold in settings against the real service pace.",
    rec_team="Discuss the results with the floor team.",
    rec_next="Compare the figures with the next report.",
)

_STRINGS: dict[str, _Strings] = {"ru": _RU, "tg": _TG, "en": _EN}
BUSY_OCCUPANCY_PCT = 80.0
QUIET_OCCUPANCY_PCT = 30.0


def fmt_num(value: float, lang: str) -> str:
    """At most one decimal, trailing zero dropped; decimal comma for ru/tg."""
    s = f"{value:.1f}"
    if s.endswith(".0"):
        s = s[:-2]
    if s == "-0":
        s = "0"
    return s.replace(".", ",") if lang in ("ru", "tg") else s


def _cmp(s: _Strings, pct: float | None, lang: str) -> str:
    if pct is None:
        return ""
    sign = "+" if pct >= 0 else "-"
    return s.vs_prev.format(p=f"{sign}{fmt_num(abs(pct), lang)}")


def _build(req: ReportRequest, top_n: int) -> ReportStructured:
    lang = req.language
    s = _STRINGS[lang]
    m = req.metrics
    c = req.comparison

    def n(v: float) -> str:
        return fmt_num(v, lang)

    highlights: list[str] = []
    if m.occupancy_pct is not None:
        highlights.append(
            s.occupancy.format(
                v=n(m.occupancy_pct), cmp=_cmp(s, c.occupancy_change_pct if c else None, lang)
            )
        )
    if m.guests_in is not None:
        highlights.append(
            s.guests_in.format(
                v=m.guests_in, cmp=_cmp(s, c.guests_in_change_pct if c else None, lang)
            )
        )
    elif m.sessions_closed is not None:
        highlights.append(s.sessions.format(v=m.sessions_closed))
    wait_cmp = _cmp(s, c.wait_avg_change_pct if c else None, lang)
    if m.wait_avg_min is not None and m.wait_p90_min is not None:
        highlights.append(s.wait.format(a=n(m.wait_avg_min), b=n(m.wait_p90_min), cmp=wait_cmp))
    elif m.wait_avg_min is not None:
        highlights.append(s.wait_avg_only.format(a=n(m.wait_avg_min), cmp=wait_cmp))
    if not highlights:
        highlights.append(s.no_data)

    problems: list[str] = []
    if m.wait_exceeded_count > 0:
        problems.append(
            s.exceeded.format(
                n=m.wait_exceeded_count,
                cmp=_cmp(s, c.wait_exceeded_change_pct if c else None, lang),
            )
        )
    hours = sorted(
        (h for h in req.problem_hours if h.wait_exceeded_count > 0),
        key=lambda h: (-h.wait_exceeded_count, h.hour),
    )[:top_n]
    if hours:
        items = ", ".join(f"{h.hour}:00 ({h.wait_exceeded_count})" for h in hours)
        problems.append(s.peak_hours.format(items=items))
    tables = sorted(req.problem_tables, key=lambda t: (-t.wait_max_min, t.number))[:top_n]
    if tables:
        items = ", ".join(s.table_item.format(n=t.number, v=n(t.wait_max_min)) for t in tables)
        problems.append(s.tables.format(items=items))
    anomalies = sorted(req.anomalies, key=lambda a: (-abs(a.z), a.label))[:top_n]
    for a in anomalies:
        metric = s.metric_occupancy if a.metric == "occupancy" else s.metric_wait
        problems.append(s.anomaly.format(metric=metric, label=a.label, z=n(a.z)))
    if not problems:
        problems.append(s.no_problems)

    candidates: list[str] = []
    if m.wait_exceeded_count > 0 or hours:
        candidates.append(s.rec_staff)
    if tables:
        candidates.append(s.rec_tables)
    if anomalies:
        candidates.append(s.rec_anomalies)
    if m.occupancy_pct is not None and m.occupancy_pct >= BUSY_OCCUPANCY_PCT:
        candidates.append(s.rec_busy)
    elif m.occupancy_pct is not None and m.occupancy_pct < QUIET_OCCUPANCY_PCT:
        candidates.append(s.rec_quiet)
    candidates += [s.rec_threshold, s.rec_team, s.rec_next]
    return ReportStructured(
        highlights=highlights, problems=problems, recommendations=candidates[:3]
    )


def title(req: ReportRequest) -> str:
    s = _STRINGS[req.language]
    start, end = req.period_start.isoformat(), req.period_end.isoformat()
    if req.period_type == "daily":
        return s.title_daily.format(start=start)
    return s.title_weekly.format(start=start, end=end)


def render_text(req: ReportRequest, st: ReportStructured) -> str:
    s = _STRINGS[req.language]
    lines = [title(req), ""]
    for header, items in (
        (s.h_highlights, st.highlights),
        (s.h_problems, st.problems),
        (s.h_recommendations, st.recommendations),
    ):
        lines.append(f"{header}:")
        lines += [f"- {i}" for i in items]
        lines.append("")
    return clip("\n".join(lines).strip())


def clip(text: str, limit: int = MAX_TEXT_CHARS) -> str:
    if len(text) <= limit:
        return text
    return text[: limit - 1].rstrip() + "…"


def template_report(req: ReportRequest) -> tuple[str, ReportStructured]:
    """Deterministic report; shrinks the lists of problems until it fits MAX_TEXT_CHARS."""
    for top_n in (3, 2, 1, 0):
        structured = _build(req, top_n)
        text = render_text(req, structured)
        if len(text) <= MAX_TEXT_CHARS:
            return text, structured
    return text, structured


# --------------------------------------------------------------------------- LLM path

_LANG_NAMES: dict[str, str] = {"ru": "Russian", "tg": "Tajik", "en": "English"}

SYSTEM_PROMPT = (
    "Ты аналитик ресторанного бизнеса. Пиши кратко, по-русски (язык = {language}), без воды. "
    "Используй только переданные цифры, ничего не выдумывай. Структура: 1) Главное за период "
    "(2-3 пункта), 2) Проблемы (с цифрами), 3) Рекомендации (3 конкретных действия). "
    "Не более 1200 символов. Ответь строго одним JSON-объектом вида "
    '{{"highlights": [строки], "problems": [строки], "recommendations": [строки]}} '
    "без пояснений и без markdown."
)


def build_prompt(req: ReportRequest) -> tuple[str, str]:
    system = SYSTEM_PROMPT.format(language=_LANG_NAMES[req.language])
    user = json.dumps(req.model_dump(mode="json", exclude={"language"}), ensure_ascii=False)
    return system, user


_FENCE = re.compile(r"^```(?:json)?\s*|\s*```$", re.IGNORECASE)


def _str_list(value: Any) -> list[str]:
    if not isinstance(value, list):
        return []
    items = [str(v).strip()[:MAX_ITEM_CHARS] for v in value if str(v).strip()]
    return items[:MAX_ITEMS_PER_SECTION]


def parse_llm_output(req: ReportRequest, raw: str) -> tuple[str, ReportStructured]:
    """JSON answer -> structured + rendered text; anything else -> raw text, empty structure."""
    cleaned = _FENCE.sub("", raw.strip())
    try:
        data = json.loads(cleaned)
    except ValueError:
        data = None
    if isinstance(data, dict):
        st = ReportStructured(
            highlights=_str_list(data.get("highlights")),
            problems=_str_list(data.get("problems")),
            recommendations=_str_list(data.get("recommendations")),
        )
        if st.highlights or st.problems or st.recommendations:
            return render_text(req, st), st
    return clip(raw.strip()), ReportStructured(highlights=[], problems=[], recommendations=[])
