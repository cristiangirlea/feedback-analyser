from __future__ import annotations

from pathlib import Path

import pytest
from sklearn.metrics import f1_score

from scorefiles import InputError, classification_scores, run_design
from support import design, figures, labelled, write_experiment

LABELS = ["neg", "neu", "pos"]
REFERENCE = ["pos", "pos", "pos", "neg", "neg", "neu", "neu", "neu"]
PREDICTED = ["pos", "pos", "neg", "neg", "neg", "neu", "pos", "neu"]


def test_macro_f1_precision_recall_and_accuracy_by_hand() -> None:
    # pos: 2 right, 1 given wrongly (a neu), 1 missed -> P 2/3, R 2/3, F1 2/3
    # neg: 2 right, 1 given wrongly (a pos), 0 missed -> P 2/3, R 1, F1 2*(2/3)*1/(5/3) = 4/5
    # neu: 2 right, 0 given wrongly, 1 missed       -> P 1, R 2/3, F1 4/5
    # macro F1 = (2/3 + 4/5 + 4/5) / 3 = 34/45; accuracy = 6 right of 8 = 3/4
    scores = classification_scores(REFERENCE, PREDICTED, LABELS)
    assert scores.macro_f1 == pytest.approx(34 / 45, abs=1e-12)
    assert scores.accuracy == 0.75
    assert scores.precision == pytest.approx({"neg": 2 / 3, "neu": 1.0, "pos": 2 / 3}, abs=1e-12)
    assert scores.recall == pytest.approx({"neg": 1.0, "neu": 2 / 3, "pos": 2 / 3}, abs=1e-12)
    assert scores.outside_label_set == 0


def test_confusion_counts_by_hand() -> None:
    scores = classification_scores(REFERENCE, PREDICTED, LABELS)
    cells = {(c["reference"], c["predicted"]): c["count"] for c in scores.confusion}
    # Rows are the reference: 2 pos kept and 1 called neg; 2 neg kept; 2 neu kept and 1 called pos.
    assert cells == {
        ("neg", "neg"): 2,
        ("neg", "neu"): 0,
        ("neg", "pos"): 0,
        ("neu", "neg"): 0,
        ("neu", "neu"): 2,
        ("neu", "pos"): 1,
        ("pos", "neg"): 1,
        ("pos", "neu"): 0,
        ("pos", "pos"): 2,
    }


def test_macro_f1_is_the_library_figure() -> None:
    scores = classification_scores(REFERENCE, PREDICTED, LABELS)
    library = f1_score(REFERENCE, PREDICTED, labels=LABELS, average="macro", zero_division=0)
    assert scores.macro_f1 == pytest.approx(float(library), abs=1e-12)


def test_class_absent_from_predictions_scores_zero() -> None:
    # a: 2 right, 1 given wrongly -> P 2/3, R 1, F1 4/5. b: never predicted -> P 0, R 0, F1 0.
    # macro F1 = (4/5 + 0) / 2 = 2/5
    scores = classification_scores(["a", "a", "b"], ["a", "a", "a"], ["a", "b"])
    assert scores.macro_f1 == pytest.approx(0.4, abs=1e-12)
    assert scores.precision["b"] == 0.0
    assert scores.recall["b"] == 0.0
    assert scores.recall["a"] == 1.0


def test_class_absent_from_reference_and_predictions_scores_zero() -> None:
    # c appears nowhere: its F1 is 0 by the stated rule, so macro F1 = (1 + 1 + 0) / 3.
    scores = classification_scores(["a", "b"], ["a", "b"], ["a", "b", "c"])
    assert scores.macro_f1 == pytest.approx(2 / 3, abs=1e-12)


def test_label_outside_the_set_is_an_error_by_default() -> None:
    with pytest.raises(InputError, match="predicted item 1 has the label 'zzz'"):
        classification_scores(["a", "b"], ["a", "zzz"], ["a", "b"])


def test_label_outside_the_set_counts_as_wrong_when_the_design_says_so() -> None:
    # a: P 1, R 1, F1 1. b: never predicted and missed once -> 0. macro F1 = 1/2; accuracy 1/2.
    scores = classification_scores(["a", "b"], ["a", "zzz"], ["a", "b"], unknown_label="wrong")
    assert scores.macro_f1 == pytest.approx(0.5, abs=1e-12)
    assert scores.accuracy == 0.5
    assert scores.precision == {"a": 1.0, "b": 0.0}
    assert scores.outside_label_set == 1
    assert {"reference": "b", "predicted": None, "count": 1} in scores.confusion


def test_reference_label_outside_the_set_is_always_an_error() -> None:
    with pytest.raises(InputError, match="reference item 0 has the label 'zzz'"):
        classification_scores(["zzz"], ["a"], ["a", "b"], unknown_label="wrong")


def test_runner_reports_per_class_figures_and_items(tmp_path: Path) -> None:
    path = write_experiment(
        tmp_path,
        design("classification", ["macro_f1", "accuracy", "precision", "recall"], labels=LABELS),
        {"reference.jsonl": labelled(REFERENCE), "a.jsonl": labelled(PREDICTED)},
    )
    results = run_design(path)
    found = figures(results)
    assert list(found) == [
        "macro_f1",
        "accuracy",
        "precision:neg",
        "precision:neu",
        "precision:pos",
        "recall:neg",
        "recall:neu",
        "recall:pos",
    ]
    assert found["macro_f1"] == pytest.approx(34 / 45, abs=1e-12)
    assert found["recall:neu"] == pytest.approx(2 / 3, abs=1e-12)
    system = results["systems"][0]
    assert system["counts"]["correct"] == 6
    assert system["items"][2] == {
        "id": "i2",
        "reference": "pos",
        "predicted": "neg",
        "correct": False,
    }


def test_runner_names_the_id_and_the_file_of_a_label_outside_the_set(tmp_path: Path) -> None:
    predicted = [*PREDICTED[:-1], "mixed"]
    files = {"reference.jsonl": labelled(REFERENCE), "a.jsonl": labelled(predicted)}
    path = write_experiment(tmp_path, design("classification", ["accuracy"], labels=LABELS), files)
    with pytest.raises(InputError, match=r"a\.jsonl: id 'i7' has the label 'mixed'"):
        run_design(path)
    mapped = design("classification", ["accuracy"], labels=LABELS, unknown_label="wrong")
    results = run_design(write_experiment(tmp_path, mapped, files))
    # The last item was right before; now 5 of 8 are right.
    assert figures(results)["accuracy"] == 0.625
    assert results["systems"][0]["counts"]["outside_label_set"] == 1
