# stable-themes

A Python library that groups vectors into themes and keeps each theme's identity from run to
run. It takes ids, unit vectors, the themes that exist and a person's edits, and returns
assignments and proposals.

It reads no database, calls no model and never computes an embedding. Text is taken in one
place only, for keywords, and must already be masked. The package keeps nothing between calls:
the caller stores the state and passes it back.

Status: first version. The stable layer, the rules, keywords, the engine interface and three
engines behind it (the plain one, the standard one and the package's own) are built. See "Not
built yet" at the end.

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
| `merge_suggestions` | Pairs of themes whose centres lie within the bound of each other: the closest pairs first, at most `MERGE_SUGGESTION_CAP` (1,000) of them. Distances within `1e-12` of the next one are one distance, and equal distances come in order of the two ids |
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

`Items` keeps an array of 32-bit or 64-bit floats as it is given and does not copy it, so it
must not be changed afterwards. Rows are checked, widened to 64-bit floats and scaled to
length one a block of 4,096 at a time, wherever the layer reads them. `items.vectors` still
gives every row as 64-bit floats in order of id; that is a full copy, made when first asked
for, and the layer does not ask.

Distances are computed in blocks of at most two million cells (16 MB), never as one matrix of
items by themes, and merge suggestions the same way: with many themes, a block of rows
against a block of columns. Rules are never spelt out as pairs of items or pairs of themes. A
run of 100,000 new items against 5,000 themes in eight dimensions is tested to stay under
200 MiB at its peak.

scikit-learn is loaded when the plain engine first groups, not when the package is imported:
a process that uses another engine does not hold it.

## The state

`State` holds `themes`, `assignments` (item id to theme id), `rules` and `format_version`.
A `Theme` has an `id`, a `state` (`proposed`, `active`, `merged`, `archived`), a `vector_sum`
(the sum of its members' unit vectors), a `member_count` and, when merged, `merged_into`. The
sum is given as any sequence of numbers and held as a `VectorSum`: it reads, compares and
hashes like a tuple of floats, and takes a quarter of the memory of one. Its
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

A caller that stores full membership elsewhere can use `run(..., partial=True)` with complete
sums and counts and only the assignments named in rules. The result is a partial view for
this run. The saved state still requires every assignment.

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
built-in stop-word list; pass `stop_words` to leave terms out. Set `max_length` to omit longer
terms before counting them. `class_keywords` does the same
for any mapping of texts.

## The engine interface

An engine is any object with one method:

```python
def group(self, request: EngineRequest) -> EngineResult: ...
```

`EngineRequest` holds `ids` (sorted), `vectors` (unit rows as 64-bit floats, one per id, a copy
made for the engine), `groups` (the number asked for, or `None`), `bound`, `min_group_size`
(the layer's setting: a smaller group becomes no theme) and the constraints among those items:

- `must_link`: one `MustLinkConstraint(rule_ids, items)` per block of items that must share
  a group.
- `cannot_link`: one `CannotLinkConstraint(rule_id, groups)` per rule, with two or more sets
  of items that must stay apart. It is never a list of pairs.

`EngineResult` holds `groups` of ids and the ids `left_out`. Every id must appear exactly
once, or the layer raises `EngineResultError`. An engine never sees or returns a theme id. The
layer checks every result against the constraints.

An engine that sets `takes_row_numbers = True` is handed no copy. Its request's `vectors` is
then the caller's whole array, as wide as it was given and read-only, and `rows` holds, per
id, the row its vector is at. Such an engine checks and scales the rows itself. The package's
own engine does this; the other two take the copy.

## The engines

`KMeansEngine(seed=0, search_budget=1_000_000, bounded=False)` is the plain engine: k-means from
scikit-learn. The request must name the number of groups. Must-linked items are grouped as one
point. Items a cannot-link names are placed in order of id, each in its nearest group that no
rule closes; when an item has none left, the search steps back and tries the next group of the
item before it. So a grouping that keeps every rule is found whenever one exists and the
budget lasts.

With `bounded=True`, the engine starts with the larger of `groups` and the number of blocks
divided by `min_group_size` rounded down, capped at the number of blocks. It joins the closest
pair of centres within the cosine bound that the rules allow, breaking ties by smallest id.
It repeatedly drops whole blocks outside the bound of their group's new centre. It returns up
to `groups` groups of at least `min_group_size` items, largest first, then by smallest id.
The rest stay unassigned. By default the engine returns all items in the initial grouping.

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

`BoundEngine(radii=(2.0, 1.0, 0.5), repeats=3, rounds=5)` is the package's own engine. It needs
no number of groups: the bound decides how many there are, and the request's `groups` is not
used. It returns groups of at least `min_group_size` items in which every item lies within the
bound of the group's centre, and leaves out every item that fits no such group. The bound
holds for every item by its own vector, must-linked or not, against the normalised sum of the
group's vectors. No group is returned whose vectors cancel: a sum shorter than `1e-9` per
member is the centre of nothing.

The method, in the original vector space throughout:

1. Must-linked items become one point first and stay one: the block is placed by the sum of
   its vectors and goes where it goes as a whole. Its items are still measured one by one,
   so a block joins a group only when each of its items lies within the bound there. A block
   whose vectors cancel has no direction and is left out.
2. A threshold pass goes over the ungrouped points in order of id. Each point joins the first
   cell whose first point it lies within the radius of, or else starts a cell. A cell of at
   least `min_group_size` items gives a seed: the centre of its points.
3. The seeds are settled. Each point goes to the nearest centre within the bound, the centres
   are taken again from their members, and groups are merged: each group in turn reads the
   centres within the bound of its own, nearest first, and merges with the first one that no
   cannot-link forbids and with which every item of both would still meet the bound. A
   partner that is refused is passed over and the next one is tried. After a merge the group
   reads again. A point a cannot-link names takes the nearest centre the rule leaves open,
   in order of id. This repeats for `rounds` rounds or until nothing changes.
4. The check: a point with an item outside the bound leaves its group, and a group left with
   fewer than `min_group_size` items is dropped. What is left is kept, and steps 2 to 4 run
   again on the points still ungrouped, first at the same radius and then at the narrower
   ones.
5. A point still ungrouped that is a group by itself becomes one: a must-linked block of at
   least `min_group_size` items that each lie within the bound of the rest of the block.

Must-linked items that no group can hold within the bound stay together and ungrouped. Two
must-linked items a quarter turn apart, at a bound of 0.15, are each 0.29 from the centre of
the two, so they come back left out, both of them. The layer and the other two engines put no
bound on a must-linked block; this engine does, because the bound is what its groups mean.

An item is measured against the centre of the other items of its group, not against a centre
that includes it. That is the question the layer asks of a new item, and it implies the bound
against the whole group's centre. It matters for small groups: two items a small angle apart
sit about a quarter of their distance from their own midpoint (0.29 of it at a quarter turn),
so without it nearly any two items would count as a group.

The first radius is twice the bound because of how cosine distance behaves: two items that
each lie at the bound from a common centre, in unrelated directions, are almost twice the
bound from each other. A pass at a fraction of the bound around an item finds only groups much
tighter than the bound.

| Setting | Default | Trades |
| --- | --- | --- |
| `radii` | `(2.0, 1.0, 0.5)` | The radii of the threshold passes as multiples of the bound, widest first. A wider first radius finds looser groups and joins more neighbouring ones in one cell; narrower radii find tight groups that a wide cell hid. A radius that is reached costs at least one pass over the ungrouped items; once a pass finds no two items within its radius of each other, the narrower radii are not tried. |
| `repeats` | `3` | How often one radius is tried again while it still finds groups. More finds groups that an earlier, larger group stood in the way of; each repeat is one more pass. |
| `rounds` | `5` | The rounds of assignment and merging per pass. More lets centres settle further in overlapping data; each round compares every ungrouped point with every centre. |

Memory: the vectors are never copied as a whole, through the layer or without it, and 32-bit
rows are used as they are. Items are read 1,024 rows at a time and widened to 64-bit floats
for the arithmetic. A threshold pass compares a chunk only with the first points of the
cells, in blocks of two million distances. Beside the input the engine holds one array of
64-bit sums, one row per group being settled, a few whole numbers per item, and blocks of a
fixed size. It never holds a second set of sums, nor the centres beside the sums: a distance
is the product with a sum divided by the sum's length.

The merge step holds no matrix of groups by groups and remembers nothing about a refusal. With
`G` groups it reads the distances between centres a block of rows at a time, and one more row
for a group after each merge it takes part in. There are fewer than `G` merges, so that is
fewer than `3 * G * G` comparisons of two centres in one step.
Whether a merged group would meet the bound is asked of at most 64 partners at once.

Measured with `tests/measure_engine.py`: 100,000 vectors of 384 dimensions as 32-bit floats
(154 MB), bound 0.3, in a container limited to 512 MiB with no swap, 24 processors visible and
one thread used. "Through `run`" is the layer's `run` from an empty state; "engine alone" is
the engine called with an `EngineRequest`.

| Case | Option | Through `run` | Engine alone |
| --- | --- | --- | --- |
| A seeded mixture: 400 clusters of very different sizes, 20,000 noise items | none | 315 MiB, 8 s | 293 MiB, 8 s |
| Noise alone: 100,000 items, no two of them a group | `--clusters 0` | 314 MiB, 44 s | 292 MiB, 43 s |
| Many groups: 50,000 groups of two | `--pairs` | 419 MiB, 220 s | 393 MiB, 201 s |

Each figure is the peak resident memory of the whole process (the interpreter and numpy, the
input, the grouping and, through `run`, the new state) and the wall time of the grouping. In
the first row all 400 clusters came back whole and no noise item was grouped; in the last,
all 50,000 pairs. To repeat a row, in an image built from this folder:

```
docker build --file check.Dockerfile --tag themes-measure .
docker run --rm --network none --memory 512m --memory-swap 512m themes-measure \
    python tests/measure_engine.py [--clusters 0 | --pairs] [--engine-only]
```

The check runs two of them on 20,000 vectors through `run`. Each ceiling is the peak measured
for that case plus 40 MiB, so that a runner which differs by that much still passes.

| Step | Peak | Ceiling | Catches | Does not catch |
| --- | --- | --- | --- | --- |
| The mixture, 80 groups | 157 MiB | 197 MiB | A copy of all the vectors as 64-bit floats (measured 214 MiB) | Anything kept per group: there are too few groups |
| `--pairs`, 10,000 groups | 167 MiB | 207 MiB | A matrix of groups by groups (measured 908 MiB) and the 64-bit copy (223 MiB) | One more array of group sums (measured 174 MiB) |

One more array of group sums is 30 MiB at this size, less than the headroom, so neither step
fails on it. It shows only in the measurement at full size, where it is 154 MB.

What it does badly:

- An item exactly at the bound can fall either way. A distance that equals the bound to
  within the rounding of a sum or a product is within it in one run and outside it in a run
  that reads the same rows in blocks of another size.
- Clusters wider than the bound. Only the core within the bound is one group; the rest comes
  back as smaller groups or is left out.
- Clusters of very different density. One bound serves all: a tight cluster next to another,
  close enough that both fit within the bound of one centre, comes back as one group with it.
- Chains. A long run of items in which each is near the next is cut into pieces of the width
  of the bound, at places the order of ids decides.
- Small loose groups. Three or four items near the bound from their centre are often left
  out, because each is measured against the centre of the few others.
- Noise and many groups cost time. An item that joins no cell is compared with every cell
  before it, and every item with every centre in each round, so both grow with the square
  of the number of items when most are noise or groups are very small. Memory does not.
- Overlapping groups cost time too: a group asks each centre within the bound of its own
  whether the two may merge, until one may.
- Many themes cost memory in the state, not in the engine: a theme's sum is one 64-bit float
  per dimension, so 50,000 themes of 384 dimensions are 154 MB.

The three engines on two seeded mixtures of 3,000 items (30 clusters, 600 noise items, bound
0.3), from `tests/compare_engines.py`. The plain engine is told the true number of clusters.
"Outside the bound" counts grouped items farther than the bound from their group's centre.
The standard engine's seconds include compiling its code on the first call.

| Dimensions | Engine | Groups | Clustered items recovered | Noise items grouped | Items outside the bound | Seconds |
| --- | --- | --- | --- | --- | --- | --- |
| 384 | plain | 30 | 1.000 | 600 | 1269 | 0.1 |
| 384 | standard | 30 | 0.999 | 525 | 526 | 10.2 |
| 384 | own | 30 | 1.000 | 0 | 0 | 0.1 |
| 24 | plain | 30 | 0.982 | 600 | 707 | 0.0 |
| 24 | standard | 31 | 1.000 | 451 | 452 | 2.9 |
| 24 | own | 36 | 0.995 | 11 | 0 | 0.0 |

The mixtures are made of round clusters no wider than the bound, which is the case the
package's own engine is built for. They say nothing about data of another shape.

## What repeats

With the plain engine or the package's own, the same state, items, settings and rules give
the same result, byte for byte in `to_json()`, twice in one process and in two processes.

- Input order does not matter: ids are sorted first (by Unicode code point), and that order
  decides every tie.
- Nothing is sampled and nothing is projected at random. k-means starts from fixed points:
  the most central item, then each time the item farthest from those chosen.
- Numeric work runs on one thread, because the thread count changes floating-point sums. The
  limit is process-wide, so numeric sections also take one process-wide lock: runs started
  from several threads take turns, and none can lift another's limit. The plain engine takes
  the limit again once scikit-learn is loaded, because a limit set before does not reach the
  thread pools a library brings with it; its first call then counts as its later ones do.
- New theme ids come from the member ids, never from a counter or a clock.

This holds on one machine with one set of installed versions. Another processor or another
build of numpy or scikit-learn may round differently.

The package's own engine has no seed. It sorts by id itself, so a direct caller may pass the
items in any order. Its arithmetic is in 64-bit floats whatever the input, on one thread.

No decision of that engine hangs on the last bits of a product. Sums are plain additions in a
fixed order. Every other number that decides something is compared in one of three ways: with
a threshold, where a distance within `1e-12` of it counts as within; as the nearest of
several, where distances within `1e-12` of the smallest are equal and the smaller id or the
earlier group wins; or as an order of partners to merge with, where distances closer than
`1e-12` to the next one are one distance and the earlier group goes first. Two builds of the
linear-algebra library that round a product differently, by parts in `1e16`, then agree.

What is tested: an input on which two distances are equal in exact arithmetic and two
kernels of the library round them apart, a case with rules, and two mixtures of 1,500 items
give the same output under each of the library's kernels that the test machine can run (of
Nehalem, Sandy Bridge, Haswell and Skylake-X). What remains possible: a distance that differs
from a threshold, or from the distance next to it, by `1e-12` to within the rounding of a
product falls on one side with one build and on the other with another, and so does a sum
whose length lies that close to the floor of `1e-9` per member. Nothing rules that out, and
another processor family, another build of numpy and a later version of numpy are not tested.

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

- The other two engines without a copy. Each is handed its items as 64-bit floats, so a run
  with one of them holds the vectors twice over, as before.
- A promise of the same bytes on another processor family or another build of numpy. "What
  repeats" says what is tested and what remains possible.
- For the package's own engine: a bound per group, for data whose clusters differ much in
  width, and an index for the threshold pass, for data that is mostly noise.
- A way to choose the number of groups for the plain engine from the bound.
- Split suggestions for a theme's old members: the package holds no vectors of old items, so
  a run suggests a split only from the groups it saw.
- Theme names and descriptions, which need a language model and belong to the caller.

## Development

From the repository root, `bash scripts/check_themes.sh` builds an image from this folder
alone and runs ruff, mypy in strict mode and pytest inside it, with no network. It then runs
`tests/measure_engine.py` twice on 20,000 vectors under a memory limit. The image installs only
wheels whose hashes are listed in `requirements/`. Setting `CHECK_THEMES_EXTRA=1` also builds
an image with the extra and runs the tests marked `bertopic`. A plain `pytest` skips those
tests when the extra is not installed, and `pytest -m "not scale"` leaves out the large tests.

`tests/test_engine_contract.py` holds the tests every engine passes through the layer. The
measurement at full size is run by hand; the commands are with the figures above.
