<?php

namespace App\Imports;

use RuntimeException;

/** An upload that cannot be read as a whole. The message is one of the codes below and nothing from the file. */
final class UploadUnavailable extends RuntimeException
{
    // Gone, changed since it was uploaded, or larger than a file may be.
    public const string NO_UPLOAD = 'upload_missing';

    public const string NO_MAPPING = 'no_mapping';

    // Not a CSV or JSON text file, by its own first bytes.
    public const string NOT_TEXT = 'not_text';

    // Larger than a file may be.
    public const string TOO_LARGE = 'too_large';

    // No first record, or names that are empty or repeat.
    public const string NO_COLUMNS = 'no_columns';

    public const string TOO_MANY_COLUMNS = 'too_many_columns';

    // A column name that is too long or holds a control character: it may be text, not a name.
    public const string NAME_INVALID = 'column_name_invalid';

    public const string INVALID_JSON = 'invalid_json';

    // Two delimiters split the first records of a CSV file equally well.
    public const string DELIMITER_UNCLEAR = 'delimiter_unclear';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
