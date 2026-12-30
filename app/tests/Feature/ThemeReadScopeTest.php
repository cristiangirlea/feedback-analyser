<?php

use App\Enums\Role;
use App\Models\MaskSpan;
use App\Models\Segment;
use App\Models\Theme;
use App\Models\ThemeAssignment;
use App\Models\ThemeExemplar;
use App\Models\ThemeSuggestion;

require_once __DIR__.'/../Support/themes.php';

it('isolates enriched theme reads with either workspace defence', function (string $defence) {
    if ($defence === 'scope') {
        withoutDatabasePolicies(['themes', 'theme_assignments', 'theme_exemplars', 'theme_suggestions', 'segments', 'mask_spans']);
    } else {
        withoutWorkspaceScope([Theme::class, ThemeAssignment::class, ThemeExemplar::class, ThemeSuggestion::class, Segment::class, MaskSpan::class]);
    }
    $this->workspace = actor(Role::Editor)->workspace;
    $this->a = segmentIn($this->workspace, 'Parcel', axis(0));
    $this->source = themeFrom($this->workspace, [$this->a], Theme::PROPOSED);
    $viewer = actor(Role::Viewer, $this->workspace);
    $this->url = themeUrl($viewer, $this->source->id);
    $foreign = actor()->workspace;
    $outside = segmentIn($foreign, 'Foreign parcel', axis(0));
    $other = themeFrom($foreign, [$outside]);
    $id = inWorkspace($this->workspace, function () {
        ThemeExemplar::query()->create(['theme_id' => $this->source->id, 'segment_id' => $this->a]);

        return ThemeSuggestion::query()->create(['theme_id' => $this->source->id, 'kind' => 'split', 'parts' => [[$this->a]], 'analysis_run_id' => $this->source->analysis_run_id])->id;
    });
    call($viewer->token, 'GET', themeUrl($viewer, $other->id))->assertNotFound();
    call($viewer->token, 'GET', themeUrl($viewer).'?board=1')->assertOk()->assertJsonPath('data.active.meta.total', 0);
    call($viewer->token, 'GET', $this->url)->assertOk()->assertJsonPath('data.exemplars.0.id', $this->a);
    call($viewer->token, 'GET', $this->url.'/split?suggestion_id='.$id)->assertOk()->assertJsonPath('data.part_count', 1)->assertJsonPath('data.groups.0.ids', [$this->a]);
})->with(['scope', 'row security']);
