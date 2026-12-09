<?php

use App\Search\CommentCorpus;
use App\Support\RowSecurity;
use App\Support\WorkspaceSession;
use Citable\Retrieval\SearchVector;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Comments become searchable through the retrieval package. The search vector stays a plain
 * column, filled by a trigger from the masked text alone on every insert and update, so no write
 * path can leave it empty or fill it from anything else; a later ranking version with another
 * text search configuration replaces the function and rewrites the column in batches, without
 * the table rewrite a generated column would need. Comments stored before the trigger get their
 * vector when it is installed. The package searches a view of the comments that adds the import
 * each came from; it runs with the caller's rights, so the policies of the tables under it apply.
 * The package's search records get the one policy, keyed on the corpus and its workspace, and the
 * application may read and add them only.
 */
return new class extends Migration
{
    private const string FUNCTION = 'comments_fill_search_vector';

    private const string TRIGGER = 'comments_search_vector';

    private const string RECORDS = 'retrieval_searches';

    public function up(): void
    {
        $vector = SearchVector::expression(new CommentCorpus, CommentCorpus::ranking());
        $function = RowSecurity::schema().'.'.self::FUNCTION;

        // The package's expression names the column bare, so it reads it from a one-row select of the new row.
        DB::statement(<<<SQL
            create or replace function {$function}() returns trigger language plpgsql
            set search_path = pg_catalog, pg_temp
            as \$body\$
            begin
                new.search_vector := (select {$vector} from (select new.masked_text as masked_text) as d);
                return new;
            end
            \$body\$
            SQL);
        // Nobody calls it; the trigger runs it whatever the caller may execute.
        DB::statement("revoke all on function {$function}() from public");
        DB::statement('create trigger '.self::TRIGGER." before insert or update on comments for each row execute function {$function}()");
        $this->fillExistingVectors();

        // A comment's import is the first import that stored its row, as the API reports it.
        DB::statement('create view '.CommentCorpus::VIEW.' with (security_invoker = true) as'
            .' select c.id, c.workspace_id, c.source_id, c.masked_text, c.search_vector, c.commented_at, c.rating, c.language,'
            .' (select r.import_id from import_rows r'
            ." where r.workspace_id = c.workspace_id and r.dedup_key = c.dedup_key and r.status = 'stored'"
            .' order by r.id limit 1) as '.CommentCorpus::IMPORT_COLUMN
            .' from comments c');
        RowSecurity::grantInvokerView(CommentCorpus::VIEW);

        RowSecurity::enableForSearchRecords(self::RECORDS, CommentCorpus::NAME, CommentCorpus::SCOPE_COLUMN);
        // Append-only for the application, as the package writes it.
        RowSecurity::grant(self::RECORDS, ['select', 'insert']);
    }

    public function down(): void
    {
        RowSecurity::revoke(self::RECORDS);
        RowSecurity::disable(self::RECORDS);

        RowSecurity::revoke(CommentCorpus::VIEW);
        DB::statement('drop view if exists '.CommentCorpus::VIEW);
        DB::statement('drop trigger if exists '.self::TRIGGER.' on comments');
        DB::statement('drop function if exists '.RowSecurity::schema().'.'.self::FUNCTION.'()');
    }

    /**
     * Rewrites every stored comment once, each inside its own workspace, so the trigger fills its
     * vector from its masked text. The owning role is bound by the policies too: only the list of
     * workspaces is read with the policy lifted, for that one statement.
     */
    private function fillExistingVectors(): void
    {
        DB::statement('alter table workspaces no force row level security');
        try {
            $workspaces = array_map(intval(...), array_column(DB::select('select id from workspaces order by id'), 'id'));
        } finally {
            DB::statement('alter table workspaces force row level security');
        }

        $previous = DB::scalar("select current_setting('".WorkspaceSession::SETTING."', true)");
        try {
            foreach ($workspaces as $workspace) {
                DB::select('select set_config(?, ?, false)', [WorkspaceSession::SETTING, (string) $workspace]);
                DB::update('update comments set masked_text = masked_text where workspace_id = ?', [$workspace]);
            }
        } finally {
            DB::select('select set_config(?, ?, false)', [WorkspaceSession::SETTING, is_string($previous) ? $previous : '']);
        }
    }
};
