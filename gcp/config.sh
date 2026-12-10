#!/usr/bin/env bash
# Shared settings for setup.sh / deploy-manual.sh / teardown.sh.
# Override any of these by exporting them before running a script, e.g.
#   PROJECT_ID=my-project GITHUB_REPO=myuser/smart-asset-platform ./gcp/setup.sh

: "${PROJECT_ID:?Set PROJECT_ID (your GCP project id)}"
REGION="${REGION:-us-central1}"
GITHUB_REPO="${GITHUB_REPO:-}"                    # owner/repo, enables keyless GitHub Actions deploys

AR_REPO="${AR_REPO:-smart-asset}"
BUCKET="${BUCKET:-${PROJECT_ID}-smart-assets}"
TOPIC="${TOPIC:-asset-uploads}"
DLQ_TOPIC="${DLQ_TOPIC:-asset-uploads-dlq}"
PUSH_SUB="${PUSH_SUB:-asset-uploads-push}"
SQL_INSTANCE="${SQL_INSTANCE:-smart-asset-db}"
DB_NAME="${DB_NAME:-assets}"
DB_USER="${DB_USER:-assets}"
WORKER_SERVICE="${WORKER_SERVICE:-ai-worker}"
APP_SERVICE="${APP_SERVICE:-app-processor}"

# One identity per job (least privilege). asset-pipeline-sa is the name the
# course troubleshooting guide expects for the worker.
WORKER_SA_NAME="asset-pipeline-sa"
APP_SA_NAME="app-processor-sa"
PUSH_SA_NAME="pubsub-invoker-sa"
DEPLOY_SA_NAME="github-deployer-sa"

WORKER_SA="${WORKER_SA_NAME}@${PROJECT_ID}.iam.gserviceaccount.com"
APP_SA="${APP_SA_NAME}@${PROJECT_ID}.iam.gserviceaccount.com"
PUSH_SA="${PUSH_SA_NAME}@${PROJECT_ID}.iam.gserviceaccount.com"
DEPLOY_SA="${DEPLOY_SA_NAME}@${PROJECT_ID}.iam.gserviceaccount.com"

AR_HOST="${REGION}-docker.pkg.dev"
IMAGE_BASE="${AR_HOST}/${PROJECT_ID}/${AR_REPO}"

project_number() { gcloud projects describe "$PROJECT_ID" --format='value(projectNumber)'; }
# Cloud Run deterministic URL: https://SERVICE-PROJECT_NUMBER.REGION.run.app
run_url() { echo "https://${1}-$(project_number).${REGION}.run.app"; }
sql_conn() { echo "${PROJECT_ID}:${REGION}:${SQL_INSTANCE}"; }

# Google service agents (GCS, Pub/Sub) are created lazily and can take a
# minute or two to propagate; retry IAM bindings that reference them.
retry() {
  local n
  for n in 1 2 3 4 5 6 7 8; do
    "$@" >/dev/null 2>&1 && return 0
    echo "  service agent not ready yet, retrying in 15s ($n/8)..."
    sleep 15
  done
  "$@"   # final attempt shows the real error
}

log() { printf '\n\033[1;33m==> %s\033[0m\n' "$*"; }
