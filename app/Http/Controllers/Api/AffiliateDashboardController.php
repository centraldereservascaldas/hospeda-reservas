<?php

namespace App\Http\Controllers\Api;

use App\Data\VerifiedGuest;
use App\Enums\AffiliateCommissionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\AffiliateDashboardRequest;
use App\Models\AffiliateAccount;
use App\Services\AffiliateCommissionCalculator;
use App\Services\AffiliateCommissionEligibility;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;

class AffiliateDashboardController extends Controller
{
    public function index(AffiliateDashboardRequest $request, AffiliateCommissionEligibility $eligibility, AffiliateCommissionCalculator $calculator): JsonResponse
    {
        $guest = $request->attributes->get('verified_guest');
        if (! $guest instanceof VerifiedGuest) {
            return response()->json(['success' => false, 'code' => 'invalid_session'], 401);
        }
        $account = AffiliateAccount::query()->find($guest->id);
        if (! $account || $account->status !== 'approved') {
            return response()->json(['success' => false, 'code' => 'affiliate_not_approved'], 403);
        }

        $filters = $request->validated();
        $page = $filters['page'] ?? 1;
        $requireStaysSync = (bool) config('services.stays.affiliate_sync_enabled');
        $query = DB::table('affiliate_conversions as conversion')
            ->leftJoin('direct_booking_orders as booking', 'booking.id', '=', 'conversion.direct_booking_order_id')
            ->leftJoin('partner_checkout_orders as partner', 'partner.id', '=', 'conversion.partner_checkout_order_id')
            ->leftJoin('affiliate_stays_syncs as sync', 'sync.direct_booking_order_id', '=', 'booking.id')
            ->where('conversion.affiliate_user_id', $guest->id);

        if (isset($filters['listingId'])) {
            $query->where(function ($listingQuery) use ($filters): void {
                $listingQuery->where('booking.listing_id', $filters['listingId'])
                    ->orWhere('conversion.listing_id', $filters['listingId']);
            });
        }

        if (isset($filters['from'])) {
            $query->whereDate(DB::raw('COALESCE(booking.check_in, partner.check_in)'), '>=', $filters['from']);
        }

        if (isset($filters['to'])) {
            $query->whereDate(DB::raw('COALESCE(booking.check_in, partner.check_in)'), '<=', $filters['to']);
        }

        if (($filters['commissionStatus'] ?? null) === 'review') {
            $query->where(function ($reviewQuery): void {
                $reviewQuery->where(function ($staysReview): void {
                    $staysReview->whereNull('conversion.partner_checkout_order_id')
                        ->whereIn('conversion.status', [AffiliateCommissionStatus::Approved->value, AffiliateCommissionStatus::Paid->value]);
                })->orWhere('partner.attention_reason', 'payment_refund_review');
            })
                ->where(function ($evidenceQuery) use ($requireStaysSync): void {
                    $evidenceQuery->where('booking.status', '!=', 'concluido')
                        ->orWhereNull('booking.status')
                        ->orWhereNull('booking.check_out')
                        ->orWhereDate('booking.check_out', '>=', now()->toDateString())
                        ->orWhere('booking.payment_status', '!=', 'approved')
                        ->orWhereNull('booking.payment_status')
                        ->orWhere('booking.reservation_status', '!=', 'booked')
                        ->orWhereNull('booking.reservation_status');
                    if ($requireStaysSync) {
                        $evidenceQuery->orWhereNull('sync.state')->orWhere('sync.state', '!=', 'matched')
                            ->orWhereNull('sync.reservation_status')->orWhere('sync.reservation_status', '!=', 'booked')
                            ->orWhereNull('sync.payment_state')->orWhere('sync.payment_state', '!=', 'verified')
                            ->orWhereNull('sync.checked_at')->orWhere('sync.checked_at', '<', now()->subMinutes(20))
                            ->orWhereNull('sync.order_updated_at')->orWhereColumn('sync.order_updated_at', '!=', 'booking.updated_at')
                            ->orWhereColumn('sync.checked_at', '<=', 'booking.updated_at');
                    }
                });
        } elseif (isset($filters['commissionStatus'])) {
            if ($filters['commissionStatus'] === AffiliateCommissionStatus::Cancelled->value) {
                $query->where(function ($statusQuery): void {
                    $statusQuery->where('conversion.status', AffiliateCommissionStatus::Cancelled->value)
                        ->orWhere('partner.status', 'payment_cancelled');
                });
            } elseif ($filters['commissionStatus'] === AffiliateCommissionStatus::Pending->value) {
                $query->where('conversion.status', $filters['commissionStatus'])
                    ->where(function ($pendingQuery): void {
                        $pendingQuery->whereNull('partner.id')->orWhere(function ($partnerPending): void {
                            $partnerPending->whereNotIn('partner.status', ['payment_rejected', 'payment_cancelled'])
                                ->where(function ($attentionQuery): void {
                                    $attentionQuery->whereNull('partner.attention_reason')->orWhere('partner.attention_reason', '!=', 'payment_refund_review');
                                });
                        });
                    });
            } else {
                $query->where('conversion.status', $filters['commissionStatus']);
            }
            if (in_array($filters['commissionStatus'], [AffiliateCommissionStatus::Approved->value, AffiliateCommissionStatus::Paid->value], true)) {
                $query->whereNull('conversion.partner_checkout_order_id')
                    ->where('booking.status', 'concluido')
                    ->whereNotNull('booking.check_out')
                    ->whereDate('booking.check_out', '<', now()->toDateString())
                    ->where('booking.payment_status', 'approved')
                    ->where('booking.reservation_status', 'booked');
                if ($requireStaysSync) {
                    $query->where('sync.state', 'matched')->where('sync.reservation_status', 'booked')->where('sync.payment_state', 'verified')
                        ->where('sync.checked_at', '>=', now()->subMinutes(20))->whereColumn('sync.order_updated_at', 'booking.updated_at')
                        ->whereColumn('sync.checked_at', '>', 'booking.updated_at');
                }
            }
        }

        $results = $query->orderByDesc('conversion.created_at')
            ->orderByDesc('conversion.id')
            ->simplePaginate(50, ['conversion.listing_id as attributed_listing_id', 'conversion.partner_checkout_order_id',
                'partner.supplier_property_id', 'partner.status as partner_status', 'booking.listing_id', 'booking.check_in as stays_check_in',
                'partner.check_in as partner_check_in', 'booking.check_out as stays_check_out', 'partner.check_out as partner_check_out',
                'booking.status as stays_booking_status',
                'partner.status as partner_payment_status',
                'partner.attention_reason as partner_attention_reason',
                DB::raw("CASE WHEN partner.payment_id IS NOT NULL AND partner.status IN ('payment_verified', 'awaiting_seller_payment', 'supplier_payment_recorded') THEN 1 ELSE 0 END as partner_payment_verified"),
                'booking.reservation_status', 'booking.payment_status', 'booking.currency', 'booking.quote_total',
                'partner.currency as partner_currency', 'partner.base_cents as partner_base_cents', 'partner.payment_cents as partner_payment_cents',
                'conversion.commission_base_cents',
                'conversion.commission_basis_points',
                'conversion.status as commission_status', 'conversion.approved_amount_cents', 'conversion.created_at',
                'sync.state as stays_sync_state', 'sync.payment_state as stays_payment_state', 'sync.reservation_status as stays_reservation_status', 'sync.checked_at as stays_checked_at',
                'sync.order_updated_at as stays_order_updated_at', 'booking.updated_at as booking_updated_at'], 'page', $page);
        $conversions = $results->getCollection()->map(function (object $row) use ($eligibility, $requireStaysSync, $calculator): array {
            $isPartnerSale = $row->partner_checkout_order_id !== null;
            $row->listing_id = $isPartnerSale ? $row->supplier_property_id : $row->listing_id;
            $row->check_in = $isPartnerSale ? $row->partner_check_in : $row->stays_check_in;
            $row->check_out = $isPartnerSale ? $row->partner_check_out : $row->stays_check_out;
            $row->booking_status = $isPartnerSale ? $row->partner_status : $row->stays_booking_status;
            $row->currency = $isPartnerSale ? $row->partner_currency : $row->currency;
            $row->quote_total = $isPartnerSale ? number_format(((int) $row->commission_base_cents) / 100, 2, '.', '') : $row->quote_total;
            $partnerPaymentVerified = $isPartnerSale && (bool) $row->partner_payment_verified;
            $bookingEvidence = (object) [
                'status' => $row->booking_status,
                'reservation_status' => $row->reservation_status,
                'check_in' => $row->check_in,
                'check_out' => $row->check_out,
                'payment_status' => $row->payment_status,
                'currency' => $row->currency,
                'quote_total' => $row->quote_total,
            ];
            $freshSync = ! $isPartnerSale && $row->stays_sync_state === 'matched' && is_string($row->stays_checked_at)
                && CarbonImmutable::parse($row->stays_checked_at)->greaterThanOrEqualTo(now()->subMinutes(20))
                && is_string($row->stays_order_updated_at) && is_string($row->booking_updated_at)
                && CarbonImmutable::parse($row->stays_order_updated_at)->equalTo(CarbonImmutable::parse($row->booking_updated_at))
                && CarbonImmutable::parse($row->stays_checked_at)->greaterThan(CarbonImmutable::parse($row->booking_updated_at));
            $needsReview = ! $isPartnerSale && in_array($row->commission_status, [AffiliateCommissionStatus::Approved->value, AffiliateCommissionStatus::Paid->value], true)
                && (! $eligibility->evaluate($bookingEvidence)['eligible']
                    || ($requireStaysSync && (! $freshSync || $row->stays_reservation_status !== 'booked' || $row->stays_payment_state !== 'verified')));

            return [
                'listing_id' => $row->listing_id,
                'supplier' => $isPartnerSale ? 'imobsys' : 'stays',
                'supplier_property_id' => $isPartnerSale ? $row->supplier_property_id : null,
                'partner_payment_status' => $isPartnerSale ? $row->partner_payment_status : null,
                'partner_payment_verified' => $isPartnerSale ? $partnerPaymentVerified : null,
                'base_amount_cents' => $isPartnerSale ? (int) $row->partner_base_cents : null,
                'charged_amount_cents' => $isPartnerSale ? (int) $row->partner_payment_cents : null,
                'estimated_commission_cents' => $isPartnerSale && $row->commission_base_cents !== null
                    && $row->commission_basis_points !== null && $row->partner_attention_reason !== 'payment_refund_review'
                    && ! in_array($row->partner_status, ['payment_rejected', 'payment_cancelled'], true) ? $calculator->calculateCents(
                        number_format(((int) ($row->commission_base_cents ?? $row->partner_payment_cents)) / 100, 2, '.', ''),
                        (string) $row->partner_currency,
                        $row->commission_basis_points === null ? null : (int) $row->commission_basis_points,
                    ) : null,
                'check_in' => $row->check_in,
                'check_out' => $row->check_out,
                'booking_status' => $row->booking_status,
                'stays_status' => ! $isPartnerSale && $requireStaysSync && $freshSync ? $row->stays_reservation_status : null,
                'stays_sync_state' => $isPartnerSale ? null : (! $requireStaysSync ? 'disabled' : ($freshSync ? 'current' : 'review')),
                'commission_status' => $needsReview ? 'review' : ($isPartnerSale && $row->partner_status === 'payment_cancelled'
                        ? 'cancelled' : ($isPartnerSale && $row->partner_status === 'payment_rejected' ? 'rejected'
                            : ($isPartnerSale && $row->partner_attention_reason === 'payment_refund_review' ? 'review' : $row->commission_status))),
                'approved_amount_cents' => $isPartnerSale || $needsReview ? null : $row->approved_amount_cents,
                'created_at' => $row->created_at,
            ];
        });
        $clicks = DB::table('affiliate_clicks as click')
            ->join('affiliate_short_links as link', 'link.id', '=', 'click.affiliate_short_link_id')
            ->where('link.affiliate_user_id', $guest->id)
            ->count();

        $reportingTimezone = 'America/Sao_Paulo';
        $clickFrom = isset($filters['clickFrom'])
            ? CarbonImmutable::parse($filters['clickFrom'], $reportingTimezone)->startOfDay()->utc()
            : null;
        $clickTo = isset($filters['clickTo'])
            ? CarbonImmutable::parse($filters['clickTo'], $reportingTimezone)->endOfDay()->utc()
            : null;
        $clickQuery = DB::table('affiliate_clicks as click')
            ->join('affiliate_short_links as link', 'link.id', '=', 'click.affiliate_short_link_id')
            ->where('link.affiliate_user_id', $guest->id);
        if ($clickFrom !== null) {
            $clickQuery->where('click.clicked_at', '>=', $clickFrom);
        }
        if ($clickTo !== null) {
            $clickQuery->where('click.clicked_at', '<=', $clickTo);
        }

        $localClickDateExpression = match (DB::connection()->getDriverName()) {
            'pgsql' => "DATE(click.clicked_at AT TIME ZONE '{$reportingTimezone}')",
            'mysql', 'mariadb' => 'DATE(DATE_SUB(click.clicked_at, INTERVAL 3 HOUR))',
            default => "DATE(click.clicked_at, '-3 hours')",
        };
        $clicksInRange = (clone $clickQuery)->count();
        $clicksByDay = $clickQuery
            ->selectRaw("{$localClickDateExpression} as click_date, COUNT(*) as clicks")
            ->groupByRaw($localClickDateExpression)
            ->orderBy('click_date')
            ->get()
            ->map(fn (object $row): array => [
                'date' => (string) $row->click_date,
                'clicks' => (int) $row->clicks,
            ])
            ->values();

        $periodConversionsQuery = DB::table('affiliate_conversions')
            ->where('affiliate_user_id', $guest->id);
        if ($clickFrom !== null) {
            $periodConversionsQuery->where('created_at', '>=', $clickFrom);
        }
        if ($clickTo !== null) {
            $periodConversionsQuery->where('created_at', '<=', $clickTo);
        }
        $periodConversions = $periodConversionsQuery->count();

        $approvedCommissionQuery = DB::table('affiliate_conversions as conversion')
            ->join('direct_booking_orders as booking', 'booking.id', '=', 'conversion.direct_booking_order_id')
            ->leftJoin('affiliate_stays_syncs as sync', 'sync.direct_booking_order_id', '=', 'booking.id')
            ->where('conversion.affiliate_user_id', $guest->id)
            ->whereIn('conversion.status', [AffiliateCommissionStatus::Approved->value, AffiliateCommissionStatus::Paid->value])
            ->where('booking.status', 'concluido')
            ->whereNotNull('booking.check_out')
            ->whereDate('booking.check_out', '<', now($reportingTimezone)->toDateString())
            ->where('booking.payment_status', 'approved')
            ->where('booking.reservation_status', 'booked');
        if ($requireStaysSync) {
            $approvedCommissionQuery->where('sync.state', 'matched')->where('sync.reservation_status', 'booked')->where('sync.payment_state', 'verified')
                ->where('sync.checked_at', '>=', now()->subMinutes(20))->whereColumn('sync.order_updated_at', 'booking.updated_at')
                ->whereColumn('sync.checked_at', '>', 'booking.updated_at');
        }
        $approvedCommissionCents = $approvedCommissionQuery->sum('conversion.approved_amount_cents');

        return response()->json([
            'success' => true,
            'clicks' => $clicks,
            'clicksInRange' => $clicksInRange,
            'clicksByDay' => $clicksByDay,
            'periodConversions' => $periodConversions,
            'approvedCommissionCents' => (int) $approvedCommissionCents,
            'conversions' => $conversions,
            'hasMore' => $results->hasMorePages(),
        ])
            ->header('Cache-Control', 'private, no-store');
    }
}
