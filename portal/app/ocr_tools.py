#!/usr/bin/env python3
"""Small helpers for the portal's OCR feature (standard library + pypdf, both in the Docker image).

  ocr_tools.py pdftext  <file.pdf>                    -> JSON {"pages": n, "texts": ["page 1 text", ...]}
  ocr_tools.py docxtext <file.docx>                   -> JSON {"pages": 1, "texts": ["..."]}
  ocr_tools.py makedocx <in.md> <out.docx> <title>    -> writes a Word file from the extracted text
                                                         (a line "![caption](/path/page.jpg)" puts that picture in)
  ocr_tools.py preview  <file> <out_prefix> <mime>    -> JSON {"pages": [".../prefix-p1.jpg", ...]}: page pictures
                                                         (photos: resized copy; PDF: first pages via pdftoppm)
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


def run(text, bold=False, size=None, italic=False, color=None):
    props = ""
    if bold or size or italic or color:
        props = ("<w:rPr>" + ("<w:b/>" if bold else "") + ("<w:i/>" if italic else "")
                 + (f'<w:color w:val="{color}"/>' if color else "") + (f'<w:sz w:val="{size}"/>' if size else "") + "</w:rPr>")
    return f'<w:r>{props}<w:t xml:space="preserve">{escape(text)}</w:t></w:r>'


def runs(text, size=None):
    """Plain text with **bold** and _italic_ parts."""
    out = []
    for part in re.split(r"(\*\*.+?\*\*|(?<![\w])_.+?_(?![\w]))", text):
        if not part:
            continue
        if part.startswith("**") and part.endswith("**"):
            out.append(run(part[2:-2], bold=True, size=size))
        elif part.startswith("_") and part.endswith("_") and len(part) > 2:
            out.append(run(part[1:-1], italic=True, size=size, color="555555"))
        else:
            out.append(run(part.replace("*(corrected)*", "(corrected)"), size=size))
    return "".join(out)


def table(rows):
    """Markdown pipe-table rows -> a Word table (first row = header)."""
    border = ('<w:tblBorders>' + ''.join(f'<w:{b} w:val="single" w:sz="4" w:space="0" w:color="BFC7D1"/>'
              for b in ("top", "left", "bottom", "right", "insideH", "insideV")) + '</w:tblBorders>')
    xml = [f'<w:tbl><w:tblPr><w:tblW w:w="5000" w:type="pct"/>{border}<w:tblCellMar><w:left w:w="100" w:type="dxa"/><w:right w:w="100" w:type="dxa"/></w:tblCellMar></w:tblPr>'
           '<w:tblGrid><w:gridCol w:w="3200"/><w:gridCol w:w="6400"/></w:tblGrid>']
    for i, cells in enumerate(rows):
        xml.append("<w:tr>")
        for j, c in enumerate(cells):
            shade = '<w:shd w:val="clear" w:color="auto" w:fill="EAF0F7"/>' if i == 0 else ('<w:shd w:val="clear" w:color="auto" w:fill="F7F9FC"/>' if j == 0 else "")
            body = run(c, bold=True) if (i == 0 or j == 0) else runs(c)
            xml.append(f'<w:tc><w:tcPr>{shade}</w:tcPr><w:p><w:pPr><w:spacing w:before="40" w:after="40"/></w:pPr>{body}</w:p></w:tc>')
        xml.append("</w:tr>")
    xml.append("</w:tbl><w:p/>")
    return "".join(xml)


MAX_PREVIEW_PAGES = 6


def preview(path, prefix, mime):
    """Page pictures of a document, for showing it next to its OCR data (JPEG, about 1100 px wide)."""
    import glob
    import os
    import subprocess
    from PIL import Image, ImageOps
    out = []
    if mime == "application/pdf":
        for old in glob.glob(prefix + "-p*.jpg"):
            os.remove(old)
        subprocess.run(["pdftoppm", "-r", "110", "-jpeg", "-jpegopt", "quality=78", "-l", str(MAX_PREVIEW_PAGES), path, prefix + "-p"],
                       check=True, timeout=120, capture_output=True)
        pages = sorted(glob.glob(prefix + "-p-*.jpg"), key=lambda x: int(re.findall(r"-(\d+)\.jpg$", x)[0]))
        for i, f in enumerate(pages, 1):
            dst = f"{prefix}-p{i}.jpg"
            os.replace(f, dst)
            out.append(dst)
    elif mime.startswith("image/"):
        im = Image.open(path)
        frames = []
        try:
            for n in range(min(getattr(im, "n_frames", 1), MAX_PREVIEW_PAGES)):
                im.seek(n)
                frames.append(im.copy())
        except EOFError:
            pass
        for i, fr in enumerate(frames or [im], 1):
            fr = ImageOps.exif_transpose(fr).convert("RGB")
            if fr.width > 1400:
                fr = fr.resize((1400, int(fr.height * 1400 / fr.width)))
            dst = f"{prefix}-p{i}.jpg"
            fr.save(dst, "JPEG", quality=80)
            out.append(dst)
    return {"pages": out}


def make_docx(md_path, out_path, title):
    with open(md_path, encoding="utf-8", errors="replace") as f:
        lines = f.read().splitlines()
    paras = [f"<w:p>{run(title, bold=True, size=32)}</w:p>"]
    media = []                                     # (zip name, file path) of pictures put in the document

    def picture(path, caption):
        try:
            from PIL import Image
            with Image.open(path) as im:
                w, h = im.size
        except Exception:
            return f"<w:p>{run('[picture missing: ' + caption + ']', italic=True)}</w:p>"
        n = len(media) + 1
        media.append((f"media/image{n}.jpg", path))
        cx = 914400 * 6.2                          # 6.2 inches wide at most (page width minus margins)
        cx = int(min(cx, w * 9525))
        cy = int(cx * h / w)
        if cy > 914400 * 8.6:                      # keep a page picture on one page
            cy = int(914400 * 8.6); cx = int(cy * w / h)
        return ('<w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:drawing>'
                f'<wp:inline distT="0" distB="0" distL="0" distR="0"><wp:extent cx="{cx}" cy="{cy}"/><wp:docPr id="{n}" name="{escape(caption)}"/>'
                '<a:graphic xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main"><a:graphicData uri="http://schemas.openxmlformats.org/drawingml/2006/picture">'
                f'<pic:pic xmlns:pic="http://schemas.openxmlformats.org/drawingml/2006/picture"><pic:nvPicPr><pic:cNvPr id="{n}" name="image{n}.jpg"/><pic:cNvPicPr/></pic:nvPicPr>'
                f'<pic:blipFill><a:blip r:embed="rIdImg{n}"/><a:stretch><a:fillRect/></a:stretch></pic:blipFill>'
                f'<pic:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="{cx}" cy="{cy}"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></pic:spPr></pic:pic>'
                '</a:graphicData></a:graphic></wp:inline></w:drawing></w:r></w:p>'
                + (f'<w:p><w:pPr><w:jc w:val="center"/></w:pPr>{run(caption, italic=True, size=18, color="5B6B7B")}</w:p>' if caption else ''))
    pending = []                                   # rows of a pipe table being collected

    def flush():
        if pending:
            paras.append(table(pending))
            pending.clear()

    for line in lines:
        line = line.rstrip()
        if line.startswith("|") and line.count("|") >= 2:
            cells = [c.strip() for c in line.strip().strip("|").split("|")]
            if all(re.fullmatch(r":?-{2,}:?", c) for c in cells if c):
                continue                           # the |---|---| line
            pending.append(cells)
            continue
        flush()
        im = re.match(r"^!\[(.*?)\]\((/.+/preview/[^/]+\.jpg)\)\s*$", line)   # only the portal's own page pictures
        if im:
            paras.append(picture(im.group(2), im.group(1)))
            continue
        m = re.match(r"^(#{1,6})\s+(.*)$", line)
        if m:
            paras.append(f"<w:p>{run(m.group(2), bold=True, size=28 - 2 * len(m.group(1)))}</w:p>")
        elif line.strip() in ("---", "***"):
            paras.append("<w:p/>")
        elif re.match(r"^\s*[-*]\s+", line):
            paras.append(f'<w:p><w:pPr><w:ind w:left="360"/></w:pPr>{run("• ")}{runs(re.sub(r"^\s*[-*]\s+", "", line))}</w:p>')
        else:
            paras.append(f"<w:p>{runs(line)}</w:p>" if line else "<w:p/>")
    flush()
    body = "".join(paras)
    document = ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"'
                ' xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"'
                ' xmlns:wp="http://schemas.openxmlformats.org/drawingml/2006/wordprocessingDrawing">'
                f'<w:body>{body}<w:sectPr><w:pgSz w:w="11906" w:h="16838"/>'
                '<w:pgMar w:top="1134" w:right="1134" w:bottom="1134" w:left="1134" w:header="708" w:footer="708" w:gutter="0"/>'
                '</w:sectPr></w:body></w:document>')
    content_types = ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                     '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
                     '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
                     '<Default Extension="xml" ContentType="application/xml"/>'
                     '<Default Extension="jpg" ContentType="image/jpeg"/>'
                     '<Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/>'
                     '</Types>')
    rels = ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/>'
            '</Relationships>')
    doc_rels = ('<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
                '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                + "".join(f'<Relationship Id="rIdImg{i}" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="{name}"/>'
                          for i, (name, _) in enumerate(media, 1))
                + '</Relationships>')
    with zipfile.ZipFile(out_path, "w", zipfile.ZIP_DEFLATED) as z:
        z.writestr("[Content_Types].xml", content_types)
        z.writestr("_rels/.rels", rels)
        z.writestr("word/document.xml", document)
        z.writestr("word/_rels/document.xml.rels", doc_rels)
        for name, path in media:
            z.write(path, "word/" + name)
    return {"ok": True}


def main():
    cmd = sys.argv[1] if len(sys.argv) > 1 else ""
    try:
        if cmd == "pdftext":
            out = pdf_text(sys.argv[2])
        elif cmd == "docxtext":
            out = docx_text(sys.argv[2])
        elif cmd == "preview":
            out = preview(sys.argv[2], sys.argv[3], sys.argv[4])
        elif cmd == "makedocx":
            out = make_docx(sys.argv[2], sys.argv[3], sys.argv[4] if len(sys.argv) > 4 else "Document text")
        else:
            out = {"error": "unknown command"}
    except Exception as e:  # reported back to PHP, never crashes the cron
        out = {"error": f"{type(e).__name__}: {e}"}
    sys.stdout.write(json.dumps(out))


if __name__ == "__main__":
    main()
