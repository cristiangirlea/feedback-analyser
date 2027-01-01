<?php

namespace App\Console\Commands;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use RuntimeException;

trait EvaluationScratch
{
    private function scratchError(mixed $first, mixed $second, mixed $output): ?string
    {
        foreach ([$first, $second, $output] as $path) {
            if (! is_string($path) || $path === '' || $path === '-' || str_contains($path, '://')) {
                return 'invalid_options';
            }
        }
        if (app()->isProduction() && ! $this->option('scratch')) {
            return 'scratch_required';
        }
        $metadata = $output.'.json';
        if (file_exists($output) || is_link($output) || file_exists($metadata) || is_link($metadata)) {
            return 'output_exists';
        }

        return null;
    }

    private function guardDatabase(): void
    {
        if (! DB::scalar(<<<'SQL'
            select right(current_database(), 5) = '_test' and current_user = ?
                and not (rolsuper or rolbypassrls or pg_has_role((select relowner from pg_class where oid = 'workspaces'::regclass), 'USAGE'))
            from pg_roles where rolname = current_user
            SQL, [Config::string('database.connections.pgsql.username')])) {
            throw new RuntimeException;
        }
        DB::statement('lock table workspaces in share row exclusive mode nowait');
        // Every comment has a workspace by foreign key. A scoped count can hide them both.
        if (DB::scalar('select exists (select from app_workspace_ids())')) {
            throw new RuntimeException;
        }
    }

    /** @param  array<string, mixed> $record */
    private function publish(string $folder, string $output, string $rows, array $record): string
    {
        $metadata = $output.'.json';
        $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)."\n";
        if (@file_put_contents($folder.'/rows', $rows) !== strlen($rows)
            || @file_put_contents($folder.'/record', $json) !== strlen($json)
            || ! @link($folder.'/record', $metadata)) {
            throw new RuntimeException;
        }
        if (! @link($folder.'/rows', $output)) {
            @unlink($metadata);
            throw new RuntimeException;
        }

        return rtrim($json);
    }
}
