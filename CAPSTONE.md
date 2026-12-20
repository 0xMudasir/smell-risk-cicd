# CAPSTONE.md: End-to-End DevOps & Research Deployment Pipeline

> Read this together with `CLAUDE.md`. The `CLAUDE.md` Section 0 rules still apply (never invent numbers, log every
> decision in `docs/DECISIONS.md`, pin versions, Windows-friendly commands) **except stop-gating: for phases C0 to C8,
> Section 0 below (autonomous mode) replaces "STOP and wait for continue" and every "ask the owner" rule.**
> This file adds phases **C0 to C8** on top of P0 to P12.
> Owner: Mudasir Ali (232073, BSSE-F23-A, Air University).
> Claude Code runs with `--dangerously-skip-permissions`, so the guardrails in 0.3 are hard limits.

---

## 0. Autonomous mode

### 0.1 Do not stop between phases
1. Run C0 to C8 back to back. After each phase: run its checks, save its evidence, append a short summary to
   `docs/CAPSTONE_PROGRESS.md` (what was done, files, key outputs, a 3-line "why" for the viva), then **start the
   next phase immediately**. Never wait for "continue". Never ask for confirmation.
2. **Never ask the owner questions.** Where a decision is needed, take the default given in this file (or the safest
   reasonable option), log it in `docs/DECISIONS.md`, and keep going.
3. If the session is restarted or the context is compacted, read `docs/CAPSTONE_PROGRESS.md` first and resume from the
   first unfinished phase. Do not redo finished phases.
4. If a check fails, fix it and re-run (up to 3 attempts per problem). If still failing, log it under "Blocked" in
   `CAPSTONE_PROGRESS.md`, skip only what depends on it, and continue with everything else.

### 0.2 The only reason to interrupt the owner: a missing account or login
Before every step that needs an account, **check first** whether access already works:

| Account | Check | If it works |
|---|---|---|
| GitHub (push) | `git push --dry-run` on the phase branch | push without asking |
| GitHub CLI (PRs, runs, rulesets) | `gh auth status` | open PRs, watch checks, merge, set rulesets without asking |
| Docker | `docker info` | build and run without asking |
| AWS | `aws sts get-caller-identity` | provision EC2 per C6 without asking |
| EC2 SSH | key file exists at `~/.ssh/smell-risk-ec2.pem` and `ssh -o BatchMode=yes` connects | deploy without asking |
| Overleaf | (no CLI) | never blocks; listed in the final owner list |

- If access works: **do not mention it, do not ask, just continue.**
- If access is missing: first do every other piece of work that does not depend on it (other phases included). Only
  when nothing else can move, stop **once** with a single message that lists each missing account, why it is needed,
  and the exact command the owner runs in their own terminal (`gh auth login`, `aws configure`, `docker login ghcr.io`).
  Then resume automatically when the owner says it is done.
- **Never ask the owner to paste a password, token or key into the chat.** They log in through the tool's own command.
- Things only a human can do (screenshots, Overleaf upload, viewing the live site) never stop the run. Collect them in
  `docs/OWNER_ACTIONS.md` and show that list once, at the very end.

### 0.3 Hard guardrails (because permissions are skipped)
1. Work only inside this repo folder, plus `~/.ssh/smell-risk-ec2.pem` and Docker. Never delete, move or edit files
   outside the repo. No `rm -rf` on any path outside the repo.
2. Git: never `push --force` to `main`, never rewrite pushed history, never delete branches except merged phase branches
   and the C5 throwaway branch. Never touch other repositories.
3. Secrets: never commit or print `.env`, `*.pem`, `*.key`, tokens, AWS keys or the AWS account ID.
4. AWS: only the resources described in C6 (one key pair, one security group, at most **one** EC2 instance, optional
   one Elastic IP), all tagged `Project=smell-risk-capstone`. Never modify, stop or terminate anything without that
   tag. Never touch IAM, billing, other regions' resources, or other services.
5. No `sudo` commands that wait for a password; if a tool needs a system install, use its Docker image instead.
   User-scope installs (`pipx`, project-local `npm`, `composer` in Docker) are fine.
6. No paid upgrades, no new accounts, no sign-ups on any website.

### 0.4 Working rules
1. **One branch per phase** (names below), Conventional Commit messages. When GitHub access works: push, open a PR
   with `gh pr create`, wait for its checks (`gh pr checks --watch`), and merge with a **merge commit** (no squash),
   so branch history stays visible. Then `git switch main && git pull` before the next phase.
