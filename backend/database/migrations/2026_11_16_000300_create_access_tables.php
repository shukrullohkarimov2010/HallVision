<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('venue_id')->nullable()->constrained('venues')->cascadeOnDelete();
            $table->string('role', 16);
            $table->timestamps();
            $table->index(['organization_id', 'venue_id']);
        });
        // UNIQUE(user, org, venue, role) where NULL venue means "whole organization":
        // generated venue_key = IFNULL(venue_id, 0) makes NULLs comparable.
        DB::statement('ALTER TABLE memberships ADD COLUMN venue_key BIGINT UNSIGNED GENERATED ALWAYS AS (IFNULL(venue_id, 0)) VIRTUAL');
        DB::statement('ALTER TABLE memberships ADD UNIQUE INDEX memberships_unique_scope (user_id, organization_id, venue_key, role)');
        DB::statement("ALTER TABLE memberships ADD CONSTRAINT chk_memberships_role CHECK (role IN ('owner','manager','host','waiter','installer'))");
        DB::statement("ALTER TABLE memberships ADD CONSTRAINT chk_memberships_owner_org_wide CHECK (role <> 'owner' OR venue_id IS NULL)");

        Schema::create('invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('venue_id')->nullable()->constrained('venues')->cascadeOnDelete();
            $table->string('email', 190)->nullable();
            $table->string('phone', 24)->nullable();
            $table->string('role', 16);
            $table->char('token_hash', 64)->unique();
            $table->dateTime('expires_at');
            $table->dateTime('accepted_at')->nullable();
            $table->foreignId('invited_by')->constrained('users')->restrictOnDelete();
            $table->timestamps();
        });
        DB::statement('ALTER TABLE invitations ADD CONSTRAINT chk_invitations_contact CHECK (email IS NOT NULL OR phone IS NOT NULL)');
        DB::statement("ALTER TABLE invitations ADD CONSTRAINT chk_invitations_role CHECK (role IN ('owner','manager','host','waiter','installer'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('invitations');
        Schema::dropIfExists('memberships');
    }
};
