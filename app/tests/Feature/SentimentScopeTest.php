<?php

use App\Enums\Role;
use App\Models\Segment;
use App\Sentiment\SentimentProcessor;
use App\Support\WorkspaceContext;

it('isolates sentiment with query scope alone', function () {
    withoutDatabasePolicies(['workspaces', 'comments', 'segments', 'sentiments', 'analysis_runs']);
    $editor = actor(Role::Editor);
    $this->workspace = $editor->workspace->id;
    stubBridge($transport);
    config(['sentiment.model_manifest_dir' => sentimentManifest()]);
    $other = actor(Role::Editor);
    $theirs = commentIn($other->workspace, sourceIn($other->workspace), 'Theirs.');
    app(WorkspaceContext::class)->run($other->workspace->id, fn () => Segment::query()->create(['comment_id' => $theirs->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 7, 'masked_text' => 'Theirs.']));
    $mine = commentIn($editor->workspace, sourceIn($editor->workspace), 'Mine.');
    app(WorkspaceContext::class)->run($this->workspace, fn () => app(SentimentProcessor::class)->run($this->workspace, microtime(true) + 30, microtime(true) + 50));
    expect(collect($transport->bodies)->map(fn ($body) => json_decode($body, true))->pluck('input.texts')->all())->toBe([['Mine.']])
        ->and(everywhere('sentiments')->pluck('comment_id')->all())->toBe([$mine->id])
        ->and(everywhere('analysis_runs')->pluck('workspace_id')->all())->toBe([$this->workspace])
        ->and(everywhere('workspaces')->where('id', $other->workspace->id)->value('sentiment_model_id'))->toBeNull();
});
