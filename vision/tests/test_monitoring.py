import ast
from pathlib import Path
import unittest
from unittest.mock import Mock

from monitoring.application import FrameTooLarge, Monitoring
from monitoring.domain import Detection, WORLD_CLASSES


class MonitoringTest(unittest.TestCase):
    def setUp(self):
        self.identity = Mock()
        self.detector = Mock()
        self.monitor = Monitoring(self.identity, self.detector)

    def test_identity_thresholds(self):
        result = {"ReferenceImage": {"Bytes": b"sample"}, "Status": "SUCCEEDED", "Confidence": 89}
        self.identity.liveness.return_value = result
        self.assertFalse(self.monitor.verify("test", b"ref")["verified"])
        self.identity.matches.assert_not_called()
        result["Confidence"] = 90
        self.identity.matches.return_value = True
        self.assertTrue(self.monitor.verify("test", b"ref")["verified"])
        self.identity.matches.assert_called_once_with(b"ref", b"sample", 95)

    def test_detection_threshold_and_duplicates(self):
        self.detector.detect.return_value = [
            Detection(WORLD_CLASSES[index], confidence, [0, 0, 1, 1], [0.5, 0.5])
            for index, confidence in [(0, .5), (0, .49), (1, .38), (1, .8)]
        ]
        result = self.monitor.presence(b"sample")
        self.assertEqual(result["people"], 1)
        self.assertEqual(result["center"], [.5, .5])
        self.assertEqual(result["prohibited"], ["cell_phone"])
        self.assertEqual(len(result["detections"]), 3)

    def test_frame_limit_before_inference(self):
        with self.assertRaises(FrameTooLarge):
            self.monitor.presence(bytes(512001))
        self.detector.detect.assert_not_called()

    def test_boundaries(self):
        for layer in ("domain", "application"):
            path = Path(__file__).resolve().parents[1] / "monitoring" / (layer + ".py")
            for node in ast.walk(ast.parse(path.read_text())):
                names = []
                if isinstance(node, ast.ImportFrom):
                    names = [node.module or alias.name for alias in node.names]
                elif isinstance(node, ast.Import):
                    names = [alias.name for alias in node.names]
                forbidden = ("boto3", "botocore", "PIL", "ultralytics", "fastapi", "aws", "yolo", "main")
                if layer == "domain":
                    forbidden += ("application",)
                for name in names:
                    self.assertNotIn(name.removeprefix("monitoring.").split(".")[0], forbidden)
