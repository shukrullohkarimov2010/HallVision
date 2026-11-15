<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $obj = new Expression('(JSON_OBJECT())');

        Schema::create('table_sessions', function (Blueprint $table) use ($obj) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->foreignId('table_id')->constrained('tables')->restrictOnDelete();
            $table->dateTime('seated_at', 3);
            $table->dateTime('first_service_at', 3)->nullable();
            $table->dateTime('left_at', 3)->nullable();
            $table->dateTime('cleaning_started_at', 3)->nullable();
            $table->dateTime('cleaned_at', 3)->nullable();
            $table->dateTime('closed_at', 3)->nullable();
            $table->unsignedSmallInteger('guests_peak')->default(0);
            $table->decimal('guests_avg', 4, 1)->nullable();
            $table->integer('wait_seconds')->nullable();
            $table->integer('service_seconds')->nullable();
            $table->integer('cleaning_seconds')->nullable();
            $table->integer('turnover_seconds')->nullable();
            $table->foreignId('waiter_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('flags')->default($obj); // wait_exceeded, long_stay, false_alarm, manual, never_served
            $table->string('source', 8)->default('ai');
            $table->timestamps();
            $table->index(['venue_id', 'seated_at']);
            $table->index(['table_id', 'seated_at']);
        });
        // At most one open session per table: unique over table_id only while closed_at IS NULL.
        DB::statement('ALTER TABLE table_sessions ADD COLUMN open_table_id BIGINT UNSIGNED GENERATED ALWAYS AS (IF(closed_at IS NULL, table_id, NULL)) VIRTUAL');
        DB::statement('ALTER TABLE table_sessions ADD UNIQUE INDEX table_sessions_one_open_per_table (open_table_id)');
        DB::statement("ALTER TABLE table_sessions ADD CONSTRAINT chk_table_sessions_source CHECK (source IN ('ai','manual'))");

        Schema::table('tables', function (Blueprint $table) {
            $table->foreign('current_session_id')->references('id')->on('table_sessions')->nullOnDelete();
        });

        Schema::create('table_events', function (Blueprint $table) use ($obj) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->foreignId('table_id')->nullable()->constrained('tables')->restrictOnDelete();
            $table->foreignId('camera_id')->nullable()->constrained('cameras')->nullOnDelete();
            $table->foreignId('session_id')->nullable()->constrained('table_sessions')->nullOnDelete();
            $table->string('type', 40);
            $table->string('from_status', 16)->nullable();
            $table->string('to_status', 16)->nullable();
            $table->decimal('confidence', 4, 3)->nullable();
            $table->string('source', 8)->default('ai');
            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('occurred_at', 3);
            $table->dateTime('received_at', 3)->useCurrent();
            $table->json('payload')->default($obj);
            $table->unsignedBigInteger('clip_id')->nullable(); // FK added with clips
            $table->index(['venue_id', 'occurred_at'], 'table_events_venue_occurred');
            $table->index(['table_id', 'occurred_at'], 'table_events_table_occurred');
            $table->index(['type', 'occurred_at'], 'table_events_type_occurred');
        });
        DB::statement("ALTER TABLE table_events ADD CONSTRAINT chk_table_events_source CHECK (source IN ('ai','manual','app','system'))");
        // `table.long_stay` is used by 06-business-logic (#12) but missing from the 02-database list: see DECISIONS.md.
        DB::statement("ALTER TABLE table_events ADD CONSTRAINT chk_table_events_type CHECK (type IN ('table.seated','table.wait_exceeded','table.service_started','table.guests_left','table.cleaning_started','table.cleaned','table.status_manual','table.unknown','table.recovered','table.long_stay','device.online','device.offline','camera.online','camera.offline','notification.ack'))");

        Schema::create('flow_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->foreignId('camera_id')->constrained('cameras')->restrictOnDelete();
            $table->foreignId('area_id')->nullable()->constrained('camera_areas')->nullOnDelete();
            $table->dateTime('bucket_start'); // 1-minute step
            $table->unsignedInteger('in_count')->default(0);
            $table->unsignedInteger('out_count')->default(0);
            $table->decimal('present_avg', 5, 2)->nullable();
            $table->unsignedInteger('present_max')->nullable();
            $table->decimal('queue_avg', 5, 2)->nullable();
            $table->unsignedInteger('queue_max')->nullable();
            $table->timestamps();
            $table->index(['venue_id', 'bucket_start']);
        });
        // UNIQUE(camera_id, area_id, bucket_start) with a nullable area: NULL -> 0 through a generated column.
        DB::statement('ALTER TABLE flow_counts ADD COLUMN area_key BIGINT UNSIGNED GENERATED ALWAYS AS (IFNULL(area_id, 0)) VIRTUAL');
        DB::statement('ALTER TABLE flow_counts ADD UNIQUE INDEX flow_counts_bucket_unique (camera_id, area_key, bucket_start)');

        Schema::create('observation_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('table_id')->constrained('tables')->cascadeOnDelete();
            $table->json('payload');
            $table->dateTime('occurred_at', 3);
            $table->index('occurred_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('observation_logs');
        Schema::dropIfExists('flow_counts');
        Schema::dropIfExists('table_events');
        Schema::table('tables', fn (Blueprint $t) => $t->dropForeign(['current_session_id']));
        Schema::dropIfExists('table_sessions');
    }
};
