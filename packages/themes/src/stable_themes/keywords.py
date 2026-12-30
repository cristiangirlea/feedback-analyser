"""Keywords per theme from masked texts: a class-based TF-IDF, the same for every engine."""

import math
import re
from collections import Counter
from collections.abc import Collection, Iterable, Mapping
from dataclasses import dataclass

from ._checks import whole

# A mask label such as [NAME] stands for removed text and is never a keyword.
_MASK_LABEL = re.compile(r"\[[A-Z][A-Z0-9_]*\]")


@dataclass(frozen=True)
class Keyword:
    term: str
    weight: float


def tokenise(text: str) -> list[str]:
    """The fixed tokeniser: mask labels removed, case folded, runs of letters kept."""
    cleaned = _MASK_LABEL.sub(" ", text).casefold()
    # A term is a run of two or more letters of any script; everything else splits terms.
    letters = "".join(character if character.isalpha() else " " for character in cleaned)
    return [term for term in letters.split() if len(term) >= 2]


def class_keywords(
    texts_by_class: Mapping[str, Iterable[str]],
    *,
    top: int = 10,
    stop_words: Collection[str] = (),
    max_length: int | None = None,
) -> dict[str, tuple[Keyword, ...]]:
    """Term weights per class: term frequency in the class times log(1 + A / f).

    A is the mean number of terms per class and f the term's count over all classes.
    Terms are ordered by weight, then by the term itself, so ties are stable.
    """
    whole(top, "top", minimum=1)
    if max_length is not None:
        whole(max_length, "maximum term length", minimum=2)
    skipped = {word.casefold() for word in stop_words}
    counts: dict[str, Counter[str]] = {}
    for name in sorted(texts_by_class):
        counter: Counter[str] = Counter()
        for text in texts_by_class[name]:
            counter.update(
                term
                for term in tokenise(text)
                if term not in skipped and (max_length is None or len(term) <= max_length)
            )
        counts[name] = counter
    overall: Counter[str] = Counter()
    for counter in counts.values():
        overall.update(counter)
    total = sum(overall.values())
    result: dict[str, tuple[Keyword, ...]] = {}
    for name, counter in counts.items():
        size = sum(counter.values())
        if not size:
            result[name] = ()
            continue
        average = total / len(counts)
        weighted = [
            Keyword(term, (count / size) * math.log(1.0 + average / overall[term]))
            for term, count in counter.items()
        ]
        weighted.sort(key=lambda keyword: (-keyword.weight, keyword.term))
        result[name] = tuple(weighted[:top])
    return result


def theme_keywords(
    assignments: Mapping[str, str],
    texts: Mapping[str, str],
    *,
    top: int = 10,
    stop_words: Collection[str] = (),
    max_length: int | None = None,
) -> dict[str, tuple[Keyword, ...]]:
    """Keywords per theme from the masked texts of its members.

    `texts` maps item ids to already masked text. Items with no theme or no text are skipped.
    """
    by_theme: dict[str, list[str]] = {}
    for item in sorted(texts):
        theme = assignments.get(item)
        if theme is not None:
            by_theme.setdefault(theme, []).append(texts[item])
    return class_keywords(by_theme, top=top, stop_words=stop_words, max_length=max_length)
