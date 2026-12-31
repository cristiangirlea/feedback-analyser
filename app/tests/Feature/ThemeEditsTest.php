<?php

use App\Enums\Role;
use App\Models\Comment;
use App\Models\Embedding;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Models\ThemeRule;
use App\Models\ThemeSuggestion;
use App\Support\WorkspaceContext;
use App\Themes\NamingProcessor;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/../Support/themes.php';

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace;
    $this->a = segmentIn($this->workspace, 'Late parcel [PERSON]', axis(0));
    $this->b = segmentIn($this->workspace, 'Late package', axis(0));
    $this->c = segmentIn($this->workspace, 'Service desk', axis(1));
    $this->source = themeFrom($this->workspace, [$this->a, $this->b, $this->c], Theme::PROPOSED);
    $this->targetMember = segmentIn($this->workspace, 'Desk', axis(1));
    $this->target = themeFrom($this->workspace, [$this->targetMember]);
    $this->url = themeUrl($this->editor, $this->source->id);
    $this->edit = fn (string $action, array $body = []) => call($this->editor->token, 'POST', $this->url.'/'.$action, $body + ['version' => $this->source->version]);
    $this->to = ['into' => $this->target->id, 'into_version' => $this->target->version];
});

it('pages the status filter and the same members as the theme count', function () {
    $viewer = actor(Role::Viewer, $this->workspace);
    $list = call($viewer->token, 'GET', themeUrl($viewer).'?status=proposed')->assertOk();
    expect($list->json('meta.total'))->toBe(1)
        ->and($list->json('data.0.member_count'))->toBe(3);
    $first = call($viewer->token, 'GET', $this->url.'/segments?per_page=2')->assertOk();
    $next = call($viewer->token, 'GET', $this->url.'/segments?cursor='.$first->json('meta.next_cursor'))->assertOk();
    expect($first->json('meta.total'))->toBe(3)
        ->and($first->json('data.0.masked_text'))->toBe('Late parcel [PERSON]')
        ->and($first->json('data.0.comment_id'))->toBeInt()
        ->and($next->json('data.0.id'))->toBe($this->c);
    call($viewer->token, 'GET', $this->url.'000000000000000000')->assertNotFound();
});

it('refuses every edit to a viewer and foreign ids to an editor', function () {
    $viewer = actor(Role::Viewer, $this->workspace);
    foreach (['accept', 'archive', 'rename', 'move', 'split', 'merge'] as $action) {
        call($viewer->token, 'POST', $this->url.'/'.$action, ['version' => $this->source->version])->assertForbidden();
    }
    $other = actor()->workspace;
    $segment = segmentIn($other, 'Other', axis(0));
    $theme = themeFrom($other, [$segment]);
    $suggestion = inWorkspace($other, fn () => ThemeSuggestion::query()->create(['kind' => 'split', 'theme_id' => $theme->id, 'parts' => [[$segment]], 'analysis_run_id' => $theme->analysis_run_id])->id);
    ($this->edit)('merge', ['into' => $theme->id, 'into_version' => $theme->version])->assertNotFound();
    ($this->edit)('split', ['groups' => [[$segment]]])->assertNotFound();
    ($this->edit)('move', $this->to + ['segments' => [$segment]])->assertNotFound();
    ($this->edit)('split', ['groups' => [[$this->a]], 'suggestion_id' => $suggestion])->assertNotFound();
    expect(everywhere('audit_log')->where('subject_type', 'theme')->count())->toBe(0)
        ->and(everywhere('theme_rules')->count())->toBe(0)
        ->and(everywhere('themes')->count())->toBe(3);
});

it('masks a rename before storing and refuses failure or an invalid name', function () {
    $bridge = stubBridge();
    foreach (["a\n", "a\u{202e}", "a\u{200b}", str_repeat('a', 81)] as $name) {
        ($this->edit)('rename', ['name' => $name])->assertStatus(422)->assertJsonPath('code', 'invalid_name');
    }
    $bridge->otherwise('unreachable');
    ($this->edit)('rename', ['name' => 'Ada Lovelace'])->assertStatus(503)->assertJsonPath('code', 'masking_failed');
    expect(everywhere('themes')->where('id', $this->source->id)->value('name'))->toBe('parcel')
        ->and(everywhere('audit_log')->where('subject_type', 'theme')->count())->toBe(0);
    $bridge->otherwise('ok');
    ($this->edit)('rename', ['name' => 'Ada Lovelace'])->assertOk()->assertJsonPath('data.name', '[PER]');
    ($this->edit)('archive')->assertStatus(409)->assertJsonPath('code', 'stale_theme');
    expect(everywhere('audit_log')->where('subject_type', 'theme')->count())->toBe(1);
});

