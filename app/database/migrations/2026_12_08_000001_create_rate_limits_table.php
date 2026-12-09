<?php

use App\Support\RowSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per rate-limit key and its current window. Above a workspace: it holds hashes and counts, nothing of a workspace.
        Schema::create('rate_limits', function (Blueprint $table): void {
            // An HMAC of the limit's key under the application key, never the key in clear.
            $table->char('key', 64)->primary();
            $table->integer('hits');
            // When the window ends, by the database's clock to the microsecond; the next hit starts a new one.
            $table->timestampTz('resets_at', 6)->index();
        });

        RowSecurity::grant('rate_limits');
    }

    public function down(): void
    {
        Schema::dropIfExists('rate_limits');
    }
};
