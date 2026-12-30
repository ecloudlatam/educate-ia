from functools import partial

from app.core.config import get_default_gemini_model, get_langsmith_settings
from app.application import questions, study_plan
from app.application.oral import OralSessions
from app.graphs.questions.graph import get_runtime_graph as questions_graph
from app.graphs.study_plan.graph import get_runtime_graph as study_graph
from app.infrastructure import elevenlabs
from app.infrastructure.visual_search import visual_context

options = dict(default_model=get_default_gemini_model, settings=get_langsmith_settings)
oral = OralSessions(elevenlabs)
run_question_graph = partial(questions.run_question_graph, runtime=questions_graph, **options)
run_study_plan_overview = partial(study_plan.run_study_plan_overview, runtime=study_graph, **options)
run_study_plan_turn = partial(study_plan.run_study_plan_turn, visuals=visual_context, runtime=study_graph, **options)
