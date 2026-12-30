"""The themes.group task: its contract, the layer's guarantees through it, and the service."""

from __future__ import annotations

import base64
import importlib.util
import json
import math
import struct
from typing import Any

import pytest
import stable_themes

from analyst import grouping, grouping_run, tasks
from analyst.server import Service
from support import request as http_request
from support import submit, wait_status

pytestmark = pytest.mark.filterwarnings("error")

DIMENSIONS = 8
SECRET = "Masked text that must never be echoed"


def unit(*components: float) -> list[float]:
    padded = list(components) + [0.0] * (DIMENSIONS - len(components))
    length = math.sqrt(sum(value * value for value in padded))
    return [value / length for value in padded]


def packed(vector: list[float]) -> str:
    return base64.b64encode(struct.pack(f"<{len(vector)}f", *vector)).decode()


# Two tight clusters a quarter turn apart, three items each, and one item far from both.
NORTH = [unit(1.0, 0.02 * n) for n in range(3)]
EAST = [unit(0.02 * n, 1.0) for n in range(3)]
FAR = unit(0.0, 0.0, 1.0)


def segment(segment_id: int, vector: list[float], text: str | None = None) -> dict[str, object]:
    entry: dict[str, object] = {"id": str(segment_id), "vector": packed(vector)}
    if text is not None:
        entry["text"] = text
    return entry


def request(**overrides: Any) -> dict[str, object]:
    base: dict[str, object] = {
        "mode": "group",
        "engine": "own",
        "bound": 0.2,
        "min_group_size": 2,
        "groups": 2,
        "dimensions": DIMENSIONS,
        "segments": [segment(10 + n, v, "late parcel") for n, v in enumerate(NORTH)]
        + [segment(20 + n, v, "rude support") for n, v in enumerate(EAST)],
        "themes": [],
        "assignments": [],
        "rules": [],
    }
    base.update(overrides)
    return base


def theme(theme_id: int, vector: list[float] | None, status: str = "active") -> dict[str, object]:
    return {
        "id": str(theme_id),
        "status": status,
        "centre": None if vector is None else packed(vector),
    }


def run(payload: dict[str, object]) -> dict[str, Any]:
    return tasks.run(grouping.TASK, payload, False)


def test_a_first_run_proposes_a_theme_per_cluster_with_keywords() -> None:
    result = run(request())
    assert result["outcome"] == "grouped"
    members = sorted(sorted(new["members"]) for new in result["new_themes"])
    assert members == [["10", "11", "12"], ["20", "21", "22"]]
    terms = {
        new["members"][0]: [k["term"] for k in new["keywords"]] for new in result["new_themes"]
    }
    assert terms["10"][:2] == ["late", "parcel"]
    assert result["assigned"] == []
    assert result["unassigned"] == []


def test_the_same_request_gives_the_same_answer() -> None:
    assert json.dumps(run(request())) == json.dumps(run(request()))


def test_re_running_on_the_same_data_keeps_the_theme_ids() -> None:
    # The themes of a first run come back as existing themes; the same segments join them.
    first = run(request())
    existing = [
        theme(1, NORTH[0]) if "10" in new["members"] else theme(2, EAST[0])
        for new in first["new_themes"]
    ]
    again = run(request(themes=existing))
    assert again["new_themes"] == []
    assert sorted(again["assigned"]) == sorted(
        [[str(10 + n), "1"] for n in range(3)] + [[str(20 + n), "2"] for n in range(3)]
    )


def test_new_data_joins_existing_themes() -> None:
    payload = request(
        mode="assign",
        segments=[segment(30, unit(1.0, 0.05)), segment(31, unit(0.05, 1.0))],
        themes=[theme(1, unit(1.0)), theme(2, unit(0.0, 1.0))],
    )
    result = run(payload)
    assert result["assigned"] == [["30", "1"], ["31", "2"]]
    assert (result["unassigned"], result["new_themes"]) == ([], [])


def test_segments_beyond_the_bound_stay_unassigned() -> None:
    payload = request(
        mode="assign",
        segments=[segment(30, unit(1.0, 0.05)), segment(40, FAR)],
        themes=[theme(1, unit(1.0))],
    )
    result = run(payload)
    assert result["assigned"] == [["30", "1"]]
    assert result["unassigned"] == ["40"]


def test_assignment_never_makes_a_theme() -> None:
    # A tight cluster that a grouping would make a theme of stays unassigned.
    cluster = [segment(10 + n, vector) for n, vector in enumerate(NORTH)]
    result = run(request(mode="assign", segments=cluster, themes=[]))
    assert (result["new_themes"], result["unassigned"]) == ([], ["10", "11", "12"])


