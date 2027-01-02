# Public datasets

## What this page is

This page lists every public dataset the evaluation and the demo use. Each file is pinned from its
upstream source by URL, byte count, licence and SHA-256 in `eval/pins/datasets.json`.

A set is used only if its licence allows commercial use. A licence tag on a mirror is only the
uploader's claim, so each dataset's section says where its licence statement was read, on
2026-12-05, and whose statement it is.

## How to fetch and verify

```sh
python scripts/fetch_data.py fetch    # download every pinned file into eval/data/
python scripts/fetch_data.py verify   # check the manifest and every cached file's size and SHA-256
python scripts/fetch_data.py table --check docs/data.md   # check the table below against the manifest
```

`verify` never opens a network connection: it reads only the manifest and the cache. It reports an
absent file without failing; add `--require-all` to make it fail. `fetch` refuses any file whose
size or SHA-256 differs from the pin, and refuses redirects to anything but https. Both take
`--only ID` to work on one dataset. The cache directory is `eval/data/` (not tracked by git). Set
`FEEDBACK_DATA_DIR` or pass `--data-dir` to put it elsewhere. For one pinned file, use `--only ID --file NAME` with fetch or verify.

A maintainer adds a dataset by writing its entry with `bytes` and `sha256` set to `null`. Running
`python scripts/fetch_data.py pin --only ID` then downloads the files, records both values, and never
overwrites a pin that is already filled in. `table --write docs/data.md` regenerates the table
below.

## The pins

<!-- pins:start -->

