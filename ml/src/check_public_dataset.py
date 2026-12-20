"""Phase C1 - Prove that the public dataset is equivalent to the raw one.

Runs the audit and the preprocessing on both sources in memory and compares them.
Writes no artifact, so the committed results stay untouched. Exits 1 on any mismatch.

Run:  python -m ml.src.check_public_dataset
"""
from __future__ import annotations

import sys

import pandas as pd

from . import audit, preprocess
from .config import source_path

# These describe the file itself, so they are expected to differ between sources.
FILE_FIELDS = {"generated_at", "raw_file"}


def main() -> None:
    raw_audit, _ = audit.build_report("raw")
    pub_audit, _ = audit.build_report("public")
    raw = preprocess.build(preprocess.load_raw("raw"))
    pub = preprocess.build(preprocess.load_raw("public"))
    raw_proj, pub_proj = raw["Project"].value_counts(), pub["Project"].value_counts()

    # The raw file has one more column (`Code`); everything the pipeline loads must match.
    for report in (raw_audit, pub_audit):
        report["shape"].pop("columns_total")
    differing = [k for k in raw_audit if k not in FILE_FIELDS and raw_audit[k] != pub_audit[k]]

    checks = [
        ("rows", f"{len(raw):,}", f"{len(pub):,}", len(raw) == len(pub)),
        ("smelly rows", f"{raw['has_smell'].sum():,}", f"{pub['has_smell'].sum():,}",
         raw["has_smell"].sum() == pub["has_smell"].sum()),
        ("class ratio", f"{raw['has_smell'].mean():.6f}", f"{pub['has_smell'].mean():.6f}",
         raw["has_smell"].mean() == pub["has_smell"].mean()),
        ("projects", str(len(raw_proj)), str(len(pub_proj)), raw_proj.sort_index().equals(pub_proj.sort_index())),
        ("preprocessed table", str(raw.shape), str(pub.shape), raw.equals(pub)),
        ("audit report", "all fields", "all fields" if not differing else f"differs: {differing}", not differing),
    ]
    committed = preprocess.p(preprocess.CFG["paths"]["clean_parquet"])
    if committed.is_file():
        same = pd.read_parquet(committed).equals(pub)
        checks.append(("parquet used for the results", "existing file", "rebuilt from public", same))

    print(f"raw    = {source_path('raw').name}\npublic = {source_path('public').name}\n")
    print(f"{'check':<30}{'raw':>18}{'public':>22}  result")
    for name, a, b, ok in checks:
        print(f"{name:<30}{a:>18}{b:>22}  {'SAME' if ok else 'DIFFERENT'}")
    print("\nPer-project rows (raw | public):")
    for proj in raw_proj.index:
        print(f"  {proj:<40}{raw_proj[proj]:>8}{pub_proj.get(proj, 0):>8}")
    ok = all(c[3] for c in checks)
    print(f"\n{'EQUIVALENT' if ok else 'NOT EQUIVALENT'}")
    sys.exit(0 if ok else 1)


if __name__ == "__main__":
    main()
