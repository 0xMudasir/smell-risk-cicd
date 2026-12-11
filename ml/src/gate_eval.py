"""Phase 12 - Explainable Quality Gate (XQG): offline evaluation of the novelty.

Evaluates the three-tier gate from "Proposed Novelty: An Explainable Quality Gate
for Metric-Based Code Risk Prediction" on the same grouped-CV folds as the
replication (RQ3), and answers its evaluation questions:

  N1  Does the tiered gate keep the model's detection quality?
  N2  How well do the paper's thresholds work as detectors, and do validated or
      combined rules do better?
  N3  What review workload does the gate create (and what does it add to CI time)?
  N4  Are the explanations stable and faithful?

Tier policy (identical to backend/predictor.py `_risk_tier`; checked at run time):
  critical : p >= c_crit  OR  two or more critical breaches
  low      : p <  c_elev  AND no critical breach
  elevated : everything else
"Flagged" = elevated or critical (a reviewer looks). "Blocked" = critical (check fails).

Leakage rules. Everything the gate uses is learned on the outer TRAINING fold:
  - metric thresholds: warning = smelly median, critical = smelly Q3 (paper rule)
  - c_elev: the LARGEST cut-off whose flagged recall reaches RECALL_TARGET
  - c_crit: the SMALLEST cut-off whose model precision reaches PRECISION_TARGET
Cut-offs are learned on INNER out-of-fold probabilities (grouped by project inside
the training fold) because in-sample XGBoost probabilities are over-confident.
SMOTE stays inside every training fit. The test fold is used once, for scoring.

Baselines (novelty Section 5):
  B1  the model at a fixed 0.5 cut-off (two levels: flagged or not)
  B2  the paper-style thresholds alone: tier = highest level any consensus metric
      reaches (any metric > critical -> critical; any > warning -> elevated)
A second gate, "gate_matched", sets its recall target to B2's training-fold recall.
It tests the success criterion: at a recall at least equal to the thresholds, does
the gate flag fewer entities? Fold differences use the Wilcoxon signed-rank test.

Outputs: ml/artifacts/gate_eval.json, ml/reports/gate_eval_summary.md

Run:  python -m ml.src.gate_eval          (SMOKE=1 for a fast subsampled dry run)
"""
from __future__ import annotations

import json
import math
import os
import platform
import sys
import time
import warnings
from datetime import datetime, timezone
from itertools import combinations
from types import SimpleNamespace

import joblib
import numpy as np
import pandas as pd
import xgboost as xgb
from imblearn.over_sampling import SMOTE
from imblearn.pipeline import Pipeline as ImbPipeline
from scipy.stats import wilcoxon
from sklearn.metrics import average_precision_score, f1_score, matthews_corrcoef
from sklearn.model_selection import StratifiedGroupKFold, train_test_split
from xgboost import XGBClassifier

from .config import ROOT, load_config, p
from . import cv as cvmod
from .rq2_statistics import consensus_metrics

CFG = load_config()
SEED = CFG["seed"]
FEATURES = CFG["columns"]["numeric_metrics"]
TARGET = CFG["target"]["name"]
GROUP = CFG["cv"]["group_column"]
ARTIFACTS = p(CFG["paths"]["artifacts"])
REPORTS = p(CFG["paths"]["reports"])
BACKEND = ROOT / "backend"
SMOKE = os.environ.get("SMOKE") == "1"

warnings.filterwarnings("ignore")

# ---- Pre-registered gate settings: fixed before the experiment (DECISIONS D12.2) ----
RECALL_TARGET = 0.80       # elevated cut-off: flagged recall on training data
PRECISION_TARGET = 0.50    # critical cut-off: a block should be right more often than wrong
MIN_CRIT_SUPPORT = 50      # c_crit must keep >= this many training rows above it
MIN_CRIT_FLAGS = 2         # novelty tier table: two or more critical breaches -> critical
INNER_SPLITS = 3           # inner grouped CV for out-of-fold training probabilities
TOP_K = 3                  # explanation length (novelty: the three largest contributions)
N4_SAMPLE = 500 if SMOKE else 3000   # rows for cross-model explanation stability
SMOKE_ROWS = 20000
TIERS = ["low", "elevated", "critical"]

CONSENSUS = consensus_metrics()                      # the 8 RQ1 >=4/5 metrics, config order
CONS_IDX = [FEATURES.index(m) for m in CONSENSUS]    # their positions in the feature vector


# ----------------------------- model + explanation -----------------------------
def make_model() -> ImbPipeline:
    """The deployed configuration (D5.3): replication XGBoost behind SMOTE."""
    return ImbPipeline([
        ("smote", SMOTE(random_state=SEED)),
        ("clf", XGBClassifier(random_state=SEED, n_jobs=-1, eval_metric="logloss",
                              tree_method="hist", verbosity=0)),
    ])


def shap_contribs(model: ImbPipeline, X: pd.DataFrame) -> np.ndarray:
    """Exact per-row TreeSHAP values, the same call the API makes (D7.2)."""
    booster = model.named_steps["clf"].get_booster()
    contrib = booster.predict(xgb.DMatrix(X, feature_names=FEATURES), pred_contribs=True)
    return contrib[:, :-1]  # drop the bias column


def top_k(contrib: np.ndarray, k: int = TOP_K) -> np.ndarray:
    """Indices of the k largest |contribution| per row (the API's ordering)."""
    return np.argsort(-np.abs(contrib), axis=1, kind="stable")[:, :k]


# ----------------------------- thresholds + tiers -----------------------------
def fit_metric_thresholds(df_tr: pd.DataFrame) -> dict:
    """Paper rule on the training rows: warning = smelly median, critical = smelly Q3."""
    smelly = df_tr[df_tr[TARGET] == 1]
    return {m: {"warning": float(smelly[m].median()),
                "critical": float(smelly[m].quantile(0.75))} for m in CONSENSUS}


