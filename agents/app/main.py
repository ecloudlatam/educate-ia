from fastapi import FastAPI

from app.api.oral import router as oral_router
from app.api.questions import router as questions_router
from app.api.study_plan import router as study_plan_router


def create_app() -> FastAPI:
    application = FastAPI(docs_url=None, redoc_url=None)
    application.include_router(oral_router)
    application.include_router(questions_router)
    application.include_router(study_plan_router)
    return application


app = create_app()
