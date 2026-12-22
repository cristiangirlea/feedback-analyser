<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // Set only by the demo seed, so it finds its own workspace and source again and never ones a person made.
        DB::statement('alter table workspaces add column demo boolean not null default false');
        DB::statement('alter table sources add column demo boolean not null default false');
    }

    public function down(): void
    {
        DB::statement('alter table sources drop column demo');
        DB::statement('alter table workspaces drop column demo');
    }
};
