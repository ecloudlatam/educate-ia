from __future__ import annotations

from pathlib import Path
import sys
from typing import Any

from langgraph.graph import END, START, StateGraph

_AGENTS_ROOT = str(Path(__file__).resolve().parents[3])
if _AGENTS_ROOT not in sys.path:
    sys.path.insert(0, _AGENTS_ROOT)

from app.domain.questions import NODE_NAMES, QuestionGraphState
from app.infrastructure.checkpointer import get_checkpointer, register_checkpointer_listener
from app.graphs.questions.nodes.compiler import (
    compile_material,
    join_questions,
    node_scenario,
)
from app.graphs.questions.nodes.evaluator import (
    evaluate_quality,
    refine_questions,
    route_after_evaluation,
)
from app.graphs.questions.nodes.planner import index_slice, plan_exam, route_question_nodes
from app.graphs.questions.nodes.text import (
    node_fill_blank,
    node_matching,
    node_multiple_choice,
    node_open_ended,
    node_sequence,
    node_true_false,
)
from app.graphs.questions.nodes.visual import node_image_choice


def build_question_graph(checkpointer: Any | None = None):
    builder = StateGraph(QuestionGraphState)

    builder.add_node("index_slice", index_slice)
    builder.add_node("plan_exam", plan_exam)
    builder.add_node("node_multiple_choice", node_multiple_choice)
    builder.add_node("node_open_ended", node_open_ended)
    builder.add_node("node_true_false", node_true_false)
    builder.add_node("node_fill_blank", node_fill_blank)
    builder.add_node("node_matching", node_matching)
    builder.add_node("node_sequence", node_sequence)
    builder.add_node("node_image_choice", node_image_choice)
    builder.add_node("join_questions", join_questions)
    builder.add_node("evaluate_quality", evaluate_quality)
    builder.add_node("refine_questions", refine_questions)
    builder.add_node("node_scenario", node_scenario)
    builder.add_node("compile_material", compile_material)

    builder.add_edge(START, "index_slice")
    builder.add_edge("index_slice", "plan_exam")
    builder.add_conditional_edges(
        "plan_exam",
        route_question_nodes,
        {node_id: node_id for node_id in NODE_NAMES.values()},
    )

    for node_id in NODE_NAMES.values():
        builder.add_edge(node_id, "join_questions")

    builder.add_edge("join_questions", "evaluate_quality")
    builder.add_conditional_edges(
        "evaluate_quality",
        route_after_evaluation,
        {
            "refine_questions": "refine_questions",
            "node_scenario": "node_scenario",
            "compile_material": "compile_material",
        },
    )
    builder.add_edge("refine_questions", "evaluate_quality")
    builder.add_edge("node_scenario", "compile_material")
    builder.add_edge("compile_material", END)

    return builder.compile(checkpointer=checkpointer)


# Grafo sin checkpointer fijo para LangGraph Studio (`langgraph.json`)
graph = build_question_graph()

# Grafo runtime con checkpointer persistente (AsyncPostgresSaver en prod / MemorySaver en tests)
runtime_graph = build_question_graph(checkpointer=get_checkpointer())


def _rebind_runtime_graph(checkpointer: Any) -> None:
    global runtime_graph
    runtime_graph = build_question_graph(checkpointer=checkpointer)


def get_runtime_graph():
    return runtime_graph


register_checkpointer_listener(_rebind_runtime_graph)
