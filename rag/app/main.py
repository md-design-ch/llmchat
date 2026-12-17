import io
import json
import os
import re
import tempfile
from contextlib import asynccontextmanager

import fitz
import psycopg
import pytesseract
from fastapi import FastAPI, File, Form, HTTPException, UploadFile
from pgvector.psycopg import register_vector
from PIL import Image
from pydantic import BaseModel, Field
from sentence_transformers import SentenceTransformer
from transformers import pipeline

DATABASE_URL = os.environ["DATABASE_URL"]
EMBEDDING_MODEL = os.getenv("EMBEDDING_MODEL", "sentence-transformers/paraphrase-multilingual-MiniLM-L12-v2")
IMAGE_MODEL = os.getenv("IMAGE_MODEL", "openai/clip-vit-base-patch32")
OCR_LANGUAGES = os.getenv("OCR_LANGUAGES", "eng+deu+fra")
IMAGE_LABELS = [
    "diagram or flowchart", "chart or graph", "mathematical formula", "scientific illustration",
    "map", "table", "photograph", "drawing", "screenshot", "page decoration"
]


class SearchRequest(BaseModel):
    query: str = Field(min_length=1, max_length=12000)
    user_id: int
    limit: int = Field(default=6, ge=1, le=20)
    document_id: int | None = None
    # Restricts free-text retrieval to these documents (e.g. one category); the owner check still applies.
    document_ids: list[int] | None = Field(default=None, max_length=1000)
    page_start: int | None = Field(default=None, ge=1)
    page_end: int | None = Field(default=None, ge=1)
    chapter: str | None = Field(default=None, max_length=32)
    term: str | None = Field(default=None, max_length=200)
    figure: str | None = Field(default=None, max_length=32)
    visual: bool = False


MAX_PAGE_RANGE = int(os.getenv("MAX_PAGE_RANGE", "120"))
MAX_CHAPTER_PAGES = int(os.getenv("MAX_CHAPTER_PAGES", "400"))
# Sized against the model's context window: llama.cpp reports 131072 tokens per slot and this
# book measures 4.0 chars/token, so ~300k chars of context leaves ample room for the reasoning
# trace and a long answer. Whole chapters are meant to arrive complete, never trimmed per page.
CONTEXT_BUDGET = int(os.getenv("CONTEXT_BUDGET", "300000"))
DEFINITION_CHAPTER_PATTERN = "begriff|definition|glossar|terminolog"
CAPTION_PREFIX = r"^\s*(?:abb|abbildung|fig|figure|tab|tabelle|bild|schaubild|grafik)\.?\s*"


def db():
    connection = psycopg.connect(DATABASE_URL)
    register_vector(connection)
    return connection


LIGATURES = {
    "\ufb00": "ff", "\ufb01": "fi", "\ufb02": "fl", "\ufb03": "ffi", "\ufb04": "ffl",
    "\ufb05": "st", "\ufb06": "st", "\u0132": "IJ", "\u0133": "ij", "\u0152": "OE", "\u0153": "oe",
    "\u00a0": " ", "\u2018": "'", "\u2019": "'", "\u201c": '"', "\u201d": '"', "\u2013": "-", "\u2014": "-",
}
LIGATURE_RE = re.compile("|".join(map(re.escape, LIGATURES)))


def normalize_text(text: str) -> str:
    """
    PDF text layers store fi/fl/ff as single ligature codepoints. They break literal search
    ("Snowflake" never matches "Snow<fl>ake") and the model treats them as typos it has to
    correct, which derails it. Fold them to plain ASCII letters on the way in.
    """
    if not text:
        return text
    return LIGATURE_RE.sub(lambda m: LIGATURES[m.group(0)], text)


def chunk_text(text: str, maximum: int = 1100, overlap: int = 160):
    text = normalize_text(text)
    text = re.sub(r"[ \t]+", " ", text)
    text = re.sub(r"\n{3,}", "\n\n", text).strip()
    if not text:
        return
    cursor = 0
    while cursor < len(text):
        end = min(cursor + maximum, len(text))
        if end < len(text):
            split = max(text.rfind("\n", cursor, end), text.rfind(". ", cursor, end))
            if split > cursor + maximum // 2:
                end = split + 1
        yield text[cursor:end].strip()
        if end >= len(text):
            break
        cursor = max(cursor + 1, end - overlap)