def breaches(X: pd.DataFrame, thr: dict) -> tuple[np.ndarray, np.ndarray]:
    """Boolean matrices (rows x consensus metrics): value > warning, value > critical."""
    warn = np.column_stack([X[m].to_numpy() > thr[m]["warning"] for m in CONSENSUS])
    crit = np.column_stack([X[m].to_numpy() > thr[m]["critical"] for m in CONSENSUS])
    return warn, crit


def gate_tiers(prob: np.ndarray, n_crit: np.ndarray, c_elev: float, c_crit: float) -> np.ndarray:
    """0 low, 1 elevated, 2 critical. Same rule as backend/predictor.py `_risk_tier`."""
    tier = np.ones(len(prob), dtype=np.int8)
    tier[(prob < c_elev) & (n_crit == 0)] = 0
    tier[(prob >= c_crit) | (n_crit >= MIN_CRIT_FLAGS)] = 2
    return tier


def threshold_tiers(n_warn: np.ndarray, n_crit: np.ndarray) -> np.ndarray:
    """Baseline B2: the highest threshold level any consensus metric reaches."""
    tier = np.zeros(len(n_warn), dtype=np.int8)
    tier[n_warn >= 1] = 1
    tier[n_crit >= 1] = 2
    return tier


# ----------------------------- cut-off learning -----------------------------
def learn_elevated_cutoff(prob, y, always_flagged, target_recall) -> float:
    """Largest c such that recall of (prob >= c) OR always_flagged reaches target_recall.

    Rows with a critical breach are flagged whatever their probability, so only the
    remaining rows are ranked. Recall of the union grows as c falls, so the largest
    such c meets the target with the fewest flags.
    """
    need = math.ceil(target_recall * int(y.sum())) - int(y[always_flagged].sum())
    if need <= 0:
        return 1.0 + 1e-9  # breaches alone reach the target; the model adds no flags
    rest = ~always_flagged
    order = np.argsort(-prob[rest], kind="stable")
    p_sorted = prob[rest][order]
    cum_tp = np.cumsum(y[rest][order])
    k = min(int(np.searchsorted(cum_tp, need)), len(p_sorted) - 1)
    return float(p_sorted[k])  # ties at this value are included by ">=", recall only rises


def learn_critical_cutoff(prob, y, target_precision, min_support) -> tuple[float, bool]:
    """Smallest c (most recall) with precision(prob >= c) >= target over >= min_support rows.

    Returns (cut-off, target_reached). If the target is out of reach, falls back to
    the most precise cut-off that still keeps min_support rows.
    """
    order = np.argsort(-prob, kind="stable")
    p_sorted, y_sorted = prob[order], y[order]
    k = np.arange(1, len(p_sorted) + 1)
    prec = np.cumsum(y_sorted) / k
    end_of_tie = np.r_[p_sorted[1:] != p_sorted[:-1], True]  # real cut points only
    valid = end_of_tie & (k >= min_support)
    if not valid.any():
        valid = end_of_tie
    ok = valid & (prec >= target_precision)
    if ok.any():
        return float(p_sorted[np.flatnonzero(ok)[-1]]), True
    cand = np.flatnonzero(valid)
    return float(p_sorted[cand[np.argmax(prec[cand])]]), False


def f1_optimal_threshold(values: np.ndarray, y: np.ndarray) -> float:
    """Training threshold t maximising F1 of 'value > t' (a validated single-metric rule)."""
    order = np.argsort(-values, kind="stable")
    v, ys = values[order], y[order]
    f1 = 2 * np.cumsum(ys) / (np.arange(1, len(v) + 1) + ys.sum())  # 2TP / (flagged + P)
    ends = np.flatnonzero(np.r_[v[1:] != v[:-1], True])
    i = int(ends[np.argmax(f1[ends])])
    return float((v[i] + v[i + 1]) / 2) if i + 1 < len(v) else float(v[i] - 1)


def inner_oof_prob(X: pd.DataFrame, y: np.ndarray, groups: np.ndarray) -> np.ndarray:
    """Out-of-fold probabilities inside a training fold, grouped by project."""
    oof = np.full(len(y), np.nan)
    inner = StratifiedGroupKFold(n_splits=INNER_SPLITS, shuffle=True, random_state=SEED)
    for a, b in inner.split(X, y, groups):
        oof[b] = make_model().fit(X.iloc[a], y[a]).predict_proba(X.iloc[b])[:, 1]
    return oof


# ----------------------------- scoring helpers -----------------------------
def binary_scores(y: np.ndarray, flag: np.ndarray) -> dict:
    flag = flag.astype(bool)
    n_flag, tp, pos = int(flag.sum()), int((flag & (y == 1)).sum()), int(y.sum())
    return {
        "precision": tp / n_flag if n_flag else 0.0,
        "recall": tp / pos if pos else 0.0,
        "f1": float(f1_score(y, flag, zero_division=0)),
        "mcc": float(matthews_corrcoef(y, flag)),
        "flag_rate": n_flag / len(y),
        "reviewed_per_true_smell": n_flag / tp if tp else None,
    }


def tier_profile(y: np.ndarray, tier: np.ndarray) -> dict:
    pos = int(y.sum())
    out = {}
    for t, name in enumerate(TIERS):
        m = tier == t
        out[name] = {"n": int(m.sum()), "share": float(m.mean()),
                     "smelly_rate": float(y[m].mean()) if m.any() else None,
                     "share_of_smells": float(y[m].sum() / pos) if pos else None}
    return out


def eval_tiered(y: np.ndarray, tier: np.ndarray) -> dict:
    return {"flagged": binary_scores(y, tier >= 1),
            "blocked": binary_scores(y, tier == 2),
            "tiers": tier_profile(y, tier),
            "pr_auc_tier_score": float(average_precision_score(y, tier))}


def mean_std(values: list) -> dict:
    vals = [v for v in values if v is not None]
    return {"mean": float(np.mean(vals)) if vals else None,
            "std": float(np.std(vals)) if vals else None}


