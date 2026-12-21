from __future__ import annotations

from pathlib import Path
import sys
from typing import Any

from langgraph.checkpoint.memory import MemorySaver
from langgraph.graph import END, START, StateGraph

_AGENTS_ROOT = str(Path(__file__).resolve().parents[3])
if _AGENTS_ROOT not in sys.path:
    sys.path.insert(0, _AGENTS_ROOT)

from app.domain.study_plan import StudyPlanGraphState
from app.graphs.study_plan.nodes import (
    answer_conversation,
    classify_turn,
    generate_book_overview,
    generate_erca_plan,
    request_scope_chunks,
    revise_erca_plan,
    route_after_classify,
    route_entry,
    summarize_slice,
)


def build_study_plan_graph(checkpointer: Any | None = None):
    builder = StateGraph(StudyPlanGraphState)

    builder.add_node("generate_book_overview", generate_book_overview)
    builder.add_node("classify_turn", classify_turn)
    builder.add_node("request_scope_chunks", request_scope_chunks)
    builder.add_node("summarize_slice", summarize_slice)
    builder.add_node("generate_erca_plan", generate_erca_plan)
    builder.add_node("revise_erca_plan", revise_erca_plan)
    builder.add_node("answer_conversation", answer_conversation)

    builder.add_conditional_edges(
        START,
        route_entry,
        {
            "generate_book_overview": "generate_book_overview",
            "summarize_slice": "summarize_slice",
            "classify_turn": "classify_turn",
        },
    )
    builder.add_conditional_edges(
        "classify_turn",
        route_after_classify,
        {
            "request_scope_chunks": "request_scope_chunks",
            "summarize_slice": "summarize_slice",
            "generate_erca_plan": "generate_erca_plan",
            "revise_erca_plan": "revise_erca_plan",
            "answer_conversation": "answer_conversation",
        },
    )

    builder.add_edge("generate_book_overview", END)
    builder.add_edge("request_scope_chunks", END)
    builder.add_edge("summarize_slice", END)
    builder.add_edge("generate_erca_plan", END)
    builder.add_edge("revise_erca_plan", END)
    builder.add_edge("answer_conversation", END)

    return builder.compile(checkpointer=checkpointer)


# Exportado sin checkpointer fijo para LangGraph Studio (`langgraph.json`)
graph = build_study_plan_graph()

# Runtime HTTP con estado por hilo (`thread_id`)
thread_checkpointer = MemorySaver()
runtime_graph = build_study_plan_graph(checkpointer=thread_checkpointer)
