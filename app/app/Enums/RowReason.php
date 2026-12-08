<?php

namespace App\Enums;

/** Why a line was quarantined: a code, never words about the line. */
enum RowReason: string
{
    case MalformedRow = 'malformed_row';
    case InvalidEncoding = 'invalid_encoding';
    case MissingText = 'missing_text';
    case TextTooLong = 'text_too_long';
    case InvalidDate = 'invalid_date';
    case InvalidRating = 'invalid_rating';
    case LineTooLong = 'line_too_long';
    // Two properties of one JSON object that come to the same column name.
    case DuplicateColumn = 'duplicate_column';
    // The bridge's job for the text failed, or was lost, after the retries.
    case MaskFailed = 'mask_failed';
    // The bridge's job for the text ran out of time after the retries.
    case MaskTimedOut = 'mask_timed_out';
    // The bridge refused the text as a request it cannot take.
    case MaskRefused = 'mask_refused';
    // The bridge answered with something that is not a masking of the text.
    case MaskInvalidAnswer = 'mask_invalid_answer';
}
