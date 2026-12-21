# Servicio MinerU (Python SDK)

Microservicio FastAPI en Python 3.12 que encapsula **MinerU 4.x (`DoclibClient` + `mineru server`)** para convertir PDFs y DOCX en páginas Markdown estructuradas (tablas, fórmulas, orden de lectura) y recortar automáticamente las figuras reales en alta resolución por *bounding box*.

## Variables de entorno

- `INTERNAL_API_TOKEN`: token Bearer interno compartido con `ingestion`.
- `MINERU_API_KEY`: token de MinerU (`https://mineru.net/apiManage/token`).
- `MINERU_REMOTE`: `true` por defecto (usa MinerU Cloud desde Railway sin GPU local). Usa `false` para parseo local.
- `MINERU_DEFAULT_TIER`: `standard` por defecto (`flash`, `basic`, `standard`, `advanced`).
- `MINERU_HOME`: directorio de caché del daemon `mineru server` y archivos temporales.

## Uso local

```bash
cd mineru
uv venv --python 3.12 .venv
uv pip install --python .venv/bin/python -r requirements.txt
cp .env.example .env
.venv/bin/uvicorn main:app --host 127.0.0.1 --port 8004
```

## Endpoints

- `GET /health`: estado del servicio y del daemon `mineru server`.
- `POST /parse`: sube un archivo (`file`, `tier`, `extract_images`, `remote`) y devuelve `job_id`.
- `GET /parse/{job_id}`: consulta estado (`running`, `done`, `failed`) y al finalizar devuelve `pages` y `images`.
- `GET /assets/{job_id}/{filename}`: descarga una figura recortada del documento.
