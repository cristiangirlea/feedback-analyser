<?php

use App\Enums\Role;
use App\Imports\FileFingerprint;
use App\Jobs\ImportFileJob;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;

/*
 * The upload path: what is accepted, where the file goes, what the preview may say, and how an
 * import is started. Nothing a client names is trusted: not the file's name, not its type.
 */

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->source = sourceIn($this->editor->workspace);
    $this->base = "api/v1/workspaces/{$this->editor->workspace->id}";
});

it('keeps an upload on the private disk under a random name, with its hash, and none of the client\'s words in the path', function () {
    $content = "comment\nfine\n";

    $response = upload($this->editor, $this->source, $content, '../../public/index.php')->assertCreated();
    $import = importOf($this->editor, $response->json('data.id'));
    $files = Storage::disk('uploads')->allFiles();

    expect($files)->toBe(["{$this->editor->workspace->id}/{$import->stored_name}"])
        ->and($import->stored_name)->toMatch('/^[0-9a-f]{40}$/')
        // A fingerprint keyed to the workspace and the source, not the plain hash of the file.
        ->and($import->file_hash)->toBe(FileFingerprint::of($import->workspace_id, $import->source_id, true, Storage::disk('uploads')->path($files[0])))
        ->and($import->file_hash)->not->toBe(hash('sha256', $content))
        ->and($import->size_bytes)->toBe(strlen($content))
        ->and($import->status->value)->toBe('uploaded')
        ->and(Storage::disk('uploads')->get($files[0]))->toBe($content)
        // The name the client gave is not kept at all.
        ->and($response->getContent())->not->toContain('index.php')->not->toContain('public')
        // Neither the hash nor the name on the disk is part of an answer.
        ->and($response->getContent())->not->toContain($import->stored_name)->not->toContain($import->file_hash);
});

it('keeps uploads on a disk that is outside the web root and is not served', function () {
    $disk = config('filesystems.disks.uploads');
    $root = realpath(dirname($disk['root'])) ?: $disk['root'];

    expect($disk['serve'])->toBeFalse()
        ->and($disk['visibility'])->toBe('private')
        ->and($disk['driver'])->toBe('local')
        ->and(str_starts_with($root, public_path()))->toBeFalse()
        ->and(is_link(public_path('storage')))->toBeFalse();

    // No route answers for a file.
    $import = importOf($this->editor, upload($this->editor, $this->source, "comment\nfine\n")->json('data.id'));
    $this->get("/storage/{$this->editor->workspace->id}/{$import->stored_name}")->assertNotFound();
    $this->get("/uploads/{$this->editor->workspace->id}/{$import->stored_name}")->assertNotFound();
});

it('answers the same file to the same source with the earlier import, and adds nothing', function () {
    $content = "comment\nGreat\nGreat\nGreat\n";
    $other = sourceIn($this->editor->workspace, 'Another source');

    $first = upload($this->editor, $this->source, $content)->assertCreated()->json('data.id');
    $again = upload($this->editor, $this->source, $content, 'renamed.csv')->assertOk();

    expect($again->json('data.id'))->toBe($first)
        ->and(everywhere('imports')->count())->toBe(1)
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);

    // The same once it has run: still the earlier import, and no row more.
    call($this->editor->token, 'POST', "{$this->base}/imports/{$first}/start", ['column_mapping' => ['text' => 'comment']])->assertStatus(202);
    upload($this->editor, $this->source, $content)->assertOk()->assertJsonPath('data.id', $first)->assertJsonPath('data.rows.new', 3);

    expect(everywhere('imports')->count())->toBe(1)
        ->and(everywhere('import_rows')->count())->toBe(3);

    // Another source is another matter, and so is another file.
    upload($this->editor, $other, $content)->assertCreated();
    upload($this->editor, $this->source, $content."Great\n")->assertCreated();
});

it('lets the same file be sent again after its import failed', function () {
    $content = "comment\n\n\"\"\n\"\"\nfine\n";
    $first = importFile($this->editor, $this->source, $content);

    expect(importOf($this->editor, $first)->status->value)->toBe('failed');

    $second = upload($this->editor, $this->source, $content)->assertCreated()->json('data.id');

    expect($second)->not->toBe($first);
});

