from __future__ import annotations

from collections.abc import AsyncIterator
from contextlib import asynccontextmanager
import hmac
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import sys
import uuid
from typing import Any

from fastapi import Depends, FastAPI, File, Form, Header, HTTPException, UploadFile
from fastapi.responses import FileResponse

ALLOWED_EXTS = {".pdf", ".docx", ".pptx", ".png", ".jpg", ".jpeg", ".webp", ".txt"}
VALID_TIERS = {"flash", "basic", "standard", "advanced"}
BLOCK_IMG_RE = re.compile(r"!\[([^\]]*)\]\((doc:[^)\s]+/block:(\d+))\)")
SAFE_ID_RE = re.compile(r"^[A-Za-z0-9._-]{1,160}$")

_client_override: Any = None


def _dir(sub: str) -> Path:
    path = Path(os.getenv("MINERU_HOME") or "/tmp/educa-mineru") / sub
    path.mkdir(parents=True, exist_ok=True)
    return path


def _remote_default() -> bool:
    raw = os.getenv("MINERU_REMOTE", "").strip().lower()
    return raw in {"1", "true", "yes"} if raw else bool(os.getenv("MINERU_API_KEY", "").strip())


def _client() -> Any:
    if _client_override is not None:
        return _client_override
    from mineru import DoclibClient

    return DoclibClient()


def _ensure_server() -> None:
    if _client_override is not None:
        return
    from mineru.doclib.types import ConfigSetRequest

    try:
        c = _client()
        try:
            c.get_server_status()
        finally:
            c.close()
    except Exception:
        bin_path = Path(sys.executable).resolve().parent / "mineru"
        cmd = str(bin_path) if bin_path.exists() else (shutil.which("mineru") or "mineru")
        env = {**os.environ, "MINERU_HOME": str(_dir("")), "MINERU_TELEMETRY_DISABLED": "1"}
        subprocess.run([cmd, "server", "start"], env=env, check=True, capture_output=True, text=True, timeout=60)

    if api_key := os.getenv("MINERU_API_KEY", "").strip():
        c = _client()
        try:
            c.set_config("parse_server.remote.api_key", ConfigSetRequest(value=api_key))
        finally:
            c.close()


def authenticate(authorization: str = Header(default="")) -> None:
    token = os.environ.get("INTERNAL_API_TOKEN", "")
    if not token or not hmac.compare_digest(authorization, f"Bearer {token}"):
        raise HTTPException(401, "No autorizado")


@asynccontextmanager
async def lifespan(_app: FastAPI) -> AsyncIterator[None]:
    if os.getenv("MINERU_SKIP_SERVER_AUTOSTART", "").lower() not in {"1", "true"}:
        try:
            _ensure_server()
        except Exception as exc:
            print(f"Advertencia iniciando mineru server: {exc}", flush=True)
    yield


app = FastAPI(docs_url=None, redoc_url=None, lifespan=lifespan)


@app.get("/health")
def health() -> dict[str, Any]:
    c = _client()
    try:
        c.get_server_status()
        return {"status": "ok", "mineru_server": True, "remote_default": _remote_default()}
    except Exception as exc:
        return {"status": "degraded", "mineru_server": False, "error": str(exc)}
    finally:
        if c is not _client_override:
            c.close()


