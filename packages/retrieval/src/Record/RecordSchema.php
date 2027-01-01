<?php

declare(strict_types=1);

namespace Citable\Retrieval\Record;

use Citable\Retrieval\Internal\Identifier;
use Citable\Retrieval\Scope;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;

/** Creates and removes the record tables with their update triggers. */
final class RecordSchema
{
    public const string TABLE = 'retrieval_searches';

    public const string ANSWERS = 'retrieval_answers';

    public const string RERANKER = 'reranker';

    public static function create(Connection $connection): void
    {
        self::createTable($connection, self::TABLE, 'search', static function (Blueprint $table): void {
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
        });
    }

    public static function createAnswers(Connection $connection): void
    {
        self::createTable($connection, self::ANSWERS, 'answer', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->timestampTz('answered_at', 6);
            // The search recorder may store its rows elsewhere.
            $table->uuid('search_id');
            $table->string('corpus', 100);
            $table->string('scope_column', 63);
            $table->string('scope_value', Scope::MAX_VALUE_LENGTH);
            $table->string('mode', 32);
            $table->double('deciding_score')->nullable();
            $table->double('threshold')->nullable();
            $table->string('outcome', 32);
            $table->string('writer', 255)->nullable();
            $table->jsonb('claims');
            $table->jsonb('dropped_counts');
            $table->unsignedBigInteger('writer_duration_us')->nullable();
        });
    }

    /** @param  callable(Blueprint): void  $columns */
    private static function createTable(Connection $connection, string $name, string $kind, callable $columns): void
    {
        [$table, $function, $trigger] = self::names($connection, $name);

        // First, and without OR REPLACE: a function of that name that is not ours stops the migration.
        $connection->statement(<<<SQL
            CREATE FUNCTION {$function}() RETURNS trigger LANGUAGE plpgsql AS \$body\$
            BEGIN
                RAISE EXCEPTION '{$kind} records are immutable';
            END
            \$body\$
            SQL);

        // Named with the prefix: index names share one namespace per schema, whatever the table.
        $index = $connection->getTablePrefix().$name.'_scope_index';
        $connection->getSchemaBuilder()->create($name, static function (Blueprint $table) use ($index, $columns, $kind): void {
            $columns($table);

            // A row policy tells tenants apart by corpus, scope column and scope value together.
            $table->index(['corpus', 'scope_column', 'scope_value', $kind === 'search' ? 'searched_at' : 'answered_at'], $index);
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
        self::dropTable($connection, self::TABLE);
    }

    public static function dropAnswers(Connection $connection): void
    {
        self::dropTable($connection, self::ANSWERS);
    }

    private static function dropTable(Connection $connection, string $name): void
    {
        $table = $connection->getTablePrefix().$name;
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
    private static function names(Connection $connection, string $name): array
    {
        $table = $connection->getTablePrefix().$name;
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
