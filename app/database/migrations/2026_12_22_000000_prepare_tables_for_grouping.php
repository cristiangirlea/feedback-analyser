<?php

use App\Support\RowSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A segment's vector was offered to the existing themes once; the scheduled run still groups it while it has no theme.
        DB::statement('alter table segments add column theme_checked_at timestamp(0), add column theme_checked_model_id bigint');
        DB::statement('create index segments_theme_unchecked_index on segments (workspace_id, theme_checked_model_id, id)');

        DB::statement('alter table workspaces add column theme_passes jsonb');
        DB::statement('alter table segments add column theme_group_pass_id bigint');
        DB::statement('alter table theme_assignments alter column distance drop not null');

        // One theme per segment, so a retry can never store an assignment twice.
        DB::statement('create unique index theme_assignments_segment_unique on theme_assignments (workspace_id, segment_id)');

        DB::statement('create index theme_assignments_run_index on theme_assignments (workspace_id, analysis_run_id)');
        DB::statement('alter table themes add column member_count bigint not null default 0 check (member_count >= 0)');
        DB::statement('alter table themes no force row level security');
        DB::statement('alter table theme_assignments no force row level security');
        DB::statement('alter table embeddings no force row level security');
        DB::statement('update themes t set member_count = counts.total from (select a.workspace_id, a.theme_id, e.model_id, count(*) as total from theme_assignments a join embeddings e on e.workspace_id = a.workspace_id and e.segment_id = a.segment_id group by a.workspace_id, a.theme_id, e.model_id) counts where t.workspace_id = counts.workspace_id and t.id = counts.theme_id and t.centre_model_id = counts.model_id');
        DB::statement('update themes set centre = null, centre_model_id = null where member_count = 0 and centre is not null');
        DB::statement('alter table embeddings force row level security');
        DB::statement('alter table theme_assignments force row level security');
        DB::statement('alter table themes force row level security');

        // The run that found the theme; a theme outlives its run.
        DB::statement('alter table themes add column analysis_run_id bigint, add constraint themes_analysis_run_foreign foreign key (workspace_id, analysis_run_id) references analysis_runs (workspace_id, id) on delete set null (analysis_run_id)');

        // A person's edit as a rule every later run obeys: segments together, apart, or in a theme. Ids only.
        Schema::create('theme_rules', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 16);
            $table->unsignedBigInteger('theme_id')->nullable();
            // Lists of segment ids: one list, or for cannot_link two or more that stay apart.
            $table->jsonb('groups');
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            $table->foreign(['workspace_id', 'theme_id'])->references(['workspace_id', 'id'])->on('themes')->cascadeOnDelete();
        });

        DB::statement("alter table theme_rules add constraint theme_rules_kind_check check (kind in ('must_link', 'cannot_link', 'items_in_theme'))");
        DB::statement("alter table theme_rules add constraint theme_rules_theme_check check ((kind = 'items_in_theme') = (theme_id is not null))");
        // Ids by shape, so no text fits: an array of arrays of whole numbers, one array unless the segments are kept apart. Strict, as lax mode would look inside each array.
        DB::statement('alter table theme_rules add constraint theme_rules_groups_check check (jsonb_typeof(groups) = \'array\' and jsonb_array_length(groups) >= 1 and (kind = \'cannot_link\') = (jsonb_array_length(groups) >= 2) and not jsonb_path_exists(groups, \'strict $[*] ? (@.type() != "array" || @.size() == 0)\') and not jsonb_path_exists(groups, \'strict $[*][*] ? (@.type() != "number" || @ < 1 || @.floor() != @)\'))');

        // Merges and splits a run suggests, kept for a person; nothing applies them.
        Schema::create('theme_suggestions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('analysis_run_id');
            $table->string('kind', 8);
            $table->unsignedBigInteger('theme_id');
            $table->unsignedBigInteger('other_theme_id')->nullable();
            $table->float('distance')->nullable();
            // For a split: the groups of segment ids the run found in the theme.
            $table->jsonb('parts')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'theme_id']);
            $table->foreign(['workspace_id', 'analysis_run_id'])->references(['workspace_id', 'id'])->on('analysis_runs')->cascadeOnDelete();
            $table->foreign(['workspace_id', 'theme_id'])->references(['workspace_id', 'id'])->on('themes')->cascadeOnDelete();
            $table->foreign(['workspace_id', 'other_theme_id'])->references(['workspace_id', 'id'])->on('themes')->cascadeOnDelete();
        });

        DB::statement("alter table theme_suggestions add constraint theme_suggestions_kind_check check (kind in ('merge', 'split'))");
        DB::statement("alter table theme_suggestions add constraint theme_suggestions_shape_check check (case kind when 'merge' then other_theme_id is not null and distance is not null and parts is null else other_theme_id is null and distance is null and parts is not null end)");
        DB::statement('alter table theme_suggestions add constraint theme_suggestions_parts_check check (parts is null or (jsonb_typeof(parts) = \'array\' and not jsonb_path_exists(parts, \'strict $[*] ? (@.type() != "array")\') and not jsonb_path_exists(parts, \'strict $[*][*] ? (@.type() != "number" || @ < 1 || @.floor() != @)\')))');

        DB::statement("create unique index theme_suggestions_pair_unique on theme_suggestions (workspace_id, least(theme_id, other_theme_id), greatest(theme_id, other_theme_id)) where kind = 'merge'");

        foreach (['theme_rules', 'theme_suggestions'] as $table) {
            RowSecurity::enable($table);
            RowSecurity::grant($table);
        }
    }

    public function down(): void
    {
        DB::statement('alter table workspaces drop column theme_passes');
        DB::statement('alter table segments drop column theme_group_pass_id');
        DB::statement('alter table theme_assignments no force row level security');
        DB::statement('update theme_assignments set distance = 0 where distance is null');
        DB::statement('alter table theme_assignments alter column distance set not null');
        Schema::dropIfExists('theme_suggestions');
        Schema::dropIfExists('theme_rules');
        DB::statement('alter table analysis_runs no force row level security');
        DB::statement('alter table themes no force row level security');
        // Keep the run link until the themes with no surviving assignment have been identified.
        DB::statement("delete from themes t using analysis_runs r
            where t.workspace_id = r.workspace_id and t.analysis_run_id = r.id and r.kind in ('themes_group', 'themes_assign')
            and not exists (
                select 1 from theme_assignments a
                join analysis_runs kept on kept.workspace_id = a.workspace_id and kept.id = a.analysis_run_id
                where a.workspace_id = t.workspace_id and a.theme_id = t.id and kept.kind not in ('themes_group', 'themes_assign')
            )");
        DB::statement('alter table themes force row level security');
        DB::statement('alter table themes drop constraint themes_analysis_run_foreign, drop column analysis_run_id');
        DB::statement('alter table themes drop column member_count');
        DB::statement("delete from analysis_runs where kind in ('themes_group', 'themes_assign')");
        DB::statement('alter table analysis_runs force row level security');
        DB::statement('alter table theme_assignments force row level security');
        DB::statement('drop index if exists theme_assignments_run_index');
        DB::statement('drop index if exists theme_assignments_segment_unique');
        DB::statement('drop index if exists segments_theme_unchecked_index');
        DB::statement('alter table segments drop column theme_checked_at, drop column theme_checked_model_id');
    }
};
