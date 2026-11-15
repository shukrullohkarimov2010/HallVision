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
        $emptyObject = new Expression('(JSON_OBJECT())');

        Schema::create('plans', function (Blueprint $table) {
            $table->id();
            $table->string('code', 32)->unique(); // starter|pro|network
            $table->string('name');
            $table->unsignedInteger('price_month_minor')->default(0);
            $table->char('currency', 3)->default('KZT');
            $table->json('limits');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('organizations', function (Blueprint $table) use ($emptyObject) {
            $table->id();
            $table->string('name', 160);
            $table->string('slug', 80)->unique();
            $table->string('status', 16)->default('trial');
            $table->foreignId('plan_id')->nullable()->constrained('plans')->restrictOnDelete();
            $table->dateTime('trial_ends_at')->nullable();
            $table->json('settings')->default($emptyObject);
            $table->timestamps();
            $table->softDeletes();
        });
        DB::statement("ALTER TABLE organizations ADD CONSTRAINT chk_organizations_status CHECK (status IN ('trial','active','suspended','cancelled'))");

        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('plan_id')->constrained('plans')->restrictOnDelete();
            $table->string('status', 16);
            $table->dateTime('current_period_start')->nullable();
            $table->dateTime('current_period_end')->nullable();
            $table->string('provider', 32)->nullable();
            $table->string('provider_ref', 120)->nullable();
            $table->dateTime('canceled_at')->nullable();
            $table->timestamps();
        });
        DB::statement("ALTER TABLE subscriptions ADD CONSTRAINT chk_subscriptions_status CHECK (status IN ('trialing','active','past_due','canceled'))");

        Schema::create('invoices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->restrictOnDelete();
            $table->foreignId('subscription_id')->nullable()->constrained('subscriptions')->nullOnDelete();
            $table->string('number', 32)->unique();
            $table->unsignedBigInteger('amount_minor');
            $table->char('currency', 3);
            $table->string('status', 16)->default('draft');
            $table->dateTime('issued_at')->nullable();
            $table->dateTime('due_at')->nullable();
            $table->dateTime('paid_at')->nullable();
            $table->string('pdf_path')->nullable();
            $table->timestamps();
        });
        DB::statement("ALTER TABLE invoices ADD CONSTRAINT chk_invoices_status CHECK (status IN ('draft','issued','paid','void'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('subscriptions');
        Schema::dropIfExists('organizations');
        Schema::dropIfExists('plans');
    }
};