it('offers deterministic groups and rejects an invalid split atomically', function () {
    $preview = fn () => call($this->editor->token, 'GET', $this->url.'/split')->assertOk()->json('data.groups.*.ids');
    expect($preview())->toBe([[$this->a, $this->b], [$this->c]])
        ->and($preview())->toBe($preview());
    foreach ([[[]], [[$this->a], [$this->a]], [[$this->a, $this->a]]] as $groups) {
        ($this->edit)('split', ['groups' => $groups])->assertStatus(422);
    }
    $other = assignmentsIn($this->workspace)[3][0];
    ($this->edit)('split', ['groups' => [[$this->a], [$other]]])->assertStatus(409);
    expect(everywhere('themes')->count())->toBe(2)
        ->and(everywhere('theme_rules')->count())->toBe(0)
        ->and(everywhere('audit_log')->where('subject_type', 'theme')->count())->toBe(0);
    $ids = ($this->edit)('split', ['groups' => $preview()])->assertOk()->json('data.destinations');
    expect(everywhere('theme_rules')->pluck('kind')->all())->toBe(['items_in_theme', 'items_in_theme', 'cannot_link'])
        ->and(everywhere('themes')->where('id', $this->source->id)->value('member_count'))->toBe(0)
        ->and(everywhere('themes')->where('id', $ids[0])->value('name'))->toContain('late')->not->toContain('person');
});

it('keeps the edit across an overlapping batch and later runs', function (string $action) {
    stubBridge();
    $body = match ($action) {
        'rename' => ['name' => 'Parcel service'],
        'move' => $this->to + ['segments' => [$this->c]],
        'merge' => $this->to,
        'split' => ['groups' => [[$this->c]]],
        default => [],
    };
    segmentIn($this->workspace, 'Another parcel', axis(0));
    $stub = stubAnalyst(fn ($input) => grouped(unassigned: array_column($input['segments'], 'id')));
    $stub->whileRunning = function () use ($action, $body) {
        ($this->edit)($action, $body)->assertOk();
        app(WorkspaceContext::class)->set($this->workspace->id);
    };
    groupIn($this->workspace);
    expect($stub->inputs)->toHaveCount(2)
        ->and(everywhere('analysis_runs')->where('reason', 'changed_meanwhile')->count())->toBe(1);
    $after = assignmentsIn($this->workspace);
    segmentIn($this->workspace, 'Another package', axis(0));
    $stub = stubAnalyst(fn ($input) => grouped(unassigned: array_column($input['segments'], 'id')));
    groupIn($this->workspace);
    groupIn($this->workspace, 'group');
    expect($stub->inputs)->toHaveCount(2)
        ->and(assignmentsIn($this->workspace))->toBe($after);
    $source = everywhere('themes')->where('id', $this->source->id)->first();
    $audit = everywhere('audit_log')->where('subject_type', 'theme')->get()->sole();
    expect($audit->action)->toBe('theme.'.$action)
        ->and($audit->subject_id)->toBe($source->id)
        ->and($audit->user_id)->toBe($this->editor->user->id)
        ->and(json_encode($audit))->not->toContain('Parcel service', 'Late parcel');
    if ($action === 'rename') {
        expect([$source->name, $source->named_by])->toBe(['Parcel service', 'person']);
    } elseif ($action === 'accept') {
        expect($source->status)->toBe('active');
    } elseif (in_array($action, ['archive', 'merge'], true)) {
        expect($source->status)->toBe($action === 'merge' ? 'merged' : 'archived');
        foreach ($stub->inputs as $input) {
            expect(array_column($input['themes'], 'id'))->not->toContain((string) $source->id);
        }
        if ($action === 'merge') {
            expect($source->merged_into_id)->toBe($this->target->id)
                ->and($source->member_count)->toBe(0)
                ->and($source->centre)->toBeNull();
            checkThemeMean($this->workspace, $this->target->id);
        }
    } else {
        $to = $after[2][1];
        expect($to)->not->toBe($source->id);
        checkThemeMean($this->workspace, $to);
        checkThemeMean($this->workspace, $source->id);
        if ($action === 'move') {
            expect($to)->toBe($this->target->id);
        } else {
            expect(everywhere('themes')->where('id', $to)->value('status'))->toBe('active');
        }
    }
})->with(['accept', 'rename', 'archive', 'merge', 'split', 'move']);

