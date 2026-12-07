"""Small validators that name the file and the field in every error."""

from __future__ import annotations

import math
from collections.abc import Iterable
from decimal import Decimal
from typing import Any, NoReturn

from .errors import InputError

# Bounds on a number read from a thresholds or results file; every finite double fits.
MAX_DIGITS = 1000
MIN_EXPONENT = -400
MAX_EXPONENT = 308
MAX_NUMBER_CHARACTERS = 1100
# Up to this many zeros are written out when a number is shown; beyond it, an exponent.
PLAIN_ZEROS = 6
MAX_SEED = 2**64 - 1


def fail(source: str, message: str) -> NoReturn:
    raise InputError(f"{source}: {message}")


def as_object(
    value: Any, source: str, what: str, required: Iterable[str], optional: Iterable[str] = ()
) -> dict[str, Any]:
    if not isinstance(value, dict):
        fail(source, f"{what} must be an object")
    needed = list(required)
    allowed = {*needed, *optional}
    unknown = sorted(key for key in value if key not in allowed)
    if unknown:
        fail(source, f"{what} has an unknown field {unknown[0]!r}")
    missing = [key for key in needed if key not in value]
    if missing:
        fail(source, f"{what} has no field {missing[0]!r}")
    return value


def as_text(value: Any, source: str, what: str) -> str:
    if not isinstance(value, str) or not value:
        fail(source, f"{what} must be a non-empty string")
    # Control characters would break the tables of a results page.
    if any(ord(char) < 32 or ord(char) == 127 for char in value):
        fail(source, f"{what} holds a control character")
    return value


def as_int(value: Any, source: str, what: str, minimum: int) -> int:
    if isinstance(value, bool) or not isinstance(value, int):
        fail(source, f"{what} must be a whole number of at least {minimum}")
    # A whole number is held to the same digits and power of ten as any other number.
    as_decimal(value, source, what)
    if value < minimum:
        fail(source, f"{what} must be a whole number of at least {minimum}")
    return value


def as_seed(value: Any, source: str, what: str) -> int:
    """A seed in the one range the design, the runner and the readers all accept."""
    if isinstance(value, bool) or not isinstance(value, int):
        fail(source, f"{what} must be a whole number from 0 to {MAX_SEED}")
    as_decimal(value, source, what)
    if not 0 <= value <= MAX_SEED:
        fail(source, f"{what} must be a whole number from 0 to {MAX_SEED}")
    return value


def as_filled(value: Any, source: str, what: str) -> str:
    if not isinstance(value, str) or not value:
        fail(source, f"{what} must be a non-empty string")
    return value


class Written(Decimal):
    """A number read from a file, with the text it was written as."""

    text: str

    def __new__(cls, text: str) -> Written:
        if len(text) > MAX_NUMBER_CHARACTERS:
            raise ValueError(f"a number has more than {MAX_NUMBER_CHARACTERS} characters")
        number = super().__new__(cls, text)
        number.text = text
        return number


def as_decimal(value: Any, source: str, what: str) -> Decimal:
    """A number at its written value, within the stated bounds; a boolean is never a number."""
    if isinstance(value, bool) or not isinstance(value, int | float | Decimal):
        fail(source, f"{what} must be a number")
    if isinstance(value, float):
        if not math.isfinite(value):
            fail(source, f"{what} must be a finite number")
        # The shortest text that reads back as this float: what the runner writes for it.
        value = Written(repr(value))
    number = value if isinstance(value, Decimal) else Decimal(value)
    if not number.is_finite():
        fail(source, f"{what} must be a finite number")
    if len(number.as_tuple().digits) > MAX_DIGITS:
        fail(source, f"{what} has more than {MAX_DIGITS} digits")
    # Zero is held to the same exponents, so no number can ask for a long run of zeros.
    if not MIN_EXPONENT <= number.adjusted() <= MAX_EXPONENT:
        fail(source, f"{what} is out of range")
    return number


def show(number: Decimal) -> str:
    """A number without trailing zeros; a far exponent stays an exponent, never a run of zeros."""
    sign, digits, exponent = number.as_tuple()
    assert isinstance(exponent, int)
    text = "".join(str(digit) for digit in digits).lstrip("0")
    stripped = text.rstrip("0")
    exponent += len(text) - len(stripped)
    if not stripped:
        return "0"
    adjusted = exponent + len(stripped) - 1
    if 0 <= exponent <= PLAIN_ZEROS:
        body = stripped + "0" * exponent
    elif exponent < 0 <= adjusted:
        body = f"{stripped[: adjusted + 1]}.{stripped[adjusted + 1 :]}"
    elif exponent < 0 and adjusted >= -PLAIN_ZEROS:
        body = "0." + "0" * (-adjusted - 1) + stripped
    else:
        fraction = f".{stripped[1:]}" if len(stripped) > 1 else ""
        body = f"{stripped[0]}{fraction}e{adjusted}"
    return ("-" if sign else "") + body


def as_format(value: Any, source: str, expected: int) -> None:
    if type(value) is not int or value != expected:
        fail(source, f"format must be the whole number {expected}")


def as_string(value: Any, source: str, what: str) -> str:
    if not isinstance(value, str):
        fail(source, f"{what} must be a string")
    return value


def as_flag(value: Any, source: str, what: str) -> bool:
    if not isinstance(value, bool):
        fail(source, f"{what} must be true or false")
    return value


def as_list(value: Any, source: str, what: str) -> list[Any]:
    if not isinstance(value, list) or not value:
        fail(source, f"{what} must be a non-empty list")
    return value


def as_choice(value: Any, source: str, what: str, choices: tuple[str, ...]) -> str:
    if not isinstance(value, str) or value not in choices:
        fail(source, f"{what} must be one of {', '.join(choices)}")
    return value
