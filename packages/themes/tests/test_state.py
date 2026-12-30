"""The state is a plain value that serialises to JSON and comes back exactly."""

import json
import random

import pytest

from scenario import play
from stable_themes import (
    FORMAT_VERSION,
    CannotLink,
    InputError,
    ItemsInTheme,
    MustLink,
    Rule,
    State,
    StateFormatError,
    Theme,
    ThemesAreOne,
    ThemeState,
)

EMPTY = '{"assignments":{},"format_version":1,"rules":[],"themes":[]}'


def theme_json(**changes: object) -> str:
    theme: dict[str, object] = {
        "id": "t",
        "member_count": 1,
        "merged_into": None,
        "state": "active",
        "vector_sum": [1.0, 0.0],
    }
    theme.update(changes)
    return json.dumps(
        {"assignments": {"x": "t"}, "format_version": 1, "rules": [], "themes": [theme]}
    )


def with_rule(rule: dict[str, object]) -> str:
    data = json.loads(theme_json())
    data["rules"] = [rule]
    return json.dumps(data)


def test_the_state_round_trips_exactly() -> None:
    history = play()
    for state in (State(), history.first.state, history.edited, history.later[-1].state):
        text = state.to_json()
        back = State.from_json(text)
        assert back == state
        assert back.to_json() == text


def test_the_json_does_not_depend_on_the_order_things_were_given_in() -> None:
    state = play().edited
    scrambled = State(
        themes=tuple(reversed(state.themes)),
        assignments=dict(reversed(list(state.assignments.items()))),
        rules=tuple(reversed(state.rules)),
    )
    assert scrambled.to_json() == state.to_json()


def test_the_state_carries_a_format_version() -> None:
    assert State().to_json() == EMPTY
    assert json.loads(EMPTY)["format_version"] == FORMAT_VERSION
    assert State.from_json(theme_json()).theme("t").vector_sum == (1.0, 0.0)


@pytest.mark.parametrize(
    "text",
    [
        "not json",
        "[]",
        EMPTY.replace('"format_version":1', '"format_version":2'),
        # The version is the exact integer: a float or a boolean that equals it is refused.
        EMPTY.replace('"format_version":1', '"format_version":1.0'),
        EMPTY.replace('"format_version":1', '"format_version":true'),
        # Unknown keys and repeated keys.
        EMPTY.replace('"rules":[]', '"rules":[],"extra":1'),
        EMPTY.replace('"rules":[]', '"rules":[],"rules":[]'),
        theme_json(colour="red"),
        theme_json().replace('"id": "t"', '"id": "t", "id": "t"'),
        '{"assignments":{},"format_version":1,"themes":[]}',
        # Wrong types and values.
        theme_json(id=""),
        theme_json(state="open"),
        theme_json(member_count=1.0),
        theme_json(member_count=True),
        theme_json(vector_sum=[True, 0.0]),
        theme_json(vector_sum=["1.0", 0.0]),
        theme_json(vector_sum="10"),
        theme_json().replace("[1.0, 0.0]", "[NaN, 0.0]"),
        theme_json().replace("[1.0, 0.0]", "[1e999, 0.0]"),
        theme_json(vector_sum=[]),
        # A sum longer than its members can make: one unit vector cannot sum to length four.
        theme_json(vector_sum=[4.0, 0.0]),
        theme_json(member_count=0),
        theme_json(merged_into="t"),
        theme_json(state="merged"),
        theme_json().replace('"x": "t"', '"x": "gone"'),
        theme_json().replace('"x": "t"', '"x": 1'),
        # Rules: unknown kinds and keys, repeated ids, themes that do not exist.
        with_rule({"kind": "other"}),
        with_rule({"kind": "must_link", "id": "r", "items": ["a", "b"], "note": "x"}),
        with_rule({"kind": "must_link", "id": "r", "items": ["a", "a"]}),
        with_rule({"kind": "must_link", "id": "r", "items": ["a"]}),
        with_rule({"kind": "cannot_link", "id": "r", "groups": [["a", "a"], ["b"]]}),
        with_rule({"kind": "cannot_link", "id": "r", "groups": [["a"], ["a"]]}),
        with_rule({"kind": "items_in_theme", "id": "r", "items": ["a"], "theme": "missing"}),
        with_rule(
            {"kind": "themes_are_one", "id": "r", "into": "t", "merged": "missing", "items": []}
        ),
    ],
)
def test_a_malformed_state_is_refused(text: str) -> None:
    with pytest.raises(StateFormatError):
        State.from_json(text)


def test_two_rules_with_one_id_are_refused() -> None:
    rule = {"kind": "must_link", "id": "r", "items": ["a", "b"]}
    data = json.loads(theme_json())
    data["rules"] = [rule, rule]
    with pytest.raises(StateFormatError, match="share an id"):
        State.from_json(json.dumps(data))


def test_a_member_count_that_disagrees_is_refused() -> None:
    state = State(themes=(Theme("t", ThemeState.ACTIVE, (1.0, 0.0), 3),), assignments={"x": "t"})
    with pytest.raises(StateFormatError, match="3 members"):
        state.validate()


def test_whole_numbers_in_a_sum_are_stored_as_floats_and_load_again() -> None:
    # Given as integers, the sum is still written as floats, so the output loads.
    state = State(themes=(Theme("t", ThemeState.ACTIVE, (1, 0), 1),), assignments={"x": "t"})
    state.validate()
    assert State.from_json(state.to_json()) == state
    assert '"vector_sum":[1.0,0.0]' in state.to_json()


