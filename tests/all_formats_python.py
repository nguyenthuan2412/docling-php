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
import os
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


def generate(directory):
    """Create valid OOXML fixtures when the libraries are available."""
    created = []

    try:
        from docx import Document

        document = Document()
        document.add_heading("Docx Title", level=1)
        document.add_paragraph("Docx paragraph body.")
        table = document.add_table(rows=2, cols=2)
        table.cell(0, 0).text = "H1"
        table.cell(0, 1).text = "H2"
        table.cell(1, 0).text = "v1"
        table.cell(1, 1).text = "v2"
        document.save(os.path.join(directory, "sample.docx"))
        created.append("docx")
    except Exception as error:  # noqa: BLE001
        print(json.dumps({"generate_error": f"docx: {error}"}))

    try:
        from pptx import Presentation
        from pptx.util import Inches

        presentation = Presentation()
        slide = presentation.slides.add_slide(presentation.slide_layouts[1])
        slide.shapes.title.text = "Slide Title"
        slide.placeholders[1].text_frame.text = "Slide body text."
        shape = slide.shapes.add_table(2, 2, Inches(1), Inches(3), Inches(4), Inches(1))
        table = shape.table
        table.cell(0, 0).text = "H1"
        table.cell(0, 1).text = "H2"
        table.cell(1, 0).text = "v1"
        table.cell(1, 1).text = "v2"
        presentation.save(os.path.join(directory, "sample.pptx"))
        created.append("pptx")
    except Exception as error:  # noqa: BLE001
        print(json.dumps({"generate_error": f"pptx: {error}"}))

    try:
        from openpyxl import Workbook

        workbook = Workbook()
        sheet = workbook.active
        sheet.append(["Name", "Qty"])
        sheet.append(["alpha", 1])
        workbook.save(os.path.join(directory, "sample.xlsx"))
        created.append("xlsx")
    except Exception as error:  # noqa: BLE001
        print(json.dumps({"generate_error": f"xlsx: {error}"}))

    print(json.dumps({"created": created}))
    return 0


def main():
    if len(sys.argv) >= 3 and sys.argv[1] == "--generate":
        return generate(sys.argv[2])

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