| Dataset file | Use | Licence | Status | Bytes | SHA-256 | URL |
| --- | --- | --- | --- | --- | --- | --- |
| `bridge-ner-fixtures/ner-sample.json` | E1 | MIT | pinned | 8295 | `74988a31a7d6327fe5c9f48cc912dabedf792ef12021090ba8ba5cff5d3e98a6` | https://raw.githubusercontent.com/cristiangirlea/php-python-ai-bridge/571ea2093712f4cefb776a35b81ea8d0b8962659/tests/fixtures/ner-sample.json |
| `bridge-ner-fixtures/ner-dev.json` | E1 | MIT | pinned | 6717 | `c8bcde608b5a12b2aa0235eabfdf077004c5f95374dab915ac6c32ab25750754` | https://raw.githubusercontent.com/cristiangirlea/php-python-ai-bridge/571ea2093712f4cefb776a35b81ea8d0b8962659/tests/fixtures/ner-dev.json |
| `uci-sentiment-sentences/sentiment_labelled_sentences.zip` | E2-sentence | CC-BY-4.0 | open | 84188 | `afc26626d710899948693e1a61405dce197f57ffa719fa1130d346b4cc095343` | https://archive.ics.uci.edu/static/public/331/sentiment+labelled+sentences.zip |
| `amazon-polarity/test-00000-of-00001.parquet` | E2-review | Apache-2.0 | open | 117422360 | `65613cc6ec1ab30e19c4dcb8d8fa5612159d77bfa493704b4a9a9c167424992e` | https://huggingface.co/datasets/fancyzhx/amazon_polarity/resolve/9d9c45c18f8c3cf1b23a3c27917b60cbf28f3289/amazon_polarity/test-00000-of-00001.parquet |
| `mams-atsa/train.xml` | E3 | Apache-2.0 | pinned | 1641623 | `26ba39142b28169ebc80408294f4e27493bd1e127c6aa2e85ab4bc750bf8017a` | https://raw.githubusercontent.com/siat-nlp/MAMS-for-ABSA/cddcdb0f423b3fdb2c76b70744737abed3a00d17/data/MAMS-ATSA/raw/train.xml |
| `mams-atsa/val.xml` | E3 | Apache-2.0 | pinned | 195718 | `5b7d225e2f9482a3814f15aed04ff8323105171a47d22d9899d871c4e0ba86ca` | https://raw.githubusercontent.com/siat-nlp/MAMS-for-ABSA/cddcdb0f423b3fdb2c76b70744737abed3a00d17/data/MAMS-ATSA/raw/val.xml |
| `mams-atsa/test.xml` | E3 | Apache-2.0 | pinned | 196660 | `f1a5f53b785335e9c57a1f82b1415026f821040b9e9662a2e467d47a54f20aa9` | https://raw.githubusercontent.com/siat-nlp/MAMS-for-ABSA/cddcdb0f423b3fdb2c76b70744737abed3a00d17/data/MAMS-ATSA/raw/test.xml |
| `banking77/train.csv` | E4 | CC-BY-4.0 | pinned | 839073 | `b06e26ac675513959a63135f11b94ea7786ed02da65db93a5650d8838cbc664b` | https://raw.githubusercontent.com/PolyAI-LDN/task-specific-datasets/57ec275d8078af65b7731c2a98be812d844a6d6b/banking_data/train.csv |
| `banking77/test.csv` | E4 | CC-BY-4.0 | pinned | 239961 | `d12d6e3bc4c3103966ae786dc435913c0c563dfa328f5a3646d0e62cfeeb474d` | https://raw.githubusercontent.com/PolyAI-LDN/task-specific-datasets/57ec275d8078af65b7731c2a98be812d844a6d6b/banking_data/test.csv |
| `banking77/categories.json` | E4 | CC-BY-4.0 | pinned | 2036 | `53261da888122daf2d120d925458631d9619e15d82e56052e7a42e535ce32b63` | https://raw.githubusercontent.com/PolyAI-LDN/task-specific-datasets/57ec275d8078af65b7731c2a98be812d844a6d6b/banking_data/categories.json |
| `scifact/data.tar.gz` | E5 | CC-BY-4.0, ODC-By-1.0 | pinned | 3115079 | `11c621288d41ac144d29b13b0f8503b3820b7d6e8b1f6ff24dff335c196d76be` | https://scifact.s3-us-west-2.amazonaws.com/release/latest/data.tar.gz |
| `ragtruth/response.jsonl` | E6 | MIT | pinned | 21458735 | `e4c2e4ac24fff676d8984cc61c35d791612fadc58015335d97dd632375e18073` | https://raw.githubusercontent.com/ParticleMedia/RAGTruth/c103204b9ce28d6bbad859304bf30de72b8ed8fe/dataset/response.jsonl |
| `ragtruth/source_info.jsonl` | E6 | MIT | pinned | 15117971 | `0dffc26ea9f3c1c3d7c7e8336b56ef1646e3cec876edffcca3c9c624d12d578b` | https://raw.githubusercontent.com/ParticleMedia/RAGTruth/c103204b9ce28d6bbad859304bf30de72b8ed8fe/dataset/source_info.jsonl |
| `bitext-customer-support/Bitext_Sample_Customer_Support_Training_Dataset_27K_responses-v11.csv` | demo | CDLA-Sharing-1.0 | pinned | 19202474 | `6f81102b0100b97b8468eb04368033a23206bf1fde9d53500d5806ec1001a434` | https://huggingface.co/datasets/bitext/Bitext-customer-support-llm-chatbot-training-dataset/resolve/430d1a89bd93bd1fa23c16f29dd53e73f0087443/Bitext_Sample_Customer_Support_Training_Dataset_27K_responses-v11.csv |

<!-- pins:end -->

### Revisions

Where the host allows it, a file is fetched from a fixed revision: a commit on GitHub, a revision
on Hugging Face. Two sources have no revision in their URL. The UCI archive serves one static zip
per dataset, and SciFact's data archive sits under a `release/latest/` path. For both, the pinned
SHA-256 is the only guarantee of the content: if the file upstream changes, `fetch` fails and does
not accept different bytes.

## The datasets

### The bridge's labelled name samples

- **What it is:** two JSON files of short invented sentences, each with the people, companies and
  places in it: a sample whose figures the bridge publishes, and a development set. News-style,
  informal and terse registers.
