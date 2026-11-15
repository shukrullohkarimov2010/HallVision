#!/usr/bin/env bash
# Download the YOLOX-s COCO detector (ONNX, Apache-2.0, Megvii YOLOX release 0.1.1rc0) and verify sha256.
# Usage: tools/fetch_model.sh [DEST_DIR]   (default: $HV_DATA_DIR/models or /var/lib/hallvision/models)
# Dev / slow tests: tools/fetch_model.sh .cache-models
set -euo pipefail

MODEL_URL="https://github.com/Megvii-BaseDetection/YOLOX/releases/download/0.1.1rc0/yolox_s.onnx"
MODEL_SHA256="c5c2d13e59ae883e6af3b45daea64af4833a4951c92d116ec270d9ddbe998063"
MODEL_FILE="yolox-s-1.0.0.onnx"   # <name>-<version>.onnx, the name ModelStore looks for

DEST_DIR="${1:-${HV_DATA_DIR:-/var/lib/hallvision}/models}"
mkdir -p "$DEST_DIR"
TARGET="$DEST_DIR/$MODEL_FILE"

sha256() {
  if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1" | cut -d' ' -f1
  else shasum -a 256 "$1" | cut -d' ' -f1; fi
}

if [[ -f "$TARGET" && "$(sha256 "$TARGET")" == "$MODEL_SHA256" ]]; then
  echo "model already present: $TARGET"
  exit 0
fi

echo "downloading $MODEL_URL"
curl -fL --retry 3 -o "$TARGET.part" "$MODEL_URL"
ACTUAL="$(sha256 "$TARGET.part")"
if [[ "$ACTUAL" != "$MODEL_SHA256" ]]; then
  rm -f "$TARGET.part"
  echo "sha256 mismatch: expected $MODEL_SHA256, got $ACTUAL" >&2
  exit 1
fi
mv "$TARGET.part" "$TARGET"
echo "ok: $TARGET (sha256 $MODEL_SHA256)"
