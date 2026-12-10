#!/usr/bin/env bash
# =============================================================================
# One-time GCP infrastructure setup for the Smart Asset Platform.
# Safe to re-run: every step checks whether the resource already exists.
#
#   export PROJECT_ID=your-project-id
#   export GITHUB_REPO=your-github-user/smart-asset-platform   # optional (CI/CD)
#   ./gcp/setup.sh
#
# Creates: APIs, Artifact Registry, 4 least-privilege service accounts, a
# private GCS bucket with an OBJECT_FINALIZE -> Pub/Sub notification, a push
# subscription (OIDC-authenticated) with a dead-letter topic, Cloud SQL
# (Postgres 16 + pgvector), Secret Manager secrets, and Workload Identity
# Federation so GitHub Actions can deploy with NO service-account keys.
# =============================================================================
set -euo pipefail
cd "$(dirname "$0")"
source ./config.sh

gcloud config set project "$PROJECT_ID" >/dev/null
PROJECT_NUMBER="$(project_number)"
WORKER_URL="$(run_url "$WORKER_SERVICE")"

# -----------------------------------------------------------------------------
log "Enabling APIs (takes a minute the first time)"
gcloud services enable \
  run.googleapis.com artifactregistry.googleapis.com sqladmin.googleapis.com \
  pubsub.googleapis.com storage.googleapis.com aiplatform.googleapis.com \
  secretmanager.googleapis.com iam.googleapis.com iamcredentials.googleapis.com \
  sts.googleapis.com cloudresourcemanager.googleapis.com logging.googleapis.com

# -----------------------------------------------------------------------------
log "Artifact Registry repository: $AR_REPO"
gcloud artifacts repositories describe "$AR_REPO" --location="$REGION" >/dev/null 2>&1 ||
  gcloud artifacts repositories create "$AR_REPO" --repository-format=docker \
    --location="$REGION" --description="Smart Asset Platform images"

# -----------------------------------------------------------------------------
log "Service accounts (one identity per workload)"
for pair in \
  "$WORKER_SA_NAME|ai-worker runtime (Vertex AI, read bucket, Cloud SQL)" \
  "$APP_SA_NAME|app-processor runtime (write bucket, Cloud SQL, call worker)" \
  "$PUSH_SA_NAME|Pub/Sub push identity (invoke ai-worker only)" \
  "$DEPLOY_SA_NAME|GitHub Actions deployer (push images, deploy Cloud Run)"; do
  name="${pair%%|*}"; desc="${pair#*|}"
  gcloud iam service-accounts describe "${name}@${PROJECT_ID}.iam.gserviceaccount.com" >/dev/null 2>&1 ||
    gcloud iam service-accounts create "$name" --display-name="$desc"
done
sleep 5  # IAM eventual consistency

# -----------------------------------------------------------------------------
log "Cloud Storage bucket gs://$BUCKET (private, uniform access)"
gcloud storage buckets describe "gs://$BUCKET" >/dev/null 2>&1 ||
  gcloud storage buckets create "gs://$BUCKET" --location="$REGION" \
    --uniform-bucket-level-access --public-access-prevention

# -----------------------------------------------------------------------------
log "Pub/Sub topics + GCS -> Pub/Sub notification"
gcloud pubsub topics describe "$TOPIC" >/dev/null 2>&1 || gcloud pubsub topics create "$TOPIC"
gcloud pubsub topics describe "$DLQ_TOPIC" >/dev/null 2>&1 || gcloud pubsub topics create "$DLQ_TOPIC"
gcloud pubsub subscriptions describe "${DLQ_TOPIC}-sub" >/dev/null 2>&1 ||
  gcloud pubsub subscriptions create "${DLQ_TOPIC}-sub" --topic="$DLQ_TOPIC" --message-retention-duration=7d

# The Cloud Storage service agent is created lazily. `notifications create`
# provisions it and grants it pubsub.publisher on the topic, so create the
# notification FIRST, then confirm the binding (retrying while IAM propagates).
GCS_AGENT="$(gcloud storage service-agent --project="$PROJECT_ID")"
if ! gcloud storage buckets notifications list "gs://$BUCKET" --format=json 2>/dev/null | grep -q "topics/$TOPIC"; then
  retry gcloud storage buckets notifications create "gs://$BUCKET" --topic="$TOPIC" \
    --event-types=OBJECT_FINALIZE --object-prefix=uploads/ --payload-format=json
