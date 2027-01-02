<?php

namespace App\Models;

use App\Embedding\EmbeddingQueue;
use App\Models\Concerns\BelongsToWorkspace;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A stored comment: masked text only. An import reads its dedup key, deleting a source removes
 * it, the masking stage writes it, and storing one queues its embedding. The search vector is
 * filled by the database from the masked text, so it is never written here.
 *
 * @property int $id
 * @property int $workspace_id
 * @property int $source_id
 * @property string $masked_text
 * @property string|null $external_id
 * @property string $dedup_key
 * @property Carbon|null $commented_at
 * @property int|null $rating
 * @property string|null $language
 * @property array<string, string> $labels
 * @property Carbon|null $created_at
 */
class Comment extends Model
{
    use BelongsToWorkspace;

    protected $fillable = ['source_id', 'masked_text', 'external_id', 'dedup_key', 'commented_at', 'rating', 'language', 'labels'];

    // The vector is the database's to fill, and no answer needs it.
    protected $hidden = ['search_vector', 'retention_date'];

    // A stored comment is embedded next.
    protected static function booted(): void
    {
        static::created(fn (Comment $comment) => EmbeddingQueue::afterStore($comment->workspace_id));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['commented_at' => 'datetime', 'rating' => 'integer'];
    }

    /**
     * Labels by column name, stored as a JSON object also when every column is named like a
     * number, which a plain array cast would write as a list. The masking stage hands over the
     * JSON object it encoded; it is read back and written as an object the same way.
     *
     * @return Attribute<array<string, string>, array<array-key, string>|string>
     */
    protected function labels(): Attribute
    {
        return Attribute::make(
            get: fn (?string $value): array => $value === null ? [] : (array) json_decode($value, true, flags: JSON_THROW_ON_ERROR),
            set: fn (array|string $value): string => json_encode(
                (object) (is_string($value) ? (array) json_decode($value, true, flags: JSON_THROW_ON_ERROR) : $value),
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE,
            ),
        );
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

    /**
     * @return HasMany<Segment, $this>
     */
    public function segments(): HasMany
    {
        return $this->hasMany(Segment::class);
    }

    /**
     * The spans as the comment API gives them: the masked pair and the label, never the original pair.
     *
     * @return HasMany<MaskSpan, $this>
     */
    public function spans(): HasMany
    {
        return $this->hasMany(MaskSpan::class)
            ->select(['mask_spans.comment_id', 'mask_spans.masked_start', 'mask_spans.masked_end', 'mask_spans.label'])
            ->orderBy('masked_start')->orderBy('masked_end')->orderBy('id');
    }
}
