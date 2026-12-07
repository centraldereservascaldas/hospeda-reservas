<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\StaysWebhookRequest;
use App\Services\StaysWebhookVerifier;
use Carbon\CarbonImmutable;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class StaysWebhookController extends Controller
{
    public function __invoke(StaysWebhookRequest $request, StaysWebhookVerifier $verifier): JsonResponse
    {
        $key = base64_decode((string) config('services.stays.webhook_public_key_base64'), true);
        $general = $request->routeIs('stays.webhook');
        if (! config($general ? 'services.stays.webhook_enabled' : 'services.stays.affiliate_sync_enabled') || ! is_string($key) || $key === '') {
            return response()->json(['succeed' => false], 503);
        }
        $event = $verifier->verify($request->getContent(), $request->header('x-stays-client-id'),
            $request->header('x-stays-signature'), (string) config('services.stays.client_id'), $key);
        if ($event === null) {
            return response()->json(['succeed' => false], 401);
        }
        $actions = ['reservation.created', 'reservation.modified', 'reservation.canceled', 'reservation.deleted', 'reservation.reactivated'];
        $isReservationEvent = in_array($event['action'], $actions, true);
        $id = $isReservationEvent ? ($event['payload']->_id ?? null) : null;
        if ($isReservationEvent && (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id))) {
            return response()->json(['succeed' => false], 422);
        }
        $canonical = json_encode((object) ['action' => $event['action'], '_dt' => $event['timestamp'], 'payload' => $event['payload']],
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS);
        $fingerprint = hash('sha256', $canonical);
        try {
            DB::transaction(function () use ($fingerprint, $event, $id, $isReservationEvent, $general): void {
                if ($general) {
                    $inventory = $isReservationEvent || in_array($event['action'], [
                        'calendar.rates.modified', 'calendar.restrictions.modified', 'listing.created', 'listing.linked', 'listing.unlinked', 'listing.modified',
                        'listing-rates-sell.modified', 'price-region.created', 'price-region.modified', 'price-region.deleted',
                        'season-sell.created', 'season-sell.modified', 'season-sell.deleted', 'season-sell.reactivated',
                    ], true);
                    $inserted = DB::table('stays_webhook_events')->insertOrIgnore([
                        'fingerprint' => $fingerprint, 'action' => $event['action'], 'event_at' => CarbonImmutable::parse($event['timestamp'])->utc(),
                        'state' => $inventory ? 'pending' : 'ignored', 'attempts' => 0,
                        'processed_at' => $inventory ? null : now(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    if ($inserted === 0) {
                        if (! DB::table('stays_webhook_events')->where('fingerprint', $fingerprint)->exists()) {
                            throw new \RuntimeException('Webhook receipt could not be persisted.');
                        }

                        return;
                    }
                    if (! $isReservationEvent || ! config('services.stays.affiliate_sync_enabled')) {
                        return;
                    }
                }
                $hasAffiliate = $isReservationEvent && (! $general || config('services.stays.affiliate_sync_enabled')) && DB::table('direct_booking_orders as booking')
                    ->join('affiliate_conversions as conversion', 'conversion.direct_booking_order_id', '=', 'booking.id')
                    ->where('booking.stays_reservation_id', $id)->exists();
                $insertedAffiliate = DB::table('affiliate_stays_webhooks')->insertOrIgnore([
                    'fingerprint' => $fingerprint, 'action' => $event['action'], 'reservation_id' => $id,
                    'event_at' => CarbonImmutable::parse($event['timestamp'])->utc(),
                    'state' => $hasAffiliate ? 'pending' : 'ignored', 'attempts' => 0,
                    'processed_at' => $hasAffiliate ? null : now(), 'created_at' => now(), 'updated_at' => now(),
                ]);
                if ($insertedAffiliate === 0 && ! DB::table('affiliate_stays_webhooks')->where('fingerprint', $fingerprint)->exists()) {
                    throw new \RuntimeException('Affiliate webhook receipt could not be persisted.');
                }
                if ($hasAffiliate && $insertedAffiliate === 1) {
                    $orderIds = DB::table('direct_booking_orders')->where('stays_reservation_id', $id)->select('id');
                    DB::table('affiliate_stays_syncs')->whereIn('direct_booking_order_id', $orderIds)->update([
                        'state' => 'review', 'payment_state' => 'review', 'reason' => 'new_notification', 'checked_at' => null, 'order_updated_at' => null,
                        'revision' => DB::raw('revision + 1'), 'updated_at' => now(),
                    ]);
                }
            });
        } catch (UniqueConstraintViolationException $exception) {
            if (! DB::table('affiliate_stays_webhooks')->where('fingerprint', $fingerprint)->exists()) {
                throw $exception;
            }
        }

        return response()->json(['succeed' => true]);
    }
}
