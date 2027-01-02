<?php

use App\Enums\Role;
use App\Imports\SourceDeletion;
use App\Support\WorkspaceContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/*
 * Sources: who may write them, what a saved mapping is, and the one path that deletes a source
 * with everything that hangs from it.
 */

it('lets an editor create, rename and map a source, and a viewer read it', function () {
    $editor = actor(Role::Editor);
    $viewer = actor(Role::Viewer, $editor->workspace);
    $base = "api/v1/workspaces/{$editor->workspace->id}/sources";
    $mapping = ['text' => 'Comment', 'external_id' => 'Ticket', 'date' => null, 'rating' => 'Stars', 'language' => null, 'labels' => ['Product', 'Channel']];

    $id = call($editor->token, 'POST', $base, ['name' => 'Support tickets'])
        ->assertCreated()
        ->assertJsonPath('data.name', 'Support tickets')
        ->assertJsonPath('data.column_mapping', null)
        ->json('data.id');

    call($editor->token, 'PATCH', "{$base}/{$id}", ['column_mapping' => $mapping])->assertOk()->assertJsonPath('data.column_mapping', $mapping);
    call($editor->token, 'PATCH', "{$base}/{$id}", ['name' => 'Tickets'])->assertOk()->assertJsonPath('data.name', 'Tickets')->assertJsonPath('data.column_mapping', $mapping);

    call($viewer->token, 'GET', $base)->assertOk()->assertJsonPath('data.0.name', 'Tickets');
    call($viewer->token, 'GET', "{$base}/{$id}")->assertOk()->assertJsonPath('data.column_mapping.labels', ['Product', 'Channel']);
    call($viewer->token, 'PATCH', "{$base}/{$id}", ['name' => 'Mine now'])->assertForbidden();
    call($viewer->token, 'DELETE', "{$base}/{$id}")->assertForbidden();
    // Deleting takes the comments with it, so it is for an owner.
    call($editor->token, 'DELETE', "{$base}/{$id}")->assertForbidden();
    call($viewer->token, 'POST', $base, ['name' => 'Another'])->assertForbidden();

    expect(everywhere('sources')->pluck('name')->all())->toBe(['Tickets']);
});

it('refuses a source without a name, with a mapping that is not one, or a change of nothing', function () {
    $editor = actor(Role::Editor);
    $base = "api/v1/workspaces/{$editor->workspace->id}/sources";
    $id = sourceIn($editor->workspace)->id;

    call($editor->token, 'POST', $base, [])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    call($editor->token, 'POST', $base, ['name' => str_repeat('n', 121)])->assertUnprocessable()->assertJsonValidationErrors(['name']);
    call($editor->token, 'POST', $base, ['name' => 'Bad', 'column_mapping' => ['external_id' => 'Ticket']])->assertUnprocessable()->assertJsonValidationErrors(['column_mapping.text']);
    call($editor->token, 'PATCH', "{$base}/{$id}", ['column_mapping' => ['text' => 'A', 'rating' => 'A']])->assertUnprocessable()->assertJsonValidationErrors(['column_mapping']);
    call($editor->token, 'PATCH', "{$base}/{$id}", ['column_mapping' => ['text' => 'A', 'labels' => ['1', '2', '3', '4', '5', '6']]])->assertUnprocessable();
    call($editor->token, 'PATCH', "{$base}/{$id}", [])->assertUnprocessable();
    call($editor->token, 'GET', "{$base}/999999")->assertNotFound();
    call($editor->token, 'DELETE', "{$base}/999999")->assertNotFound();

    expect(everywhere('sources')->count())->toBe(1);
});

/**
 * The tables that point at the given tables with a foreign key, as [table, what a delete of the parent does].
 *
 * @param  list<string>  $parents
 * @return list<array{string, string}>
 */
function tablesPointingAt(array $parents): array
{
    $marks = implode(', ', array_fill(0, count($parents), '?'));

    return array_map(fn (object $row): array => [$row->child, $row->on_delete], DB::select(<<<SQL
        select distinct child.relname as child, k.confdeltype as on_delete
        from pg_constraint k
        join pg_class child on child.oid = k.conrelid
        join pg_class parent on parent.oid = k.confrelid
        join pg_namespace n on n.oid = parent.relnamespace
        where k.contype = 'f' and n.nspname = current_schema() and parent.relname in ({$marks}) and child.relname <> parent.relname
        order by 1
        SQL, $parents));
}

