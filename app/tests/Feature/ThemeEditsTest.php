<?php

use App\Enums\Role;
use App\Models\Theme;
use App\Models\ThemeExemplar;
use App\Models\ThemeSuggestion;
use App\Support\WorkspaceContext;
use App\Themes\NamingProcessor;

require_once __DIR__.'/../Support/themes.php';

beforeEach(function () {
    $this->editor = actor(Role::Editor);
    $this->workspace = $this->editor->workspace;
    $this->a = segmentIn($this->workspace, 'Late parcel [PERSON]', axis(0));
    $this->b = segmentIn($this->workspace, 'Late package', axis(0));
    $this->c = segmentIn($this->workspace, 'Service desk', axis(1));
    $this->source = themeFrom($this->workspace, [$this->a, $this->b, $this->c], Theme::PROPOSED);
    $this->target = themeFrom($this->workspace, [segmentIn($this->workspace, 'Desk', axis(1))]);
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
    $preview = fn () => call($this->editor->token, 'GET', $this->url.'/split')->assertOk()->json('data.groups');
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

it('keeps the merge rule and rolls back a move that would part its items', function () {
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
    $before = assignmentsIn($this->workspace);
    call($this->editor->token, 'POST', themeUrl($this->editor, $target->id).'/split', ['version' => $target->version, 'groups' => [[$this->a]]])
        ->assertStatus(409)->assertJsonPath('code', 'rule_conflict')->assertJsonPath('rule', $rule->id);
    expect(assignmentsIn($this->workspace))->toBe($before)
        ->and(everywhere('themes')->count())->toBe(2)
        ->and(everywhere('audit_log')->where('subject_type', 'theme')->count())->toBe(1);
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
