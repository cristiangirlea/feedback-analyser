<?php

namespace App\Trends;

use App\Bridge\BridgeCalls;
use App\Embedding\PendingTexts;
use App\Enums\ImportStatus;
use App\Models\Import;
use App\Models\Theme;
use App\Models\Workspace;
use App\Themes\ThemeRequest;
use Illuminate\Database\Eloquent\Builder;
use PhpAiBridge\Client;

final class TrendReadiness
{
    private const int BATCH_SIZE = 32;

    public static function processing(Workspace $workspace): bool
    {
        if (Import::query()->whereIn('status', [ImportStatus::Queued, ImportStatus::Running, ImportStatus::Parsed])->exists()) {
            return true;
        }

        if (! Theme::query()->whereIn('status', Theme::OPEN)->exists()) {
            return false;
        }

        $model = $workspace->embedding_model_id;
        $pending = ThemeRequest::unassigned();
        if ($model !== null) {
            $current = fn (Builder $query) => $query->where('model_id', $model);
            if ((clone $pending)->whereRaw('theme_checked_model_id is distinct from ?', [$model])->whereHas('embeddings', $current)->exists()) {
                return true;
            }
            $pending->whereDoesntHave('embeddings', $current);
        }

        // Only a long segment needs the splitter to tell whether it can be embedded.
        $pending->whereRaw("btrim(masked_text, ?) <> ''", [BridgeCalls::WHITESPACE]);
        if ((clone $pending)->whereRaw('char_length(masked_text) <= ?', [Client::MAX_TEXT_CHARACTERS])->exists()) {
            return true;
        }

        foreach ($pending->whereRaw('char_length(masked_text) > ?', [Client::MAX_TEXT_CHARACTERS])->select('id', 'masked_text')->lazyById(self::BATCH_SIZE) as $segment) {
            if (PendingTexts::segmentText($segment->masked_text) !== null) {
                return true;
            }
        }

        return false;
    }
}
