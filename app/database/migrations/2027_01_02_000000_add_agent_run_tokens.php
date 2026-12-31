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
        Schema::table('agent_runs', function (Blueprint $table): void {
            $table->unsignedInteger('tool_calls')->default(0);
        });
        DB::statement('alter table agent_runs add constraint tool_calls_nonnegative check (tool_calls >= 0)');

        Schema::create('agent_run_tokens', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('agent_run_id');
            $table->string('prefix', 12)->unique();
            $table->char('token_hash', 64);
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'agent_run_id']);
            $table->foreign(['workspace_id', 'agent_run_id'])->references(['workspace_id', 'id'])->on('agent_runs')->cascadeOnDelete();
        });

        RowSecurity::enable('agent_run_tokens');
        RowSecurity::allowLookup('agent_run_tokens');
        RowSecurity::grant('agent_run_tokens');

        $schema = RowSecurity::schema();
        $switch = RowSecurity::LOOKUP_SETTING;
        DB::statement(<<<SQL
            create function app_run_token_by_secret(p_prefix text, p_hash text) returns setof {$schema}.agent_run_tokens
            language plpgsql security definer set search_path = pg_catalog, pg_temp
            as \$\$
            begin
                perform set_config('{$switch}', 'on', true);
                return query select t.* from {$schema}.agent_run_tokens t where t.prefix = p_prefix and t.token_hash = p_hash;
                perform set_config('{$switch}', 'off', true);
            end
            \$\$
            SQL);
        DB::statement('revoke all on function app_run_token_by_secret(text, text) from public');
        DB::statement('grant execute on function app_run_token_by_secret(text, text) to '.RowSecurity::applicationRole());

        DB::statement("create unique index tool_refusal_per_run on audit_log (workspace_id, subject_id) where action = 'tool.refused' and subject_type = 'agent_run'");
    }

    public function down(): void
    {
        DB::statement('drop index tool_refusal_per_run');
        DB::statement('drop function app_run_token_by_secret(text, text)');
        Schema::dropIfExists('agent_run_tokens');
        Schema::table('agent_runs', function (Blueprint $table): void {
            $table->dropColumn('tool_calls');
        });
    }
};
