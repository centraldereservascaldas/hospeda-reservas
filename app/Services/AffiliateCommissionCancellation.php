<?php

namespace App\Services;

use App\Enums\AffiliateCommissionStatus;
use App\Enums\DirectBookingOrderStatus;
use App\Models\DirectBookingOrder;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class AffiliateCommissionCancellation
{
    public function __construct(
        private readonly StaysExternalApiClient $stays,
        private readonly DirectStaysReservationMatcher $matcher,
        private readonly AffiliateCommissionAuditRecorder $audit,
    ) {}

    /** @return array{code: string, status: int} */
    public function reconcile(int $conversionId, ?string $actorId, ?int $expectedSyncRevision = null): array
    {
        $orderId = DB::table('affiliate_conversions')->where('id', $conversionId)->value('direct_booking_order_id');
        $order = $orderId === null ? null : DirectBookingOrder::query()->find($orderId);
        if ($order === null) {
            return ['code' => 'commission_not_found', 'status' => 404];
        }
        if (! is_string($order->stays_reservation_id) || $order->stays_reservation_id === '') {
            return ['code' => 'reservation_reference_missing', 'status' => 409];
        }
        $reservation = $this->stays->get('/booking/reservations/'.rawurlencode($order->stays_reservation_id));
        if (! is_array($reservation)) {
            return ['code' => 'stays_data_unavailable', 'status' => 503];
        }

        return DB::transaction(function () use ($conversionId, $actorId, $orderId, $reservation, $expectedSyncRevision): array {
            $conversion = DB::table('affiliate_conversions')->where('id', $conversionId)->lockForUpdate()->first();
            $lockedOrder = DirectBookingOrder::query()->whereKey($orderId)->lockForUpdate()->first();
            if ($conversion === null || $lockedOrder === null || $conversion->direct_booking_order_id !== $orderId) {
                return ['code' => 'commission_not_found', 'status' => 404];
            }
            if ($expectedSyncRevision !== null) {
                $snapshot = DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $orderId)->lockForUpdate()->first();
                $orderVersion = $lockedOrder->getRawOriginal('updated_at');
                if ($snapshot === null || $snapshot->state !== 'matched' || (int) $snapshot->revision !== $expectedSyncRevision
                    || ! is_string($snapshot->checked_at) || CarbonImmutable::parse($snapshot->checked_at)->lessThan(now()->subMinutes(20))
                    || ! is_string($snapshot->order_updated_at) || ! is_string($orderVersion)
                    || ! CarbonImmutable::parse($snapshot->order_updated_at)->equalTo(CarbonImmutable::parse($orderVersion))
                    || ! CarbonImmutable::parse($snapshot->checked_at)->greaterThan(CarbonImmutable::parse($orderVersion))) {
                    return ['code' => 'sync_state_changed', 'status' => 409];
                }
            }
            if (! $this->matcher->matchesIdentity($reservation, $lockedOrder)) {
                return ['code' => 'reservation_identity_mismatch', 'status' => 409];
            }
            $reason = match (true) {
                ($reservation['type'] ?? null) === 'canceled' => 'stays_reservation_canceled',
                $lockedOrder->status === DirectBookingOrderStatus::Reembolsado => 'gateway_refund_confirmed',
                default => null,
            };
            if ($reason === null) {
                return ['code' => 'cancellation_not_confirmed', 'status' => 409];
            }
            if ($conversion->status === AffiliateCommissionStatus::Cancelled->value) {
                return ['code' => 'commission_cancelled', 'status' => 200];
            }
            if ($conversion->status === AffiliateCommissionStatus::Paid->value) {
                $alreadyReported = $actorId === null && DB::table('affiliate_commission_events')
                    ->where('affiliate_conversion_id', $conversionId)->where('event_type', 'paid_cancellation_review_required')
                    ->where('actor_type', 'system')->exists();
                if (! $alreadyReported) {
                    $this->audit->record($conversionId, $actorId, 'paid_cancellation_review_required', $conversion->status, $conversion->status, [
                        'reason' => $reason,
                    ]);
                }

                return ['code' => 'paid_commission_requires_review', 'status' => 409];
            }
            if (! in_array($conversion->status, [AffiliateCommissionStatus::Pending->value, AffiliateCommissionStatus::Approved->value], true)) {
                return ['code' => 'commission_not_cancellable', 'status' => 409];
            }
            $this->audit->record($conversionId, $actorId, 'cancelled', $conversion->status, AffiliateCommissionStatus::Cancelled->value, [
                'reason' => $reason,
                'previous_approved_amount_cents' => $conversion->approved_amount_cents,
            ]);
            DB::table('affiliate_conversions')->where('id', $conversionId)->update([
                'status' => AffiliateCommissionStatus::Cancelled->value,
                'approved_amount_cents' => null,
                'updated_at' => now(),
            ]);

            return ['code' => 'commission_cancelled', 'status' => 200];
        });
    }
}