def outline(pdf, page_count: int):
    """Turn the PDF bookmark tree into flat chapter rows with resolved page spans."""
    entries = []
    raw = []
    try:
        raw = pdf.get_toc(simple=True) or []
    except Exception:
        raw = []
    for position, (level, label, start) in enumerate(raw):
        label = re.sub(r"\s+", " ", str(label)).strip()
        if not label or not isinstance(start, int) or start < 1:
            continue
        matched = re.match(r"^(\d+(?:\.\d+)*)[.)]?\s+(.*)$", label)
        number = matched.group(1) if matched else None
        title = (matched.group(2).strip() if matched else label) or label
        entries.append({
            "level": int(level), "number": number, "title": title[:500],
            "page_start": min(start, page_count), "page_end": page_count, "position": position,
        })

    for index, entry in enumerate(entries):
        for following in entries[index + 1:]:
            if following["level"] <= entry["level"]:
                entry["page_end"] = max(entry["page_start"], following["page_start"] - 1)
                break
    return entries


HEADING = re.compile(r"^(\d{1,2}(?:\.\d{1,2}){1,3})\s+(\S.{2,80})$")


def text_headings(pdf, entries, page_count: int):
    """
    The PDF outline for this kind of book stops at "3.2"; the deeper headings ("3.2.1 Business
    Model Canvas") exist only as text. Recover them so a reader can ask for a sub-chapter, and
    require each one to fall inside its parent's outline span so the table of contents and the
    running heads cannot masquerade as headings.
    """
    tops = {e["number"]: (e["page_start"], e["page_end"]) for e in entries if e["number"] and "." not in e["number"]}
    known = {e["number"] for e in entries if e["number"]}
    found: dict[str, dict] = {}
    for page_number in range(1, page_count + 1):
        for line in pdf[page_number - 1].get_text("text", sort=True).split("\n"):
            matched = HEADING.match(line.strip())
            if not matched:
                continue
            number, title = matched.group(1), matched.group(2).strip()
            if number in known or number in found:
                continue
            span = tops.get(number.split(".")[0])
            if span is None or not span[0] <= page_number <= span[1]:
                continue
            # Table-of-contents rows carry dot leaders and trailing page numbers.
            if ". ." in title or ".." in title or title.endswith("."):
                continue
            found[number] = {
                "level": 2 + number.count(".") + 1,
                "number": number,
                "title": title[:500],
                "page_start": page_number,
                "page_end": span[1],
                "position": 10000 + len(found),
            }
    return list(found.values())


def resolve_spans(entries, page_count: int):
    """Give every numbered entry the page span that runs up to the next heading of equal or lower depth."""
    numbered = sorted(
        (e for e in entries if e["number"]),
        key=lambda e: (e["page_start"], e["number"].count("."), e["position"]),
    )
    for index, entry in enumerate(numbered):
        depth = entry["number"].count(".")
        for following in numbered[index + 1:]:
            if following["page_start"] <= entry["page_start"]:
                continue
            if following["number"].count(".") <= depth:
                entry["page_end"] = max(entry["page_start"], min(entry["page_end"], following["page_start"] - 1))
                break
    return entries


def chapter_index(entries, page_count: int):
    """Map every page to its top-level numbered chapter, for citations and definition boosting."""
    mapping = {}
    for entry in entries:
        if entry["number"] is None or "." in entry["number"]:
            continue
        for page in range(entry["page_start"], min(entry["page_end"], page_count) + 1):
            mapping[page] = (entry["number"], entry["title"])
    return mapping


CAPTION_PATTERN = re.compile(r"^\s*(?:abb(?:ildung)?|fig(?:ure|\.)?|tab(?:elle)?|bild|schaubild|grafik)\b", re.IGNORECASE)


def text_blocks(page_dict):
    for block in page_dict.get("blocks", []):
        if block.get("type") != 0:
            continue
        text = " ".join(
            span.get("text", "")
            for line in block.get("lines", [])
            for span in line.get("spans", [])
        )
        text = normalize_text(re.sub(r"\s+", " ", text).strip())
        if text:
            yield block.get("bbox"), text


def find_caption(page_dict, bbox):
    """Figure captions sit directly under (occasionally over) the image; nearest match wins."""
    if not bbox:
        return None
    candidates = []
    for block_bbox, text in text_blocks(page_dict):
        if not block_bbox or not CAPTION_PATTERN.match(text):
            continue
        below = block_bbox[1] - bbox[3]
        above = bbox[1] - block_bbox[3]
        distance = below if below >= -4 else (above if above >= -4 else None)
        if distance is not None and distance < 130:
            candidates.append((abs(distance), text))
    if not candidates:
        return None
    return min(candidates)[1][:500]


