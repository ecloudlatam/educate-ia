from __future__ import annotations

import base64
import os
from pathlib import Path
import tempfile
from types import SimpleNamespace
import unittest

from fastapi.testclient import TestClient

import main as mineru_app

FAKE_PNG = base64.b64decode(
    "iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII="
)


class FakeDoclibClient:
    def __init__(self, asset_path: Path) -> None:
        self.asset_path = asset_path
        self.polls = 0
        self.last_request = None

    def get_server_status(self):
        return SimpleNamespace(running=True)

    def ensure_parse(self, request):
        self.last_request = request
        return SimpleNamespace(
            short_id="doc123",
            sha256="a" * 64,
            tier=request.tier or "standard",
            status="pending",
            wait_parse_ids=[42],
        )

    def get_parse(self, parse_id: int):
        self.polls += 1
        if self.polls == 1:
            return SimpleNamespace(id=parse_id, status="parsing", error_code=None, error_msg=None)
        return SimpleNamespace(id=parse_id, status="done", error_code=None, error_msg=None)

    def get_doc(self, doc_ref: str):
        return SimpleNamespace(short_id=doc_ref, page_count=1)

    def read_content(self, locator: str, **kwargs):
        if kwargs.get("format") == "image":
            return SimpleNamespace(
                asset=SimpleNamespace(path=str(self.asset_path), mime_type="image/png"),
            )
        return SimpleNamespace(
            content=(
                "## Escritura creativa\n\n"
                "![Esquema de leyenda](doc:doc123/tier:standard/page:1/block:3)\n\n"
                "<table><tr><td>¿Qué personajes participan?</td><td></td></tr></table>"
            ),
            truncated=False,
            next_request=None,
        )

    def close(self) -> None:
        return None


class MineruServiceTest(unittest.TestCase):
    def setUp(self) -> None:
        self.tmp = tempfile.TemporaryDirectory()
        os.environ["MINERU_HOME"] = self.tmp.name
        os.environ["INTERNAL_API_TOKEN"] = "secret-token"
        os.environ["MINERU_SKIP_SERVER_AUTOSTART"] = "true"
        os.environ["MINERU_REMOTE"] = "true"

        self.asset_file = Path(self.tmp.name) / "crop.png"
        self.asset_file.write_bytes(FAKE_PNG)
        self.fake = FakeDoclibClient(self.asset_file)
        mineru_app._client_override = self.fake
        self.client = TestClient(mineru_app.app)

    def tearDown(self) -> None:
        mineru_app._client_override = None
        self.tmp.cleanup()

    def test_auth_health_parse_and_asset_flow(self) -> None:
        health = self.client.get("/health")
        self.assertEqual(health.status_code, 200)
        self.assertTrue(health.json()["mineru_server"])

        unauth = self.client.post("/parse", files={"file": ("libro.pdf", b"%PDF-1.4", "application/pdf")})
        self.assertEqual(unauth.status_code, 401)

        headers = {"Authorization": "Bearer secret-token"}
        submit = self.client.post(
            "/parse",
            headers=headers,
            files={"file": ("libro.pdf", b"%PDF-1.4\n%%EOF", "application/pdf")},
            data={"tier": "standard", "extract_images": "true"},
        )
        self.assertEqual(submit.status_code, 200)
        job_id = submit.json()["job_id"]
        self.assertTrue(self.fake.last_request.remote)
        self.assertEqual(self.fake.last_request.tier, "standard")

        pending = self.client.get(f"/parse/{job_id}", headers=headers)
        self.assertEqual(pending.status_code, 200)
        self.assertEqual(pending.json()["status"], "running")

        done = self.client.get(f"/parse/{job_id}", headers=headers)
        self.assertEqual(done.status_code, 200)
        body = done.json()
        self.assertEqual(body["status"], "done")
        self.assertEqual(body["page_count"], 1)
        self.assertEqual(len(body["images"]), 1)
        self.assertEqual(body["images"][0]["filename"], "p1-b3.png")
        self.assertIn("![Esquema de leyenda](images/p1-b3.png)", body["pages"][0]["markdown"])
        self.assertIn("<table><tr><td>¿Qué personajes participan?</td><td></td></tr></table>", body["pages"][0]["markdown"])

        asset_resp = self.client.get(body["images"][0]["asset_path"], headers=headers)
        self.assertEqual(asset_resp.status_code, 200)
        self.assertEqual(asset_resp.content, FAKE_PNG)


if __name__ == "__main__":
    unittest.main()
