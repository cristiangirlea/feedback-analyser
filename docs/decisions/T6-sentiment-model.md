# T6: The sentiment model

Status: Decided by measurement, 2026-12-05
Date: 2026-12-05

## Decision

The classify task uses `cardiffnlp/twitter-roberta-base-sentiment-latest`, run from an int8 ONNX
file, pinned below. The choice is conditional on the caveats below, which stay open.

## What was found

Method:

- The sample is fixed by seed 20261205: 1,000 sentences from UCI Sentiment Labelled Sentences
  (`E2-sentence`) and 1,000 reviews from amazon_polarity, test split (`E2-review`), the two sets
  pinned in `docs/data.md` for the sentiment experiment. The sample is balanced. Both sets are
  binary, and no licensed three-class set exists.
- ONNX Runtime 1.32.0 on the CPU, batch size 32, one and four threads.
- A "neutral" answer on this binary data counts as wrong.
- The reference is the local language model, a 26B model, on 200 items of the same sample, with
  thinking off and JSON Schema output.
- The bar, fixed before the run: macro F1 within 5 points of the language model on those 200 items.

In the first table, "s / r" is sentences / reviews.

| Model | Licence on the card | int8 ONNX | Macro F1 s / r | Neutral rate s / r | Texts/s, 1 thread | Texts/s, 4 threads | Peak memory |
| --- | --- | --- | --- | --- | --- | --- | --- |
| cardiffnlp/twitter-roberta-base-sentiment-latest (3 classes) | cc-by-4.0 | 120.07 MiB | 90.6 / 91.0 | 11.7% / 9.1% | 60.6 / 10.9 | 171.8 / 23.2 | 817 MiB |
| distilbert-base-uncased-finetuned-sst-2-english (2 classes) | Apache-2.0 | 64.25 MiB | 91.3 / 90.8 | none | 112.8 / 13.9 | 245.3 / 32.4 | 966 MiB |
| lxyuan/distilbert-base-multilingual-cased-sentiments-student (3 classes) | apache-2.0 | 129.66 MiB, over the cap | 76.3 / 82.1 | 8.0% / 2.1% | 103.2 / 15.4 | 251.2 / 31.4 | 1,250 MiB |

On the 200 reference items:

| | Macro F1 | Sentences (100) | Reviews (100) | Gap | Bar |
| --- | --- | --- | --- | --- | --- |
| Language model | 96.5 | 97.0 | 95.9 | | |
| RoBERTa | 92.4 | 94.8 | 89.8 | 4.1 | passes |
| DistilBERT SST-2 | 90.5 | 93.0 | 88.0 | 6.0 | fails |
| Multilingual student | 80.3 | 83.6 | 77.1 | 16.1 | fails |

## The pin

- Model: `cardiffnlp/twitter-roberta-base-sentiment-latest`, revision
  `3216a57f2a0d9c45a2e6c20157c20c49fb4bf9c7`.
- ONNX file: repository `Xenova/twitter-roberta-base-sentiment-latest`, revision
  `f3ec4d0925f90c3ca7ee7814f52d6ee7cf180445`, path `onnx/model_quantized.onnx`.
- Size: 125,905,426 bytes.
- SHA-256: `046f7e4cc46b399558fa9b2de966f6b0d42c69e4b01f582bfb4099b01a0bb5d7`.

The same pin is in `eval/pins/models.json`.

## Caveats

- **Reviews alone miss the bar** (gap 6.0 on 100 reviews). The pass holds on the 200 items
  together, as the bar was written, with 0.9 points of headroom, which is inside sampling noise.
- **The neutral class is unmeasured.** Neither set has neutral labels. The model's losses here are
  its neutral answers; when it commits, precision is 0.95 to 0.98.
- **The ONNX file is a third-party conversion** whose own card states no licence. The int8 file was
  not compared with its fp32 original. An own export and quantisation from the original weights is
  planned together with the bridge's classify task, and would remove this dependence.
- **Training data:** the TweetEval sentiment subset is CC BY 3.0 plus the platform's terms.
- **Throughput** is one timed pass per configuration, with no repeats.

## What this changes in the build

- The classify task uses this pin: the model revision and the ONNX file's revision, size and
  SHA-256 above.
- Results for sentences and reviews are reported separately; a pooled figure, as the bar above
  uses, is shown only beside them.
- Neither pinned set has neutral labels, and no public three-class set under a usable licence was
  found (`docs/data.md`), so the neutral class is not reported from public data.

## Not tested

The neutral class; the int8 file against its fp32 original; an own export from the original
weights; repeated throughput passes.
