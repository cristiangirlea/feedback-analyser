<?php

namespace App\Investigations;

use App\Bridge\BridgeCalls;
use App\Enums\AgentRunStatus as Status;
use App\Models\AgentRun;
use App\Models\AgentRunToken;
use App\Models\Comment;
use App\Models\Draft;
use App\Support\Secret;
use App\Themes\Mentions;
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
        // A bracket after a mask label, as in "[PER] (manager)", is no link.
        $words = is_string($value) ? (string) preg_replace('/\[[A-Z][A-Z0-9_]*\]/', ' ', $value) : '';

        return is_string($value) && ThemeName::valid($value, $size) && ! BridgeCalls::blank($value)
            && preg_match(Secret::ANYWHERE, $value) === 0
            && preg_match('~@|://|\b(?:https?|mailto|ftp|tel|sms|file|data|javascript):(?=\S)|\]\s*\(|www\.|[\w-]+[.\x{2024}](?:[^\W\d_]{2,}|xn--[\w-]+)\b|[\w-]+[\x{3002}\x{ff0e}\x{ff61}][a-z]{2,}|(?:\d+\.){3}\d+~iu', $words) === 0;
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

    /**
     * @param  list<int>  $previous  Earlier citations may stay if the theme has changed.
     * @return array{code: string, index?: int}|null
     */
    public static function problem(AgentRun $run, mixed $brief, array $previous = []): ?array
    {
        if (! is_array($brief) || count($brief) !== 7 || ! is_bool($brief['doubt'] ?? null) || ! self::figures($brief['figures'] ?? null)) {
            return ['code' => 'invalid_brief', 'field' => null];
        }
        $text = is_string($brief['text'] ?? null) ? str_replace("\n", ' ', $brief['text']) : null;
        foreach ([
            'changed' => self::clean($brief['changed'] ?? null, 360),
            'cause_guess' => self::clean($brief['cause_guess'] ?? null, 300),
            'text' => self::clean($text, 1200),
            'type' => in_array($brief['type'] ?? null, ['reply_template', 'internal_ticket', 'help_article'], true),
        ] as $field => $valid) {
            if (! $valid) {
                return ['code' => 'invalid_brief', 'field' => $field];
            }
        }

        $rows = $brief['evidence'] ?? null;
        if (! is_array($rows) || ! array_is_list($rows) || count($rows) < 2 || count($rows) > 6) {
            return ['code' => 'invalid_evidence'];
        }

        $ids = [];
        foreach ($rows as $index => $row) {
            if (! is_array($row) || count($row) !== 2 || ! is_int($row['comment_id'] ?? null) || $row['comment_id'] <= 0
                || ! is_string($row['quote'] ?? null) || BridgeCalls::blank($row['quote']) || mb_strlen($row['quote'], 'UTF-8') > 200) {
                return ['code' => 'invalid_quote', 'index' => $index];
            }
            $ids[$row['comment_id']] = true;
        }
        if (count($ids) < 2) {
            return ['code' => 'invalid_evidence'];
        }

        // Compare a bare secret against the stored digests without retaining the submitted token.
        $text = implode(' ', [$brief['changed'], $brief['cause_guess'], $brief['text'], ...array_column($rows, 'quote')]);
        if (preg_match_all('/(?=([a-zA-Z0-9]{'.Secret::SECRET_LENGTH.'}))/', $text, $matches)) {
            foreach (AgentRunToken::query()->where('agent_run_id', $run->id)->get() as $token) {
                foreach ($matches[1] as $part) {
                    if (Secret::matches($token->token_hash, Secret::RUN.'_'.$token->prefix.'_'.$part)) {
                        return ['code' => 'invalid_brief', 'field' => null];
                    }
                }
            }
        }

        $comments = Comment::query()->whereKey(array_keys($ids))
            ->where(fn ($q) => $q->whereIn('id', $previous)->orWhereIn('id', Mentions::matching($run->theme_id, null)))
            ->orderBy('id')->sharedLock()->pluck('masked_text', 'id');
        foreach ($rows as $index => $row) {
            if (! str_contains($comments->get($row['comment_id'], ''), $row['quote'])) {
                return ['code' => 'invalid_quote', 'index' => $index];
            }
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $brief
     * @return array<string, mixed>
     */
    public static function fields(array $brief): array
    {
        return [
            'type' => $brief['type'], 'text' => $brief['text'],
            'evidence_ids' => array_values(array_unique(array_column($brief['evidence'], 'comment_id'))),
            'brief' => array_diff_key($brief, ['type' => true, 'text' => true]),
        ];
    }

    /** What the run becomes. A citation whose comment left the theme meanwhile is dropped, not blamed on the answer. */
    public static function store(AgentRun $run, mixed $brief): Status
    {
        if (self::problem($run, $brief) !== null) {
            $rows = is_array($brief) && is_array($brief['evidence'] ?? null) ? $brief['evidence'] : [];
            $cited = array_values(array_filter(array_column($rows, 'comment_id'), is_int(...)));
            if (! is_array($brief) || self::problem($run, $brief, $cited) !== null) {
                return Status::Failed;
            }
            $kept = Mentions::matching($run->theme_id, null)->whereIn('comment_id', $cited)->pluck('comment_id')->all();
            $brief['evidence'] = array_values(array_filter($rows, fn ($row) => in_array($row['comment_id'], $kept, true)));
            if (count(array_unique($kept)) < 2) {
                return Status::NotEnoughEvidence;
            }
        }
        Draft::query()->create(self::fields($brief) + ['agent_run_id' => $run->id, 'status' => 'pending']);

        return Status::AwaitingApproval;
    }
}
