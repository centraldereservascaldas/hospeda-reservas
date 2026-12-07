<?php

namespace App\Services;

use App\Models\DirectBookingOrder;
use Illuminate\Support\Facades\DB;

class AffiliateStaysSyncService
{
    public function __construct(
        private readonly StaysExternalApiClient $stays,
        private readonly DirectStaysReservationMatcher $matcher,
    ) {}

    public function sync(string $reservationId): string
    {
        $order = DirectBookingOrder::query()->where('stays_reservation_id', $reservationId)
            ->whereExists(fn ($query) => $query->selectRaw('1')->from('affiliate_conversions')
                ->whereColumn('affiliate_conversions.direct_booking_order_id', 'direct_booking_orders.id'))->first();
        if ($order === null) {
            return 'order_not_found';
        }
        DB::table('affiliate_stays_syncs')->insertOrIgnore([
            'direct_booking_order_id' => $order->id, 'state' => 'review', 'revision' => 0,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        $revision = DB::transaction(function () use ($order): int {
            $snapshot = DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $order->id)->lockForUpdate()->first();
            $revision = (int) $snapshot->revision + 1;
            DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $order->id)->update([
                'revision' => $revision, 'state' => 'checking', 'payment_state' => 'review', 'reason' => null, 'checked_at' => null, 'order_updated_at' => null, 'updated_at' => now(),
            ]);

            return $revision;
        });
        $endpoint = '/booking/reservations/'.rawurlencode($reservationId);
        $reservation = $this->stays->get($endpoint, timeout: 3);
        $payments = is_array($reservation) ? $this->stays->get($endpoint.'/payments', timeout: 3) : null;

        return DB::transaction(function () use ($order, $reservation, $payments, $reservationId, $revision): string {
            $snapshot = DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $order->id)->lockForUpdate()->first();
            if ($snapshot === null || (int) $snapshot->revision !== $revision) {
                return 'superseded';
            }
            $current = DirectBookingOrder::query()->find($order->id);
            $reason = match (true) {
                ! is_array($reservation) => 'stays_unavailable',
                $current === null || $current->stays_reservation_id !== $reservationId => 'order_changed',
                ! $this->matcher->matchesIdentity($reservation, $current) => 'reservation_identity_mismatch',
                ! in_array($reservation['type'] ?? null, ['reserved', 'booked', 'canceled', 'blocked'], true) => 'unsupported_reservation_status',
                default => null,
            };
            $commercialMatches = $reason === null && $this->matcher->matchesCommercialDetails($reservation, $current);
            $paymentState = $commercialMatches && is_array($payments) && $this->paymentsMatch($payments, $current)
                ? 'verified' : 'review';
            DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $order->id)->update([
                'reservation_status' => $reason === null ? $reservation['type'] : null,
                'state' => $reason === null ? 'matched' : 'review',
                'payment_state' => $paymentState,
                'reason' => $reason ?? (! $commercialMatches ? 'reservation_details_mismatch' : ($paymentState === 'review' ? 'payment_unverified' : null)),
                'checked_at' => $reason === null ? now() : null,
                'order_updated_at' => $reason === null ? $current->getRawOriginal('updated_at') : null,
                'updated_at' => now(),
            ]);

            if ($reason === null && $payments === null && $reservation['type'] !== 'canceled') {
                return 'stays_payments_unavailable';
            }

            return $reason ?? 'synced';
        });
    }

    /** @param array<int, mixed> $payments */
    private function paymentsMatch(array $payments, DirectBookingOrder $order): bool
    {
        if (! array_is_list($payments) || $payments === []) {
            return false;
        }
        $total = 0;
        foreach ($payments as $payment) {
            if (! is_array($payment) || ($payment['type'] ?? null) !== 'credit' || ($payment['status'] ?? null) !== 'completed') {
                return false;
            }
            $amount = MoneyAmount::toCents($payment['_f_val'] ?? null);
            if ($amount === null || $amount > PHP_INT_MAX - $total) {
                return false;
            }
            $total += $amount;
        }

        $expected = MoneyAmount::toCents($order->quote_total);

        return $expected !== null && $expected > 0 && $total === $expected;
    }
}
