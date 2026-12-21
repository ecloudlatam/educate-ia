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

ALLOWED_EXTENSIONS = {".pdf", ".docx", ".pptx", ".png", ".jpg", ".jpeg", ".webp", ".txt"}
MAX_UPLOAD_BYTES = 150 * 1024 * 1024
VALID_TIERS = ("flash", "basic", "standard", "advanced")
BLOCK_IMAGE_RE = re.compile(r"!\[([^\]]*)\]\((doc:[^)\s]+/block:(\d+))\)")
JOB_ID_RE = re.compile(r"^[a-f0-9]{16,64}$")
ASSET_NAME_RE = re.compile(r"^[A-Za-z0-9._-]{1,160}$")

_client_override: Any = None


def _mineru_home() -> Path:
    base = Path(os.getenv("MINERU_HOME") or "/tmp/educa-mineru")
    base.mkdir(parents=True, exist_ok=True)
    return base


def _uploads_dir() -> Path:
    path = _mineru_home() / "service_uploads"
    path.mkdir(parents=True, exist_ok=True)
    return path


def _jobs_dir() -> Path:
    path = _mineru_home() / "service_jobs"
    path.mkdir(parents=True, exist_ok=True)
    return path


def _assets_dir(job_id: str) -> Path:
    path = _mineru_home() / "service_assets" / job_id
    path.mkdir(parents=True, exist_ok=True)
    return path


def _env_bool(name: str, default: bool) -> bool:
    raw = os.getenv(name)
    if raw is None or raw.strip() == "":
        return default
    return raw.strip().lower() in {"1", "true", "yes", "on"}


def normalize_tier(raw: str | None) -> str:
    value = (raw or os.getenv("MINERU_DEFAULT_TIER") or "standard").strip().lower()
    if value in VALID_TIERS:
        return value
    return {
        "vlm": "standard",
        "cost_effective": "standard",
        "pipeline": "basic",
        "fast": "flash",
        "agentic": "advanced",
        "agentic_plus": "advanced",
    }.get(value, "standard")


def _default_remote() -> bool:
    return _env_bool("MINERU_REMOTE", bool(os.getenv("MINERU_API_KEY", "").strip()))


def _find_mineru_bin() -> str:
    sibling = Path(sys.executable).resolve().parent / "mineru"
    if sibling.exists():
        return str(sibling)
    found = shutil.which("mineru")
    if found:
        return found
    raise RuntimeError("No se encontró el ejecutable `mineru` en el entorno Python.")


def _ensure_server_started() -> None:
    if _client_override is not None:
        return
    from mineru import DoclibClient
    from mineru.doclib.types import ConfigSetRequest

    def _try_status() -> bool:
        try:
            client = DoclibClient()
            try:
                client.get_server_status()
                return True
            finally:
                client.close()
        except Exception:
            return False

    if not _try_status():
        env = os.environ.copy()
        env.setdefault("MINERU_HOME", str(_mineru_home()))
        env.setdefault("MINERU_TELEMETRY_DISABLED", "1")
        subprocess.run(
            [_find_mineru_bin(), "server", "start"],
            env=env,
            check=True,
            capture_output=True,
            text=True,
            timeout=60,
        )

    api_key = os.getenv("MINERU_API_KEY", "").strip()
    if api_key:
        client = DoclibClient()
        try:
            client.set_config("parse_server.remote.api_key", ConfigSetRequest(value=api_key))
        finally:
            client.close()


def get_doclib_client() -> Any:
    if _client_override is not None:
        return _client_override
    from mineru import DoclibClient

    return DoclibClient()


def authenticate(authorization: str = Header(default="")) -> None:
    token = os.environ.get("INTERNAL_API_TOKEN", "")
    if not token or not hmac.compare_digest(authorization, f"Bearer {token}"):
        raise HTTPException(401, "No autorizado")


@asynccontextmanager
async def lifespan(_app: FastAPI) -> AsyncIterator[None]:
    if not _env_bool("MINERU_SKIP_SERVER_AUTOSTART", False):
        try:
            _ensure_server_started()
        except Exception as exc:
            print(f"Advertencia iniciando `mineru server`: {exc}", flush=True)
    yield


app = FastAPI(docs_url=None, redoc_url=None, lifespan=lifespan)


