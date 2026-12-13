<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement(<<<'SQL'
            alter table courses
            add column search_vector tsvector
            generated always as (
                to_tsvector('french_unaccent'::regconfig, coalesce(title, ''))
                ||
                to_tsvector('english_unaccent'::regconfig, coalesce(title, ''))
            ) stored
        SQL);

        DB::statement('create index courses_search_vector_index on courses using gin (search_vector)');
    }

    public function down(): void
    {
        DB::statement('drop index if exists courses_search_vector_index');
        DB::statement('alter table courses drop column if exists search_vector');
    }
};
