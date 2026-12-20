# Data

The dataset is **SmellyCode++** v1.2: 107,554 Java methods and classes from 89
projects, with 14 metrics and 4 smell labels. It comes in two forms.

| | Public file | Raw file |
|---|---|---|
| Path | `data/public/smellycode_metrics.csv.gz` | `data/raw/multi-smell-dataset-v1_2.csv` |
| Size | 5.8 MB | 618 MB |
| In the repo | yes | no, over GitHub's 100 MB limit (gitignored) |
| Columns | 21 | 22 (adds `Code`, the Java source) |

The pipeline never reads `Code`, so both files give the same preprocessed table.
Proof: `docs/evidence/C1_dataset_equivalence.txt`.

## Reproduce from the public file (default)

Nothing to download. `data.source: public` is set in `ml/config/pipeline.yaml`.

```powershell
python -m ml.src.audit
python -m ml.src.preprocess
```

## Reproduce from the raw file

1. Download `multi-smell-dataset-v1_2.csv` from
   <https://doi.org/10.6084/m9.figshare.28519385.v1> into `data/raw/`.
2. Set `data.source: raw` in `ml/config/pipeline.yaml`.
3. Run the same two commands.

To rebuild the public file and compare both sources:

```powershell
python -m ml.src.make_public_dataset
python -m ml.src.check_public_dataset
```

Compare the raw file's hash with `data/public/CHECKSUMS.sha256`:
`Get-FileHash data\raw\multi-smell-dataset-v1_2.csv`.

## Licence and citation

CC0 1.0. See `data/public/README.md`.

## Where the labels come from

The dataset authors merged labels from earlier published studies and did not
validate them again. Some of those studies labelled by hand, others used detection
tools. Labels from tools can follow metric rules, which a model trained on the same
metrics could rediscover. Phase 5 tests for this with an ablation
(`CLAUDE.md` Section 2.2, `ml/reports/rq3_summary.md`).