@app.post("/parse", dependencies=[Depends(authenticate)])
async def submit_parse(
    file: UploadFile = File(...),
    tier: str = Form(default="standard"),
    extract_images: bool = Form(default=True),
) -> dict[str, Any]:
    ext = Path(file.filename or "doc.pdf").suffix.lower()
    if ext not in ALLOWED_EXTS:
        raise HTTPException(422, f"Extensión no soportada: {ext}")
    data = await file.read()
    if not data or len(data) > 150 * 1024 * 1024:
        raise HTTPException(422 if not data else 413, "Archivo vacío o mayor a 150 MB")

    job_id = uuid.uuid4().hex
    saved = _dir("uploads") / f"{job_id}{ext}"
    saved.write_bytes(data)
    chosen_tier = tier.lower() if tier.lower() in VALID_TIERS else "standard"
    _ensure_server()

    from mineru.doclib import ParseRequest

    c = _client()
    try:
        sub = c.ensure_parse(ParseRequest(path=str(saved), tier=chosen_tier, page_range="all", remote=_remote_default()))
    except Exception as exc:
        saved.unlink(missing_ok=True)
        raise HTTPException(502, f"MinerU error: {exc}") from exc
    finally:
        if c is not _client_override:
            c.close()

    meta = {
        "job_id": job_id,
        "short_id": sub.short_id,
        "sha256": sub.sha256,
        "tier": sub.tier,
        "extract_images": extract_images,
        "wait_parse_ids": list(sub.wait_parse_ids or []),
    }
    (_dir("jobs") / f"{job_id}.json").write_text(json.dumps(meta), encoding="utf-8")
    return {"job_id": job_id, "short_id": sub.short_id, "tier": sub.tier, "status": sub.status}


@app.get("/parse/{job_id}", dependencies=[Depends(authenticate)])
def get_parse_result(job_id: str) -> dict[str, Any]:
    if not SAFE_ID_RE.fullmatch(job_id):
        raise HTTPException(422, "job_id inválido")
    meta_file = _dir("jobs") / f"{job_id}.json"
    if not meta_file.is_file():
        raise HTTPException(404, "Tarea no encontrada")
    cache_file = _dir("jobs") / f"{job_id}.result.json"
    if cache_file.is_file():
        return json.loads(cache_file.read_text(encoding="utf-8"))

    job = json.loads(meta_file.read_text(encoding="utf-8"))
    c = _client()
    try:
        for pid in job["wait_parse_ids"]:
            info = c.get_parse(int(pid))
            if info.status in ("pending", "parsing"):
                return {"job_id": job_id, "status": "running", "pages": [], "images": []}
            if info.status == "failed":
                return {"job_id": job_id, "status": "failed", "error": info.error_msg or info.error_code or "failed"}

        doc_ref, tier = job["short_id"] or job["sha256"], job["tier"]
        page_count = int(c.get_doc(doc_ref).page_count or 1)
        pages, images = [], []
        assets_root = _dir(f"assets/{job_id}")

        for page_no in range(1, page_count + 1):
            md = (c.read_content(f"doc:{doc_ref}/tier:{tier}/page:{page_no}", format="markdown", no_marker=True, limit=200_000).content or "").strip()

            def _crop(m: re.Match[str]) -> str:
                alt = (m.group(1) or "").strip() or f"Figura página {page_no}"
                if not job["extract_images"]:
                    return ""
                try:
                    asset = c.read_content(m.group(2), format="image", image_format="png").asset
                    src = Path(asset.path)
                    fname = f"p{page_no}-b{m.group(3)}{src.suffix.lower() or '.png'}"
                    (assets_root / fname).write_bytes(src.read_bytes())
                    images.append({"filename": fname, "page_number": page_no, "caption": alt, "mime_type": asset.mime_type or "image/png", "asset_path": f"/assets/{job_id}/{fname}"})
                    return f"![{alt}](images/{fname})"
                except Exception:
                    return ""

            pages.append({"page": page_no, "markdown": BLOCK_IMG_RE.sub(_crop, md), "header": "", "footer": ""})

        result = {"job_id": job_id, "status": "done", "page_count": len(pages), "pages": pages, "images": images}
        cache_file.write_text(json.dumps(result, ensure_ascii=False), encoding="utf-8")
        return result
    finally:
        if c is not _client_override:
            c.close()


@app.get("/assets/{job_id}/{filename}", dependencies=[Depends(authenticate)])
def get_asset(job_id: str, filename: str) -> FileResponse:
    if not SAFE_ID_RE.fullmatch(job_id) or not SAFE_ID_RE.fullmatch(filename):
        raise HTTPException(422, "Parámetros inválidos")
    target = _dir(f"assets/{job_id}") / filename
    if not target.is_file():
        raise HTTPException(404, "Imagen no encontrada")
    return FileResponse(path=target)