it('shortens the merge rule when a split takes a member out', function () {
    inWorkspace($this->workspace, function () {
        ThemeExemplar::query()->create(['theme_id' => $this->source->id, 'segment_id' => $this->a]);
        ThemeSuggestion::query()->create(['kind' => 'merge', 'theme_id' => $this->source->id, 'other_theme_id' => $this->target->id, 'distance' => 0.1, 'analysis_run_id' => $this->source->analysis_run_id]);
    });
    ($this->edit)('merge', $this->to)->assertOk();
    $rule = everywhere('theme_rules')->get()->sole();
    $target = everywhere('themes')->where('id', $this->target->id)->first();
    expect($rule->kind)->toBe('must_link')
        ->and(everywhere('theme_exemplars')->count())->toBe(0)
        ->and(everywhere('theme_suggestions')->count())->toBe(0);
    call($this->editor->token, 'POST', themeUrl($this->editor, $target->id).'/split', ['version' => $target->version, 'groups' => [[$this->a]]])->assertOk();
    expect(json_decode(everywhere('theme_rules')->where('id', $rule->id)->value('groups'), true)[0])
        ->toBe([$this->b, $this->c, assignmentsIn($this->workspace)[3][0]]);
    checkEditedThemes($this->workspace);
});

it('discards a name when a person renames during the call', function () {
    stubBridge();
    $stub = stubAnalyst(fn () => ['name' => 'Overwritten', 'description' => 'Answer', 'exemplars' => [(string) $this->a]]);
    $stub->whileRunning = function () {
        ($this->edit)('rename', ['name' => 'Kept'])->assertOk();
        app(WorkspaceContext::class)->set($this->workspace->id);
    };
    inWorkspace($this->workspace, fn () => app(NamingProcessor::class)->run($this->workspace->id, microtime(true) + 5, microtime(true) + 75));
    expect(everywhere('themes')->where('id', $this->source->id)->value('name'))->toBe('Kept')
        ->and(everywhere('theme_exemplars')->count())->toBe(0)
        ->and(everywhere('analysis_runs')->where('reason', 'changed_meanwhile')->count())->toBe(1);
});

function checkEditedThemes(object $workspace, ?int $new = null, array $merges = []): void
{
    $before = assignmentsIn($workspace);
    $rules = inWorkspace($workspace, fn () => ThemeRule::query()->orderBy('id')->get());
    $placed = array_column($before, 1, 0);
    foreach ($rules as $rule) {
        $seen = [];
        foreach ($rule->groups as $group) {
            expect($group)->not->toBeEmpty();
            $labels = [];
            foreach ($group as $id) {
                expect($placed)->toHaveKey($id);
                $labels[$placed[$id]] = true;
            }
            if ($rule->kind === ThemeRule::CANNOT_LINK) {
                expect(count($rule->groups))->toBeGreaterThan(1)
                    ->and(array_intersect_key($labels, $seen))->toBe([]);
                $seen += $labels;
            } elseif ($rule->kind === ThemeRule::MUST_LINK) {
                expect(count($group))->toBeGreaterThan(1)->and($labels)->toHaveCount(1);
            } else {
                expect(array_keys($labels))->toBe([$rule->theme_id]);
            }
        }
    }
    $new ??= segmentIn($workspace, 'Unrelated', axis(3));
    $stub = stubAnalyst(fn ($input) => grouped(unassigned: array_column($input['segments'], 'id'), merges: $input['mode'] === 'group' ? $merges : []));
    groupIn($workspace);
    expect(groupIn($workspace, 'group')[0])->toBe('done');
    expect(array_column($stub->inputs, 'mode'))->toBe(['assign', 'group'])
        ->and(array_column($stub->inputs, 'rules'))->toBe([[], []])
        ->and(array_column($stub->inputs[1]['segments'], 'id'))->toBe([(string) $new])
        ->and(assignmentsIn($workspace))->toBe($before)
        ->and(inWorkspace($workspace, fn () => ThemeRule::query()->orderBy('id')->get()->toArray()))->toBe($rules->toArray());
}