2. **Do not break what works.** The ML results, `backend/model/*`, the research pages and the existing tests must keep
   passing. Do not re-run or change the ML pipeline results. Do not restyle the UI (keep the current theme).
3. **Keep API response shapes backward compatible.** The Angular models in `frontend/src/app/core/models.ts` must keep
   compiling. New fields may be added; existing fields may not be renamed or removed.
4. **Evidence folder.** Every phase saves its proof (command outputs) under `docs/evidence/` as `.txt` files named
   `C<n>_<what>.txt`. Numbers in README, report and paper come only from `ml/artifacts/` or `docs/evidence/`.
5. **Tooling.** If PHP, Composer or Ansible are not installed, run them through Docker images (`php:8.4-cli`,
   `composer:2`) or WSL2 Ubuntu.
6. **Node.** Node 20 reached end-of-life in April 2026. In C4/C5 switch Docker images and CI to Node 22 LTS **only if**
   `npm ci && npx ng build` passes on it; record the result in `DECISIONS.md`.

---

## 1. Target architecture (after C6)

```
Browser ──HTTP:80──▶ ui (nginx: Angular build) ──/api/*──▶ api (PHP 8.4 + Apache) ──HTTP──▶ ml (Flask + gunicorn, XGBoost)
                                                             │
                                                             └── SQLite volume (prediction history)
```

| Service | Folder | Image | Port (container) | Exposed on host |
|---|---|---|---|---|
| `ml` | `backend/` (existing Flask API, now the internal ML service) | `ghcr.io/0xmudasir/smell-risk-ml` | 5000 | no (internal only) |
| `api` | `php-api/` (new, **mandatory PHP backend**) | `ghcr.io/0xmudasir/smell-risk-api` | 80 | `${API_PORT:-8000}` (local testing) |
| `ui` | `frontend/` (existing Angular) | `ghcr.io/0xmudasir/smell-risk-ui` | 80 | `${UI_PORT:-8080}` (80 on EC2) |

- The browser talks only to `ui`; nginx proxies `/api/*` to the PHP API (same origin, so no CORS needed in production).
- The PHP API is the public REST API. It validates input, calls the ML service, stores prediction history in SQLite,
  and handles CORS for local dev (`http://localhost:4200`) and GitHub Pages (`https://0xmudasir.github.io`).
- GitHub Pages stays as the static research site (HTTPS cannot call an HTTP EC2 API: mixed content). EC2 hosts the full
  live app. Record this in `DECISIONS.md`.
- GHCR image names must be **lowercase** (`0xmudasir`).

---

## 2. Phases

| Phase | Branch | Capstone step | Done when |
|---|---|---|---|
| C0 Audit | (none) | all | Gap table printed, tools and accounts checked, defaults recorded |
| C1 Repo hygiene + dataset | `chore/c1-repo-hygiene` | 3 | `.env.example`, public dataset, `.gitignore` updated, pipeline runs from public data |
| C2 PHP API | `feat/c2-php-api` | 2 | PHPUnit green, CORS checks pass, curl predict works through PHP |
| C3 Angular to PHP | `feat/c3-ui-php-gateway` | 2 | UI uses PHP API, history panel works, both builds pass |
| C4 Docker + Compose | `feat/c4-docker-compose` | 5 | `docker compose up -d --build` brings 3 healthy services; smoke test passes |
| C5 Decoupled CI + E2E | `ci/c5-decoupled-e2e` | 4 | 3 workflows green on the PR; Pages deploy chained to E2E |
| C6 Images + EC2 | `deploy/c6-ec2` | 6 | Images on GHCR; app live on EC2 public DNS; smoke test passes against it |
| C7 Ansible | `ops/c7-ansible` | 7 | Playbook installs + verifies packages; 2nd run `changed=0` |
| C8 Paper + final docs | `docs/c8-paper-devops` | 8 (+1) | Journal-format paper with DevOps section, PDF committed, evidence map, tag `v2.0.0` |

---

### C0: Audit and plan (no code changes)

1. Report local git state: `git status`, current branch, unpushed commits (`git log origin/main..HEAD --oneline`),
   local branches. If there are uncommitted or unpushed changes, commit them on branch `chore/c0-preserve-local-work`
   and push it (never discard anything). Do the 0.2 account checks now and record the results in
   `CAPSTONE_PROGRESS.md`.