it('names every table that points at a source in the one deletion path, read from the catalogue', function () {
    $direct = array_column(tablesPointingAt(['sources']), 0);

    // A table added later with a reference to a source fails here until the deletion path names it.
    expect($direct)->toContain('agent_run_sources')
        ->and($direct)->toEqualCanonicalizing(array_keys(SourceDeletion::REMOVES));

    foreach (SourceDeletion::REMOVES as $table => $model) {
        expect((new $model)->getTable())->toBe($table);
    }

    // What hangs from those tables, at any depth, must go with its parent by the foreign key.
    $seen = [];
    $parents = array_keys(SourceDeletion::REMOVES);

    while ($parents !== []) {
        $children = tablesPointingAt($parents);
        $parents = [];

        foreach ($children as [$child, $onDelete]) {
            expect($onDelete)->toBe('c', "{$child} points at a table that goes with a source, and does not go with it");

            if (! isset($seen[$child])) {
                $seen[$child] = true;
                $parents[] = $child;
            }
        }
    }

    expect(array_keys($seen))->toContain('import_rows', 'segments', 'mask_spans', 'embeddings', 'sentiments', 'theme_assignments');
});

it('removes a source with its imports, their rows, its comments and what hangs from them, and nothing of another source', function () {
    $owner = actor(Role::Owner);
    $doomed = sourceIn($owner->workspace, 'Doomed');
    $kept = sourceIn($owner->workspace, 'Kept');
    $doomedImport = importFile($owner, $doomed, "comment\nfine\nalso fine\n");
    $keptImport = importFile($owner, $kept, "comment\nfine\n");

    // What the later stages will write, planted as they would: a comment with a segment and its results.
    $plant = function (int $sourceId, string $key) use ($owner): void {
        app(WorkspaceContext::class)->run($owner->workspace->id, function () use ($owner, $sourceId, $key): void {
            $in = ['workspace_id' => $owner->workspace->id];
            $model = DB::table('models')->insertGetId(['task' => 'embed', 'name' => "m-{$key}", 'revision' => 'r1', 'file_hash' => str_repeat('c', 64)]);
            $comment = DB::table('comments')->insertGetId($in + ['source_id' => $sourceId, 'masked_text' => 'Late again.', 'dedup_key' => str_repeat($key, 64)]);
            $segment = DB::table('segments')->insertGetId($in + ['comment_id' => $comment, 'ordinal' => 0, 'start_offset' => 0, 'end_offset' => 4, 'masked_text' => 'Late']);
            DB::table('mask_spans')->insert($in + ['comment_id' => $comment, 'original_start' => 0, 'original_end' => 2, 'masked_start' => 0, 'masked_end' => 2, 'label' => 'PERSON', 'rule' => 'test']);
            DB::table('embeddings')->insert($in + ['segment_id' => $segment, 'model_id' => $model, 'embedding' => DB::raw('array_fill(0.5, array[384])::vector')]);
            DB::table('sentiments')->insert($in + ['segment_id' => $segment, 'label' => 'negative', 'score' => 0.8, 'model_id' => $model]);
            $run = DB::table('analysis_runs')->insertGetId($in + ['kind' => 'group', 'status' => 'done']);
            $theme = DB::table('themes')->insertGetId($in + ['name' => "Theme {$key}", 'status' => 'active', 'named_by' => 'model']);
            DB::table('theme_assignments')->insert($in + ['segment_id' => $segment, 'theme_id' => $theme, 'distance' => 0.2, 'analysis_run_id' => $run]);
        });
    };
    $plant($doomed->id, 'a');
    $plant($kept->id, 'b');

    $hanging = ['imports', 'import_rows', 'comments', 'segments', 'mask_spans', 'embeddings', 'sentiments', 'theme_assignments'];
    $counts = fn (): array => array_combine($hanging, array_map(fn (string $table): int => everywhere($table)->count(), $hanging));

    expect($counts())->toBe(['imports' => 2, 'import_rows' => 3, 'comments' => 2, 'segments' => 2, 'mask_spans' => 2, 'embeddings' => 2, 'sentiments' => 2, 'theme_assignments' => 2])
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(2);

    call($owner->token, 'DELETE', "api/v1/workspaces/{$owner->workspace->id}/sources/{$doomed->id}")->assertNoContent();

    // Half of everything is gone, and the half that is left belongs to the other source.
    expect($counts())->toBe(array_fill_keys($hanging, 1))
        ->and(everywhere('sources')->pluck('name')->all())->toBe(['Kept'])
        ->and(everywhere('imports')->pluck('id')->all())->toBe([$keptImport])
        ->and(everywhere('import_rows')->pluck('import_id')->all())->toBe([$keptImport])
        ->and(everywhere('comments')->pluck('source_id')->all())->toBe([$kept->id])
        // The model's theme loses its only member.
        ->and(everywhere('themes')->pluck('name')->all())->toBe(['Theme b'])
        // The upload of the deleted source's import is gone from the disk too.
        ->and(Storage::disk('uploads')->allFiles())->toHaveCount(1);

    call($owner->token, 'GET', "api/v1/workspaces/{$owner->workspace->id}/imports/{$doomedImport}")->assertNotFound();
    call($owner->token, 'GET', "api/v1/workspaces/{$owner->workspace->id}/sources/{$doomed->id}")->assertNotFound();
});

