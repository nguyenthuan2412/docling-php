#!/usr/bin/env python3
"""Reference benchmark: python docling on the same fixtures.

Emits JSON for tests/compare.php.

Fairness knobs (env, mirroring tests/bench_php.php):
  BENCH_REPEAT  timed conversions per document (default 1)
  BENCH_WARMUP  "0" disables the warm-up pass (default: enabled)

An import + model load (the real cold-start cost of docling) is timed as
`model_init_s`; the warm-up pass additionally burns docling's lazy weight load
so that per-document numbers are steady state. Run with BENCH_WARMUP=0 to get
the honest end-to-end cold number.
"""

import hashlib
import json
import os
import re
import resource
import statistics
import sys
import time


def peak_mb() -> float:
    value = resource.getrusage(resource.RUSAGE_SELF).ru_maxrss
    return value / (1024 * 1024) if sys.platform == "darwin" else value / 1024


def detect_device() -> str:
    try:
        import torch

        return (
            f"torch {torch.__version__}, default={torch.get_default_device()}, "
            f"mps={torch.backends.mps.is_available()}, cuda={torch.cuda.is_available()}"
        )
    except Exception:  # noqa: BLE001
        return "torch unavailable"


def main() -> int:
    import_started = time.perf_counter()

    try:
        from docling.document_converter import DocumentConverter
    except ImportError:
        print(
            json.dumps(
                {
                    "error": "docling is not installed",
                    "hint": "uv venv .venv --python 3.12 && uv pip install --python .venv/bin/python docling",
                    "documents": {},
                }
            )
        )
        return 2

    import_seconds = time.perf_counter() - import_started

    repeat = max(1, int(os.getenv("BENCH_REPEAT", "1")))
    warmup = os.getenv("BENCH_WARMUP", "1") != "0"

    files = [path for path in sys.argv[1:] if os.path.isfile(path)]

    started = time.perf_counter()
    converter = DocumentConverter()
    model_init = time.perf_counter() - started

    warmup_seconds = 0.0

    if warmup and files:
        started = time.perf_counter()

        for path in files:
            try:
                converter.convert(path)
            except Exception:  # noqa: BLE001
                pass

        warmup_seconds = time.perf_counter() - started

    results = {}

    for path in files:
        times = []
        chars = texts = tables = pages = 0
        normalized = ""
        error = None

        for _ in range(repeat):
            started = time.perf_counter()
            try:
                converted = converter.convert(path)
                markdown = converted.document.export_to_markdown()
                document = converted.document
                chars = len(markdown)
                normalized = re.sub(r"[^A-Za-z0-9]+", "", markdown)
                texts = len(document.texts)
                tables = len(document.tables)
                pages = len(document.pages)
                error = None
            except Exception as exc:  # noqa: BLE001
                error = f"{type(exc).__name__}: {exc}"

            times.append(time.perf_counter() - started)

        results[os.path.basename(path)] = {
            "min_s": round(min(times), 4),
            "median_s": round(statistics.median(times), 4),
            "max_s": round(max(times), 4),
            "chars": chars,
            "norm_chars": len(normalized),
            "norm_hash": hashlib.md5(normalized.encode()).hexdigest()[:12],
            "texts": texts,
            "tables": tables,
            "pages": pages,
            "peak_mb": round(peak_mb(), 1),
            "error": error,
        }

    print(
        json.dumps(
            {
                "engine": "docling (python)",
                "runtime": "Python " + sys.version.split()[0],
                "config": {
                    "ocr": "default (auto)",
                    "table_structure": True,
                    "layout": "default (layout model)",
                    "repeat": repeat,
                    "warmup": warmup,
                },
                "device": detect_device(),
                "import_s": round(import_seconds, 3),
                "model_init_s": round(model_init, 3),
                "warmup_s": round(warmup_seconds, 3),
                "peak_mb": round(peak_mb(), 1),
                "documents": results,
            },
            indent=2,
        )
    )
    return 0


if __name__ == "__main__":
    sys.exit(main())
