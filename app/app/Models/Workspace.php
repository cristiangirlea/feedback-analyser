<?php

namespace App\Models;

use App\Support\WorkspaceContext;
use Database\Factories\WorkspaceFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A tenant. It sits above the workspace scope: access to one is decided by a
 * membership, never by a query on this table alone.
 *
 * @property int $id
 * @property string $name
 * @property string $trend_factor
 * @property int|null $retention_months
 * @property int $trend_minimum
 * @property int|null $embedding_model_id the one embedding model whose vectors the workspace reads
 * @property string|null $embed_lease
 * @property string|null $embed_lease_until
 * @property string|null $embed_paused_until
 * @property int $embed_idle_runs the embedding runs in a row that stored nothing
 * @property string|null $embed_queued_until until when a queued embedding job holds the workspace's place in the queue
 * @property bool $embed_cleanup_pending a rebuild switched models and the old model's vectors are still to be deleted
 * @property int|null $sentiment_model_id
 * @property string|null $sentiment_lease
 * @property string|null $sentiment_lease_until
 * @property string|null $sentiment_paused_until
 * @property int $sentiment_idle_runs
 * @property string|null $sentiment_queued_until
 * @property array<string, array{after: int, first: int, upper: int, model: int}>|null $theme_passes
 * @property bool $demo set by the demo seed alone; no request can set it
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class Workspace extends Model
{
    /** @use HasFactory<WorkspaceFactory> */
    use HasFactory;

    protected $fillable = ['name', 'trend_factor', 'trend_minimum', 'retention_months'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['trend_factor' => 'decimal:2', 'trend_minimum' => 'integer', 'retention_months' => 'integer', 'theme_passes' => 'array', 'demo' => 'boolean', 'embed_cleanup_pending' => 'boolean'];
    }

    /**
     * A new workspace is written inside itself: the database lets a workspace row through only
     * when the session names that workspace, so the id is taken from the sequence first.
     *
     * @param  Builder<static>  $query
     */
    protected function performInsert(Builder $query): bool
    {
        if ($this->getKey() === null) {
            $this->setAttribute('id', $this->getConnection()->scalar("select nextval(pg_get_serial_sequence('workspaces', 'id'))"));
        }

        return app(WorkspaceContext::class)->run((int) $this->getKey(), fn (): bool => parent::performInsert($query));
    }
}
