"""The Ragas side of the baseline; imported only when the extra is installed."""

from __future__ import annotations

import asyncio
import contextlib
import math
import os
import warnings
from collections.abc import Callable, Iterator, Sequence
from concurrent.futures import ThreadPoolExecutor
from typing import Any

from .baseline import ANSWER_CORRECTNESS_WEIGHTS, Sample, Scores
from .judge import MissingAnswer

with warnings.catch_warnings():
    # Its dependencies warn on import about their own deprecations.
    warnings.simplefilter("ignore")
    import ragas._analytics as _analytics
    from langchain_core.callbacks import CallbackManager
    from langchain_core.exceptions import OutputParserException
    from langchain_core.outputs import Generation, LLMResult
    from ragas.dataset_schema import SingleTurnSample
    from ragas.exceptions import RagasOutputParserException
    from ragas.llms.base import BaseRagasLLM
    from ragas.metrics._answer_correctness import AnswerCorrectness
    from ragas.metrics._faithfulness import Faithfulness
    from ragas.run_config import RunConfig

_DO_NOT_TRACK = "RAGAS_DO_NOT_TRACK"
# Ragas' analytics module, whose names this adapter swaps for the length of a call.
_state: Any = _analytics


def _no_user_folder(*args: object, **kwargs: object) -> str:
    raise OSError("scorefiles gives ragas no user folder")


def _never_track() -> bool:
    return True


@contextlib.contextmanager
def _quiet_ragas() -> Iterator[None]:
    """Ragas sends no usage event and writes no user id file, for this call only.

    Everything changed here is put back on the way out, also when scoring raises, so a host
    that uses Ragas elsewhere keeps its own settings.
    """
    before = os.environ.get(_DO_NOT_TRACK)
    resolver = _state.user_data_dir
    tracking = _state.do_not_track
    # The user id is cached on first use; one made here, without a folder, must not stay.
    had_user = _state.get_userid.cache_info().currsize
    os.environ[_DO_NOT_TRACK] = "true"
    _state.user_data_dir = _no_user_folder
    # The host's cached answer may say to track: Ragas reads this name on every event.
    _state.do_not_track = _never_track
    try:
        yield
    finally:
        _state.do_not_track = tracking
        _state.user_data_dir = resolver
        if not had_user:
            _state.get_userid.cache_clear()
        if before is None:
            os.environ.pop(_DO_NOT_TRACK, None)
        else:
            os.environ[_DO_NOT_TRACK] = before


# One attempt per call: a retry would ask the cache, or the judge, the same thing again.
_RUN = RunConfig(max_retries=1)


class JudgeModel(BaseRagasLLM):
    """The caller's judge as Ragas' text-generation model, every call through the cache."""

    def __init__(self, ask: Callable[[str], str]) -> None:
        super().__init__(run_config=_RUN)
        self._ask = ask

    def _result(self, prompt: Any, n: int) -> LLMResult:
        text = self._ask(prompt.to_string())
        # The same prompt has one cached answer, so n answers are n copies of it.
        return LLMResult(generations=[[Generation(text=text) for _ in range(max(n, 1))]])

    def generate_text(
        self,
        prompt: Any,
        n: int = 1,
        temperature: float = 0.01,
        stop: list[str] | None = None,
        callbacks: Any = None,
    ) -> LLMResult:
        return self._result(prompt, n)

    async def agenerate_text(
        self,
        prompt: Any,
        n: int = 1,
        temperature: float | None = 0.01,
        stop: list[str] | None = None,
        callbacks: Any = None,
    ) -> LLMResult:
        return self._result(prompt, n)

    def is_finished(self, response: LLMResult) -> bool:
        return True


class _NoStatements(Exception):
    """Ragas found no statement in an answer or a reference."""


class _Correctness(AnswerCorrectness):
    """Ragas' answer correctness, refusing to score a side with no statement.

    With no statement on either side Ragas would score 1.0, and with none in the answer it
    would compare nothing; neither is a measurement.
    """

    async def _create_simplified_statements(self, question: str, text: str, callbacks: Any) -> Any:
        found = await super()._create_simplified_statements(question, text, callbacks)
        if not found.statements:
            raise _NoStatements
        return found


def _metric(measure: str, model: JudgeModel) -> Any:
    metric: Any
    if measure == "faithfulness":
        metric = Faithfulness(llm=model)
    elif measure == "answer_correctness":
        metric = _Correctness(llm=model, weights=list(ANSWER_CORRECTNESS_WEIGHTS))
    else:
        raise ValueError(f"the baseline has no measure {measure!r}")
    metric.init(_RUN)
    return metric


def _no_handlers() -> CallbackManager:
    # Built by hand: an empty list would make LangChain add the tracers the host configured.
    return CallbackManager(handlers=[])


def _run(step: Callable[[Any, Any], Any], row: Any) -> Any:
    """Run one scoring step to its end, also when the caller is inside an event loop."""
    try:
        asyncio.get_running_loop()
    except RuntimeError:
        return asyncio.run(step(row, _no_handlers()))
    # asyncio.run refuses to start inside a running loop, so the step gets a thread of its own.
    with ThreadPoolExecutor(max_workers=1) as worker:
        return worker.submit(lambda: asyncio.run(step(row, _no_handlers()))).result()


def score(measure: str, samples: Sequence[Sample], ask: Callable[[str], str]) -> Scores:
    with _quiet_ragas():
        return _score(measure, samples, ask)


def _score(measure: str, samples: Sequence[Sample], ask: Callable[[str], str]) -> Scores:
    metric = _metric(measure, JudgeModel(ask))
    values: list[float | None] = []
    missing = 0
    with warnings.catch_warnings():
        warnings.simplefilter("ignore")
        for sample in samples:
            row = SingleTurnSample(
                user_input=sample.question,
                response=sample.response,
                retrieved_contexts=list(sample.contexts),
                reference=sample.reference,
            )
            try:
                # The metric's own scoring step: the public one also records a usage event.
                value = _run(metric._single_turn_ascore, row)
            except MissingAnswer:
                missing += 1
                values.append(None)
                continue
            except (RagasOutputParserException, OutputParserException, _NoStatements):
                values.append(None)
                continue
            number = float(value)
            values.append(None if math.isnan(number) else number)
    return Scores(values, missing)
