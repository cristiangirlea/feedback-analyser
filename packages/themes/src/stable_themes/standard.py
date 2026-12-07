"""The standard engine: an adapter for BERTopic, installed as the `bertopic` extra."""

from collections import Counter
from importlib import import_module
from typing import Any

from ._checks import MAX_SEED, whole
from ._numeric import single_thread
from .engine import EngineRequest, EngineResult
from .errors import MissingExtraError

EXTRA = "bertopic"
# The library's label for a document it puts in no topic.
_OUTLIER = -1


def _load() -> tuple[Any, Any, Any]:
    try:
        return import_module("bertopic"), import_module("umap"), import_module("hdbscan")
    except ImportError as err:
        raise MissingExtraError(EXTRA) from err


def _bare(model: Any) -> Any:
    # With no backend there is no saved model name, so a save or merge has nothing to load.
    model.embedding_model = None
    return model


class BertopicEngine:
    """Groups items with BERTopic on the caller's vectors.

    The engine builds and holds its own model and takes none from outside. The library is
    given no embedding model and never computes a vector. The first call fits a model; each
    later call fits a second model on the new items and merges it into the one held, so the
    held model keeps its topics and gains new ones. The groups of a call always come from
    the model fitted on that call's items. No document is ever transformed.
    """

    def __init__(
        self,
        *,
        seed: int = 0,
        min_topic_size: int = 10,
        neighbours: int = 15,
        components: int = 5,
    ) -> None:
        self._seed = whole(seed, "the seed", minimum=0, maximum=MAX_SEED)
        self._min_topic_size = whole(min_topic_size, "the minimum topic size", minimum=2)
        self._neighbours = whole(neighbours, "the number of neighbours", minimum=2)
        self._components = whole(components, "the number of components", minimum=1)
        self._bertopic, self._umap, self._hdbscan = _load()
        self._model: Any | None = None

    @property
    def model(self) -> Any | None:
        """The library's model this engine holds, or None before the first fit. Read only."""
        return self._model

    @property
    def min_items(self) -> int:
        """Fewer items than this are all left out: the reduction step cannot run on them."""
        return max(2 * self._min_topic_size, self._neighbours + 1, self._components + 3)

    def group(self, request: EngineRequest) -> EngineResult:
        if len(request.ids) < self.min_items:
            return EngineResult((), request.ids)
        with single_thread():
            labels = self._fit(request)
        return _apply_constraints(request, labels)

    def _new_model(self) -> Any:
        # A fixed seed and one worker everywhere, so no step depends on thread timing.
        reducer = self._umap.UMAP(
            n_neighbors=self._neighbours,
            n_components=self._components,
            min_dist=0.0,
            metric="cosine",
            random_state=self._seed,
            n_jobs=1,
        )
        clusterer = self._hdbscan.HDBSCAN(
            min_cluster_size=self._min_topic_size,
            metric="euclidean",
            cluster_selection_method="eom",
            core_dist_n_jobs=1,
        )
        return self._bertopic.BERTopic(
            embedding_model=None,
            umap_model=reducer,
            hdbscan_model=clusterer,
            min_topic_size=self._min_topic_size,
            calculate_probabilities=False,
            verbose=False,
        )

    def _fit(self, request: EngineRequest) -> list[int]:
        # No text reaches the library: it needs documents, so it gets one made-up word each.
        documents = [f"item{number}" for number in range(len(request.ids))]
        fitted = self._new_model()
        topics, _ = fitted.fit_transform(documents, embeddings=request.vectors)
        labels = [int(topic) for topic in topics]
        if all(label == _OUTLIER for label in labels):
            return labels
        if self._model is None:
            self._model = _bare(fitted)
            return labels
        # The merge only keeps the held model current. Its mapping can fold a new topic
        # into an old outlier label, so the groups come from the model fitted just now.
        merged = self._bertopic.BERTopic.merge_models(
            [_bare(self._model), _bare(fitted)],
            min_similarity=1.0 - request.bound,
            embedding_model=None,
        )
        self._model = _bare(merged)
        return labels


def _apply_constraints(request: EngineRequest, labels: list[int]) -> EngineResult:
    """Keeps the rules by leaving items out: the library itself takes no constraints."""
    label = dict(zip(request.ids, labels, strict=True))
    for must in sorted(request.must_link, key=lambda constraint: constraint.items):
        votes = Counter(label[item] for item in must.items)
        # The largest share wins; on a tie the smallest topic number, with left out first.
        winner = min(votes, key=lambda topic: (-votes[topic], topic))
        for item in must.items:
            label[item] = winner
    block = {item: must.items for must in request.must_link for item in must.items}
    for cannot in sorted(request.cannot_link, key=lambda c: (c.rule_id, c.groups)):
        present: dict[int, dict[int, list[str]]] = {}
        for side, group in enumerate(cannot.groups):
            for item in group:
                if label[item] != _OUTLIER:
                    present.setdefault(label[item], {}).setdefault(side, []).append(item)
        for topic in sorted(present):
            by_side = present[topic]
            if len(by_side) < 2:
                continue
            # The largest side stays, the first on a tie; the others leave the group.
            stays = min(by_side, key=lambda side: (-len(by_side[side]), side))
            for side in sorted(by_side):
                if side == stays:
                    continue
                for item in by_side[side]:
                    for tied in block.get(item, (item,)):
                        label[tied] = _OUTLIER
    groups: dict[int, list[str]] = {}
    left_out: list[str] = []
    for item in request.ids:
        if label[item] == _OUTLIER:
            left_out.append(item)
        else:
            groups.setdefault(label[item], []).append(item)
    return EngineResult(tuple(sorted(tuple(group) for group in groups.values())), tuple(left_out))
