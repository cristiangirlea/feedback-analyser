<?php

use App\Search\AskCorpus;
use App\Support\RowSecurity;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('create view '.AskCorpus::VECTOR_VIEW.' with (security_invoker = true) as
            select e.workspace_id, e.comment_id, e.model_id, e.embedding
            from embeddings e
            join workspaces w on w.id = e.workspace_id and w.embedding_model_id = e.model_id
            where e.comment_id is not null');
        RowSecurity::grantInvokerView(AskCorpus::VECTOR_VIEW);
    }

    public function down(): void
    {
        RowSecurity::revoke(AskCorpus::VECTOR_VIEW);
        DB::statement('drop view '.AskCorpus::VECTOR_VIEW);
    }
};
