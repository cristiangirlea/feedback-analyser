"""Keywords: a class-based TF-IDF with a fixed tokeniser and stable order."""

import pytest

from stable_themes import InputError, class_keywords, theme_keywords, tokenise

ASSIGNMENTS = {"s1": "billing", "s2": "billing", "s3": "delivery", "s4": "delivery"}
TEXTS = {
    "s1": "The invoice from [NAME] was wrong, the INVOICE total too",
    "s2": "Refund the invoice please, [EMAIL] got no reply",
    "s3": "The parcel was late and the courier lost the parcel",
    "s4": "Late parcel again, [NAME] at the courier desk was kind",
    "s5": "This text has no theme",
}


def test_the_tokeniser_is_fixed() -> None:
    assert tokenise("Great PRODUCT, 2 days late; [PHONE_NUMBER] a ÉTÉ") == [
        "great",
        "product",
        "days",
        "late",
        "été",
    ]


def test_a_term_is_letters_only() -> None:
    # A superscript two is a numeral, not a letter, so it splits a term like any digit.
    assert tokenise("ab²cd a²x [NAME] x٣y ab٣cd") == ["ab", "cd", "ab", "cd"]


def test_mask_labels_are_never_keywords() -> None:
    keywords = theme_keywords(ASSIGNMENTS, TEXTS, top=50)
    terms = {keyword.term for group in keywords.values() for keyword in group}
    assert "invoice" in terms
    assert not terms & {"name", "email", "[name]", "[email]"}


def test_the_terms_of_a_theme_lead_its_keywords() -> None:
    keywords = theme_keywords(ASSIGNMENTS, TEXTS, top=1)
    assert [keyword.term for keyword in keywords["billing"]] == ["invoice"]
    assert [keyword.term for keyword in keywords["delivery"]] == ["parcel"]
    assert set(keywords) == {"billing", "delivery"}


def test_keywords_are_stable_whatever_the_order() -> None:
    backwards_texts = dict(reversed(list(TEXTS.items())))
    backwards_themes = dict(reversed(list(ASSIGNMENTS.items())))
    assert theme_keywords(backwards_themes, backwards_texts) == theme_keywords(ASSIGNMENTS, TEXTS)


def test_ties_are_ordered_by_term() -> None:
    keywords = class_keywords({"one": ["pear apple fig"], "two": ["plum"]})
    assert [keyword.term for keyword in keywords["one"]] == ["apple", "fig", "pear"]
    assert len({keyword.weight for keyword in keywords["one"]}) == 1


def test_stop_words_and_empty_classes() -> None:
    keywords = class_keywords({"one": ["the cat"], "two": ["[NAME] 42"]}, stop_words=["The"])
    assert [keyword.term for keyword in keywords["one"]] == ["cat"]
    assert keywords["two"] == ()


def test_top_must_be_positive() -> None:
    with pytest.raises(InputError):
        class_keywords({"one": ["text"]}, top=0)


def test_optional_length_before_ranking() -> None:
    texts = {"one": [("ß" * 33 + " ") * 2 + "parcel"]}
    assert class_keywords(texts, top=1)["one"][0].term == "ss" * 33
    assert class_keywords(texts, top=1, max_length=64)["one"][0].term == "parcel"
