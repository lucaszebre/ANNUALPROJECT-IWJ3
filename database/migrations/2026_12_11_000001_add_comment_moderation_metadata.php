<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('comment_reports', function (Blueprint $table) {
            $table->text('details')->nullable()->after('reason');
        });

        Schema::table('comments', function (Blueprint $table) {
            $table->timestamp('moderation_reviewed_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('comments', function (Blueprint $table) {
            $table->dropColumn('moderation_reviewed_at');
        });

        Schema::table('comment_reports', function (Blueprint $table) {
            $table->dropColumn('details');
        });
    }
};