def get_path(d: dict, path: str):
    for key in path.split("."):
        d = d[key]
    return d


def jaccard(a, b) -> float:
    a, b = set(a), set(b)
    return len(a & b) / len(a | b) if a | b else 1.0


# ----------------------------- N2: rules as detectors -----------------------------
def rule_scores(y_te, X_te, warn_te, crit_te, X_tr, y_tr) -> dict:
    n_warn, n_crit = warn_te.sum(axis=1), crit_te.sum(axis=1)
    out = {
        "single_warning": {m: binary_scores(y_te, warn_te[:, j]) for j, m in enumerate(CONSENSUS)},
        "single_critical": {m: binary_scores(y_te, crit_te[:, j]) for j, m in enumerate(CONSENSUS)},
        "k_of_n_warning": {str(k): binary_scores(y_te, n_warn >= k) for k in range(1, len(CONSENSUS) + 1)},
        "k_of_n_critical": {str(k): binary_scores(y_te, n_crit >= k) for k in range(1, len(CONSENSUS) + 1)},
        "single_f1_validated": {},
    }
    for m in CONSENSUS:
        t = f1_optimal_threshold(X_tr[m].to_numpy(), y_tr)
        out["single_f1_validated"][m] = {"threshold": t,
                                         **binary_scores(y_te, X_te[m].to_numpy() > t)}
    any_crit = n_crit >= 1
    out["breach_redundancy"] = {
        "p_two_or_more_given_one": float((n_crit >= 2)[any_crit].mean()) if any_crit.any() else None,
        "mean_breaches_given_one": float(n_crit[any_crit].mean()) if any_crit.any() else None,
    }
    return out


# ----------------------------- N4: explanation faithfulness -----------------------------
def chance_hit(m_breached: np.ndarray, n_feat: int = len(FEATURES), k: int = TOP_K) -> np.ndarray:
    """P(a random top-k set of n_feat features contains at least one of m breached ones)."""
    return np.array([1 - math.comb(n_feat - m, k) / math.comb(n_feat, k) for m in m_breached])


def breach_overlap(top_idx: np.ndarray, breach_mat: np.ndarray, rows: np.ndarray) -> dict:
    """On `rows` with >= 1 breach: does the top-k explanation name a breached metric?"""
    rows = rows & breach_mat.any(axis=1)
    if not rows.any():
        return {"n": 0, "hit_rate": None, "chance_hit_rate": None}
    cons_pos = {f: j for j, f in enumerate(CONS_IDX)}  # feature index -> consensus column
    hits = []
    for r in np.flatnonzero(rows):
        named = [cons_pos[i] for i in top_idx[r] if i in cons_pos]
        hits.append(bool(breach_mat[r, named].any()) if named else False)
    return {"n": int(rows.sum()), "hit_rate": float(np.mean(hits)),
            "chance_hit_rate": float(chance_hit(breach_mat[rows].sum(axis=1)).mean())}


def cross_model_stability(models: list, X: pd.DataFrame, y: np.ndarray) -> dict:
    """Same rows explained by the 5 fold models: would a retrained model give the same reason?"""
    tops = [top_k(shap_contribs(m, X)) for m in models]
    pair_j = np.array([[jaccard(tops[a][r], tops[b][r]) for a, b in combinations(range(len(models)), 2)]
                       for r in range(len(X))])
    same_set = np.array([all(set(t[r]) == set(tops[0][r]) for t in tops) for r in range(len(X))])
    same_top1 = np.array([all(t[r][0] == tops[0][r][0] for t in tops) for r in range(len(X))])
    smelly = y == 1

    def summarise(mask):
        return {"n": int(mask.sum()),
                "mean_pairwise_jaccard_top3": float(pair_j[mask].mean()),
                "share_identical_top3_all_models": float(same_set[mask].mean()),
                "share_identical_top1_all_models": float(same_top1[mask].mean())}

    return {"all": summarise(np.ones(len(X), bool)), "smelly": summarise(smelly)}


# ----------------------------- explanation text -----------------------------
def reason_text(tier: str, prob: float, values: dict, thr: dict, contrib: np.ndarray) -> str:
    """The short reason a developer would read next to a flagged entity."""
    parts = [f"{tier}: smell probability {prob:.0%}"]
    crit = [m for m in CONSENSUS if values[m] > thr[m]["critical"]]
    warn = [m for m in CONSENSUS if thr[m]["warning"] < values[m] <= thr[m]["critical"]]
    if crit:
        parts.append("above critical: " + ", ".join(
            f"{m} {values[m]:.4g} > {thr[m]['critical']:.4g}" for m in crit))
    if warn:
        parts.append("above warning: " + ", ".join(
            f"{m} {values[m]:.4g} > {thr[m]['warning']:.4g}" for m in warn))
    top = top_k(contrib[None, :])[0]
    parts.append("largest contributions: " + ", ".join(
        f"{FEATURES[i]} {contrib[i]:+.2f}" for i in top))
    return "; ".join(parts)


# ----------------------------- parity with the deployed API -----------------------------
def policy_parity_check(prob, n_crit, c_elev, c_crit, n: int = 2000) -> str:
    """Confirm gate_tiers() gives the same tier as backend/predictor.py `_risk_tier`."""
    try:
        sys.path.insert(0, str(BACKEND))
        from predictor import Predictor  # noqa: E402  (backend is not a package)
    except Exception as exc:  # pragma: no cover - backend missing or not importable
        return f"skipped ({exc.__class__.__name__})"
    fake = SimpleNamespace(_tiers={"low": {"max_probability": c_elev},
                                   "critical": {"min_probability": c_crit,
                                                "min_critical_flags": MIN_CRIT_FLAGS}})
    rng = np.random.default_rng(SEED)
    idx = rng.choice(len(prob), size=min(n, len(prob)), replace=False)
    ours = gate_tiers(prob[idx], n_crit[idx], c_elev, c_crit)
    for j, i in enumerate(idx):
        flags = [{"level": "critical"}] * int(n_crit[i])
        if TIERS.index(Predictor._risk_tier(fake, float(prob[i]), flags)) != ours[j]:
            return "FAILED"
    return f"passed ({len(idx)} rows)"


