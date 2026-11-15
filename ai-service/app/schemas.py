"""Request/response contracts of the ai-service (see ai-service/README.md)."""

from __future__ import annotations

from datetime import date
from typing import Literal
from zoneinfo import ZoneInfo, ZoneInfoNotFoundError

from pydantic import AwareDatetime, BaseModel, ConfigDict, Field, field_validator, model_validator

OCCUPIED_STATUSES = ("seated", "waiting", "serving")
TableStatus = Literal["free", "seated", "waiting", "serving", "cleaning", "unknown", "reserved"]
Method = Literal["cohort_median", "default"]
Language = Literal["ru", "tg", "en"]


class _Strict(BaseModel):
    model_config = ConfigDict(extra="ignore")


# --------------------------------------------------------------------------- table release


class HistorySession(_Strict):
    """A closed table session of the venue (last 60 days). Times of day are venue-local."""

    service_seconds: int = Field(ge=0, le=86400)
    guests_peak: int = Field(ge=0, le=1000)
    seated_hour: int = Field(ge=0, le=23)
    dow: int = Field(ge=1, le=7, description="ISO weekday of seated_at, venue-local: 1=Mon..7=Sun")
    cleaning_seconds: int | None = Field(default=None, ge=0, le=86400)


class ForecastTable(_Strict):
    table_id: int
    status: TableStatus
    seated_at: AwareDatetime | None = None
    guests: int = Field(default=0, ge=0, le=1000)
    first_service_at: AwareDatetime | None = None
    cleaning_started_at: AwareDatetime | None = None
    hour_of_day: int | None = Field(default=None, ge=0, le=23)
    dow: int | None = Field(default=None, ge=1, le=7)

    @model_validator(mode="after")
    def _check_required(self) -> ForecastTable:
        if self.status in OCCUPIED_STATUSES and (
            self.seated_at is None or self.hour_of_day is None or self.dow is None
        ):
            raise ValueError("seated_at, hour_of_day and dow are required for occupied tables")
        if self.status == "cleaning" and self.cleaning_started_at is None:
            raise ValueError("cleaning_started_at is required for status=cleaning")
        return self


class TableReleaseRequest(_Strict):
    now: AwareDatetime
    tables: list[ForecastTable] = Field(max_length=2000)
    history: list[HistorySession] = Field(default_factory=list, max_length=100_000)


class TableForecast(BaseModel):
    table_id: int
    status: TableStatus
    remaining_seconds: int | None
    predicted_free_at: str | None
    method: Method
    soon_free: bool
    cohort_size: int


class NextFree(BaseModel):
    table_id: int
    predicted_free_at: str


class TableReleaseResponse(BaseModel):
    generated_at: str
    tables: list[TableForecast]
    next_free: NextFree | None


# --------------------------------------------------------------------------- flow


class FlowBucket(_Strict):
    bucket_start: AwareDatetime
    guests_in: int | None = Field(default=None, ge=0)
    occupancy: float | None = Field(default=None, ge=0, le=1)


class FlowRequest(_Strict):
    now: AwareDatetime
    timezone: str = Field(min_length=1, max_length=64)
    history: list[FlowBucket] = Field(default_factory=list, max_length=20_000)

    @field_validator("timezone")
    @classmethod
    def _tz(cls, v: str) -> str:
        try:
            ZoneInfo(v)
        except (ZoneInfoNotFoundError, ValueError, OSError) as e:
            raise ValueError("unknown timezone") from e
        return v


class FlowHour(BaseModel):
    hour: str
    expected_occupancy: float | None
    expected_guests_in: float | None


class FlowResponse(BaseModel):
    generated_at: str
    flow_next_hours: list[FlowHour] | None
    trend_k: float | None
    reason: Literal["insufficient_history"] | None


# --------------------------------------------------------------------------- reports


class ReportMetrics(_Strict):
    occupancy_pct: float | None = Field(default=None, ge=0, le=100)
    wait_avg_min: float | None = Field(default=None, ge=0)
    wait_p90_min: float | None = Field(default=None, ge=0)
    wait_exceeded_count: int = Field(default=0, ge=0)
    sessions_closed: int | None = Field(default=None, ge=0)
    guests_in: int | None = Field(default=None, ge=0)


class ReportComparison(_Strict):
    """Percent change versus the previous period, computed by the backend."""

    occupancy_change_pct: float | None = None
    wait_avg_change_pct: float | None = None
    wait_exceeded_change_pct: float | None = None
    guests_in_change_pct: float | None = None


class ProblemHour(_Strict):
    hour: int = Field(ge=0, le=23)
    wait_exceeded_count: int = Field(ge=0)


class ProblemTable(_Strict):
    number: str = Field(min_length=1, max_length=20)
    wait_max_min: float = Field(ge=0)


class Anomaly(_Strict):
    metric: Literal["occupancy", "wait"]
    label: str = Field(min_length=1, max_length=40)
    z: float


class ReportRequest(_Strict):
    language: Language = "ru"
    period_type: Literal["daily", "weekly"]
    period_start: date
    period_end: date
    metrics: ReportMetrics
    comparison: ReportComparison | None = None
    problem_hours: list[ProblemHour] = Field(default_factory=list, max_length=24)
    problem_tables: list[ProblemTable] = Field(default_factory=list, max_length=50)
    anomalies: list[Anomaly] = Field(default_factory=list, max_length=50)

    @model_validator(mode="after")
    def _order(self) -> ReportRequest:
        if self.period_end < self.period_start:
            raise ValueError("period_end must not be before period_start")
        return self


class ReportStructured(BaseModel):
    highlights: list[str]
    problems: list[str]
    recommendations: list[str]


class ReportResponse(BaseModel):
    text: str
    structured: ReportStructured
    tokens_in: int | None
    tokens_out: int | None
    model: str | None
    source: Literal["llm", "template"]