def test_archived_and_centreless_themes_take_no_items() -> None:
    payload = request(
        mode="assign",
        segments=[segment(30, unit(1.0, 0.05))],
        themes=[theme(1, unit(1.0), "archived"), theme(2, None)],
    )
    assert run(payload)["unassigned"] == ["30"]


@pytest.mark.parametrize(
    ("engine", "made"),
    [("plain", "KMeansEngine"), ("own", "BoundEngine"), ("standard", "BertopicEngine")],
)
def test_each_engine_named_reaches_the_package(
    engine: str, made: str, monkeypatch: pytest.MonkeyPatch
) -> None:
    seen: list[tuple[str, int, tuple[str, ...]]] = []

    class Spy:
        def __init__(self, **options: object) -> None:
            if engine == "plain":
                assert options == {"bounded": True}

        def group(self, engine_request: stable_themes.EngineRequest) -> stable_themes.EngineResult:
            seen.append((made, engine_request.groups or 0, engine_request.ids))
            return stable_themes.EngineResult((), engine_request.ids)

    monkeypatch.setattr(grouping_run, made, Spy)
    result = run(request(engine=engine, groups=3))
    assert result["outcome"] == "grouped"
    assert seen == [(made, 3, ("10", "11", "12", "20", "21", "22"))]


def test_the_engines_differ_through_the_layer() -> None:
    # The plain engine limits new themes to one, the own engine uses the bound alone.
    plain = run(request(engine="plain", groups=1))["new_themes"]
    own = run(request(engine="own", groups=1))["new_themes"]
    assert [len(new["members"]) for new in plain] == [3]
    assert sorted(len(new["members"]) for new in own) == [3, 3]


@pytest.mark.skipif(importlib.util.find_spec("bertopic") is not None, reason="extra installed")
def test_the_standard_engine_without_its_extra_is_a_typed_outcome() -> None:
    assert run(request(engine="standard")) == {"outcome": "engine_unavailable", "extra": "bertopic"}


def test_a_rule_that_places_items_is_obeyed() -> None:
    rule = {"id": "rule-7", "kind": "items_in_theme", "theme": "1", "items": ["40"]}
    payload = request(
        mode="assign", segments=[segment(40, FAR)], themes=[theme(1, unit(1.0))], rules=[rule]
    )
    assert run(payload)["assigned"] == [["40", "1"]]


def test_a_rule_that_keeps_items_apart_is_obeyed() -> None:
    # Segment 30 is near theme 1, but a person said it does not belong with segment 5 there.
    rule = {"id": "rule-8", "kind": "cannot_link", "groups": [["5"], ["30"]]}
    payload = request(
        mode="assign",
        segments=[segment(30, unit(1.0, 0.05))],
        themes=[theme(1, unit(1.0))],
        assignments=[["5", "1"]],
        rules=[rule],
    )
    assert run(payload)["unassigned"] == ["30"]


def test_a_rule_naming_the_one_member_of_a_theme_without_a_centre_is_kept() -> None:
    # The theme's centre is of another model: it takes nothing, and its member still counts.
    rule = {"id": "rule-12", "kind": "must_link", "items": ["5", "30"]}
    payload = request(
        mode="assign",
        segments=[segment(30, unit(1.0))],
        themes=[theme(1, None), theme(2, unit(1.0))],
        assignments=[["5", "1"]],
        rules=[rule],
    )
    result = run(payload)
    assert (result["outcome"], result["assigned"]) == ("grouped", [["30", "1"]])


def test_must_linked_segments_end_together() -> None:
    rule = {"id": "rule-9", "kind": "must_link", "items": ["10", "20"]}
    result = run(request(engine="plain", rules=[rule], bound=0.4))
    placed = {item: new["id"] for new in result["new_themes"] for item in new["members"]}
    assert placed["10"] == placed["20"]


def test_a_rule_that_cannot_be_kept_fails_and_names_the_rule() -> None:
    rule = {"id": "rule-11", "kind": "items_in_theme", "theme": "1", "items": ["30"]}
    payload = request(
        mode="assign",
        segments=[segment(30, unit(1.0))],
        themes=[theme(1, unit(1.0), "archived")],
        rules=[rule],
    )
    assert run(payload) == {"outcome": "rule_conflict", "rule": "rule-11", "conflicts_with": []}


def test_merges_are_suggested_and_never_applied() -> None:
    payload = request(
        mode="assign",
        segments=[segment(30, unit(1.0))],
        themes=[theme(1, unit(1.0)), theme(2, unit(1.0, 0.05))],
    )
    result = run(payload)
    assert [s["themes"] for s in result["merge_suggestions"]] == [["1", "2"]]
    assert result["assigned"] == [["30", "1"]]


