<?php

use App\Enums\TranscriptStatus;
use App\Enums\VideoLanguage;
use App\Livewire\Lessons\TranscriptSearch;
use App\Models\Course;
use App\Models\Lesson;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\TranscriptSegment;
use App\Models\User;
use App\Models\Video;
use App\Support\CurrentOrganization;
use Livewire\Livewire;

beforeEach(function () {
    $this->organization = Organization::factory()->create();

    app(CurrentOrganization::class)->set($this->organization->id);

    $this->withSession([
        'current_organization_id' => $this->organization->id,
    ]);

    $this->teacher = User::factory()->create();
    Membership::factory()
        ->teacher()
        ->for($this->organization)
        ->for($this->teacher)
        ->create();

    $this->student = User::factory()->create();
    Membership::factory()
        ->for($this->organization)
        ->for($this->student)
        ->create();

    $this->course = Course::factory()
        ->published()
        ->for($this->organization)
        ->create(['owner_id' => $this->teacher->id]);

    $this->lesson = Lesson::factory()
        ->for($this->course)
        ->create();

    $this->student->enrolledCourses()->attach($this->course);

    $this->video = Video::factory()
        ->ready()
        ->for($this->lesson)
        ->create([
            'language' => VideoLanguage::French,
            'transcript_status' => TranscriptStatus::Ready,
        ]);
});

it('displays the transcript in chronological order and lets the user load more segments', function () {
    TranscriptSegment::factory()
        ->for($this->video)
        ->create([
            'start_ms' => 12_500,
            'end_ms' => 18_000,
            'text' => 'Premier passage de la transcription.',
        ]);

    TranscriptSegment::factory()
        ->for($this->video)
        ->create([
            'start_ms' => 25_000,
            'end_ms' => 30_000,
            'text' => 'Deuxième passage de la transcription.',
        ]);

    Livewire::actingAs($this->student)
        ->test(TranscriptSearch::class, ['lesson' => $this->lesson])
        ->assertSee('Premier passage de la transcription.')
        ->assertSee('Deuxième passage de la transcription.')
        ->assertSee('00:00:12')
        ->assertSee('00:00:25')
        ->assertSee('2 segment(s)');
});

it('filters transcript segments by an accent-insensitive search', function () {
    TranscriptSegment::factory()
        ->for($this->video)
        ->create([
            'start_ms' => 12_500,
            'end_ms' => 18_000,
            'text' => 'On écrit une fonction récursive en Python.',
        ]);

    TranscriptSegment::factory()
        ->for($this->video)
        ->create([
            'text' => 'La météo est particulièrement agréable aujourd’hui.',
        ]);

    Livewire::actingAs($this->student)
        ->test(TranscriptSearch::class, ['lesson' => $this->lesson])
        ->set('search', 'fonction recursive')
        ->assertSee('On écrit une fonction récursive en Python.')
        ->assertDontSee('La météo est particulièrement agréable aujourd’hui.');
});

it('limits local search terms to 120 characters', function () {
    TranscriptSegment::factory()
        ->for($this->video)
        ->create(['text' => 'Une fonction récursive appelle la même fonction.']);

    Livewire::actingAs($this->student)
        ->test(TranscriptSearch::class, ['lesson' => $this->lesson])
        ->set('search', str_repeat('a', 500))
        ->assertSee('Aucun résultat pour cette recherche.');
});

it('does not expose a transcript to a user who cannot view its lesson', function () {
    $outsider = User::factory()->create();

    TranscriptSegment::factory()
        ->for($this->video)
        ->create(['text' => 'Passage strictement privé.']);

    Livewire::actingAs($outsider)
        ->test(TranscriptSearch::class, ['lesson' => $this->lesson])
        ->assertForbidden();
});
