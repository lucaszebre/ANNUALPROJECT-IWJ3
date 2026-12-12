<?php

use App\Http\Controllers\CatalogController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CourseController;
use App\Http\Controllers\CoursePublicationController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\LearningController;
use App\Http\Controllers\LessonController;
use App\Http\Controllers\LessonOrderController;
use App\Http\Controllers\LessonPageController;
use App\Http\Controllers\LessonVideoUploadController;
use App\Http\Controllers\MarkdownPreviewController;
use App\Http\Controllers\OrganizationController;
use App\Http\Controllers\OrganizationMemberController;
use App\Http\Controllers\OrganizationSelectionController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\TeachingController;
use App\Http\Controllers\VideoPlaylistController;
use Illuminate\Support\Facades\Route;

Route::view('/', 'welcome')->name('home');

Route::middleware('auth')->group(function (): void {
    Route::get('/post-login', [OrganizationSelectionController::class, 'postLogin'])
        ->name('post-login');

    Route::get('/organizations/select', [OrganizationSelectionController::class, 'index'])
        ->name('organizations.select');

    Route::post('/organizations/select', [OrganizationSelectionController::class, 'store'])
        ->name('organizations.select.store');

    // Outside 'organization.selected': the account belongs to the user, not to an organisation.
    Route::get('/profile', ProfileController::class)->name('profile');

    // Also outside it: the user is not a member of the organisation yet.
    Route::get('/organizations/create', [OrganizationController::class, 'create'])
        ->name('organizations.create');
    Route::post('/organizations', [OrganizationController::class, 'store'])
        ->middleware('throttle:5,60')->name('organizations.store');

    Route::get('/invitations/{invitation}', [InvitationController::class, 'show'])
        ->whereUuid('invitation')->middleware('signed')->name('invitations.show');
    Route::post('/invitations/{invitation}/accept', [InvitationController::class, 'accept'])
        ->whereUuid('invitation')->middleware(['signed', 'throttle:10,1'])->name('invitations.accept');

    Route::middleware('organization.selected')->group(function (): void {
        Route::view('/dashboard', 'dashboard')->name('dashboard');

        Route::get('/mes-apprentissages', LearningController::class)->name('learning');

        Route::get('/lessons/{lesson}', [LessonPageController::class, 'show'])
            ->name('lessons.show');
        Route::post('/lessons/{lesson}/complete', [LessonPageController::class, 'complete'])
            ->name('lessons.complete');
        Route::delete('/lessons/{lesson}/complete', [LessonPageController::class, 'uncomplete'])
            ->name('lessons.uncomplete');

        Route::post('/lessons/{lesson}/video/upload-url', [LessonVideoUploadController::class, 'create'])
            ->name('lessons.video.upload-url');
        Route::post('/lessons/{lesson}/video', [LessonVideoUploadController::class, 'store'])
            ->name('lessons.video.store');

        Route::get('/videos/{video}/hls/master.m3u8', [VideoPlaylistController::class, 'master'])
            ->name('videos.hls.master');
        Route::get('/videos/{video}/hls/{rendition}/index.m3u8', [VideoPlaylistController::class, 'rendition'])
            ->name('videos.hls.rendition');

        Route::post('/courses', [CourseController::class, 'store'])->name('courses.store');
        Route::put('/courses/{course}', [CourseController::class, 'update'])->whereUuid('course')->name('courses.update');
        Route::delete('/courses/{course}', [CourseController::class, 'destroy'])->whereUuid('course')->name('courses.destroy');

        Route::post('/courses/{course}/publication', [CoursePublicationController::class, 'store'])
            ->whereUuid('course')->name('courses.publish');
        Route::delete('/courses/{course}/publication', [CoursePublicationController::class, 'destroy'])
            ->whereUuid('course')->name('courses.unpublish');

        Route::get('/organization/members', [OrganizationMemberController::class, 'index'])
            ->name('organization.members');
        Route::post('/organization/invitations', [InvitationController::class, 'store'])
            ->middleware('throttle:20,10')->name('organization.invitations.store');
        Route::delete('/organization/invitations/{invitation}', [InvitationController::class, 'destroy'])
            ->whereUuid('invitation')->name('organization.invitations.destroy');

        Route::post('/admin/categories', [CategoryController::class, 'store'])->name('admin.categories.store');
        Route::put('/admin/categories/{category}', [CategoryController::class, 'update'])
            ->whereUuid('category')->name('admin.categories.update');
        Route::delete('/admin/categories/{category}', [CategoryController::class, 'destroy'])
            ->whereUuid('category')->name('admin.categories.destroy');

        Route::post('/courses/{course}/lessons', [LessonController::class, 'store'])
            ->whereUuid('course')->name('lessons.store');
        Route::put('/courses/{course}/lessons/order', [LessonOrderController::class, 'update'])
            ->whereUuid('course')->name('lessons.reorder');
        Route::put('/lessons/{lesson}', [LessonController::class, 'update'])
            ->whereUuid('lesson')->name('lessons.update');
        Route::delete('/lessons/{lesson}', [LessonController::class, 'destroy'])
            ->whereUuid('lesson')->name('lessons.destroy');

        Route::get('/teaching', [TeachingController::class, 'index'])->name('teaching');
        Route::get('/teaching/courses/create', [TeachingController::class, 'createCourse'])
            ->name('teaching.courses.create');
        Route::get('/teaching/courses/{course}', [TeachingController::class, 'editCourse'])
            ->whereUuid('course')->name('teaching.courses.edit');
        Route::get('/teaching/lessons/{lesson}', [TeachingController::class, 'editLesson'])
            ->whereUuid('lesson')->name('teaching.lessons.edit');

        Route::post('/teaching/markdown-preview', MarkdownPreviewController::class)
            ->middleware('throttle:60,1')->name('teaching.markdown-preview');

        // The page polls this while the video is being transcoded.
        Route::get('/lessons/{lesson}/video', [LessonVideoUploadController::class, 'show'])
            ->whereUuid('lesson')->name('lessons.video.show');
    });
});

Route::get('/catalogue', [CatalogController::class, 'index'])->name('catalog');
Route::get('/courses/{course}', [CatalogController::class, 'show'])->whereUuid('course')->name('courses.show');
Route::get('/courses/{course}/start', [CatalogController::class, 'start'])->whereUuid('course')
    ->middleware('auth')->name('courses.start');

// Local and tests only: the design system, to compare the components with Figma.
if (app()->environment(['local', 'testing'])) {
    Route::view('/design-system', 'design-system')->name('design-system');
}
