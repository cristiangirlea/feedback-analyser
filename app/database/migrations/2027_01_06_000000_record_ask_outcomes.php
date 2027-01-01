<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('model_id');
            $table->string('outcome', 32)->nullable();
            $table->string('writer', 255)->nullable();
        });
        DB::statement('alter table questions no force row level security');
        DB::statement("update questions set outcome = case when answer is not null then 'answered' else 'no_claims' end");
        DB::statement('alter table questions force row level security');
        DB::statement('alter table questions alter column outcome set not null');
        DB::statement("alter table questions add constraint questions_outcome_check check (outcome in ('answered', 'nothing_found', 'below_threshold', 'no_claims'))");
    }

    public function down(): void
    {
        Schema::table('questions', function (Blueprint $table): void {
            $table->dropColumn(['outcome', 'writer']);
            $table->foreignId('model_id')->nullable()->constrained('models');
        });
    }
};