def test_a_centre_is_the_mean_and_may_be_shorter_than_one() -> None:
    theme = Theme("t", ThemeState.ACTIVE, (1.0, 1.0), 2)
    assert theme.centre == (0.5, 0.5)
    state = State(themes=(theme,), assignments={"x": "t", "y": "t"})
    assert State.from_json(state.to_json()) == state


def test_values_are_checked_when_built() -> None:
    with pytest.raises(InputError):
        Theme("t", ThemeState.ACTIVE, (float("nan"), 0.0), 1)
    with pytest.raises(InputError):
        Theme("t", ThemeState.ACTIVE, (10**400, 0.0), 1)
    with pytest.raises(InputError):
        Theme("t", ThemeState.ACTIVE, (1.0, 0.0), 1.0)  # type: ignore[arg-type]
    with pytest.raises(InputError):
        Theme("t", "active", (1.0, 0.0), 1)  # type: ignore[arg-type]
    with pytest.raises(InputError):
        State(assignments={"x": 1})  # type: ignore[dict-item]
    with pytest.raises(InputError, match="must not repeat"):
        MustLink("r", ("a", "a"))
    # Half a character cannot be written as text, so it could not be read back.
    with pytest.raises(InputError):
        State(assignments={"\ud83d": "t"})
    with pytest.raises(InputError):
        MustLink("r", ("a", "\ud83d"))


IDS = ["a", "b", "c", "d", "e", "f", "é", "漢", " ", "a\nb", '"', "\U0001f600"]


def generated_state(generator: random.Random) -> State:
    """A state built at random: often consistent, often broken in one of many ways."""
    dimensions = generator.choice([1, 2, 3])
    labels = generator.sample(["t1", "t2", "t3", "t4"], generator.randint(0, 4))
    items = generator.sample(IDS, generator.randint(0, len(IDS)))
    targets = [label for label in labels if generator.random() < 0.8]
    assignments = {item: generator.choice(targets) for item in items if targets}
    if assignments and generator.random() < 0.1:
        assignments[generator.choice(list(assignments))] = "nowhere"
    themes = []
    for label in labels:
        count = sum(1 for theme in assignments.values() if theme == label)
        if generator.random() < 0.1:
            count += generator.choice([-1, 1]) if count else 1
        length = generator.choice([0.0, 0.5, 1.0, 1.0, 3.0]) * count
        vector = [0.0] * dimensions
        vector[generator.randrange(dimensions)] = generator.choice([-1.0, 1.0]) * length
        if generator.random() < 0.05:
            vector.append(0.0)
        merged = generator.random() < 0.15
        state = ThemeState.MERGED if merged else generator.choice(list(ThemeState))
        into = generator.choice([*labels, "nowhere"]) if generator.random() < 0.2 else None
        themes.append(Theme(label, state, tuple(vector), count, into))
    rules: list[Rule] = []
    pool = [*IDS, "later"]
    for number in range(generator.randint(0, 4)):
        name = generator.choice(["r", f"r{number}"])
        kind = generator.randrange(4)
        if kind == 0:
            rules.append(MustLink(name, tuple(generator.sample(pool, 2))))
        elif kind == 1:
            picked = generator.sample(pool, 3)
            rules.append(CannotLink(name, ((picked[0],), (picked[1], picked[2]))))
        elif kind == 2:
            rules.append(ItemsInTheme(name, generator.choice([*labels, "nowhere"]), (pool[0],)))
        else:
            two = generator.sample(["t1", "t2", "t3", "t4", "nowhere"], 2)
            rules.append(ThemesAreOne(name, two[0], two[1], tuple(generator.sample(pool, 2))))
    version = generator.choice([1, 1, 1, 1, 2])
    return State(tuple(themes), assignments, tuple(rules), version)


def test_whatever_validate_accepts_is_written_and_read_back() -> None:
    generator = random.Random(20261205)
    accepted = refused = 0
    for _ in range(3000):
        state = generated_state(generator)
        try:
            state.validate()
        except StateFormatError:
            refused += 1
            # What validate refuses, loading refuses as well.
            with pytest.raises(StateFormatError):
                State.from_json(state.to_json())
            continue
        accepted += 1
        text = state.to_json()
        back = State.from_json(text)
        assert back == state
        assert back.to_json() == text
    # The generator reaches both sides often enough to mean something.
    assert accepted > 100
    assert refused > 100


def test_a_sum_its_members_cannot_make_is_refused() -> None:
    # One member has a sum of length one; no member has a sum of exactly zero.
    short = State((Theme("A", ThemeState.ACTIVE, (0.5, 0.0), 1),), {"a": "A"})
    long = State((Theme("A", ThemeState.ACTIVE, (1.5, 0.0), 1),), {"a": "A"})
    leftover = State((Theme("A", ThemeState.ACTIVE, (1e-10, 0.0), 0),))
    for state in (short, long, leftover):
        with pytest.raises(StateFormatError, match="vector sum"):
            state.validate()
        with pytest.raises(StateFormatError, match="vector sum"):
            State.from_json(state.to_json())
    State((Theme("A", ThemeState.ACTIVE, (0.6, 0.8), 1),), {"a": "A"}).validate()
    State((Theme("A", ThemeState.ACTIVE, (0.0, -0.0), 0),)).validate()
    State((Theme("A", ThemeState.ACTIVE, (0.0, 0.0), 2),), {"a": "A", "b": "A"}).validate()


def test_partial_counts_require_explicit_opt_in() -> None:
    theme = Theme("t", ThemeState.ACTIVE, (2.0, 0.0), 2)
    state = State((theme,), {"x": "t"})
    with pytest.raises(StateFormatError):
        state.validate()
    state.validate(partial=True)
    with pytest.raises(StateFormatError):
        State((theme,), {"x": "t", "y": "t", "z": "t"}).validate(partial=True)
