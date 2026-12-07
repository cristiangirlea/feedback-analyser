# stable-themes

A Python library that groups vectors into themes and keeps each theme's identity from run to
run. It takes ids, unit vectors, the themes that exist and a person's edits, and returns
assignments and proposals.

It reads no database, calls no model and never computes an embedding. Text is taken in one
place only, for keywords, and must already be masked. The package keeps nothing between calls:
the caller stores the state and passes it back.

Status: first version. The stable layer, the rules, keywords, the engine interface, the plain
engine and the standard engine are built. See "Not built yet" at the end.

## Install

```
pip install .              # numpy and scikit-learn only
pip install '.[bertopic]'  # adds the standard engine
pip install '.[dev]'       # pytest, ruff, mypy
```

Python 3.12 or newer. The package is typed (`py.typed`). The exact versions the check runs
with, each with the hashes of its wheels, are in `requirements/core.txt` and, for the extra,
`requirements/bertopic.txt`.

## A run

```python
from stable_themes import Items, KMeansEngine, Settings, State, run

settings = Settings(bound=0.15)
items = Items(ids, vectors)  # one unit vector per id
result = run(State(), items, KMeansEngine(), settings, groups=8)

store(result.state.to_json())  # the caller keeps the state
state = State.from_json(load())  # and passes it back to the next run
```

`run(state, items, engine, settings, groups=None)` is a scheduled run. In order:

1. The rules are checked and applied. An item a rule fixes to a theme goes there.
2. Each other new item joins the nearest existing theme when it lies within the bound. The
   bound is a cosine distance, and the one setting for assignment and for new groups.
   Must-linked items are placed as one point, at their mean.
3. The items left over go to the engine. A group whose centre lies within the bound of an
   existing theme joins that theme. Any other group of at least `min_group_size` items becomes
   a new theme: `active` when the state had no themes at all, `proposed` otherwise.

Placement is greedy, in a fixed order. Each new item, in order of id, goes to the nearest
theme within the bound that the rules allow, and a placement is never revisited. So a run can
fail and name a rule although another assignment would have kept every rule; the caller can
then change the rules or the number of groups.

A scheduled run never moves an item that already has a theme. Such items may be passed again;
they are not looked at. Theme ids never change, and the layer, not the engine, gives them: a
new theme's id is a hash of its sorted member ids.

`regroup(state, items, engine, settings, groups=None)` is the full re-grouping, a separate
call that nothing else makes. It needs every assigned item, groups all of them again under
the rules, and keeps the id of an existing theme for a group whose centre lies within the
bound of it. Use a new engine object for it.

Both return a `RunResult`:

| Field | Holds |
| --- | --- |
| `state` | The new state to store |
| `assigned` | The (item, theme) pairs this run made |
| `unassigned` | The items no theme took |
| `new_themes` | The ids of the themes this run created |
| `merge_suggestions` | Pairs of themes whose centres lie within the bound of each other: the closest pairs, at most `MERGE_SUGGESTION_CAP` (1,000) of them |
| `split_suggestions` | Themes that took two or more separate groups in this run |

Suggestions are only returned. A run never applies one. `RunResult.to_json()` gives the whole
result as deterministic JSON.

Every argument is checked by type and range before any work: a setting that is not a finite
number of the right kind, a number of groups that is not a whole number of at least one, or
vectors that are not numbers raise `InputError`. A boolean is not a number, alone or beside
one.

## Distances

One function compares distances, and its rules hold everywhere:

- Vectors are scaled by their largest component before their length is taken, so very small
  and very large components neither underflow nor overflow.
- Two distances within `1e-12` of each other are the same distance. So a distance on the
  bound is within the bound, and when two themes are equally near, the smaller theme id wins.
- The bound is applied first. A tie is broken only among themes that lie within the bound.

## Memory

Distances are computed in blocks of at most two million cells (16 MB), never as one matrix of
items by themes, and merge suggestions the same way. Rules are never spelt out as pairs of
items or pairs of themes. A run of 100,000 new items against 5,000 themes in eight dimensions
is tested to stay under 200 MiB at its peak.

## The state