def good() -> dict[str, object]:
    return request(segments=[segment(1, NORTH[0], SECRET)])


def bad_requests() -> list[dict[str, object]]:
    nan = base64.b64encode(struct.pack(f"<{DIMENSIONS}f", math.nan, *[0.0] * 7)).decode()
    zero = packed([0.0] * DIMENSIONS)
    short = packed(NORTH[0][:-1])
    # Not of length one: the themes package takes unit vectors only.
    long = packed([1.01 * value for value in NORTH[0]])
    one = good()
    return [
        {**one, "engine": "magic"},
        {**one, "mode": "regroup"},
        {**one, "bound": 2.0},
        {**one, "bound": True},
        {**one, "bound": math.inf},
        {**one, "groups": 0},
        {**one, "min_group_size": 1.5},
        {
            **one,
            "dimensions": grouping.MAX_DIMENSIONS + 1,
            "segments": [segment(1, [1.0] * (grouping.MAX_DIMENSIONS + 1), SECRET)],
        },
        {**one, "extra": 1},
        {**one, "segments": []},
        {**one, "segments": [segment(1, NORTH[0], SECRET)] * 2},
        {**one, "segments": [{"id": "1", "vector": nan, "text": SECRET}]},
        {**one, "segments": [{"id": "1", "vector": zero, "text": SECRET}]},
        {**one, "segments": [{"id": "1", "vector": short, "text": SECRET}]},
        {**one, "segments": [{"id": "1", "vector": long, "text": SECRET}]},
        {**one, "segments": [{"id": "1", "vector": "not base64!", "text": SECRET}]},
        {**one, "segments": [{"id": "01", "vector": packed(NORTH[0]), "text": SECRET}]},
        {**one, "segments": [{"id": "1", "vector": packed(NORTH[0])}]},
        {**one, "segments": [segment(1, NORTH[0], SECRET + "x" * grouping.MAX_TEXT_CHARS)]},
        {**one, "mode": "assign"},
        {
            **one,
            "segments": [segment(n + 1, NORTH[0], "t") for n in range(grouping.MAX_SEGMENTS + 1)],
        },
        {**one, "themes": [theme(1, unit(1.0), "merged")]},
        {**one, "assignments": [["1", "1"]], "themes": [theme(1, unit(1.0))]},
        {**one, "assignments": [["5", "9"]]},
        {**one, "rules": [{"id": "r", "kind": "items_in_theme", "theme": "9", "items": ["1"]}]},
        {**one, "rules": [{"id": "Rule 1", "kind": "must_link", "items": ["1", "2"]}]},
        {**one, "rules": [{"id": "r", "kind": "merge", "items": ["1", "2"]}]},
    ]


@pytest.mark.parametrize("payload", bad_requests())
def test_requests_past_the_contract_are_refused_without_their_text(
    payload: dict[str, object],
) -> None:
    with pytest.raises(tasks.InvalidInputError) as caught:
        tasks.validate(grouping.TASK, payload, False)
    assert SECRET not in str(caught.value)
    assert caught.value.__cause__ is None


def test_a_good_request_is_accepted() -> None:
    assert tasks.validate(grouping.TASK, good(), False)["engine"] == "own"


def test_through_the_service(service: Service) -> None:
    accepted = submit(service.port, grouping.TASK, request(), timeout_ms=60000)
    assert accepted.status == 202
    done = wait_status(service.port, accepted.json()["id"], {"succeeded", "failed"}, timeout=60)
    assert done["status"] == "succeeded"
    assert len(done["result"]["new_themes"]) == 2


def test_the_service_refuses_a_bad_request_with_a_fixed_answer(service: Service) -> None:
    refused = submit(service.port, grouping.TASK, {**good(), "engine": "magic"})
    assert refused.status == 400
    assert refused.json() == {
        "error": {"code": "invalid_request", "message": "Request does not match the task contract"}
    }
    assert SECRET.encode() not in refused.body


def test_small_plain_batch() -> None:
    result = run(
        request(
            engine="plain",
            groups=8,
            min_group_size=3,
            segments=[segment(n, v, "parcel") for n, v in enumerate(NORTH, 1)],
        )
    )
    assert result["new_themes"][0]["members"] == ["1", "2", "3"]


def test_equal_ids() -> None:
    result = run(
        request(
            themes=[theme(1, NORTH[0])],
            assignments=[["1", "1"]],
            rules=[{"id": "r", "kind": "must_link", "items": ["1", "10"]}],
        )
    )
    assert ["10", "1"] in result["assigned"]


