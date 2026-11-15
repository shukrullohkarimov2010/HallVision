<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Expression;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Columns shared by metrics_hourly and metrics_daily. */
    private function metricColumns(Blueprint $table): void
    {
        $table->decimal('occupancy_avg', 5, 4)->default(0);
        $table->decimal('occupied_tables_avg', 6, 2)->default(0);
        $table->unsignedInteger('sessions_started')->default(0);
        $table->unsignedInteger('sessions_closed')->default(0);
        $table->unsignedInteger('guests_in')->default(0);
        $table->unsignedInteger('guests_present_max')->default(0);
        $table->unsignedInteger('wait_avg_sec')->nullable();
        $table->unsignedInteger('wait_p90_sec')->nullable();
        $table->unsignedInteger('wait_exceeded_count')->default(0);
        $table->unsignedInteger('turnover_avg_sec')->nullable();
        $table->unsignedInteger('cleaning_avg_sec')->nullable();
        $table->unsignedInteger('queue_max')->nullable();
        $table->unsignedInteger('false_alarm_count')->default(0);
    }

    public function up(): void
    {
        $obj = new Expression('(JSON_OBJECT())');

        Schema::create('clips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->foreignId('event_id')->nullable()->constrained('table_events')->nullOnDelete();
            $table->foreignId('camera_id')->constrained('cameras')->restrictOnDelete();
            $table->string('storage_path');
            $table->unsignedSmallInteger('duration_sec');
            $table->unsignedBigInteger('size_bytes')->nullable();
            $table->boolean('faces_blurred')->default(true);
            $table->string('status', 8)->default('pending');
            $table->dateTime('expires_at');
            $table->dateTime('deleted_at')->nullable();
            $table->timestamps();
            $table->index(['venue_id', 'created_at']);
            $table->index('expires_at');
        });
        DB::statement("ALTER TABLE clips ADD CONSTRAINT chk_clips_status CHECK (status IN ('pending','ready','failed'))");
        Schema::table('table_events', function (Blueprint $table) {
            $table->foreign('clip_id')->references('id')->on('clips')->nullOnDelete();
        });

        Schema::create('clip_access_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('clip_id')->constrained('clips')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->dateTime('accessed_at');
        });

        Schema::create('metrics_hourly', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('zone_id')->default(0); // 0 = whole venue
            $table->dateTime('bucket_start');
            $this->metricColumns($table);
            $table->timestamps();
            $table->unique(['venue_id', 'zone_id', 'bucket_start']);
        });

        Schema::create('metrics_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('zone_id')->default(0);
            $table->date('bucket_date'); // venue-local date
            $this->metricColumns($table);
            $table->timestamps();
            $table->unique(['venue_id', 'zone_id', 'bucket_date']);
        });

        Schema::create('waiter_metrics_daily', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('bucket_date');
            $table->unsignedInteger('alerts_received')->default(0);
            $table->unsignedInteger('alerts_accepted')->default(0);
            $table->unsignedInteger('response_avg_sec')->nullable();
            $table->unsignedInteger('response_p90_sec')->nullable();
            $table->unsignedInteger('sessions_served')->default(0);
            $table->unsignedInteger('false_alarms')->default(0);
            $table->timestamps();
            $table->unique(['venue_id', 'user_id', 'bucket_date']);
        });

        Schema::create('forecasts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->foreignId('table_id')->constrained('tables')->cascadeOnDelete();
            $table->foreignId('session_id')->constrained('table_sessions')->cascadeOnDelete();
            $table->dateTime('predicted_free_at');
            $table->string('method', 32);
            $table->dateTime('created_at')->useCurrent();
            $table->index(['venue_id', 'created_at']);
        });

        Schema::create('ai_reports', function (Blueprint $table) use ($obj) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->string('period_type', 8);
            $table->date('period_start');
            $table->date('period_end');
            $table->char('language', 2);
            $table->text('text');
            $table->json('structured')->default($obj);
            $table->string('model', 80)->nullable();
            $table->unsignedInteger('tokens_in')->nullable();
            $table->unsignedInteger('tokens_out')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->unique(['venue_id', 'period_type', 'period_start', 'language'], 'ai_reports_unique');
        });
        DB::statement("ALTER TABLE ai_reports ADD CONSTRAINT chk_ai_reports_period CHECK (period_type IN ('daily','weekly'))");

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('action', 80);
            $table->string('subject_type', 60);
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->json('before')->nullable();
            $table->json('after')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('user_agent')->nullable();
            $table->dateTime('created_at')->useCurrent();
            $table->index(['organization_id', 'created_at'], 'audit_logs_org_created');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('ai_reports');
        Schema::dropIfExists('forecasts');
        Schema::dropIfExists('waiter_metrics_daily');
        Schema::dropIfExists('metrics_daily');
        Schema::dropIfExists('metrics_hourly');
        Schema::dropIfExists('clip_access_logs');
        Schema::table('table_events', fn (Blueprint $t) => $t->dropForeign(['clip_id']));
        Schema::dropIfExists('clips');
    }
};
