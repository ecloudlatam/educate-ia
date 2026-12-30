import ast
from pathlib import Path
import unittest

APP = Path(__file__).resolve().parents[1] / "app"


def imports(path):
    for node in ast.walk(ast.parse(path.read_text())):
        if isinstance(node, ast.ImportFrom):
            for name in node.names:
                yield f"{node.module}.{name.name}"
        elif isinstance(node, ast.Import):
            yield from (name.name for name in node.names)


class Boundaries(unittest.TestCase):
    def test_core_has_no_adapter_imports(self):
        for layer in ("domain", "application"):
            for path in (APP / layer).rglob("*.py"):
                for name in imports(path):
                    self.assertFalse(name.startswith(("app.api", "app.infrastructure", "app.graphs",
                                                      "app.wiring", "app.core", "fastapi", "redis", "langgraph")),
                                     f"{path.name} imports {name}")
                    if layer == "domain":
                        self.assertFalse(name.startswith("app.application"))

    def test_bus_does_not_call_http_handlers(self):
        for name in imports(APP / "infrastructure/question_bus.py"):
            self.assertFalse(name.startswith(("app.api", "fastapi")))
