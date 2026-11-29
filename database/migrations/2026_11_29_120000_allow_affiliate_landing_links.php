<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('affiliate_short_links', function (Blueprint $table): void {
            $table->string('listing_id', 100)->nullable()->change();
            $table->text('destination_path')->nullable();
            $table->char('destination_key', 64)->nullable();
            $table->unique(['affiliate_user_id', 'destination_key', 'status'], 'affiliate_short_links_destination_unique');
        });

        Schema::table('affiliate_attributions', function (Blueprint $table): void {
            $table->string('listing_id', 100)->nullable()->change();
        });
    }

    public function down(): void
    {
        if (DB::table('affiliate_short_links')->whereNull('listing_id')->exists()
            || DB::table('affiliate_attributions')->whereNull('listing_id')->exists()) {
            throw new RuntimeException('Landing page affiliate links exist. Remove them before rolling back this migration.');
        }

        Schema::table('affiliate_short_links', function (Blueprint $table): void {
            $table->dropUnique('affiliate_short_links_destination_unique');
            $table->dropColumn(['destination_path', 'destination_key']);
            $table->string('listing_id', 100)->nullable(false)->change();
        });

        Schema::table('affiliate_attributions', function (Blueprint $table): void {
            $table->string('listing_id', 100)->nullable(false)->change();
        });
    }
};