function editCurrent(object $editor, int $id, string $action, array $body, ?int $target = null): array
{
    $versions = inWorkspace($editor->workspace, fn () => Theme::query()->pluck('version', 'id')->all());
    $body['version'] = $versions[$id];
    if ($target !== null) {
        $body += ['into' => $target, 'into_version' => $versions[$target]];
    }
    $data = call($editor->token, 'POST', themeUrl($editor, $id).'/'.$action, $body)->assertOk()->json('data');
    expect($data['version'])->toBe($versions[$id] + 1);
    if ($target !== null) {
        expect(everywhere('themes')->where('id', $target)->value('version'))->toBe($versions[$target] + 1);
    }

    return $data['destinations'];
}

it('joins split parts back and carries their pins forward', function () {
    [$left, $right] = editCurrent($this->editor, $this->source->id, 'split', ['groups' => [[$this->a, $this->b], [$this->c]]]);
    editCurrent($this->editor, $left, 'merge', [], $right);
    expect(everywhere('theme_rules')->where('kind', 'cannot_link')->count())->toBe(0)
        ->and(everywhere('theme_rules')->where('kind', 'items_in_theme')->pluck('theme_id')->all())->toBe([$right, $right]);
    checkEditedThemes($this->workspace);
});

it('moves a member back and removes the empty pin', function () {
    $body = ['segments' => [$this->a]];
    editCurrent($this->editor, $this->source->id, 'move', $body, $this->target->id);
    editCurrent($this->editor, $this->target->id, 'move', $body, $this->source->id);
    expect(everywhere('theme_rules')->get()->sole()->theme_id)->toBe($this->source->id);
    checkEditedThemes($this->workspace);
});

it('moves the comments of a merged theme to its target on the board and in the list', function () {
    $base = "api/v1/workspaces/{$this->workspace->id}";
    $read = fn (string $path) => call($this->editor->token, 'GET', $base.$path)->assertOk();
    $comments = fn (int $theme) => array_column($read('/comments?theme='.$theme)->json('data'), 'id');
    $source = $this->source->id;
    $target = $this->target->id;
    $before = [...$comments($source), ...$comments($target)];
    expect($before)->toHaveCount(4);
    ($this->edit)('merge', $this->to)->assertOk();
    $rows = $read('/themes/board')->json('data.themes');
    expect(array_column($rows, 'id'))->toBe([$target])
        ->and($rows[0]['mentions'])->toBe(4)
        ->and($comments($source))->toBe([])
        ->and($comments($target))->toBe($before);
});

it('merges twice with the exact mean and count', function () {
    $third = themeFrom($this->workspace, [segmentIn($this->workspace, 'Another', axis(2))]);
    editCurrent($this->editor, $this->source->id, 'merge', [], $this->target->id);
    editCurrent($this->editor, $this->target->id, 'merge', [], $third->id);
    $row = everywhere('themes')->where('id', $third->id)->first();
    expect($row->member_count)->toBe(5)
        ->and(array_slice(json_decode($row->centre, true), 0, 3))->toBe([0.4, 0.4, 0.2]);
    checkThemeMean($this->workspace, $third->id);
    checkEditedThemes($this->workspace);
});

it('splits a merged theme after new members join', function () {
    editCurrent($this->editor, $this->source->id, 'merge', [], $this->target->id);
    $new = segmentIn($this->workspace, 'More parcels', axis(0));
    stubAnalyst(fn () => grouped([[(string) $new, (string) $this->target->id]]));
    groupIn($this->workspace);
    editCurrent($this->editor, $this->target->id, 'split', ['groups' => [[$this->a, $new]]]);
    expect(everywhere('theme_rules')->where('kind', 'must_link')->count())->toBe(1);
    checkEditedThemes($this->workspace);
});