it('writes an audit entry for a source made, changed and deleted, as ids and action codes, and keeps it after the source is gone', function () {
    $editor = actor(Role::Owner);
    $base = "api/v1/workspaces/{$editor->workspace->id}/sources";

    $id = call($editor->token, 'POST', $base, ['name' => 'A name that must not be in the audit log'])->assertCreated()->json('data.id');
    call($editor->token, 'PATCH', "{$base}/{$id}", ['name' => 'Another name kept out of it'])->assertOk();
    call($editor->token, 'DELETE', "{$base}/{$id}")->assertNoContent();

    $entries = everywhere('audit_log')->orderBy('id')->get()->map(fn (object $row): array => (array) $row);

    expect($entries->map(fn (array $row): array => [$row['action'], $row['subject_type'], $row['subject_id'], $row['user_id'], $row['workspace_id']])->all())->toBe([
        ['source.created', 'source', $id, $editor->user->id, $editor->workspace->id],
        ['source.updated', 'source', $id, $editor->user->id, $editor->workspace->id],
        ['source.deleted', 'source', $id, $editor->user->id, $editor->workspace->id],
    ])
        ->and(array_keys($entries->first()))->toBe(['id', 'workspace_id', 'user_id', 'action', 'subject_type', 'subject_id', 'created_at'])
        ->and(json_encode($entries->all()))->not->toContain('name');
});

it('answers another workspace\'s source id as missing, for every source route', function () {
    $mine = actor(Role::Owner);
    $theirs = actor(Role::Owner);
    $source = sourceIn($theirs->workspace, 'Theirs');
    $base = "api/v1/workspaces/{$mine->workspace->id}/sources/{$source->id}";

    call($mine->token, 'GET', $base)->assertNotFound();
    call($mine->token, 'PATCH', $base, ['name' => 'Mine'])->assertNotFound();
    call($mine->token, 'DELETE', $base)->assertNotFound();
    call($mine->token, 'GET', "{$base}/imports")->assertNotFound();
    upload($mine, $source, "comment\nfine\n")->assertNotFound();

    expect(everywhere('sources')->pluck('name')->all())->toBe(['Theirs'])
        ->and(everywhere('imports')->count())->toBe(0)
        ->and(Storage::disk('uploads')->allFiles())->toBe([]);
});

it('lists every comment cascade shared by source deletion and retention', function () {
    expect(tablesPointingAt(['comments']))->toBe([
        ['embeddings', 'c'], ['mask_spans', 'c'], ['segments', 'c'], ['sentiments', 'c'],
    ])->and(tablesPointingAt(['segments']))->toBe([
        ['embeddings', 'c'], ['sentiments', 'c'], ['theme_assignments', 'c'],
    ])->and(tablesPointingAt(['theme_assignments']))->toBe([['theme_exemplars', 'c']]);
});