FIGURE_CAPTION = re.compile(
    r"^\s*(?:abb(?:ildung)?|fig(?:ure)?|tab(?:elle)?|bild|schaubild|grafik)\.?\s*\d+(?:[.\-]\d+)*",
    re.IGNORECASE,
)


def rect_gap(a, b) -> float:
    dx = max(a.x0 - b.x1, b.x0 - a.x1, 0.0)
    dy = max(a.y0 - b.y1, b.y0 - a.y1, 0.0)
    return (dx * dx + dy * dy) ** 0.5


def graphic_rects(page, page_dict):
    """Every mark on the page that could be part of a figure: vector paths and embedded rasters."""
    bounds = page.rect
    header = bounds.y0 + 28
    footer = bounds.y1 - 28
    rects = []
    for drawing in page.get_drawings():
        rect = fitz.Rect(drawing["rect"])
        if rect.is_empty or rect.is_infinite:
            continue
        # Running heads, footers and the thin page-wide rules between sections are not figures.
        if rect.y1 <= header or rect.y0 >= footer:
            continue
        if rect.height < 3 and rect.width > bounds.width * 0.5:
            continue
        if rect.width < 3 and rect.height > bounds.height * 0.5:
            continue
        if rect.width > bounds.width * 0.97 and rect.height > bounds.height * 0.97:
            continue
        rects.append(rect)
    for block in page_dict.get("blocks", []):
        if block.get("type") == 1 and block.get("bbox"):
            rects.append(fitz.Rect(block["bbox"]))
    return rects


def page_figures(page, page_dict):
    """
    This book draws its figures as vector paths, so there is no image block to pull out.
    Anchor on the printed caption ("Abb. 2.1", "Tab. 3.2"), group the surrounding artwork
    around it, and rasterize that region. Captions sit below the figure or beside it.
    """
    captions = [
        (fitz.Rect(bbox), text)
        for bbox, text in text_blocks(page_dict)
        if bbox and FIGURE_CAPTION.match(text)
    ]
    if not captions:
        return []

    # Figure labels ("Subjekt", "verfügt über") are text blocks, not paths, but they are part of
    # the picture. Short, narrow blocks join the grouping; body paragraphs run the full column.
    bounds_width = page.rect.width
    candidates = graphic_rects(page, page_dict)
    for bbox, text in text_blocks(page_dict):
        if not bbox or FIGURE_CAPTION.match(text) or len(text) > 120:
            continue
        rect = fitz.Rect(bbox)
        if rect.width < bounds_width * 0.6:
            candidates.append(rect)

    groups: dict[int, list] = {index: [] for index in range(len(captions))}
    for rect in candidates:
        nearest = min(range(len(captions)), key=lambda index: rect_gap(rect, captions[index][0]))
        groups[nearest].append(rect)

    bounds = page.rect
    figures = []
    for index, rects in groups.items():
        caption_rect, caption_text = captions[index]
        if not rects:
            continue
        # Seed on the artwork nearest this caption, then grow through touching artwork. A fixed
        # distance cap either decapitates tall figures or misses Springer's side-set captions,
        # so the seed distance is relative to whatever is closest; growth stops before page furniture.
        nearest = min(rect_gap(rect, caption_rect) for rect in rects)
        if nearest > 200:
            continue
        used = {position for position, rect in enumerate(rects) if rect_gap(rect, caption_rect) <= nearest + 25}
        artwork = rects[min(used)]
        for position in used:
            artwork = artwork | rects[position]
        growing = True
        while growing:
            growing = False
            for position, rect in enumerate(rects):
                if position not in used and rect_gap(rect, artwork) <= 40:
                    used.add(position)
                    artwork = artwork | rect
                    growing = True
        # A lone rule or a stray box is not a figure; real artwork has real extent.
        if artwork.width < 60 or artwork.height < 40:
            continue
        region = ((artwork | caption_rect) + (-6, -6, 6, 6)) & bounds
        if region.is_empty or region.width * region.height < 8000:
            continue
        pixmap = page.get_pixmap(matrix=fitz.Matrix(2, 2), clip=region, alpha=False)
        figures.append({
            "rect": region,
            "caption": caption_text[:500],
            "image": Image.open(io.BytesIO(pixmap.tobytes("png"))).convert("RGB"),
        })
    return figures