2. Search the repo for anything capstone-related that may already exist (PHP files, `compose.yaml`, extra Dockerfiles,
   `ansible/`, `deploy/`, journal templates, `.env.example`). Print a gap table: capstone step 1 to 8, status
   (done / partial / missing), evidence path. Adjust the later phases to skip work already done.
3. Check tools and print versions: `docker`, `docker compose`, `node`, `npm`, `python`, `php`, `composer`,
   `gh auth status`, `wsl -l -v`, `latexmk`/`pdflatex`. Say which are missing and the Docker/WSL fallback for each.
4. Do not ask; use these defaults and record them in `docs/DECISIONS.md`:
   - Target journal: **Elsevier `elsarticle`** (e.g. *Information and Software Technology*). It ships with TeX Live
     and Overleaf.
   - Author: Mudasir Ali, Department of Software Engineering, Air University, Islamabad, Pakistan. Add co-authors only
     if they already appear in `docs/paper/paper.tex` or `Names.txt`.
   - EC2: `t3.small` (2 GB), Ubuntu 24.04 LTS, the region from `aws configure` (if none, `ap-south-1`).
5. Add one line at the top of `CLAUDE.md`: "Capstone phases C0 to C8 are in `CAPSTONE.md`." Commit it.

Phase done: update `docs/CAPSTONE_PROGRESS.md` and start the next phase immediately.

---

### C1: Repo hygiene, branching and dataset (capstone step 3)

**Branching**
- From now on, every phase uses its own branch (table above). Add a short "Branching and commits" section to
  `README.md`: branch naming (`feat/`, `ci/`, `chore/`, `deploy/`, `ops/`, `docs/`), Conventional Commits, PR into
  `main` with a merge commit, `main` protected by the Integration E2E check (owner enables protection in C5).
- Add `.github/pull_request_template.md` (what changed, why, how tested, evidence path).

**Environment template**
- Create root `.env.example` with every variable used by Compose and the PHP API, with safe defaults and a comment per
  line: `UI_PORT=8080`, `API_PORT=8000`, `ML_SERVICE_URL=http://ml:5000`, `CORS_ORIGINS=http://localhost:4200,https://0xmudasir.github.io`,
  `APP_ENV=development`, `LOG_LEVEL=info`, `HISTORY_DB_PATH=/data/history.sqlite`, `ML_TIMEOUT_SECONDS=5`,
  `GHCR_OWNER=0xmudasir`, `IMAGE_TAG=latest`.
- `.gitignore`: keep the current rules; add `*.pem`, `*.key`, `ansible/*.retry`, `php-api/vendor/`, `e2e/node_modules/`,
  `e2e/playwright-report/`, `e2e/test-results/`, and the exceptions `!.env.example` (already there) and
  `!docs/paper/paper.pdf`.

**Dataset in the repo**
- The raw CSV (618 MB) exceeds GitHub's 100 MB file limit and must stay gitignored. Publish a derived, smaller file:
  - Write `ml/src/make_public_dataset.py`: read `data/raw/multi-smell-dataset-v1_2.csv` **without** the `Code`
    column (the pipeline never uses it), keep identifiers, metrics and the 4 smell labels, write
    `data/public/smellycode_metrics.csv.gz`, and write `data/public/CHECKSUMS.sha256` (raw file hash + output hash).
  - First confirm the dataset licence allows redistribution and put the citation + licence in
    `data/public/README.md`. If redistribution is not clearly allowed, do not publish the file: commit only the script,
    checksums and the download link, and log the decision.
  - Hard limit: the output must be under 50 MB (`CLAUDE.md` rule 5). If it is larger, use the same fallback.
  - Add `data.source: raw | public` to `ml/config/pipeline.yaml`; `preprocess.py` reads whichever is set.
  - Prove equivalence: run `python -m ml.src.audit` and `python -m ml.src.preprocess` from the public file and compare
    row count, class ratio and per-project counts with the raw run. Save to `docs/evidence/C1_dataset_equivalence.txt`.
- Update `data/README.md` to explain raw vs public data and how to reproduce from each.

**Checks:** `git check-ignore` proves `.env`, `*.pem`, `data/raw/` are ignored; the public file is tracked;
existing `pytest backend/tests` still passes.

Phase done: update `docs/CAPSTONE_PROGRESS.md` and start the next phase immediately.

