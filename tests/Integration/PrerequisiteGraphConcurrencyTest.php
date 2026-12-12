<?php

use App\Models\Course;
use App\Models\Lesson;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;

it('keeps both prerequisites when two teachers add one to the same lesson at the same time', function () {
    $organization = Organization::factory()->create();
    $course = Course::factory()->for($organization)->create(['owner_id' => User::factory()->create()->id]);
    [$a, $b, $d] = Lesson::factory()->for($course)->count(3)
        ->sequence(['title' => 'A'], ['title' => 'B'], ['title' => 'D'])
        ->create()
        ->all();

    // Teacher 1 is in the middle of a change: they hold the course lock.
    DB::beginTransaction();
    Course::query()->whereKey($course->id)->lockForUpdate()->first();

    // Teacher 2 adds B to D in another process, which has to wait for that lock.
    $teacher2 = Process::path(base_path())
        ->env([
            'APP_ENV' => 'testing',
            'DB_DATABASE' => config('database.connections.pgsql.database'),
            'CACHE_STORE' => 'array',
        ])
        ->timeout(30)
        ->start(['php', 'artisan', 'tinker', '--execute', sprintf(
            'app(App\Support\PrerequisiteGraph::class)->add(App\Models\Lesson::findOrFail("%s"), App\Models\Lesson::findOrFail("%s"));',
            $d->id,
            $b->id,
        )]);

    $deadline = microtime(true) + 15;

    // pg_locks, not pg_stat_activity: the latter is read once per transaction, and this one is open.
    while (DB::scalar('select count(*) from pg_locks where not granted') === 0) {
        expect($teacher2->running())->toBeTrue('Teacher 2 stopped before waiting for the lock: '.$teacher2->errorOutput());
        expect(microtime(true))->toBeLessThan($deadline, 'Teacher 2 never waited for the course lock.');
        usleep(50_000);
    }

    // Teacher 1 adds A to D and releases the lock.
    $d->prerequisites()->attach($a);
    DB::commit();

    $result = $teacher2->wait();

    expect($result->successful())->toBeTrue($result->errorOutput())
        ->and($d->prerequisites()->orderBy('title')->pluck('title')->all())->toBe(['A', 'B']);
});
