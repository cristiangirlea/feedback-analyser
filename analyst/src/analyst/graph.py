"""The worker's replaceable checkpoint runner."""

import json
import time
from typing import Any, TypedDict

import psycopg
from langchain_core.runnables import RunnableConfig
from langgraph.checkpoint.postgres import PostgresSaver
from langgraph.checkpoint.serde.jsonplus import JsonPlusSerializer
from langgraph.graph import END, START, StateGraph
from langgraph.types import Command, Interrupt, interrupt
from langsmith import tracing_context
from psycopg.rows import dict_row

from analyst.investigation import State, charge, gather, generate, initial, reserve, verify
from analyst.protocol import strict_json
from analyst.settings import InvestigationSettings, ModelServer
from analyst.tools import PASSING, ToolError, Tools

__all__ = ["PostgresSaver", "run"]

STEPS = ["figures", "plan", "gather", "draft", "verify"]


class Channel(TypedDict):
    run: State


class Json(JsonPlusSerializer):
    """Only the framework's approval interrupt has a type outside plain JSON."""

    def with_msgpack_allowlist(self, extra_allowlist: object) -> "Json":
        return self

    def dumps_typed(self, obj: Any) -> tuple[str, bytes]:
        if isinstance(obj, tuple) and len(obj) == 1 and isinstance(obj[0], Interrupt):
            return "approval", json.dumps(obj[0].id).encode()
        return "json", json.dumps(obj, allow_nan=False).encode()

    def loads_typed(self, data: tuple[str, bytes]) -> Any:
        kind, body = data
        if kind == "json":
            return strict_json(body)
        if kind == "approval":
            identity = strict_json(body)
            if isinstance(identity, str):
                return (Interrupt(value="approval", id=identity),)
        raise ValueError("Invalid checkpoint type")


def approval(state: Channel) -> Channel:
    return {"run": {**state["run"], "decision": interrupt("approval"), "next": "finish"}}


def finish(state: Channel) -> Channel:
    run_state = state["run"]
    decision = run_state["decision"]
    result = {"outcome": decision["decision"]}
    if result["outcome"] == "approved":
        result["brief"] = {**run_state["brief"], "text": decision["text"]}
    return {"run": {**run_state, "result": result}}


def route(state: Channel) -> str:
    run_state = state["run"]
    return END if "result" in run_state else str(run_state["next"])


def run(
    task: str, data: State, settings: InvestigationSettings, server: ModelServer, deadline: float
) -> State:
    if not settings.host or not settings.database:
        return {"outcome": "failed", "reason": "database_not_configured"}
    try:
        return connected(task, data, settings, server, deadline)
    except psycopg.OperationalError:
        return {"outcome": "unfinished", "reason": "database_unreachable"}


def connected(
    task: str, data: State, settings: InvestigationSettings, server: ModelServer, deadline: float
) -> State:
    with (
        tracing_context(enabled=False),
        psycopg.connect(
            host=settings.host,
            dbname=settings.database,
            user=settings.user,
            password=settings.password,
            connect_timeout=3,
            autocommit=True,
            row_factory=dict_row,
            options="-c search_path=public_checkpoints -c statement_timeout=5000",
        ) as conn,
    ):
        lock = conn.execute("select pg_try_advisory_lock(%s) as held", (data["run_id"],)).fetchone()
        if not lock or not lock["held"]:
            return {"outcome": "busy"}
        saver = PostgresSaver(conn, serde=Json(pickle_fallback=False, allowed_msgpack_modules=None))
        tools = Tools(settings.tools, data.get("token", ""), deadline)
        return drive(task, data, tools, server, deadline, saver=saver)


def drive(
    task: str,
    data: State,
    tools: Tools,
    server: ModelServer,
    deadline: float,
    *,
    saver: PostgresSaver,
) -> State:
    ready = False
    pause = ""

    def step(state: Channel) -> Channel:
        run_state = state["run"]
        nonlocal ready, pause
        try:
            # Commit the debit first. A replacement worker reserves again before repeating a call.
            if not ready:
                reserve(run_state, server.model)
                ready = True
                return state
            ready = False
            if run_state["next"] in ("figures", "gather"):
                gather(run_state, tools)
            elif run_state["next"] in ("plan", "draft"):
                generate(run_state, server, deadline, tools)
            else:
                verify(run_state)
                if run_state["next"] == "approval":
                    charge(run_state, "steps", 2)
        except ToolError as error:
            reason = str(error)
            if reason == "unfinished" or reason in PASSING:
                pause = reason
            else:
                run_state["result"] = {
                    "outcome": "stopped" if reason == "tool_calls" else "failed",
                    "reason": reason,
                }
        except (ValueError, KeyError, TypeError, AttributeError, RecursionError):
            run_state["result"] = {"outcome": "failed", "reason": "invalid_answer"}
        return state

    builder = StateGraph(Channel)
    for name in STEPS:
        builder.add_node(name, step)
        builder.add_conditional_edges(name, route)
    builder.add_edge(START, "figures")
    builder.add_node("approval", approval)
    builder.add_edge("approval", "finish")
    builder.add_node("finish", finish)
    builder.add_edge("finish", END)
    graph = builder.compile(checkpointer=saver, interrupt_after=STEPS)
    config: RunnableConfig = {"configurable": {"thread_id": str(data["run_id"])}}
    snapshot = graph.get_state(config)
    command: Any = None
    if task == "agent.resume":
        if snapshot.interrupts:
            command = Command(resume=data)
        elif not snapshot.values or snapshot.values["run"].get("decision") != data:
            return {"outcome": "failed", "reason": "not_paused"}
    elif not snapshot.values and not snapshot.next:
        command = {"run": initial(data)}
    elif snapshot.values and (
        snapshot.values["run"]["theme_id"] != data["theme_id"]
        or snapshot.values["run"]["alert_week"] != data["alert_week"]
    ):
        return {"outcome": "failed", "reason": "wrong_run"}
    while True:
        if snapshot.values and "result" in snapshot.values["run"]:
            return dict(snapshot.values["run"]["result"])
        if snapshot.interrupts and command is None:
            return {"outcome": "awaiting_approval", "brief": snapshot.values["run"]["brief"]}
        if pause in PASSING:
            return {"outcome": "unfinished", "reason": pause}
        if pause or time.monotonic() >= deadline - 3:
            return {"outcome": "unfinished"}
        graph.invoke(command, config, durability="sync")
        command = None
        snapshot = graph.get_state(config)
