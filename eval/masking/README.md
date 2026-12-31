# E1 masking

Which planted values did masking miss? Which ordinary words did it replace?

`templates.json` gives the seed, 12 sentences, the invented names, example domains,
documentation addresses, reserved phone ranges and test cards and IBANs. Each template
takes five draws without replacement per type, giving 60 distinct sentences per type.
The 40 sentences without a plant cover dates, prices, order references, sizes, times
and percentages. These results are synthetic. The bridge's
sample and development set use only the people marked PER. The development set informed
the bridge's settings. Companies and places count as ordinary words.

Each plant is one item with its type as reference. Every letter and digit must fall within
a mask, regardless of its label. Otherwise the prediction is MISSED. Each run of letters
or digits outside the plants is a WORD. A mask over any part gives REPLACED. The item
suffix numbers the plants first, then the words, from one. The list in `missed.jsonl`
gives each missed value, its type, system and id.

Recall gives the share of each type fully covered and the share of words left alone.
Precision, accuracy and F1 have no meaning under this mapping. The comparison subtracts
the app's default minimum score results from those at 0.5. The figures cover these sentences
only. The intervals resample items, although words in one sentence are dependent.
A masked value can still leave information in its surroundings.
