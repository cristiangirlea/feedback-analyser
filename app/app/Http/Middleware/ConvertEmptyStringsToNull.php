<?php

namespace App\Http\Middleware;

use App\Comments\CommentFilter;
use Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull as Framework;
use Illuminate\Support\Str;

/** The framework's conversion of empty strings to null, except for the fields a filter reads exactly as sent. */
final class ConvertEmptyStringsToNull extends Framework
{
    /**
     * @param  string  $key
     * @param  mixed  $value
     * @return mixed
     */
    protected function transform($key, $value)
    {
        return Str::is(CommentFilter::AS_SENT, $key) ? $value : parent::transform($key, $value);
    }
}
