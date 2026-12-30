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
        DB::statement('alter table themes
            add column version bigint not null default 1,
            add column model_named boolean not null default false,
            add column naming_failures smallint not null default 0 check (naming_failures between 0 and 3),
            add column merged_into_id bigint,
            add column departed_source_ids jsonb not null default \'[]\',
            add constraint themes_merged_into_foreign foreign key (workspace_id, merged_into_id)
                references themes (workspace_id, id) on delete set null (merged_into_id)');
        DB::statement("create index themes_waiting_for_names on themes (workspace_id, naming_failures, id)
            where named_by = 'model' and not model_named and naming_failures < 3 and status in ('active', 'proposed')");
        DB::statement('create or replace function advance_theme_version() returns trigger language plpgsql as $$
            begin new.version := old.version + 1; return new; end $$');
        DB::statement('create trigger theme_version before update on themes for each row
            when (row(new.version, new.status, new.name, new.named_by, new.model_named, new.description, new.keywords)
                is distinct from row(old.version, old.status, old.name, old.named_by, old.model_named, old.description, old.keywords))
            execute function advance_theme_version()');

        DB::statement('alter table theme_assignments add constraint theme_assignment_membership unique (workspace_id, theme_id, segment_id)');
        Schema::create('theme_exemplars', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('theme_id');
            $table->unsignedBigInteger('segment_id');
            $table->unique(['workspace_id', 'theme_id', 'segment_id']);
            $table->foreign(['workspace_id', 'theme_id', 'segment_id'])
                ->references(['workspace_id', 'theme_id', 'segment_id'])->on('theme_assignments')->cascadeOnDelete();
        });
        RowSecurity::enable('theme_exemplars');
        RowSecurity::grant('theme_exemplars');
    }

    public function down(): void
    {
        Schema::dropIfExists('theme_exemplars');
        DB::statement('alter table theme_assignments drop constraint theme_assignment_membership');
        DB::statement('drop trigger theme_version on themes');
        DB::statement('drop function advance_theme_version()');
        DB::statement('alter table themes drop column version, drop column model_named, drop column naming_failures, drop column merged_into_id, drop column departed_source_ids');
    }
};