---

### C2: PHP backend API (capstone step 2, mandatory PHP)

**Stack:** PHP 8.4 (fall back to 8.3 if a dependency refuses), Slim 4 + `slim/psr7`, Guzzle 7 for the ML client,
PDO SQLite for history. Dev: PHPUnit (latest major compatible with the PHP version), PHP_CodeSniffer (PSR-12).
Pin versions in `composer.lock` and record them in `DECISIONS.md`.

**Structure**
```
php-api/
├─ composer.json, composer.lock, phpunit.xml.dist, phpcs.xml
├─ public/index.php                  # front controller only
├─ src/
│  ├─ AppFactory.php                 # builds the Slim app: middleware + routes (testable without a server)
│  ├─ Config.php                     # reads env vars from .env.example names, with defaults
│  ├─ Middleware/CorsMiddleware.php, RequestIdMiddleware.php, JsonErrorMiddleware.php
│  ├─ Controller/HealthController.php, ModelController.php, PredictController.php, HistoryController.php
│  └─ Service/MlClient.php (interface), HttpMlClient.php, InputValidator.php, SchemaCache.php, HistoryRepository.php
├─ tests/                            # PHPUnit, uses a FakeMlClient, SQLite :memory:
└─ api.http                          # VS Code REST Client examples for every endpoint
```

**Endpoints** (public contract; same shapes as the Flask API so Angular keeps working)

| Method | Path | Behaviour |
|---|---|---|
| GET | `/api/health` | `{status, model_loaded, version, api:{service:"php-api", version, php}, ml:{status, model_loaded, version}, db:"ok"}`. 200 if ML is reachable, else 503 with `status:"degraded"` and `model_loaded:false`. |
| GET | `/api/model-info` | Proxy to ML `/api/model-info`. |
| GET | `/api/schema` | Proxy to ML `/api/schema`, cached in `SchemaCache` (file next to the DB, 10 min TTL). |
| POST | `/api/predict` | Validate in PHP against the cached schema (all features required, numeric, finite, non-negative; same 400 body as Flask: `{"error":"validation_error","fields":{...}}`; unknown keys listed in `ignored`). Forward to ML, store a history row, return the ML body plus `request_id`. |
| POST | `/api/predict/batch` | Accept multipart `file` (`.csv`, max 5 MB, else 413), forward to ML, store one summary history row (`kind=batch`, `rows`). |
| GET | `/api/history?limit=20` | Latest rows (limit 1 to 100), newest first: `id, created_at, kind, rows, probability, label, risk_tier, model_version, request_id`. |
| GET | `/api/stats` | Counts per `risk_tier` and total predictions. |

- Errors: ML unreachable or timeout (`ML_TIMEOUT_SECONDS`) gives 502 `{"error":"ml_unavailable"}`; invalid JSON gives
  400 `{"error":"invalid_json"}`; unknown route gives 404 JSON. Never leak stack traces when `APP_ENV=production`.
- CORS: allow only origins in `CORS_ORIGINS`; answer `OPTIONS` preflight with 204; set `Vary: Origin`; allow
  `Content-Type, X-Request-Id`; methods `GET, POST, OPTIONS`. Disallowed origins get no CORS headers.
- Every response carries `X-Request-Id` (reuse the incoming one or generate). Log one JSON line per request to stderr.
- SQLite file path from `HISTORY_DB_PATH`; create the table on first use.

**Local REST and CORS test**
- Run Flask (`python backend/app.py`, port 5000) and PHP (`php -S localhost:8000 -t php-api/public`, or the
  `php:8.4-cli` image with `ML_SERVICE_URL=http://host.docker.internal:5000`).
- Write `scripts/cors-check.sh` and `scripts/cors-check.ps1`: preflight + GET with allowed origin (expects the header),
  with a disallowed origin (expects none), and a POST predict through PHP.
- Save outputs: `docs/evidence/C2_phpunit.txt`, `C2_phpcs.txt`, `C2_cors_check.txt`, `C2_curl_predict.txt`.

**Tests (at least 12):** validator (missing field, negative, non-numeric, unknown keys ignored), CORS (allowed,
disallowed, preflight), health ok and degraded, predict happy path writes history, ML down gives 502, history limit
bounds, batch over 5 MB gives 413, invalid JSON gives 400.

