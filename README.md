# Smart Asset Platform × FitVault

**CIS 3100 Final Project: Multimodal "Smart Asset" Management Platform**

Upload an image, PDF or audio file and it gets processed asynchronously. Gemini on Vertex AI tags images, summarizes PDFs and transcribes audio. The validated JSON goes into Cloud SQL (PostgreSQL 16 + pgvector), and every asset gets a 768-d text vector and a 1408-d multimodal vector. That lets you search by meaning, or upload a photo to find related documents and images.

**Extra credit: FitVault.** A set of commercial services for gyms and coaches built on the same pipeline: FormCheck AI, Program Digest, Equipment Audit and Coach Voice Notes. Each has its own pricing tier and usage metering. See [FitVault](#extra-credit-fitvault).

| | |
|---|---|
| **Live instance (GCP)** | https://app-processor-529607110454.us-central1.run.app |
| **AI chat log** | [(https://claude.ai/share/70ab8c72-077c-4796-8d95-1fcb7182fb18) |

---

## Architecture

```mermaid
flowchart LR
    U[Browser] -->|upload / search| APP["app-processor<br/>Cloud Run<br/>Nginx + PHP-FPM"]
    APP -->|1. INSERT status=uploading| SQL[("Cloud SQL<br/>Postgres 16 + pgvector<br/>HNSW indexes")]
    APP -->|2. write object| GCS[("Cloud Storage<br/>gs://…/uploads/&lt;id&gt;/file")]
    APP -->|3. UPDATE status=queued<br/>return 202 immediately| U
    GCS -->|OBJECT_FINALIZE notification| PS[["Pub/Sub topic<br/>asset-uploads"]]
    PS -->|push + OIDC token| W["ai-worker<br/>Cloud Run (private)<br/>Python / Distroless"]
    PS -.->|after 10 failed deliveries| DLQ[[dead-letter topic]]
    W -->|Gemini 3.5 Flash<br/>text-embedding-005<br/>multimodalembedding@001| V((Vertex AI))
    W -->|validated JSON + vectors<br/>status=completed| SQL
    APP -->|search query → embed| W
```

**Locally**, `ENV_MODE=local` swaps GCS for a shared Docker volume and swaps Pub/Sub for a Postgres-backed queue (atomic conditional `UPDATE … WHERE status IN (…)` claims). The app code path stays the same.

### Asset lifecycle (shown live on the dashboard)

```
uploading → queued → processing → completed
                         │
                         ├─→ retrying  (429 / 5xx / bad AI JSON) ──→ processing … (exponential backoff)
                         ├─→ failed    (after MAX_ATTEMPTS, or permanent error)  [Reprocess button]
                         └─→ unsupported (bytes don't match declared type)
```

Every transition is written to `asset_events` by a DB trigger, and the asset page shows it as a timeline.

---

## Rubric map: where each point is earned

| Rubric item | Pts | Where / how |
|---|---|---|
| **Multi-stage builds** | 10 | `ai-worker/Dockerfile`: builder → **test stage (pytest must pass)** → `gcr.io/distroless/python3-debian12:nonroot`. `app-processor/Dockerfile`: ext-builder (compiles `pdo_pgsql`) → **lint stage (`php -l` must pass)** → clean Alpine runtime with no compilers. |
| **Secure non-root execution** | 5 | Both images `USER 65532:65532`. Nginx listens on 8080 with its temp/pid files in `/tmp`, and php-fpm has no `user` directive. Compose adds `read_only: true`, `cap_drop: [ALL]` and `no-new-privileges`. CI asserts the image user. |
| **Local orchestration (docker-compose)** | 10 | `docker-compose.yml`: `postgres-db` (pgvector) + `ai-worker` + `app-processor`, health-checked `depends_on`, named bridge network, shared volume with `:delegated` / `:cached`, `shm_size: 2gb`. |
| **Zero synchronous blocking** | 10 | `Uploads::handle()` records, stores and enqueues, then returns **202**. It never calls the AI. In the cloud, the GCS write itself is the event. The only app→worker call is on the read path (search). |
| **Managed serverless on Cloud Run** | 10 | Two Cloud Run services that scale to zero (`gcp/deploy-services.sh`). Cloud SQL is reached through the built-in `/cloudsql` socket. |
| **Async brokerage via Pub/Sub** | 5 | GCS `OBJECT_FINALIZE` → topic → **push subscription with OIDC auth** → `/pubsub/push`. 2xx acks the message; 429/503 makes Pub/Sub redeliver with exponential backoff (10 s–600 s). After 10 failed deliveries the message goes to the dead-letter topic. Duplicate deliveries are idempotent because of atomic claims. |
| **Native Vertex AI SDK** | 10 | `ai-worker/worker/ai.py`: `genai.Client(vertexai=True)` from the Google Gen AI SDK, which is Google's official replacement for the `vertexai.generative_models` module that was **removed on 2026-06-24**. Uses structured JSON output with a response schema, text embeddings, and multimodal embeddings via the Vertex prediction endpoint. |
| **Graceful state/schema management → Cloud SQL** | 10 | `worker/schemas.py`: a Pydantic schema for every (service, media type). Gemini output is fence-stripped, parsed and **validated before any write**. A bad payload triggers one re-ask, then a retry, then `failed` with the validation error. Normalized columns (`title`, `summary`, `tags`) plus the full `ai_result JSONB` and `schema_version`. |
| **Zero hardcoded secrets + IAM governance** | 10 | Secrets are generated by `gcp/setup.sh` straight into **Secret Manager** and mounted with `--set-secrets`. Nothing goes to disk or git (`.gitignore`, gitleaks in CI). There are **four service accounts**, each with only what it needs (table below). CI uses **Workload Identity Federation**, so no JSON keys exist. |
| **CI/CD on main merges** | 5 | `.github/workflows/pipeline.yml`: on PR it runs tests + lint + secret scan (gitleaks) + image builds + **vulnerability scan (Trivy, blocks fixable CRITICAL)**. On push/merge to `main` it pushes images to Artifact Registry, deploys both services and smoke-tests them. |
| **Resilience: unsupported types / rate limits** | 10 | Extension allowlist **and** magic-byte sniffing (PHP `finfo`, then the worker re-sniffs the bytes). Per-service media rules, size limits at nginx, PHP and the app, Vertex 429/5xx → backoff + queue-level retry, per-client upload and search rate limits stored in Postgres, **global daily caps** that hold even against IP rotation, and a keyword-search fallback when the AI is unavailable. |
| **Frontend dashboard of asset states** | 5 | `/`: status counters, a live-polling table (adaptive interval), per-asset lifecycle timeline, error messages and a Reprocess button. |
| **Advanced: pgvector, HNSW, cross-modal** | — | `db/init.sql`: `vector(768)` + `vector(1408)` with **HNSW** (`m=16, ef_construction=64`, cosine). `/search.php`: a text query searches both spaces. An image query is embedded from its pixels into the shared 1408-d space and matched against images, PDFs and audio. |
| **Extra credit: FitVault** | 20 | `service_catalog` table, 4 specialized services with their own prompts and schemas, the `/services.php` storefront with pricing, usage meters and an estimated bill. |

### IAM: least privilege

| Service account | Used by | Granted |
|---|---|---|
| `asset-pipeline-sa` | ai-worker | `aiplatform.user`, `cloudsql.client`, `storage.objectViewer` **on the bucket only**, `secretAccessor` on `db-password` only |
| `app-processor-sa` | app-processor | `cloudsql.client`, `storage.objectCreator` + `objectViewer` **on the bucket only** (no delete), `secretAccessor` on its 2 secrets, `pubsub.publisher` **on one topic**, `run.invoker` **on ai-worker only** |
| `pubsub-invoker-sa` | Pub/Sub push | `run.invoker` on ai-worker only |
| `github-deployer-sa` | GitHub Actions (via WIF, main branch of one repo only) | `run.admin`, `artifactregistry.writer` on one repo, `serviceAccountUser` on the 2 runtime SAs |

---

## Repository layout

```
.
├── docker-compose.yml          # local orchestration
├── .env.example                # copy to .env (git-ignored)
├── db/init.sql                 # schema: pgvector, HNSW, catalog, events, triggers (idempotent)
├── app-processor/              # Nginx + PHP 8.3 (no framework, no third-party packages)
│   ├── Dockerfile              # 3-stage, non-root
│   ├── docker/                 # nginx.conf, php-fpm.conf, php.ini, entrypoint.sh
│   ├── src/                    # Config, Db, Storage (local|GCS), GoogleAuth, Uploads, Assets, …
│   └── public/                 # index, upload, asset, search, services, media, api/
├── ai-worker/                  # Python 3.11 + Flask + gunicorn
│   ├── Dockerfile              # 3-stage → distroless nonroot
│   ├── worker/                 # app (push endpoint), processor (state machine), ai, schemas, prompts, poller
│   └── tests/                  # 18 tests: sniffing, schemas, retries, idempotency, traversal
├── gcp/                        # setup.sh, deploy-services.sh, deploy-manual.sh, teardown.sh
└── .github/workflows/pipeline.yml
```

---

## Run locally (Phase 1–2)

Requirements: Docker Desktop (or Docker Engine + Compose v2).

```bash
cp .env.example .env
# edit .env: set DB_PASSWORD and APP_SECRET  (openssl rand -hex 32)
docker compose up --build
# open http://localhost:8080
```

By default, `AI_PROVIDER=mock` runs the whole pipeline offline with deterministic fake analysis and hash-based embeddings, so you can test states, retries and search without a cloud account. A few things to try:

- Upload a JPG/PNG/PDF/MP3. The dashboard goes from queued to processing to completed on its own.
- Rename a text file to `photo.png` and upload it. It's **rejected (415)** because its content doesn't match the extension.
- Upload any image named `ratelimit-test.png`. The mock simulates a Vertex **429**, and you can watch it go to `retrying` with backoff and finally `failed`.
- Pick **FormCheck AI** and upload a PDF. You get a 415, because that service only accepts images.

**Local mode with real Vertex AI:** create a key for `asset-pipeline-sa` (local testing only, never commit it), save it as `./secrets/sa-key.json`, uncomment the volume line in `docker-compose.yml`, and set `AI_PROVIDER=vertex`, `GCP_PROJECT=…` and `GOOGLE_APPLICATION_CREDENTIALS=/secrets/sa-key.json` in `.env`.

Run the tests without Docker: `cd ai-worker && pip install -r requirements.txt pytest && python -m pytest -q`. Set `TEST_DB_PASSWORD` (plus `TEST_DB_HOST` etc.) to also run the Postgres integration tests.

---

## Deploy to Google Cloud (from zero)

1. **Project + billing.** Create a project at console.cloud.google.com and link billing (the free trial credits work). Install the gcloud CLI, then:
   ```bash
   gcloud auth login
   export PROJECT_ID=your-project-id
   export GITHUB_REPO=your-github-user/smart-asset-platform
   ```
2. **Infrastructure.** This is idempotent. It takes about 10–15 minutes, mostly waiting on Cloud SQL.
   ```bash
   ./gcp/setup.sh
   ```
   It prints four values at the end.
3. **GitHub.** Push this repo to GitHub. Under *Settings → Secrets and variables → Actions → **Variables***, add `GCP_PROJECT_ID`, `GCP_REGION`, `GCP_WIF_PROVIDER` and `GCP_DEPLOY_SA` from step 2. These are not secrets.
4. **Deploy.** Push or merge to `main`. The `pipeline` workflow tests, builds, pushes and deploys. The Actions log ends with the live URL.
   *No GitHub yet?* Run `./gcp/deploy-manual.sh` instead. It needs Docker locally and builds `linux/amd64` images, which matters on Apple Silicon.
5. **Verify** with the commands below.
   ```bash
   gcloud run services list --region us-central1
   gcloud logging read 'resource.labels.service_name="ai-worker"' --limit 20 --format='value(jsonPayload.message)'
   gcloud pubsub subscriptions describe asset-uploads-push --format='value(pushConfig.pushEndpoint)'
   ```

**Cost control:** Cloud Run and Pub/Sub cost almost nothing at this scale. **Cloud SQL (`db-f1-micro`) bills about $10/month whether or not you use it**, and Gemini calls cost fractions of a cent each. Set a budget alert (*Billing → Budgets & alerts*) and run `./gcp/teardown.sh` after grading.

---

## Extra credit: FitVault

FitVault turns the generic asset pipeline into **paid services for gyms and personal trainers**:

| Service | Tier / price | Input | Output (schema-validated JSON) |
|---|---|---|---|
| **Smart Asset Core** | Starter · Free (50/mo) | image, PDF, audio | tags, summary, transcript, semantic + cross-modal search |
| **FormCheck AI** | Pro · $29/mo (300) | photo of a lift | exercise, form score 1–10, injury-risk level, visible issues, 3 coaching cues |
| **Program Digest** | Pro · $19/mo (200) | training-plan PDF | goal, level, days/week, weeks, day-by-day exercises with sets × reps |
| **Equipment Audit** | Studio · $49/mo (500) | photo of a machine | equipment type, condition, hazards, **P1–P4 maintenance ticket** |
| **Coach Voice Notes** | Pro · $19/mo (200) | voice memo | transcript, client-ready summary, action items, next-session focus |

**How it's built.** Each service is a row in `service_catalog` (accepted media, tier, price, included units, overage). It has a prompt in `worker/prompts.py` and a Pydantic schema in `worker/schemas.py`. The app enforces which media each service accepts, the asset page renders a service-specific view (score cards, schedule table, maintenance ticket), and `/services.php` meters usage per month and estimates the bill. Adding a product takes a catalog row, a prompt and a schema, with no new infrastructure.

**Guardrails.** Each service checks that the input is relevant (`is_exercise_photo`, `is_training_program`, `is_gym_equipment`). Form feedback is framed as educational, not medical. Coach summaries avoid medical claims.

**Roadmap to a real product:** multi-tenant accounts with Stripe metered billing, short-video form checks (Gemini accepts video), member mobile upload, and downtime reporting for equipment tickets.

---

## Security notes

- **Input:** extension allowlist + magic bytes at upload, re-sniffed in the worker. Filenames are sanitized, and object paths are server-generated (`uploads/<uuid>/…`). The worker refuses paths outside the uploads root.
- **Web:** strict CSP (no inline script), stateless HMAC-signed double-submit CSRF (works across instances), `X-Frame-Options: DENY`, and media served with a `sandbox` CSP.
- **Privacy:** raw client IPs are never stored. Only an HMAC (keyed by `APP_SECRET`) is used for rate limiting.
- **Runtime:** non-root, distroless worker, read-only root filesystem locally, dangerous PHP functions disabled, `allow_url_fopen=Off`.
- **Cloud:** the worker is private (IAM-authenticated). The bucket has public access prevention, and the app SA can create objects but not overwrite them (`ifGenerationMatch=0`) or delete them.

## Known risks and accepted limitations

I reviewed the app for abuse and privacy risks before submitting it. The app has no user accounts by design. The assignment asks for a public URL and does not require authentication, so I chose to keep the demo open and to limit the damage an open app can do. Each risk below explains what I did about it and what risk remains.

**Anyone can upload or search without an account.** An attacker could script requests to burn through the Vertex AI budget. A global daily cap now stops AI work after 200 uploads and 1,000 searches per UTC day, and it holds no matter how many IP addresses the attacker rotates through. Per client rate limits and the 20 MB file limit add friction on top of that. Cloud Run cannot scale past five instances per service, and a billing budget alert emails me if spending climbs. One person can still use up the daily allowance and lock other visitors out until midnight UTC. I accept that trade because it caps the worst case cost.

**Every visitor can see every asset.** The dashboard and search return all assets to anyone who opens the site. The JSON API at `/api/assets.php` does the same. Nothing ties an upload to the person who sent it, so the app cannot separate one visitor's files from another's. A banner on every page warns visitors not to upload personal files. I only upload demo content, and I will delete everything with `gcp/teardown.sh` after grading.

**Asset IDs do not act as credentials.** Asset IDs are random UUIDs, which makes them impossible to guess. The dashboard lists them anyway, so they give no access control. A private link scheme would only help after per user listing exists.

**The database user has more power than the app needs.** Both services connect as the `assets` user, which belongs to the `cloudsqlsuperuser` role. The worker needs that level once to install the pgvector extension. The website never does. If someone found a SQL injection flaw, they could drop tables. Every query uses bound parameters, which keeps that risk low. The proper fix splits the account in two. A migration user would own the schema, and the app would get a limited user with `SELECT`, `INSERT` and `UPDATE` rights only. I left this for after the deadline because it changes how both services connect, and a broken deploy would cost more than the risk it removes.

**The CI deployer can change who may call a service.** `github-deployer-sa` holds `roles/run.admin`, which includes editing Cloud Run IAM policies. If an attacker took over the pipeline, they could make the private worker public. Workload Identity Federation limits who can act as this account to pushes on the `main` branch of this one repository. A tighter design would give the deployer `roles/run.developer` and set the invoker bindings once from `setup.sh`.

**Builds depend on tags that can move.** The Dockerfiles use base image tags such as `php:8.3-fpm-alpine`, and the workflow uses GitHub Actions by version tag. Somebody with control of an upstream project can repoint a tag, which happened to Trivy in March 2026. The pipeline scans every image with Trivy and blocks fixable critical vulnerabilities, and it runs the scanner without a third party action or access to the Docker socket. A production pipeline would pin every image by digest and every action by commit SHA.

**The vulnerability scan cannot see everything.** On Dec 10 the scan found no high or critical vulnerabilities in either image. The distroless worker came back clean across its Debian layer and all of its Python packages. The app image result is weaker than it looks. Trivy warned that it has no end of life data for Alpine 3.25 yet, so its advisory coverage for that release may be thin. Trivy also checked only the 44 Alpine packages. The official PHP image compiles PHP from source, so the scan never checked the PHP runtime itself. Every push rebuilds the image on the newest PHP 8.3 patch release, which is how PHP security fixes arrive. A stronger setup would add a second scanner and track the PHP version explicitly.

**What a production version needs.**
1. User accounts with server side sessions, plus an `owner_id` column on every asset.
2. An ownership check in every query, so listing, search, preview and reprocessing only return the caller's own assets.
3. Short lived signed URLs for media instead of streaming any asset by ID.
4. Per account quotas tied to the FitVault billing tiers in place of the global cap.

## Troubleshooting

| Symptom | Fix |
|---|---|
| `relation "assets" does not exist` | The worker applies `db/init.sql` on boot. Locally, a stale volume can still win: `docker compose down -v`. |
| Push subscription shows 401/403 | `pubsub-invoker-sa` needs `run.invoker` on ai-worker. Rerun `gcp/deploy-services.sh <tag>`. |
| `403 Permission denied` from Vertex | Check that `asset-pipeline-sa` is attached to ai-worker and has `aiplatform.user`. |
| Asset stuck in `queued` (cloud) | Check `gcloud pubsub subscriptions describe asset-uploads-push` and the ai-worker logs. Messages that fail repeatedly land in `asset-uploads-dlq-sub`. |
| Image builds fine but Cloud Run won't start (Mac) | Build with `--platform linux/amd64` (`deploy-manual.sh` already does). |
| `404 model not found` | Check the model IDs in `deploy-services.sh` against Vertex's current list. `gemini-2.5-*` was retired 2026-10-20. |

## AI usage

Built with Claude as allowed by the course. The full, unedited chat log is linked at the top of this file.
