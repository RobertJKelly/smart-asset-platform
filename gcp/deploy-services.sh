#!/usr/bin/env bash
# =============================================================================
# Deploy both Cloud Run services from images already in Artifact Registry.
# Used by GitHub Actions (on every merge to main) and by deploy-manual.sh.
#   ./gcp/deploy-services.sh <image-tag>
# Configuration is plain env vars; the only sensitive values (DB password,
# APP_SECRET) are mounted from Secret Manager at runtime via --set-secrets.
# =============================================================================
set -euo pipefail
cd "$(dirname "$0")"
source ./config.sh
TAG="${1:?usage: deploy-services.sh <image-tag>}"

CONN="$(sql_conn)"
WORKER_URL="$(run_url "$WORKER_SERVICE")"
GEMINI_MODEL="${GEMINI_MODEL:-gemini-3.5-flash}"

log "Deploying $WORKER_SERVICE (private; invoked only by Pub/Sub push + app-processor)"
gcloud run deploy "$WORKER_SERVICE" \
  --image="${IMAGE_BASE}/ai-worker:${TAG}" \
  --region="$REGION" \
  --service-account="$WORKER_SA" \
  --no-allow-unauthenticated \
  --ingress=all \
  --add-cloudsql-instances="$CONN" \
  --set-env-vars="ENV_MODE=gcp,AI_PROVIDER=vertex,GCP_PROJECT=${PROJECT_ID},GEMINI_MODEL=${GEMINI_MODEL},GEMINI_LOCATION=global,EMBED_LOCATION=${REGION},TEXT_EMBED_MODEL=text-embedding-005,MM_EMBED_MODEL=multimodalembedding@001,DB_HOST=/cloudsql/${CONN},DB_NAME=${DB_NAME},DB_USER=${DB_USER},MAX_ATTEMPTS=5,LOG_LEVEL=INFO" \
  --set-secrets="DB_PASSWORD=db-password:latest" \
  --cpu=1 --memory=1Gi --concurrency=4 --timeout=300 \
  --min-instances=0 --max-instances=5 \
  --quiet

log "Granting run.invoker on $WORKER_SERVICE to the push SA and app SA only"
for sa in "$PUSH_SA" "$APP_SA"; do
  gcloud run services add-iam-policy-binding "$WORKER_SERVICE" --region="$REGION" \
    --member="serviceAccount:${sa}" --role=roles/run.invoker --quiet >/dev/null
done

log "Deploying $APP_SERVICE (public dashboard)"
gcloud run deploy "$APP_SERVICE" \
  --image="${IMAGE_BASE}/app-processor:${TAG}" \
  --region="$REGION" \
  --service-account="$APP_SA" \
  --allow-unauthenticated \
  --add-cloudsql-instances="$CONN" \
  --set-env-vars="ENV_MODE=gcp,GCP_PROJECT=${PROJECT_ID},GCS_BUCKET=${BUCKET},PUBSUB_TOPIC=${TOPIC},WORKER_URL=${WORKER_URL},DB_HOST=/cloudsql/${CONN},DB_NAME=${DB_NAME},DB_USER=${DB_USER},TRUSTED_PROXY_HOPS=1,RATE_LIMIT_UPLOADS=10,RATE_LIMIT_SEARCH=30,GLOBAL_DAILY_UPLOAD_CAP=200,GLOBAL_DAILY_SEARCH_CAP=1000" \
  --set-secrets="DB_PASSWORD=db-password:latest,APP_SECRET=app-secret:latest" \
  --cpu=1 --memory=512Mi --concurrency=40 --timeout=120 \
  --min-instances=0 --max-instances=5 \
  --quiet

URL="$(gcloud run services describe "$APP_SERVICE" --region="$REGION" --format='value(status.url)')"
log "Live: $URL"
echo "$URL" > "${GITHUB_WORKSPACE:-..}/.deployed-url" 2>/dev/null || true
