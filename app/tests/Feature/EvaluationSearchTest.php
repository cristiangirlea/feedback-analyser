<?php

use App\Embedding\EmbeddingProcessor;
use App\Masking\ModelProvenance;
use App\Models\Comment;
use App\Models\RegisteredModel;
use App\Models\Workspace;
use App\Search\AskCorpus;
use App\Search\AskSearch;
use App\Support\WorkspaceContext;
use Citable\Retrieval\Mode;
use Citable\Retrieval\QueryVector;
use Citable\Retrieval\Ranking\RankingRegistry;
use Citable\Retrieval\Retriever;
use Citable\Retrieval\Scope;
use Citable\Retrieval\SearchRequest;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Tests\Support\StubBridge;

beforeEach(function () {
    $this->bridge = stubBridge($transport);
    $this->transport = $transport;
    config(['embedding.model_manifest_dir' => embeddingManifest(), 'masking.retries' => 0]);
    $folder = config('masking.model_manifest_dir').'/rerank';
    mkdir($folder);
    copy(config('embedding.model_manifest_dir').'/embed/manifest.json', $folder.'/manifest.json');
    $this->folder = sys_get_temp_dir().'/search-'.bin2hex(random_bytes(6));
    mkdir($this->folder);
    $this->output = $this->folder.'/out';
    $this->search = function (array $texts, string $question, array $options = []): int {
        $rows = '';
        foreach ($texts as $i => $text) {
            $rows .= json_encode(['id' => "text-$i", 'text' => $text])."\n";
        }
        file_put_contents($this->folder.'/texts', $rows);
        file_put_contents($this->folder.'/queries', json_encode(['id' => 'query-id', 'text' => $question]));

        return Artisan::call('evaluation:search', $options + [
            '--texts' => $this->folder.'/texts', '--questions' => $this->folder.'/queries', '--output' => $this->output,
        ]);
    };
    $this->rows = fn () => array_column(array_map(fn ($line) => json_decode($line, true), file($this->output)), null, 'system');
});

afterEach(function () {
    $folder = config('masking.model_manifest_dir').'/rerank';
    unlink($folder.'/manifest.json');
    rmdir($folder);
    foreach (glob($this->folder.'/*') as $path) {
        unlink($path);
    }
    rmdir($this->folder);
});

it('refuses another workspace hidden by row security', function () {
    Workspace::factory()->create();
    expect(Workspace::query()->exists())->toBeFalse()
        ->and(($this->search)(['parcel'], 'parcel', ['--scratch' => true]))->toBe(1)
        ->and(Artisan::output())->toContain('unsafe_database')
        ->and($this->transport->bodies)->toBe([])
        ->and(file_exists($this->output))->toBeFalse();
});

it('accepts only the app role in a database named for tests', function () {
    $guard = null;
    DB::listen(function ($query) use (&$guard) {
        $guard ??= str_contains($query->sql, 'current_database()') ? $query : null;
    });
    expect(($this->search)(['parcel'], 'parcel'))->toBe(0);
    foreach (['feedback_test' => true, 'feedback' => false, 'feedback_test_copy' => false] as $name => $accepted) {
        $sql = str_replace('current_database()', "'$name'", $guard->sql, $replaced);
        expect($replaced)->toBe(1)
            ->and(DB::scalar($sql, $guard->bindings))->toBe($accepted);
    }
    $owner = asOwner();
    expect($owner->scalar($guard->sql, [$owner->getConfig('username')]))->toBeFalse();
});

it('requires explicit scratch in production and refuses existing files', function () {
    app()->instance('env', 'production');
    expect(($this->search)(['parcel'], 'parcel'))->toBe(2)
        ->and(Artisan::output())->toContain('scratch_required');
    foreach ([$this->output, $this->output.'.json'] as $path) {
        file_put_contents($path, 'existing');
        expect(($this->search)(['parcel'], 'parcel', ['--scratch' => true]))->toBe(2)
            ->and(file_get_contents($path))->toBe('existing');
        unlink($path);
    }
});

it('matches product order and deciding scores in every mode', function () {
    $texts = ['Late parcel', 'I returned the parcel.', 'The parcel arrived late.', 'The shop is closed.', 'My parcel is lost.'];
    $question = 'Late parcel';
    expect(($this->search)($texts, $question))->toBe(0);
    $rows = ($this->rows)();
    $record = json_decode(file_get_contents($this->output.'.json'), true);
    expect($record['models']['embed'])->toMatchArray(ModelProvenance::embed() + ['name' => StubBridge::EMBED_MODEL])
        ->and($record['models']['rerank']['name'])->toBe(StubBridge::RERANK_MODEL)
        ->and(DB::scalar('select count(*) from app_workspace_ids()'))->toBe(0);
    $workspace = Workspace::factory()->create();
    $source = sourceIn($workspace);
    $ids = [];
    foreach ($texts as $i => $text) {
        $ids[commentIn($workspace, $source, $text)->id] = "text-$i";
    }
    app(WorkspaceContext::class)->run($workspace->id, function () use ($workspace, $ids, $question, $rows) {
        app(EmbeddingProcessor::class)->run($workspace->id, microtime(true) + 30, microtime(true) + 50);
        $model = RegisteredModel::query()->where('task', 'embed')->sole();
        $corpus = new AskCorpus($model);
        $scope = Scope::where('workspace_id', $workspace->id);
        $vector = new QueryVector(StubBridge::vectorOf($question), AskCorpus::model($model));
        $version = AskCorpus::fusion($model, app(RankingRegistry::class))->vectorVersion;
        $search = app(Retriever::class);
        $expected['keyword'] = $search->search($corpus, new SearchRequest($question, $scope, 10));
        $expected['vector'] = $search->search($corpus, new SearchRequest('', $scope, 10, Mode::Vector, $version, $vector));
        foreach (['fused' => false, 'fused-rerank' => true] as $name => $rerank) {
            config(['ask.search' => 'fused', 'ask.rerank' => $rerank]);
            $expected[$name] = app(AskSearch::class)->search($question, $scope, $vector);
        }
        foreach ($expected as $name => $result) {
            expect($rows[$name]['ranked'])->toBe(array_map(fn ($key) => $ids[$key], $result->keys()))
                ->and($rows[$name]['score'])->toBe($expected[$name === 'fused' ? 'vector' : $name]->hits[0]->score);
        }
    });
});

