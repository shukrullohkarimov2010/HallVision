import logging

from fastapi import APIRouter, Depends

from .forecast import forecast_flow, forecast_table_release
from .llm import LlmClient, get_llm_client
from .reports import build_prompt, parse_llm_output, template_report
from .schemas import (
    FlowRequest,
    FlowResponse,
    ReportRequest,
    ReportResponse,
    TableReleaseRequest,
    TableReleaseResponse,
)
from .security import require_internal_key

log = logging.getLogger("hallvision.ai")

forecast_router = APIRouter(
    prefix="/forecast", tags=["forecast"], dependencies=[Depends(require_internal_key)]
)
reports_router = APIRouter(
    prefix="/reports", tags=["reports"], dependencies=[Depends(require_internal_key)]
)


@forecast_router.post("/table-release")
def table_release(req: TableReleaseRequest) -> TableReleaseResponse:
    return forecast_table_release(req)


@forecast_router.post("/flow")
def flow(req: FlowRequest) -> FlowResponse:
    return forecast_flow(req)


@reports_router.post("/generate")
def generate_report(
    req: ReportRequest, llm: LlmClient | None = Depends(get_llm_client)
) -> ReportResponse:
    if llm is not None:
        system, user = build_prompt(req)
        try:
            result = llm.complete(system, user)
        except Exception as exc:  # noqa: BLE001 - any provider failure degrades to the template
            # Log only the exception type: provider messages may echo request details.
            log.warning("llm call failed (%s); falling back to template", type(exc).__name__)
        else:
            text, structured = parse_llm_output(req, result.text)
            return ReportResponse(
                text=text,
                structured=structured,
                tokens_in=result.tokens_in,
                tokens_out=result.tokens_out,
                model=result.model,
                source="llm",
            )
    text, structured = template_report(req)
    return ReportResponse(
        text=text,
        structured=structured,
        tokens_in=None,
        tokens_out=None,
        model=None,
        source="template",
    )
