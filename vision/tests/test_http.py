import os
import unittest
from unittest.mock import patch

from fastapi.testclient import TestClient
from main import app


class HttpTest(unittest.TestCase):
    @patch.dict(os.environ, {"INTERNAL_API_TOKEN": "test", "AWS_LIVENESS_ROLE_ARN": ""})
    def test_http_errors(self):
        with TestClient(app) as client:
            self.assertEqual(client.post("/identity/session").status_code, 401)
            client.headers["Authorization"] = "Bearer test"
            self.assertEqual(client.post("/identity/session").status_code, 503)
            self.assertEqual(client.post("/presence", files={"frame": b"bad"}).status_code, 422)
            self.assertEqual(client.post("/presence", files={"frame": bytes(512001)}).status_code, 413)