# ----------------------------- Wilcoxon over folds -----------------------------
def paired_test(a: list, b: list) -> dict:
    a, b = np.asarray(a, float), np.asarray(b, float)
    n = len(a)
    res = {"mean_a": float(a.mean()), "mean_b": float(b.mean()), "mean_diff": float((a - b).mean()),
           "n_folds": n, "min_attainable_p_two_sided": 2 / 2 ** n}
    if np.allclose(a - b, 0):
        return {**res, "statistic": None, "p_two_sided": None, "note": "all fold differences are zero"}
    st = wilcoxon(a, b, alternative="two-sided")
    return {**res, "statistic": float(st.statistic), "p_two_sided": float(st.pvalue)}


COMPARISONS = [
    # (label, policy A, policy B, metric path)
    ("gate vs B1: flagged recall", "gate", "b1_model_0_5", "flagged.recall"),
    ("gate vs B1: flagged precision", "gate", "b1_model_0_5", "flagged.precision"),
    ("gate vs B1: flagged MCC", "gate", "b1_model_0_5", "flagged.mcc"),
    ("gate vs B1: flag rate", "gate", "b1_model_0_5", "flagged.flag_rate"),
    ("gate vs B2: flagged recall", "gate", "b2_thresholds", "flagged.recall"),
    ("gate vs B2: flagged precision", "gate", "b2_thresholds", "flagged.precision"),
    ("gate vs B2: flag rate", "gate", "b2_thresholds", "flagged.flag_rate"),
    ("gate vs B2: blocked precision", "gate", "b2_thresholds", "blocked.precision"),
    ("gate vs B2: block rate", "gate", "b2_thresholds", "blocked.flag_rate"),
    ("matched gate vs B2: flagged recall", "gate_matched", "b2_thresholds", "flagged.recall"),
    ("matched gate vs B2: flag rate", "gate_matched", "b2_thresholds", "flagged.flag_rate"),
    ("matched gate vs B2: flagged precision", "gate_matched", "b2_thresholds", "flagged.precision"),
]


# ----------------------------- main evaluation -----------------------------
def evaluate(df: pd.DataFrame) -> dict:
    y_all = df[TARGET].to_numpy().astype(int)
    folds = list(cvmod.split_indices(df))
    rq1 = json.loads((ARTIFACTS / "rq1_importance.json").read_text(encoding="utf-8"))
    rq1_perm_top3 = [r["feature"] for r in rq1["fixes"]["permutation_importance"]["ranked"][:TOP_K]]
    strict = set(rq1["consensus"]["strict_intersection_5of5"])

    per_fold, models = [], []
    oof_prob = np.full(len(df), np.nan)
    examples_pool = []

    for fold, tr, te in folds:
        t0 = time.perf_counter()
        d_tr, d_te = df.iloc[tr], df.iloc[te]
        X_tr, X_te = d_tr[FEATURES], d_te[FEATURES]
        y_tr, y_te = y_all[tr], y_all[te]

        # ---- learned on the training fold only ----
        thr = fit_metric_thresholds(d_tr)
        warn_tr, crit_tr = breaches(X_tr, thr)
        p_inner = inner_oof_prob(X_tr, y_tr, d_tr[GROUP].to_numpy())
        any_crit_tr = crit_tr.sum(axis=1) >= 1
        c_elev = learn_elevated_cutoff(p_inner, y_tr, any_crit_tr, RECALL_TARGET)
        c_crit, crit_reached = learn_critical_cutoff(p_inner, y_tr, PRECISION_TARGET, MIN_CRIT_SUPPORT)
        c_crit_raised = c_crit < c_elev
        c_crit = max(c_crit, c_elev)

        b2_train_recall = binary_scores(y_tr, warn_tr.sum(axis=1) >= 1)["recall"]
        c_elev_m = learn_elevated_cutoff(p_inner, y_tr, any_crit_tr, b2_train_recall)
        c_crit_m = max(c_crit, c_elev_m)

        model = make_model().fit(X_tr, y_tr)
        models.append(model)
        fit_s = time.perf_counter() - t0

        # ---- scored once on the test fold (timed: this is the per-run gate work) ----
        t1 = time.perf_counter()
        prob = model.predict_proba(X_te)[:, 1]
        contrib = shap_contribs(model, X_te)
        warn_te, crit_te = breaches(X_te, thr)
        n_warn, n_crit = warn_te.sum(axis=1), crit_te.sum(axis=1)
        tier = gate_tiers(prob, n_crit, c_elev, c_crit)
        tops = top_k(contrib)
        score_s = time.perf_counter() - t1

        tier_m = gate_tiers(prob, n_crit, c_elev_m, c_crit_m)
        tier_b2 = threshold_tiers(n_warn, n_crit)
        oof_prob[te] = prob

        flagged = tier >= 1
        global_top = [FEATURES[i] for i in np.argsort(-np.abs(contrib).mean(axis=0), kind="stable")[:TOP_K]]
        flagged_top_feats = [FEATURES[i] for i in tops[flagged].ravel()]

        fold_res = {
            "fold": fold, "n_train": len(tr), "n_test": len(te),
            "test_smelly_rate": float(y_te.mean()),
            "learned": {
                "metric_thresholds": thr,
                "c_elev": c_elev, "c_crit": c_crit,
                "c_crit_precision_target_reached": crit_reached,
                "c_crit_raised_to_c_elev": bool(c_crit_raised),
                "b2_train_recall": b2_train_recall,
                "c_elev_matched": c_elev_m, "c_crit_matched": c_crit_m,
            },
            "policies": {
                "gate": eval_tiered(y_te, tier),
                "gate_matched": eval_tiered(y_te, tier_m),
                "b1_model_0_5": {"flagged": binary_scores(y_te, prob >= 0.5)},
                "b2_thresholds": eval_tiered(y_te, tier_b2),
            },
            "model_pr_auc": float(average_precision_score(y_te, prob)),
            "rules": rule_scores(y_te, X_te, warn_te, crit_te, X_tr, y_tr),
            "explanations": {
                "global_top3": global_top,
                "jaccard_global_top3_vs_rq1_permutation_top3": jaccard(global_top, rq1_perm_top3),
                "flagged_top3_share_in_consensus": float(np.mean([f in CONSENSUS for f in flagged_top_feats]))
                if flagged_top_feats else None,
                "flagged_top3_share_in_strict_consensus": float(np.mean([f in strict for f in flagged_top_feats]))
                if flagged_top_feats else None,
                "overlap_with_critical_breaches": breach_overlap(tops, crit_te, flagged),
                "overlap_with_warning_breaches": breach_overlap(tops, warn_te, flagged),
            },
            "timing": {"fit_seconds": fit_s, "score_seconds": score_s,
                       "score_ms_per_1000_entities": 1000 * score_s / len(te) * 1000},
        }
        per_fold.append(fold_res)

        # keep a few rows for readable example reasons
        for name, mask in [("critical", tier == 2), ("elevated", tier == 1)]:
            for r in np.flatnonzero(mask)[:200]:
                examples_pool.append((name, fold, int(te[r]), float(prob[r]), int(n_crit[r]), contrib[r], thr))

        g = fold_res["policies"]["gate"]
        print(f"  fold {fold}: c_elev {c_elev:.3f}  c_crit {c_crit:.3f}{'' if crit_reached else ' (P target not reached)'}  "
              f"flagged R {g['flagged']['recall']:.3f} P {g['flagged']['precision']:.3f} "
              f"rate {g['flagged']['flag_rate']:.3f} | blocked P {g['blocked']['precision']:.3f} "
              f"rate {g['blocked']['flag_rate']:.3f}  ({fit_s:.0f}s fit)")

    return {"per_fold": per_fold, "models": models, "oof_prob": oof_prob, "examples_pool": examples_pool}


