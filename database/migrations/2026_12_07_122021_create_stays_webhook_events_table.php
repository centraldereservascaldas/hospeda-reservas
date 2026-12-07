<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('stays_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('fingerprint', 64)->unique();
            $table->string('action', 100);
            $table->timestamp('event_at');
            $table->string('state', 20)->default('pending');
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('lease_until')->nullable();
            $table->string('last_error', 100)->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->index(['state', 'next_attempt_at', 'id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (DB::table('stays_webhook_events')->exists()) {
            throw new RuntimeException('Webhook events exist; refusing destructive rollback.');
        }
        Schema::dropIfExists('stays_webhook_events');
    }
};