`State` holds `themes`, `assignments` (item id to theme id), `rules` and `format_version`.
A `Theme` has an `id`, a `state` (`proposed`, `active`, `merged`, `archived`), a `vector_sum`
(the sum of its members' unit vectors), a `member_count` and, when merged, `merged_into`. Its
`centre` is the sum divided by the count. The sum and the count are what is stored, so members
can join and leave without a mean being rounded back and forth.

- `State.to_json()` is deterministic and `State.from_json()` gives back an equal state.
- `State.validate()` raises `StateFormatError` when the state disagrees with itself: a count
  that does not match the assignments, a rule that names a theme that is not there, or a sum
  its members cannot make. A theme with no member has a sum of exactly zero, a theme with one
  member a sum of length one (within `1e-9`), and a theme with n members a sum at most n long.
- `State.from_json()` is strict. The format version must be the integer `1`. Unknown keys,
  repeated keys, wrong types and ids repeated within a rule are refused. Whatever `validate()`
  accepts and `to_json()` writes, `from_json()` reads back.
- Only `proposed` and `active` themes with at least one member take items by distance.
- A centre comes from the stored sum. When the members left after a move or split nearly
  cancel, the sum can lose their direction and be exactly zero. Such a theme has no usable
  centre: it takes no new items by distance until it gains members through a rule or an edit.
- `set_theme_state(state, theme, new)` accepts a proposed theme, archives one or brings an
  archived one back.

Treat a state as immutable. Every function returns a new one and leaves its input alone.

## Edits as rules

A person's edit is stored as rules, and every later run obeys every rule.

| Rule | Says |
| --- | --- |
| `MustLink(id, items)` | These items share one theme |
| `CannotLink(id, groups)` | No two of these groups of items share a theme |
| `ThemesAreOne(id, into, merged, items)` | These two themes are one, and the items they held when merged stay together |
| `ItemsInTheme(id, theme, items)` | These items belong to that theme |

| Edit | Does | Stores |
| --- | --- | --- |
| `merge_themes(state, rule_id, into=, merged=)` | Moves the members of `merged` into `into`, which keeps its id | `ThemesAreOne`, naming every item of the two themes |
| `split_theme(state, rule_id, theme=, parts=)` | Makes each part an active theme; returns the state and the new ids, in the order the parts were given | `ItemsInTheme` per part as `<rule_id>/1` onwards, and for two or more parts a `CannotLink` as `<rule_id>/apart` |
| `move_items(state, rule_id, theme=, items=)` | Moves the items to the theme | `ItemsInTheme` |
| `add_rule(state, rule)` | Adds a `MustLink` or `CannotLink` that already holds for assigned items | The rule |
| `remove_rule(state, rule_id)` | Drops a rule; nothing it did is undone | |

- `split_theme` and `move_items` take `Items`, because moving an item changes two sums and the
  package holds no vectors of its own. An edit whose vectors would leave a theme with a sum
  its members cannot make is refused with `InputError`. An edit allows for rounding of one
  part in a million (`1e-6`, and for a very large edit `2**-52` times the square of the number
  of vectors summed as well): within that, a theme left with no member gets a sum of exactly
  zero, one left with one member has its sum rescaled to length one, and a sum longer than its
  n members is rescaled to length n.
- The parts of a split are numbered by their smallest id, so the same partition stores the
  same rules in whatever order the parts are given.
- A merge keeps its items together. A later split or move that would part them is refused,
  and the error names the merge's rule in `conflicts_with`, until that rule is removed.

When a must-link holds: when all of its items that are present, meaning passed to the run or
already in a theme, are in one theme, or when none of them is in a theme. It is broken when
they are in two themes, or when some are in a theme and others, passed to the same run, are
left in none. So linked items an engine leaves out, or that form a group below
`min_group_size`, stay unassigned together and the run succeeds; a run that would place only
some of them fails.

A must-link and a cannot-link over the same items are refused when the second is added, even
while the items have no theme and both would hold. Rules that could never hold together once
the items are placed are not stored.

Rules are checked when added and again at every run. A rule that cannot be kept raises
`RuleConflictError`: `rule_id` names it and `conflicts_with` names the rules in its way. That
covers a contradiction between rules, a rule the stored state breaks, an engine result that
breaks a rule, a number of groups too small to keep items apart, and a rule that would place
an item in an archived theme, which takes no items. A failed call returns nothing, so there is
no partial result. An edit names the rule being added.

## Keywords

`theme_keywords(assignments, texts, top=10)` returns term weights per theme from the masked
texts of its members. It is a class-based TF-IDF: the term's share of the theme's terms, times
`log(1 + A / f)`, with `A` the mean number of terms per theme and `f` the term's count over
all themes. It does not depend on the engine.

The tokeniser is fixed: mask labels such as `[NAME]` are removed, case is folded, and a term
is a run of two or more letters. Numerals of any script are not letters. A mask label is never
a keyword. Terms are ordered by weight and then by the term, so ties are stable. There is no
built-in stop-word list; pass `stop_words` to leave terms out. `class_keywords` does the same
for any mapping of texts.

## The engine interface

An engine is any object with one method:

```python
def group(self, request: EngineRequest) -> EngineResult: ...
```

`EngineRequest` holds `ids` (sorted), `vectors` (unit rows, 64-bit floats), `groups` (the
number asked for, or `None`), `bound`, and the constraints among those items:

- `must_link`: one `MustLinkConstraint(rule_ids, items)` per block of items that must share
  a group.
- `cannot_link`: one `CannotLinkConstraint(rule_id, groups)` per rule, with two or more sets
  of items that must stay apart. It is never a list of pairs.

`EngineResult` holds `groups` of ids and the ids `left_out`. Every id must appear exactly
once, or the layer raises `EngineResultError`. An engine never sees or returns a theme id. The
layer checks every result against the constraints.

## The engines

`KMeansEngine(seed=0, search_budget=1_000_000)` is the plain engine: k-means from
scikit-learn. The request must name the number of groups. Must-linked items are grouped as one
point. Items a cannot-link names are placed in order of id, each in its nearest group that no
rule closes; when an item has none left, the search steps back and tries the next group of the
item before it. So a grouping that keeps every rule is found whenever one exists and the
budget lasts.

- `seed` is a whole number from 0 to 4,294,967,295 (2**32 - 1), the range scikit-learn
  accepts; anything else raises `InputError` when the engine is made. The standard engine's
  `seed` has the same range.
- When no grouping into that many groups keeps the rules, the run fails with
  `RuleConflictError` and names a rule.
- When the budget of placements runs out first, it fails with `SearchBudgetError`, which
  names the rule the search stopped on. That error says no grouping was found within the
  budget; it does not say none exists.

`BertopicEngine(seed=0, min_topic_size=10)` is the standard engine: an adapter for BERTopic,
with UMAP and HDBSCAN. Without the extra it raises `MissingExtraError`, which names the extra
to install. Importing the package never loads the extra.

- The caller's vectors are passed as `embeddings=`. The library is given no embedding model
  and no text: its documents are made-up words, one per item.
- The engine builds and holds its own model, readable as `engine.model`, and takes none from
  outside. Before every merge each model is stripped of any embedding backend, so the library
  has no model name to save and nothing to load.
- The first call fits a model. Each later call fits a second model on the new items alone and
  merges it into the one held (`merge_models`, with a similarity of one minus the bound). The
  merge only keeps the held model current: the groups of a call always come from the model
  fitted on that call's items.
- No document is ever transformed, and the online path is not used. The layer holds every
  assignment and hands the engine only items that have none.
- The library takes no constraints, so the adapter keeps them by leaving items out: a
  must-linked block follows its largest share, and of the sides of a cannot-link that meet in
  one group only the largest stays.
- Fewer than `engine.min_items` items are all left out.
- The library's clustering step does not return a single group. Items that hold one new theme
  and nothing else come back all left out, and stay unassigned until a later run.

## What repeats

With the plain engine, the same state, items, settings and rules give the same result, byte
for byte in `to_json()`, twice in one process and in two processes.

- Input order does not matter: ids are sorted first (by Unicode code point), and that order
  decides every tie.
- Nothing is sampled and nothing is projected at random. k-means starts from fixed points:
  the most central item, then each time the item farthest from those chosen.
- Numeric work runs on one thread, because the thread count changes floating-point sums. The
  limit is process-wide, so numeric sections also take one process-wide lock: runs started
  from several threads take turns, and none can lift another's limit.
- New theme ids come from the member ids, never from a counter or a clock.

This holds on one machine with one set of installed versions. Another processor or another
build of numpy or scikit-learn may round differently.

With the standard engine, the layer's own steps repeat as above. The grouping inside the
library is seeded and every worker count of its components is set to one. A repeat of two
runs in one process on the same machine and versions gave the same `to_json()` output in this
package's tests. The package does not promise more than that for this engine: the library's
reduction step compiles its code at run time and its results are not fixed across machines or
versions. `engine.model` is an object of the library, not part of the state, and it is not
compared byte for byte.

## Errors

All derive from `ThemesError`: `InputError`, `StateFormatError`, `RuleConflictError`,
`SearchBudgetError`, `EngineResultError` and `MissingExtraError`.

## Not built yet

- The package's own engine. The engine interface is where it will plug in.
- A way to choose the number of groups for the plain engine from the bound.
- Split suggestions for a theme's old members: the package holds no vectors of old items, so
  a run suggests a split only from the groups it saw.
- Theme names and descriptions, which need a language model and belong to the caller.

## Development

From the repository root, `bash scripts/check_themes.sh` builds an image from this folder
alone and runs ruff, mypy in strict mode and pytest inside it, with no network. The image
installs only wheels whose hashes are listed in `requirements/`. Setting
`CHECK_THEMES_EXTRA=1` also builds an image with the extra and runs the tests marked
`bertopic`. A plain `pytest` skips those tests when the extra is not installed, and
`pytest -m "not scale"` leaves out the one large test.
