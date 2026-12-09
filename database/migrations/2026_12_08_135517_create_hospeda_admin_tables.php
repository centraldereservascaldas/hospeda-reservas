<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hospeda_admin_profiles', function (Blueprint $table): void {
            $table->id();
            $table->string('name', 80)->unique();
            $table->json('permissions');
            $table->timestamps();
        });

        Schema::create('hospeda_admin_members', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->foreignId('profile_id')->constrained('hospeda_admin_profiles')->restrictOnDelete();
            $table->timestamps();
        });

        Schema::create('hospeda_admin_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('actor_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('action', 80);
            $table->string('target', 100);
            $table->timestampTz('created_at')->useCurrent();
        });

        Schema::create('hospeda_stay_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('direct_booking_order_id')->constrained()->restrictOnDelete();
            $table->string('reservation_id', 100)->unique();
            $table->string('listing_id', 100)->index();
            $table->unsignedSmallInteger('rating');
            $table->text('body');
            $table->string('status', 20)->default('pending');
            $table->timestampTz('published_at')->nullable();
            $table->timestampsTz();
            $table->index(['listing_id', 'status', 'published_at'], 'hospeda_review_listing_publication');
        });

        Schema::create('hospeda_site_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('event', 24);
            $table->string('visitor', 64);
            $table->string('session', 64);
            $table->string('listing_id', 100)->nullable();
            $table->timestampTz('recorded_at');
            $table->index(['recorded_at', 'event'], 'hospeda_site_reporting');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hospeda_site_events');
        Schema::dropIfExists('hospeda_stay_reviews');
        Schema::dropIfExists('hospeda_admin_events');
        Schema::dropIfExists('hospeda_admin_members');
        Schema::dropIfExists('hospeda_admin_profiles');
    }
};
