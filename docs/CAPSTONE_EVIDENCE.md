# Capstone evidence

One row per capstone step. Evidence files are in `docs/evidence/`.

| Step | What was done | Files | Evidence | Why |
|---|---|---|---|---|
| 1 Baseline and novel model | Replicated Diouf et al. (2026) on 107,554 Java entities, then built and evaluated an explainable quality gate | `ml/src/`, `backend/model/` | see the next table | The base paper stops before its model is used in a workflow. The gate tests that step |
| 2 Frontend and PHP backend | Angular dashboard, PHP 8.4 API with validation, history and CORS, internal Flask model service | `frontend/`, `php-api/`, `backend/` | `C2_phpunit.txt`, `C2_phpcs.txt`, `C2_cors_check.txt`, `C2_curl_predict.txt`, `C3_builds.txt` | PHP is the public entry point. The model stays in Python, the only place its saved file loads |
| 3 Repository and dataset | Public dataset copy with checksums, `.env.example`, `.gitignore`, one branch and pull request per phase | `data/public/`, `.env.example`, `.gitignore`, `.gitattributes` | `C1_dataset_equivalence.txt`, `C1_gitignore_and_tests.txt` | Anyone can clone the repository and run the pipeline without a 618 MB download |
| 4 Decoupled CI | Backend CI, Frontend CI and Integration E2E; a ruleset requires the E2E check on `main` | `.github/workflows/`, `e2e/` | `C5_ci_runs.txt`, `C5_failure_demo.txt` | A failure names the part that broke, and nothing is merged without a test of the whole system |
| 5 Docker and Compose | One multi-stage image per service, started in health order | `compose.yaml`, `*/Dockerfile`, `frontend/nginx.conf` | `C4_compose_ps.txt`, `C4_image_sizes.txt`, `C4_smoke_local.txt` | The same stack runs on a laptop, in CI and on a server |
| 6 AWS EC2 | Images published to GHCR. One `t3.small` in `ap-south-1` runs them at http://ec2-13-126-11-53.ap-south-1.compute.amazonaws.com | `publish-images.yml`, `deploy/ec2/` | `C6_ghcr_images.txt`, `C6_scripts_simulated.txt`, `C6_bootstrap_versions.txt`, `C6_compose_ps_ec2.txt`, `C6_smoke_ec2.txt`, `C6_security_group.txt` | Images are built once in CI, and only ports 22 and 80 are open |
| 7 Ansible | Installs and checks six monitoring packages in all three containers | `ansible/`, `scripts/ansible-idempotency.sh` | `C7_ansible_run1.txt`, `C7_ansible_run2.txt`, `C7_ansible_ec2.txt`, `ansible/reports/` | The second run changes nothing, locally and on EC2, so the playbook is safe to repeat |
| 8 Paper | Elsevier format, new "Reproducibility and DevOps" section, references checked | `docs/paper/paper.tex`, `paper.pdf`, `paper.yml` | `C8_paper_build.txt` | A reader can go from the paper to the code, the data and the running system |

## Step 1 in detail

| Question | Answer | Source |
|---|---|---|
| RQ1 Which metrics matter? | Size and cyclomatic complexity. Logical Lines ranks first in all five methods | `ml/reports/rq1_summary.md` |
| RQ2 Do smelly and clean code differ? | Yes. Smelly medians are 3.6 to 11.3 times higher, but single thresholds are weak detectors | `ml/reports/rq2_summary.md` |
| RQ3 Which classifier wins? | XGBoost, with ROC-AUC 0.835 and mean rank 1.0 of eleven | `ml/reports/rq3_summary.md` |
| N1 Does the gate keep the model's quality? | Yes at matched recall: F1 0.407 against 0.393 for the plain model. Its blocking tier is less precise on unseen projects (0.446) than its target (0.50) | `ml/reports/gate_eval_summary.md` |
| N2 Do the paper's thresholds work as detectors? | Only weakly. A threshold fitted on training data does better (F1 0.422 against 0.365) | same |
| N3 How much review work does it create? | 19.1% of entities flagged, against 26.7% for the paper's thresholds at similar recall | same |
| N4 Are the explanations stable? | The top reason is the same across all five retrained models for 70.2% of entities, the full top three for 22.1% | same |
