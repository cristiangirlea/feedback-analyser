<?php

namespace App\Imports;

use App\Models\Comment;
use App\Models\Import;
use App\Models\Segment;
use App\Models\Source;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use App\Support\Audit;
use App\Themes\ThemeCentres;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * The one way a source is deleted. Every table that points at a source is named here, and a
 * test reads the catalogue for such tables: one added later fails it until it is listed.
 * What hangs from these rows (import rows, segments, vectors) goes with them by the foreign
 * keys, which the same test checks. The uploads of its imports are deleted from the disk.
 */
final readonly class SourceDeletion
{
    /** @var array<string, class-string<Model>> table => model, in the order they are emptied */
    public const array REMOVES = [
        'comments' => Comment::class,
        'imports' => Import::class,
    ];

    public function __construct(private Uploads $uploads) {}

    // Call inside the transaction that holds the workspace's row and the source's.
    public function delete(Source $source, ?int $userId): void
    {
        $workspaceId = $source->workspace_id;
        // After the workspace and the source, the imports: the order the worker locks them in too.
        $stored = Import::query()->where('source_id', $source->id)->orderBy('id')->lockForUpdate()->pluck('stored_name')->filter()->all();

        $segments = Segment::query()->whereIn('comment_id', Comment::query()->where('source_id', $source->id)->select('id'));
        $affected = ThemeAssignment::query()->whereIn('segment_id', $segments->select('id'))->distinct()->pluck('theme_id')->all();

        foreach (self::REMOVES as $model) {
            $model::query()->where('source_id', $source->id)->delete();
        }

        $source->delete();
        ThemeCentres::refresh(Workspace::query()->whereKey($workspaceId)->value('embedding_model_id'), $affected);

        // The audit row has no foreign key to the source, so it outlives it.
        Audit::record(Audit::SOURCE_DELETED, Audit::SUBJECT_SOURCE, $source->id, $userId);

        DB::afterCommit(function () use ($workspaceId, $stored): void {
            foreach ($stored as $name) {
                $this->uploads->delete($workspaceId, (string) $name);
            }
        });
    }
}
