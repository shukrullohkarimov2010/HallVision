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

        Schema::create('shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->timestamps();
            $table->index(['venue_id', 'ended_at']);
        });

        Schema::create('staff_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('shift_id')->constrained('shifts')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained('zones')->cascadeOnDelete();
            $table->foreignId('table_id')->nullable()->constrained('tables')->cascadeOnDelete();
            $table->timestamps();
        });
        DB::statement('ALTER TABLE staff_assignments ADD CONSTRAINT chk_staff_assignments_target CHECK (zone_id IS NOT NULL OR table_id IS NOT NULL)');

        Schema::create('notification_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained('zones')->cascadeOnDelete();
            $table->string('type', 24);
            $table->unsignedInteger('threshold_seconds')->nullable();
            $table->unsignedInteger('repeat_seconds')->nullable();
            $table->unsignedSmallInteger('max_repeats')->default(3);
            $table->json('recipient_roles')->nullable();
            $table->unsignedInteger('escalate_after_seconds')->nullable();
            $table->json('escalate_roles')->nullable();
            $table->json('quiet_hours')->nullable(); // {"from":"01:00","to":"09:00"}
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['venue_id', 'type']);
        });
        DB::statement("ALTER TABLE notification_rules ADD CONSTRAINT chk_notification_rules_type CHECK (type IN ('wait_exceeded','cleaning_exceeded','long_stay','device_offline','camera_offline'))");

        Schema::create('notifications', function (Blueprint $table) use ($obj) {
            $table->uuid('id')->primary();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('event_id')->nullable();
            $table->foreignId('table_id')->nullable()->constrained('tables')->nullOnDelete();
            $table->foreignId('rule_id')->nullable()->constrained('notification_rules')->nullOnDelete();
            $table->string('type', 40);
            $table->string('title', 160);
            $table->string('body', 400);
            $table->json('data')->default($obj);
            $table->string('channel', 16);
            $table->string('status', 16)->default('queued');
            $table->text('error')->nullable();
            $table->dateTime('sent_at', 3)->nullable();
            $table->dateTime('delivered_at', 3)->nullable();
            $table->dateTime('acknowledged_at', 3)->nullable();
            $table->string('ack_action', 16)->nullable();
            $table->unsignedInteger('response_seconds')->nullable();
            $table->unsignedSmallInteger('repeat_no')->default(0);
            $table->timestamps();
            $table->index(['user_id', 'created_at'], 'notifications_user_created');
            $table->index(['table_id', 'type', 'created_at'], 'notifications_table_type_created');
        });
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT chk_notifications_channel CHECK (channel IN ('fcm','webpush','screen','telegram','sms','email'))");
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT chk_notifications_status CHECK (status IN ('queued','sent','delivered','failed','suppressed'))");
        DB::statement("ALTER TABLE notifications ADD CONSTRAINT chk_notifications_ack CHECK (ack_action IS NULL OR ack_action IN ('accepted','on_my_way','false_alarm'))");

        Schema::create('push_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 8);
            $table->string('token', 512)->unique();
            $table->json('subscription')->nullable(); // webpush subscription
            $table->string('device_name')->nullable();
            $table->string('locale', 5)->nullable();
            $table->dateTime('last_used_at')->nullable();
            $table->timestamps();
        });
        DB::statement("ALTER TABLE push_tokens ADD CONSTRAINT chk_push_tokens_platform CHECK (platform IN ('ios','android','web'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('push_tokens');
        Schema::dropIfExists('notifications');
        Schema::dropIfExists('notification_rules');
        Schema::dropIfExists('staff_assignments');
        Schema::dropIfExists('shifts');
    }
};