it('tells a file by its content: a type and a name prove nothing', function (string $content, string $name, string $type, int $status) {
    $response = call($this->editor->token, 'POST', "{$this->base}/sources/{$this->source->id}/imports", ['file' => uploadOf($content, $name, $type)]);

    $response->assertStatus($status);

    if ($status === 422) {
        $response->assertJsonValidationErrors(['file']);
        expect(everywhere('imports')->count())->toBe(0)
            ->and(Storage::disk('uploads')->allFiles())->toBe([]);
    } else {
        expect($response->json('data.format'))->toBe(str_starts_with($content, '[') ? 'json' : (str_starts_with($content, '{') ? 'ndjson' : 'csv'));
    }
})->with([
    'a zip called csv' => ["PK\x03\x04\x14\x00\x00\x00\x08\x00", 'feedback.csv', 'text/csv', 422],
    'gzip called json' => ["\x1F\x8B\x08\x00\x00\x00\x00\x00", 'feedback.json', 'application/json', 422],
    'a binary called csv' => ["id,comment\n1,\x00\x01\x02", 'feedback.csv', 'text/csv', 422],
    'an empty file' => ['', 'feedback.csv', 'text/csv', 422],
    'a header that names nothing' => ["a,a\n1,2\n", 'feedback.csv', 'text/csv', 422],
    'csv called exe' => ["comment\nfine\n", 'setup.exe', 'application/x-msdownload', 201],
    'json called csv' => ['[{"comment": "fine"}]', 'feedback.csv', 'text/csv', 201],
    'json lines called zip' => ['{"comment": "fine"}'."\n", 'archive.zip', 'application/zip', 201],
]);

it('refuses a request without a file, with two files, or with a file over the size limit', function () {
    config(['imports.max_file_bytes' => 2048]);
    $uri = "{$this->base}/sources/{$this->source->id}/imports";

    call($this->editor->token, 'POST', $uri, [])->assertUnprocessable()->assertJsonValidationErrors(['file']);
    call($this->editor->token, 'POST', $uri, ['file' => 'comment'])->assertUnprocessable()->assertJsonValidationErrors(['file']);
    call($this->editor->token, 'POST', $uri, ['file' => [uploadOf("comment\na\n"), uploadOf("comment\nb\n")]])->assertUnprocessable()->assertJsonValidationErrors(['file']);
    call($this->editor->token, 'POST', $uri, ['file' => uploadOf("comment\n".str_repeat("a row of text\n", 200))])->assertUnprocessable()->assertJsonValidationErrors(['file']);
    call($this->editor->token, 'POST', $uri, ['file' => uploadOf("comment\n".str_repeat("a row of text\n", 100))])->assertCreated();

    expect(everywhere('imports')->count())->toBe(1)
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);
});

it('accepts no upload while the installation has no dedup key', function (string $key) {
    config(['imports.dedup_key' => $key]);

    upload($this->editor, $this->source, "comment\nfine\n")->assertStatus(503);

    expect(everywhere('imports')->count())->toBe(0)
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
})->with(['', 'too-short']);

it('does not let a viewer upload, preview or start, and keeps nothing of what they sent', function () {
    $viewer = actor(Role::Viewer, $this->editor->workspace);
    $import = upload($this->editor, $this->source, "comment\nfine\n")->json('data.id');

    upload($viewer, $this->source, "comment\nfrom a viewer\n")->assertForbidden();
    call($viewer->token, 'GET', "{$this->base}/imports/{$import}/preview")->assertForbidden();
    call($viewer->token, 'POST', "{$this->base}/imports/{$import}/start", ['column_mapping' => ['text' => 'comment']])->assertForbidden();

    expect(everywhere('imports')->pluck('status')->all())->toBe(['uploaded'])
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);
});