it('splits every group and drops a lone link', function () {
    editCurrent($this->editor, $this->source->id, 'merge', [], $this->target->id);
    $last = assignmentsIn($this->workspace)[3][0];
    $groups = [[$this->a], [$this->b], [$this->c], [$last]];
    $ids = editCurrent($this->editor, $this->target->id, 'split', ['groups' => $groups]);
    expect($ids)->toHaveCount(4)->and(everywhere('theme_rules')->where('kind', 'must_link')->count())->toBe(0);
    checkEditedThemes($this->workspace);
});

it('keeps edits on both sides of an embedding rebuild', function () {
    $body = ['segments' => [$this->a]];
    editCurrent($this->editor, $this->source->id, 'move', $body, $this->target->id);
    $versions = everywhere('themes')->orderBy('id')->pluck('version')->all();
    $new = segmentIn($this->workspace, 'Unrelated', axis(3));
    stubBridge()->reportEmbedModel('stub-embed-model-b');
    config(['embedding.model_manifest_dir' => embeddingManifest('2')]);
    expect(Artisan::call('embeddings:rebuild', ['--workspace' => $this->workspace->id]))->toBe(0);
    expect(everywhere('themes')->orderBy('id')->pluck('version')->all())->toBe($versions);
    editCurrent($this->editor, $this->target->id, 'move', $body, $this->source->id);
    checkEditedThemes($this->workspace, $new);
});

it('accepts a page version after assigning a new member', function () {
    $new = segmentIn($this->workspace, 'Another parcel', axis(0));
    stubAnalyst(fn () => grouped([[(string) $new, (string) $this->source->id]]));
    groupIn($this->workspace);
    ($this->edit)('accept')->assertOk()->assertJsonPath('data.member_count', 4)
        ->assertJsonPath('data.version', $this->source->version + 1);
});

it('blocks suggestions between split parts only', function () {
    [$left, $right] = editCurrent($this->editor, $this->source->id, 'split', ['groups' => [[$this->a, $this->b], [$this->c]]]);
    $new = segmentIn($this->workspace, 'New parcel', axis(0));
    stubAnalyst(fn () => grouped(unassigned: [(string) $new], merges: [
        ['themes' => [(string) $right, (string) $left], 'distance' => 0.1],
        ['themes' => [(string) $right, (string) $this->target->id], 'distance' => 0.1],
    ]));
    groupIn($this->workspace, 'group');
    $suggestion = everywhere('theme_suggestions')->get()->sole();
    expect([$suggestion->theme_id, $suggestion->other_theme_id])->toBe([$this->target->id, $right]);
});

it('rejects a name made too long by masking', function () {
    stubBridge();
    ($this->edit)('rename', ['name' => str_repeat('a', 74).' a@b.c'])->assertStatus(422)->assertJsonPath('code', 'invalid_name');
    expect(everywhere('themes')->where('id', $this->source->id)->value('name'))->toBe('parcel');
});

it('reads plain rows in the split preview', function () {
    $hydrated = 0;
    Embedding::retrieved(function () use (&$hydrated) {
        $hydrated++;
    });
    call($this->editor->token, 'GET', $this->url.'/split')->assertOk()->assertJsonPath('data.groups.0.ids', [$this->a, $this->b])->assertJsonPath('data.groups.1.ids', [$this->c]);
    expect($hydrated)->toBe(0);
});

it('preserves unrelated names and examples when deleting a source', function (string $kind) {
    $owner = actor(Role::Owner, $this->workspace);
    $id = inWorkspace($this->workspace, function () {
        $this->target->update(['name' => 'Help desk', 'description' => 'Support hours', 'model_named' => true]);
        ThemeExemplar::query()->create(['theme_id' => $this->target->id, 'segment_id' => $this->targetMember]);

        return Comment::query()->findOrFail(Segment::query()->findOrFail($this->a)->comment_id)->source_id;
    });
    if ($kind === 'person') {
        stubBridge();
        editCurrent($this->editor, $this->target->id, 'rename', ['name' => 'My desk']);
    } elseif ($kind === 'archived') {
        editCurrent($this->editor, $this->target->id, 'archive', []);
    }
    $url = themeUrl($this->editor, $this->target->id);
    $before = call($this->editor->token, 'GET', $url)->assertOk()->json('data');
    expect($before['exemplars'])->toHaveCount(1)->and($before['description'])->toBe('Support hours')
        ->and($before['keywords'])->not->toBeEmpty();
    call($owner->token, 'DELETE', "api/v1/workspaces/{$this->workspace->id}/sources/{$id}")->assertSuccessful();
    expect(call($this->editor->token, 'GET', $url)->assertOk()->json('data'))->toBe($before);
})->with(['model', 'person', 'archived']);

