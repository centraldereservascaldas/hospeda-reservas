<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_commission_events', function (Blueprint $table): void {
            $table->uuid('actor_user_id')->nullable()->change();
            $table->string('actor_type', 20)->default('user');
        });
    }

    public function down(): void
    {
        if (DB::table('affiliate_commission_events')->whereNull('actor_user_id')->exists()) {
            throw new RuntimeException('Cannot remove system actor support while system events exist.');
        }
        Schema::table('affiliate_commission_events', function (Blueprint $table): void {
            $table->dropColumn('actor_type');
            $table->uuid('actor_user_id')->nullable(false)->change();
        });
    }
};
