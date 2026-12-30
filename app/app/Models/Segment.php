<?php

namespace App\Models;

use App\Exceptions\WorkspaceContextException;
use App\Models\Concerns\BelongsToWorkspace;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A sentence or clause of a comment: its place and its masked text.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $comment_id
 * @property int $ordinal
 * @property int $start_offset
 * @property int $end_offset
 * @property string $masked_text
 * @property int|null $theme_checked_model_id
 * @property int|null $theme_group_pass_id
 * @property string|null $theme_checked_at when the grouping stage first offered it to the existing themes
 */
class Segment extends Model
{
    use BelongsToWorkspace;

    // Six bound values a row: far below PostgreSQL's limit on one statement's parameters.
    public const int ROWS_PER_INSERT = 500;

    public $timestamps = false;

    protected $fillable = ['comment_id', 'ordinal', 'start_offset', 'end_offset', 'masked_text'];

    protected static function booted(): void
    {
        static::created(fn (Segment $segment) => Sentiment::forgetDerived([$segment->comment_id]));
        static::deleted(fn (Segment $segment) => Sentiment::forgetDerived([$segment->comment_id]));
    }

    /**
     * New segments in statements of ROWS_PER_INSERT rows, each guarded as its own save guards
     * it: `saving` fires, its workspace is stamped and checked, `creating` fires, and at the
     * insert it must still name the current workspace with exactly its own attributes. Every
     * row is ready before the first statement, through the models' own connection and table.
     * The bulk insert skips `created` and `saved` and reads no ids back. It clears derived
     * labels itself because the `created` listener does not run. The caller's transaction
     * holds the statements together.
     *
     * @param  list<self>  $segments
     * @return int the rows inserted
     *
     * @throws WorkspaceContextException when a row is not a new segment of the current workspace
     * @throws LogicException when a listener halts a row; then nothing is written
     */
    public static function insertNew(array $segments): int
    {
        if ($segments === []) {
            return 0;
        }

        $first = $segments[0];
        $rows = [];

        foreach ($segments as $segment) {
            if ($segment::class !== self::class || $segment->exists
                || $segment->getConnectionName() !== $first->getConnectionName() || $segment->getTable() !== $first->getTable()) {
                throw WorkspaceContextException::bulkInsert(class_basename(self::class));
            }

            // In the order of save(): saving, the workspace guard of performInsert, then creating.
            if ($segment->fireModelEvent('saving') === false) {
                throw new LogicException('A listener halted a segment, so none of them was written.');
            }

            self::guardNewRow($segment);

            if ($segment->fireModelEvent('creating') === false) {
                throw new LogicException('A listener halted a segment, so none of them was written.');
            }

            if ($segment->usesTimestamps()) {
                $segment->updateTimestamps();
            }

            $row = $segment->getAttributesForInsert();

            // The check the builder makes of a single save's insert, after the listeners ran.
            if (($row['workspace_id'] ?? null) !== app(WorkspaceContext::class)->id()) {
                throw WorkspaceContextException::bulkInsert(class_basename(self::class));
            }

            ksort($row);

            // One statement names one list of columns for every row.
            if ($rows !== [] && array_keys($row) !== array_keys($rows[0])) {
                throw WorkspaceContextException::bulkInsert(class_basename(self::class));
            }

            $rows[] = $row;
        }

        // Past the builder's refusal of bulk inserts: each row went through the guard above, and row security still applies.
        $table = $first->getConnection()->table($first->getTable());

        foreach (array_chunk($rows, self::ROWS_PER_INSERT) as $chunk) {
            $table->insert($chunk);
        }

        Sentiment::forgetDerived(array_values(array_unique(array_column($rows, 'comment_id'))));

        return count($rows);
    }

    /** @return HasMany<MaskSpan, $this> */
    public function spans(): HasMany
    {
        return $this->hasMany(MaskSpan::class, 'comment_id', 'comment_id')
            ->select(['comment_id', 'masked_start', 'masked_end', 'label'])
            ->orderBy('masked_start')->orderBy('masked_end')->orderBy('id');
    }

    /** @return HasMany<Sentiment, $this> */
    public function sentiments(): HasMany
    {
        return $this->hasMany(Sentiment::class);
    }

    /**
     * @return HasMany<Embedding, $this>
     */
    public function embeddings(): HasMany
    {
        return $this->hasMany(Embedding::class);
    }
}