it('uses the application role for the search statements', function () {
    $roles = [];
    DB::listen(function ($query) use (&$roles) {
        if (str_contains($query->sql, 'retrieval_searches') && str_contains(strtolower($query->sql), 'insert')) {
            $roles[] = $query->connection->scalar('select current_user');
        }
    });
    expect(($this->search)(['parcel'], 'parcel'))->toBe(0)
        ->and($roles)->toBe(array_fill(0, 4, config('database.connections.pgsql.username')));
});

it('stores and searches only the masked forms', function () {
    $stored = [];
    Comment::created(function ($comment) use (&$stored) {
        $stored[] = $comment->fresh()->masked_text;
    });
    expect(($this->search)(['Ask Ada Lovelace about delivery.'], 'Delivery to user@example.invalid'))->toBe(0)
        ->and($stored)->toBe(['Ask [PER] about delivery.'])
        ->and(array_merge(...embedTextsSent($this->transport)))->toContain('Delivery to [EMAIL]');
    $bodies = array_map(fn ($body) => json_decode($body, true), $this->transport->bodies);
    $rerank = collect($bodies)->firstWhere('task', 'rerank');
    expect($rerank['input']['query'])->toBe('Delivery to [EMAIL]')
        ->and(file_get_contents($this->output).Artisan::output())->not->toContain('Lovelace', 'Delivery', '[EMAIL]', '[PER]');
});

it('finds a later window and gives empty lists no score', function () {
    config(['embedding.window_chars' => 8]);
    expect(($this->search)(['Intro. Parcel.'], 'Parcel.', ['--first-window' => true]))->toBe(0);
    $rows = ($this->rows)();
    // Two windows and the question: no segment is embedded.
    expect(array_merge(...embedTextsSent($this->transport)))->toHaveCount(3)
        ->and($rows['vector']['ranked'])->toBe(['text-0'])
        ->and($rows['vector-first']['ranked'])->toBe([])
        ->and($rows['vector-first']['score'])->toBeNull()
        // Found by its words alone, so the two first-window systems differ.
        ->and($rows['fused-first']['ranked'])->toBe(['text-0'])
        ->and($rows['fused-first']['score'])->toBeNull();
});

it('returns no deciding score when every list is empty', function () {
    // The stub gives these a negative cosine.
    expect(($this->search)(['Parcel 0'], 'Mongoose'))->toBe(0);
    $rows = ($this->rows)();
    expect(array_column($rows, 'ranked'))->toBe([[], [], [], []])
        ->and(array_column($rows, 'score'))->toBe([null, null, null, null])
        ->and($this->bridge->rerankSubmissions())->toBe(0);
});

it('puts the settings back after a run that ends well and one that fails', function (array $script, int $exit) {
    $settings = ['ask.search' => 'fused', 'ask.rerank' => true, 'queue.default' => 'database', 'imports.dedup_key' => str_repeat('k', 32)];
    config($settings);
    $this->bridge->rerankScript($script);
    expect(($this->search)(['A parcel'], 'parcel'))->toBe($exit);
    foreach ($settings as $name => $value) {
        expect(config($name))->toBe($value, $name);
    }

    // Again with the other values, since a run may end on either.
    config(['ask.search' => 'vector', 'ask.rerank' => false]);
    $this->bridge->rerankScript($script);
    array_map(unlink(...), array_filter([$this->output, $this->output.'.json'], file_exists(...)));
    expect(($this->search)(['A parcel'], 'parcel'))->toBe($exit)
        ->and(config('ask.search'))->toBe('vector')
        ->and(config('ask.rerank'))->toBeFalse();
})->with(['well' => [['ok'], 0], 'failed' => [['fewer_rankings'], 1]]);

it('aborts a failed stage without files or text', function ($stage, $expected) {
    $logs = [];
    Event::listen(MessageLogged::class, function ($log) use (&$logs) {
        $logs[] = $log->message.json_encode($log->context);
    });
    match ($stage) {
        'mask' => $this->bridge->script(['bad_span']),
        'question' => $this->bridge->script(['ok', 'bad_span']),
        'embed' => $this->bridge->embedScript(['zero_vector']),
        'query' => $this->bridge->embedScript(['ok', 'zero_vector']),
        'rerank' => $this->bridge->rerankScript(['fewer_rankings']),
    };
    expect(($this->search)(['Private parcel marker'], 'Private parcel marker'))->toBe(1)
        ->and(trim(Artisan::output()))->toBe($expected)
        ->and(implode('', $logs).Artisan::output())->not->toContain('Private', 'marker')
        ->and(file_exists($this->output))->toBeFalse()
        ->and(file_exists($this->output.'.json'))->toBeFalse()
        ->and(DB::scalar('select count(*) from app_workspace_ids()'))->toBe(0);
})->with([
    'mask' => ['mask', 'mask_failed text-0'],
    'question' => ['question', 'mask_failed query-id'],
    'embed' => ['embed', 'embed_failed text-0'],
    'query' => ['query', 'embed_failed query-id'],
    'rerank' => ['rerank', 'search_failed query-id'],
]);
