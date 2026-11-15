from fastapi import Depends, FastAPI

from .security import require_internal_key

app = FastAPI(title="HallVision AI service", version="1.0.0", docs_url=None, redoc_url=None)


@app.get("/health", dependencies=[Depends(require_internal_key)])
def health() -> dict[str, str]:
    return {"status": "ok"}
