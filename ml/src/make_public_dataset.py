"""Phase C1 - Build the small, redistributable dataset file.

Copies every column except `Code` (raw Java source, the bulk of the 618 MB file and
never used by the pipeline) from the raw CSV into data/public/, and writes SHA-256
checksums of both files. Values are copied as text, never parsed, so the public file
holds exactly the same numbers as the raw one. The gzip header carries no timestamp
or file name, so re-running the script gives a byte-identical file.

Run:  python -m ml.src.make_public_dataset
"""
from __future__ import annotations

import csv
import gzip
import hashlib
import io
import sys
from pathlib import Path

from .config import load_config, p

MAX_BYTES = 50 * 1024 * 1024  # CLAUDE.md rule 5: never commit a file over 50 MB


def sha256(path: Path) -> str:
    h = hashlib.sha256()
    with open(path, "rb") as fh:
        for block in iter(lambda: fh.read(1 << 20), b""):
            h.update(block)
    return h.hexdigest()


def write_public(raw: Path, out: Path, drop: str) -> tuple[int, list[str]]:
    """Copy `raw` to gzipped `out` without column `drop`. Returns (rows, columns)."""
    out.parent.mkdir(parents=True, exist_ok=True)
    csv.field_size_limit(2**31 - 1)  # some `Code` cells are very long
    rows = 0
    with open(raw, "r", encoding="utf-8", newline="") as src, open(out, "wb") as dst:
        with gzip.GzipFile(filename="", mode="wb", fileobj=dst, compresslevel=9, mtime=0) as gz:
            text = io.TextIOWrapper(gz, encoding="utf-8", newline="")
            reader = csv.reader(src)
            writer = csv.writer(text, lineterminator="\n")
            header = next(reader)
            keep = [i for i, c in enumerate(header) if c != drop]
            columns = [header[i] for i in keep]
            writer.writerow(columns)
            for row in reader:
                if len(row) != len(header):
                    raise ValueError(f"row {rows + 1} has {len(row)} cells, expected {len(header)}")
                writer.writerow([row[i] for i in keep])
                rows += 1
            text.flush()
            text.detach()
    return rows, columns


def main() -> None:
    cfg = load_config()
    raw, out = p(cfg["paths"]["raw"]), p(cfg["paths"]["public"])
    if not raw.is_file():
        sys.exit(f"Raw dataset not found at {raw}. See data/README.md for the download link.")

    rows, columns = write_public(raw, out, cfg["dataset"]["source_column_not_loaded"])
    size = out.stat().st_size
    if size > MAX_BYTES:
        out.unlink()
        sys.exit(f"Public file would be {size:,} bytes, over the {MAX_BYTES:,} limit. Removed it.")

    checksums = out.parent / "CHECKSUMS.sha256"
    checksums.write_text(
        f"{sha256(raw)}  {cfg['paths']['raw']}\n{sha256(out)}  {cfg['paths']['public']}\n",
        encoding="utf-8", newline="\n")
    print(f"Wrote {rows:,} rows x {len(columns)} columns, {size / 1e6:.2f} MB -> {cfg['paths']['public']}")
    print(checksums.read_text(encoding="utf-8"), end="")


if __name__ == "__main__":
    main()
