"""Checks of settings and inputs by exact type and range, before anything uses them."""

import math

from .errors import InputError

# The largest seed numpy's seeded generator, and so scikit-learn, accepts.
MAX_SEED = 2**32 - 1


def whole(value: object, what: str, *, minimum: int, maximum: int | None = None) -> int:
    """An int, not a bool and not a float that happens to be whole."""
    if type(value) is not int or value < minimum:
        raise InputError(f"{what} must be a whole number of at least {minimum}, not {value!r}")
    if maximum is not None and value > maximum:
        raise InputError(f"{what} must be at most {maximum}, not {value!r}")
    return value


def real(value: object, what: str) -> float:
    """A finite int or float, not a bool."""
    if isinstance(value, bool) or not isinstance(value, int | float):
        raise InputError(f"{what} must be a number, not {value!r}")
    try:
        number = float(value)
    except OverflowError as err:
        raise InputError(f"{what} is too large") from err
    if not math.isfinite(number):
        raise InputError(f"{what} must be finite, not {value!r}")
    return number


def name(value: object, what: str) -> str:
    if not isinstance(value, str) or not value:
        raise InputError(f"{what} must be a non-empty string, not {value!r}")
    try:
        value.encode("utf-8")
    except UnicodeEncodeError as err:
        raise InputError(f"{what} must be text that can be written, not {value!r}") from err
    return value