@app.get("/health")
def health() -> dict[str, Any]:
    server_ok = False
    server_error: str | None = None
    client = None
    try:
        client = get_doclib_client()
        client.get_server_status()
        server_ok = True
    except Exception as exc:
        server_error = str(exc)
    finally:
        if client is not None and client is not _client_override and hasattr(client, "close"):
            client.close()

    return {
        "status": "ok" if server_ok else "degraded",
        "mineru_server": server_ok,
        "remote_default": _default_remote(),
        "has_api_key": bool(os.getenv("MINERU_API_KEY", "").strip()),
        **({"error": server_error} if server_error else {}),
    }


@app.post("/parse", dependencies=[Depends(authenticate)])
async def submit_parse(
    file: UploadFile = File(...),
    tier: str = Form(default=""),
    extract_images: bool = Form(default=True),
    remote: bool | None = Form(default=None),
) -> dict[str, Any]:
    original_name = Path(file.filename or "document.pdf").name
    ext = Path(original_name).suffix.lower()
    if ext not in ALLOWED_EXTENSIONS:
        raise HTTPException(422, f"Extensión no soportada: {ext or 'sin extensión'}")

    content = await file.read()
    if not content:
        raise HTTPException(422, "El archivo está vacío")
    if len(content) > MAX_UPLOAD_BYTES:
        raise HTTPException(413, "El archivo excede el límite de 150 MB")

    job_id = uuid.uuid4().hex
    safe_stem = re.sub(r"[^A-Za-z0-9._-]+", "_", Path(original_name).stem).strip("_") or "document"
    saved_path = _uploads_dir() / f"{job_id}_{safe_stem[:80]}{ext}"
    saved_path.write_bytes(content)

    resolved_tier = normalize_tier(tier)
    use_remote = _default_remote() if remote is None else remote

    if _client_override is None:
        _ensure_server_started()

    from mineru.doclib import ParseRequest

    client = get_doclib_client()
    try:
        submit = client.ensure_parse(
            ParseRequest(
                path=str(saved_path),
                tier=resolved_tier,
                page_range="all",
                remote=use_remote,
            )
        )
    except Exception as exc:
        saved_path.unlink(missing_ok=True)
        raise HTTPException(502, f"MinerU no pudo encolar el documento: {exc}") from exc
    finally:
        if client is not _client_override and hasattr(client, "close"):
            client.close()

    job_meta = {
        "job_id": job_id,
        "filename": original_name,
        "saved_path": str(saved_path),
        "short_id": submit.short_id,
        "sha256": submit.sha256,
        "tier": submit.tier,
        "remote": use_remote,
        "extract_images": bool(extract_images),
        "wait_parse_ids": list(submit.wait_parse_ids or []),
    }
    (_jobs_dir() / f"{job_id}.json").write_text(json.dumps(job_meta, ensure_ascii=False), encoding="utf-8")

    return {
        "job_id": job_id,
        "short_id": submit.short_id,
        "sha256": submit.sha256,
        "tier": submit.tier,
        "status": submit.status,
        "wait_parse_ids": job_meta["wait_parse_ids"],
    }


def _read_page_markdown(client: Any, doc_ref: str, tier: str, page_no: int) -> str:
    locator = f"doc:{doc_ref}/tier:{tier}/page:{page_no}"
    chunks: list[str] = []
    after: str | None = None
    for _ in range(30):
        resp = client.read_content(
            locator,
            after=after,
            format="markdown",
            no_marker=True,
            limit=200_000,
        )
        if resp.content:
            chunks.append(resp.content)
        if not getattr(resp, "truncated", False):
            break
        next_req = getattr(resp, "next_request", None)
        next_after = getattr(next_req, "after", None) if next_req is not None else None
        if not next_after or next_after == after:
            break
        after = next_after
    return "\n".join(chunks).strip()


