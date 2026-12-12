#!/usr/bin/env python3
"""Reference conversion for tests/all_formats.php (correctness / structure).

For each file argument, emits markdown plus a structural summary of docling's
exported DoclingDocument, so the PHP side can compare:
  - extracted text (normalised token overlap)
  - that docling's body $refs resolve
  - which collections exist and how many items they hold.

No timing: this is a correctness probe, not a benchmark.
"""

import json
import sys


def refs_ok(data):
    refs = set()
    for key in ("texts", "tables", "pictures", "groups", "tracks", "key_value_items", "form_items", "furniture"):
        value = data.get(key, []) or []
        if isinstance(value, dict):
            refs.update(value.keys())
            items = value.values()
        else:
            items = value
        for item in items:
            if isinstance(item, dict):
                ref = item.get("self_ref")
                if ref:
                    refs.add(ref)
    children = (data.get("body") or {}).get("children") or []
    return all(isinstance(c, dict) and c.get("$ref") in refs for c in children)


def structure(data):
    return {
        "schema_name": data.get("schema_name"),
        "keys": sorted(data.keys()),
        "texts": len(data.get("texts", []) or []),
        "tables": len(data.get("tables", []) or []),
        "pictures": len(data.get("pictures", []) or []),
        "pages": len(data.get("pages", {}) or {}),
        "groups": len(data.get("groups", []) or []),
        "refs_ok": refs_ok(data),
    }


def main():
    try:
        from docling.document_converter import DocumentConverter
    except ImportError:
        print(json.dumps({"error": "docling not installed"}))
        return 2

    converter = DocumentConverter()
    documents = {}

    for path in sys.argv[1:]:
        try:
            result = converter.convert(path)
            data = result.document.export_to_dict()
            documents[path] = {
                "md": result.document.export_to_markdown(),
                "structure": structure(data),
            }
        except Exception as error:  # noqa: BLE001
            documents[path] = {"error": f"{type(error).__name__}: {error}"}

    print(json.dumps({"documents": documents}, ensure_ascii=False))
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
