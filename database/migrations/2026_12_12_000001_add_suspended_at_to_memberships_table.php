<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An admin suspends a member of their organisation (#41). On the membership, not on the
        // user: the same person may still use the other organisations they belong to.
        Schema::table('memberships', function (Blueprint $table) {
            $table->timestamp('suspended_at')->nullable()->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('memberships', function (Blueprint $table) {
            $table->dropColumn('suspended_at');
        });
    }
};