it('limits uploads per person, with Retry-After, apart from the limit of the API', function () {
    config(['limits.uploads.per_user' => 2]);
    $second = actor(Role::Editor, $this->editor->workspace);

    upload($this->editor, $this->source, "comment\none\n")->assertCreated();
    upload($this->editor, $this->source, "comment\ntwo\n")->assertCreated();

    $limited = upload($this->editor, $this->source, "comment\nthree\n")->assertStatus(429);
    expect((int) $limited->headers->get('Retry-After'))->toBeGreaterThan(0)->toBeLessThanOrEqual(60);

    // Another person is not held back, and other routes are not counted against uploads.
    upload($second, $this->source, "comment\nthree\n")->assertCreated();
    call($this->editor->token, 'GET', "{$this->base}/sources")->assertOk();

    expect(everywhere('imports')->count())->toBe(3)
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(3);

    $this->travel(61)->seconds();
    upload($this->editor, $this->source, "comment\nfour\n")->assertCreated();
});

it('previews the columns and the shape of the first rows, and never a value', function () {
    config(['imports.preview_rows' => 3]);
    $sentinel = 'Ada Lovelace of 12 Example Road wrote this sentence';
    $content = "ticket,comment,email,stars,when,product\n"
        ."T-1,\"{$sentinel}\",ada@example.test,4,2026-03-01,Parcel\n"
        ."T-2,,grace@example.test,5,2026-03-02,Parcel\n"
        ."T-3,Third row here now,alan@example.test,x,2026-03-03,Letter\n"
        ."T-4,Never previewed,edsger@example.test,1,2026-03-04,Letter\n";
    $import = upload($this->editor, $this->source, $content)->json('data.id');

    $preview = call($this->editor->token, 'GET', "{$this->base}/imports/{$import}/preview")->assertOk();

    expect($preview->json('data.format'))->toBe('csv')
        ->and($preview->json('data.columns'))->toBe([
            ['name' => 'ticket', 'personal' => false, 'free_text' => false],
            ['name' => 'comment', 'personal' => false, 'free_text' => true],
            ['name' => 'email', 'personal' => true, 'free_text' => false],
            ['name' => 'stars', 'personal' => false, 'free_text' => false],
            ['name' => 'when', 'personal' => false, 'free_text' => false],
            ['name' => 'product', 'personal' => false, 'free_text' => false],
        ])
        ->and($preview->json('data.rows'))->toHaveCount(3)
        ->and($preview->json('data.rows.0'))->toBe(['line' => 2, 'cells' => [
            // A rough length for text, and none for a kind with few possible values.
            ['column' => 'ticket', 'type' => 'text', 'length' => 'up_to_10'],
            ['column' => 'comment', 'type' => 'text', 'length' => 'up_to_100'],
            ['column' => 'email', 'type' => 'text', 'length' => 'up_to_100'],
            ['column' => 'stars', 'type' => 'number', 'length' => null],
            ['column' => 'when', 'type' => 'date', 'length' => null],
            ['column' => 'product', 'type' => 'text', 'length' => 'up_to_10'],
        ]])
        ->and($preview->json('data.rows.1.cells.1'))->toBe(['column' => 'comment', 'type' => 'empty', 'length' => null]);

    // No value of any cell, from any row, is in the answer.
    expect($preview->getContent())->not->toContain('Ada', 'Lovelace', 'example.test', 'T-1', 'T-2', 'Parcel', 'Letter', '2026', 'Third row');
});

it('previews the key paths of JSON, in both forms', function (string $content) {
    $import = upload($this->editor, $this->source, $content, 'export.json')->json('data.id');

    $preview = call($this->editor->token, 'GET', "{$this->base}/imports/{$import}/preview")->assertOk();

    expect(array_column($preview->json('data.columns'), 'name'))->toBe(['id', 'review.text', 'review.stars', 'review.lang'])
        ->and($preview->json('data.rows.0.cells.1'))->toBe(['column' => 'review.text', 'type' => 'text', 'length' => 'up_to_10'])
        ->and($preview->getContent())->not->toContain('Late again', 'Never again');
})->with([
    'an array' => ['[{"id": 1, "review": {"text": "Late again", "stars": 2}}, {"id": 2, "review": {"text": "Never again", "lang": "en"}}]'],
    'one object per line' => ['{"id": 1, "review": {"text": "Late again", "stars": 2}}'."\n".'{"id": 2, "review": {"text": "Never again", "lang": "en"}}'."\n"],
]);

