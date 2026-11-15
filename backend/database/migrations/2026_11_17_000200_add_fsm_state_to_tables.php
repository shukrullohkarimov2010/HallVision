<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Debounce counters of the state machine (docs/06 section 1). The spec keeps them in a Redis hash;
        // a column is updated in the same transaction as the status and the session, survives a cache flush,
        // and works in development without Redis (see DECISIONS.md).
        Schema::table('tables', function (Blueprint $table) {
            $table->json('fsm_state')->nullable()->after('current_session_id');
        });
    }

    public function down(): void
    {
        Schema::table('tables', fn (Blueprint $table) => $table->dropColumn('fsm_state'));
    }
};
