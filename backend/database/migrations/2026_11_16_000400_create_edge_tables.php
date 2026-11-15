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

        Schema::create('edge_devices', function (Blueprint $table) use ($obj) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->char('activation_code_hash', 64)->nullable();
            $table->dateTime('activation_expires_at')->nullable();
            $table->char('token_hash', 64)->nullable()->unique();
            $table->string('status', 16)->default('pending');
            $table->string('agent_version', 32)->nullable();
            $table->string('model_version', 32)->nullable();
            $table->unsignedInteger('config_version')->default(1);
            $table->dateTime('last_heartbeat_at', 3)->nullable();
            $table->json('metrics')->default($obj);
            $table->string('ip', 45)->nullable(); // inet in the spec; varchar(45) holds IPv6
            $table->integer('last_seen_clock_skew_ms')->nullable();
            $table->timestamps();
            $table->index(['venue_id', 'status']);
            $table->index('activation_code_hash');
        });
        DB::statement("ALTER TABLE edge_devices ADD CONSTRAINT chk_edge_devices_status CHECK (status IN ('pending','online','offline','disabled'))");

        Schema::create('cameras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->restrictOnDelete();
            $table->foreignId('edge_device_id')->constrained('edge_devices')->restrictOnDelete();
            $table->string('name', 120);
            $table->string('source_type', 8)->default('rtsp');
            $table->text('rtsp_url_encrypted')->nullable();
            $table->string('file_path')->nullable();
            $table->unsignedInteger('resolution_w')->nullable();
            $table->unsignedInteger('resolution_h')->nullable();
            $table->unsignedSmallInteger('fps_target')->default(3);
            $table->string('status', 16)->default('unknown');
            $table->dateTime('last_frame_at', 3)->nullable();
            $table->string('snapshot_path')->nullable();
            $table->dateTime('snapshot_at')->nullable();
            $table->timestamps();
            $table->softDeletes();
            $table->index(['venue_id', 'status']);
        });
        DB::statement("ALTER TABLE cameras ADD CONSTRAINT chk_cameras_source CHECK (source_type IN ('rtsp','file'))");
        DB::statement("ALTER TABLE cameras ADD CONSTRAINT chk_cameras_status CHECK (status IN ('unknown','online','offline','degraded'))");
        DB::statement('ALTER TABLE cameras ADD CONSTRAINT chk_cameras_fps CHECK (fps_target BETWEEN 1 AND 10)');

        Schema::create('table_rois', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('camera_id')->constrained('cameras')->cascadeOnDelete();
            $table->foreignId('table_id')->constrained('tables')->cascadeOnDelete();
            $table->json('polygon'); // [[x,y],...] normalised 0..1, >= 3 points
            $table->unsignedInteger('version')->default(1);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });
        // UNIQUE(camera_id, table_id) WHERE is_active -> generated column NULL when inactive.
        DB::statement('ALTER TABLE table_rois ADD COLUMN active_key TINYINT GENERATED ALWAYS AS (IF(is_active, 1, NULL)) VIRTUAL');
        DB::statement('ALTER TABLE table_rois ADD UNIQUE INDEX table_rois_active_unique (camera_id, table_id, active_key)');

        Schema::create('camera_areas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('camera_id')->constrained('cameras')->cascadeOnDelete();
            $table->string('type', 16);
            $table->string('name', 80);
            $table->json('geometry');
            $table->timestamps();
        });
        DB::statement("ALTER TABLE camera_areas ADD CONSTRAINT chk_camera_areas_type CHECK (type IN ('entrance_line','queue_area','ignore_area'))");

        Schema::create('edge_commands', function (Blueprint $table) use ($obj) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('edge_device_id')->constrained('edge_devices')->cascadeOnDelete();
            $table->string('type', 24);
            $table->json('payload')->default($obj);
            $table->string('status', 8)->default('pending');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('sent_at')->nullable();
            $table->dateTime('done_at')->nullable();
            $table->json('result')->nullable();
            $table->timestamps();
            $table->index(['edge_device_id', 'status']);
        });
        DB::statement("ALTER TABLE edge_commands ADD CONSTRAINT chk_edge_commands_type CHECK (type IN ('restart_camera','refresh_config','snapshot','test_camera','capture_clip','upload_logs','reboot'))");
        DB::statement("ALTER TABLE edge_commands ADD CONSTRAINT chk_edge_commands_status CHECK (status IN ('pending','sent','done','failed'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('edge_commands');
        Schema::dropIfExists('camera_areas');
        Schema::dropIfExists('table_rois');
        Schema::dropIfExists('cameras');
        Schema::dropIfExists('edge_devices');
    }
};