def _materialize_page_images(
    client: Any,
    job_id: str,
    page_no: int,
    markdown: str,
    extract_images: bool,
    collected: list[dict[str, Any]],
) -> str:
    if not markdown or "doc:" not in markdown:
        return markdown

    assets_root = _assets_dir(job_id) if extract_images else None

    def _replace(match: re.Match[str]) -> str:
        alt = (match.group(1) or "").strip() or f"Figura página {page_no}"
        locator = match.group(2)
        block_no = match.group(3)
        if not extract_images or assets_root is None:
            return ""
        try:
            img_resp = client.read_content(locator, format="image", image_format="png")
            asset = getattr(img_resp, "asset", None)
            src_path = Path(asset.path) if asset and getattr(asset, "path", None) else None
            if src_path is None or not src_path.is_file():
                return ""
            ext = src_path.suffix.lower().lstrip(".") or "png"
            if ext not in {"png", "jpg", "jpeg", "webp", "gif"}:
                ext = "png"
            filename = f"p{page_no}-b{block_no}.{ext}"
            dest = assets_root / filename
            dest.write_bytes(src_path.read_bytes())
            mime = getattr(asset, "mime_type", None) or ("image/jpeg" if ext in {"jpg", "jpeg"} else f"image/{ext}")
            collected.append(
                {
                    "filename": filename,
                    "page_number": page_no,
                    "caption": alt,
                    "mime_type": mime,
                    "asset_path": f"/assets/{job_id}/{filename}",
                }
            )
            return f"![{alt}](images/{filename})"
        except Exception:
            return ""

    return BLOCK_IMAGE_RE.sub(_replace, markdown)


@app.get("/parse/{job_id}", dependencies=[Depends(authenticate)])
def get_parse_result(job_id: str) -> dict[str, Any]:
    if not JOB_ID_RE.fullmatch(job_id):
        raise HTTPException(422, "job_id inválido")

    meta_path = _jobs_dir() / f"{job_id}.json"
    if not meta_path.is_file():
        raise HTTPException(404, "Tarea no encontrada")

    cached_result_path = _jobs_dir() / f"{job_id}.result.json"
    if cached_result_path.is_file():
        return json.loads(cached_result_path.read_text(encoding="utf-8"))

    job = json.loads(meta_path.read_text(encoding="utf-8"))
    client = get_doclib_client()
    try:
        for parse_id in job.get("wait_parse_ids", []):
            info = client.get_parse(int(parse_id))
            if info.status in ("pending", "parsing"):
                return {"job_id": job_id, "status": "running", "pages": [], "images": []}
            if info.status == "failed":
                err = f"{info.error_code or ''} {info.error_msg or ''}".strip() or "MinerU falló al procesar el documento"
                return {"job_id": job_id, "status": "failed", "error": err, "pages": [], "images": []}

        doc_ref = job.get("short_id") or job.get("sha256")
        tier = job["tier"]
        extract_images = bool(job.get("extract_images", True))
        doc = client.get_doc(doc_ref)
        page_count = int(doc.page_count or 0)

        pages: list[dict[str, Any]] = []
        images: list[dict[str, Any]] = []

        if page_count > 0:
            for page_no in range(1, page_count + 1):
                md = _read_page_markdown(client, doc_ref, tier, page_no)
                md = _materialize_page_images(client, job_id, page_no, md, extract_images, images)
                pages.append({"page": page_no, "markdown": md, "header": "", "footer": ""})
        else:
            full = client.get_doc_content(doc_ref, tier=tier, format="markdown", no_marker=True, limit=200_000)
            md = _materialize_page_images(client, job_id, 1, (full.content or "").strip(), extract_images, images)
            if md:
                pages.append({"page": 1, "markdown": md, "header": "", "footer": ""})

        result = {
            "job_id": job_id,
            "status": "done",
            "short_id": doc.short_id,
            "tier": tier,
            "page_count": len(pages),
            "pages": pages,
            "images": images,
        }
        cached_result_path.write_text(json.dumps(result, ensure_ascii=False), encoding="utf-8")
        return result
    except HTTPException:
        raise
    except Exception as exc:
        raise HTTPException(502, f"Error leyendo resultado de MinerU: {exc}") from exc
    finally:
        if client is not _client_override and hasattr(client, "close"):
            client.close()


@app.get("/assets/{job_id}/{filename}", dependencies=[Depends(authenticate)])
def get_asset(job_id: str, filename: str) -> FileResponse:
    if not JOB_ID_RE.fullmatch(job_id) or not ASSET_NAME_RE.fullmatch(filename):
        raise HTTPException(422, "Parámetros inválidos")

    target = _assets_dir(job_id) / filename
    if not target.is_file():
        raise HTTPException(404, "Imagen no encontrada")

    return FileResponse(path=target)
