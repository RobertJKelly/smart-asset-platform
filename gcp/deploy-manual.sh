#!/usr/bin/env bash
# =============================================================================
# Fallback: build + push + deploy from your laptop (if GitHub Actions isn't set
# up yet). Builds linux/amd64 images, which Cloud Run requires - important on
# Apple Silicon Macs, whose default arm64 images would fail to start.
#   export PROJECT_ID=your-project-id
#   ./gcp/deploy-manual.sh
# =============================================================================
set -euo pipefail
cd "$(dirname "$0")"
source ./config.sh
TAG="manual-$(date +%Y%m%d-%H%M%S)"

gcloud auth configure-docker "$AR_HOST" --quiet
cd ..
log "Building + pushing ai-worker:$TAG"
docker buildx build --platform=linux/amd64 -f ai-worker/Dockerfile -t "${IMAGE_BASE}/ai-worker:${TAG}" --push .
log "Building + pushing app-processor:$TAG"
docker buildx build --platform=linux/amd64 -t "${IMAGE_BASE}/app-processor:${TAG}" --push ./app-processor

./gcp/deploy-services.sh "$TAG"
