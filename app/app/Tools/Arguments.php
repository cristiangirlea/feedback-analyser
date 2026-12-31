<?php

namespace App\Tools;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class Arguments
{
    public const string DATE = 'required|string|date_format:Y-m-d|not_regex:/^0000-/';

    public const string ID = 'required|integer:strict|between:1,999999999999999999';

    /**
     * @param  array<array-key, mixed>  $arguments
     * @param  array<string, string>  $rules
     */
    public static function check(array $arguments, array $rules, string $prefix = ''): void
    {
        foreach ($arguments as $key => $value) {
            if (! isset($rules[$key])) {
                self::refuse($prefix.$key);
            }
        }
        $validator = Validator::make($arguments, array_map(fn (string $rule) => 'bail|'.$rule, $rules));
        if ($validator->fails()) {
            self::refuse($prefix.(string) array_key_first($validator->errors()->messages()));
        }
    }

    public static function refuse(string $field): never
    {
        throw ValidationException::withMessages([$field => ['Invalid field.']]);
    }
}