- **Use:** E1, names: which of the people named in a sentence masking replaces.
- **Licence:** MIT: the LICENSE file of the bridge's repository
  (<https://github.com/cristiangirlea/php-python-ai-bridge>), which holds the files.
- **Attribution:** keep the MIT notice.
- **Caveat:** invented and small. The model's settings in the bridge were tuned on the development
  set, so its figures are shown apart from the sample's.

### UCI Sentiment Labelled Sentences

- **What it is:** 3,000 single sentences from product, film and restaurant reviews, each labelled
  positive (1) or negative (0). One zip of tab-separated text files, `sentence<TAB>label`.
- **Use:** E2, sentence level, as a two-class stand-in (see "Sentiment (E2): open").
- **Licence:** "Creative Commons Attribution 4.0 International (CC BY 4.0)", as stated on the
  dataset's page in the UCI Machine Learning Repository
  (<https://archive.ics.uci.edu/dataset/331/sentiment+labelled+sentences>).
- **Attribution:** credit the UCI Machine Learning Repository and the creators: Kotzias, Denil,
  de Freitas and Smyth, "From Group to Individual Labels using Deep Features", KDD 2015. Link to the
  licence.
- **Caveat:** two classes only, no neutral class, and no labels for whole reviews.

### amazon_polarity

- **What it is:** product reviews with a title, a body and a two-class label (0 negative,
  1 positive). Only the test split is pinned (one Parquet file; 400,000 reviews of the set's 4,000,000,
  as the dataset card states).
- **Use:** E2, review level, as a two-class stand-in (see "Sentiment (E2): open").
- **Licence:** "Apache License 2.0", as stated on the dataset author's own Hugging Face card
  (<https://huggingface.co/datasets/fancyzhx/amazon_polarity>). That statement is the dataset
  author's. The review text was written by the retailer's customers, and no statement from the
  retailer was found, so the rights in the review text are not verified.
- **Attribution:** keep the Apache-2.0 notice. Credit Zhang, Zhao and LeCun, "Character-level
  Convolutional Networks for Text Classification", NeurIPS 2015, and the review corpus they built
  on: McAuley and Leskovec, "Hidden Factors and Hidden Topics", RecSys 2013.
- **Caveat:** two classes only, with no neutral class.

### MAMS (ATSA)

- **What it is:** restaurant review sentences, each with several aspect terms, their character
  offsets and a polarity (positive, negative or neutral). The raw XML files for train, validation
  and test are pinned: 4,297, 500 and 500 sentences.
- **Use:** E3, aspect sentiment with offsets: the aspect terms and offsets are the targets, and
  polarity is scored per aspect. Development uses train.xml. Validation is unused.
  Only an explicit held-out run reads test.xml. Exclude texts seen anywhere in train
  from test. Take up to 1,000 lowest seeded hashes after exclusions in each part.
  See [aspect sentiment](../eval/aspects/README.md).
- **Licence:** "Apache-2.0 license": the LICENSE file of the authors' repository
  (<https://github.com/siat-nlp/MAMS-for-ABSA>), which is the authors' statement. The repository
  says it holds "the data and code"; there is no separate grant for the data, and the origin of the
  sentences is not verified.
- **Attribution:** keep the Apache-2.0 notice. Credit Jiang, Chen, Xu, Ao and Yang, "A Challenge
  Dataset and Effective Models for Aspect-Based Sentiment Analysis", EMNLP-IJCNLP 2019.
- **Caveat:** restaurants only.

### Banking77

- **What it is:** 13,083 short customer messages to a bank (10,003 train, 3,080 test), each with
  one of 77 intents. CSV files `text,category` plus the list of categories.
- **Use:** E4, grouping: the messages are grouped without their labels, and the intents are the
  reference. Split train.csv by the seeded hash of each row id into tuning and
  comparison. Only an explicit held-out run reads test.csv. Exclude texts seen
  anywhere in earlier parts. See [theme grouping](../eval/themes/README.md).
- **Licence:** Creative Commons Attribution 4.0 International: the LICENSE file of the authors'
  repository (<https://github.com/PolyAI-LDN/task-specific-datasets>), whose README says "The
  datasets shared on this repository are licensed under the license found in the LICENSE file".
- **Attribution:** credit Casanueva, Temčinas, Gerz, Henderson and Vulić, "Efficient Intent
  Detection with Dual Sentence Encoders", NLP4ConvAI 2020. Link to the licence.
- **Caveat:** these are questions, not feedback, and many intents are closely related.

### SciFact

- **What it is:** scientific claims with the research abstracts that support or refute them: a
  corpus of 5,183 abstracts and claim files in JSON Lines (809 training, 300 development and 300
  test claims), in one tar.gz archive.
- **Use:** E5, public retrieval set: the claims with evidence are the queries, and their evidence
  abstracts are the relevant documents. The relevance labels come from the `evidence` field of the
  training and development claims (809 and 300 claims). A claim's `cited_doc_ids` are not relevance
  labels, and the 300 test claims carry no labels.
- **Licence:** the authors' LICENSE.md (<https://github.com/allenai/scifact/blob/68b98a56d93e0f9da0d2aab4e6c3294699a0f72e/LICENSE.md>)
  releases the claims under CC BY 4.0 and the abstracts under ODC-By 1.0.
- **Attribution:** credit Wadden, Lin, Lo, Wang, van Zuylen, Cohan and Hajishirzi, "Fact or
  Fiction: Verifying Scientific Claims", EMNLP 2020. Link to both licences.
- **Caveat:** scientific text, not customer text. Retrieval figures on it measure the retrieval
  method, not how it behaves on feedback.

### RAGTruth

- **What it is:** 2,965 source passages and 17,790 model answers grounded in them, with 14,289
  spans that human annotators marked as unsupported. Two JSON Lines files: the responses with their
  labelled spans (`start`, `end`, `label_type`), and the source information.
- **Use:** E6, human faithfulness labels: the judge and its instructions are chosen on the training
  part, and its agreement with the human labels is reported on the test part.
- **Licence:** MIT License, "Copyright (c) 2023 Particle Media": the LICENSE file of the authors'
  repository (<https://github.com/ParticleMedia/RAGTruth>).
- **Attribution:** keep the MIT notice. Credit Niu et al., "RAGTruth: A Hallucination Corpus for
  Developing Trustworthy Retrieval-Augmented Language Models", ACL 2024.
- **Caveat:** the answers come from several models over news, question answering and data-to-text
  sources, not over customer feedback.

### Bitext customer support

- **What it is:** 26,872 customer support messages with replies, each with a category and an
  intent (27 intents in 11 categories, counted in the pinned file). One CSV file with the columns `instruction`, `category`,
  `intent`, `flags` and `response`.
- **Use:** the demo corpus of 10,000 or more items. `scripts/demo_seed.sh` loads a sample of it
  into a demo workspace through the app's import and masking (see `scripts/README.md`).
- **Licence:** `cdla-sharing-1.0` in the metadata of the publisher's own Hugging Face card
  (<https://huggingface.co/datasets/bitext/Bitext-customer-support-llm-chatbot-training-dataset>);
  the card body has no licence text.
- **Attribution:** credit Bitext as the publisher. Shared copies of the data carry the
  CDLA-Sharing-1.0 terms.
- **Caveat:** the text is synthetic, not written by customers. CDLA-Sharing-1.0 allows commercial
  use, but any copy of the data that is shared must keep the same terms.

## Sentiment (E2): open

No public set was found that has sentence labels and review labels in three classes (positive,
neutral, negative) under a licence that allows commercial use. The one set found with both levels
states no licence.

The working choice is two binary stand-ins: sentences from the UCI set and reviews from
amazon_polarity. They cannot measure the neutral class, which neither set has. They cannot measure
how sentence and review labels relate within one text either, because the two levels come from
different texts.

This stays open for a maintainer's decision. The alternative is a hand-labelled sample with both
levels and three classes. Both stand-ins carry the status `open` in the manifest.

## Looked for and not found, or rejected

| Set | Where it was read | Reason |
| --- | --- | --- |
| Täckström and McDonald fine-grained sentiment set | <https://github.com/oscartackstrom/sentence-sentiment-data> | No licence file; the README says only "freely used for any friendly purpose". |
| SST | <https://huggingface.co/datasets/stanfordnlp/sst> | The card states "License: unknown". |
| SST-5 | <https://huggingface.co/datasets/SetFit/sst5> | No licence stated on the page. |
| SemEval-2014 Task 4 | <https://alt.qcri.org/semeval2014/task4/index.php?id=data-and-tools> | No licence; fair-use wording only, with reference to the data providers' terms. |
| jakartaresearch/semeval-absa | <https://huggingface.co/datasets/jakartaresearch/semeval-absa> | Tag "cc-by-4.0" with "[More Information Needed]" in the card's licensing section; a re-upload of data whose upstream terms are fair-use wording only. |
| tomaarsen/setfit-absa-semeval-restaurants | <https://huggingface.co/datasets/tomaarsen/setfit-absa-semeval-restaurants> | No licence stated. |
| matthewfranglen/aste-v2 | <https://huggingface.co/datasets/matthewfranglen/aste-v2> | No licence tag or section. |
| CLINC150 | <https://huggingface.co/datasets/clinc/clinc_oos> | Tag "cc-by-3.0" with "[More Information Needed]" in the card; licence tag not confirmed upstream. |
| NFCorpus (BEIR copy) | <https://huggingface.co/datasets/BeIR/nfcorpus> | Tag "cc-by-sa-4.0" on the copy; licence not confirmed upstream. |
| FiQA (BEIR copy) | <https://huggingface.co/datasets/BeIR/fiqa> | Tag "cc-by-sa-4.0" on the copy; licence not confirmed upstream. |
| XSum Hallucination Annotations | <https://github.com/google-research-datasets/xsum_hallucination_annotations> | Annotations under CC BY 4.0, but the source articles are not in the repository and their terms were not read. |
| FRANK | <https://github.com/artidoro/frank> | MIT; not chosen: it covers news summaries. |
| TofuEval | <https://github.com/amazon-science/tofueval> | MIT-0, but the README says it "should not be used in training NLP models", and the source documents are not included. |
| HaluEval | <https://github.com/RUCAIBox/HaluEval> | MIT, but most pairs are generated hallucinations (synthetic labels); only a 5,000-item split has human judgements. |
| Yelp review_full | <https://huggingface.co/datasets/Yelp/yelp_review_full> | Tag "other", pointing to its own dataset agreement, which was not read. |
| Amazon Reviews 2023 | <https://huggingface.co/datasets/McAuley-Lab/Amazon-Reviews-2023> | No licence stated on the page. |
| Customer Support on Twitter | <https://www.kaggle.com/datasets/thoughtvector/customer-support-on-twitter> | The page could not be read, so its licence is unknown. |

### Used, with open points

| Set | Open point |
| --- | --- |
| amazon_polarity | Terms of the retailer for the review text: not verified. |
| MAMS (ATSA) | No separate data licence; origin of the sentences: not verified. |

## Held-out use

For masking and sentiment, release figures use a split defined by a published rule over item ids, described with each
experiment's design.

E2 uses the development part by default. A maintainer requests the held-out part by name
for release figures. The [sentiment design](../eval/sentiment/README.md) gives the seed,
id rule and exclusions. The 40 reviewed comments in the robustness set have three labels
and a kind per comment. Their counts and scores stand apart from both public sets.

The [question set](../eval/questions/README.md) uses the pinned amazon_polarity test
file. A maintainer splits each kind with a private key and publishes only the development
items, counts and keyed digests. The held-out questions and key stay outside the checkout.
Language models wrote and checked the first set, its blind sample included.
The [retrieval experiment](../eval/retrieval/README.md) pairs these splits with SciFact training claims for development and development claims for held-out use.

E3 uses train.xml for development and test.xml only with --held-out. E4 tunes and
compares on separate parts of train.csv. A held-out run uses the saved bounds on
test.csv. These runs fetch and verify only the files they use.

The UCI sentences use [CC BY 4.0](https://creativecommons.org/licenses/by/4.0/).
