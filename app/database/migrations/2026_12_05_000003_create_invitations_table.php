<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('role', 16);
            // The prefix finds the row; the SHA-256 of the whole secret proves it. The secret is never stored.
            $table->string('prefix', 12)->unique();
            $table->char('secret_hash', 64);
            // All three hold UTC.
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'email']);
        });

        DB::statement("alter table invitations add constraint invitations_role_check check (role in ('owner', 'editor', 'viewer'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
    }
};