it('forgets only the departed source that was deleted', function () {
    $owner = actor(Role::Owner, $this->workspace);
    [$x, $y] = inWorkspace($this->workspace, function () {
        $a = Comment::query()->findOrFail(Segment::query()->findOrFail($this->a)->comment_id);
        $b = Comment::query()->findOrFail(Segment::query()->findOrFail($this->b)->comment_id);
        $b->update(['source_id' => $a->source_id]);
        $this->source->update(['name' => 'Parcel delay', 'description' => 'Late parcels', 'model_named' => true]);
        ThemeExemplar::query()->create(['theme_id' => $this->source->id, 'segment_id' => $this->c]);

        return [$a->source_id, Comment::query()->findOrFail(Segment::query()->findOrFail($this->targetMember)->comment_id)->source_id];
    });
    foreach ([$this->a, $this->b] as $segment) {
        editCurrent($this->editor, $this->source->id, 'move', ['segments' => [$segment]], $this->target->id);
    }
    $history = fn () => inWorkspace($this->workspace, fn () => Theme::query()->findOrFail($this->source->id)->departed_source_ids);
    $before = call($this->editor->token, 'GET', $this->url)->assertOk()->json('data');
    call($owner->token, 'DELETE', "api/v1/workspaces/{$this->workspace->id}/sources/{$y}")->assertSuccessful();
    expect(call($this->editor->token, 'GET', $this->url)->assertOk()->json('data'))->toBe($before)
        ->and($history())->toBe([$x]);
    call($owner->token, 'DELETE', "api/v1/workspaces/{$this->workspace->id}/sources/{$x}")->assertSuccessful();
    $data = call($this->editor->token, 'GET', $this->url)->assertOk()->json('data');
    expect($data['name'])->toBe('Unnamed theme')->and($data['keywords'])->toBe([])
        ->and($data['description'])->toBeNull()->and($data['exemplars'])->toBe([])
        ->and($history())->toBe([]);
});

it('keeps the other departed source when one is deleted', function () {
    $owner = actor(Role::Owner, $this->workspace);
    [$x, $y] = inWorkspace($this->workspace, fn () => [
        Comment::query()->findOrFail(Segment::query()->findOrFail($this->a)->comment_id)->source_id,
        Comment::query()->findOrFail(Segment::query()->findOrFail($this->b)->comment_id)->source_id,
    ]);
    foreach ([$this->a, $this->b] as $segment) {
        editCurrent($this->editor, $this->source->id, 'move', ['segments' => [$segment]], $this->target->id);
    }
    $history = fn () => inWorkspace($this->workspace, fn () => Theme::query()->findOrFail($this->source->id)->departed_source_ids);
    expect($history())->toBe([$x, $y]);
    call($owner->token, 'DELETE', "api/v1/workspaces/{$this->workspace->id}/sources/{$x}")->assertSuccessful();
    expect($history())->toBe([$y]);
    call($owner->token, 'DELETE', "api/v1/workspaces/{$this->workspace->id}/sources/{$y}")->assertSuccessful();
    expect($history())->toBe([]);
});

