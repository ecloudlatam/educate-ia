from pydantic import BaseModel, Field


class Exam(BaseModel):
    key: str = Field(pattern=r"^[a-f0-9]{32}$")
    scenario: str = ""
    syllabus: str
    rubric: str
    questions: list[str]
    expected: list[str | None]
    document: str = ""
    knowledge_id: str | None = Field(default=None, pattern=r"^[\w-]+$")


class Session(BaseModel):
    branch_id: str | None = Field(default=None, pattern=r"^[\w-]+$")
    exam: Exam | None = None
