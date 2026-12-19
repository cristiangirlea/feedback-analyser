"""The Ragas side of the baseline; imported only when the extra is installed."""

from __future__ import annotations

import asyncio
import math
import warnings
from collections.abc import Callable, Sequence
from concurrent.futures import ThreadPoolExecutor
from typing import Any

from .baseline import ANSWER_CORRECTNESS_WEIGHTS, Sample, Scores
from .judge import MissingAnswer

with warnings.catch_warnings():
    # Its dependencies warn on import about their own deprecations.
    warnings.simplefilter("ignore")
    from langchain_core.callbacks import CallbackManager
    from langchain_core.exceptions import OutputParserException
    from langchain_core.outputs import Generation, LLMResult
    from langchain_core.prompt_values import StringPromptValue as PromptValue
    from ragas.callbacks import ChainType, new_group
    from ragas.dataset_schema import SingleTurnSample
    from ragas.exceptions import RagasOutputParserException
    from ragas.llms.base import BaseRagasLLM
    from ragas.metrics._answer_correctness import AnswerCorrectness, CorrectnessClassifier
    from ragas.metrics._faithfulness import (
        Faithfulness,
        NLIStatementPrompt,
        StatementGeneratorPrompt,
    )
    from ragas.prompt.pydantic_prompt import (
        FixOutputFormat,
        OutputStringAndPrompt,
        RagasOutputParser,
    )
    from ragas.prompt.utils import extract_json
    from ragas.run_config import RunConfig


class _Untracked:
    """Ragas' generation step for a text model, without the usage event it builds at the end.

    The adapter's prompts are its own instances of this, so a call reads and changes no
    analytics setting, cache or file of Ragas, and a host's own Ragas use is left alone.
    """

    output_model: Any

    async def generate_multiple(
        self,
        llm: Any,
        data: Any,
        n: int = 1,
        temperature: float | None = None,
        stop: list[str] | None = None,
        callbacks: Any = None,
        retries_left: int = 3,
    ) -> list[Any]:
        prompt: Any = self
        processed = prompt.process_input(data)
        group, group_callbacks = new_group(
            name=prompt.name,
            inputs={"data": processed},
            callbacks=callbacks or [],
            metadata={"type": ChainType.RAGAS_PROMPT},
        )
        value = PromptValue(text=prompt.to_string(processed))
        response = await llm.generate(
            value, n=n, temperature=temperature, stop=stop, callbacks=group_callbacks
        )
        parser = _Parser(pydantic_object=self.output_model)
        outputs = []
        for generation in response.generations[0][:n]:
            try:
                answer = await parser.parse_output_string(
                    generation.text, value, llm, group_callbacks, retries_left
                )
            except RagasOutputParserException as err:
                group.on_chain_error(error=err)
                raise
            outputs.append(prompt.process_output(answer, data))
        if not outputs:
            raise ValueError(f"the judge model returned no answer when {n} were asked")
        group.on_chain_end({"output": outputs})
        return outputs


def _untracked(base: type) -> Any:
    # The same class name, so the prompt keeps the name Ragas gives it.
    return type(base.__name__, (_Untracked, base), {})


_FixFormat = _untracked(FixOutputFormat)


class _Parser(RagasOutputParser[Any]):
    """Ragas' output parser, asking for a fixed format through an untracked prompt."""

    async def parse_output_string(
        self,
        output_string: str,
        prompt_value: Any,
        llm: Any,
        callbacks: Any,
        retries_left: int = 1,
    ) -> Any:
        try:
            return self.parse(extract_json(output_string))
        except OutputParserException:
            if retries_left == 0:
                refused: Any = RagasOutputParserException
                raise refused() from None
        group, group_callbacks = new_group(
            name="fix_output_format",
            inputs={"output_string": output_string},
            callbacks=callbacks or [],
        )
        fixed = await _FixFormat().generate(
            llm=llm,
            data=OutputStringAndPrompt(
                output_string=output_string, prompt_value=prompt_value.to_string()
            ),
            callbacks=group_callbacks,
            retries_left=retries_left - 1,
        )
        group.on_chain_end({"fixed_output_string": fixed})
        return self.parse(fixed.text)


_Statements = _untracked(StatementGeneratorPrompt)
_Verdicts = _untracked(NLIStatementPrompt)
_Classifier = _untracked(CorrectnessClassifier)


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
        metric = Faithfulness(
            llm=model, statement_generator_prompt=_Statements(), nli_statements_prompt=_Verdicts()
        )
    elif measure == "answer_correctness":
        metric = _Correctness(
            llm=model,
            weights=list(ANSWER_CORRECTNESS_WEIGHTS),
            statement_generator_prompt=_Statements(),
            correctness_prompt=_Classifier(),
        )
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
