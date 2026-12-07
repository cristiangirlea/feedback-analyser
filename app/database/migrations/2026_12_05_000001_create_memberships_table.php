<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memberships', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // Restricted: deleting a person must not silently remove a workspace's last owner.
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('role', 16);
            $table->timestamps();

            $table->unique(['workspace_id', 'user_id']);
            $table->index('user_id');
        });

        // The database refuses a role the application does not know.
        DB::statement("alter table memberships add constraint memberships_role_check check (role in ('owner', 'editor', 'viewer'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('memberships');
    }
};
