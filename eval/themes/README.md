# E4 theme grouping

Do themes match how people grouped the messages? Do they hold as items arrive?

Banking77 gives one category per message. These are banking questions with 77 intents.
See [data](../../docs/data.md) for credit and licence. Use the one-based CSV data row
as the number in train-1 or test-1. Hash the UTF-8 bytes of feedback-themes-407:
followed by the id with SHA-256. A first byte below 128 puts a train row in tuning.
The rest form comparison. Only --held-out reads test.csv. Exclude texts seen anywhere
in an earlier part, then texts above the sentiment character limit, blanks and exact
repeats after the first in file order. Count each exclusion. Embed each message as
one item using the app. No labels enter grouping.

Sort by the SHA-256 of feedback-themes-407:order: followed by the id. Divide into
five consecutive parts, giving earlier parts the extra items when needed. Run after
each part. Run again from empty in one pass. The feed supplies the decision figure.
The tool uses the themes package and its hash-pinned bertopic extra offline.

## Configurations

- Layer-own, layer-standard and layer-plain use the analyst's own, standard and
  bounded k-means engines with the package layer. Each call includes new and still
  unassigned items. Plain gets eight groups for each started 110 items. All layered
  runs use a minimum group size of three.
- App-own, app-standard and app-plain imitate the app's requests. Offer new items
  in feed order to existing themes alone. Then take the first waiting item and
  its nearest neighbours by cosine distance, breaking ties in feed order. Each
  request gets eight groups and 239,488 bytes. An item costs 2,112 bytes plus the
  JSON byte length of its first 8,192 code points for grouping. Charge 2,112 once
  for each distinct theme among the four nearest per item. Stop at the first item
  that would overflow. Only the selected themes enter that call. Recompute centres
  between calls. Use package ids for ties and its in-memory sums, without database
  rounding, concurrent changes, job limits or the app's 200-row read-ahead. Store
  edits in the full state. The partial call only receives unplaced items, so the
  edited members stay in their assigned themes.
- Standard uses BertopicEngine alone. Fit the first part and fit each later part
  separately, merging into the held model at one minus the layer-standard bound.
  Read the held model's topics in fitted document order, without an embedding model.
  The adapter skips a merge for an all-outlier fit. Those items stay unassigned.
  A merge can map a new topic to the held model's outlier label. This counts as
  unassigned and can raise the unassigned share.
- Kmeans-own, kmeans-standard and kmeans-plain fit unbounded KMeansEngine from an
  empty state on all items so far with the corresponding layer's occupied count.
  Kmeans-app-own, kmeans-app-standard and kmeans-app-plain use the corresponding
  app counts. The minimum size is one so every item is placed. A zero count requires
  one group since a nonempty partition needs at least one. Coincident vectors can
  yield fewer occupied groups than requested.

## Tuning and comparison

The tune command uses only tuning. For each layered or app configuration, try 0.15
through 0.70 in steps of 0.05. Take the highest feed V-measure with at most 154
occupied themes, twice the number of categories. Break ties by smaller bound.
If none qualifies, take the fewest themes and then the smaller bound. The tuning
file gives every trial's V-measure, purity, unassigned share and theme count, the
chosen bounds and any fallback. Tuning.md marks the chosen row for each system
and identifies a fallback. Comparison requires this file and never tunes.
The script saves validated tuning before scoring. A fresh run tunes again unless
a maintainer passes --bounds FILE for development. The input and first embedding
file must match the saved hashes, and the embedding model the one of the run. The
record gives the tuning hash, whether the maintainer reused it, and the commit and
tool image that made it. --held-out uses the tuning of the published comparison.

Feed and once each score V-measure, homogeneity, completeness, purity and unassigned
share. Homogeneity measures whether themes contain one category. Completeness measures
whether each category stays together. V-measure is their harmonic mean. For these
three measures all unassigned items form one group. Purity counts each theme's
largest category over all items, with unassigned items counted as wrong. The
unassigned share counts items left out. Each system subtracts its paired k-means
baseline, with standard using kmeans-standard-alone at its own occupied count. Also subtract layer-standard from
layer-own and app-standard from app-own. Intervals resample items in pairs. They
describe the fixed partitions, without refitting or retuning. A resample repeats some items,
so a V-measure can lie just outside its own percentile interval. Intent agreement
does not establish that a theme is useful to a person.
Labels.csv gives each id and category once, then one column per design and system.
An empty cell means unassigned. For every system except standard the number is the zero-based
index of the original theme id in the column's theme_ids list in record.json.
The scorer uses the same codes as the CSV. The sample uses the original ids. The evaluation package checks each item's reference
and group for both page and gate. Feed-results.json.gz and once-results.json.gz
therefore retain the full compact JSON. Decompress them before using either command.
The published files contain no messages.

