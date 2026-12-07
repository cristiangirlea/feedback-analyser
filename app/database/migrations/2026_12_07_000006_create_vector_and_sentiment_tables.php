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
        // A vector belongs to a segment or to a comment; a long comment has one per window.
        Schema::create('embeddings', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('comment_id')->nullable();
            $table->unsignedBigInteger('segment_id')->nullable();
            $table->unsignedSmallInteger('window_ordinal')->default(0);
            $table->foreignId('model_id')->constrained('models');
            $table->vector('embedding', 384);

            $table->foreign(['workspace_id', 'comment_id'])->references(['workspace_id', 'id'])->on('comments')->cascadeOnDelete();
            $table->foreign(['workspace_id', 'segment_id'])->references(['workspace_id', 'id'])->on('segments')->cascadeOnDelete();
        });

        DB::statement('alter table embeddings add constraint embeddings_target_check check (num_nonnulls(comment_id, segment_id) = 1)');
        DB::statement('create unique index embeddings_segment_unique on embeddings (workspace_id, segment_id, model_id) where segment_id is not null');
        DB::statement('create unique index embeddings_comment_unique on embeddings (workspace_id, comment_id, window_ordinal, model_id) where comment_id is not null');

        Schema::create('sentiments', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('comment_id')->nullable();
            $table->unsignedBigInteger('segment_id')->nullable();
            $table->string('label', 16);
            $table->float('score');
            $table->foreignId('model_id')->constrained('models');

            $table->foreign(['workspace_id', 'comment_id'])->references(['workspace_id', 'id'])->on('comments')->cascadeOnDelete();
            $table->foreign(['workspace_id', 'segment_id'])->references(['workspace_id', 'id'])->on('segments')->cascadeOnDelete();
        });

        DB::statement('alter table sentiments add constraint sentiments_target_check check (num_nonnulls(comment_id, segment_id) = 1)');
        DB::statement("alter table sentiments add constraint sentiments_label_check check (label in ('positive', 'neutral', 'negative'))");
        DB::statement('create unique index sentiments_segment_unique on sentiments (workspace_id, segment_id, model_id) where segment_id is not null');
        DB::statement('create unique index sentiments_comment_unique on sentiments (workspace_id, comment_id, model_id) where comment_id is not null');

        foreach (['embeddings', 'sentiments'] as $table) {
            RowSecurity::enable($table);
            RowSecurity::grant($table);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sentiments');
        Schema::dropIfExists('embeddings');
    }
};