def aggregate(per_fold: list) -> dict:
    """Mean +/- std over folds for every numeric leaf we report."""
    def ms(path):
        return mean_std([get_path(f, path) for f in per_fold])

    pol = {}
    for name in ["gate", "gate_matched", "b1_model_0_5", "b2_thresholds"]:
        levels = ["flagged"] if name == "b1_model_0_5" else ["flagged", "blocked"]
        pol[name] = {lvl: {k: ms(f"policies.{name}.{lvl}.{k}")
                           for k in ["precision", "recall", "f1", "mcc", "flag_rate", "reviewed_per_true_smell"]}
                     for lvl in levels}
        if name != "b1_model_0_5":
            pol[name]["tiers"] = {t: {k: ms(f"policies.{name}.tiers.{t}.{k}")
                                      for k in ["share", "smelly_rate", "share_of_smells"]} for t in TIERS}
            pol[name]["pr_auc_tier_score"] = ms(f"policies.{name}.pr_auc_tier_score")

    rules = {}
    for fam in ["single_warning", "single_critical", "single_f1_validated", "k_of_n_warning", "k_of_n_critical"]:
        keys = per_fold[0]["rules"][fam].keys()
        rules[fam] = {k: {s: ms(f"rules.{fam}.{k}.{s}") for s in ["precision", "recall", "f1", "flag_rate"]}
                      for k in keys}
    rules["breach_redundancy"] = {k: ms(f"rules.breach_redundancy.{k}")
                                  for k in ["p_two_or_more_given_one", "mean_breaches_given_one"]}

    expl = {k: ms(f"explanations.{k}") for k in
            ["jaccard_global_top3_vs_rq1_permutation_top3", "flagged_top3_share_in_consensus",
             "flagged_top3_share_in_strict_consensus"]}
    for lvl in ["critical", "warning"]:
        expl[f"overlap_with_{lvl}_breaches"] = {
            k: ms(f"explanations.overlap_with_{lvl}_breaches.{k}") for k in ["hit_rate", "chance_hit_rate"]}
    tops = [f["explanations"]["global_top3"] for f in per_fold]
    expl["global_top3_pairwise_jaccard_across_folds"] = mean_std(
        [jaccard(a, b) for a, b in combinations(tops, 2)])

    learned = {k: ms(f"learned.{k}") for k in ["c_elev", "c_crit", "b2_train_recall", "c_elev_matched"]}
    learned["c_crit_precision_target_reached_folds"] = sum(
        f["learned"]["c_crit_precision_target_reached"] for f in per_fold)

    return {"policies": pol, "model_pr_auc": ms("model_pr_auc"), "rules": rules,
            "explanations": expl, "learned": learned,
            "timing": {k: ms(f"timing.{k}") for k in ["fit_seconds", "score_ms_per_1000_entities"]}}


def deployment_cutoffs(df: pd.DataFrame, oof_prob: np.ndarray) -> dict:
    """Cut-offs for the model refit on all data, from pooled out-of-fold probabilities."""
    y = df[TARGET].to_numpy().astype(int)
    thr = fit_metric_thresholds(df)
    _, crit = breaches(df[FEATURES], thr)
    any_crit = crit.sum(axis=1) >= 1
    c_elev = learn_elevated_cutoff(oof_prob, y, any_crit, RECALL_TARGET)
    c_crit, reached = learn_critical_cutoff(oof_prob, y, PRECISION_TARGET, MIN_CRIT_SUPPORT)
    deployed = json.loads((BACKEND / "model" / "thresholds.json").read_text(encoding="utf-8"))
    same_thr = all(np.isclose(thr[m]["warning"], deployed["metric_thresholds"][m]["warning"]) and
                   np.isclose(thr[m]["critical"], deployed["metric_thresholds"][m]["critical"])
                   for m in CONSENSUS)
    return {"c_elev": c_elev, "c_crit": max(c_crit, c_elev), "c_crit_precision_target_reached": reached,
            "source": "pooled grouped-CV out-of-fold probabilities + full-data metric thresholds",
            "metric_thresholds_match_deployed": bool(same_thr),
            "currently_deployed": {"c_elev": deployed["risk_tiers"]["low"]["max_probability"],
                                   "c_crit": deployed["risk_tiers"]["critical"]["min_probability"]},
            "_n_crit_full": crit.sum(axis=1)}


