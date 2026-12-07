<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const CATALOG_INDEX = 'affiliate_short_links_affiliate_user_id_listing_id_status_unique';

    private const PARTIAL_INDEX = 'affiliate_short_links_active_catalog_unique';

    public function up(): void
    {
        $driver = DB::getDriverName();
        if (! in_array($driver, ['pgsql', 'sqlite'], true)) {
            throw new RuntimeException('Partial unique indexes are required for affiliate destination links.');
        }

        Schema::table('affiliate_short_links', function (Blueprint $table): void {
            $table->dropUnique(self::CATALOG_INDEX);
        });

        DB::statement('CREATE UNIQUE INDEX '.self::PARTIAL_INDEX.' ON affiliate_short_links (affiliate_user_id, listing_id, status) WHERE listing_id IS NOT NULL AND destination_key IS NULL');
    }

    public function down(): void
    {
        $duplicatesExist = DB::table('affiliate_short_links')
            ->select('affiliate_user_id', 'listing_id')
            ->whereNotNull('listing_id')
            ->groupBy('affiliate_user_id', 'listing_id', 'status')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicatesExist) {
            throw new RuntimeException('Duplicate active affiliate catalog links exist. Resolve them before rolling back this migration.');
        }

        DB::statement('DROP INDEX IF EXISTS '.self::PARTIAL_INDEX);
        Schema::table('affiliate_short_links', function (Blueprint $table): void {
            $table->unique(['affiliate_user_id', 'listing_id', 'status']);
        });
    }
};
