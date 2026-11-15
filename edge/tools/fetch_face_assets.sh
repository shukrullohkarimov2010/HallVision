#!/usr/bin/env bash
# Download the YuNet face detector (ONNX, MIT, opencv_zoo) with sha256 check and the OpenCV sample
# photo used by the slow face-blur test. Usage: tools/fetch_face_assets.sh [DEST_DIR] (default .cache-models)
set -euo pipefail

MODEL_URL="https://github.com/opencv/opencv_zoo/raw/main/models/face_detection_yunet/face_detection_yunet_2023mar.onnx"
MODEL_SHA256="8f2383e4dd3cfbb4553ea8718107fc0423210dc964f9f4280604804ed2552fa4"
PHOTO_URL="https://raw.githubusercontent.com/opencv/opencv/4.x/samples/data/lena.jpg"
DEST_DIR="${1:-.cache-models}"
mkdir -p "$DEST_DIR"

sha256() {
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | cut -d' ' -f1
  else shasum -a 256 "$1" | cut -d' ' -f1; fi
}

TARGET="$DEST_DIR/face-yunet-2023mar.onnx"   # <name>-<version>.onnx as ModelStore expects
if [[ ! -f "$TARGET" || "$(sha256 "$TARGET")" != "$MODEL_SHA256" ]]; then
  curl -fL --retry 3 -o "$TARGET.part" "$MODEL_URL"
  if [[ "$(sha256 "$TARGET.part")" != "$MODEL_SHA256" ]]; then
    rm -f "$TARGET.part"; echo "sha256 mismatch for YuNet" >&2; exit 1
  fi
  mv "$TARGET.part" "$TARGET"
fi
[[ -f "$DEST_DIR/lena.jpg" ]] || curl -fL --retry 3 -o "$DEST_DIR/lena.jpg" "$PHOTO_URL"
echo "ready: $TARGET"