def cover_title(pdf) -> str | None:
    """
    Springer PDFs carry no title in their metadata, but the cover sets it in the largest type
    on the page. Take the biggest size tier and stitch it back together, undoing the hyphenation
    the cover uses for line breaks ("Informations-" + "management").
    """
    embedded = (pdf.metadata or {}).get("title") or ""
    embedded = normalize_text(re.sub(r"\s+", " ", embedded)).strip()
    if 3 < len(embedded) <= 300 and not embedded.lower().endswith(".pdf"):
        return embedded

    for page_number in range(min(3, len(pdf))):
        spans = []
        for block in pdf[page_number].get_text("dict").get("blocks", []):
            if block.get("type") != 0:
                continue
            for line in block.get("lines", []):
                for span in line.get("spans", []):
                    text = normalize_text(span.get("text", "")).strip()
                    if text:
                        spans.append((round(float(span.get("size", 0)), 1), text))
        if not spans:
            continue
        largest = max(size for size, _ in spans)
        if largest < 14:
            continue
        parts = [text for size, text in spans if size >= largest - 0.6]
        title = ""
        for part in parts:
            if title.endswith("-"):
                title = title[:-1] + part
            elif title:
                title += " " + part
            else:
                title = part
        title = re.sub(r"\s+", " ", title).strip(" .,-")
        if 3 < len(title) <= 300:
            return title[:500]
    return None


def render_cover(pdf, width: int = 700):
    if len(pdf) == 0:
        return None, None
    page = pdf[0]
    scale = width / max(1.0, page.rect.width)
    pixmap = page.get_pixmap(matrix=fitz.Matrix(scale, scale), alpha=False)
    image = Image.open(io.BytesIO(pixmap.tobytes("png"))).convert("RGB")
    data, _, _ = encode_image(image)
    return data, "image/webp"


def encode_image(image: Image.Image):
    """Normalize to a web-servable WebP that stays small enough to keep inline in Postgres."""
    copy = image.copy()
    copy.thumbnail((1400, 1400))
    for quality in (85, 60, 40):
        buffer = io.BytesIO()
        copy.save(buffer, format="WEBP", quality=quality, method=4)
        payload = buffer.getvalue()
        if len(payload) <= 2 * 1024 * 1024:
            break
    return payload, copy.width, copy.height


def image_analysis(image: Image.Image):
    ocr = normalize_text(pytesseract.image_to_string(image, lang=OCR_LANGUAGES).strip())
    prediction = app.state.classifier(image, candidate_labels=IMAGE_LABELS)
    best = prediction[0] if prediction else {"label": "image", "score": 0}
    classification = best["label"]
    description = f"Visual classified as {classification}."
    if ocr:
        description += f" Text visible in the visual: {ocr}"
    return classification, description, ocr, float(best["score"])


@asynccontextmanager
async def lifespan(application: FastAPI):
    application.state.embedder = SentenceTransformer(EMBEDDING_MODEL)
    application.state.classifier = pipeline("zero-shot-image-classification", model=IMAGE_MODEL, device=-1)
    yield


app = FastAPI(title="Study Chat RAG", docs_url=None, redoc_url=None, lifespan=lifespan)


@app.get("/health")
def health():
    with db() as connection:
        connection.execute("SELECT 1")
    return {"status": "ok", "embedding_model": EMBEDDING_MODEL}


