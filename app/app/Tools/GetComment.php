<?php

namespace App\Tools;

use App\Models\Comment;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;

final class GetComment
{
    private const int PREVIEW_LENGTH = 500;

    /**
     * @param  array<array-key, mixed>  $arguments
     * @return array<string, mixed>
     */
    public static function read(array $arguments): array
    {
        Arguments::check($arguments, ['comment_id' => Arguments::ID]);
        $comment = Comment::query()->findOrFail($arguments['comment_id']);
        $segments = Segment::query()->where('comment_id', $comment->id)->select('id');
        $assigned = ThemeAssignment::query()->whereIn('segment_id', $segments)->select('theme_id');
        $themes = Theme::query()->whereIn('status', Theme::OPEN)->whereIn('id', $assigned)
            ->orderBy('id')->get(['id', 'name'])->toArray();

        return self::present($comment) + ['themes' => $themes];
    }

    /** @return array<string, mixed> */
    public static function present(Comment $comment, bool $preview = false): array
    {
        $text = $comment->masked_text;

        return [
            'id' => $comment->id,
            'text' => $preview ? mb_substr($text, 0, self::PREVIEW_LENGTH) : $text,
            'date' => $comment->commented_at?->toIso8601ZuluString(),
            'rating' => $comment->rating,
            'language' => $comment->language,
        ] + ($preview ? ['truncated' => mb_strlen($text) > self::PREVIEW_LENGTH] : []);
    }
}
