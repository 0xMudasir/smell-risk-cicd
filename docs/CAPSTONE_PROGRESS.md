# Capstone progress

Resume rule: read this file first, then continue from the first phase that is not `done`.

| Phase | Status | PR |
|---|---|---|
| C0 Audit | done | #2 |
| C1 Repo hygiene + dataset | done | #3 |
| C2 PHP API | done | #4 |
| C3 Angular to PHP | done | #5 |
| C4 Docker + Compose | done | #6 |
| C5 Decoupled CI + E2E | done | #7 |
| C6 Images + EC2 | done | #10, #12, #13 |
| C7 Ansible | done | #11, #13 |
| C8 Paper + final docs | done | #9 |

## Accounts (checked 2026-12-20)

| Account | Works | Note |
|---|---|---|
| GitHub push | yes | |
| GitHub CLI | yes | scopes: repo, workflow, read:org, gist |
| Docker | yes | Docker Desktop has to be started after a reboot |
| AWS | yes (2026-12-21) | IAM user `smell-risk-bot`; the saved region is not valid, so scripts pass `AWS_REGION=ap-south-1` |
| Overleaf | n/a | owner only |

## Blocked

Nothing is blocked.

## Log

### C0 Audit

Gap table at the start of the capstone:

| Capstone step | Status at C0 | Evidence |
|---|---|---|
| 1 Baseline + novel model | done (docs need the final mapping) | `ml/artifacts/`, `docs/REPORT.md`, `ml/reports/gate_eval_summary.md` |
| 2 Frontend + PHP backend | partial: Angular and Flask exist, no PHP | `frontend/`, `backend/` |
| 3 Repo, branching, dataset | partial: no `.env.example`, no public dataset, one branch | `.gitignore`, `data/README.md` |
| 4 Decoupled CI + E2E | partial: one `ci.yml`, no E2E | `.github/workflows/` |
| 5 Docker + Compose | partial: one combined image, no Compose | `Dockerfile` |
| 6 EC2 deployment | missing | |
| 7 Ansible | missing | |
| 8 Journal paper with DevOps | partial: `article` class draft, no DevOps section | `docs/paper/paper.tex` |

- **Done:** audited git, tools and accounts; kept the local edits; recorded the defaults (C0.1 to C0.4).
- **Files:** `docs/evidence/C0_tools_accounts.txt`, `docs/DECISIONS.md`, `CLAUDE.md` (pointer line).
- **Machine note:** the older `smell-risk-dashboard` container holds port 5000, so local Flask test runs use 5001.
- **Why (viva):** An audit first means later phases only fill real gaps. Checking logins early shows which steps can
  stall, and only AWS can. Writing the defaults down makes each later choice traceable.

### C1 Repo hygiene + dataset

- **Done:** public dataset file (5.8 MB, from 618 MB), raw/public switch, equivalence proof, `.env.example`,
  `.gitignore` and `.gitattributes`, PR template, branching rules in the README.
- **Files:** `ml/src/make_public_dataset.py`, `ml/src/check_public_dataset.py`, `data/public/`, `ml/config/pipeline.yaml`.
- **Key output:** 107,554 rows, 9,918 smelly, 89 projects from both sources; the preprocessed tables are identical.
- **Evidence:** `C1_dataset_equivalence.txt`, `C1_gitignore_and_tests.txt`.
- **Why (viva):** The raw file is over GitHub's limit only because of a source-code column the pipeline never reads.
  Dropping it lets anyone clone and reproduce. The licence was checked first (CC0), and the equality check proves the
  smaller file changes no result.

### C2 PHP API

- **Done:** Slim 4 gateway with 7 endpoints, input validation, CORS, request ids, JSON logs and SQLite history.
- **Files:** `php-api/`, `scripts/cors-check.sh`, `scripts/cors-check.ps1`.
- **Key output:** 46 PHPUnit tests pass, no PSR-12 violations, all CORS checks pass in both scripts. A prediction
  through PHP equals the one from Flask, apart from the added `request_id`. With Flask stopped, health gives 503 and
  predict gives 502.
- **Evidence:** `C2_phpunit.txt`, `C2_phpcs.txt`, `C2_cors_check.txt`, `C2_curl_predict.txt`.
- **Why (viva):** The trained model only loads in its own Python stack, so PHP does not reimplement it. PHP owns what
  the public sees: the contract, validation, CORS and history. Because the ML service sits behind an interface, the
  tests run the whole API without Python.

### C3 Angular talks to the PHP API

- **Done:** all UI calls go to the PHP API, a `docker` build configuration uses the same origin, the Predict page has a
  "Recent predictions" panel, the status pill tells an API failure from a model failure, and the Pipeline page lists
  the new steps.
- **Files:** `frontend/src/environments/`, `frontend/angular.json`, `frontend/src/app/shared/recent-predictions.component.ts`.
- **Key output:** both builds pass. A headless browser run against PHP and Flask shows a prediction and its history row.
- **Evidence:** `C3_builds.txt`.
- **Why (viva):** The same code is built twice. The Pages build calls the API on the presenter's machine. The Docker
  build calls its own origin, so the live app needs no CORS at all. Only one environment file differs.

