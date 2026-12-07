<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE affiliate_conversions DROP CONSTRAINT affiliate_conversions_status_check');
        DB::statement("ALTER TABLE affiliate_conversions ADD CONSTRAINT affiliate_conversions_status_check CHECK (status IN ('pending', 'approved', 'paid', 'cancelled'))");
    }

    public function down(): void
    {
        if (DB::table('affiliate_conversions')->where('status', 'cancelled')->exists()) {
            throw new RuntimeException('Cannot roll back affiliate commission statuses while cancelled records exist.');
        }
        if (DB::connection()->getDriverName() !== 'pgsql') {
            return;
        }

        DB::statement('ALTER TABLE affiliate_conversions DROP CONSTRAINT affiliate_conversions_status_check');
        DB::statement("ALTER TABLE affiliate_conversions ADD CONSTRAINT affiliate_conversions_status_check CHECK (status IN ('pending', 'approved', 'paid'))");
    }
};
