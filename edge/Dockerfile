# HallVision edge agent (CPU). For NVIDIA devices build with
#   --build-arg BASE=nvcr.io/nvidia/l4t-base  and  pip install onnxruntime-gpu (see README).
ARG BASE=python:3.11-slim
FROM ${BASE}

ENV PYTHONUNBUFFERED=1 \
    PIP_NO_CACHE_DIR=1 \
    HV_DATA_DIR=/var/lib/hallvision

# ffmpeg: H.264 encoding of event clips; libgl1/libglib2.0: OpenCV runtime libraries
RUN apt-get update \
    && apt-get install -y --no-install-recommends ffmpeg libgl1 libglib2.0-0 \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY pyproject.toml README.md ./
COPY src ./src
RUN pip install .

RUN useradd --system --create-home --uid 10001 hallvision \
    && mkdir -p /var/lib/hallvision \
    && chown hallvision /var/lib/hallvision
USER hallvision
VOLUME ["/var/lib/hallvision"]

ENTRYPOINT ["hv-edge"]
CMD ["run"]
