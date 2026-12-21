# Decisions

One entry per non-trivial decision: *decision, alternatives, reason, effect*
(CLAUDE.md Rule 3). Newest at the bottom of each phase.

---

## Phase 0 - Scaffold

### D0.1 Move the 618 MB dataset into `data/raw/`
- **Decision:** Moved `multi-smell-dataset-v1_2.csv` from the repo root to `data/raw/`.
- **Alternatives:** Leave it in root; keep it outside the repo entirely.
- **Reason:** `data/raw/` is gitignored, so the file cannot be committed by accident (Rule 5: never commit `data/raw/` or files > 50 MB). Keeping it inside the repo tree (but ignored) keeps paths stable for the pipeline.
- **Effect:** `ml/config/pipeline.yaml` points `paths.raw` here. Anyone cloning the repo must place the dataset at this path (documented in `data/README.md`).

### D0.2 Gitignore the reference paper PDF
- **Decision:** Added `TSP_CMC_77139.pdf` and `*.pdf` to `.gitignore`.
- **Alternatives:** Commit the PDF (it is ~4 MB, under the 50 MB limit).
- **Reason:** It is a copyrighted published article; it should not be redistributed via a public GitHub repo. It stays on the owner's machine for reference.
- **Effect:** `docs/PAPER_REVIEW.md` must cite the paper by DOI, not bundle it.

### D0.3 Starter requirement files, pin exact versions in Phase 2
- **Decision:** `ml/requirements.txt` and `backend/requirements.txt` list libraries unpinned for now, with the four load-critical ones (`scikit-learn`, `xgboost`, `imbalanced-learn`, `numpy`) grouped and flagged; exact `==` pins are added in Phase 2 against a verified install.
- **Alternatives:** Pin guessed versions now.
- **Reason:** Guessing versions risks pinning a combination that does not resolve on both local Python 3.13 and CI Python 3.11, or that breaks `Boruta` (older releases use removed numpy aliases). Rule 6 (identical pins in both files) matters at model save/load time (Phase 5-7), so it is satisfied when the venv is actually built.
- **Effect:** Phase 2 produces a verified, pinned lockset; until then `requirements.txt` is a manifest, not a lockfile.

### D0.4 Python version split: local 3.13, CI 3.11
- **Decision:** Noted that the owner's machine runs Python 3.13.12 while CI (CLAUDE.md Section 8.1) pins Python 3.11.
- **Alternatives:** Force CI to 3.13; force local to 3.11.
- **Reason:** 3.11 is the lab's stated CI version. A model pickled under one minor version can usually load under another if library versions match, but this is a known compatibility risk to watch.
- **Effect:** In Phase 2 we verify the pinned versions install on both; in Phase 5/CI model-smoke we confirm the saved model loads under 3.11.

---

## Phase 1 - Dataset audit

### D1.1 Do not load or use the `Code` column
- **Decision:** The audit (and the whole pipeline) reads the CSV with `usecols` excluding `Code`.
- **Alternatives:** Load the full file; use source text as an NLP feature.
- **Reason:** `Code` is the raw Java source and is the bulk of the 618 MB file. It is an identifier-like artefact, not a quality metric, and loading it balloons memory for no modelling value. (A future "paste code" API path would re-derive metrics with a tool, not read this column.)
- **Effect:** Audit runs in seconds on ~107k x 21. `Code` is listed as an identifier-class column everywhere.

### D1.2 Primary target stays `has_smell` over mixed granularity
- **Decision:** Keep CLAUDE.md 2.1's primary target (`has_smell` = any of the 4 smells), despite the dataset mixing method-level and class-level rows.
- **Alternatives:** Split into separate method-level and class-level tasks; keep only class rows.
- **Reason:** The audit showed rows are sub-class entities (an identifier recurs up to 17x) and the method-family {Long method, Feature envy} never co-occurs with the class-family {God class, Data class} (0 rows). There is no granularity flag to split cleanly on. `has_smell` mirrors the paper's binary any-label target; the per-smell extension models naturally respect the method/class split.
- **Effect:** One primary binary task on all rows; per-smell models reported separately (extension). Granularity caveat documented in the report and REPORT.md.

### D1.3 Metrics are Halstead, not the paper's Understand set - replicate method only
- **Decision:** Treat the 14 numeric columns (Halstead family + cyclomatic + logical lines) as the feature set, and frame the project as replicating the paper's *method*, not its features.
- **Alternatives:** Try to recompute the paper's 25 Understand metrics from the source (needs SciTools Understand, licensed, and the full source tree).
- **Reason:** Only Cyclomatic Complexity (~SumCyclomatic) and Logical Lines (~CountLine) map to the paper's families; the rest are Halstead software-science metrics the paper did not use. Recomputing Understand metrics is out of scope and not reproducible without the tool.
- **Effect:** RQ1/RQ2/RQ3 run on these 14; comparisons to the paper are about *patterns* (families, a 3x rule, tree ensembles winning), never exact metric overlap. Strong collinearity (near-all |r|>0.9, several exactly 1.0) is flagged for RQ1.

