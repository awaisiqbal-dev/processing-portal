#!/usr/bin/env python3
"""Small helpers for the portal's OCR feature (standard library + pypdf, both in the Docker image).

  ocr_tools.py pdftext  <file.pdf>                    -> JSON {"pages": n, "texts": ["page 1 text", ...]}
  ocr_tools.py docxtext <file.docx>                   -> JSON {"pages": 1, "texts": ["..."]}
  ocr_tools.py makedocx <in.md> <out.docx> <title>    -> writes a Word file from the extracted text
"""
import json
import re
import sys
import zipfile
from xml.sax.saxutils import escape


def pdf_text(path):
    from pypdf import PdfReader
    reader = PdfReader(path)
    texts = []
    for page in reader.pages[:60]:
        try:
            texts.append(page.extract_text() or "")
        except Exception:
            texts.append("")
    return {"pages": len(reader.pages), "texts": texts}


def docx_text(path):
    with zipfile.ZipFile(path) as z:
        xml = z.read("word/document.xml").decode("utf-8", "replace")
    xml = re.sub(r"</w:p>", "\n", xml)
    xml = re.sub(r"<w:tab/>", "\t", xml)
    text = re.sub(r"<[^>]+>", "", xml)
    for a, b in (("&lt;", "<"), ("&gt;", ">"), ("&quot;", '"'), ("&apos;", "'"), ("&amp;", "&")):
        text = text.replace(a, b)
    return {"pages": 1, "texts": [text.strip()]}


def run(text, bold=False, size=None):
    props = ""
    if bold or size:
        props = "<w:rPr>" + ("<w:b/>" if bold else "") + (f'<w:sz w:val="{size}"/>' if size else "") + "</w:rPr>"
    return f'<w:r>{props}<w:t xml:space="preserve">{escape(text)}</w:t></w:r>'


def make_docx(md_path, out_path, title):
    with open(md_path, encoding="utf-8", errors="replace") as f:
        lines = f.read().splitlines()
    paras = [f"<w:p>{run(title, bold=True, size=32)}</w:p>"]
    for line in lines:
        line = line.rstrip()
        m = re.match(r"^(#{1,6})\s+(.*)$", line)
        if m:
            paras.append(f"<w:p>{run(m.group(2), bold=True, size=28 - 2 * len(m.group(1)))}</w:p>")
        elif line.strip() in ("---", "***"):
            paras.append("<w:p/>")
        else:
            clean = re.sub(r"\*\*(.+?)\*\*", r"\1", line)
            paras.append(f"<w:p>{run(clean)}</w:p>" if clean else "<w:p/>")
    body = "".join(paras)
    document = ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'
                f'<w:body>{body}<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>'
                '<w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="708" w:footer="708" w:gutter="0"/>'
                '</w:sectPr></w:body></w:document>')
    content_types = ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                     '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                     '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                     '<Default Extension="xml" ContentType="application/xml"/>'
                     '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                     '</Types>')
    rels = ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            '</Relationships>')
    with zipfile.ZipFile(out_path, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr("[Content_Types].xml", content_types)
        z.writestr("_rels/.rels", rels)
        z.writestr("word/document.xml", document)
    return {"ok": True}


def main():
    cmd = sys.argv[1] if len(sys.argv) > 1 else ""
    try:
        if cmd == "pdftext":
            out = pdf_text(sys.argv[2])
        elif cmd == "docxtext":
            out = docx_text(sys.argv[2])
        elif cmd == "makedocx":
            out = make_docx(sys.argv[2], sys.argv[3], sys.argv[4] if len(sys.argv) > 4 else "Document text")
        else:
            out = {"error": "unknown command"}
    except Exception as e:  # reported back to PHP, never crashes the cron
        out = {"error": f"{type(e).__name__}: {e}"}
    sys.stdout.write(json.dumps(out))


if __name__ == "__main__":
    main()
