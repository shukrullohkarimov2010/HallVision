from fastapi import APIRouter, Depends

from .forecast import forecast_flow, forecast_table_release
from .schemas import (
    FlowRequest,
    FlowResponse,
    TableReleaseRequest,
    TableReleaseResponse,
)
from .security import require_internal_key

forecast_router = APIRouter(
    prefix="/forecast", tags=["forecast"], dependencies=[Depends(require_internal_key)]
)


@forecast_router.post("/table-release")
def table_release(req: TableReleaseRequest) -> TableReleaseResponse:
    return forecast_table_release(req)


@forecast_router.post("/flow")
def flow(req: FlowRequest) -> FlowResponse:
    return forecast_flow(req)
