<?php

use App\Enums\TranscriptStatus;
use App\Enums\VideoLanguage;
use App\Livewire\Search\GlobalSearch;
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
    $this->withSession(['current_organization_id' => $this->organization->id]);

    $this->teacher = User::factory()->create();
    Membership::factory()->teacher()->for($this->organization)->for($this->teacher)->create();

    $this->student = User::factory()->create();
    Membership::factory()->for($this->organization)->for($this->student)->create();

    $this->course = Course::factory()->published()->for($this->organization)->create([
        'owner_id' => $this->teacher->id,
        'title' => 'Découvrir les fonctions récursives',
    ]);
    $this->lesson = Lesson::factory()->for($this->course)->create(['title' => 'La récursion']);
    $this->video = Video::factory()->ready()->for($this->lesson)->create([
        'language' => VideoLanguage::French,
        'transcript_status' => TranscriptStatus::Ready,
    ]);
    $this->student->enrolledCourses()->attach($this->course);
});

it('finds accessible courses by title', function () {
    Livewire::actingAs($this->student)
        ->test(GlobalSearch::class)
        ->set('search', 'fonctions recursives')
        ->assertSee('Découvrir les fonctions récursives');
});

it('finds transcript passages and links to the matching timecode', function () {
    TranscriptSegment::factory()->for($this->video)->create([
        'start_ms' => 12500,
        'end_ms' => 18000,
        'text' => 'Une fonction récursive appelle la même fonction.',
    ]);

    Livewire::actingAs($this->student)
        ->test(GlobalSearch::class)
        ->set('search', 'fonction recursive')
        ->assertSee('fonction', false)
        ->assertSee('récursive', false)
        ->assertSee('t=12.5', false)
        ->assertSee('<mark', false);
});

it('does not expose courses from another organisation', function () {
    $other = Organization::factory()->create();
    $foreignCourse = app(CurrentOrganization::class)->within($other->id, fn () => Course::factory()->published()->for($other)->create([
        'title' => 'Notion confidentielle',
    ]));

    Livewire::actingAs($this->student)
        ->test(GlobalSearch::class)
        ->set('search', 'confidentielle')
        ->assertDontSee($foreignCourse->title);
});

it('does not expose transcript passages from another organisation', function () {
    $other = Organization::factory()->create();

    $foreignSegment = app(CurrentOrganization::class)->within($other->id, function () use ($other) {
        $course = Course::factory()->published()->for($other)->create([
            'title' => 'Cours confidentiel',
        ]);
        $lesson = Lesson::factory()->for($course)->create();
        $video = Video::factory()->ready()->for($lesson)->create([
            'language' => VideoLanguage::French,
            'transcript_status' => TranscriptStatus::Ready,
        ]);

        return TranscriptSegment::factory()->for($video)->create([
            'text' => 'Le passage confidentiel parle de sécurité récursive.',
        ]);
    });

    Livewire::actingAs($this->student)
        ->test(GlobalSearch::class)
        ->set('search', 'sécurité récursive')
        ->assertDontSee('passage confidentiel');
});

it('searches English transcript passages', function () {
    $this->video->update(['language' => VideoLanguage::English]);

    TranscriptSegment::factory()->for($this->video)->create([
        'text' => 'A recursive function calls itself.',
    ]);

    Livewire::actingAs($this->student)
        ->test(GlobalSearch::class)
        ->set('search', 'recursive functions')
        ->assertSee('recursive', false)
        ->assertSee('function', false)
        ->assertSee('<mark', false);
});

it('does not show courses a student is not enrolled in', function () {
    $privateCourse = Course::factory()->published()->for($this->organization)->create([
        'title' => 'Cours non suivi',
    ]);

    Livewire::actingAs($this->student)
        ->test(GlobalSearch::class)
        ->set('search', 'non suivi')
        ->assertDontSee($privateCourse->title);
});

it('serves the search page to signed-in members of the selected organisation', function () {
    $this->actingAs($this->student)
        ->get(route('search'))
        ->assertOk()
        ->assertSee('Trouver un cours ou une notion');
});
