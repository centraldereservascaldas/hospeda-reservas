<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class EnqueueAffiliateStaysPolling extends Command
{
    protected $signature = 'stays:enqueue-affiliate-polling';

    protected $description = 'Schedule bounded recovery checks for affiliate reservation status';

    public function handle(): int
    {
        if (! config('services.stays.affiliate_sync_enabled')) {
            return self::SUCCESS;
        }
        $orders = DB::table('direct_booking_orders as booking')
            ->join('affiliate_conversions as conversion', 'conversion.direct_booking_order_id', '=', 'booking.id')
            ->leftJoin('affiliate_stays_syncs as sync', 'sync.direct_booking_order_id', '=', 'booking.id')
            ->whereNotNull('booking.stays_reservation_id')
            ->orderByRaw('CASE WHEN sync.updated_at IS NULL THEN 0 ELSE 1 END')
            ->orderBy('sync.updated_at')->orderBy('booking.id')
            ->limit(20)->get(['booking.id', 'booking.stays_reservation_id']);
        $window = intdiv(now()->timestamp, 600);
        foreach ($orders as $order) {
            DB::table('affiliate_stays_webhooks')->insertOrIgnore([
                'fingerprint' => hash('sha256', 'poll:'.$order->id.':'.$window),
                'action' => 'poll', 'reservation_id' => $order->stays_reservation_id,
                'state' => 'pending', 'attempts' => 0, 'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return self::SUCCESS;
    }
}