@app.post("/ingest")
def ingest(document_id: int = Form(...), user_id: int = Form(...), title: str = Form(...), file: UploadFile = File(...)):
    if file.content_type != "application/pdf":
        raise HTTPException(415, "Only PDFs are supported")
    payload = file.file.read()
    if len(payload) > 100 * 1024 * 1024:
        raise HTTPException(413, "PDF exceeds 100 MB")
    records = []
    images = []
    try:
        pdf = fitz.open(stream=payload, filetype="pdf")
        page_count = len(pdf)
        book_title = cover_title(pdf)
        cover_data, cover_mime = render_cover(pdf)
        chapters = outline(pdf, page_count)
        chapters = resolve_spans(chapters + text_headings(pdf, chapters, page_count), page_count)
        pages_to_chapter = chapter_index(chapters, page_count)
        for page_number, page in enumerate(pdf, start=1):
            text = normalize_text(page.get_text("text", sort=True).strip())
            # Pages this sparse are scanned or decorative; the OCR pass below covers them without duplicating.
            if len(text) >= 80:
                for part in chunk_text(text):
                    records.append((page_number, "text", "body text", part, {"source": "pdf_text"}, None))

            page_dict = page.get_text("dict")
            ordinal = 0
            rendered = []

            def store_figure(image, caption, bbox):
                nonlocal ordinal
                ordinal += 1
                label, description, ocr, confidence = image_analysis(image)
                data, width, height = encode_image(image)
                images.append({
                    "page": page_number, "ordinal": ordinal, "mime": "image/webp",
                    "width": width, "height": height, "classification": label,
                    "caption": caption, "ocr": ocr, "data": data,
                })
                # The caption carries the figure number the book itself prints, so it belongs in the embedding.
                content = f"{caption}\n{description}" if caption else description
                records.append((
                    page_number, "image", label, content,
                    {"ocr": ocr, "confidence": confidence, "bbox": list(bbox), "caption": caption},
                    (page_number, ordinal),
                ))

            for figure in page_figures(page, page_dict):
                try:
                    store_figure(figure["image"], figure["caption"], figure["rect"])
                    rendered.append(figure["rect"])
                except Exception as exc:
                    records.append((page_number, "image", "unclassified visual", "A visual could not be decoded.", {"error": str(exc)[:300]}, None))

            images_seen = 0
            for block in page_dict.get("blocks", []):
                if block.get("type") != 1 or not block.get("image"):
                    continue
                images_seen += 1
                try:
                    bbox = fitz.Rect(block["bbox"]) if block.get("bbox") else None
                    # Skip rasters that a caption region already rendered; otherwise store them standalone.
                    if bbox is not None and any(region.contains(bbox) for region in rendered):
                        continue
                    image = Image.open(io.BytesIO(block["image"])).convert("RGB")
                    if image.width < 80 or image.height < 80:
                        continue
                    store_figure(image, find_caption(page_dict, block.get("bbox")), block.get("bbox") or (0, 0, 0, 0))
                except Exception as exc:
                    records.append((page_number, "image", "unclassified visual", "A visual could not be decoded.", {"error": str(exc)[:300]}, None))

            # A page with almost no machine-readable text is probably scanned. OCR and classify the full page.
            if len(text) < 80:
                pixmap = page.get_pixmap(matrix=fitz.Matrix(1.6, 1.6), alpha=False)
                page_image = Image.open(io.BytesIO(pixmap.tobytes("png"))).convert("RGB")
                label, description, ocr, confidence = image_analysis(page_image)
                data, width, height = encode_image(page_image)
                images.append({
                    "page": page_number, "ordinal": 0, "mime": "image/webp",
                    "width": width, "height": height, "classification": label,
                    "caption": None, "ocr": ocr, "data": data,
                })
                scanned_content = ocr if ocr else description
                for part in chunk_text(scanned_content):
                    records.append((page_number, "scanned_page", label, part, {"ocr": True, "confidence": confidence, "embedded_images": images_seen}, (page_number, 0)))
        pdf.close()
    except Exception as exc:
        raise HTTPException(422, f"Could not process PDF: {exc}") from exc

    if not records:
        raise HTTPException(422, "No readable text or visuals found")
    vectors = app.state.embedder.encode([record[3] for record in records], normalize_embeddings=True)
    with db() as connection:
        with connection.transaction():
            connection.execute("DELETE FROM document_chunk WHERE document_id = %s AND user_id = %s", (document_id, user_id))
            connection.execute("DELETE FROM document_chapter WHERE document_id = %s AND user_id = %s", (document_id, user_id))
            connection.execute("DELETE FROM document_image WHERE document_id = %s AND user_id = %s", (document_id, user_id))
            connection.execute(
                "UPDATE document SET book_title = COALESCE(%s, book_title), cover = COALESCE(%s, cover), "
                "cover_mime = COALESCE(%s, cover_mime) WHERE id = %s AND owner_id = %s",
                (book_title, cover_data, cover_mime, document_id, user_id),
            )

            # Figures go in first so their ids can be attached to the chunks that describe them.
            image_ids = {}
            for entry in images:
                row = connection.execute(
                    "INSERT INTO document_image (document_id,user_id,page,ordinal,mime,width,height,classification,caption,ocr,data) "
                    "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s) RETURNING id",
                    (document_id, user_id, entry["page"], entry["ordinal"], entry["mime"], entry["width"],
                     entry["height"], entry["classification"], entry["caption"], entry["ocr"], entry["data"]),
                ).fetchone()
                image_ids[(entry["page"], entry["ordinal"])] = row[0]

            with connection.cursor() as cursor:
                cursor.executemany(
                    "INSERT INTO document_chunk (document_id,user_id,title,page,kind,classification,content,metadata,embedding,chapter_number,chapter_title,image_id) "
                    "VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                    [
                        (document_id, user_id, title, *record[:4], json.dumps(record[4]), vector,
                         *pages_to_chapter.get(record[0], (None, None)),
                         image_ids.get(record[5]))
                        for record, vector in zip(records, vectors)
                    ]
                )
                if chapters:
                    cursor.executemany(
                        "INSERT INTO document_chapter (document_id,user_id,level,number,title,page_start,page_end,position) "
                        "VALUES (%s,%s,%s,%s,%s,%s,%s,%s)",
                        [
                            (document_id, user_id, entry["level"], entry["number"], entry["title"],
                             entry["page_start"], entry["page_end"], entry["position"])
                            for entry in chapters
                        ]
                    )
    return {"status": "ready", "chunks": len(records), "pages": page_count, "chapters": len(chapters),
            "figures": len(images), "book_title": book_title, "cover": cover_data is not None}