### D1.4 Circularity verdict: PLAUSIBLE, confirm later; ablation planned regardless
- **Decision:** Record circularity as plausible-but-unconfirmed and proceed; verify the SmellyCode++ labeling rule before Phase 3 and run a metric-ablation in Phase 5 either way.
- **Alternatives:** Assume leakage and drop metrics now; ignore the risk.
- **Reason:** SmellyCode++ annotates "based on prior studies" (rule not stated in accessible pages; full descriptor behind a browser check). Measured single-metric separability is only moderate (best Cohen's d ~0.78), so no single Halstead metric is the label rule - but a multi-metric heuristic is still possible, and the dataset's own high reported F1s are consistent with learnable labels.
- **Effect:** CLAUDE.md Section 2 and the audit record the verdict; PAPER_REVIEW item 5 / Phase 5 ablation track this.

### D1.5 Proposed: no deduplication; rely on grouped-by-project CV (needs sign-off)
- **Decision (proposed, pending Rule 4 sign-off in Phase 2):** Do not drop the ~42.9k exact metric+label duplicates.
- **Alternatives:** Drop exact duplicates; dedup on identifier.
- **Reason:** Exact-duplicate rows are mostly tiny distinct methods (median 2 logical lines) - e.g. many identical one-line getters - so they are genuinely different entities, not errors; there is no method-name column to tell them apart. `StratifiedGroupKFold(groups=Project)` already keeps every entity of a project (hence every method of a class) on one side of each split, so the method/class repetition cannot leak across folds without any dropping.
- **Effect:** If approved, preprocessing keeps all rows and leans on grouped CV for the leakage guarantee (paper-review item 5). Revisit if grouped CV proves infeasible.

---

## Phase 2 - Preprocessing + CV

### D2.0 Owner sign-off on D1.2 and D1.5
- **Decision:** Owner approved both Phase-1 proposals ("do same for both"): keep `has_smell` (any smell) as the primary target over the mixed method/class rows, and do **not** deduplicate.
- **Effect:** `pipeline.yaml` sets `preprocess.deduplicate: false`; the primary task is the single binary `has_smell`, per-smell models are the extension. No further sign-off needed for these.

### D2.1 CV strategy: StratifiedGroupKFold grouped on Project
- **Decision:** `StratifiedGroupKFold(n_splits=5, shuffle=True, random_state=42)` with `groups=Project` (Section 4.2 option 2).
- **Alternatives:** TimeSeriesSplit (needs a date column - none exists); plain StratifiedKFold (weakest; leaks because methods/classes of one project would straddle folds).
- **Reason:** No date/commit column, but 89 projects. Grouping by project keeps every entity of a project (hence every method of a class) on one side of each split, which both gives realistic cross-project generalisation and neutralises the within-class method-repetition leakage - so no row dropping is needed (D1.5). Stratification preserves the 9.22% class ratio per fold.
- **Effect:** Verified in `cv.py` split sanity: per-fold test rate 9.13-9.46%, projects split ~70/19, **zero** train/test project overlap in all 5 folds. SMOTE/scaling go inside each training fold in RQ3 (Section 4.3), never here.

### D2.2 Pinned library versions (resolves D0.3)
- **Decision:** Pinned exact versions against a fresh `.venv` (Python 3.13.12): numpy 2.5.4, scikit-learn 1.9.1, xgboost 3.4.1, imbalanced-learn 0.14.2 (the four load-critical, identical in both requirement files), plus pandas 3.1.0, pyarrow 26.0.0, scipy 1.18.1, Boruta 0.4.3, scikit-posthocs 0.17.1, shap 0.54.1, matplotlib 3.11.2, seaborn 0.13.2, joblib 1.6.0.
- **Alternatives:** Older "known-stable" pins; leave unpinned.
- **Reason:** Verified they install and import on the owner's machine; Boruta 0.4.3 (unlike 0.3) is numpy-2 compatible, avoiding the removed `np.int` aliases. CI pins Python 3.11, which has cp311 wheels for all of these; the CI model-smoke job (Phase 9) confirms the model loads there.
- **Effect:** `ml/requirements.txt` fully pinned; `backend/requirements.txt` pins the four load-critical + pandas/joblib now, web/test deps in Phase 7. Rule 6 satisfied.

### D2.3 No categorical features -> no one-hot / SMOTENC
- **Decision:** Treat all 14 metric columns as numeric; no one-hot encoding, and plain SMOTE (not SMOTENC) in RQ3.
- **Alternatives:** The paper used categorical `extension`/`Ecosystem` and needed SMOTENC.
- **Reason:** SmellyCode++ has no categorical predictor; `Project` is an identifier/grouping key, not a feature (using it would leak project identity). So the PAPER_REVIEW item 3 concern (SMOTE interpolating encoded categories) does not arise for us - we note it as avoided.
- **Effect:** Simpler pipeline; `columns.categorical: []` in config.

---

## Phase 3 - RQ1 feature importance

### D3.1 Break Boruta ties with a RandomForest importance
- **Decision:** When Boruta confirms every feature (it does here - all 14 are "relevant"), order its top-10 by a separate RandomForest `feature_importances_` instead of by Boruta's tied ranking.
- **Alternatives:** Use Boruta's raw ranking (all confirmed features tie at rank 1, so the "top-10" degenerates to dataframe column order); use Boruta importance history.
- **Reason:** A column-order top-10 is an artefact, not a result, and it silently distorted the strict consensus (it dropped Cyclomatic Complexity purely by position). An RF importance tie-break makes Boruta's contribution meaningful.
- **Effect:** `boruta.rf_importance_tiebreak` recorded; `boruta_support` still shows the confirm/reject verdict (all confirmed). Strict consensus unchanged; the >=4/5 list now correctly includes Cyclomatic Complexity.

### D3.2 Compare to the paper at the family level, not by metric name
- **Decision:** Report RQ1 agreement with the paper as size/cyclomatic family overlap, not a name-level intersection with its 6 Understand core metrics.
- **Alternatives:** Intersect metric names (empty by construction - different toolkits).
- **Reason:** SmellyCode++ has Halstead metrics, the paper has SciTools Understand metrics; no names overlap. The scientific question (CLAUDE.md 1.2) is whether the same *families* matter.
- **Effect:** `rq1_summary.md` records the verdict: size dominates (whole strict consensus) and cyclomatic enters at 4/5 - the paper's pattern replicates despite a different target and toolkit.

### D3.3 Subsample Boruta and SHAP; keep the other methods on full data
- **Decision:** Run Boruta on a 25k stratified subsample and SHAP on 5k; LinReg/LogReg/XGB/ANOVA/permutation use all 107k rows (permutation per CV fold).
- **Alternatives:** Full data for all (Boruta fits many RF ensembles - minutes per run).
- **Reason:** RQ1 importance is descriptive (CLAUDE.md 4.3), so a stratified subsample for the expensive methods is acceptable and keeps the script re-runnable in under a minute. Sample sizes are recorded in the JSON.
- **Effect:** Reproducible with seed 42; sample sizes noted in `rq1_importance.json` and `rq1_summary.md`.

---

## Phase 4 - RQ2 statistics and thresholds

### D4.1 RQ2 metric set = the >=4/5 RQ1 consensus (8 metrics)
- **Decision:** Run RQ2 over Logical Lines, Total Operands, Vocabulary, Length, Calculated Length, Volume, Bugs, Cyclomatic Complexity.
- **Alternatives:** Strict 5/5 consensus only (5 metrics); all 14.
- **Reason:** The strict set omits Cyclomatic Complexity, which is the one metric that maps to the paper's cyclomatic core and is needed for the family comparison. The >=4/5 set keeps it while staying focused. Volume and Bugs are collinear (Bugs = Volume/3000) and give identical stats - kept for completeness, flagged as redundant.
- **Effect:** 8 metrics in all RQ2 outputs and the UI threshold rulers.

### D4.2 Validate thresholds leakage-safely (fit on train fold, score on test fold)
- **Decision:** For the threshold-as-classifier fix, compute warning/critical/Youden thresholds on each CV **train** fold and score "metric > threshold" on the held-out **test** fold; report mean +/- std.
- **Alternatives:** Compute the threshold on all data and score on all data (what a naive reading of the paper's rule would do).
- **Reason:** Scoring a threshold on the same data it was derived from is optimistic. Fitting on train and scoring on test gives an honest estimate and matches the Section 4.3 leakage rules.
- **Effect:** `as_classifier_cv` block per metric. Shows single-metric F1 ~0.3, i.e. thresholds are descriptive, not detectors.

### D4.3 Add Youden-J threshold; report that it trades precision for recall
- **Decision:** Add a ROC Youden-J threshold per metric alongside the paper's median/Q3 rule.
- **Alternatives:** Report only the paper's thresholds.
- **Reason:** CLAUDE.md 4.5 asks for an ROC-derived comparison. Youden maximises TPR-FPR, which at a 9% base rate picks a low threshold with high recall (0.63-0.89) but poor precision (0.15-0.20) and lower F1 than the median/Q3 rules - a useful, honest contrast documented in `rq2_summary.md`.
- **Effect:** Three threshold types per metric in `rq2_thresholds.json`; the UI can offer the trade-off.

### D4.4 "3x rule" reported as a pattern, with our actual ratios
- **Decision:** Report the smelly/clean median ratio per metric and flag approximate-3x (2-4x), rather than asserting the paper's exact 3x.
- **Alternatives:** Claim we reproduced "the 3x rule".
- **Reason:** Rule 2 (never invent numbers). Our ratios are 3.6x-11x, usually larger than the paper's 3x; the amplification *pattern* holds but the magnitude differs (different target).
- **Effect:** `median_ratio_smelly_over_clean` + `approx_3x_rule` per metric; narrative in `rq2_summary.md`.

---

## Phase 5 - RQ3 classifiers + final model

### D5.1 Cap training rows for SVM / MLP / KNN
- **Decision:** Subsample each CV train fold (stratified) before SMOTE for the kernel SVMs (12,000), MLP (40,000) and KNN (60,000); all other models use the full train fold.
- **Alternatives:** Full data for all (the paper's scale).
- **Reason:** libsvm SVC is ~O(n^2)-O(n^3); on ~86k train (x1.8 after SMOTE) it does not finish in a practical time. The caps keep the whole replication reproducible in minutes. Caps are recorded per model in `rq3_results.json`.
- **Effect:** SVM/MLP/KNN numbers are on capped folds (noted). Given they are mid-pack, the cap does not change the headline (XGBoost wins).

### D5.2 QDA reg_param escalation (forced deviation from Table 4)
- **Decision:** Try QDA with Table 4 `reg_param=0.0`; on a singular-covariance `LinAlgError`, escalate to 1e-3 / 1e-2 / 1e-1 and record the value used.
- **Alternatives:** Drop QDA; set reg_param>0 unconditionally.
- **Reason:** The Halstead metrics are exactly collinear (e.g. Bugs = Volume/3000), so class covariance is singular and `reg_param=0` raises rather than runs. A minimal regularisation yields a comparable QDA number. This is a concrete instance of PAPER_REVIEW item 4.
- **Effect:** QDA runs (AUC 0.765); the `deviation` field documents the reg_param used.

### D5.3 Deploy the replication XGBoost; document the stronger variants
- **Decision:** The deployable model is XGBoost (replication, SMOTE pipeline) refit on all data.
- **Alternatives:** Deploy the tuned XGBoost (AUC 0.847) or the scale_pos_weight variant.
- **Reason:** XGBoost is the clear best by ROC-AUC and Nemenyi rank (1.0). The replication model is a single fixed, reproducible configuration; the tuned/scale_pos_weight variants are marginally better (AUC +0.01) but vary per fold or need a separate refit. Deploying the clean model keeps the artifact reproducible; the alternatives are recorded in `rq3_improvements.json` and `rq3_summary.md`.
- **Effect:** `backend/model/model.joblib` (2.8 MB) + schema/thresholds/card; median-row predict ~6 ms.

### D5.4 Size-ablation as the circularity probe
- **Decision:** Implement the Section 2.2 ablation as "drop the 5 size-dominant strict-consensus metrics, re-run XGBoost", since the exact SmellyCode++ labeling rule is unconfirmed.
- **Alternatives:** Drop the specific rule-defining metrics (unknown); skip the ablation.
- **Reason:** We cannot drop the exact rule metrics without the labeling spec, but size is the dominant predictor, so removing it is the strongest available circularity stress test.
- **Effect:** AUC 0.835 -> 0.816 (small drop) recorded in `rq3_improvements.json`; supports "circularity plausible but not trivial".

---

## Phase 6 - Paper review + export

### D6.1 Export static result JSONs + a manifest to the frontend
- **Decision:** `export_artifacts.py` copies the 12 RQ JSONs plus `paper_reference.json`, `model_card.json`, `feature_schema.json`, `thresholds.json` into `frontend/src/assets/results/`, and writes a `manifest.json` (file list + model name/version + timestamp).
- **Alternatives:** Have the frontend fetch everything from the API; commit nothing static.
- **Reason:** CLAUDE.md 7.6 - the GitHub Pages site must render all research pages without the API. Static JSONs make that work and keep Rule 2 (UI shows only pipeline numbers). The manifest drives the empty-state check and the version banner.
- **Effect:** 16 files in `frontend/src/assets/results/`; the Predict page still needs the live API, everything else works offline.

### D6.2 PAPER_REVIEW grounded in our artifacts, arithmetic verified
- **Decision:** Write all 9 review items with each claim tied to a file in `ml/artifacts/`, and verify the quantitative ones by computation (item 1 SVM F1s: 0.323/0.321 not 0.52/0.47; item 9 count 338,442-33,294=305,148).
- **Reason:** Rule 2 + Section 9 ask for verified, evidenced criticism, not assertions.
- **Effect:** `docs/PAPER_REVIEW.md` complete with a status table.

---

## Phase 7 - Flask API

### D7.1 Do not implement /api/analyze-code
- **Decision:** Skip the optional pasted-code endpoint.
- **Alternatives:** Use `lizard` to extract metrics from pasted source, then predict.
- **Reason:** The model's 14 features include Halstead distinct/total operator and operand counts. `lizard` (and similar open-source tools) produce cyclomatic complexity, NLOC and token counts, but not the Halstead operator/operand decomposition, so the extracted feature vector could not be built faithfully. A "mark approximated: true" response would be misleading here.
- **Effect:** Endpoint omitted; documented in `backend/app.py` and `backend/requirements.txt`. Enter-metrics and CSV-upload cover the use case.

### D7.2 Per-prediction explanations via XGBoost SHAP contributions
- **Decision:** `top_contributors` uses the XGBoost booster's exact `pred_contribs` (per-row SHAP), with a feature-importance / coef proxy fallback for other model types.
- **Alternatives:** Ship the `shap` package in the backend (heavy); global feature importances only.
- **Reason:** `pred_contribs` gives exact per-row attributions with no extra dependency (xgboost is already pinned). Falls back gracefully if a non-XGBoost model is ever deployed.
- **Effect:** Signed per-feature impacts in every prediction response.

### D7.3 Risk tier combines probability and threshold flags
- **Decision:** Implement Section 6 exactly: critical if probability >= 0.7 OR >= 2 critical flags; low if probability < 0.4 and no critical flag; else elevated. Cutoffs read from `thresholds.json`, not hard-coded.
- **Reason:** The two signals catch different failure modes - a confident model score and an extreme-metric outlier the model may under-weight (seen in the live smoke test: an out-of-range row scored prob 0.18 but was flagged critical by 8 metrics).
- **Effect:** `risk_tier` logic lives in `predictor.py`; tunable via `thresholds.json`.

---

## Phase 8 - Angular UI

### D8.1 Angular 20 (not latest 22)
- **Decision:** Pin Angular 20; chart/icon deps echarts 5.6.0, ngx-echarts 20.0.2, lucide-angular 1.0.0.
- **Alternatives:** Angular 22 (latest).
- **Reason:** Angular CLI 22 requires Node >= 24.15 (local is 24.13) and drops Node 20, but CI is specced on Node 20 (8.1). Angular 20 supports Node 20.19+ and Node 24, so it builds on both; ngx-echarts 22 needs Angular 22, hence the 20.x line.
- **Effect:** Builds clean locally and will on CI Node 20. Recorded so a future Node bump can revisit.

### D8.2 Static JSON first; API only for Predict; committed build-info
- **Decision:** Research pages read `assets/results/*.json` via `ResultsService`; only Predict calls the API, with a static `feature_schema.json` fallback and the offline banner. A default `build-info.ts` is committed (CD overwrites it) rather than gitignored.
- **Reason:** CLAUDE.md 7.6 - the Pages site must work with no API. Committing build-info means CI can build the tree (a gitignored generated import would break the frontend CI job).
- **Effect:** All pages render offline (verified with Playwright: Overview, Dataset, Features, Thresholds, Models render; Predict shows the offline state and a schema-driven form). `.gitignore` no longer ignores build-info.ts.

### D8.3 Hash routing, assets mapping, and a page-level overflow guard
- **Decision:** `withHashLocation()`; map `src/assets` -> `assets` in angular.json; `html, body { overflow-x: hidden }` plus per-table `.scroll-x` wrappers.
- **Reason:** Hash routing avoids 404s on deep-link refresh on Pages (7.2). The overflow guard + table wrappers meet the "no horizontal page scroll at 360px" floor (7.8) while the nav tab bar and wide tables keep their own internal scroll (verified: pageScrollX = 0 on every page at 360px).
- **Effect:** Output at `dist/smell-risk-dashboard/browser` (for CD). Initial bundle 332 kB raw / 96 kB transfer; echarts lazy-loaded.

---

## Phase 9 - CI/CD

### D9.1 Repo-name-free deploy (base-href from the event)
- **Decision:** `deploy.yml` builds with `--base-href "/${{ github.event.repository.name }}/"` instead of a hardcoded repo name.
- **Alternatives:** Hardcode `/smell-risk-cicd/`.
- **Reason:** The workflow then works for any repository name the owner picks, with no edit. The Pages URL is `https://<owner>.github.io/<repo>/`, which the backend CORS already allows (`*.github.io`).
- **Effect:** No repo name needs to be committed anywhere.

### D9.2 CI Python 3.11 with a model-smoke cross-version guard
- **Decision:** CI runs Python 3.11 (lab spec) though the model was trained on 3.13; the `model-smoke` job loads `model.joblib` and predicts a row to prove it deserializes under 3.11.
- **Alternatives:** Set CI to 3.13 to match local exactly.
- **Reason:** Follow the lab's stated CI version. All pinned libraries publish cp311 wheels and the pickle is protocol 5 (readable on 3.11), so the load should succeed; the smoke job is the explicit check. If it ever fails, bump CI to 3.13 (one line).
- **Effect:** A red model-smoke job would be the early warning D0.4/D2.2 anticipated.

### D9.3 CD gated on CI success via workflow_run
- **Decision:** `deploy.yml` triggers on `workflow_run` of "CI" completed on main, runs only if `conclusion == 'success'`, checks out `head_sha`, and generates `build-info.ts` (short SHA, run number, UTC time) before building.
- **Reason:** Matches CLAUDE.md 8.2/8.3; the build tag on the live top bar changes after each push, which is how the demo proves CD worked.
- **Effect:** Pages deploys only from green builds; manual steps (create repo, enable Pages = GitHub Actions) are the owner's, documented in the README.

### D9.4 CI Python is 3.13, not 3.11 (the trained stack requires >=3.12)
- **Decision:** Reverse D9.2 - run CI backend/model-smoke on Python 3.13.
- **Trigger:** The first CI run failed at `pip install`: `numpy==2.5.4` requires Python >=3.12, so it has no 3.11 wheel. The pinned stack (resolved on local 3.13) is a 3.12+ stack.
- **Alternatives:** Downgrade numpy to a 3.11-compatible 2.4.x and retrain the model.
- **Reason:** `model.joblib` was pickled with numpy 2.5.4 and xgboost 3.4.1; the safest guarantee that it deserializes is to install the *identical* versions, which means Python 3.12+. Downgrading numpy would mean retraining and risks the saved model. 3.13 also matches the owner's local environment exactly.
- **Effect:** `ci.yml` uses `python-version: '3.13'` in both Python jobs; the lab's "3.11" is superseded. The model-smoke job now actually exercises the same stack the model was trained on.

## Docker packaging (after P10)

### D11.1 One multi-stage image serving the UI and the API on port 5000
- **Decision:** A root `Dockerfile` builds the Angular app in a `node:20-slim` stage, then copies the browser bundle into a `python:3.13-slim` stage that runs the Flask API under gunicorn. When the `FRONTEND_DIR` environment variable is set (only the image sets it), Flask also serves the built dashboard at `/`. `docker-run.ps1` builds the image, replaces any old container, starts a new one on port 5000 and waits for `/api/health`.
- **Alternatives:** (a) Two images (nginx for the UI, Python for the API) joined by docker compose. (b) One image running two processes (a static file server plus gunicorn).
- **Reason:** The production build already calls `http://localhost:5000`. When the UI and the API share that one origin, the build needs no URL change and no CORS rule. One image and one process are simpler to build, run and explain than (a) or (b). Python 3.13 and the unchanged `backend/requirements.txt` keep the pinned stack that `model.joblib` needs (rule 6, D9.4). `libgomp1` is installed because xgboost needs the OpenMP runtime, which the slim image lacks.
- **Effect:** `.\docker-run.ps1` gives a working dashboard with Predict at http://localhost:5000, with no Python, Node or dataset on the host. `.dockerignore` keeps `data/`, `ml/`, `.venv/` and `node_modules/` out of the build context. If `FRONTEND_DIR` is unset (local dev, tests, CI), `app.py` behaves as before. The host port is fixed at 5000 because the UI calls that URL.

## Phase 12 - Explainable quality gate: offline evaluation (novelty N1-N4)

### D12.1 Evaluate the gate offline, on the RQ3 folds, before building the CI job
- **Decision:** `ml/src/gate_eval.py` evaluates the three-tier gate from the novelty proposal on the same five grouped-CV folds as RQ3, using the deployed XGBoost configuration (D5.3).
- **Alternatives:** Build the GitHub Actions gate job first; evaluate on new folds or a random split.
- **Reason:** The CI job cannot score real files until metric extraction is solved (D7.1), but N1-N4 can be answered now. Reusing the RQ3 folds makes the gate directly comparable with the replication.
- **Effect:** `ml/artifacts/gate_eval.json` and `ml/reports/gate_eval_summary.md`. A run-time check confirms the evaluated tier rule is identical to `backend/predictor.py` `_risk_tier` (2,000 rows, passed).

### D12.2 Pre-registered targets: recall 0.80, precision 0.50, top-3 explanation
- **Decision:** Fix before the experiment: the elevated cut-off reaches flagged recall 0.80; the critical cut-off reaches model precision 0.50 over at least 50 training rows; two or more critical breaches also make an entity critical; explanations list the three largest SHAP values.
- **Alternatives:** Tune the targets on the results; keep the hand-set 0.4 / 0.7 cut-offs from CLAUDE.md Section 6.
- **Reason:** The novelty asks for a recall target "fixed before the experiment". 0.80 matches the high-recall operating point already used in RQ3 (`threshold_tuning`). Precision 0.50 means a failing check is right more often than wrong. The 50-row floor stops the cut-off from landing on a tiny, noisy tail.
- **Effect:** Constants at the top of `gate_eval.py`, echoed under `preregistered` in the JSON.

### D12.3 Learn cut-offs on inner out-of-fold probabilities, grouped by project
- **Decision:** Inside each outer training fold, a 3-fold `StratifiedGroupKFold` on `Project` produces out-of-fold probabilities; the cut-offs are learned on those. Metric thresholds (warning = smelly median, critical = smelly Q3) are fit on the outer training fold. The test fold is scored once.
- **Alternatives:** Learn cut-offs on in-sample training probabilities; learn them on the test fold.
- **Reason:** In-sample XGBoost probabilities are over-confident, which would push the cut-offs too high. Grouping the inner split by project mirrors deployment on unseen projects, as in D2.
- **Effect:** Learned c_elev 0.270 ± 0.038 and c_crit 0.822 ± 0.013 across folds. The precision target was reached on training in 5/5 folds, but blocked precision on the test folds is 0.446 ± 0.121, below the 0.50 target: the critical tier transfers imperfectly to unseen projects, and the report says so.

### D12.4 Elevated cut-off targets the recall of the whole flag rule; critical targets model precision only
- **Decision:** c_elev is the largest cut-off at which "p >= c OR any critical breach" reaches the recall target. c_crit is the smallest cut-off at which "p >= c" alone reaches the precision target, then raised to c_elev if lower.
- **Alternatives:** Learn both cut-offs on the probability alone, or both on the full tier rule.
- **Reason:** Recall of the union grows monotonically as c falls, so the target is met exactly with the fewest flags. Precision of the union is not monotonic, and the fixed breach clause can hold it below any target, so only the model part is tuned and the union's precision is reported.
- **Effect:** Flagged recall on the test folds 0.806 ± 0.076 against the 0.80 target.

### D12.5 Two baselines and a recall-matched gate for the success criterion
- **Decision:** B1 = model at 0.5. B2 = paper thresholds alone (critical if any consensus metric exceeds its critical threshold, elevated if any exceeds its warning threshold). A second gate sets its recall target to B2's training-fold recall, which tests the stated success criterion: at a recall at least equal to the thresholds, does the gate flag fewer entities?
- **Alternatives:** Compare only the pre-registered gate; place the matched operating point on the test fold.
- **Reason:** At recall 0.80 the gate flags more than B2 by design, so the success criterion needs a matched comparison. Learning the matched cut-off on training data keeps it leakage-free.
- **Effect:** The matched gate flags 0.191 ± 0.021 of entities against 0.267 ± 0.021 for B2, with flagged recall 0.622 vs 0.592 and precision 0.304 vs 0.204. It meets the success criterion in 4/5 folds (fewer flags in 5/5, recall not lower in 4/5).

### D12.6 Keep 5 folds for Wilcoxon and report the p-value floor
- **Decision:** Run the Wilcoxon signed-rank test over the 5 folds as the proposal specifies, and state that the smallest attainable two-sided p-value with n = 5 is 0.0625.
- **Alternatives:** Repeat the CV with more seeds to raise n (changes the Phase 2 CV strategy, which rule 4 says to ask about first); use a different test.
- **Reason:** Keeping the RQ3 folds keeps every number comparable. With n = 5, p < 0.05 cannot be reached, so the evidence is the direction and consistency across folds.
- **Effect:** Comparisons where all 5 folds point the same way show p = 0.0625. If significance at 0.05 is needed, repeated CV is the option to discuss.

### D12.7 Deployment cut-offs computed, not yet written to thresholds.json
- **Decision:** `gate_eval.py` learns cut-offs for the deployed model from pooled out-of-fold probabilities (c_elev 0.282, c_crit 0.812) but does not overwrite `backend/model/thresholds.json` (still 0.4 / 0.7).
- **Alternatives:** Write them straight into the deployed thresholds.
- **Reason:** Changing them changes every API and dashboard prediction, so it should be a separate, reviewed step (train_final reads gate_eval.json, then export and re-test).
- **Effect:** Values stored under `deployment_cutoffs` in `gate_eval.json`; the full-data metric thresholds match the deployed ones exactly.

## Phase C0 - Capstone audit and defaults

### C0.1 Target journal class: Elsevier `elsarticle`
- **Decision:** Write the final paper in `elsarticle` (target: *Information and Software Technology*).
- **Alternatives:** `IEEEtran`; keep the plain `article` class.
- **Reason:** It is the default set in `CAPSTONE.md` C0, it ships with TeX Live and Overleaf, and the journal publishes empirical software engineering work.
- **Effect:** `docs/paper/paper.tex` moves to `elsarticle` in C8. Authors stay as they already appear in the draft: Mudasir Ali and Ali Javeed Pirzada.

### C0.2 EC2 defaults
- **Decision:** `t3.small` (2 GB), Ubuntu 24.04 LTS, 20 GB gp3, region from `aws configure` (fallback `ap-south-1`).
- **Alternatives:** `t3.micro` (1 GB); a managed container service.
- **Reason:** Three containers, one of them holding two XGBoost workers, do not fit comfortably in 1 GB. A single host matches the Compose file that CI tests.
- **Effect:** Used by `deploy/ec2/` in C6.

### C0.3 Missing local tools run in containers
- **Decision:** PHP, Composer, the AWS CLI, LaTeX and Ansible are not installed on the laptop. They run from Docker images (or WSL Ubuntu, which shares the Docker engine).
- **Alternatives:** Install each tool on Windows.
- **Reason:** Nothing on the laptop changes, and the versions are the ones recorded in the repo.
- **Effect:** Every check can be repeated on any machine that has Docker.

### C0.4 Stray space in the npm package name
- **Decision:** The uncommitted edit that added a trailing space to `"name"` in `frontend/package.json` is kept in history, then reverted in the next commit.
- **Alternatives:** Discard it (forbidden by C0); ship it.
- **Reason:** npm package names may not contain trailing spaces, and the edit has no visible purpose.
- **Effect:** `package.json` matches `main` again and nothing was lost.

## Phase C1 - Repo hygiene and public dataset

### C1.1 Publish a derived dataset without the `Code` column
- **Decision:** Commit `data/public/smellycode_metrics.csv.gz` (5.8 MB) and make it the default source.
- **Alternatives:** Publish only the script and the checksums; Git LFS; a release asset.
- **Reason:** The licence clearly allows it. The Figshare page and the DOI registration both state CC0 1.0. (The Figshare API returns an empty licence field, but it does the same for unrelated records that DataCite lists as CC BY and MIT, so the blank says nothing about this dataset.) The file is well under the 50 MB limit, so LFS adds nothing.
- **Effect:** A fresh clone can run the pipeline with no download. Values are copied as text, and `docs/evidence/C1_dataset_equivalence.txt` shows the preprocessed tables are identical.

### C1.2 Results were not regenerated
- **Decision:** The audit and preprocess scripts were run from the public file as a check, then the committed artifacts were restored.
- **Alternatives:** Commit the regenerated files.
- **Reason:** The capstone rules freeze the ML results. The rerun changed only metadata and the last floating-point digit of two summary values.
- **Effect:** Every published number still comes from the original run.

### C1.3 `.gitattributes` forces LF for files used in containers
- **Decision:** Shell, PHP, YAML, nginx and Ansible files are checked out with LF endings on every system.
- **Alternatives:** Rely on each machine's `core.autocrlf`.
- **Reason:** The laptop has `autocrlf=true`. A shell script with CRLF endings fails inside Linux, and PSR-12 requires LF for PHP.
- **Effect:** The same checkout works on Windows, in Docker builds and on EC2.

### C1.4 Label origin, partly resolving D1.4
- **Decision:** Record what the published article says: labels were merged from earlier studies, some manual and some tool-based, and the dataset authors did not validate them again.
- **Alternatives:** Leave the label source as "not confirmed".
- **Reason:** The full article was behind a browser check in Phase 1 and is readable now.
- **Effect:** Circularity stays plausible for the tool-based part, so the Phase 5 ablation remains the right check. Noted in `data/README.md`.

## Phase C2 - PHP API

### C2.1 PHP is a gateway in front of the Python model
- **Decision:** The PHP API is the only public API. It validates, forwards to the Flask service, stores history and sets CORS headers.
- **Alternatives:** Port the model to PHP; let the browser call Flask directly and use PHP only for history.
- **Reason:** `model.joblib` needs the exact Python versions it was trained with (rule 6). A port would be a second implementation to keep equal. One public entry point keeps the contract, limits and CORS rules in one place.
- **Effect:** Flask becomes internal. Response shapes are unchanged, so the Angular models still fit. The only addition to a prediction is `request_id`.

### C2.2 Slim 4, Guzzle 7, PHPUnit 13, PHP_CodeSniffer 4
- **Decision:** PHP 8.4 with Slim 4.16.2, slim/psr7 1.9.0, Guzzle 7.19.1, PHPUnit 13.5.4 and PHP_CodeSniffer 4.0.4, pinned in `composer.lock`. The Composer platform is set to PHP 8.4.1.
- **Alternatives:** Laravel or Symfony; plain PHP without a framework.
- **Reason:** Seven endpoints do not need a full framework. Slim uses PSR-7 requests, so tests call the app without a web server. 8.4.1 is the lowest version PHPUnit 13 accepts.
- **Effect:** 46 tests run in seconds with a fake ML client and an in-memory database.

### C2.3 SQLite for the prediction history
- **Decision:** One SQLite file on a volume. The table is created on first use.
- **Alternatives:** MySQL or PostgreSQL in a fourth container.
- **Reason:** One host and few writes. SQLite adds no container, password or backup process.
- **Effect:** The history survives container restarts. It would have to change before running more than one API host.

### C2.4 Behaviour the spec left open
- **Decision:** (a) A history limit outside 1 to 100 gives 400 instead of being clamped. (b) If the history cannot be saved, the prediction is still returned, the error is logged and health reports `db: error`. (c) Batch rows count towards `/api/stats` through per-tier counters on the batch row. (d) A CSV batch may take 6 times `ML_TIMEOUT_SECONDS`. (e) JSON booleans are rejected, while Flask would read `true` as 1.
- **Alternatives:** Clamp silently; fail the prediction; leave batches out of the statistics; one timeout for everything.
- **Reason:** (a) and (e) report mistakes instead of hiding them. (b) keeps the main function working when a secondary one fails. (c) keeps the totals consistent. (d) 5,000 rows took about 2 s on the laptop, and a small EC2 instance is slower.
- **Effect:** Each one is covered by a test, except the batch timeout value.

## Phase C3 - Angular and the PHP API

### C3.1 Two production builds, one code base
- **Decision:** `production` (GitHub Pages) calls `http://localhost:8000`. `docker` calls the API on the page's own origin.
- **Alternatives:** One build that finds the API address at run time; pointing Pages at the EC2 API.
- **Reason:** Pages is served over HTTPS, and browsers block calls from an HTTPS page to an HTTP server such as the EC2 API (mixed content). `localhost` is exempt from that rule. So Pages stays the static research site, and EC2 hosts the full app.
- **Effect:** Predict works on Pages only on a machine that runs the stack locally. Elsewhere it shows the offline state.

### C3.2 Fonts are not inlined at build time
- **Decision:** Turn off font inlining in both production builds.
- **Alternatives:** Keep it; bundle the font files.
- **Reason:** Angular downloaded the Google Fonts stylesheet during every build. When the network dropped, the build failed. CI, Docker and EC2 builds should not depend on that site.
- **Effect:** The page loads the same stylesheet through the existing link in `index.html`. The look is unchanged.

### C3.3 The single-image demo uses the `docker` configuration
- **Decision:** The root `Dockerfile` now builds with `--configuration docker`.
- **Alternatives:** Leave it on `production`, which now points to port 8000.
- **Reason:** In that image Flask serves the page and the API from one port, so the same-origin build is the right one.
- **Effect:** `docker-run.ps1` keeps working. Its history panel says that the history needs the PHP API.

## Phase C4 - Docker images and Compose

### C4.1 Debian-based runtime images for all three services
- **Decision:** `python:3.13-slim`, `php:8.4-apache` and `nginx:1.30.9`, all on Debian 13.
- **Alternatives:** Alpine variants, which are smaller.
- **Reason:** One package manager (apt) keeps the Ansible playbook the same for every container. The pinned Python wheels are built for glibc, which Alpine does not use.
- **Effect:** Larger images than Alpine, but one playbook and no compiling.

### C4.2 The ML image leaves out NVIDIA's library and the test runner
- **Decision:** Fetch xgboost with `--no-deps`. Its other dependencies, numpy and scipy, come with scikit-learn. Wheels are mounted during the install instead of copied. `pytest` is filtered out, and `gunicorn` is pinned to 27.0.1.
- **Alternatives:** A plain `pip install -r requirements.txt`; the separate `xgboost-cpu` package.
- **Reason:** On Linux, xgboost also installs a library of over 300 MB that only multi-GPU training uses. `xgboost-cpu` is another distribution, and rule 6 asks for the same package as in training.
- **Effect:** 812 MB. The container returns the same probability as the local Python environment (0.9081 for the typical smelly entity), with the same explanation.

### C4.3 nginx looks the API up at request time
- **Decision:** Use Docker's DNS server as nginx's resolver, with the API address in a variable.
- **Alternatives:** A plain `proxy_pass http://api:80`.
- **Reason:** nginx resolves a plain name once, at start-up. If only the API container is recreated and gets a new address, nginx would answer 502 until it is restarted too.
- **Effect:** Checked by recreating the API container alone (`C4_smoke_local.txt`).

### C4.4 Node 22 LTS
- **Decision:** Both Dockerfiles that build the UI use `node:22-slim`. CI follows in C5.
- **Alternatives:** Stay on Node 20, which reached its end of life in April 2026.
- **Reason:** Rule 0.4.6 allows the change only if the build passes. `npm ci` and `ng build` pass on Node 22.24.0.
- **Effect:** The UI is built on a supported Node version.

### C4.5 The single-image demo stays, but Compose is the main path
- **Decision:** Keep the root `Dockerfile` and `docker-run.ps1`. The README presents Compose first.
- **Alternatives:** Remove the older setup.
- **Reason:** It is an earlier deliverable and still useful for a quick look.
- **Effect:** It has no PHP API, so its history panel is empty by design. The newly built UI was tested inside the existing image; the full image was not rebuilt.

## Phase C5 - Separate CI workflows and the end-to-end gate

### C5.1 Only Integration E2E is a required check
- **Decision:** The ruleset on `main` requires the "Integration E2E" check. Backend CI and Frontend CI are not required.
- **Alternatives:** Require all three.
- **Reason:** Backend CI and Frontend CI have path filters, so they do not run on every pull request. A required check that never starts blocks the merge forever. Integration E2E always runs and exercises all three services.
- **Effect:** A red Backend CI or Frontend CI is visible on the pull request but does not block the merge by itself.

### C5.2 CI tests freshly built images
- **Decision:** Integration E2E builds the three images from the commit under test and starts them with the same `compose.yaml` that users run.
- **Alternatives:** Start the services directly on the runner; mock the model service.
- **Reason:** It also catches mistakes in the Dockerfiles, the nginx proxy and the health checks.
- **Effect:** The job takes about a minute and a half, which is acceptable for a merge gate.

### C5.3 Playwright runs Chromium only, with plain JavaScript tests
- **Decision:** One browser, and tests written in JavaScript in their own `e2e/` package.
- **Alternatives:** All three browser engines; tests inside the Angular project.
- **Reason:** `CAPSTONE.md` C5 asks for Chromium only. A separate package keeps test dependencies out of the UI image.
- **Effect:** Browser-specific problems in Firefox or Safari would not be caught.

## Phase C6 - Container images and AWS EC2

### C6.1 Images are built in CI and pulled on the server
- **Decision:** `publish-images.yml` builds the three images from the commit that passed Integration E2E on `main` and pushes them to GHCR as `sha-<7>` and `latest`. The server only pulls.
- **Alternatives:** Build on the EC2 instance; use AWS ECR.
- **Reason:** A 2 GB instance builds slowly, and images built in CI are the same every time they are pulled. GHCR needs no extra account or key. ECR would need IAM changes, which the guardrails forbid.
- **Effect:** An update is a pull and a restart. If the packages are private, `update.sh` builds on the server instead.

### C6.2 Only ports 22 and 80 are open
- **Decision:** SSH from the owner's current address, HTTP from anywhere, nothing else. The PHP API listens on `127.0.0.1:8000` on the server.
- **Alternatives:** Open 8000 so the GitHub Pages site can call the API; open 5000 for debugging.
- **Reason:** nginx already forwards `/api`, so one public port is enough. The model service has no access control and must stay internal.
- **Effect:** When the owner's address changes, running `provision.sh` again replaces the SSH rule.

### C6.3 HTTP only
- **Decision:** No HTTPS for the capstone.
- **Alternatives:** Let's Encrypt with a domain; a CloudFront distribution.
- **Reason:** A trusted certificate needs a domain name, and the guardrails rule out new accounts and other AWS services.
- **Effect:** Listed as a limitation in the paper and the runbook. The app handles no logins or personal data.

### C6.4 The EC2 scripts were tested without an AWS account
- **Decision:** Run `provision.sh` against the moto AWS simulator, and `bootstrap.sh` in a clean Ubuntu 24.04 container.
- **Alternatives:** Leave them untested until credentials exist.
- **Reason:** No AWS credentials are configured on this machine, and mistakes are cheaper to find before real resources exist.
- **Effect:** The logic is checked: create, reuse, replace the SSH address, restart a stopped instance. A simulator does not prove that a real deployment works, so C6 stays open until one has run (`C6_scripts_simulated.txt`).

### C6.5 Images are pushed one at a time
- **Decision:** The publish workflow pushes `ui`, `api` and `ml` in turn and reports each result.
- **Alternatives:** Keep one `docker compose push` for all three.
- **Reason:** GHCR answered "denied" in both attempts of the first run, and the parallel push hid which image was affected. The next run, with the workflow unchanged, succeeded, so the refusal was temporary. The cause is not known.
- **Effect:** If it happens again, the log names the image. Re-running the job is the first thing to try.

## Phase C7 - Ansible on the containers

### C7.1 Connect through Docker, not SSH
- **Decision:** The inventory uses the `community.docker.docker` connection.
- **Alternatives:** Run an SSH server in each container.
- **Reason:** SSH would add a second process, a key and an open port to every image, only for maintenance.
- **Effect:** The playbook has to run on a machine that can reach the Docker engine: the laptop, or the EC2 host itself.

### C7.2 A raw task installs Python first
- **Decision:** The first task uses `raw`, which only needs a shell, to install `python3` and `python3-apt` where they are missing. Facts are gathered after it.
- **Alternatives:** Add Python to the nginx and PHP images.
- **Reason:** Ansible modules are Python programs, and those two images have no Python. The `ml` image has its own Python, but without the Debian `apt` bindings that the `apt` module needs.
- **Effect:** The task reports "changed" only when it installs something, so the second run stays clean.

### C7.3 Packages installed at run time do not last
- **Decision:** Accept that they disappear when a container is recreated. `deploy/ec2/update.sh` runs the playbook after every update.
- **Alternatives:** Put the six packages into the Dockerfiles.
- **Reason:** The capstone asks for configuration management on running containers. Baking them in would be the durable choice for production.
- **Effect:** After `docker compose up` recreates a container, its tools are missing until the playbook runs again.

### C7.4 Ansible runs in a container on Windows
- **Decision:** `scripts/ansible-idempotency.sh` uses an installed Ansible if there is one, and otherwise builds a small image (`ansible/Dockerfile`) and runs it with the Docker socket mounted.
- **Alternatives:** Install Ansible in WSL.
- **Reason:** Ansible does not run on Windows, and WSL here needs a sudo password. `CAPSTONE.md` C7 allows the container.
- **Effect:** The same command works on Windows, Linux and EC2.

## Phase C8 - Paper, final docs and release

### C8.1 The PDF is compiled in GitHub Actions
- **Decision:** The Paper workflow compiles `paper.tex`. The committed `paper.pdf` is the file it produced.
- **Alternatives:** Install LaTeX on the laptop; pull the TeX Live Docker image.
- **Reason:** LaTeX is not installed here and the TeX Live image is several gigabytes. The workflow also checks every later change to the paper.
- **Effect:** After editing `paper.tex`, download the new PDF from the workflow run and commit it.

### C8.2 The draft notes are removed, not hidden
- **Decision:** Delete the "Draft notes" section and its switch.
- **Alternatives:** Keep the section with `\draftnotesfalse`.
- **Reason:** The source is public and goes to Overleaf. Most of the notes are settled, and the open ones are in `docs/OWNER_ACTIONS.md`.
- **Effect:** The paper source contains only the paper.

### C8.3 References checked against their publishers
- **Decision:** Check all references against Crossref, the publisher's page, OpenAlex or a library catalogue, and replace the placeholder authors of SmellyCode++.
- **Alternatives:** Keep the entries as first written.
- **Reason:** The draft said they were written from memory.
- **Effect:** Alomari, Alazba, Aljamaan and Alshayeb are now credited, and the dataset has its own entry.

### C8.4 Release v2.0.0 before the EC2 deployment
- **Decision:** Tag `v2.0.0` when C8 is merged. The paper says plainly that the stack has not been deployed to a real instance yet.
- **Alternatives:** Hold the release until AWS access exists.
- **Reason:** `CAPSTONE.md` 0.2 says to finish everything else first. The release is complete without a server.
- **Effect:** After the deployment, the cloud paragraph, README and evidence map change, and a `v2.0.1` follows.

### C6.6 Region ap-south-1, passed explicitly
- **Decision:** Deploy to Mumbai (`ap-south-1`). The scripts get `AWS_REGION=ap-south-1` instead of the region saved in the AWS settings.
- **Alternatives:** Edit `~/.aws/config`; use the console's region (Stockholm).
- **Reason:** The saved region was not a valid AWS region name, and the guardrails rule out editing files outside the repository. Mumbai is the closest region to the owner and was the C0 default.
- **Effect:** Anyone running the scripts by hand on this machine sets `AWS_REGION` first, or fixes the region with `aws configure set region ap-south-1`.

### C6.7 The model service's health check is left at 5 seconds
- **Decision:** Keep the timeout.
- **Alternatives:** Raise it to 10 seconds and publish new images.
- **Reason:** It timed out four times on EC2, only while Ansible was installing packages, and recovered without a restart. Compose does not restart a container for being unhealthy, so the app kept answering, and the smoke test passed.
- **Effect:** `docker compose ps` can show `smell-ml` as unhealthy for a minute or two after the playbook runs.