### C4 Docker and Compose

- **Done:** one multi-stage Dockerfile per service, `compose.yaml` with health-ordered start-up, nginx proxy, smoke
  tests for Bash and PowerShell, README section with a diagram.
- **Files:** `backend/Dockerfile`, `php-api/Dockerfile`, `frontend/Dockerfile`, `frontend/nginx.conf`, `compose.yaml`,
  `scripts/smoke.sh`, `scripts/smoke.ps1`.
- **Key output:** three healthy services. Sizes: ml 812 MB, api 726 MB, ui 242 MB. Both smoke tests pass, the history
  survives `down` and `up`, and nginx finds a recreated API container.
- **Evidence:** `C4_compose_ps.txt`, `C4_image_sizes.txt`, `C4_smoke_local.txt`.
- **Why (viva):** Each service has its own runtime, so each gets its own image and can be rebuilt alone. Multi-stage
  builds keep compilers and package managers' leftovers out of the result. Health checks, not start order, decide when
  the next service may start.

### C5 Separate CI workflows and the end-to-end gate

- **Done:** `ci.yml` replaced by three workflows, nine Playwright tests against the full stack, Pages deployment after
  the E2E run, README badges, ruleset on `main`, failure demo.
- **Files:** `.github/workflows/backend-ci.yml`, `frontend-ci.yml`, `integration-e2e.yml`, `deploy.yml`, `e2e/`.
- **Key output:** all checks green on PR #7. On the demo PR #8, one broken PHP test made Backend CI red while Frontend
  CI and Integration E2E stayed green.
- **Evidence:** `C5_ci_runs.txt`, `C5_failure_demo.txt`.
- **Why (viva):** Split workflows tell you which part broke without reading logs. The end-to-end test is the one
  required check, because it always runs and proves that the parts work together.

### C6 Images on GHCR and AWS EC2

- **Done:** workflow that publishes the three images, EC2 scripts and runbook, both scripts tested without AWS.
- **Not done:** no EC2 instance exists. This machine has no AWS CLI and no credentials.
- **Files:** `.github/workflows/publish-images.yml`, `deploy/ec2/`.
- **Key output:** against the simulator, `provision.sh` creates the resources once, reuses them, replaces an old SSH
  address and restarts a stopped instance. `bootstrap.sh` runs twice without errors on Ubuntu 24.04.
- **Evidence:** `C6_scripts_simulated.txt`, `C6_ghcr_images.txt`.
- **Why (viva):** CI builds each image once and the server only pulls it, so the server runs what was tested. Only SSH
  from one address and HTTP are open, because nginx forwards the API calls.
- **To resume:** when `aws sts get-caller-identity` works, run `provision.sh`, then `deploy.sh <public-dns>`, then
  `scripts/ansible-idempotency.sh` on the server. Save the C6 evidence files that `CAPSTONE.md` lists. Update the README,
  the evidence map and the paper's cloud paragraph.

### C7 Ansible on the containers

- **Done:** playbook, inventory and idempotency script, run twice against the local Compose stack.
- **Not done:** the same run on EC2, which waits for C6.
- **Files:** `ansible/`, `scripts/ansible-idempotency.sh`.
- **Key output:** first run `changed=3` on each container, second run `changed=0 failed=0` on all three.
- **Evidence:** `C7_ansible_run1.txt`, `C7_ansible_run2.txt`, `ansible/reports/`.
- **Why (viva):** Idempotent means that running it again changes nothing, so it is safe to repeat after every update.

### C8 Paper, final docs and release

- **Done:** paper in `elsarticle` with a "Reproducibility and DevOps" section, compiled PDF, checked references, evidence
  map, README and report, release `v2.0.0`.
- **Not done:** the cloud paragraph describes a tested script, not a live deployment.
- **Files:** `docs/paper/`, `docs/CAPSTONE_EVIDENCE.md`, `.github/workflows/paper.yml`.
- **Key output:** 16 pages, no undefined references.
- **Evidence:** `C8_paper_build.txt`.
- **Why (viva):** The paper points to a release, and the release contains the data, the code, the model and the
  containers, so every number can be traced back.

### C6 and C7 on AWS (2026-12-21)

- **Done:** one `t3.small` in `ap-south-1` created by `provision.sh`, set up and started by `deploy.sh`. Ansible ran on the
  host, twice.
- **Key output:** smoke test and three browser tests pass against http://ec2-13-126-11-53.ap-south-1.compute.amazonaws.com; ports 5000 and 8000 do not answer
  from outside; second Ansible run `changed=0 failed=0` on all three containers.
- **Evidence:** `C6_bootstrap_versions.txt`, `C6_compose_ps_ec2.txt`, `C6_smoke_ec2.txt`, `C6_security_group.txt`,
  `C7_ansible_ec2.txt`.
- **Observation:** during the first playbook run, four health checks of `smell-ml` timed out while packages were being
  installed. It recovered without a restart.
