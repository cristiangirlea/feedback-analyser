<?php

use App\Enums\Role;
use App\Models\Segment;
use App\Models\Sentiment;
use App\Segmentation\SegmentWriter;
use App\Sentiment\SentimentProcessor;
use App\Support\WorkspaceContext;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Artisan;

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

it('isolates derivation and a rebuild under each workspace guard', function (bool $scopeAlone) {
    if ($scopeAlone) {
        withoutDatabasePolicies(['workspaces', 'comments', 'segments', 'sentiments', 'analysis_runs']);
    }

    $mine = actor(Role::Editor)->workspace;
    $theirs = actor(Role::Editor)->workspace;
    $context = app(WorkspaceContext::class);
    stubBridge($transport);
    config(['sentiment.model_manifest_dir' => sentimentManifest(), 'sentiment.text_chars' => 8]);
    $classify = fn ($workspace) => $context->run($workspace->id, fn () => app(SentimentProcessor::class)->run($workspace->id, microtime(true) + 30, microtime(true) + 50));
    foreach ([$mine, $theirs] as $workspace) {
        $comment = commentIn($workspace, sourceIn($workspace), 'Good. Bad.');
        $context->run($workspace->id, fn () => app(SegmentWriter::class)->write($comment));
        $classify($workspace);
    }

    $labels = fn ($workspace) => everywhere('sentiments')->where('workspace_id', $workspace->id)->orderBy('id')->get()->toJson();
    $pending = commentIn($theirs, sourceIn($theirs), 'Bad. Good.');
    $context->run($theirs->id, fn () => app(SegmentWriter::class)->write($pending));
    $classify($theirs);
    $context->run($theirs->id, fn () => Sentiment::query()->where('comment_id', $pending->id)->delete());
    $before = $labels($theirs);
    expect(everywhere('sentiments')->where('workspace_id', $theirs->id)->where('derived', true)->count())->toBe(1);
    $old = everywhere('sentiments')->where('workspace_id', $mine->id)->first()->model_id;
    $foreign = commentIn($theirs, sourceIn($theirs), 'Foreign.');
    $own = commentIn($mine, sourceIn($mine), 'Good. Bad.');
    $context->run($mine->id, fn () => app(SegmentWriter::class)->write($own));
    $scopes = Model::getAllGlobalScopes();
    if (! $scopeAlone) {
        Model::setAllGlobalScopes([]);
    }

    try {
        expect($classify($mine)[0])->toBe(SentimentProcessor::DONE)
            ->and($labels($theirs))->toBe($before)
            ->and(everywhere('sentiments')->where('comment_id', $own->id)->first()->derived)->toBeTrue();
        config(['sentiment.model_manifest_dir' => sentimentManifest('2')]);
        expect(Artisan::call('sentiment:rebuild', ['--workspace' => $mine->id]))->toBe(0)
            ->and($labels($theirs))->toBe($before)
            ->and(everywhere('sentiments')->where('workspace_id', $mine->id)->count())->toBe(6)
            ->and(everywhere('sentiments')->where('workspace_id', $mine->id)->where('model_id', $old)->count())->toBe(0)
            ->and(implode("\n", $transport->bodies))->not->toContain($foreign->masked_text);
    } finally {
        Model::setAllGlobalScopes($scopes);
    }
})->with(['row security' => [false], 'query scope' => [true]]);
