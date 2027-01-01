<?php

declare(strict_types=1);

use Citable\Retrieval\Record\RecordSchema;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function getConnection(): ?string
    {
        $connection = Config::get('retrieval.connection');

        return is_string($connection) ? $connection : null;
    }

    public function up(): void
    {
        RecordSchema::createAnswers(DB::connection($this->getConnection()));
    }

    public function down(): void
    {
        RecordSchema::dropAnswers(DB::connection($this->getConnection()));
    }
};
