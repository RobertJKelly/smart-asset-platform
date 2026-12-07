#!/usr/bin/env bash
# Delete the billable resources after grading (Cloud SQL is the main cost).
# Leaves service accounts / WIF / Artifact Registry (free or near-free).
set -euo pipefail
cd "$(dirname "$0")"
source ./config.sh
read -r -p "Delete Cloud Run services, Cloud SQL, bucket and Pub/Sub in ${PROJECT_ID}? [y/N] " ok
[[ "$ok" == "y" ]] || exit 1
gcloud run services delete "$APP_SERVICE" --region="$REGION" --quiet || true
gcloud run services delete "$WORKER_SERVICE" --region="$REGION" --quiet || true
gcloud pubsub subscriptions delete "$PUSH_SUB" --quiet || true
gcloud pubsub subscriptions delete "${DLQ_TOPIC}-sub" --quiet || true
gcloud pubsub topics delete "$TOPIC" "$DLQ_TOPIC" --quiet || true
gcloud sql instances delete "$SQL_INSTANCE" --quiet || true
gcloud storage rm --recursive "gs://$BUCKET" || true
echo "Teardown complete."
