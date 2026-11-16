# syntax=docker/dockerfile:1.7
# HallVision ai-service (FastAPI, internal: called only by the backend). Build context: ./ai-service
FROM python:3.11-slim AS build
ENV PIP_NO_CACHE_DIR=1 PIP_DISABLE_PIP_VERSION_CHECK=1
WORKDIR /src
COPY pyproject.toml README.md ./
COPY app ./app
RUN pip install --prefix=/install .

FROM python:3.11-slim
ENV PYTHONUNBUFFERED=1 PYTHONDONTWRITEBYTECODE=1
COPY --from=build /install /usr/local
RUN useradd --system --create-home --uid 10002 hvai
WORKDIR /srv
COPY app ./app
USER hvai
EXPOSE 8001
# /health needs the internal key (X-Internal-Key = AI_SERVICE_KEY), so the check sends it
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
  CMD python -c "import os,urllib.request as u; r=u.Request('http://127.0.0.1:8001/health', headers={'X-Internal-Key': os.environ.get('AI_SERVICE_KEY','')}); u.urlopen(r, timeout=4)" || exit 1
CMD ["uvicorn", "app.main:app", "--host", "0.0.0.0", "--port", "8001", "--no-server-header"]