it('starts an import with the mapping given, saves it on the source, and uses the saved one next time', function () {
    Bus::fake([ImportFileJob::class]);
    $mapping = ['text' => 'comment', 'external_id' => 'ticket', 'date' => null, 'rating' => 'stars', 'language' => null, 'labels' => ['product']];
    $first = upload($this->editor, $this->source, "ticket,comment,stars,product\nT-1,fine,4,Parcel\n")->json('data.id');
    $second = upload($this->editor, $this->source, "ticket,comment,stars,product\nT-2,fine,5,Parcel\n")->json('data.id');

    call($this->editor->token, 'POST', "{$this->base}/imports/{$first}/start", [])->assertUnprocessable()->assertJsonValidationErrors(['column_mapping']);
    call($this->editor->token, 'POST', "{$this->base}/imports/{$first}/start", ['column_mapping' => $mapping])
        ->assertStatus(202)->assertJsonPath('data.status', 'queued');

    // Started once: a second start is refused and queues nothing.
    call($this->editor->token, 'POST', "{$this->base}/imports/{$first}/start", ['column_mapping' => $mapping])->assertStatus(409);
    call($this->editor->token, 'GET', "{$this->base}/sources/{$this->source->id}")->assertJsonPath('data.column_mapping', $mapping);

    // The next file of the source needs no mapping.
    call($this->editor->token, 'POST', "{$this->base}/imports/{$second}/start", [])->assertStatus(202);

    Bus::assertDispatchedTimes(ImportFileJob::class, 2);
    Bus::assertDispatched(ImportFileJob::class, fn (ImportFileJob $job): bool => $job->importId === $first && $job->workspaceId === $this->editor->workspace->id);
    expect(importOf($this->editor, $first)->column_mapping)->toEqual($mapping);
});

it('refuses a mapping the file cannot serve: a column it does not have, or a personal or free-text column stored unmasked', function () {
    Bus::fake([ImportFileJob::class]);
    $content = "ticket,comment,email,phone,product\n"
        ."T-1,The parcel came late again and nobody called,ada@example.test,+44 20 7946 0000,Parcel\n"
        ."T-2,It was fine this time round thanks,grace@example.test,+44 20 7946 0001,Letter\n";
    $import = upload($this->editor, $this->source, $content)->json('data.id');
    $start = fn (array $mapping) => call($this->editor->token, 'POST', "{$this->base}/imports/{$import}/start", ['column_mapping' => $mapping]);

    $start(['text' => 'review'])->assertUnprocessable()->assertJsonValidationErrors(['column_mapping']);
    $start(['text' => 'comment', 'rating' => 'stars'])->assertUnprocessable()->assertJsonValidationErrors(['column_mapping']);
    $start(['text' => 'comment', 'external_id' => 'email'])->assertUnprocessable()->assertJsonValidationErrors(['column_mapping.external_id']);
    $start(['text' => 'comment', 'labels' => ['product', 'phone']])->assertUnprocessable()->assertJsonValidationErrors(['column_mapping.labels']);
    $start(['text' => 'ticket', 'labels' => ['comment']])->assertUnprocessable()->assertJsonValidationErrors(['column_mapping.labels']);

    Bus::assertNotDispatched(ImportFileJob::class);
    expect(importOf($this->editor, $import)->status->value)->toBe('uploaded')
        ->and(everywhere('sources')->value('column_mapping'))->toBe('{}');

    // The email column may be the text: text is what gets masked.
    $start(['text' => 'comment', 'external_id' => 'ticket', 'labels' => ['product']])->assertStatus(202);
});

it('answers another workspace\'s import id as missing, for every import route', function () {
    $theirs = actor(Role::Owner);
    $import = importFile($theirs, sourceIn($theirs->workspace), "comment\nfine\n\"\"\n");
    $before = rowsOf($import);

    call($this->editor->token, 'GET', "{$this->base}/imports/{$import}")->assertNotFound();
    call($this->editor->token, 'GET', "{$this->base}/imports/{$import}/preview")->assertNotFound();
    call($this->editor->token, 'GET', "{$this->base}/imports/{$import}/rows")->assertNotFound();
    call($this->editor->token, 'POST', "{$this->base}/imports/{$import}/start", ['column_mapping' => ['text' => 'comment']])->assertNotFound();

    expect(rowsOf($import))->toBe($before);
});
