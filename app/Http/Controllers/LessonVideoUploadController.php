<?php

namespace App\Http\Controllers;

use App\Enums\VideoStatus;
use App\Http\Requests\CreateVideoUploadRequest;
use App\Http\Requests\StoreVideoRequest;
use App\Jobs\TranscodeVideo;
use App\Models\Lesson;
use App\Models\Organization;
use App\Models\Video;
use App\Support\VideoStorageQuota;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Video upload in two steps, so the file goes straight from the browser to the S3 storage (Garage):
 * 1. create() returns a signed URL the browser sends the file to with a PUT;
 * 2. store() checks the uploaded file, creates the video and queues the transcoding.
 * Both steps check the organisation's video storage quota (#40): create() with the size the
 * browser announces, store() with the real size of the uploaded file.
 */
class LessonVideoUploadController extends Controller
{
    public function __construct(private VideoStorageQuota $quota) {}

    public function create(CreateVideoUploadRequest $request, Lesson $lesson): JsonResponse
    {
        abort_if($lesson->video()->exists(), 409, 'This lesson already has a video.');

        $organization = Organization::query()->findOrFail($lesson->organization_id);

        if (! $this->quota->allows($organization, (int) $request->validated('size'))) {
            throw $this->quotaExceeded($organization);
        }

        $mimeType = $request->validated('mime_type');
        $path = sprintf(
            'organizations/%s/videos/%s/source.%s',
            $lesson->organization_id,
            Str::uuid7(),
            config("videos.mime_types.{$mimeType}"),
        );

        // The path stays on the server: store() only accepts the file this user was given.
        $request->session()->put($this->sessionKey($lesson), $path);

        $upload = Storage::disk('s3_signing')->temporaryUploadUrl(
            $path,
            now()->addMinutes(config('videos.upload_url_ttl_minutes')),
            ['ContentType' => $mimeType],
        );

        return response()->json([
            'url' => $upload['url'],
            'method' => 'PUT',
            'headers' => ['Content-Type' => $mimeType],
        ]);
    }

    public function store(StoreVideoRequest $request, Lesson $lesson): JsonResponse
    {
        abort_if($lesson->video()->exists(), 409, 'This lesson already has a video.');

        $path = $request->session()->get($this->sessionKey($lesson));
        $disk = Storage::disk('s3');

        if (! is_string($path) || ! $disk->exists($path)) {
            throw ValidationException::withMessages(['video' => 'The video has not been uploaded.']);
        }

        $size = $disk->size($path);

        // An empty file is no video. Saved with size_bytes 0, it would also lift the size check
        // of TranscodeVideo, which reads 0 as "never measured", while the signed URL still works.
        if ($size === 0) {
            $disk->delete($path);
            $request->session()->forget($this->sessionKey($lesson));

            throw ValidationException::withMessages(['video' => 'The video file is empty.']);
        }

        // The size given in step 1 is the browser's word: check the real file.
        if ($size > config('videos.max_upload_bytes')) {
            $disk->delete($path);
            $request->session()->forget($this->sessionKey($lesson));

            throw ValidationException::withMessages([
                'video' => 'The video is larger than '.(int) (config('videos.max_upload_bytes') / 1024 / 1024).' MB.',
            ]);
        }

        $video = DB::transaction(function () use ($lesson, $path, $size, $request): ?Video {
            // Serialises the uploads of an organisation, so two uploads at once cannot both
            // fit in the space that is left for one.
            /** @var Organization $organization */
            $organization = Organization::query()->whereKey($lesson->organization_id)->lockForUpdate()->firstOrFail();

            if (! $this->quota->allows($organization, $size)) {
                return null;
            }

            $video = Video::create([
                'organization_id' => $lesson->organization_id,
                'lesson_id' => $lesson->id,
                'status' => VideoStatus::Uploaded,
                'source_path' => $path,
                'size_bytes' => $size,
                'language' => $request->validated('language'),
            ]);

            // Queued once the transaction commits (after_commit), so the row exists.
            TranscodeVideo::dispatch($video);

            return $video;
        });

        $request->session()->forget($this->sessionKey($lesson));

        if ($video === null) {
            // The file is already on the storage: it must not stay there unaccounted for.
            $disk->delete($path);

            throw $this->quotaExceeded(Organization::query()->findOrFail($lesson->organization_id));
        }

        return response()->json([
            'id' => $video->id,
            'status' => $video->status,
        ], 201);
    }

    public function show(Lesson $lesson): JsonResponse
    {
        Gate::authorize('update', $lesson);

        $video = $lesson->video()->firstOrFail();

        return response()->json([
            'status' => $video->status,
            'duration_seconds' => $video->duration_seconds,
        ]);
    }

    private function quotaExceeded(Organization $organization): ValidationException
    {
        return ValidationException::withMessages([
            'video' => __('This video does not fit in the video storage of your organisation (:remaining left).', [
                'remaining' => Number::fileSize($this->quota->remaining($organization), precision: 1),
            ]),
        ]);
    }

    private function sessionKey(Lesson $lesson): string
    {
        return "video_uploads.{$lesson->id}";
    }
}
