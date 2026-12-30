<?php

namespace App\Themes;

use App\Bridge\BridgeCalls;

final class ThemeName
{
    public static function valid(mixed $value, int $limit = 80): bool
    {
        return is_string($value) && mb_strlen($value, 'UTF-8') <= $limit
            && ($limit !== 80 || ! BridgeCalls::blank($value))
            && preg_match('/[\p{Cc}\p{Cf}\p{Zl}\p{Zp}\x{034f}\x{115f}\x{1160}\x{17b4}\x{17b5}\x{180b}-\x{180f}\x{3164}\x{fe00}-\x{fe0f}\x{ffa0}\x{e0100}-\x{e01ef}]/u', $value) === 0;
    }

    /** @param array<mixed> $result
     * @param  list<string>  $ids
     * @return array{name: string, description: string, exemplars: list<string>, model?: string}|string
     */
    public static function answer(array $result, array $ids): array|string
    {
        if (count($result) === 1 && in_array($result['error'] ?? null, ['model_busy', 'model_not_configured', 'model_unreachable', 'model_refused', 'model_unavailable', 'model_slow', 'model_failed'], true)) {
            return $result['error'];
        }

        $examples = $result['exemplars'] ?? null;
        if (array_diff(array_keys($result), ['name', 'description', 'exemplars', 'model']) !== []
            || ! self::valid($result['name'] ?? null) || ! self::valid($result['description'] ?? null, 300)
            || ! is_array($examples) || ! array_is_list($examples) || $examples === [] || count($examples) > count($ids)) {
            return 'model_invalid_answer';
        }
        $seen = [];
        foreach ($examples as $id) {
            if (! is_string($id) || ! in_array($id, $ids, true) || isset($seen[$id])) {
                return 'model_invalid_answer';
            }
            $seen[$id] = true;
        }

        $model = $result['model'] ?? null;
        $answer = ['name' => trim($result['name']), 'description' => $result['description'], 'exemplars' => $examples];
        if (is_string($model) && preg_match('/\A[A-Za-z0-9][A-Za-z0-9._+-]{0,127}\z/', $model) === 1) {
            $answer['model'] = $model;
        }

        return $answer;
    }
}
