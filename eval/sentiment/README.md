# E2 sentiment

How often does the classifier give the reference label? The sentences and reviews have
separate designs. The classifier receives each sentence as written, or the review title,
one line feed and the body. The UCI files use the source name and one-based line number
joined by a hyphen. The review ids use `review-` and the one-based row number.

Hash the UTF-8 bytes of `feedback-sentiment-401:` followed by the id with SHA-256.
The first byte below 128 gives development. The rest are held out. Within the requested
part, first exclude every held-out text that occurs anywhere in development, even
outside the sample. The record counts these rows separately as `in_development`.
Then exclude texts above the stage's character limit, then blanks, then exact repeats
after the first in source order. The record counts these exclusions. Take the 500 lowest
hashes per label in each set. The order of the sentence files is amazon_cells, imdb, yelp.

The labels are positive and negative. Neutral counts as wrong for the item's reference
class. Accuracy counts exact matches. Precision gives the share of a label's predictions
that match. Recall gives the share of its references found. Macro F1 averages the two
class F1 scores. These figures cover the balanced samples. They give no estimate of
neutral recall or of the path that combines segment labels. The language-model column
is absent unless the client's answers for the same input are supplied with their record,
which gives the model, its file hash, the prompt's hash and the request time.

The 40 reviewed comments in `gold/sentiment-robustness.jsonl` include neutral. Their
own results and counts by kind describe those cases alone. See [data](../../docs/data.md)
for attribution and the open points about the public sets.
