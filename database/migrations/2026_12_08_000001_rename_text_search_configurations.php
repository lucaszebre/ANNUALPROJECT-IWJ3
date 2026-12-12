<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Old name => ADR-0005 name. Databases migrated before the videos migration was edited
     * (the VPS among them) still have the old names.
     *
     * @var array<string, string>
     */
    private array $renames = [
        'fr_unaccent' => 'french_unaccent',
        'en_unaccent' => 'english_unaccent',
    ];

    public function up(): void
    {
        foreach ($this->renames as $old => $new) {
            if (! $this->exists($old)) {
                continue; // fresh database: the videos migration already created $new
            }

            if (! $this->exists($new)) {
                // regconfig columns store the OID, so the existing search_config values and the
                // generated search_vector keep working after the rename.
                DB::statement("alter text search configuration {$old} rename to {$new}");

                continue;
            }

            // Both exist: a local database migrated with the old names, then migrate:fresh on the
            // new ones (it drops tables, not configurations). Move any row still on the old one,
            // since dropping it would leave a dangling OID, then drop it.
            DB::statement("update transcript_segments set search_config = '{$new}' where search_config = '{$old}'::regconfig");
            DB::statement("drop text search configuration {$old}");
        }
    }

    /**
     * Nothing to undo: the videos migration now creates the ADR-0005 names, and the code only
     * knows those.
     */
    public function down(): void {}

    private function exists(string $config): bool
    {
        return (bool) DB::scalar(
            'select exists (select 1 from pg_ts_config where cfgname = ? and cfgnamespace = current_schema()::regnamespace)',
            [$config],
        );
    }
};