fi
# (notifications create grants the GCS agent pubsub.publisher itself)

# -----------------------------------------------------------------------------
log "Cloud SQL for PostgreSQL 16 (smallest shared-core tier - delete after grading!)"
if ! gcloud sql instances describe "$SQL_INSTANCE" >/dev/null 2>&1; then
  gcloud sql instances create "$SQL_INSTANCE" \
    --database-version=POSTGRES_16 --edition=ENTERPRISE --tier=db-f1-micro \
    --region="$REGION" --storage-size=10 --storage-type=SSD \
    --availability-type=zonal --no-backup
fi
gcloud sql databases describe "$DB_NAME" --instance="$SQL_INSTANCE" >/dev/null 2>&1 ||
  gcloud sql databases create "$DB_NAME" --instance="$SQL_INSTANCE"

# -----------------------------------------------------------------------------
log "Secrets in Secret Manager (generated here, never written to disk or git)"
create_secret() {
  local name="$1" value="$2"
  if ! gcloud secrets describe "$name" >/dev/null 2>&1; then
    printf '%s' "$value" | gcloud secrets create "$name" --replication-policy=automatic --data-file=-
    return 0
  fi
  return 1
}
DB_PASS="$(openssl rand -base64 32 | tr -dc 'A-Za-z0-9' | head -c 32)"
if create_secret db-password "$DB_PASS"; then
  if gcloud sql users list --instance="$SQL_INSTANCE" --format='value(name)' | grep -qx "$DB_USER"; then
    gcloud sql users set-password "$DB_USER" --instance="$SQL_INSTANCE" --password="$DB_PASS"
  else
    gcloud sql users create "$DB_USER" --instance="$SQL_INSTANCE" --password="$DB_PASS"
  fi
fi
unset DB_PASS
create_secret app-secret "$(openssl rand -hex 32)" || true

# -----------------------------------------------------------------------------
log "IAM: least-privilege bindings"
proj_bind() { gcloud projects add-iam-policy-binding "$PROJECT_ID" --member="serviceAccount:$1" --role="$2" --condition=None >/dev/null; }

# ai-worker: call Vertex AI, connect to Cloud SQL, READ the bucket, read DB secret
proj_bind "$WORKER_SA" roles/aiplatform.user
proj_bind "$WORKER_SA" roles/cloudsql.client
gcloud storage buckets add-iam-policy-binding "gs://$BUCKET" --member="serviceAccount:$WORKER_SA" --role=roles/storage.objectViewer >/dev/null
gcloud secrets add-iam-policy-binding db-password --member="serviceAccount:$WORKER_SA" --role=roles/secretmanager.secretAccessor >/dev/null

# app-processor: CREATE + READ objects (no delete/overwrite), Cloud SQL, both secrets,
# publish reprocess messages to the topic only.
proj_bind "$APP_SA" roles/cloudsql.client
gcloud storage buckets add-iam-policy-binding "gs://$BUCKET" --member="serviceAccount:$APP_SA" --role=roles/storage.objectCreator >/dev/null
gcloud storage buckets add-iam-policy-binding "gs://$BUCKET" --member="serviceAccount:$APP_SA" --role=roles/storage.objectViewer >/dev/null
for s in db-password app-secret; do
  gcloud secrets add-iam-policy-binding "$s" --member="serviceAccount:$APP_SA" --role=roles/secretmanager.secretAccessor >/dev/null
done
gcloud pubsub topics add-iam-policy-binding "$TOPIC" --member="serviceAccount:$APP_SA" --role=roles/pubsub.publisher >/dev/null

# Pub/Sub service agent: mint OIDC tokens as the push SA; run the dead-letter flow.
PUBSUB_AGENT="service-${PROJECT_NUMBER}@gcp-sa-pubsub.iam.gserviceaccount.com"
retry gcloud iam service-accounts add-iam-policy-binding "$PUSH_SA" \
  --member="serviceAccount:${PUBSUB_AGENT}" --role=roles/iam.serviceAccountTokenCreator
