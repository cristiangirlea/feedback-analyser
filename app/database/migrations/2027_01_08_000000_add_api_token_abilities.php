<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        // A release that knows no abilities may still insert beside this one, and its tokens carry the full role.
        DB::statement('alter table api_tokens add column can_write boolean not null default true');
    }

    public function down(): void
    {
        // Without the column a read-only token would gain the full role, so it ends here.
        DB::statement('alter table api_tokens no force row level security');
        DB::statement("update api_tokens set revoked_at = now() at time zone 'utc' where not can_write and revoked_at is null");
        DB::statement('alter table api_tokens force row level security');
        DB::statement('alter table api_tokens drop column can_write');
    }
};
