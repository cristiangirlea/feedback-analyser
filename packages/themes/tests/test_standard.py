"""The standard engine: the typed error without the extra, and the adapter with it."""

import os
import subprocess
import sys
from importlib import import_module
from types import SimpleNamespace
from typing import Any

import pytest

from stable_themes import (
    BertopicEngine,
    CannotLinkConstraint,
    EngineRequest,
    InputError,
    Items,
    MissingExtraError,
    MustLink,
    MustLinkConstraint,
    Settings,
    State,
    ThemesError,
    add_rule,
    run,
)
from synthetic import AXIS, cluster, gather, join, spot

SETTINGS = Settings(bound=0.15)


def test_the_standard_engine_without_the_extra_says_which_extra(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    # A None entry makes the import fail, as it does when the extra is not installed.
    monkeypatch.setitem(sys.modules, "bertopic", None)
    with pytest.raises(MissingExtraError) as caught:
        BertopicEngine()
    assert caught.value.extra == "bertopic"
    assert "stable-themes[bertopic]" in str(caught.value)
    assert isinstance(caught.value, ThemesError)
    assert isinstance(caught.value, ImportError)


def test_importing_the_package_loads_nothing_of_the_extra() -> None:
    code = (
        "import sys, stable_themes\n"
        "heavy = {'bertopic', 'torch', 'umap', 'hdbscan', 'sentence_transformers'}\n"
        "sys.exit(1 if heavy & set(sys.modules) else 0)\n"
    )
    assert subprocess.run([sys.executable, "-c", code], check=False).returncode == 0


def test_the_standard_engine_takes_no_model_and_checks_its_settings(
    monkeypatch: pytest.MonkeyPatch,
) -> None:
    monkeypatch.setitem(sys.modules, "bertopic", None)
    wrong: Any = {"model": object()}
    with pytest.raises(TypeError):
        BertopicEngine(**wrong)
    for wrong in ({"seed": 1.0}, {"min_topic_size": True}, {"neighbours": 1}, {"components": 0}):
        with pytest.raises(InputError):
            BertopicEngine(**wrong)


@pytest.fixture(scope="module")
def library() -> Any:
    if os.environ.get("THEMES_REQUIRE_EXTRA") == "1":
        return import_module("bertopic")
    return pytest.importorskip("bertopic")


class Watch:
    """Records how the adapter drives the library."""

    def __init__(self) -> None:
        self.fits: list[dict[str, Any]] = []
        self.merges: list[list[Any]] = []
        self.backends_at_merge: list[list[Any]] = []


@pytest.fixture
def watch(library: Any, monkeypatch: pytest.MonkeyPatch) -> Watch:
    seen = Watch()
    topic_model = library.BERTopic
    fit = topic_model.fit_transform
    merge = topic_model.merge_models

    def fit_transform(self: Any, documents: Any, *args: Any, **kwargs: Any) -> Any:
        seen.fits.append(
            {
                "documents": list(documents),
                "embeddings": kwargs.get("embeddings"),
                "positional": args,
                "embedding_model": self.embedding_model,
            }
        )
        return fit(self, documents, *args, **kwargs)

    def merge_models(models: Any, **kwargs: Any) -> Any:
        seen.merges.append(list(models))
        seen.backends_at_merge.append([model.embedding_model for model in models])
        return merge(models, **kwargs)

    def forbidden(*args: Any, **kwargs: Any) -> Any:
        raise AssertionError("the adapter must never cause this call")

    monkeypatch.setattr(topic_model, "fit_transform", fit_transform)
    monkeypatch.setattr(topic_model, "merge_models", staticmethod(merge_models))
    # An assigned document keeps its theme, so nothing is ever assigned a second time.
    monkeypatch.setattr(topic_model, "transform", forbidden)
    monkeypatch.setattr(topic_model, "partial_fit", forbidden)
    # Any attempt to construct or choose an embedding model fails the test.
    monkeypatch.setattr(import_module("bertopic._bertopic"), "select_backend", forbidden)
    monkeypatch.setattr(import_module("bertopic.backend._utils"), "select_backend", forbidden)
    transformers = import_module("sentence_transformers")
    monkeypatch.setattr(transformers.SentenceTransformer, "__init__", forbidden)
    monkeypatch.setattr(transformers, "SentenceTransformer", forbidden)
    return seen


def first_batch() -> Items:
    return gather(
        cluster("a", AXIS[0], 60, seed=1, spread=0.03),
        cluster("b", AXIS[1], 60, seed=2, spread=0.03),
        cluster("c", AXIS[2], 60, seed=3, spread=0.03),
    )


def second_batch() -> Items:
    return gather(
        cluster("a2", AXIS[0], 40, seed=4, spread=0.03),
        cluster("b2", AXIS[1], 40, seed=5, spread=0.03),
        cluster("d2", AXIS[3], 60, seed=6, spread=0.03),
    )


def later_batch() -> Items:
    return gather(
        cluster("a2", AXIS[0], 40, seed=4, spread=0.03),
        cluster("d2", AXIS[3], 60, seed=6, spread=0.03),
        cluster("e2", AXIS[4], 60, seed=7, spread=0.03),
    )


def ask(items: Items, **constraints: Any) -> EngineRequest:
    return EngineRequest(items.ids, items.vectors, None, SETTINGS.bound, **constraints)


def topic_ids(model: Any) -> set[int]:
    return {int(topic) for topic in model.get_topic_info()["Topic"]} - {-1}


def letters(groups: tuple[tuple[str, ...], ...]) -> list[set[str]]:
    return [{item[0] for item in group} for group in groups]


@pytest.mark.bertopic
def test_the_callers_vectors_are_always_passed_and_no_model_is_given(watch: Watch) -> None:
    engine = BertopicEngine()
    first, second = first_batch(), second_batch()
    engine.group(ask(first))
    engine.group(ask(second))
    assert len(watch.fits) == 2
    for fit, items in zip(watch.fits, (first, second), strict=True):
        assert fit["embeddings"] is items.vectors or (fit["embeddings"] == items.vectors).all()
        assert fit["positional"] == ()
        assert fit["embedding_model"] is None
        # No text of the caller reaches the library either.
        assert fit["documents"] == [f"item{number}" for number in range(len(items))]


@pytest.mark.bertopic
def test_nothing_can_load_an_embedding_model_during_a_fit_or_a_merge(watch: Watch) -> None:
    engine = BertopicEngine()
    engine.group(ask(first_batch()))
    held = engine.model
    assert held is not None
    assert held.embedding_model is None
    # A backend with a saved model name is what a save would write and a merge would load.
    held.embedding_model = SimpleNamespace(_hf_model="made-up/name")
    engine.group(ask(second_batch()))
    # Every model went into the merge with no backend, and the merged model has none.
    assert watch.backends_at_merge == [[None, None]]
    assert engine.model is not None
    assert engine.model.embedding_model is None
    assert len(topic_ids(engine.model)) == 4


@pytest.mark.bertopic
def test_the_engine_holds_its_own_model_and_takes_none(watch: Watch) -> None:
    engine = BertopicEngine()
    assert engine.model is None
    wrong: Any = {"model": object()}
    with pytest.raises(TypeError):
        BertopicEngine(**wrong)
    with pytest.raises(AttributeError):
        engine.model = object()  # type: ignore[misc]


@pytest.mark.bertopic
def test_every_component_runs_on_one_worker(watch: Watch) -> None:
    model = BertopicEngine()._new_model()
    assert model.umap_model.n_jobs == 1
    assert model.umap_model.random_state == 0
    assert model.hdbscan_model.core_dist_n_jobs == 1


@pytest.mark.bertopic
def test_later_data_is_a_second_model_merged_into_the_first(watch: Watch) -> None:
    engine = BertopicEngine()
    found = engine.group(ask(first_batch()))
    assert sorted(letters(found.groups), key=sorted) == [{"a"}, {"b"}, {"c"}]
    held = engine.model
    before = topic_ids(held)
    assert len(before) == 3
    assert watch.merges == []
    later = engine.group(ask(second_batch()))
    # One merge, of the model held and a second model fitted on the new items alone.
    assert len(watch.merges) == 1
    assert watch.merges[0][0] is held
    assert len(watch.merges[0]) == 2
    assert len(watch.fits[1]["documents"]) == len(second_batch())
    # The old topics keep their numbers and the cluster never seen is a new one.
    after = topic_ids(engine.model)
    assert before < after
    assert len(after) == 4
    assert sorted(letters(later.groups), key=sorted) == [{"a"}, {"b"}, {"d"}]


@pytest.mark.bertopic
def test_a_topic_the_merge_folds_into_an_old_outlier_label_is_still_a_group(
    library: Any, watch: Watch, monkeypatch: pytest.MonkeyPatch
) -> None:
    merge = library.BERTopic.merge_models

    def folding(models: Any, **kwargs: Any) -> Any:
        merged = merge(models, **kwargs)
        # As when the old model's outlier centre is the nearest: every new document is
        # mapped to the label for no topic.
        merged.topics_ = [-1] * len(merged.topics_)
        return merged

    monkeypatch.setattr(library.BERTopic, "merge_models", staticmethod(folding))
    engine = BertopicEngine()
    engine.group(ask(first_batch()))
    later = engine.group(ask(second_batch()))
    assert sorted(letters(later.groups), key=sorted) == [{"a"}, {"b"}, {"d"}]
    assert later.left_out == ()


@pytest.mark.bertopic
def test_assigned_documents_are_never_transformed_again(watch: Watch) -> None:
    engine = BertopicEngine()
    one = run(State(), first_batch(), engine, SETTINGS)
    assert len(one.new_themes) == 3
    two = run(one.state, later_batch(), engine, SETTINGS)
    # The layer placed the items like an old theme itself; only the two new clusters were fitted.
    assert len(watch.fits[1]["documents"]) == 120
    for item, theme in one.state.assignments.items():
        assert two.state.assignments[item] == theme
    assert {theme.id for theme in one.state.themes} < {theme.id for theme in two.state.themes}
    assert len(two.new_themes) == 2
    assert two.state.assignments["a2-000"] == one.state.assignments["a-000"]
    assert two.state.assignments["d2-000"] != two.state.assignments["e2-000"]


@pytest.mark.bertopic
def test_a_repeat_run_gives_the_same_serialised_output(watch: Watch) -> None:
    outputs = []
    for _ in range(2):
        engine = BertopicEngine()
        one = run(State(), first_batch(), engine, SETTINGS)
        two = run(one.state, later_batch(), engine, SETTINGS)
        outputs.append(one.to_json() + "\n" + two.to_json())
    assert outputs[0] == outputs[1]


@pytest.mark.bertopic
def test_the_adapter_keeps_the_rules_by_leaving_items_out(watch: Watch) -> None:
    items = first_batch()
    must = (MustLinkConstraint(("tie",), ("a-000", "b-000")),)
    cannot = (CannotLinkConstraint("apart", (("c-000",), ("c-001", "c-002"))),)
    result = BertopicEngine().group(ask(items, must_link=must, cannot_link=cannot))
    where = {item: number for number, group in enumerate(result.groups) for item in group}
    # Both are in a topic, and in the same one: two items both left out would not do.
    assert "a-000" in where
    assert "b-000" in where
    assert where["a-000"] == where["b-000"]
    assert "c-000" in result.left_out
    assert where["c-001"] == where["c-002"]
    assert sorted([*where, *result.left_out]) == list(items.ids)


@pytest.mark.bertopic
def test_too_few_items_are_all_left_out(watch: Watch) -> None:
    engine = BertopicEngine()
    few = gather(cluster("a", AXIS[0], 5, seed=1))
    assert engine.group(ask(few)).left_out == few.ids
    assert watch.fits == []


@pytest.mark.bertopic
def test_linked_items_below_the_minimum_stay_together_unassigned(watch: Watch) -> None:
    state = add_rule(State(), MustLink("together", ("x", "y")))
    items = join(spot("x", AXIS[9]), spot("y", AXIS[10]))
    result = run(state, items, BertopicEngine(), SETTINGS)
    # Both are left out: the link holds, with its two items in the same place.
    assert result.assigned == ()
    assert result.unassigned == ("x", "y")
    assert watch.fits == []
