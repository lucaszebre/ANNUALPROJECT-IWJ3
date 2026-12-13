<?php

use App\Models\Video;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('s3');
    config(['videos.unclaimed_upload_hours' => 24]);
});

function putUpload(string $directory): void
{
    Storage::disk('s3')->put("{$directory}/source.mp4", 'video-bytes');
}

it('deletes an old upload folder that no video points to', function () {
    putUpload('organizations/org-a/videos/orphan');
    $this->travel(25)->hours();

    $this->artisan('videos:delete-unclaimed-uploads')->assertSuccessful();

    Storage::disk('s3')->assertMissing('organizations/org-a/videos/orphan/source.mp4');
});

it('keeps the folder of every video, in any organisation', function () {
    $video = Video::factory()->create(['source_path' => 'organizations/org-b/videos/kept/source.mp4']);
    putUpload('organizations/org-b/videos/kept');
    Storage::disk('s3')->put('organizations/org-b/videos/kept/hls/master.m3u8', '#EXTM3U');
    $this->travel(25)->hours();

    $this->artisan('videos:delete-unclaimed-uploads')->assertSuccessful();

    Storage::disk('s3')->assertExists($video->source_path);
    Storage::disk('s3')->assertExists('organizations/org-b/videos/kept/hls/master.m3u8');
});

it('keeps a recent upload that may still be claimed by store()', function () {
    putUpload('organizations/org-a/videos/in-progress');
    $this->travel(23)->hours();

    $this->artisan('videos:delete-unclaimed-uploads')->assertSuccessful();

    Storage::disk('s3')->assertExists('organizations/org-a/videos/in-progress/source.mp4');
});
