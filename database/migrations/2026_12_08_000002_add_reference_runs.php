<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A teacher's run of the reference solution (#29): graded like a student's submission,
        // but it validates no lesson and is left out of the analytics.
        Schema::table('submissions', function (Blueprint $table) {
            $table->boolean('is_reference')->default(false)->after('code');
        });

        // Last change of the statement, code, limits or tests: a reference run older than this
        // no longer proves that the exercise can be solved.
        Schema::table('exercises', function (Blueprint $table) {
            $table->timestamp('content_changed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('exercises', function (Blueprint $table) {
            $table->dropColumn('content_changed_at');
        });

        Schema::table('submissions', function (Blueprint $table) {
            $table->dropColumn('is_reference');
        });
    }
};
