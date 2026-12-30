from unittest import IsolatedAsyncioTestCase
from unittest.mock import patch

from pydantic import ValidationError
from app.domain.study_plan import StudyPlanTurnRequest
from app.infrastructure import visual_search as visual


class VisualSearchTest(IsolatedAsyncioTestCase):
    def setUp(self):
        visual._vectors.clear()
        self.payload = StudyPlanTurnRequest(
            material_id=1, book_title="Science", user_message="Compare",
            chat_images=["/9j/AA==", "/9j/AQ=="],
            passages=[{"page": 5, "text": "Plants"}, {"page": 8, "text": "Animals"}],
        )

    async def test_multiple_images_rank_pages_and_clear_context(self):
        with patch.object(visual, "embed", side_effect=[[[0,1],[1,0]], [[1,0],[0,1]]]):
            async with visual.visual_context(self.payload) as notice:
                self.assertFalse(notice)
                content = visual.study_message("test").content
                self.assertEqual(len(content), 3)
                self.assertLess(content[0]["text"].index("pág. 8"), content[0]["text"].index("pág. 5"))
        self.assertEqual(visual.study_message("test").content, "test")

    async def test_no_evidence_and_provider_failure_are_distinct(self):
        with patch.object(visual, "embed", side_effect=[[[0,1]], [[1,0],[1,0]]]):
            async with visual.visual_context(self.payload) as notice:
                self.assertIn("No encontré", notice)
        with patch.object(visual, "embed", side_effect=TimeoutError):
            async with visual.visual_context(self.payload) as notice:
                self.assertIn("no está disponible", notice)

    def test_rejects_invalid_and_excess_attachments(self):
        for images in [["bad"], ["/9j/AA=="]*5]:
            with self.assertRaises(ValidationError):
                StudyPlanTurnRequest.model_validate({**self.payload.model_dump(), "chat_images": images})
