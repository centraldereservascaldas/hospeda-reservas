<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('direct_booking_payment_attempts', function (Blueprint $table): void {
            $table->string('gateway_order_id', 150)->nullable()->unique();
        });

        Schema::table('direct_booking_payment_webhooks', function (Blueprint $table): void {
            $table->string('gateway_payment_id', 150)->nullable()->change();
            $table->string('gateway_order_id', 150)->nullable()->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('direct_booking_payment_webhooks', function (Blueprint $table): void {
            $table->dropIndex(['gateway_order_id']);
            $table->dropColumn('gateway_order_id');
        });

        Schema::table('direct_booking_payment_attempts', function (Blueprint $table): void {
            $table->dropUnique(['gateway_order_id']);
            $table->dropColumn('gateway_order_id');
        });
    }
};