def pick_examples(df: pd.DataFrame, pool: list, c_elev: float) -> list:
    """Three readable reasons: highest-risk critical, a breach-only critical, a typical elevated."""
    picks = []
    crit = sorted([e for e in pool if e[0] == "critical"], key=lambda e: -e[3])
    if crit:
        picks.append(("critical, model and thresholds agree", crit[0]))
    breach_only = [e for e in pool if e[0] == "critical" and e[3] < c_elev and e[4] >= MIN_CRIT_FLAGS]
    if breach_only:
        picks.append(("critical from breaches although the model score is low", breach_only[0]))
    elev = sorted([e for e in pool if e[0] == "elevated"], key=lambda e: e[3])
    if elev:
        picks.append(("elevated, typical", elev[len(elev) // 2]))
    out = []
    for label, (tier, fold, row, prob, _, contrib, thr) in picks:
        rec = df.iloc[row]
        values = {m: float(rec[m]) for m in FEATURES}
        out.append({"case": label, "fold": fold, "project": str(rec[GROUP]), "class": str(rec["Class"]),
                    "smelly": int(rec[TARGET]),
                    "reason": reason_text(tier, prob, values, thr, contrib)})
    return out


def main() -> None:
    df = cvmod.load_clean()
    if SMOKE:
        keep, _ = train_test_split(np.arange(len(df)), train_size=SMOKE_ROWS,
                                   stratify=df[TARGET], random_state=SEED)
        df = df.iloc[np.sort(keep)].reset_index(drop=True)
    print(f"Gate evaluation ({'SMOKE' if SMOKE else 'full'}): {len(df):,} rows, "
          f"{CFG['cv']['n_splits']} grouped folds, recall target {RECALL_TARGET}, "
          f"precision target {PRECISION_TARGET}")

    ev = evaluate(df)
    per_fold = ev["per_fold"]
    agg = aggregate(per_fold)

    tests = {}
    for label, a, b, path in COMPARISONS:
        tests[label] = paired_test([get_path(f["policies"][a], path) for f in per_fold],
                                   [get_path(f["policies"][b], path) for f in per_fold])

    gm = [f["policies"]["gate_matched"]["flagged"] for f in per_fold]
    b2 = [f["policies"]["b2_thresholds"]["flagged"] for f in per_fold]
    success = {
        "criterion": "at a recall at least equal to the paper-style thresholds (B2), the gate flags fewer entities",
        "folds_recall_not_lower": int(sum(g["recall"] >= t["recall"] for g, t in zip(gm, b2))),
        "folds_fewer_flags": int(sum(g["flag_rate"] < t["flag_rate"] for g, t in zip(gm, b2))),
        "folds_both": int(sum(g["recall"] >= t["recall"] and g["flag_rate"] < t["flag_rate"]
                              for g, t in zip(gm, b2))),
        "n_folds": len(per_fold),
    }

    print("Explanation stability across the 5 fold models ...")
    sample, _ = train_test_split(np.arange(len(df)), train_size=min(N4_SAMPLE, len(df) - 2),
                                 stratify=df[TARGET], random_state=SEED)
    stability = cross_model_stability(ev["models"], df.iloc[sample][FEATURES],
                                      df.iloc[sample][TARGET].to_numpy())

    print("Deployment cut-offs, API parity check, model load time ...")
    deploy = deployment_cutoffs(df, ev["oof_prob"])
    n_crit_full = deploy.pop("_n_crit_full")
    parity = policy_parity_check(ev["oof_prob"], n_crit_full, deploy["c_elev"], deploy["c_crit"])
    t0 = time.perf_counter()
    joblib.load(BACKEND / "model" / "model.joblib")
    load_s = time.perf_counter() - t0

    result = {
        "generated_at": datetime.now(timezone.utc).isoformat(),
        "seed": SEED, "smoke": SMOKE, "rows": len(df),
        "cv": {"strategy": CFG["cv"]["strategy"], "n_splits": CFG["cv"]["n_splits"], "group": GROUP,
               "inner_splits_for_cutoffs": INNER_SPLITS},
        "preregistered": {"recall_target": RECALL_TARGET, "precision_target": PRECISION_TARGET,
                          "min_crit_support": MIN_CRIT_SUPPORT, "min_critical_flags": MIN_CRIT_FLAGS,
                          "top_k": TOP_K, "model": "XGBoost replication config behind SMOTE (D5.3)"},
        "consensus_metrics": CONSENSUS,
        "policy_definitions": {
            "gate": "critical: p >= c_crit or >= 2 critical breaches; low: p < c_elev and no critical "
                    "breach; else elevated. c_elev reaches the recall target, c_crit the precision target.",
            "gate_matched": "same policy, recall target = B2's training-fold recall",
            "b1_model_0_5": "flagged if p >= 0.5",
            "b2_thresholds": "critical if any metric > critical; elevated if any metric > warning; else low",
        },
        "summary": agg,
        "wilcoxon": tests,
        "success_criterion": success,
        "explanation_stability_across_models": {**stability, "sample_rows": int(len(sample))},
        "deployment_cutoffs": deploy,
        "api_policy_parity": parity,
        "ci_cost": {
            "model_load_seconds": load_s,
            "score_ms_per_1000_entities": agg["timing"]["score_ms_per_1000_entities"],
            "machine": f"{platform.system()} {platform.machine()}, {os.cpu_count()} logical CPUs",
            "excludes": "metric extraction from source (not built yet) and runner start-up",
        },
        "examples": pick_examples(df, ev["examples_pool"], deploy["c_elev"]),
        "per_fold": per_fold,
    }

    ARTIFACTS.mkdir(parents=True, exist_ok=True)
    (ARTIFACTS / "gate_eval.json").write_text(json.dumps(result, indent=2), encoding="utf-8")
    REPORTS.mkdir(parents=True, exist_ok=True)
    (REPORTS / "gate_eval_summary.md").write_text(render_report(result), encoding="utf-8")

    s = agg["policies"]
    print(f"\nFlagged (mean over folds)    recall  precision  flag rate")
    for name in ["gate", "gate_matched", "b1_model_0_5", "b2_thresholds"]:
        f = s[name]["flagged"]
        print(f"  {name:16s}           {f['recall']['mean']:.3f}   {f['precision']['mean']:.3f}      "
              f"{f['flag_rate']['mean']:.3f}")
    print(f"Success criterion: {success['folds_both']}/{success['n_folds']} folds")
    print(f"Deployment cut-offs: c_elev {deploy['c_elev']:.3f}, c_crit {deploy['c_crit']:.3f} "
          f"(deployed now: {deploy['currently_deployed']})")
    print(f"API policy parity: {parity}")
    print(f"Wrote {ARTIFACTS / 'gate_eval.json'} and {REPORTS / 'gate_eval_summary.md'}")


# ----------------------------- report -----------------------------
def _f(x, d=3):
    return "n/a" if x is None else f"{x:.{d}f}"


def _ms(m, d=3):
    return "n/a" if m["mean"] is None else f"{m['mean']:.{d}f} ± {m['std']:.{d}f}"


def render_report(r: dict) -> str:
    s, pre = r["summary"], r["preregistered"]
    pol = s["policies"]
    names = {"gate": f"Gate (recall target {pre['recall_target']})",
             "gate_matched": "Gate (recall matched to B2)",
             "b1_model_0_5": "B1: model at 0.5", "b2_thresholds": "B2: thresholds alone"}
    L = []
    w = L.append
    w("# Explainable quality gate: offline evaluation (N1-N4)\n")
    w(f"Generated by `python -m ml.src.gate_eval` at {r['generated_at']} "
      f"({'SMOKE run, not final' if r['smoke'] else 'full run'}; {r['rows']:,} rows; "
      f"{r['cv']['n_splits']}-fold grouped CV on `{r['cv']['group']}`, the same folds as RQ3). "
      f"Every number below comes from `ml/artifacts/gate_eval.json`.\n")
    w("## Setup\n")
    w(f"- Pre-registered: elevated cut-off reaches **recall {pre['recall_target']}** of smelly entities "
      f"(flagged = elevated or critical); critical cut-off reaches **precision {pre['precision_target']}** "
      f"(at least {pre['min_crit_support']} training rows); critical also on "
      f">= {pre['min_critical_flags']} critical breaches; explanations show the top {pre['top_k']} SHAP values.")
    w(f"- Cut-offs and metric thresholds are learned on each training fold only (cut-offs from "
      f"{r['cv']['inner_splits_for_cutoffs']}-fold inner out-of-fold probabilities, grouped by project). "
      f"The test fold is scored once.")
    w(f"- Consensus metrics used for breaches: {', '.join(r['consensus_metrics'])}.")
    lr = s["learned"]
    w(f"- Learned cut-offs (mean ± std over folds): c_elev {_ms(lr['c_elev'])}, c_crit {_ms(lr['c_crit'])}; "
      f"precision target reached in {lr['c_crit_precision_target_reached_folds']}/{r['cv']['n_splits']} folds.")
    w(f"- Tier logic matches the API (`backend/predictor.py`): {r['api_policy_parity']}.\n")

    w("## N1. Does the tiered gate keep the model's detection quality?\n")
    w("Flagged = the entity needs a look (elevated or critical). Mean ± std over test folds.\n")
    w("| Policy | Recall | Precision | F1 | MCC | Flag rate |")
    w("|---|---|---|---|---|---|")
    for k, label in names.items():
        f = pol[k]["flagged"]
        w(f"| {label} | {_ms(f['recall'])} | {_ms(f['precision'])} | {_ms(f['f1'])} | {_ms(f['mcc'])} | "
          f"{_ms(f['flag_rate'])} |")
    w("")
    w("Blocked = critical tier only (the check fails).\n")
    w("| Policy | Recall | Precision | MCC | Block rate | Tier-score PR-AUC |")
    w("|---|---|---|---|---|---|")
    for k in ["gate", "gate_matched", "b2_thresholds"]:
        b = pol[k]["blocked"]
        w(f"| {names[k]} | {_ms(b['recall'])} | {_ms(b['precision'])} | {_ms(b['mcc'])} | "
          f"{_ms(b['flag_rate'])} | {_ms(pol[k]['pr_auc_tier_score'])} |")
    w(f"\nModel probability PR-AUC (reference, same model as B1): {_ms(s['model_pr_auc'])}.\n")

    w("## N2. Thresholds as detectors: single, validated and combined rules\n")
    rules = s["rules"]
    w("| Rule (test folds) | Best metric / k | Precision | Recall | F1 | Flag rate |")
    w("|---|---|---|---|---|---|")
    for fam, label in [("single_warning", "Single metric > warning (paper)"),
                       ("single_critical", "Single metric > critical (paper)"),
                       ("single_f1_validated", "Single metric, F1-optimal on train (validated)"),
                       ("k_of_n_warning", "At least k metrics > warning (combined)"),
                       ("k_of_n_critical", "At least k metrics > critical (combined)")]:
        best = max(rules[fam], key=lambda k: rules[fam][k]["f1"]["mean"] or -1)
        b = rules[fam][best]
        w(f"| {label} | {best} | {_ms(b['precision'])} | {_ms(b['recall'])} | {_ms(b['f1'])} | "
          f"{_ms(b['flag_rate'])} |")
    red = rules["breach_redundancy"]
    w(f"\nBreach redundancy: given one critical breach, P(two or more) = "
      f"{_ms(red['p_two_or_more_given_one'])}; mean breaches = {_ms(red['mean_breaches_given_one'], 2)}. "
      f"The consensus metrics are near-collinear, so \"two or more critical breaches\" is close to "
      f"\"any critical breach\".\n")

    w("## N3. Review workload and CI cost\n")
    w("| Policy | Flag rate | Entities reviewed per true smell found |")
    w("|---|---|---|")
    for k, label in names.items():
        f = pol[k]["flagged"]
        w(f"| {label} | {_ms(f['flag_rate'])} | {_ms(f['reviewed_per_true_smell'], 2)} |")
    w("\nGate tiers (pre-registered gate):\n")
    w("| Tier | Share of entities | Smelly rate in tier | Share of all smells |")
    w("|---|---|---|---|")
    for t in TIERS:
        x = pol["gate"]["tiers"][t]
        w(f"| {t} | {_ms(x['share'])} | {_ms(x['smelly_rate'])} | {_ms(x['share_of_smells'])} |")
    ci = r["ci_cost"]
    w(f"\nCI cost: scoring + SHAP + breaches + tiers takes {_ms(ci['score_ms_per_1000_entities'], 1)} ms "
      f"per 1,000 entities; loading the deployed model takes {ci['model_load_seconds']:.2f} s "
      f"({ci['machine']}). Excludes {ci['excludes']}.\n")

    w("## N4. Are the explanations stable and faithful?\n")
    e, st = s["explanations"], r["explanation_stability_across_models"]
    w(f"- Global top-3 SHAP features agree across folds: mean pairwise Jaccard "
      f"{_ms(e['global_top3_pairwise_jaccard_across_folds'])}.")
    w(f"- Same entity, 5 fold models ({st['sample_rows']:,} sampled rows): mean pairwise Jaccard of top-3 "
      f"{_f(st['all']['mean_pairwise_jaccard_top3'])}; identical top-3 set in all 5 models "
      f"{_f(st['all']['share_identical_top3_all_models'])}; identical top-1 "
      f"{_f(st['all']['share_identical_top1_all_models'])}. Smelly rows only: "
      f"{_f(st['smelly']['mean_pairwise_jaccard_top3'])} / {_f(st['smelly']['share_identical_top3_all_models'])} / "
      f"{_f(st['smelly']['share_identical_top1_all_models'])}.")
    w(f"- Against the global RQ1 ranking: Jaccard(fold top-3, RQ1 permutation top-3) "
      f"{_ms(e['jaccard_global_top3_vs_rq1_permutation_top3'])}; share of flagged entities' top-3 features "
      f"in the RQ1 consensus {_ms(e['flagged_top3_share_in_consensus'])} "
      f"(strict 5/5 list {_ms(e['flagged_top3_share_in_strict_consensus'])}).")
    for lvl in ["critical", "warning"]:
        o = e[f"overlap_with_{lvl}_breaches"]
        w(f"- Flagged entities with a {lvl} breach: top-3 names a breached metric in "
          f"{_ms(o['hit_rate'])} of cases (chance level for a random top-3: {_ms(o['chance_hit_rate'])}).")
    w("")

    w("## Statistical tests (Wilcoxon signed-rank over folds)\n")
    n = r["cv"]["n_splits"]
    w(f"With {n} folds the smallest two-sided p-value an exact Wilcoxon test can return is "
      f"{2 / 2 ** n:.4f}, so p < 0.05 is not attainable; read direction and consistency across folds.\n")
    w("| Comparison | Mean A | Mean B | Mean diff | W | p (two-sided) |")
    w("|---|---|---|---|---|---|")
    for label, t in r["wilcoxon"].items():
        w(f"| {label} | {_f(t['mean_a'])} | {_f(t['mean_b'])} | {_f(t['mean_diff'])} | "
          f"{_f(t['statistic'], 1)} | {_f(t['p_two_sided'], 4)} |")
    sc = r["success_criterion"]
    w(f"\n**Success criterion** ({sc['criterion']}): recall not lower in {sc['folds_recall_not_lower']}/"
      f"{sc['n_folds']} folds, fewer flags in {sc['folds_fewer_flags']}/{sc['n_folds']}, both in "
      f"**{sc['folds_both']}/{sc['n_folds']}** folds.\n")

    d = r["deployment_cutoffs"]
    w("## Cut-offs for the deployed model\n")
    w(f"Learned from {d['source']}: **c_elev {d['c_elev']:.3f}**, **c_crit {d['c_crit']:.3f}** "
      f"(precision target reached: {d['c_crit_precision_target_reached']}). Currently deployed in "
      f"`backend/model/thresholds.json`: c_elev {d['currently_deployed']['c_elev']}, "
      f"c_crit {d['currently_deployed']['c_crit']} (hand-set in CLAUDE.md). Metric thresholds match the "
      f"deployed ones: {d['metric_thresholds_match_deployed']}.\n")

    w("## Example reasons (what a developer would read)\n")
    for ex in r["examples"]:
        w(f"- *{ex['case']}* ({ex['project']}, `{ex['class']}`, actually smelly: {bool(ex['smelly'])}): "
          f"{ex['reason']}")
    w("\n## Caveats\n")
    w("- Retrospective: cut-offs and tiers are evaluated on held-out projects, not on live pull requests.")
    w("- Rows are methods and classes, not files; a file-level gate needs a roll-up rule (e.g. max over entities).")
    w("- SHAP explains the model, not the smell. Collinear metrics (e.g. Bugs = Volume/3000) share credit, "
      "so a low breach overlap does not by itself mean an unfaithful explanation.")
    w("- CI cost excludes metric extraction, which is not built yet.")
    return "\n".join(L) + "\n"


if __name__ == "__main__":
    main()