**DECISIONS:** why PHP is a gateway in front of the Python model (model stays in its trained stack, PHP owns the public
contract, validation, history, CORS), why Slim (small, PSR-7, testable), why SQLite (no extra container, enough for a
single-host demo).

Phase done: update `docs/CAPSTONE_PROGRESS.md` and start the next phase immediately.

---

### C3: Angular talks to the PHP API (capstone step 2)

- Environments:
  - `environment.ts` (dev, `ng serve`): `apiBaseUrl: 'http://localhost:8000'` (PHP).
  - `environment.prod.ts` (GitHub Pages): `apiBaseUrl: 'http://localhost:8000'` (PHP on the presenter's machine; the
    Pages origin is in `CORS_ORIGINS`).
  - New `environment.docker.ts`: `apiBaseUrl: ''` (same origin; nginx proxies `/api`).
  - Add a `docker` build configuration in `angular.json` (copy of `production` + the docker file replacement).
- Extend `Health` in `models.ts` with optional `api` and `ml` objects. Top bar: keep the existing pill; add the PHP
  and ML parts in its tooltip/`aria-label` ("API online, ML service online").
- Predict page: add a "Recent predictions" panel from `/api/history` (table: time, risk chip, probability, model
  version), refreshed after each prediction. Empty and offline states follow `CLAUDE.md` 7.7.
- Pipeline page: add the new steps (PHP API, Docker Compose, Integration E2E, GHCR, EC2, Ansible) without restyling.
- Checks: `npx ng build --configuration production` and `--configuration docker` both pass; a local run against PHP +
  Flask works (verify it yourself with curl and, if Playwright is available, a headless page load). Save
  `docs/evidence/C3_builds.txt`.

Phase done: update `docs/CAPSTONE_PROGRESS.md` and start the next phase immediately.

---

### C4: Dockerfiles and Compose (capstone step 5)

Each service gets its **own multi-stage Dockerfile and `.dockerignore`** in its folder:

| File | Stage 1 | Stage 2 (runtime) |
|---|---|---|
| `backend/Dockerfile` | `python:3.13-slim` builds wheels from `requirements.txt` | `python:3.13-slim` + `libgomp1`, installs wheels, non-root user, gunicorn on 5000, HEALTHCHECK `/api/health` |
| `php-api/Dockerfile` | `composer:2` runs `composer install --no-dev --optimize-autoloader` | `php:8.4-apache`, `mod_rewrite`, DocumentRoot `public/`, `/data` owned by `www-data`, HEALTHCHECK via `php -r` (no curl dependency) |
| `frontend/Dockerfile` | `node:22-slim` (see rule 9) `npm ci` + `ng build --configuration docker` | `nginx` (Debian-based tag, pinned) with `frontend/nginx.conf`: SPA fallback, `location /api/ { proxy_pass http://api:80; }`, `client_max_body_size 6m`, gzip, cache headers for hashed assets |

- Before writing HEALTHCHECKs, check which tools exist in each base image (`docker run --rm <image> sh -c "command -v curl wget"`).
- Use Debian-based runtime images for all three (one package manager, apt, which keeps C7 simple). Record this.
- Root `compose.yaml` (single command: `docker compose up -d --build`):
  - Services `ml`, `api`, `ui` with `container_name: smell-ml`, `smell-api`, `smell-ui` (C7 inventory uses them).
  - Each has `build:` **and** `image: ghcr.io/${GHCR_OWNER:-0xmudasir}/smell-risk-<svc>:${IMAGE_TAG:-latest}`.
  - `ml` uses `expose: ["5000"]` only. `api` maps `${API_PORT:-8000}:80`, mounts named volume `api-data:/data`,
    reads env from `.env`. `ui` maps `${UI_PORT:-8080}:80`.
  - `depends_on` with `condition: service_healthy` (ui waits for api, api waits for ml). `restart: unless-stopped`.
- Keep the old root `Dockerfile` + `docker-run.ps1` as the "single-image demo"; README marks Compose as the main path.
- `scripts/smoke.sh <base_url>` and `scripts/smoke.ps1 <base_url>`: `/` returns the app, `/api/health` ok with
  `model_loaded:true`, schema loads, predict with the schema medians returns a `risk_tier`, `/api/history` has 1+ rows.
- Checks: `docker compose config` valid; `docker compose up -d --build --wait` all healthy; smoke passes on
  `http://localhost:8080`; `docker compose down` then `up` keeps history (volume works).
