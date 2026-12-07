<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_conversions', function (Blueprint $table): void {
            $table->foreignUuid('direct_booking_order_id')->nullable()->change();
            $table->foreignUuid('partner_checkout_order_id')->nullable()->unique()->constrained('partner_checkout_orders')->restrictOnDelete();
            $table->unsignedBigInteger('commission_base_cents')->nullable();
        });

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE affiliate_conversions ADD CONSTRAINT affiliate_conversions_one_order_origin CHECK ((direct_booking_order_id IS NOT NULL) <> (partner_checkout_order_id IS NOT NULL))');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared("CREATE TRIGGER affiliate_conversions_origin_insert BEFORE INSERT ON affiliate_conversions WHEN (NEW.direct_booking_order_id IS NOT NULL) = (NEW.partner_checkout_order_id IS NOT NULL) BEGIN SELECT RAISE(ABORT, 'affiliate conversion must have exactly one order origin'); END");
            DB::unprepared("CREATE TRIGGER affiliate_conversions_origin_update BEFORE UPDATE OF direct_booking_order_id, partner_checkout_order_id ON affiliate_conversions WHEN (NEW.direct_booking_order_id IS NOT NULL) = (NEW.partner_checkout_order_id IS NOT NULL) BEGIN SELECT RAISE(ABORT, 'affiliate conversion must have exactly one order origin'); END");
        }
    }

    public function down(): void
    {
        if (DB::table('affiliate_conversions')->whereNotNull('partner_checkout_order_id')->exists()) {
            throw new RuntimeException('Partner affiliate conversions exist; migration rollback would discard attribution history.');
        }

        if (DB::getDriverName() === 'pgsql') {
            DB::statement('ALTER TABLE affiliate_conversions DROP CONSTRAINT affiliate_conversions_one_order_origin');
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::unprepared('DROP TRIGGER IF EXISTS affiliate_conversions_origin_insert');
            DB::unprepared('DROP TRIGGER IF EXISTS affiliate_conversions_origin_update');
        }

        Schema::table('affiliate_conversions', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('partner_checkout_order_id');
            $table->dropColumn('commission_base_cents');
            $table->foreignUuid('direct_booking_order_id')->nullable(false)->change();
        });
    }
};
