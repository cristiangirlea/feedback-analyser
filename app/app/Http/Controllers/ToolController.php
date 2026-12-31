<?php

namespace App\Http\Controllers;

use App\Enums\AgentRunStatus;
use App\Models\AgentRun;
use App\Models\AgentRunSource;
use App\Models\Comment;
use App\Models\Segment;
use App\Models\Source;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\Workspace;
use App\Support\NestedLoops;
use App\Support\WorkspaceContext;
use App\Tools\Tool;
use Citable\Retrieval\Exceptions\InvalidConfiguration;
use Citable\Retrieval\Exceptions\InvalidQuery;
use Citable\Retrieval\Exceptions\SearchFailed;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use stdClass;

final class ToolController
{
    public function __invoke(Request $request): JsonResponse
    {
        $body = $request->isJson() ? json_decode($request->getContent()) : null;
        if (! $body instanceof stdClass) {
            return self::invalid('body');
        }

        $tool = Tool::from(substr($request->route()->getName(), strlen('tool.')));
        try {
            $data = $tool->call((array) $body);
            $comments = match ($tool) {
                Tool::GetComment => [$data['id']],
                Tool::SearchComments => array_column($data['comments'], 'id'),
                default => [],
            };
            $themes = $tool === Tool::RelatedThemes ? $data : [];
            if ($comments !== [] || $themes !== []) {
                self::recordSources($request->attributes->getInt('agent_run_id'), $comments, $themes);
            }

            return response()->json(['data' => $data]);
        } catch (ValidationException $e) {
            $field = (string) array_key_first($e->errors());

            return self::invalid($field);
        } catch (InvalidQuery) {
            return self::invalid('words');
        } catch (SearchFailed) {
            return self::unavailable();
        } catch (InvalidConfiguration $e) {
            // Only this one is for a maintainer to mend.
            report($e);

            return self::unavailable();
        }
    }

    /**
     * @param  list<int>  $ids
     * @param  array<array-key, array<string, mixed>>  $themes  As they were read: a name or description can hold words of its comments.
     */
    private static function recordSources(int $run, array $ids, array $themes): void
    {
        // A deletion between the read snapshot and this write must suppress the whole answer.
        DB::transaction(function () use ($run, $ids, $themes) {
            Tool::limitStatements();
            Workspace::query()->lock('for key share')->findOrFail(app(WorkspaceContext::class)->id());
            $sources = Comment::query()->whereKey($ids)->pluck('source_id');
            abort_unless($sources->count() === count($ids), 404);
            if ($themes !== []) {
                $current = Theme::query()->whereKey(array_column($themes, 'id'))->get()->keyBy('id');
                foreach ($themes as $theme) {
                    abort_unless($current->get($theme['id'])?->only(['name', 'description']) === ['name' => $theme['name'], 'description' => $theme['description']], 404);
                }
                $segments = ThemeAssignment::query()->whereIn('theme_id', $current->modelKeys())->select('segment_id');
                $members = Comment::query()->whereIn('id', Segment::query()->whereIn('id', $segments)->select('comment_id'));
                $sources = $sources->concat(NestedLoops::without(fn () => $members->distinct()->pluck('source_id')))->concat($current->pluck('departed_source_ids')->flatten());
            }
            $unique = $sources->unique()->values();
            $locked = Source::query()->whereKey($unique->all())->orderBy('id')->lock('for key share')->pluck('id');
            abort_unless($locked->count() === $unique->count(), 404);
            AgentRun::query()->where('status', AgentRunStatus::Running)->sharedLock()->findOrFail($run);
            foreach ($locked as $source) {
                $read = AgentRunSource::query()->firstOrCreate(['agent_run_id' => $run, 'source_id' => $source]);
                abort_unless($read->exists, 404);
            }
        });
    }

    private static function unavailable(): JsonResponse
    {
        return response()->json(['message' => 'Search is unavailable.'], 503);
    }

    private static function invalid(string $field): JsonResponse
    {
        return response()->json(['message' => 'Invalid tool arguments.', 'errors' => (object) [$field => ['Invalid field.']]], 422);
    }
}
