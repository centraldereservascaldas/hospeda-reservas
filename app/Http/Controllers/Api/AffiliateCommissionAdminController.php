<?php

namespace App\Http\Controllers\Api;

use App\Data\VerifiedGuest;
use App\Enums\AffiliateCommissionStatus;
use App\Enums\DirectBookingOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\ApproveAffiliateCommissionRequest;
use App\Http\Requests\MarkAffiliateCommissionPaidRequest;
use App\Models\DirectBookingOrder;
use App\Services\AffiliateCommissionAuditRecorder;
use App\Services\AffiliateCommissionCalculator;
use App\Services\AffiliateCommissionCancellation;
use App\Services\AffiliateCommissionEligibility;
use App\Services\AffiliateStaysReservationInspection;
use App\Services\AffiliateStaysSyncService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AffiliateCommissionAdminController extends Controller
{
    public function index(Request $request, AffiliateCommissionCalculator $calculator): JsonResponse
    {
        $filters = $request->validate([
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'affiliate' => ['sometimes', 'uuid'],
            'q' => ['sometimes', 'string', 'max:100'],
        ]);
        $page = $filters['page'] ?? 1;
        $items = DB::table('affiliate_conversions as conversion')
            ->join('affiliate_accounts as affiliate', 'affiliate.user_id', '=', 'conversion.affiliate_user_id')
            ->leftJoin('direct_booking_orders as booking', 'booking.id', '=', 'conversion.direct_booking_order_id')
            ->leftJoin('partner_checkout_orders as partner', 'partner.id', '=', 'conversion.partner_checkout_order_id')
            ->leftJoin('affiliate_short_links as link', 'link.id', '=', 'conversion.affiliate_short_link_id')
            ->when(isset($filters['affiliate']), fn ($query) => $query->where('conversion.affiliate_user_id', $filters['affiliate']))
            ->when(isset($filters['q']), function ($query) use ($filters): void {
                $search = '%'.$filters['q'].'%';
                $query->where(fn ($filter) => $filter->whereLike('booking.stays_reservation_id', $search)
                    ->orWhereLike('affiliate.full_name', $search)->orWhereLike('booking.public_reference', $search));
            })
            ->orderByDesc('conversion.created_at')->orderByDesc('conversion.id')
            ->simplePaginate(50, ['conversion.id', 'conversion.partner_checkout_order_id', 'affiliate.full_name', 'affiliate.nickname',
                'booking.listing_id', 'partner.supplier_property_id', 'partner.status as partner_status',
                'link.token as short_link_token', 'conversion.attributed_at', 'conversion.last_clicked_at', 'booking.status as booking_status',
                'booking.check_in', 'booking.check_out', 'booking.reservation_status', 'booking.payment_status', 'booking.quote_total',
                'booking.currency', 'partner.base_cents as partner_base_cents', 'partner.payment_cents as partner_payment_cents',
                'partner.attention_reason as partner_attention_reason',
                DB::raw("CASE WHEN partner.payment_id IS NOT NULL AND partner.status IN ('payment_verified', 'awaiting_seller_payment', 'supplier_payment_recorded') THEN 1 ELSE 0 END as partner_payment_verified"),
                'partner.currency as partner_currency', 'conversion.commission_base_cents',
                'conversion.commission_basis_points', 'conversion.status', 'conversion.approved_amount_cents',
                'conversion.created_at', 'booking.stays_reservation_id', 'booking.public_reference as order_reference', 'conversion.paid_at', 'conversion.payment_reference'], 'page', $page);
        $items->getCollection()->transform(function (object $item) use ($calculator): object {
            $isPartnerSale = $item->partner_checkout_order_id !== null;
            $item->supplier = $isPartnerSale ? 'imobsys' : 'stays';
            $item->listing_id = $isPartnerSale ? $item->supplier_property_id : $item->listing_id;
            $item->booking_status = $isPartnerSale ? $item->partner_status : $item->booking_status;
            $item->currency = $isPartnerSale ? $item->partner_currency : $item->currency;
            $item->quote_total = $isPartnerSale ? number_format(((int) $item->commission_base_cents) / 100, 2, '.', '') : $item->quote_total;
            $item->base_amount_cents = $isPartnerSale ? (int) $item->partner_base_cents : null;
            $item->charged_amount_cents = $isPartnerSale ? (int) $item->partner_payment_cents : null;
            $item->partner_payment_verified = $isPartnerSale && (bool) $item->partner_payment_verified;
            $item->partner_payment_review = $isPartnerSale && $item->partner_attention_reason === 'payment_refund_review';
            unset($item->partner_attention_reason);
            $item->commission_display_status = $isPartnerSale && $item->partner_status === 'payment_cancelled'
                ? 'cancelled' : ($isPartnerSale && $item->partner_status === 'payment_rejected' ? 'rejected'
                    : ($item->partner_payment_review ? 'review' : $item->status));
            if ($isPartnerSale) {
                $item->approved_amount_cents = null;
            }
            $item->calculated_amount_cents = $isPartnerSale && ($item->commission_base_cents === null
                || $item->commission_basis_points === null || $item->partner_payment_review
                || in_array($item->partner_status, ['payment_rejected', 'payment_cancelled'], true))
                ? null
                : $calculator->calculateCents(
                    (string) $item->quote_total,
                    (string) $item->currency,
                    $item->commission_basis_points === null ? null : (int) $item->commission_basis_points,
                );
            unset($item->partner_checkout_order_id, $item->partner_base_cents, $item->partner_payment_cents,
                $item->partner_currency, $item->commission_base_cents);

            return $item;
        });

        return response()->json(['success' => true, 'commissions' => $items->items(), 'hasMore' => $items->hasMorePages()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function events(Request $request, int $id): JsonResponse
    {
        if (! DB::table('affiliate_conversions')->where('id', $id)->exists()) {
            return response()->json(['success' => false, 'code' => 'commission_not_found'], 404);
        }

        $page = $request->validate(['page' => ['sometimes', 'integer', 'min:1', 'max:100000']])['page'] ?? 1;
        $results = DB::table('affiliate_commission_events')->where('affiliate_conversion_id', $id)
            ->orderBy('created_at')->orderBy('id')->simplePaginate(100, ['*'], 'page', $page);
        $events = $results->getCollection()->map(fn (object $event): array => [
            'id' => $event->id,
            'actorUserId' => $event->actor_user_id,
            'actorType' => $event->actor_type,
            'type' => $event->event_type,
            'fromStatus' => $event->from_status,
            'toStatus' => $event->to_status,
            'evidence' => json_decode($event->evidence, true),
            'createdAt' => $event->created_at,
        ]);

        return response()->json(['success' => true, 'events' => $events, 'hasMore' => $results->hasMorePages()])
            ->header('Cache-Control', 'private, no-store');
    }

    public function reconcileCancellation(Request $request, int $id, AffiliateCommissionCancellation $cancellation): JsonResponse
    {
        $actor = $request->attributes->get('verified_guest');
        if (! $actor instanceof VerifiedGuest) {
            return response()->json(['success' => false, 'code' => 'invalid_session'], 401);
        }
        if ($this->isPartnerCommission($id)) {
            return response()->json(['success' => false, 'code' => 'partner_commission_not_supported'], 409);
        }
        $result = $cancellation->reconcile($id, $actor->id);

        return response()->json(['success' => $result['status'] === 200, 'code' => $result['code']], $result['status'])
            ->header('Cache-Control', 'private, no-store');
    }

    public function reconciliation(int $id, AffiliateStaysReservationInspection $reconciliation): JsonResponse
    {
        if ($this->isPartnerCommission($id)) {
            return response()->json(['success' => false, 'code' => 'partner_commission_not_supported'], 409);
        }
        $orderId = DB::table('affiliate_conversions')->where('id', $id)->value('direct_booking_order_id');
        $order = $orderId === null ? null : DirectBookingOrder::query()->find($orderId);
        if ($order === null) {
            return response()->json(['success' => false, 'code' => 'commission_not_found'], 404);
        }

        return response()->json(['success' => true, ...$reconciliation->inspect($order)])
            ->header('Cache-Control', 'private, no-store');
    }

    public function verifyStays(Request $request, int $id, AffiliateStaysSyncService $sync, AffiliateCommissionCancellation $cancellation, AffiliateCommissionEligibility $eligibility): JsonResponse
    {
        $actor = $request->attributes->get('verified_guest');
        if (! $actor instanceof VerifiedGuest) {
            return response()->json(['success' => false, 'code' => 'invalid_session'], 401);
        }
        if ($this->isPartnerCommission($id)) {
            return response()->json(['success' => false, 'code' => 'partner_commission_not_supported'], 409);
        }
        $conversion = DB::table('affiliate_conversions')->where('id', $id)->first();
        $order = $conversion ? DirectBookingOrder::query()->find($conversion->direct_booking_order_id) : null;
        if ($order === null) {
            return response()->json(['success' => false, 'code' => 'commission_not_found'], 404);
        }
        if (! config('services.stays.affiliate_sync_enabled')) {
            return response()->json(['success' => false, 'code' => 'stays_sync_disabled'], 503);
        }
        if (! is_string($order->stays_reservation_id) || $order->stays_reservation_id === '') {
            return response()->json(['success' => false, 'code' => 'reservation_reference_missing'], 409);
        }
        $result = $sync->sync($order->stays_reservation_id);
        $snapshot = DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $order->id)->first();
        if ($result !== 'synced' || $snapshot === null || $snapshot->state !== 'matched') {
            return response()->json(['success' => false, 'code' => 'stays_verification_failed'], 409)->header('Cache-Control', 'private, no-store');
        }
        $cancellationCode = null;
        if ($snapshot->reservation_status === 'canceled' || $order->status === DirectBookingOrderStatus::Reembolsado) {
            $cancellationCode = $cancellation->reconcile($id, $actor->id, (int) $snapshot->revision)['code'];
        }
        $currentOrder = DB::table('direct_booking_orders')->where('id', $order->id)->first();
        $decision = $this->eligibilityDecision($conversion, $currentOrder, $eligibility);

        return response()->json(['success' => true, 'reservationStatus' => $snapshot->reservation_status,
            'paymentState' => $snapshot->payment_state, 'reason' => $snapshot->reason,
            'eligibilityReasons' => $decision['reasons'], 'cancellationCode' => $cancellationCode])
            ->header('Cache-Control', 'private, no-store');
    }

    public function confirmStay(ApproveAffiliateCommissionRequest $request, int $id, AffiliateCommissionEligibility $eligibility, AffiliateCommissionAuditRecorder $audit): JsonResponse
    {
        $actor = $request->attributes->get('verified_guest');
        if (! $actor instanceof VerifiedGuest) {
            return response()->json(['success' => false, 'code' => 'invalid_session'], 401);
        }
        if ($this->isPartnerCommission($id)) {
            return response()->json(['success' => false, 'code' => 'partner_commission_not_supported'], 409);
        }
        $confirmed = DB::transaction(function () use ($id, $request, $actor, $eligibility, $audit): bool {
            $conversion = DB::table('affiliate_conversions')->where('id', $id)->lockForUpdate()->first();
            if ($conversion === null || ! in_array($conversion->status, ['pending', 'approved'], true)) {
                return false;
            }
            $booking = DB::table('direct_booking_orders')->where('id', $conversion->direct_booking_order_id)->lockForUpdate()->first();
            if ($booking === null || ! in_array($booking->status, ['confirmado', 'concluido'], true) || ! config('services.stays.affiliate_sync_enabled') || ! $this->hasFreshStaysConfirmation($booking)) {
                return false;
            }
            $decision = $eligibility->evaluate($booking);
            if (array_diff($decision['reasons'], ['stay_not_completed']) !== []) {
                return false;
            }
            $audit->record($id, $actor->id, 'stay_confirmed', $conversion->status, $conversion->status, [
                'reason' => $request->validated('reason'), 'booking_updated_at' => $booking->updated_at,
                'check_out' => $booking->check_out,
            ]);

            return true;
        });

        return response()->json(['success' => $confirmed, 'code' => $confirmed ? 'stay_confirmed' : 'stay_confirmation_blocked'], $confirmed ? 200 : 409)->header('Cache-Control', 'private, no-store');
    }

    private function eligibilityDecision(object $conversion, ?object $booking, AffiliateCommissionEligibility $eligibility): array
    {
        $decision = $eligibility->evaluate($booking);
        if ($booking !== null && config('services.stays.affiliate_sync_enabled')) {
            $event = DB::table('affiliate_commission_events')->where('affiliate_conversion_id', $conversion->id)
                ->where('event_type', 'stay_confirmed')->orderByDesc('id')->first();
            $evidence = $event ? json_decode($event->evidence, true) : null;
            if (is_array($evidence) && ($evidence['booking_updated_at'] ?? null) === $booking->updated_at
                && ($evidence['check_out'] ?? null) === $booking->check_out) {
                $decision['reasons'] = array_values(array_diff($decision['reasons'], ['stay_not_completed']));
                $decision['eligible'] = $decision['reasons'] === [];
            } elseif (! in_array('stay_not_completed', $decision['reasons'], true)) {
                $decision['reasons'][] = 'stay_not_completed';
                $decision['eligible'] = false;
            }
        }

        return $decision;
    }

    public function approve(
        ApproveAffiliateCommissionRequest $request,
        int $id,
        AffiliateCommissionEligibility $eligibility,
        AffiliateCommissionCalculator $calculator,
        AffiliateCommissionAuditRecorder $audit,
    ): JsonResponse {
        $reviewer = $request->attributes->get('verified_guest');
        if (! $reviewer instanceof VerifiedGuest) {
            return response()->json(['success' => false, 'code' => 'invalid_session'], 401);
        }
        if ($this->isPartnerCommission($id)) {
            return response()->json(['success' => false, 'code' => 'partner_commission_not_supported'], 409);
        }

        $approved = DB::transaction(function () use ($request, $reviewer, $id, $eligibility, $calculator, $audit): bool {
            $conversion = DB::table('affiliate_conversions')->where('id', $id)->lockForUpdate()->first();
            if (! $conversion) {
                return false;
            }
            $booking = DB::table('direct_booking_orders')->where('id', $conversion->direct_booking_order_id)->lockForUpdate()->first();
            $decision = $this->eligibilityDecision($conversion, $booking, $eligibility);
            if ($booking !== null && ! $this->hasFreshStaysConfirmation($booking)) {
                $decision['eligible'] = false;
                $decision['reasons'][] = 'stays_status_unverified';
            }
            $amountCents = $booking === null ? null : $calculator->calculateCents(
                (string) $booking->quote_total,
                (string) $booking->currency,
                $conversion->commission_basis_points === null ? null : (int) $conversion->commission_basis_points,
            );
            $eligible = $conversion->status === AffiliateCommissionStatus::Pending->value
                && $decision['eligible'] && $amountCents !== null;
            $audit->record($id, $reviewer->id, $eligible ? 'approved' : 'approval_blocked', $conversion->status,
                $eligible ? AffiliateCommissionStatus::Approved->value : $conversion->status, [
                    'reasons' => $eligible ? [] : [...$decision['reasons'], ...($amountCents === null ? ['commission_amount_unavailable'] : []), ...($conversion->status === AffiliateCommissionStatus::Pending->value ? [] : ['commission_not_pending'])],
                    'conversion' => [
                        'affiliate_user_id' => $conversion->affiliate_user_id,
                        'booking_order_id' => $conversion->direct_booking_order_id,
                        'commission_basis_points' => $conversion->commission_basis_points,
                    ],
                    'booking' => $decision['evidence'],
                    'calculated_amount_cents' => $eligible ? $amountCents : null,
                    'commission_basis_points' => $conversion->commission_basis_points ?? AffiliateCommissionCalculator::DEFAULT_BASIS_POINTS,
                    'calculation_version' => AffiliateCommissionCalculator::VERSION,
                    'reason' => $request->validated('reason'),
                ]);

            if (! $eligible) {
                return false;
            }

            DB::table('affiliate_conversions')->where('id', $id)->update([
                'status' => AffiliateCommissionStatus::Approved->value,
                'approved_amount_cents' => $amountCents,
                'reviewed_at' => now(),
                'reviewed_by' => $reviewer->id,
                'updated_at' => now(),
            ]);

            return true;
        });

        return $approved ? response()->json(['success' => true, 'status' => AffiliateCommissionStatus::Approved->value])
            : response()->json(['success' => false, 'code' => 'commission_not_eligible'], 409);
    }

    private function hasFreshStaysConfirmation(object $booking): bool
    {
        if (! config('services.stays.affiliate_sync_enabled')) {
            return false;
        }

        if (! is_string($booking->updated_at ?? null)) {
            return false;
        }

        return DB::table('affiliate_stays_syncs')->where('direct_booking_order_id', $booking->id)
            ->where('order_updated_at', $booking->updated_at)
            ->whereColumn('checked_at', '>', 'order_updated_at')
            ->where('state', 'matched')->where('reservation_status', 'booked')->where('payment_state', 'verified')
            ->where('checked_at', '>=', now()->subMinutes(20))->lockForUpdate()->first() !== null;
    }

    public function markPaid(
        MarkAffiliateCommissionPaidRequest $request,
        int $id,
        AffiliateCommissionEligibility $eligibility,
        AffiliateCommissionAuditRecorder $audit,
    ): JsonResponse {
        $reviewer = $request->attributes->get('verified_guest');
        if (! $reviewer instanceof VerifiedGuest) {
            return response()->json(['success' => false, 'code' => 'invalid_session'], 401);
        }
        if ($this->isPartnerCommission($id)) {
            return response()->json(['success' => false, 'code' => 'partner_commission_not_supported'], 409);
        }

        $payoutsDisabled = false;
        $marked = DB::transaction(function () use ($request, $reviewer, $id, $eligibility, $audit, &$payoutsDisabled): bool {
            $conversion = DB::table('affiliate_conversions')->where('id', $id)->lockForUpdate()->first();
            if (! $conversion) {
                return false;
            }
            $booking = DB::table('direct_booking_orders')->where('id', $conversion->direct_booking_order_id)->lockForUpdate()->first();
            $decision = $this->eligibilityDecision($conversion, $booking, $eligibility);
            if ($booking !== null && ! $this->hasFreshStaysConfirmation($booking)) {
                $decision['eligible'] = false;
                $decision['reasons'][] = 'stays_status_unverified';
            }
            if (! config('services.hospeda.affiliate_payouts_enabled')) {
                $payoutsDisabled = true;
                $audit->record($id, $reviewer->id, 'payment_blocked', $conversion->status, $conversion->status, [
                    'reasons' => ['affiliate_payouts_disabled'],
                    'conversion' => [
                        'affiliate_user_id' => $conversion->affiliate_user_id,
                        'booking_order_id' => $conversion->direct_booking_order_id,
                        'approved_amount_cents' => $conversion->approved_amount_cents,
                    ],
                    'booking' => $decision['evidence'],
                    'payment_reference' => $request->validated('paymentReference'),
                ]);

                return false;
            }
            $eligible = $conversion->status === AffiliateCommissionStatus::Approved->value
                && (int) $conversion->approved_amount_cents > 0 && $decision['eligible'];
            $audit->record($id, $reviewer->id, $eligible ? 'paid' : 'payment_blocked', $conversion->status,
                $eligible ? AffiliateCommissionStatus::Paid->value : $conversion->status, [
                    'reasons' => $eligible ? [] : [...$decision['reasons'], ...($conversion->status !== AffiliateCommissionStatus::Approved->value ? ['commission_not_approved'] : []),
                        ...((int) $conversion->approved_amount_cents > 0 ? [] : ['commission_amount_missing'])],
                    'conversion' => [
                        'affiliate_user_id' => $conversion->affiliate_user_id,
                        'booking_order_id' => $conversion->direct_booking_order_id,
                        'approved_amount_cents' => $conversion->approved_amount_cents,
                    ],
                    'booking' => $decision['evidence'],
                    'payment_reference' => $request->validated('paymentReference'),
                ]);

            if (! $eligible) {
                return false;
            }

            DB::table('affiliate_conversions')->where('id', $id)->update([
                'status' => AffiliateCommissionStatus::Paid->value,
                'paid_at' => now(),
                'paid_by' => $reviewer->id,
                'payment_reference' => $request->validated('paymentReference'),
                'updated_at' => now(),
            ]);

            return true;
        });

        return $marked ? response()->json(['success' => true, 'status' => AffiliateCommissionStatus::Paid->value])
            : response()->json(['success' => false, 'code' => $payoutsDisabled ? 'affiliate_payouts_disabled' : 'commission_not_payable'], 409);
    }

    private function isPartnerCommission(int $id): bool
    {
        return DB::table('affiliate_conversions')->where('id', $id)
            ->whereNotNull('partner_checkout_order_id')->exists();
    }
}