CHUNK_COLUMNS = "id,document_id,title,page,kind,classification,content,metadata,chapter_number,chapter_title,image_id"
FIGURE_MARKER = "[[figure:%s]]"


def owned_document(connection, user_id: int, document_id: int | None):
    if document_id is None:
        return None
    row = connection.execute(
        "SELECT id FROM document WHERE id=%s AND owner_id=%s AND status='ready'",
        (document_id, user_id),
    ).fetchone()
    return row[0] if row else None


def resolve_document(connection, user_id: int, document_id: int | None):
    """The explicitly preferred document when it is usable, otherwise the newest ingested one."""
    resolved = owned_document(connection, user_id, document_id)
    if resolved is not None:
        return resolved
    newest = connection.execute(
        "SELECT d.id FROM document d WHERE d.owner_id=%s AND d.status='ready' "
        "AND EXISTS (SELECT 1 FROM document_chunk c WHERE c.document_id=d.id AND c.user_id=%s) "
        "ORDER BY d.created_at DESC LIMIT 1",
        (user_id, user_id),
    ).fetchone()
    return newest[0] if newest else None


def page_range_results(connection, document_id: int, user_id: int, page_start: int, page_end: int,
                       retrieval: str, extra: dict | None = None):
    """One ordered entry per requested page, trimmed to fit the model's context budget."""
    rows = connection.execute(
        "SELECT title,page,kind,classification,content,chapter_number,chapter_title,image_id FROM document_chunk "
        "WHERE document_id=%s AND user_id=%s AND page BETWEEN %s AND %s ORDER BY page,id",
        (document_id, user_id, page_start, page_end),
    ).fetchall()

    chunks_by_page: dict[int, list[tuple]] = {}
    for row in rows:
        chunks_by_page.setdefault(row[1], []).append(row)

    page_contents = {
        page: "\n\n".join(
            f"[{row[2]}: {row[3] or 'unclassified'}]{'' if row[7] is None else ' ' + FIGURE_MARKER % row[7]}\n{row[4]}"
            for row in chunks_by_page.get(page, [])
        )
        for page in range(page_start, page_end + 1)
    }
    title = rows[0][0] if rows else "Document"

    # Pages are delivered whole. Trimming every page to an equal slice used to cut sentences (and
    # whole subsections) out of the middle of a chapter without anyone noticing, so instead we fill
    # the budget with complete pages and say plainly which pages did not fit.
    results = []
    spent = 0
    omitted = []
    for page in range(page_start, page_end + 1):
        page_chunks = chunks_by_page.get(page, [])
        content = page_contents[page]
        if not content:
            content = "[No extractable text or visual content was found for this PDF page.]"
        # A single page larger than the whole budget is pathological, but cut it on a sentence.
        if len(content) > CONTEXT_BUDGET:
            cut = content.rfind(". ", 0, CONTEXT_BUDGET)
            content = content[:cut + 1 if cut > 0 else CONTEXT_BUDGET]
            opened = content.rfind("[[")
            if opened > content.rfind("]]"):
                content = content[:opened]
            content += "\n[This page was longer than the whole context budget and was cut here.]"
        if spent + len(content) > CONTEXT_BUDGET and results:
            omitted.append(page)
            continue
        spent += len(content)
        results.append({
            "document_id": document_id,
            "title": title,
            "page": page,
            "kind": "page_context",
            "classification": "requested page",
            "content": content,
            "chapter_number": page_chunks[0][5] if page_chunks else None,
            "chapter_title": page_chunks[0][6] if page_chunks else None,
            "figures": [row[7] for row in page_chunks if row[7] is not None],
            "metadata": {"retrieval": retrieval, "chunk_count": len(page_chunks), "truncated": False, **(extra or {})},
            "score": 1.0,
        })

    if omitted:
        results.append({
            "document_id": document_id, "title": title, "page": omitted[0],
            "kind": "notice", "classification": "incomplete retrieval",
            "content": incomplete_notice(connection, document_id, user_id, omitted),
            "chapter_number": None, "chapter_title": None, "figures": [],
            "metadata": {"retrieval": retrieval, "omitted_pages": [omitted[0], omitted[-1]], **(extra or {})},
            "score": 1.0,
        })
    return results


