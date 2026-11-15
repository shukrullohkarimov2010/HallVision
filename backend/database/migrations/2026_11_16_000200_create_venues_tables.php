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

        Schema::create('venues', function (Blueprint $table) use ($obj) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->string('name', 160);
            $table->string('address')->nullable();
            $table->string('city', 80)->nullable();
            $table->char('country', 2)->default('KZ');
            $table->string('timezone', 64)->default('Asia/Almaty');
            $table->string('locale', 5)->default('ru');
            $table->string('status', 16)->default('active');
            $table->json('working_hours')->default($obj);
            $table->json('settings')->default($obj);
            $table->json('privacy')->default($obj);
            $table->timestamps();
            $table->softDeletes();
        });
        DB::statement("ALTER TABLE venues ADD CONSTRAINT chk_venues_status CHECK (status IN ('active','paused'))");
        DB::statement("ALTER TABLE venues ADD CONSTRAINT chk_venues_locale CHECK (locale IN ('ru','kk','en'))");

        Schema::create('zones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('type', 16)->default('hall');
            $table->smallInteger('sort')->default(0);
            $table->timestamps();
            $table->unique(['venue_id', 'name']);
        });
        DB::statement("ALTER TABLE zones ADD CONSTRAINT chk_zones_type CHECK (type IN ('hall','terrace','bar'))");

        Schema::create('tables', function (Blueprint $table) use ($obj) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('venue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('zone_id')->nullable()->constrained('zones')->nullOnDelete();
            $table->string('number', 16);
            $table->unsignedSmallInteger('seats')->default(4);
            $table->string('kind', 16)->default('table');
            $table->json('layout')->default($obj); // {"x","y","w","h","rotation"} on a 1000x1000 plan
            $table->string('status', 16)->default('unknown');
            $table->dateTime('status_since', 3)->nullable();
            $table->dateTime('status_locked_until', 3)->nullable();
            $table->unsignedBigInteger('current_session_id')->nullable(); // FK added with table_sessions
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->softDeletes();
            $table->index(['venue_id', 'status']);
        });
        // MySQL has no partial indexes: UNIQUE(venue_id, number) WHERE deleted_at IS NULL via a generated column.
        DB::statement('ALTER TABLE `tables` ADD COLUMN number_active VARCHAR(16) GENERATED ALWAYS AS (IF(deleted_at IS NULL, number, NULL)) VIRTUAL');
        DB::statement('ALTER TABLE `tables` ADD UNIQUE INDEX tables_venue_number_active_unique (venue_id, number_active)');
        DB::statement('ALTER TABLE `tables` ADD CONSTRAINT chk_tables_seats CHECK (seats BETWEEN 1 AND 30)');
        DB::statement("ALTER TABLE `tables` ADD CONSTRAINT chk_tables_kind CHECK (kind IN ('table','bar','sofa'))");
        DB::statement("ALTER TABLE `tables` ADD CONSTRAINT chk_tables_status CHECK (status IN ('free','seated','waiting','serving','cleaning','reserved','unknown'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('tables');
        Schema::dropIfExists('zones');
        Schema::dropIfExists('venues');
    }
};
