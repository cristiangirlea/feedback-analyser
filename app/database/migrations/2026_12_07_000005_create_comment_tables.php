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
        Schema::create('comments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('source_id');
            // Masked before it is stored; the original text has no column.
            $table->text('masked_text');
            $table->string('external_id')->nullable();
            $table->string('dedup_key', 64);
            // UTC, as the source gave it.
            $table->timestamp('commented_at')->nullable();
            $table->smallInteger('rating')->nullable();
            $table->string('language', 35)->nullable();
            $table->jsonb('labels')->default('{}');
            // Filled by the pipeline with the ranking of the retrieval package, which has versions.
            $table->tsvector('search_vector')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'id']);
            // An import skips a row it has seen, by this key.
            $table->unique(['workspace_id', 'dedup_key']);
            $table->index(['workspace_id', 'source_id']);
            $table->index(['workspace_id', 'commented_at']);
            $table->foreign(['workspace_id', 'source_id'])->references(['workspace_id', 'id'])->on('sources')->cascadeOnDelete();
        });

        DB::statement('create index comments_search_vector_index on comments using gin (search_vector)');

        Schema::create('mask_spans', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('comment_id');
            $table->unsignedInteger('start_offset');
            $table->unsignedInteger('end_offset');
            $table->string('label', 32);
            // Found by a rule or by a model, never both.
            $table->string('rule', 64)->nullable();
            $table->foreignId('model_id')->nullable()->constrained('models');
            $table->float('score')->nullable();

            $table->index(['workspace_id', 'comment_id']);
            $table->foreign(['workspace_id', 'comment_id'])->references(['workspace_id', 'id'])->on('comments')->cascadeOnDelete();
        });

        DB::statement('alter table mask_spans add constraint mask_spans_found_by_check check (num_nonnulls(rule, model_id) = 1)');
        DB::statement('alter table mask_spans add constraint mask_spans_offsets_check check (start_offset <= end_offset)');

        Schema::create('segments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('comment_id');
            $table->unsignedInteger('ordinal');
            $table->unsignedInteger('start_offset');
            $table->unsignedInteger('end_offset');
            $table->text('masked_text');

            $table->unique(['workspace_id', 'id']);
            $table->unique(['workspace_id', 'comment_id', 'ordinal']);
            $table->foreign(['workspace_id', 'comment_id'])->references(['workspace_id', 'id'])->on('comments')->cascadeOnDelete();
        });

        DB::statement('alter table segments add constraint segments_offsets_check check (start_offset <= end_offset)');

        foreach (['comments', 'mask_spans', 'segments'] as $table) {
            RowSecurity::enable($table);
            RowSecurity::grant($table);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('segments');
        Schema::dropIfExists('mask_spans');
        Schema::dropIfExists('comments');
    }
};