def incomplete_notice(connection, document_id: int, user_id: int, omitted: list[int]) -> str:
    """Name the sections the reader did not get, so the answer can point at what to ask for next."""
    sections = connection.execute(
        "SELECT number,title,page_start,page_end FROM document_chapter "
        "WHERE document_id=%s AND user_id=%s AND number IS NOT NULL "
        "AND page_end >= %s AND page_start <= %s ORDER BY page_start,level",
        (document_id, user_id, omitted[0], omitted[-1]),
    ).fetchall()
    lines = []
    for number, title, start, end in sections:
        # Only sub-sections guide the reader anywhere; the requested chapter itself does not.
        if not number or "." not in number or number.count(".") > 1:
            continue
        if start >= omitted[0]:
            lines.append(f"- {number} {title} (pages {start}\u2013{end}) \u2014 not retrieved at all")
        else:
            lines.append(
                f"- {number} {title} (pages {start}\u2013{end}) \u2014 only pages {start}\u2013{omitted[0] - 1} "
                f"were retrieved; pages {omitted[0]}\u2013{end} are missing"
            )
    listed = "\n".join(lines)
    return (
        f"[INCOMPLETE RETRIEVAL] Pages {omitted[0]}\u2013{omitted[-1]} of this request did not fit in the "
        f"context budget and are NOT included above. The material shown stops at page {omitted[0] - 1}.\n"
        f"Sections that were left out:\n{listed or '- (page range not covered by the outline)'}\n"
        "State this clearly at the end of the answer and invite the reader to ask for one of these sections by name."
    )


def find_chapter(connection, document_id: int, user_id: int, reference: str):
    reference = reference.strip().rstrip(".")
    exact = connection.execute(
        "SELECT number,title,page_start,page_end FROM document_chapter "
        "WHERE document_id=%s AND user_id=%s AND number=%s ORDER BY level,position LIMIT 1",
        (document_id, user_id, reference),
    ).fetchone()
    if exact:
        return exact
    return connection.execute(
        "SELECT number,title,page_start,page_end FROM document_chapter "
        "WHERE document_id=%s AND user_id=%s AND title ILIKE %s ORDER BY level,position LIMIT 1",
        (document_id, user_id, f"%{reference}%"),
    ).fetchone()


def as_result(row, score: float, retrieval: str, match: str, term: str | None = None):
    metadata = dict(row[7] or {})
    metadata.update({"retrieval": retrieval, "match": match})
    if term is not None:
        metadata["term"] = term
    figure = row[10]
    content = row[6] if figure is None else f"{FIGURE_MARKER % figure}\n{row[6]}"
    return {
        "document_id": row[1], "title": row[2], "page": row[3], "kind": row[4], "classification": row[5],
        "content": content, "chapter_number": row[8], "chapter_title": row[9],
        "figures": [] if figure is None else [figure],
        "metadata": metadata, "score": float(score),
    }


