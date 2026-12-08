<?php

use App\Search\CommentCorpus;
use App\Support\RowSecurity;
use Citable\Retrieval\SearchVector;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/*
 * Comments become searchable through the retrieval package. The search vector stays a plain
 * column, filled by a trigger from the masked text alone on every insert and update, so no write
 * path can leave it empty or fill it from anything else; a later ranking version with another
 * text search configuration replaces the function and rewrites the column in batches, without
 * the table rewrite a generated column would need. The package's search records get the one
 * policy, keyed on the corpus and its workspace, and the application may read and add them only.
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

        RowSecurity::enableForSearchRecords(self::RECORDS, CommentCorpus::NAME, CommentCorpus::SCOPE_COLUMN);
        // Append-only for the application, as the package writes it.
        RowSecurity::grant(self::RECORDS, ['select', 'insert']);
    }

    public function down(): void
    {
        RowSecurity::revoke(self::RECORDS);
        RowSecurity::disable(self::RECORDS);

        DB::statement('drop trigger if exists '.self::TRIGGER.' on comments');
        DB::statement('drop function if exists '.RowSecurity::schema().'.'.self::FUNCTION.'()');
    }
};
