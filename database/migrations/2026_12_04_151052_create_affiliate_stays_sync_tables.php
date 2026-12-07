<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('affiliate_stays_webhooks', function (Blueprint $table): void {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('action', 100);
            $table->string('reservation_id', 100)->nullable()->index();
            $table->timestampTz('event_at')->nullable();
            $table->string('state', 20)->default('pending')->index();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestampTz('next_attempt_at')->nullable()->index();
            $table->timestampTz('lease_until')->nullable()->index();
            $table->string('last_error', 80)->nullable();
            $table->timestampTz('processed_at')->nullable();
            $table->timestampsTz();
        });
        Schema::create('affiliate_stays_syncs', function (Blueprint $table): void {
            $table->foreignUuid('direct_booking_order_id')->primary()->constrained('direct_booking_orders')->restrictOnDelete();
            $table->string('reservation_status', 30)->nullable();
            $table->string('state', 20)->default('review');
            $table->string('payment_state', 20)->default('review');
            $table->string('reason', 80)->nullable();
            $table->unsignedBigInteger('revision')->default(0);
            $table->timestampTz('checked_at')->nullable();
            $table->timestampTz('order_updated_at')->nullable();
            $table->timestampsTz();
        });
    }

    public function down(): void
    {
        if (DB::table('affiliate_stays_syncs')->exists() || DB::table('affiliate_stays_webhooks')->exists()) {
            throw new RuntimeException('Cannot roll back affiliate Stays synchronization while records exist.');
        }
        Schema::dropIfExists('affiliate_stays_syncs');
        Schema::dropIfExists('affiliate_stays_webhooks');
    }
};
