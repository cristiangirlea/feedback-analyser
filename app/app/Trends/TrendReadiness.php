<?php

namespace App\Trends;

use App\Bridge\BridgeCalls;
use App\Enums\ImportStatus;
use App\Models\Embedding;
use App\Models\Import;
use App\Models\Theme;
use App\Models\Workspace;
use App\Themes\GroupingProcessor;
use App\Themes\ThemeRequest;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use PhpAiBridge\Client;

final class TrendReadiness
{
    public static function processing(Workspace $workspace): bool
    {
        if (isset($workspace->theme_passes[GroupingProcessor::GROUP])) {
            return true;
        }

        $imports = Import::query()->whereIn('status', [ImportStatus::Queued, ImportStatus::Running, ImportStatus::Parsed]);
        $themes = Theme::query()->whereIn('status', Theme::OPEN);
        $model = $workspace->embedding_model_id;
        $vectors = Embedding::query()->where('model_id', $model)->whereNotNull('segment_id')->select('segment_id');

        // An offer under this model already required its vector.
        $pending = ThemeRequest::unassigned()
            ->when($model !== null, fn (Builder $query) => $query->whereRaw('theme_checked_model_id is distinct from ?', [$model]))
            ->leftJoinSub($vectors, 'vectors', 'vectors.segment_id', '=', 'segments.id')
            ->where(fn (Builder $query) => $query->whereNotNull('vectors.segment_id')
                ->orWhere(fn (Builder $text) => $text->whereRaw("btrim(masked_text, ?) <> ''", [BridgeCalls::WHITESPACE])
                    ->whereRaw('char_length(masked_text) <= ?', [Client::MAX_TEXT_CHARACTERS])))
            ->select('segments.id');

        return DB::query()->selectRaw('1')->whereExists($imports)
            ->orWhere(fn ($query) => $query->whereExists($themes)->whereExists($pending))
            ->exists();
    }
}
