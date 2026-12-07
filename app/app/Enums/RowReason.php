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
}
