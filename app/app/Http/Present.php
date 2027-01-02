<?php

namespace App\Http;

use App\Enums\ImportStatus;
use App\Enums\Role;
use App\Imports\ColumnMapping;
use App\Models\ApiToken;
use App\Models\Comment;
use App\Models\Import;
use App\Models\Invitation;
use App\Models\MaskSpan;
use App\Models\Membership;
use App\Models\Source;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Secret;

/** The shape of each thing in a response. Nothing else decides what a client sees. */
final class Present
{
    /**
     * @return array{id: int, name: string, email: string}
     */
    public static function user(User $user): array
    {
        return ['id' => $user->id, 'name' => $user->name, 'email' => $user->email];
    }

    /**
     * @return array{id: int, name: string, role: string}
     */
    public static function workspace(Workspace $workspace, Role $role): array
    {
        return ['id' => $workspace->id, 'name' => $workspace->name, 'role' => $role->value];
    }

    /**
     * @return array{user_id: int, name: string, email: string, role: string}
     */
    public static function member(Membership $membership): array
    {
        return [
            'user_id' => $membership->user_id,
            'name' => $membership->user->name,
            'email' => $membership->user->email,
            'role' => $membership->role->value,
        ];
    }

    /**
     * The hash never leaves the application; the prefix is what a person recognises a token by.
     *
     * @return array<string, int|string|list<string>|null>
     */
    public static function token(ApiToken $token): array
    {
        return [
            'id' => $token->id,
            'user_id' => $token->user_id,
            'name' => $token->name,
            'abilities' => $token->can_write ? ['read', 'write'] : ['read'],
            'prefix' => Secret::TOKEN.'_'.$token->prefix,
            'last_used_at' => $token->last_used_at?->toIso8601ZuluString(),
            'expires_at' => $token->expires_at?->toIso8601ZuluString(),
            'revoked_at' => $token->revoked_at?->toIso8601ZuluString(),
            'created_at' => $token->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * Neither the secret nor anything about an account that may hold the address.
     *
     * @return array<string, int|string|null>
     */
    public static function invitation(Invitation $invitation): array
    {
        return [
            'id' => $invitation->id,
            'email' => $invitation->email,
            'role' => $invitation->role->value,
            'expires_at' => $invitation->expires_at->toIso8601ZuluString(),
            'created_at' => $invitation->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function source(Source $source): array
    {
        return [
            'id' => $source->id,
            'name' => $source->name,
            'column_mapping' => ColumnMapping::saved($source->column_mapping)?->toArray(),
            'created_at' => $source->created_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * The report of an import. A file is told by when it was uploaded, its format and its size:
     * the name a client gave it is not kept, and neither the fingerprint nor the name on the disk
     * leaves the application.
     *
     * @return array<string, mixed>
     */
    public static function import(Import $import): array
    {
        $reason = $import->report['reason'] ?? null;

        return [
            'id' => $import->id,
            'source_id' => $import->source_id,
            'format' => $import->format,
            'size_bytes' => $import->size_bytes,
            'has_header' => $import->has_header,
            'status' => $import->status->value,
            'failure' => is_string($reason) ? $reason : null,
            // The row masking waits on a person for, or the one it waited on when the hold ran out: line and code only.
            'held' => self::held($import),
            'rows' => [
                'read' => $import->rows_read,
                'new' => $import->rows_new,
                'duplicate' => $import->rows_duplicate,
                'rejected' => $import->rows_rejected,
            ],
            'created_at' => $import->created_at?->toIso8601ZuluString(),
            'finished_at' => $import->finished_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * The id names the hold for a skip or a resume; `until` is when the import fails if nobody acts.
     *
     * @return array{id: string|null, line: int, reason: string, since: string|null, until: string|null}|null
     */
    private static function held(Import $import): ?array
    {
        if ($import->status === ImportStatus::Parsed && $import->isHeld()) {
            return [
                'id' => $import->mask_hold_id,
                'line' => (int) $import->mask_held_line,
                'reason' => (string) $import->mask_held_reason,
                'since' => $import->mask_held_at?->toIso8601ZuluString(),
                'until' => $import->holdEndsAt()?->toIso8601ZuluString(),
            ];
        }

        $held = $import->report['held'] ?? null;

        return is_array($held) && is_int($held['line'] ?? null) && is_string($held['reason'] ?? null)
            ? ['id' => null, 'line' => $held['line'], 'reason' => $held['reason'], 'since' => null, 'until' => is_string($held['until'] ?? null) ? $held['until'] : null]
            : null;
    }

    /**
     * A comment as it is stored: its masked text, and for each masked part its place and its
     * label only. The original text is not stored, so nothing here can hold it. Offsets are the
     * stored ones, in Unicode code points with the end excluded. Spans load with the comment.
     *
     * @return array<string, mixed>
     */
    public static function comment(Comment $comment, ?int $importId): array
    {
        // Compared as text, so a column named like a number sorts among the others.
        $labels = $comment->labels;
        ksort($labels, SORT_STRING);

        return [
            'id' => $comment->id,
            'source_id' => $comment->source_id,
            'import_id' => $importId,
            'masked_text' => $comment->masked_text,
            'spans' => $comment->spans->map(fn (MaskSpan $span): array => [
                'start' => $span->masked_start,
                'end' => $span->masked_end,
                'label' => $span->label,
            ])->values()->all(),
            'commented_at' => $comment->commented_at?->toIso8601ZuluString(),
            'rating' => $comment->rating,
            'language' => $comment->language,
            // An object even when empty, so a client never has to tell a list from a map; in column order.
            'labels' => (object) $labels,
            'created_at' => $comment->created_at?->toIso8601ZuluString(),
        ];
    }
}
