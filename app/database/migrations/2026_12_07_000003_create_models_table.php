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
        // The vector type belongs to the database and takes an administrator to add, so it is only looked for.
        if (DB::scalar("select count(*) from pg_extension where extname = 'vector'") !== 1) {
            throw new RuntimeException('The vector extension of pgvector is missing. A database administrator adds it; database/roles.sql shows how.');
        }

        // The registry of pinned models. It sits above a workspace, like users.
        Schema::create('models', function (Blueprint $table): void {
            $table->id();
            $table->string('task', 32);
            $table->string('name');
            $table->string('revision');
            $table->string('file_hash', 128);
            $table->timestamps();

            $table->unique(['task', 'name', 'revision', 'file_hash']);
        });

        RowSecurity::grant('models');
    }

    public function down(): void
    {
        Schema::dropIfExists('models');
    }
};
