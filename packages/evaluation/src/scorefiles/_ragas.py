"""The Ragas side of the baseline; imported only when the extra is installed."""

from __future__ import annotations

import asyncio
import math
import os
import warnings
from collections.abc import Callable, Sequence
from concurrent.futures import ThreadPoolExecutor
from typing import Any

from .baseline import ANSWER_CORRECTNESS_WEIGHTS, Sample, Scores
from .judge import MissingAnswer

# Ragas sends usage events unless told not to; the package opens no connection.
os.environ["RAGAS_DO_NOT_TRACK"] = "true"

with warnings.catch_warnings():
    # Its dependencies warn on import about their own deprecations.
    warnings.simplefilter("ignore")
    import ragas._analytics as _analytics
    from langchain_core.exceptions import OutputParserException
    from langchain_core.outputs import Generation, LLMResult
    from ragas.dataset_schema import SingleTurnSample
    from ragas.exceptions import RagasOutputParserException
    from ragas.llms.base import BaseRagasLLM
    from ragas.metrics._answer_correctness import AnswerCorrectness
    from ragas.metrics._faithfulness import Faithfulness
    from ragas.run_config import RunConfig


def _no_user_folder(*args: object, **kwargs: object) -> str:
    raise OSError("scorefiles gives ragas no user folder")


# Ragas would write a user id file on first use; without a folder it keeps one in memory.
_analytics.user_data_dir = _no_user_folder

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


def _metric(measure: str, model: JudgeModel) -> Any:
    metric: Any
    if measure == "faithfulness":
        metric = Faithfulness(llm=model)
    elif measure == "answer_correctness":
        metric = AnswerCorrectness(llm=model, weights=list(ANSWER_CORRECTNESS_WEIGHTS))
    else:
        raise ValueError(f"the baseline has no measure {measure!r}")
    metric.init(_RUN)
    return metric


def _run(step: Callable[[Any, list[Any]], Any], row: Any) -> Any:
    """Run one scoring step to its end, also when the caller is inside an event loop."""
    try:
        asyncio.get_running_loop()
    except RuntimeError:
        return asyncio.run(step(row, []))
    # asyncio.run refuses to start inside a running loop, so the step gets a thread of its own.
    with ThreadPoolExecutor(max_workers=1) as worker:
        return worker.submit(lambda: asyncio.run(step(row, []))).result()


def score(measure: str, samples: Sequence[Sample], ask: Callable[[str], str]) -> Scores:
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
            except (RagasOutputParserException, OutputParserException):
                values.append(None)
                continue
            number = float(value)
            values.append(None if math.isnan(number) else number)
    return Scores(values, missing)