retry gcloud pubsub topics add-iam-policy-binding "$DLQ_TOPIC" \
  --member="serviceAccount:${PUBSUB_AGENT}" --role=roles/pubsub.publisher

# Deployer (GitHub Actions): push images, deploy services, act as the runtime SAs.
proj_bind "$DEPLOY_SA" roles/run.admin
gcloud artifacts repositories add-iam-policy-binding "$AR_REPO" --location="$REGION" \
  --member="serviceAccount:$DEPLOY_SA" --role=roles/artifactregistry.writer >/dev/null
for sa in "$WORKER_SA" "$APP_SA"; do
  gcloud iam service-accounts add-iam-policy-binding "$sa" \
    --member="serviceAccount:$DEPLOY_SA" --role=roles/iam.serviceAccountUser >/dev/null
done

# -----------------------------------------------------------------------------
log "Push subscription -> $WORKER_URL/pubsub/push (OIDC as $PUSH_SA_NAME)"
# The worker URL is deterministic, so this can be wired before the first deploy;
# until the service exists, Pub/Sub simply retries.
if ! gcloud pubsub subscriptions describe "$PUSH_SUB" >/dev/null 2>&1; then
  gcloud pubsub subscriptions create "$PUSH_SUB" --topic="$TOPIC" \
    --push-endpoint="${WORKER_URL}/pubsub/push" \
    --push-auth-service-account="$PUSH_SA" \
    --push-auth-token-audience="$WORKER_URL" \
    --ack-deadline=300 \
    --min-retry-delay=10s --max-retry-delay=600s \
    --dead-letter-topic="$DLQ_TOPIC" --max-delivery-attempts=10
fi
retry gcloud pubsub subscriptions add-iam-policy-binding "$PUSH_SUB" \
  --member="serviceAccount:${PUBSUB_AGENT}" --role=roles/pubsub.subscriber

# -----------------------------------------------------------------------------
if [[ -n "$GITHUB_REPO" ]]; then
  log "Workload Identity Federation for GitHub repo $GITHUB_REPO (keyless CI/CD)"
  gcloud iam workload-identity-pools describe github-pool --location=global >/dev/null 2>&1 ||
    gcloud iam workload-identity-pools create github-pool --location=global --display-name="GitHub Actions"
  gcloud iam workload-identity-pools providers describe github-provider \
    --workload-identity-pool=github-pool --location=global >/dev/null 2>&1 ||
    gcloud iam workload-identity-pools providers create-oidc github-provider \
      --workload-identity-pool=github-pool --location=global \
      --issuer-uri="https://token.actions.githubusercontent.com" \
      --attribute-mapping="google.subject=assertion.sub,attribute.repository=assertion.repository,attribute.ref=assertion.ref" \
      --attribute-condition="assertion.repository=='${GITHUB_REPO}' && assertion.ref=='refs/heads/main'"
  gcloud iam service-accounts add-iam-policy-binding "$DEPLOY_SA" \
    --role=roles/iam.workloadIdentityUser \
    --member="principalSet://iam.googleapis.com/projects/${PROJECT_NUMBER}/locations/global/workloadIdentityPools/github-pool/attribute.repository/${GITHUB_REPO}" >/dev/null
  WIF_PROVIDER="projects/${PROJECT_NUMBER}/locations/global/workloadIdentityPools/github-pool/providers/github-provider"
fi

# -----------------------------------------------------------------------------
log "Done. Add these as GitHub repository VARIABLES (Settings > Secrets and variables > Actions > Variables):"
cat <<EOF
  GCP_PROJECT_ID     = $PROJECT_ID
  GCP_REGION         = $REGION
  GCP_WIF_PROVIDER   = ${WIF_PROVIDER:-<re-run with GITHUB_REPO set>}
  GCP_DEPLOY_SA      = $DEPLOY_SA
  (none of these are secrets - there are no keys to store)

Expected service URLs after the first deploy:
  app-processor : $(run_url "$APP_SERVICE")
  ai-worker     : $WORKER_URL   (private)
EOF