- Evidence: `C4_compose_ps.txt`, `C4_image_sizes.txt` (`docker images` for the three), `C4_smoke_local.txt`.
- README: "Run with Docker Compose" section + a Mermaid diagram of the three services.

Phase done: update `docs/CAPSTONE_PROGRESS.md` and start the next phase immediately.

---

### C5: Decoupled CI and integration E2E gate (capstone step 4)

Replace `ci.yml` with three workflows (delete `ci.yml` only after the new ones are green on the PR):

**`backend-ci.yml`** (name "Backend CI"; push/PR on `main` with paths `php-api/**`, `backend/**`, `ml/src/**`, the
workflow file; plus `workflow_dispatch`). Separate jobs so each failure is reported on its own:
- `php-api`: `shivammathur/setup-php@v2` (PHP 8.4), Composer cache, `composer install`, `php -l` on all files,
  `vendor/bin/phpcs`, `vendor/bin/phpunit`.
- `ml-service`: Python 3.13, `compileall backend ml/src`, `pytest backend/tests`.
- `model-smoke`: the existing load-and-predict check.

**`frontend-ci.yml`** (name "Frontend CI"; paths `frontend/**` + the workflow file; plus `workflow_dispatch`):
- `build`: Node (per rule 9), `npm ci`, `ng build --configuration production` and `--configuration docker`.
- `unit-tests`: only if `*.spec.ts` files exist (headless). Otherwise skip and say so in the summary.

**`integration-e2e.yml`** (name "Integration E2E"; every push/PR to `main`, **no path filter**, so it can be the
required check):
- `cp .env.example .env`, `docker compose up -d --build --wait`.
- Playwright tests in `e2e/` (`@playwright/test`, Chromium only), against `BASE_URL=http://localhost:8080` and
  `API_URL=http://localhost:8000`:
  - API: health aggregates PHP + ML; predict valid returns a tier; invalid returns 400 with `fields`; history grows;
    CORS preflight from `http://localhost:4200` allowed, from `http://evil.example` not.
  - UI: dashboard loads, status shows online, Predict page: "Load typical smelly example" then "Run prediction" shows a
    risk tier and a new row in "Recent predictions".
- On failure: save `docker compose logs` and the Playwright report as artifacts. Always: `docker compose down -v`.

**Chaining and badges**
- `deploy.yml` (Pages): change the trigger to `workflow_run` of **"Integration E2E"** (success on `main`).
- README: one status badge per workflow (Backend CI, Frontend CI, Integration E2E, Deploy).
- Branch protection: after the three workflows have run once on `main`, create a ruleset on `main` that requires the
  "Integration E2E" check, using `gh api` (`repos/{owner}/{repo}/rulesets`). If the API refuses, add the click-path to
  `OWNER_ACTIONS.md` and continue.
- Evidence: save `gh run list` output and run links in `C5_ci_runs.txt`. To prove independent failure reporting, push
  a throwaway branch `ci/c5-failure-demo` that breaks one PHP test, open a draft PR, record that Backend CI is red while
  Frontend CI is green (`C5_failure_demo.txt`), then close the PR and delete the branch. Add "screenshot the red/green
  checks" to `OWNER_ACTIONS.md` only as optional.

Phase done: update `docs/CAPSTONE_PROGRESS.md` and start the next phase immediately.

---

### C6: Images on GHCR and deployment on AWS EC2 (capstone step 6)

**Image publishing (CD)**
- `publish-images.yml`: on `workflow_run` of "Integration E2E" (success, `main`), `permissions: packages: write`,
  log in to `ghcr.io` with `GITHUB_TOKEN`, build with Compose and push tags `sha-<7 chars>` and `latest` for the three
  images. Add OCI labels (`org.opencontainers.image.source` = repo URL) so packages link to the repo.
- If an unauthenticated `docker pull` of the images fails on EC2, do not stop: build on the instance instead
  (`docker compose up -d --build --wait`, slower but works on 2 GB + swap) and add "set the 3 GHCR packages to Public"
  to `OWNER_ACTIONS.md` as optional.

