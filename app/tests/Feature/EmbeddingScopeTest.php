<?php

use App\Embedding\EmbeddingProcessor;
use App\Enums\Role;
use App\Models\Embedding;
use App\Models\Segment;
use App\Models\Workspace;
use App\Support\WorkspaceContext;

/*
 * The embedding stage with the database's layer taken away: a policy lets the application role
 * see and write every row of these tables, so only the query scope keeps one workspace's run
 * from another workspace's comments, segments and vectors.
 */

beforeEach(function () {
    withoutDatabasePolicies(['workspaces', 'comments', 'segments', 'embeddings', 'analysis_runs']);

    $this->mine = actor(Role::Editor);
    $this->theirs = actor(Role::Editor);
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    config(['embedding.model_manifest_dir' => embeddingManifest()]);
    $this->embed = fn (Workspace $workspace): array => app(WorkspaceContext::class)->run($workspace->id, fn (): array => app(EmbeddingProcessor::class)->run($workspace->id, microtime(true) + 30, microtime(true) + 50));
});

it('reads and writes only its own workspace when the scope stands alone', function () {
    $mine = commentIn($this->mine->workspace, sourceIn($this->mine->workspace), 'Mine came late.');
    $theirs = commentIn($this->theirs->workspace, sourceIn($this->theirs->workspace), 'Theirs came late.');
    app(WorkspaceContext::class)->run($this->theirs->workspace->id, fn () => Segment::query()->create(['comment_id' => $theirs->id, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 17, 'masked_text' => 'Theirs came late.']));

    ($this->embed)($this->mine->workspace);

    expect(everywhere('embeddings')->pluck('comment_id')->all())->toBe([$mine->id])
        ->and(everywhere('embeddings')->pluck('workspace_id')->all())->toBe([$this->mine->workspace->id])
        ->and(embedTextsSent($this->transport))->toBe([['Mine came late.']])
        ->and(everywhere('workspaces')->where('id', $this->theirs->workspace->id)->value('embedding_model_id'))->toBeNull();

    ($this->embed)($this->theirs->workspace);

    expect(everywhere('embeddings')->orderBy('id')->pluck('workspace_id')->all())->toBe([$this->mine->workspace->id, $this->theirs->workspace->id, $this->theirs->workspace->id])
        ->and(app(WorkspaceContext::class)->run($this->mine->workspace->id, fn (): int => Embedding::query()->count()))->toBe(1)
        ->and(embedTextsSent($this->transport)[1])->toBe(['Theirs came late.', 'Theirs came late.']);
});
