<?php

declare(strict_types=1);

namespace Citable\Retrieval\Record;

use Citable\Retrieval\Internal\Identifier;
use Citable\Retrieval\Scope;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;

/** Creates and removes the search record table with the trigger that keeps its rows unchanged. */
final class RecordSchema
{
    public const string TABLE = 'retrieval_searches';

    public const string RERANKER = 'reranker';

    public static function create(Connection $connection): void
    {
        [$table, $function, $trigger] = self::names($connection);

        // First, and without OR REPLACE: a function of that name that is not ours stops the migration.
        $connection->statement(<<<SQL
            CREATE FUNCTION {$function}() RETURNS trigger LANGUAGE plpgsql AS \$body\$
            BEGIN
                RAISE EXCEPTION 'search records are immutable';
            END
            \$body\$
            SQL);

        // Named with the prefix: index names share one namespace per schema, whatever the table.
        $index = $connection->getTablePrefix().self::TABLE.'_scope_index';
        $connection->getSchemaBuilder()->create(self::TABLE, function (Blueprint $table) use ($index): void {
            $table->uuid('id')->primary();
            $table->timestampTz('searched_at', 6);
            $table->string('corpus', 100);
            $table->string('mode', 32);
            $table->string('ranking_version', 64);
            $table->string('scope_column', 63);
            $table->string('scope_value', Scope::MAX_VALUE_LENGTH);
            $table->jsonb('scope');
            $table->char('query_digest', 64)->nullable();
            $table->text('query_text')->nullable();
            $table->unsignedInteger('result_limit');
            $table->jsonb('results');
            $table->unsignedInteger('result_count');
            $table->boolean('floor_refused');
            $table->unsignedBigInteger('duration_us');

            // A row policy tells tenants apart by corpus, scope column and scope value together.
            $table->index(['corpus', 'scope_column', 'scope_value', 'searched_at'], $index);
        });

        $connection->statement(
            "CREATE TRIGGER {$trigger} BEFORE UPDATE ON {$table} FOR EACH ROW EXECUTE FUNCTION {$function}()",
        );
    }

    /** The column that names the reranker of a search in the fused mode with rerank; null in every older row. */
    public static function addReranker(Connection $connection): void
    {
        $connection->getSchemaBuilder()->table(self::TABLE, function (Blueprint $table): void {
            $table->string(self::RERANKER, 255)->nullable();
        });
    }

    public static function dropReranker(Connection $connection): void
    {
        $connection->getSchemaBuilder()->table(self::TABLE, function (Blueprint $table): void {
            $table->dropColumn(self::RERANKER);
        });
    }

    public static function drop(Connection $connection): void
    {
        $table = $connection->getTablePrefix().self::TABLE;
        $routine = $table.'_refuse_update';

        // Where the table and its trigger function are now, as the catalogue has them: the search
        // path may have changed since create(), so nothing is worked out from it a second time.
        $tableSchema = $connection->scalar(
            'SELECT n.nspname FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE c.oid = to_regclass(?)',
            [Identifier::quote($table)],
        );
        if (! is_string($tableSchema)) {
            return;
        }
        $functionSchema = $connection->scalar(
            'SELECT n.nspname FROM pg_trigger t JOIN pg_proc p ON p.oid = t.tgfoid JOIN pg_namespace n ON n.oid = p.pronamespace'
            .' WHERE t.tgrelid = to_regclass(?) AND t.tgname = ? AND p.proname = ? AND NOT t.tgisinternal',
            [Identifier::quote($tableSchema).'.'.Identifier::quote($table), $routine, $routine],
        );

        // The trigger goes with its table; the function is the only other thing create() made.
        $connection->statement('DROP TABLE '.Identifier::quote($tableSchema).'.'.Identifier::quote($table));
        if (is_string($functionSchema)) {
            $connection->statement('DROP FUNCTION '.Identifier::quote($functionSchema).'.'.Identifier::quote($routine).'()');
        }
    }

    /**
     * The quoted table, function and trigger names for this connection's prefix and schema.
     *
     * @return array{string, string, string}
     */
    private static function names(Connection $connection): array
    {
        $table = $connection->getTablePrefix().self::TABLE;
        $routine = $table.'_refuse_update';
        $schema = self::schema($connection);
        $qualifier = $schema === null ? '' : Identifier::quote($schema).'.';

        return [$qualifier.Identifier::quote($table), $qualifier.Identifier::quote($routine), Identifier::quote($routine)];
    }

    // PostgreSQL says where this connection creates its tables; a configured path can name a schema that is not there.
    private static function schema(Connection $connection): ?string
    {
        $name = $connection->scalar('SELECT current_schema()');

        return is_string($name) ? $name : null;
    }
}