**Provisioning (automatic when `aws sts get-caller-identity` works)**
- With the AWS CLI, create exactly what the runbook describes, all tagged `Project=smell-risk-capstone`: key pair
  `smell-risk-ec2` (save the private key to `~/.ssh/smell-risk-ec2.pem`, `chmod 400`, never inside the repo), security
  group `smell-risk-sg` (22 from the current public IP of this machine only, 80 from anywhere), one `t3.small` Ubuntu
  24.04 LTS instance (latest official Canonical AMI, looked up via the SSM public parameter for Ubuntu 24.04), 20 GB
  gp3. Wait until it is running, then SSH in and do runbook steps 5 to 7 yourself.
- Reuse existing tagged resources instead of creating duplicates if this phase is re-run.
- Do not stop the instance at the end (it must stay live for grading). Put the exact stop and terminate commands in
  `OWNER_ACTIONS.md` with a cost reminder.
- If AWS access is missing, finish every file in this phase, continue with C7 locally and C8, and include
  `aws configure` in the single account message (0.2). Resume C6 when the owner says it is done.

**EC2 files** (`deploy/ec2/`)
- `README.md` runbook (what the automation does, and the same steps by hand for anyone reproducing it):
  1. Launch **Ubuntu Server 24.04 LTS**, size from C0, 20 GB gp3, new key pair (keep the `.pem` outside the repo).
  2. Security group `smell-risk-sg`: SSH 22 from **My IP only**; HTTP 80 from anywhere (IPv4 + IPv6). Nothing else
     (5000 and 8000 stay closed).
  3. Optional (the automation skips it): allocate and attach an Elastic IP so the address survives stop/start. Note
     that public IPv4 addresses have a small hourly charge; stop the instance after grading and set a billing alarm.
  4. SSH from WSL (`chmod 400` the key) as `ubuntu@<public-dns>`.
  5. Run `bootstrap.sh`, clone the repo, `cp .env.example .env`, set `UI_PORT=80`, `APP_ENV=production`.
  6. `docker compose pull && docker compose up -d --no-build --wait` (fallback: `--build` on the box, slow on 1 GB).
  7. From the laptop: `scripts/smoke.sh http://<public-dns>`; open the URL in a browser.
- `bootstrap.sh` (idempotent, safe to re-run): install Docker Engine + Compose plugin from **Docker's official apt
  repository** (follow docs.docker.com at write time, do not use the distro `docker.io` package), enable the service,
  add `ubuntu` to the `docker` group, add a 2 GB swapfile if RAM < 2 GB, install `git`, `python3`, `pipx`,
  `ansible-core` + the `community.docker` collection (for C7). Print versions at the end.
- `update.sh`: `git pull`, `docker compose pull`, `up -d --no-build --wait`, `docker image prune -f`, then re-run the
  C7 playbook.
- Evidence (collect over SSH yourself): `C6_bootstrap_versions.txt`, `C6_compose_ps_ec2.txt`, `C6_smoke_ec2.txt`,
  `C6_security_group.txt` (`aws ec2 describe-security-groups` filtered to the tag, account ID removed). Public DNS is
  fine to show; never the key or account ID. README gets a "Live deployment" line with the public DNS. Screenshots of
  the live site go to `OWNER_ACTIONS.md`.
- DECISIONS: why images are built in CI and pulled on EC2 (small instance, repeatable, same image as tested), why only
  ports 22/80, why HTTP only (HTTPS needs a domain; listed as future work).

Phase done: update `docs/CAPSTONE_PROGRESS.md` and start the next phase immediately.

---

### C7: Ansible automation on the containers (capstone step 7)

Run Ansible on the EC2 host over SSH (installed in C6). If EC2 is not up yet, run it now against the local Compose
stack from WSL2 Ubuntu (or an `ansible` Docker container with the Docker socket mounted), save that evidence, and
re-run on EC2 once C6 resumes. Not from Windows PowerShell.

```
ansible/
├─ ansible.cfg                 # inventory = inventory.ini, retry files off, YAML result format
├─ requirements.yml            # collections: community.docker (pinned)
├─ inventory.ini               # the three containers
├─ group_vars/app_containers.yml   # monitoring_packages list
├─ install_monitoring.yml
├─ templates/monitoring_report.j2
└─ reports/                    # generated per-container reports (committed as evidence)
```

- `inventory.ini`:
  ```ini
  [app_containers]
  smell-ml
  smell-api
  smell-ui

  [app_containers:vars]
  ansible_connection=community.docker.docker
  ansible_user=root
  ansible_python_interpreter=/usr/bin/python3
  ```