@app.post("/search")
def search(request: SearchRequest):
    with db() as connection:
        if request.page_start is not None and request.page_end is not None:
            page_start, page_end = request.page_start, request.page_end
            if page_end < page_start or page_end - page_start >= MAX_PAGE_RANGE:
                raise HTTPException(422, f"Page ranges must contain between 1 and {MAX_PAGE_RANGE} pages")
            document_id = resolve_document(connection, request.user_id, request.document_id)
            if document_id is None:
                return {"results": []}
            return {"results": page_range_results(connection, document_id, request.user_id, page_start, page_end, "page_range")}

        if request.chapter is not None:
            document_id = resolve_document(connection, request.user_id, request.document_id)
            chapter = find_chapter(connection, document_id, request.user_id, request.chapter) if document_id else None
            if chapter is not None:
                number, chapter_title, page_start, page_end = chapter
                clamped = page_end - page_start + 1 > MAX_CHAPTER_PAGES
                if clamped:
                    page_end = page_start + MAX_CHAPTER_PAGES - 1
                extra = {"chapter": number, "chapter_title": chapter_title, "clamped": clamped}
                return {"results": page_range_results(
                    connection, document_id, request.user_id, page_start, page_end, "chapter", extra=extra
                )}
            # No outline entry matched, so fall through to semantic retrieval below.

        if request.figure is not None:
            document_id = resolve_document(connection, request.user_id, request.document_id)
            matches = [] if document_id is None else connection.execute(
                "SELECT id,page,caption,classification,ocr FROM document_image "
                "WHERE document_id=%s AND user_id=%s AND caption ~* %s ORDER BY page,ordinal LIMIT 3",
                # \y is PostgreSQL's word boundary; \b means backspace there.
                (document_id, request.user_id, CAPTION_PREFIX + re.escape(request.figure) + r"\y"),
            ).fetchall()
            if matches:
                results = []
                for image_id, page, caption, classification, ocr in matches:
                    results.append({
                        "document_id": document_id, "title": caption or "Figure", "page": page,
                        "kind": "figure", "classification": classification,
                        "content": f"{FIGURE_MARKER % image_id}\n{caption}\n{ocr or ''}".strip(),
                        "chapter_number": None, "chapter_title": None, "figures": [image_id],
                        "metadata": {"retrieval": "figure", "figure": request.figure}, "score": 1.0,
                    })
                # The page around the figure is what lets the model actually explain it.
                for page in sorted({row[1] for row in matches}):
                    results.extend(page_range_results(
                        connection, document_id, request.user_id, page, page, "figure",
                        extra={"figure": request.figure},
                    ))
                return {"results": results}
            # No caption matched that number, so fall through to the visual-biased search below.

        vector = app.state.embedder.encode(normalize_text(request.query), normalize_embeddings=True)
        scope = owned_document(connection, request.user_id, request.document_id)
        ids = request.document_ids
        if ids is not None and not ids:
            return {"results": []}
        collected: dict[int, dict] = {}

        if request.visual or request.figure is not None:
            visuals = connection.execute(
                f"SELECT {CHUNK_COLUMNS},1-(embedding <=> %s) AS score FROM document_chunk "
                "WHERE user_id=%s AND (%s::int IS NULL OR document_id=%s) AND (%s::int[] IS NULL OR document_id=ANY(%s::int[])) AND image_id IS NOT NULL "
                "ORDER BY embedding <=> %s LIMIT %s",
                (vector, request.user_id, scope, scope, ids, ids, vector, max(1, request.limit // 2)),
            ).fetchall()
            for row in visuals:
                collected[row[0]] = as_result(row, row[11], "figure", "visual")

        if request.term:
            lexical = connection.execute(
                f"SELECT {CHUNK_COLUMNS},1-(embedding <=> %s) AS score FROM document_chunk "
                "WHERE user_id=%s AND (%s::int IS NULL OR document_id=%s) AND (%s::int[] IS NULL OR document_id=ANY(%s::int[])) AND content ILIKE %s "
                "ORDER BY (coalesce(chapter_title,'') ~* %s) DESC, embedding <=> %s LIMIT %s",
                (vector, request.user_id, scope, scope, ids, ids, f"%{normalize_text(request.term)}%",
                 DEFINITION_CHAPTER_PATTERN, vector, request.limit),
            ).fetchall()
            for row in lexical:
                collected[row[0]] = as_result(row, row[11], "definition", "lexical", request.term)

        if len(collected) < request.limit:
            retrieval = "definition" if request.term else "semantic"
            semantic = connection.execute(
                f"SELECT {CHUNK_COLUMNS},1-(embedding <=> %s) AS score FROM document_chunk "
                "WHERE user_id=%s AND (%s::int IS NULL OR document_id=%s) AND (%s::int[] IS NULL OR document_id=ANY(%s::int[])) "
                "ORDER BY embedding <=> %s LIMIT %s",
                (vector, request.user_id, scope, scope, ids, ids, vector, request.limit),
            ).fetchall()
            for row in semantic:
                if len(collected) >= request.limit:
                    break
                collected.setdefault(row[0], as_result(row, row[11], retrieval, "semantic", request.term))

        return {"results": list(collected.values())[:request.limit]}
