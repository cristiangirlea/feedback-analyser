<?php

namespace App\Investigations;

use App\Bridge\BridgeCalls;
use App\Models\AgentRun;
use App\Models\AgentRunToken;
use App\Models\Comment;
use App\Models\Draft;
use App\Support\Secret;
use App\Themes\ThemeName;

final class Brief
{
    /**
     * Only a draft has paragraphs, so its line breaks are taken as spaces here.
     *
     * @phpstan-assert-if-true =string $value
     */
    public static function text(mixed $value): bool
    {
        return is_string($value) && ThemeName::valid(str_replace("\n", ' ', $value), 1200) && ! BridgeCalls::blank($value);
    }

    private static function clean(mixed $value, int $size): bool
    {
        return is_string($value) && ThemeName::valid($value, $size) && ! BridgeCalls::blank($value)
            && preg_match(Secret::ANYWHERE, $value) === 0
            && preg_match('~@|://|\b(?:https?|mailto|ftp|tel|sms|file|data|javascript):(?=\S)|\]\s*\(|www\.|[\w-]+[.\x{2024}](?:[^\W\d_]{2,}|xn--[\w-]+)\b|[\w-]+[\x{3002}\x{ff0e}\x{ff61}][a-z]{2,}|(?:\d+\.){3}\d+~iu', $value) === 0;
    }

    private static function counts(mixed $row, bool $period): bool
    {
        if (! is_array($row) || count($row) !== ($period ? 7 : 3)) {
            return false;
        }
        foreach (['mentions', 'negative', 'mixed'] as $name) {
            if (! is_int($row[$name] ?? null) || $row[$name] < 0) {
                return false;
            }
        }
        if ($row['mentions'] < $row['negative'] + $row['mixed']) {
            return false;
        }
        if (! $period) {
            return true;
        }
        foreach (['from', 'to'] as $field) {
            $day = $row[$field] ?? null;
            if (! is_string($day) || ! preg_match('/^\d{4}-\d\d-\d\d$/D', $day)
                || ! checkdate((int) substr($day, 5, 2), (int) substr($day, 8), (int) substr($day, 0, 4))) {
                return false;
            }
        }

        return $row['from'] <= $row['to'] && is_int($row['comments'] ?? null)
            && $row['comments'] >= $row['mentions'] && array_key_exists('share', $row)
            && ($row['comments'] === 0 ? $row['share'] === null :
                ((is_int($row['share']) || is_float($row['share'])) && abs($row['share'] - $row['mentions'] / $row['comments']) < 0.0000001));
    }

    private static function figures(mixed $figures): bool
    {
        if (! is_array($figures) || ! self::counts($figures['first'] ?? null, true)
            || ! self::counts($figures['second'] ?? null, true) || $figures['first']['to'] >= $figures['second']['from']) {
            return false;
        }
        unset($figures['first'], $figures['second']);

        return self::counts($figures, false);
    }

    public static function store(AgentRun $run, mixed $brief): bool
    {
        if (! is_array($brief) || count($brief) !== 7 || ! is_bool($brief['doubt'] ?? null) || ! self::clean($brief['changed'] ?? null, 360)
            || ! self::clean($brief['cause_guess'] ?? null, 300) || ! self::text($brief['text'] ?? null) || ! self::clean(str_replace("\n", ' ', $brief['text']), 1200)
            || ! in_array($brief['type'] ?? null, ['reply_template', 'internal_ticket', 'help_article'], true)
            || ! self::figures($brief['figures'] ?? null)) {
            return false;
        }

        $rows = $brief['evidence'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) < 2 || count($rows) > 6) {
            return false;
        }

        $ids = [];
        foreach ($rows as $row) {
            if (! is_array($row) || count($row) !== 2 || ! is_int($row['comment_id'] ?? null) || $row['comment_id'] <= 0
                || ! is_string($row['quote'] ?? null) || BridgeCalls::blank($row['quote']) || mb_strlen($row['quote'], 'UTF-8') > 200) {
                return false;
            }
            $ids[$row['comment_id']] = true;
        }
        if (count($ids) < 2) {
            return false;
        }

        // Compare a bare secret against the stored digests without retaining the submitted token.
        $text = implode(' ', [$brief['changed'], $brief['cause_guess'], $brief['text'], ...array_column($rows, 'quote')]);
        if (preg_match_all('/(?=([a-zA-Z0-9]{'.Secret::SECRET_LENGTH.'}))/', $text, $matches)) {
            foreach (AgentRunToken::query()->where('agent_run_id', $run->id)->get() as $token) {
                foreach ($matches[1] as $part) {
                    if (Secret::matches($token->token_hash, Secret::RUN.'_'.$token->prefix.'_'.$part)) {
                        return false;
                    }
                }
            }
        }

        $comments = Comment::query()->whereKey(array_keys($ids))->orderBy('id')->sharedLock()->pluck('masked_text', 'id');
        foreach ($rows as $row) {
            if (! str_contains($comments->get($row['comment_id'], ''), $row['quote'])) {
                return false;
            }
        }

        $draft = Draft::query()->create([
            'agent_run_id' => $run->id, 'type' => $brief['type'], 'text' => $brief['text'],
            'evidence_ids' => array_keys($ids), 'brief' => array_diff_key($brief, ['type' => true, 'text' => true]),
            'status' => 'pending',
        ]);

        return $draft->exists;
    }
}