- `monitoring_packages`: `procps`, `htop`, `sysstat`, `iproute2`, `curl`, `lsof`.
- `install_monitoring.yml`:
  1. `gather_facts: false`. Bootstrap with `raw`: install `python3` and `python3-apt` only if `/usr/bin/python3` is
     missing; report `changed` only when it actually installed (`changed_when` on the command output).
  2. Gather facts. `apt` installs `monitoring_packages` (`state: present`, `update_cache: true`,
     `cache_valid_time: 3600`).
  3. Verify: `package_facts`, then `assert` every package is present; run `ps`, `ss -tln`, `free -m` with
     `changed_when: false` and show the output.
  4. Write `reports/<container>.txt` on the controller (`delegate_to: localhost`) with **stable content only**
     (package names + versions), so the second run is also unchanged.
- `scripts/ansible-idempotency.sh`: install the collection, run the playbook twice, save both logs to
  `docs/evidence/C7_ansible_run1.txt` and `C7_ansible_run2.txt`, and fail unless every host in the second PLAY RECAP
  shows `changed=0 failed=0`.
- DECISIONS: why the docker connection (no SSH inside containers), why `raw` bootstrap, and the limitation that
  packages installed at runtime disappear when a container is recreated, which is why `update.sh` re-runs the
  playbook (the durable alternative is baking them into the Dockerfiles).

Phase done: update `docs/CAPSTONE_PROGRESS.md` and start the next phase immediately.

---

### C8: Journal paper, final docs, release (capstone step 8, closes step 1)

**Paper (`docs/paper/`)**
- Move `paper.tex` to the journal class chosen in C0 (`elsarticle` or `IEEEtran`): front matter (title, authors,
  affiliations, abstract, keywords), section layout and bibliography style required by that class. If the class file is
  not in TeX Live, put it in `docs/paper/`.
- Add a **"Reproducibility and DevOps"** section (and update the abstract, contributions and conclusion that currently
  mention only "Flask API + Docker image"):
  - Artifact availability: repo URL, release tag `v2.0.0`, public dataset file + checksum, raw dataset source.
  - Build and test automation: table of the three workflows (trigger, jobs, what makes them fail) and the E2E gate.
  - Containerisation: three images, base images, multi-stage builds, sizes from `C4_image_sizes.txt`.
  - Cloud deployment: EC2 type, OS, security group rules, Compose, images from GHCR.
  - Configuration management: Ansible inventory, playbook, idempotency result from `C7_ansible_run2.txt`.
  - A TikZ architecture figure (Research, GitHub, CI, GHCR, EC2, Ansible), and numbered reproduction commands.
  - Limitations: single host, HTTP only, runtime-installed packages, SQLite.
- Turn the draft notes off (`\draftnotesfalse`). Every number still comes from `ml/artifacts/` or `docs/evidence/`.
- Build with `latexmk -pdf` locally (or MiKTeX). Optional `paper.yml` workflow (path `docs/paper/**`) compiles the PDF
  and uploads it as an artifact.
- If LaTeX is not installed locally, compile with a TeX Live Docker image (e.g. `texlive/texlive`) or the `paper.yml`
  workflow; never stop for this.
- Overleaf is owner-only: create `docs/paper/overleaf-upload.zip` (gitignored) and add to `OWNER_ACTIONS.md`: "upload
  this zip as a new Overleaf project (or link the repo if your plan has GitHub sync); if the pgfplots figures time out,
  keep the committed PDF".
- Commit `docs/paper/paper.tex` **and** `docs/paper/paper.pdf` (the `.gitignore` exception was added in C1).

**Final docs**
- `docs/CAPSTONE_EVIDENCE.md`: one row per capstone step 1 to 8 with *what was done*, *files*, *evidence*, *why*.
  Step 1 maps the baseline (replication track, RQ1 to RQ3) and the novel model (explainable quality gate, N1 to N4).
- Update `README.md` (architecture, Compose, CI badges, live URL, Ansible, paper PDF link) and `docs/REPORT.md`.
- After the C8 PR is merged: tag `v2.0.0` on `main`, push the tag, and create a GitHub release with a short note
  (`gh release create`).

**Final message (the only long message to the owner):** the live URL, the 8-step status table from
`CAPSTONE_EVIDENCE.md`, anything under "Blocked" in `CAPSTONE_PROGRESS.md`, and the full `OWNER_ACTIONS.md` list
(screenshots, Overleaf upload, EC2 stop/terminate commands with the cost reminder). Capstone complete.
