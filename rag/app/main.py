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


def db():
    connection = psycopg.connect(DATABASE_URL)
    register_vector(connection)
    return connection


def chunk_text(text: str, maximum: int = 1100, overlap: int = 160):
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


def image_analysis(image: Image.Image):
    ocr = pytesseract.image_to_string(image, lang=OCR_LANGUAGES).strip()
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
async def ingest(document_id: int = Form(...), user_id: int = Form(...), title: str = Form(...), file: UploadFile = File(...)):
    if file.content_type != "application/pdf":
        raise HTTPException(415, "Only PDFs are supported")
    payload = await file.read()
    if len(payload) > 100 * 1024 * 1024:
        raise HTTPException(413, "PDF exceeds 100 MB")
    records = []
    try:
        pdf = fitz.open(stream=payload, filetype="pdf")
        page_count = len(pdf)
        for page_number, page in enumerate(pdf, start=1):
            text = page.get_text("text", sort=True).strip()
            for part in chunk_text(text):
                records.append((page_number, "text", "body text", part, {"source": "pdf_text"}))

            page_dict = page.get_text("dict")
            images_seen = 0
            for block in page_dict.get("blocks", []):
                if block.get("type") != 1 or not block.get("image"):
                    continue
                images_seen += 1
                try:
                    image = Image.open(io.BytesIO(block["image"])).convert("RGB")
                    if image.width < 80 or image.height < 80:
                        continue
                    label, description, ocr, confidence = image_analysis(image)
                    records.append((page_number, "image", label, description, {"ocr": ocr, "confidence": confidence, "bbox": block.get("bbox")}))
                except Exception as exc:
                    records.append((page_number, "image", "unclassified visual", "A visual could not be decoded.", {"error": str(exc)[:300]}))

            # A page with almost no machine-readable text is probably scanned. OCR and classify the full page.
            if len(text) < 80:
                pixmap = page.get_pixmap(matrix=fitz.Matrix(1.6, 1.6), alpha=False)
                page_image = Image.open(io.BytesIO(pixmap.tobytes("png"))).convert("RGB")
                label, description, ocr, confidence = image_analysis(page_image)
                scanned_content = ocr if ocr else description
                for part in chunk_text(scanned_content):
                    records.append((page_number, "scanned_page", label, part, {"ocr": True, "confidence": confidence, "embedded_images": images_seen}))
        pdf.close()
    except Exception as exc:
        raise HTTPException(422, f"Could not process PDF: {exc}") from exc

    if not records:
        raise HTTPException(422, "No readable text or visuals found")
    vectors = app.state.embedder.encode([record[3] for record in records], normalize_embeddings=True)
    with db() as connection:
        with connection.transaction():
            connection.execute("DELETE FROM document_chunk WHERE document_id = %s AND user_id = %s", (document_id, user_id))
            with connection.cursor() as cursor:
                cursor.executemany(
                    "INSERT INTO document_chunk (document_id,user_id,title,page,kind,classification,content,metadata,embedding) VALUES (%s,%s,%s,%s,%s,%s,%s,%s,%s)",
                    [(document_id, user_id, title, *record[:4], json.dumps(record[4]), vector) for record, vector in zip(records, vectors)]
                )
    return {"status": "ready", "chunks": len(records), "pages": page_count}


@app.post("/search")
def search(request: SearchRequest):
    vector = app.state.embedder.encode(request.query, normalize_embeddings=True)
    with db() as connection:
        rows = connection.execute(
            "SELECT document_id,title,page,kind,classification,content,metadata,1-(embedding <=> %s) AS score FROM document_chunk WHERE user_id=%s ORDER BY embedding <=> %s LIMIT %s",
            (vector, request.user_id, vector, request.limit)
        ).fetchall()
    return {"results": [{"document_id": row[0], "title": row[1], "page": row[2], "kind": row[3], "classification": row[4], "content": row[5], "metadata": row[6], "score": float(row[7])} for row in rows]}
