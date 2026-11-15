<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Start of the suspension: the 7-day read-only window (docs/06 section 8) is counted from it.
        Schema::table('organizations', function (Blueprint $table) {
            $table->dateTime('suspended_at')->nullable()->after('trial_ends_at');
        });
    }

    public function down(): void
    {
        Schema::table('organizations', fn (Blueprint $table) => $table->dropColumn('suspended_at'));
    }
};