it('removes old words after source deletion', function (string $action) {
    $owner = actor(Role::Owner, $this->workspace);
    $sourceId = inWorkspace($this->workspace, function () {
        $comment = Comment::query()->findOrFail(Segment::query()->findOrFail($this->a)->comment_id);
        $this->source->update(['name' => 'Parcel delay', 'description' => 'Parcel complaint', 'model_named' => true]);
        ThemeExemplar::query()->create(['theme_id' => $this->source->id, 'segment_id' => $this->a]);

        return $comment->source_id;
    });
    $id = $this->source->id;
    if ($action === 'rename') {
        stubBridge();
        editCurrent($this->editor, $id, 'rename', ['name' => 'My label']);
    } elseif ($action === 'split') {
        editCurrent($this->editor, $id, 'split', ['groups' => [[$this->a], [$this->b, $this->c]]]);
    } else {
        editCurrent($this->editor, $id, $action, $action === 'move' ? ['segments' => [$this->a]] : [], $this->target->id);
    }
    if ($action === 'merge') {
        $departed = inWorkspace($this->workspace, fn () => Theme::query()->findOrFail($id)->departed_source_ids);
        expect($departed)->toHaveCount(3)->and($departed)->toContain($sourceId);
    }
    call($owner->token, 'DELETE', "api/v1/workspaces/{$this->workspace->id}/sources/{$sourceId}")->assertSuccessful();
    $data = call($this->editor->token, 'GET', $this->url)->assertOk()->json('data');
    expect($data['name'])->toBe($action === 'rename' ? 'My label' : 'Unnamed theme')
        ->and($data['keywords'])->toBe([])->and($data['description'])->toBeNull()->and($data['exemplars'])->toBe([]);
})->with(['merge', 'split', 'move', 'rename']);

it('keeps the rest of a separation when one member crosses it', function () {
    [$left, $right] = editCurrent($this->editor, $this->source->id, 'split', ['groups' => [[$this->a, $this->b], [$this->c]]]);
    editCurrent($this->editor, $left, 'move', ['segments' => [$this->a]], $right);
    $rule = everywhere('theme_rules')->where('kind', 'cannot_link')->get()->sole();
    expect(json_decode($rule->groups, true))->toBe([[$this->b], [$this->c]]);
    checkEditedThemes($this->workspace);
});

it('keeps the rest of a separation when two groups merge', function () {
    $fourth = segmentIn($this->workspace, 'Counter', axis(2));
    stubAnalyst(fn () => grouped([[(string) $fourth, (string) $this->source->id]]));
    groupIn($this->workspace);
    $groups = [[$this->a], [$this->b], [$this->c], [$fourth]];
    [$left, $right, $third] = editCurrent($this->editor, $this->source->id, 'split', ['groups' => $groups]);
    editCurrent($this->editor, $left, 'merge', [], $right);
    checkEditedThemes($this->workspace, merges: [
        ['themes' => [(string) $right, (string) $third], 'distance' => 0.1],
    ]);
    expect(everywhere('theme_suggestions')->count())->toBe(0);
    $rule = everywhere('theme_rules')->where('kind', 'cannot_link')->get()->sole();
    expect(json_decode($rule->groups, true))->toBe([[$this->a, $this->b], [$this->c], [$fourth]]);
});

it('keeps the remaining members apart after a partial merge', function () {
    $fourth = segmentIn($this->workspace, 'Counter', axis(2));
    stubAnalyst(fn () => grouped([[(string) $fourth, (string) $this->source->id]]));
    groupIn($this->workspace);
    [$left, $right] = editCurrent($this->editor, $this->source->id, 'split', ['groups' => [[$this->a, $this->b], [$this->c, $fourth]]]);
    [$second] = editCurrent($this->editor, $left, 'split', ['groups' => [[$this->b]]]);
    [$last] = editCurrent($this->editor, $right, 'split', ['groups' => [[$fourth]]]);
    editCurrent($this->editor, $left, 'merge', [], $right);
    checkEditedThemes($this->workspace, merges: [
        ['themes' => [(string) $second, (string) $last], 'distance' => 0.1],
        ['themes' => [(string) $second, (string) $this->target->id], 'distance' => 0.1],
    ]);
    $suggestion = everywhere('theme_suggestions')->get()->sole();
    expect([$suggestion->theme_id, $suggestion->other_theme_id])->toBe([$this->target->id, $second]);
    $rule = everywhere('theme_rules')->where('kind', 'cannot_link')->get()->sole();
    expect(json_decode($rule->groups, true))->toBe([[$this->a, $this->c], [$this->b], [$fourth]]);
});

