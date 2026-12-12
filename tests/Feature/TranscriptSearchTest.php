<?php

use App\Enums\VideoLanguage;
use App\Enums\TranscriptStatus;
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

it('displays matching transcript segments for the lesson', function () {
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
