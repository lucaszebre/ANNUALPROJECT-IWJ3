<?php

use App\Enums\VideoLanguage;
use App\Models\TranscriptSegment;
use App\Models\Video;
use Illuminate\Support\Facades\DB;

function runRenameMigration(): void
{
    (require database_path('migrations/2026_12_08_000001_rename_text_search_configurations.php'))->up();
}

/**
 * @return list<string>
 */
function unaccentConfigs(): array
{
    return DB::table('pg_ts_config')
        ->where('cfgname', 'like', '%unaccent')
        ->orderBy('cfgname')
        ->pluck('cfgname')
        ->all();
}

it('renames the configurations of a database migrated with the old names', function () {
    // The state of the VPS: the videos migration ran before its names were changed.
    DB::statement('alter text search configuration french_unaccent rename to fr_unaccent');
    DB::statement('alter text search configuration english_unaccent rename to en_unaccent');

    $video = Video::factory()->create(['language' => VideoLanguage::French]);
    $segment = TranscriptSegment::factory()->for($video)->create([
        'text' => 'On écrit une fonction récursive.',
        'search_config' => 'fr_unaccent',
    ]);

    runRenameMigration();

    expect(unaccentConfigs())->toBe(['english_unaccent', 'french_unaccent'])
        ->and(TranscriptSegment::search('fonctions recursives')->pluck('id')->all())->toBe([$segment->id]);
});

it('drops the old configurations left next to the new ones', function () {
    // A local database migrated with the old names, then migrate:fresh with the new ones.
    DB::statement('create text search configuration fr_unaccent (copy = french_unaccent)');
    DB::statement('create text search configuration en_unaccent (copy = english_unaccent)');

    $video = Video::factory()->create(['language' => VideoLanguage::French]);
    $segment = TranscriptSegment::factory()->for($video)->create([
        'text' => 'On écrit une fonction récursive.',
        'search_config' => 'fr_unaccent',
    ]);

    runRenameMigration();

    expect(unaccentConfigs())->toBe(['english_unaccent', 'french_unaccent'])
        ->and(DB::scalar('select search_config::text from transcript_segments where id = ?', [$segment->id]))->toBe('french_unaccent')
        ->and(TranscriptSegment::search('fonctions recursives')->pluck('id')->all())->toBe([$segment->id]);
});

it('changes nothing on a fresh database', function () {
    runRenameMigration();

    expect(unaccentConfigs())->toBe(['english_unaccent', 'french_unaccent']);
});