## Feed checks

Feed.json and feed.md give occupied theme counts, wall seconds for the feed,
stability, repeatability and edit counts. Stability divides the number ending in
their first theme by the number ever placed. It is absent when no item was placed.
For layer-* and app-* it is 1 by construction because the layer never moves a
placed item. It only distinguishes the other configurations. Before timing the
feed, fit each engine once on invented vectors to load its libraries.
For the methods without a layer, pair successive partitions first. Repeatability
runs the feed again in a new process and counts equal placements after pairing,
including items unassigned both times. Pair occupied groups one to one by maximum
total overlap, with sorted ids and the pinned assignment solver resolving ties.
Unassigned items stay separate from the pairing.

For the edit feed, after part two, take up to seven merges, seven splits and six
moves in that order. Use the most frequent category, breaking ties by category name.
Merge pairs with the same leading category in descending combined size, then by
ids. Split the two leading categories into their own themes, leaving other items
where they were. Take the largest second category first, then the theme id. Move
an item to the largest theme led by its category from one led by another category,
in descending target size, then target id and item id. No theme takes part twice.
Skip and count refused edits and try the next candidate. The layer stores the
package's edit rules. Other methods change the labels and continue their fits.
K-means uses the counts from the corresponding unedited feed. For standard, the
held model replaces an edited label at its next merge, so edits cannot normally hold.

At the end a merge holds if a strict majority of each side shares one occupied
theme. A split holds if the sides' most frequent destinations differ, with
unassigned counted as a destination and ties resolved by id, unassigned first.
A move holds if its item is in the theme holding a strict majority of the target's
former members. The table gives held over made, including shortfalls, and refusals.
These edits use reference labels and do not estimate how people would edit a board.

A kind of edit without two suitable themes has no candidates and shows 0/0.

## The app's default

The app keeps the plain engine under the stable layer, with the bound of 0.30 tuned for
app-plain. Two rules were set before the run, and they point to different engines.

- The one published in the [design](../../docs/design.md), section 11, compares own with
  standard under the same layer. Own minus standard is 0.024 (0.016 to 0.033) in layer-*
  and 0.175 (0.162 to 0.180) in app-*. This rule alone picks own.
- The other was kept outside this repository, so its date cannot be verified here. An
  engine must have a V-measure above that of k-means at the same number of groups, with
  the interval of the paired difference above zero. Otherwise the default is plain.
  Requiring this in app-*, the size of the app's requests, as well as in layer-* was our
  own addition, also made before the run. No engine meets it in app-*. Without the
  addition layer-standard would be the only engine to meet it, at 0.018 (0.012 to 0.026),
  and this rule would pick standard.

The second rule decides, so the default did not change. It was added to the design after
the run. The stable layer stays in either case: it keeps each item in its theme and holds
a person's edits.

## Hand reading

Pass --sample followed by a configuration to the development script. The sample
uses the comparison feed. To make it later, build the tool's image from the checkout
and give it the published comparison and the data directory with the pinned train.csv,
both as absolute paths. Add --limit with the recorded limit if it differs from 1020.

```sh
docker build --build-context evaluation=packages/evaluation --build-context themes=packages/themes \
  --build-context analyst=analyst --tag feedback-themes-sample eval
docker run --rm --network none -v "$RESULTS:/results" -v "$DATA:/data:ro" feedback-themes-sample \
  python experiments.py sample themes --group comparison --system layer-own --results /results
```

This checks the prepared items and labels against the record and writes the page
and key in the comparison's sample directory. Take up to ten themes with at least 20 items, ordered
by SHA-256 of feedback-themes-407:sample: and the theme id. Take 20 items each
by feedback-themes-407:sample:item: and item id. Sample.md gives the package's
ten keywords, the messages, blanks for yes or no and space for a description.
Key.jsonl gives the ids and categories separately. Keep the key away from the
reader. These selected messages carry the Banking77 credit and CC BY 4.0 link.
Keep the sample and key outside version control.
