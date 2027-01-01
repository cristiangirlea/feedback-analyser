<?php

declare(strict_types=1);

namespace Citable\Retrieval\Tests;

use Citable\Retrieval\Record\RecordSchema;
use Citable\Retrieval\Settings;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

final class RecordSchemaTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $changes
     */
    private function connection(string $name, array $changes): Connection
    {
        self::assertNotNull($this->app);
        $config = $this->app->make(Repository::class);
        $base = $config->get('database.connections.pgsql');
        self::assertIsArray($base);
        $config->set("database.connections.{$name}", [...$base, ...$changes]);

        return DB::connection($name);
    }

    /**
     * @return list<string> the tables a trigger of that name sits on, as schema.table
     */
    private function triggerTables(string $trigger): array
    {
        $rows = DB::select(
            'SELECT n.nspname || \'.\' || c.relname AS place FROM pg_trigger t JOIN pg_class c ON c.oid = t.tgrelid'
            .' JOIN pg_namespace n ON n.oid = c.relnamespace WHERE t.tgname = ? AND NOT t.tgisinternal ORDER BY 1',
            [$trigger],
        );

        return self::places($rows);
    }

    /**
     * @return list<string> the schemas holding a function of that name
     */
    private function functionSchemas(string $function): array
    {
        $rows = DB::select(
            'SELECT n.nspname AS place FROM pg_proc p JOIN pg_namespace n ON n.oid = p.pronamespace WHERE p.proname = ? ORDER BY 1',
            [$function],
        );

        return self::places($rows);
    }

    /**
     * @param  array<array-key, mixed>  $rows
     * @return list<string>
     */
    private static function places(array $rows): array
    {
        $places = [];
        foreach ($rows as $row) {
            self::assertIsObject($row);
            $place = get_object_vars($row)['place'] ?? null;
            self::assertIsString($place);
            $places[] = $place;
        }

        return $places;
    }

    public function test_a_table_prefix_reaches_the_trigger_and_the_function(): void
    {
        $prefixed = $this->connection('prefixed', ['prefix' => 'tenant_']);
        $name = 'tenant_retrieval_searches_refuse_update';

        try {
            RecordSchema::create($prefixed);

            self::assertSame(['public.tenant_retrieval_searches'], $this->triggerTables($name));
            self::assertSame(['public'], $this->functionSchemas($name));
            self::assertSame(['public.retrieval_searches'], $this->triggerTables('retrieval_searches_refuse_update'));

            $this->note(1, 1, 'the parcel arrived late');
            $this->retrieverWith(new Settings(connection: 'prefixed'));
            $id = $this->search('parcel')->recordId;

            self::assertSame(1, $prefixed->table('retrieval_searches')->count());
            self::assertSame(0, $this->recordCount());
            try {
                $prefixed->table('retrieval_searches')->where('id', $id)->update(['corpus' => 'changed']);
                self::fail('The update went through.');
            } catch (QueryException $e) {
                self::assertStringContainsString('immutable', $e->getMessage());
            }
        } finally {
            RecordSchema::drop($prefixed);
        }

        self::assertSame([], $this->triggerTables($name));
        self::assertSame([], $this->functionSchemas($name));
        // The unprefixed table of the same database keeps its own trigger and function.
        self::assertSame(['public.retrieval_searches'], $this->triggerTables('retrieval_searches_refuse_update'));
        self::assertSame(['public'], $this->functionSchemas('retrieval_searches_refuse_update'));
    }

    public function test_the_function_lands_in_the_schema_of_the_connection(): void
    {
        DB::unprepared('CREATE SCHEMA retrieval_side');
        $side = $this->connection('side', ['search_path' => 'retrieval_side']);

        try {
            RecordSchema::create($side);

            self::assertSame(
                ['public.retrieval_searches', 'retrieval_side.retrieval_searches'],
                $this->triggerTables('retrieval_searches_refuse_update'),
            );
            self::assertSame(['public', 'retrieval_side'], $this->functionSchemas('retrieval_searches_refuse_update'));

            RecordSchema::drop($side);

            self::assertSame(['public.retrieval_searches'], $this->triggerTables('retrieval_searches_refuse_update'));
            self::assertSame(['public'], $this->functionSchemas('retrieval_searches_refuse_update'));
        } finally {
            DB::unprepared('DROP SCHEMA retrieval_side CASCADE');
        }
    }

    public function test_a_search_path_whose_first_schema_is_missing_uses_the_schema_postgresql_reports(): void
    {
        $path = $this->connection('path', ['prefix' => 'sp_', 'search_path' => 'retrieval_missing,public']);
        $name = 'sp_retrieval_searches_refuse_update';

        try {
            RecordSchema::create($path);

            self::assertSame(['public.sp_retrieval_searches'], $this->triggerTables($name));
            self::assertSame(['public'], $this->functionSchemas($name));
        } finally {
            RecordSchema::drop($path);
        }

        self::assertSame([], $this->functionSchemas($name));
    }

    public function test_removal_follows_the_catalogue_when_the_search_path_changed_since_creation(): void
    {
        $moved = $this->connection('moved', ['prefix' => 'mv_', 'search_path' => 'retrieval_future,public']);
        $name = 'mv_retrieval_searches_refuse_update';

        try {
            // The first schema of the path does not exist yet, so everything lands in public.
            RecordSchema::create($moved);
            self::assertSame(['public'], $this->functionSchemas($name));

            DB::unprepared('CREATE SCHEMA retrieval_future');
            DB::unprepared(
                'CREATE FUNCTION retrieval_future.mv_retrieval_searches_refuse_update() RETURNS trigger LANGUAGE plpgsql AS $f$ BEGIN RETURN NEW; END $f$',
            );
            self::assertSame('retrieval_future', $moved->scalar('SELECT current_schema()'));

            RecordSchema::drop($moved);

            // Ours is gone from public; the one of the same name in the new first schema is untouched.
            self::assertSame(['retrieval_future'], $this->functionSchemas($name));
            self::assertSame([], $this->triggerTables($name));
            self::assertNull(DB::scalar("SELECT to_regclass('public.mv_retrieval_searches')"));
        } finally {
            DB::unprepared('DROP SCHEMA IF EXISTS retrieval_future CASCADE');
            DB::unprepared('DROP TABLE IF EXISTS public.mv_retrieval_searches');
            DB::unprepared('DROP FUNCTION IF EXISTS public.mv_retrieval_searches_refuse_update()');
        }
    }

    public function test_removal_of_what_is_not_there_does_nothing(): void
    {
        $absent = $this->connection('absent', ['prefix' => 'gone_']);

        RecordSchema::drop($absent);

        self::assertSame(['public'], $this->functionSchemas('retrieval_searches_refuse_update'));
    }

    public function test_the_index_starts_with_the_corpus_the_scope_column_and_the_scope_value(): void
    {
        $definition = DB::scalar("SELECT indexdef FROM pg_indexes WHERE indexname = 'retrieval_searches_scope_index'");

        self::assertIsString($definition);
        self::assertStringContainsString('(corpus, scope_column, scope_value, searched_at)', $definition);
    }

    public function test_a_function_of_the_same_name_that_is_not_ours_is_left_alone(): void
    {
        $other = $this->connection('other', ['prefix' => 'other_']);
        DB::unprepared(
            'CREATE FUNCTION public.other_retrieval_searches_refuse_update() RETURNS trigger LANGUAGE plpgsql AS $f$ BEGIN RETURN NEW; END $f$',
        );

        try {
            try {
                RecordSchema::create($other);
                self::fail('The function of another owner was replaced.');
            } catch (QueryException $e) {
                self::assertSame('42723', $e->getCode());
            }

            self::assertFalse($other->getSchemaBuilder()->hasTable('retrieval_searches'));
            $body = DB::selectOne("SELECT prosrc FROM pg_proc WHERE proname = 'other_retrieval_searches_refuse_update'");
            self::assertIsObject($body);
            $source = get_object_vars($body)['prosrc'] ?? null;
            self::assertIsString($source);
            self::assertStringContainsString('RETURN NEW', $source);
        } finally {
            DB::unprepared('DROP FUNCTION IF EXISTS public.other_retrieval_searches_refuse_update()');
        }
    }

    public function test_the_answers_table_takes_the_prefix_and_goes_without_touching_the_others(): void
    {
        $prefixed = $this->connection('answers', ['prefix' => 'tenant_']);
        $name = 'tenant_retrieval_answers_refuse_update';

        try {
            RecordSchema::createAnswers($prefixed);

            self::assertSame(['public.tenant_retrieval_answers'], $this->triggerTables($name));
            self::assertSame(['public'], $this->functionSchemas($name));
            self::assertFalse($prefixed->getSchemaBuilder()->hasTable('retrieval_searches'));
            self::assertTrue($prefixed->getSchemaBuilder()->hasTable('retrieval_answers'));
        } finally {
            RecordSchema::dropAnswers($prefixed);
        }

        self::assertFalse($prefixed->getSchemaBuilder()->hasTable('retrieval_answers'));

        self::assertSame([], $this->triggerTables($name));
        self::assertSame([], $this->functionSchemas($name));
        self::assertSame(['public.retrieval_answers'], $this->triggerTables('retrieval_answers_refuse_update'));
        self::assertSame(['public.retrieval_searches'], $this->triggerTables('retrieval_searches_refuse_update'));
    }
}
