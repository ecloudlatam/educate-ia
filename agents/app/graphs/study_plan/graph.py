from __future__ import annotations

from pathlib import Path
import sys
from typing import Any

from langgraph.graph import END, START, StateGraph

_AGENTS_ROOT = str(Path(__file__).resolve().parents[3])
if _AGENTS_ROOT not in sys.path:
    sys.path.insert(0, _AGENTS_ROOT)

from app.domain.study_plan import StudyPlanGraphState
from app.infrastructure.checkpointer import get_checkpointer, register_checkpointer_listener
from app.graphs.study_plan.nodes import (
    answer_conversation,
    reviewed_answer,
    classify_turn,
    generate_book_overview,
    generate_document,
    generate_erca_plan,
    request_scope_chunks,
    revise_erca_plan,
    route_after_classify,
    route_entry,
    safety_confidence_gate,
    summarize_slice,
)


def build_study_plan_graph(checkpointer: Any | None = None):
    builder = StateGraph(StudyPlanGraphState)

    builder.add_node("generate_book_overview", generate_book_overview)
    builder.add_node("classify_turn", classify_turn)
    builder.add_node("safety_confidence_gate", safety_confidence_gate)
    builder.add_node("request_scope_chunks", request_scope_chunks)
    builder.add_node("summarize_slice", summarize_slice)
    builder.add_node("generate_erca_plan", generate_erca_plan)
    builder.add_node("revise_erca_plan", revise_erca_plan)
    builder.add_node("generate_document", generate_document)
    builder.add_node("reviewed_answer", reviewed_answer)
    builder.add_edge("reviewed_answer", END)
    builder.add_node("answer_conversation", answer_conversation)

    builder.add_conditional_edges(
        START,
        route_entry,
        {
            "generate_book_overview": "generate_book_overview",
            "summarize_slice": "summarize_slice",
            "classify_turn": "classify_turn",
            "reviewed_answer": "reviewed_answer",
            "answer_conversation": "answer_conversation",
        },
    )
    builder.add_edge("classify_turn", "safety_confidence_gate")
    builder.add_conditional_edges(
        "safety_confidence_gate",
        route_after_classify,
        {
            "request_scope_chunks": "request_scope_chunks",
            "summarize_slice": "summarize_slice",
            "generate_erca_plan": "generate_erca_plan",
            "revise_erca_plan": "revise_erca_plan",
            "generate_document": "generate_document",
            "answer_conversation": "answer_conversation",
        },
    )

    builder.add_edge("generate_book_overview", END)
    builder.add_edge("request_scope_chunks", END)
    builder.add_edge("summarize_slice", "generate_erca_plan")
    builder.add_edge("generate_erca_plan", END)
    builder.add_edge("revise_erca_plan", END)
    builder.add_edge("generate_document", END)
    builder.add_edge("answer_conversation", END)

    return builder.compile(checkpointer=checkpointer)


# Exportado sin checkpointer fijo para LangGraph Studio (`langgraph.json`)
graph = build_study_plan_graph()

# Runtime HTTP con checkpointer persistente (AsyncPostgresSaver en prod / MemorySaver en tests)
runtime_graph = build_study_plan_graph(checkpointer=get_checkpointer())


def _rebind_runtime_graph(checkpointer: Any) -> None:
    global runtime_graph
    runtime_graph = build_study_plan_graph(checkpointer=checkpointer)


def get_runtime_graph():
    return runtime_graph


register_checkpointer_listener(_rebind_runtime_graph)
