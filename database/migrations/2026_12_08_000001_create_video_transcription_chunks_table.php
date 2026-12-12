<?php

use App\Enums\TranscriptChunkStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('video_transcription_chunks', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('video_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('chunk_index');
            $table->unsignedInteger('start_ms');
            $table->string('storage_path');
            $table->json('segments')->nullable();
            $table->string('status')->default(TranscriptChunkStatus::Pending->value);
            $table->timestamps();
            $table->unique(['video_id', 'chunk_index']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('video_transcription_chunks');
    }
};