def test_weighted_merge() -> None:
    # Ten additions at 45 degrees cannot turn a hundred members towards the second theme.
    result = run(
        request(
            mode="assign",
            bound=0.36,
            themes=[
                {**theme(1, NORTH[0]), "member_count": 100},
                {**theme(2, EAST[0]), "member_count": 1},
            ],
            segments=[segment(n, unit(1.001, 1)) for n in range(10, 20)],
        )
    )
    assert len(result["assigned"]) == 10
    assert result["merge_suggestions"] == []


@pytest.mark.parametrize(
    ("field", "value"),
    [
        ("rules", [{"id": "r", "kind": "items_in_theme", "theme": [], "items": ["1"]}]),
        ("bound", 10**400),
        ("rules", [{"id": "r", "kind": "must_link", "items": ["1"]}]),
    ],
    ids=["target", "overflow", "singleton"],
)
def test_malformed_grouping(service: Service, field: str, value: object) -> None:
    refused = submit(service.port, grouping.TASK, {**good(), field: value})
    assert refused.status == 400
    assert refused.json() == {
        "error": {"code": "invalid_request", "message": "Request does not match the task contract"}
    }


def test_unicode_keywords(service: Service) -> None:
    text = "é" * 65 + " " + "界" * 64 + " parcel"
    payload = request(min_group_size=1, segments=[segment(1, NORTH[0], text)])
    accepted = submit(service.port, grouping.TASK, payload, timeout_ms=60000)
    done = wait_status(service.port, accepted.json()["id"], {"succeeded"}, timeout=60)
    assert {k["term"] for k in done["result"]["new_themes"][0]["keywords"]} == {"界" * 64, "parcel"}


def test_compact_response(service: Service) -> None:
    segments = []
    for n in range(48):
        vector = [math.sin((n + 1) * (i + 1)) for i in range(384)]
        length = math.hypot(*vector)
        segments.append(segment(n + 1, [x / length for x in vector], "late parcel"))
    payload = request(
        engine="plain", groups=48, min_group_size=1, dimensions=384, segments=segments
    )
    accepted = submit(service.port, grouping.TASK, payload, timeout_ms=60000)
    done = wait_status(service.port, accepted.json()["id"], {"succeeded"}, timeout=60)
    assert len(json.dumps(done).encode()) < 262144
    assert len(done["result"]["new_themes"]) == 48
    assert all("centre" not in new for new in done["result"]["new_themes"])


def test_rounded_member_centre() -> None:
    vector = unit(0.6, 0.8)
    result = run(
        request(
            mode="assign",
            segments=[segment(10, vector)],
            themes=[{**theme(1, vector), "member_count": 1}],
        )
    )
    assert result["assigned"] == [["10", "1"]]


def test_plain_keeps_a_topic_together() -> None:
    segments = [segment(n, unit(1, n / 1000), "parcel") for n in range(1, 101)]
    payload = request(engine="plain", groups=8, min_group_size=3, bound=0.3, segments=segments)
    result = run(payload)
    assert [len(t["members"]) for t in result["new_themes"]] == [100]
    assert run({**payload, "segments": segments[::-1]}) == result


def test_plain_leaves_orthogonal_items_out() -> None:
    segments = [segment(n, v, "parcel") for n, v in enumerate([NORTH[0], EAST[0], FAR], 1)]
    result = run(request(engine="plain", groups=8, min_group_size=3, bound=0.3, segments=segments))
    assert result["new_themes"] == []
    assert result["unassigned"] == ["1", "2", "3"]


def test_large_result_loses_only_the_lightest_keywords(service: Service) -> None:
    segments = []
    for n in range(70):
        vector = [float(i == n) for i in range(70)]
        terms = [chr(0x4E00 + 10 * n + k) * 64 for k in range(10)]
        segments.append(segment(n + 1, vector, " ".join([terms[0], *terms])))
    payload = request(engine="plain", groups=70, min_group_size=1, dimensions=70, segments=segments)
    body = json.dumps(
        {"task": grouping.TASK, "input": payload, "timeout_ms": 60000}, ensure_ascii=False
    )
    accepted = http_request(service.port, "POST", "/v1/jobs", body.encode())
    assert accepted.status == 202
    done = wait_status(service.port, accepted.json()["id"], {"succeeded", "failed"}, timeout=60)
    assert done["status"] == "succeeded"
    themes = done["result"]["new_themes"]
    assert len(themes) == 70
    heavy = {chr(0x4E00 + 10 * n) * 64 for n in range(70)}
    assert {t["keywords"][0]["term"] for t in themes} == heavy
    assert sum(len(t["keywords"]) for t in themes) < 700
    assert len(json.dumps(done, separators=(",", ":")).encode()) <= 262144
