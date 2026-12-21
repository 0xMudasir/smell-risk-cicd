# Smell Risk Dashboard

[![Backend CI](https://github.com/0xMudasir/smell-risk-cicd/actions/workflows/backend-ci.yml/badge.svg?branch=main)](https://github.com/0xMudasir/smell-risk-cicd/actions/workflows/backend-ci.yml)
[![Frontend CI](https://github.com/0xMudasir/smell-risk-cicd/actions/workflows/frontend-ci.yml/badge.svg?branch=main)](https://github.com/0xMudasir/smell-risk-cicd/actions/workflows/frontend-ci.yml)
[![Integration E2E](https://github.com/0xMudasir/smell-risk-cicd/actions/workflows/integration-e2e.yml/badge.svg?branch=main)](https://github.com/0xMudasir/smell-risk-cicd/actions/workflows/integration-e2e.yml)
[![Deploy](https://github.com/0xMudasir/smell-risk-cicd/actions/workflows/deploy.yml/badge.svg?branch=main)](https://github.com/0xMudasir/smell-risk-cicd/actions/workflows/deploy.yml)

This project replicates the **method** of Diouf et al. (2026), *Predicting Software Security Bugs Using Machine
Learning and Quality Metrics* (CMC 87(3), DOI 10.32604/cmc.2026.077139), on a multi-label **code-smell** dataset. It
then adds an explainable quality gate and runs the result as a tested, containerised web application.

**[Paper (PDF)](docs/paper/paper.pdf)** · **[Live dashboard](https://0xmudasir.github.io/smell-risk-cicd/)** ·
**[Capstone evidence](docs/CAPSTONE_EVIDENCE.md)** · **[Report](docs/REPORT.md)** · **[Decisions](docs/DECISIONS.md)**

![Smell Risk Dashboard: overview page with dataset size, best model and the paper-versus-replication comparison](docs/images/dashboard-overview.png)

> Different target. The paper predicts security bugs; we predict code smells. We
> replicate the methodology and compare **patterns** (do the same metric families
> matter? does a "3x rule" appear? do tree ensembles win?), not exact numbers.

Owner: Mudasir Ali (BSSE-F23-A, Air University).

## Status

**Live dashboard:** https://0xmudasir.github.io/smell-risk-cicd/. The build tag in the top bar shows the commit and the
run number. The Predict page needs the application running on your own machine (`docker compose up -d`); the other
pages work without it.

**Full application on AWS EC2:** http://ec2-13-126-11-53.ap-south-1.compute.amazonaws.com (HTTP only; it runs until it is stopped after grading). See `deploy/ec2/README.md`.

Built in phases: P0 to P12 (`CLAUDE.md` Section 5), then the capstone phases C0 to C8
(`CAPSTONE.md`, progress in `docs/CAPSTONE_PROGRESS.md`).

Dataset identified as **SmellyCode++** (107,554 rows, 89 Java projects, 4 smells,
9.22% smelly). Full profile in `ml/reports/dataset_audit.md`. CV =
`StratifiedGroupKFold` grouped on `Project` (zero train/test project overlap).
RQ1: size + cyclomatic families dominate, mirroring the paper (`ml/reports/rq1_summary.md`).
RQ2: large effect sizes, smelly medians 3.6-11x clean; single-metric thresholds
are weak classifiers (F1 ~0.3) (`ml/reports/rq2_summary.md`).
RQ3: XGBoost wins (ROC-AUC 0.835, Nemenyi rank 1.0), tree ensembles dominate -
same pattern as the paper (`ml/reports/rq3_summary.md`). Model saved to `backend/model/`.

| Capstone step | Result |
|---|---|
| 1 Baseline and novel model | Replication (RQ1 to RQ3) and an explainable quality gate (N1 to N4) |
| 2 Frontend and PHP backend | Angular dashboard, PHP API, Flask model service |
| 3 Repository and dataset | Public 5.8 MB dataset file with checksums, one branch per phase |
| 4 Decoupled CI | Backend CI, Frontend CI and a required end-to-end test |
| 5 Docker and Compose | Three images, one command to start |
| 6 AWS EC2 | Live on one `t3.small` in Mumbai, from the images on GHCR |
| 7 Ansible | Monitoring tools in all three containers, locally and on EC2; second run changes nothing |
| 8 Paper | `docs/paper/paper.pdf`, in the Elsevier format |

## Features

- **Replication study:** feature importance (RQ1), class separation and thresholds (RQ2) and 11 classifiers compared
  with grouped cross-validation (RQ3) on SmellyCode++ (107,554 entities, 89 Java projects).
- **Explainable quality gate:** every prediction gets a low, elevated or critical risk tier, the metric thresholds it
  crosses and its top contributing metrics; the gate is evaluated against the paper's thresholds for quality, review
  workload and explanation stability (N1 to N4).
- **Dashboard:** Angular pages for Overview, Dataset, Features, Thresholds, Models, Predict and Pipeline.
- **REST API:** PHP endpoints for health, model info, input schema, single and batch prediction, with a SQLite
  prediction history; a Flask and gunicorn service serves the XGBoost model.
- **Delivery:** separate backend, frontend and end-to-end CI, Docker images on GHCR, deployment to AWS EC2 and
  monitoring tools installed with Ansible.

## Tech stack

| Area | Tools |
|---|---|
| Machine learning | Python, pandas, scikit-learn, XGBoost, SHAP |
| Model service | Flask, gunicorn |
| API | PHP 8.4, Apache, SQLite, PHPUnit |
| Frontend | Angular, TypeScript |
| Testing | pytest, PHPUnit, Playwright |
| DevOps | Docker Compose, GitHub Actions, GHCR, AWS EC2, Ansible |
| Paper | LaTeX (Elsevier `elsarticle`) |

## Layout

```
ml/        ML pipeline: scripts, config, artifacts, reports
backend/   Flask model service (internal)
php-api/   public REST API (PHP)
frontend/  Angular dashboard
e2e/       Playwright tests for the running stack
ansible/   playbook that installs monitoring tools in the containers
deploy/    AWS EC2 scripts and runbook
scripts/   smoke tests, CORS check, Ansible idempotency check
data/      public dataset file and checksums (the raw CSV is gitignored)
docs/      paper, report, decisions, evidence
.github/   CI and CD workflows
```

## Setup

Prerequisites: **Python 3.12+** (dev used 3.13; the stack needs ≥3.12) and
**Node 22**.

```powershell
# 1. Python env for the ML pipeline + API
python -m venv .venv
.venv\Scripts\Activate.ps1          # Windows PowerShell
pip install -r ml/requirements.txt  # pipeline deps
pip install -r backend/requirements.txt  # API deps

# 2. Dataset: nothing to do. data/public/smellycode_metrics.csv.gz is in the repo.
#    To use the 618 MB original instead, see data/README.md

# 3. Frontend deps
cd frontend && npm ci && cd ..
```

## Reproduce the pipeline (seed 42)

Run the phases in order; each writes to `ml/artifacts/` and `ml/reports/`:

```powershell
python -m ml.src.audit            # dataset audit
python -m ml.src.preprocess       # clean parquet
python -m ml.src.rq1_importance   # RQ1
python -m ml.src.rq2_statistics   # RQ2
python -m ml.src.rq3_models       # RQ3 (heaviest; several minutes)
python -m ml.src.train_final      # save backend/model/*
python -m ml.src.gate_eval        # explainable quality gate (N1 to N4)
python -m ml.src.export_artifacts # copy JSON to frontend + verify model
```

## Run with Docker Compose

This is the main way to run the full application. Only Docker is needed.

```powershell
Copy-Item .env.example .env
docker compose up -d --build --wait    # dashboard at http://localhost:8080
.\scripts\smoke.ps1                    # checks the app, the API, the model and the history
docker compose down                    # stops it; add -v to delete the prediction history too
```

```mermaid
flowchart LR
  browser([Browser]) -- "8080 (80 on EC2)" --> ui
  subgraph compose [Docker Compose]
    ui["<b>ui</b><br>nginx + Angular"] -- "/api/*" --> api["<b>api</b><br>PHP 8.4 + Apache"]
    api -- "HTTP, internal" --> ml["<b>ml</b><br>Flask + gunicorn, XGBoost"]
    api --- db[("SQLite volume<br>prediction history")]
  end
```

| Service | Folder | Port on the host |
|---|---|---|
| `ui` | `frontend/` | `UI_PORT`, default 8080 |
| `api` | `php-api/` | `API_PORT`, default 8000, for local testing |
| `ml` | `backend/` | none |

Settings are in `.env`. Each line of `.env.example` explains one.

## Run locally without Compose

```powershell
# ML service (terminal 1)
python backend/app.py             # http://localhost:5000
python -m pytest backend/tests -q

# PHP API (terminal 2): http://localhost:8000, see php-api/README.md

# Frontend (terminal 3)
cd frontend && npm start          # http://localhost:4200
```

The research pages work with no API. The Predict page calls the PHP API on port 8000.

## Deploy to AWS EC2

The same Compose stack runs on one `t3.small` with the images from GHCR. Two scripts create the server and start the
app. See `deploy/ec2/README.md` for both the automated and the manual steps.

## Monitoring tools with Ansible

The playbook in `ansible/` installs procps, htop, sysstat, iproute2, curl and lsof in the three running containers and
writes a version report for each. This script runs it twice and fails if the second run changes anything:

```bash
bash scripts/ansible-idempotency.sh    # Git Bash, WSL or Linux; uses a container if Ansible is not installed
```

## Single-image demo

An older, smaller setup: one image with the Flask API and the dashboard, without the
PHP API or the prediction history. Use Docker Compose above for the full application.

```powershell
.\docker-run.ps1            # build the image, then create and start the container
.\docker-run.ps1 -NoBuild   # reuse the last built image, recreate the container
.\docker-run.ps1 -Stop      # stop and remove the container
```

Then open http://localhost:5000 (dashboard; Predict works because the API is on
the same port) or http://localhost:5000/api/health.

Without the script:

```powershell
docker build -t smell-risk-dashboard .
docker run -d --name smell-risk-dashboard -p 5000:5000 smell-risk-dashboard
```

It uses port 5000. Stop any local `python backend/app.py` first.

## Branching and commits

- One branch per piece of work, named by type: `feat/`, `ci/`, `chore/`, `deploy/`,
  `ops/` or `docs/`.
- Commit messages follow [Conventional Commits](https://www.conventionalcommits.org):
  `type(scope): summary`.
- Work reaches `main` through a pull request, merged with a merge commit so the
  branch history stays visible.
- `main` is protected: the Integration E2E check has to pass first.

## 5-minute demo script

1. **Live site** — open https://0xmudasir.github.io/smell-risk-cicd/. Point out the
   top-bar **build tag** (commit SHA + run number) — that is CD's fingerprint.
2. **Overview** — 107,554 rows, 9.2% smelly; Paper vs ours table (XGBoost 0.835 AUC
   vs paper 0.91) — "same pattern, different target".
3. **Features** — `Logical Lines` is rank 1 across all methods; size + cyclomatic
   dominate, as in the paper.
4. **Thresholds** — the signature ruler; note the "3× rule" (smelly medians 3.6–11×)
   and that single-metric thresholds score only ~0.3 F1 (the paper never checked).
5. **Models** — XGBoost tops the leaderboard and the Nemenyi ranks; tree ensembles win.
6. **Predict** — start `docker compose up -d`; the API pill flips to online. Load
   the smelly example, Run prediction → high risk with threshold rulers lit.
7. **CD proof** — bump a visible label, commit, push; CI runs, CD deploys, the live
   build tag changes.

See `docs/REPORT.md` for the full write-up and `docs/PAPER_REVIEW.md` for the
nine paper issues we fixed.

## CI/CD and GitHub Pages

Workflows are in `.github/workflows/`. Each one reports on its own, so a broken PHP test does not hide the state of
the Angular build.

| Workflow | Runs on | What it checks |
|---|---|---|
| **Backend CI** | changes in `php-api/`, `backend/` or `ml/src/` | PHP syntax, PSR-12 and PHPUnit; pytest for the ML service; one prediction with the real model |
| **Frontend CI** | changes in `frontend/` | the `production` and `docker` Angular builds |
| **Integration E2E** | every push and pull request to `main` | starts the full Compose stack and runs the Playwright tests in `e2e/` against it |
| **Deploy to GitHub Pages** | a successful Integration E2E run on `main` | builds with `--base-href "/<repo>/"` and publishes the site |
| **Paper** | changes in `docs/paper/` | compiles the paper; fails on LaTeX errors and undefined references |
| **Publish images** | a successful Integration E2E run on `main` | pushes the three images to GHCR as `sha-<commit>` and `latest` |

A pull request can only be merged into `main` after **Integration E2E** has passed. To run the same tests locally:

```bash
docker compose up -d --build --wait
cd e2e && npm ci && npx playwright install chromium && npx playwright test
```

The workflows run on push; when Integration E2E is green, CD deploys and the top-bar build tag shows the new SHA
and run number on the live site (this is how the demo proves CD worked). The live
Predict page calls the local PHP API (`docker compose up -d`); elsewhere it shows
the offline state.

## Roadmap

- Score real source files in CI by extracting the metrics from code (see D7.1 in `docs/DECISIONS.md`).
- Move the deployed gate to the learned cut-offs once they are reviewed (D12.7).
- Serve the EC2 deployment over HTTPS.

## License

The code is released under the [MIT License](LICENSE). The SmellyCode++ dataset is CC0 1.0 (see
`data/public/README.md`); the replicated paper belongs to its authors.

## Contact

Mudasir Ali, Air University, Islamabad · GitHub [@0xMudasir](https://github.com/0xMudasir)
