<?php

use App\Support\RowSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    // The tables above a workspace that exist so far. The workspace tables follow once they have their policy.
    private const array TABLES = ['users', 'cache', 'cache_locks'];

    public function up(): void
    {
        DB::statement('grant usage on schema '.RowSecurity::schema().' to '.RowSecurity::applicationRole());

        foreach (self::TABLES as $table) {
            RowSecurity::grant($table);
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            RowSecurity::revoke($table);
        }

        DB::statement('revoke usage on schema '.RowSecurity::schema().' from '.RowSecurity::applicationRole());
    }
};