it('clips repeated segment masks to their own code points for a viewer', function () {
    $viewer = actor(Role::Viewer, $this->workspace);
    $comment = commentIn($this->workspace, sourceIn($this->workspace), '😀## 😀##', [[1, 3, 'NAME'], [5, 7, 'EMAIL']]);
    $id = inWorkspace($this->workspace, function () use ($comment) {
        $segment = Segment::query()->create(['comment_id' => $comment->id, 'ordinal' => 1, 'start_offset' => 4, 'end_offset' => 6, 'masked_text' => '😀#']);
        ThemeAssignment::query()->create(['theme_id' => $this->source->id, 'segment_id' => $segment->id, 'analysis_run_id' => $this->source->analysis_run_id]);
        ThemeExemplar::query()->create(['theme_id' => $this->source->id, 'segment_id' => $segment->id]);

        return $segment->id;
    });
    $expected = ['id' => $id, 'comment_id' => $comment->id, 'masked_text' => '😀#', 'spans' => [['start' => 1, 'end' => 2, 'label' => 'EMAIL']]];
    call($viewer->token, 'GET', $this->url)->assertOk()->assertJsonPath('data.exemplars.0', $expected);
    call($viewer->token, 'GET', $this->url.'/segments')->assertOk()->assertJsonPath('data.3', $expected);
});

it('offers only the first five surviving suggestion parts', function () {
    $ids = [$this->a, $this->b, $this->c];
    for ($i = 0; $i < 4; $i++) {
        $ids[] = segmentIn($this->workspace, 'Parcel '.$i, axis(0));
    }
    $suggestion = inWorkspace($this->workspace, function () use ($ids) {
        foreach (array_slice($ids, 3) as $id) {
            ThemeAssignment::query()->create(['theme_id' => $this->source->id, 'segment_id' => $id, 'analysis_run_id' => $this->source->analysis_run_id]);
        }

        return ThemeSuggestion::query()->create(['theme_id' => $this->source->id, 'kind' => 'split', 'parts' => [[$this->targetMember], ...array_chunk($ids, 1)], 'analysis_run_id' => $this->source->analysis_run_id]);
    });
    $answer = call($this->editor->token, 'GET', $this->url.'/split?suggestion_id='.$suggestion->id)->assertOk();
    expect($answer->json('data.groups.*.ids'))->toBe(array_chunk(array_slice($ids, 0, 5), 1));
    $answer->assertJsonPath('data.part_count', 7)->assertJsonPath('data.groups.0.count', 1)->assertJsonPath('data.groups.0.examples.0.id', $this->a);
    call($this->editor->token, 'GET', themeUrl($this->editor, $this->target->id).'/split?suggestion_id='.$suggestion->id)->assertStatus(409);
});

it('keeps theme read queries bounded as rows grow', function () {
    $viewer = actor(Role::Viewer, $this->workspace);
    $read = function () use ($viewer) {
        $counts = [];
        foreach (['', '/segments', '/split', '/split?group=1'] as $path) {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $response = call($viewer->token, 'GET', $this->url.$path)->assertOk();
            $counts[] = count(DB::getQueryLog());
            DB::disableQueryLog();
            if ($path === '') {
                $response->assertJsonPath('data.suggestions.0.other.name', $this->target->name)
                    ->assertJsonPath('data.suggestions.0.other.member_count', 1);
            }
        }

        return $counts;
    };
    foreach (range(0, 6) as $i) {
        $other = $i === 0 ? $this->target : themeFrom($this->workspace, [segmentIn($this->workspace, 'Other '.$i, axis(1))]);
        $id = $i === 0 ? $this->a : segmentIn($this->workspace, 'Parcel '.$i, axis(0));
        inWorkspace($this->workspace, function () use ($i, $other, $id) {
            if ($i !== 0) {
                ThemeAssignment::query()->create(['theme_id' => $this->source->id, 'segment_id' => $id, 'analysis_run_id' => $this->source->analysis_run_id]);
            }
            ThemeExemplar::query()->create(['theme_id' => $this->source->id, 'segment_id' => $id]);
            ThemeSuggestion::query()->create(['theme_id' => $this->source->id, 'other_theme_id' => $other->id, 'kind' => 'merge', 'distance' => 0.1, 'analysis_run_id' => $this->source->analysis_run_id]);
        });
        if ($i === 0) {
            $read();
            $small = $read();
        }
    }
    $large = $read();
    expect($large)->toBe($small);
    expect($large)->toBe([15, 13, 22, 24]);
});
