from collections.abc import AsyncIterator
from contextlib import asynccontextmanager

from fastapi import FastAPI

from app.api.oral import router as oral_router
from app.api.questions import router as questions_router
from app.api.study_plan import router as study_plan_router
from app.infrastructure.checkpointer import lifespan_checkpointer
from app.infrastructure.question_bus import question_listener


@asynccontextmanager
async def lifespan(_app: FastAPI) -> AsyncIterator[None]:
    async with lifespan_checkpointer(), question_listener():
        yield


def create_app() -> FastAPI:
    application = FastAPI(docs_url=None, redoc_url=None, lifespan=lifespan)
    application.include_router(oral_router)
    application.include_router(questions_router)
    application.include_router(study_plan_router)
    return application


app = create_app()
