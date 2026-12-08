<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\AdminBrowseRequest;
use App\Models\DirectBookingOrder;
use App\Models\DirectBookingPaymentAttempt;
use App\Services\Payments\MercadoPagoAccountReport;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminTransactionsController extends Controller
{
    private const CAMPAIGN = 'booking.marketing_attribution->lastTouch->values->utm_campaign';

    private const MEDIUM = 'booking.marketing_attribution->lastTouch->values->utm_medium';

    public function index(AdminBrowseRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = DB::table('direct_booking_payment_attempts as attempt')
            ->join('direct_booking_orders as booking', 'booking.id', '=', 'attempt.direct_booking_order_id');

        if (isset($filters['from'], $filters['to'])) {
            $query->where('attempt.created_at', '>=', Carbon::parse($filters['from'], 'America/Sao_Paulo')->utc())
                ->where('attempt.created_at', '<', Carbon::parse($filters['to'], 'America/Sao_Paulo')->addDay()->utc());
        }
        if (isset($filters['provider'])) {
            $prefix = $filters['provider'];
            $query->where(fn (Builder $match) => $match->where('attempt.gateway_provider', $prefix)->orWhereLike('attempt.gateway_provider', $prefix.'_%'));
        }
        if (isset($filters['status'])) {
            $query->where('attempt.status', $filters['status']);
        }
        if (($search = trim($filters['q'] ?? '')) !== '') {
            $match = '%'.$search.'%';
            $query->where(fn (Builder $where) => $where
                ->whereLike('booking.stays_reservation_id', $match)
                ->orWhereLike('booking.public_reference', $match)
                ->orWhereLike('attempt.gateway_payment_id', $match)
                ->orWhereLike('attempt.gateway_order_id', $match)
                ->orWhereLike(self::CAMPAIGN, $match));
        }
        match ($filters['source'] ?? null) {
            'campaign' => $query->whereNotNull(self::CAMPAIGN),
            'organic' => $query->whereNull(self::CAMPAIGN)->where(self::MEDIUM, 'organic'),
            'unknown' => $query->whereNull(self::CAMPAIGN)->where(fn (Builder $match) => $match->whereNull(self::MEDIUM)->orWhere(self::MEDIUM, '!=', 'organic')),
            default => null,
        };
        $page = $query->orderByDesc('attempt.created_at')->orderByDesc('attempt.id')->simplePaginate(30, [
            'attempt.id', 'attempt.gateway_provider', 'attempt.payment_method', 'attempt.status', 'attempt.amount', 'attempt.currency',
            'attempt.gateway_payment_id', 'attempt.gateway_order_id', 'attempt.created_at', 'attempt.paid_at',
            'booking.public_reference', 'booking.stays_reservation_id', 'booking.marketing_attribution',
        ], 'page', (int) ($filters['page'] ?? 1));

        return response()->json([
            'items' => $page->getCollection()->map(fn (object $record): array => $this->transactionSummary($record)),
            'hasMore' => $page->hasMorePages(),
        ]);
    }

    public function movements(AdminBrowseRequest $request, MercadoPagoAccountReport $report): JsonResponse
    {
        $result = $report->latest();
        $page = (int) ($request->validated('page') ?? 1);
        $movements = $result['movements'] ?? [];
        $items = array_slice($movements, ($page - 1) * 30, 30);
        $orders = array_values(array_filter(array_column($items, 'EXTERNAL_REFERENCE'), fn (string $id): bool => Str::isUuid($id)));
        $linked = DB::table('direct_booking_orders')->whereIn('id', $orders)
            ->whereIn('gateway_provider', ['mercadopago', 'mercadopago_qr_orders'])->pluck('stays_reservation_id', 'id');

        return response()->json([
            'state' => $result['state'], 'report' => $result['report'] ?? null,
            'items' => array_map(fn (array $row): array => [...$row, 'reservationId' => $linked[$row['EXTERNAL_REFERENCE'] ?? ''] ?? null], $items),
            'hasMore' => count($movements) > $page * 30,
        ]);
    }

    public function show(DirectBookingPaymentAttempt $attempt): JsonResponse
    {
        $order = $attempt->order;
        $record = (object) [
            ...$attempt->getAttributes(),
            'public_reference' => $order->public_reference,
            'stays_reservation_id' => $order->stays_reservation_id,
            'marketing_attribution' => $order->getRawOriginal('marketing_attribution'),
        ];
        $affiliate = DB::table('affiliate_conversions as conversion')
            ->join('affiliate_accounts as account', 'account.user_id', '=', 'conversion.affiliate_user_id')
            ->where('conversion.direct_booking_order_id', $order->id)
            ->first(['conversion.id', 'account.full_name', 'account.nickname']);

        // The Stays accounting action belongs to the order. Show its state only for the payment it includes.
        $accounting = null;
        if ($attempt->gateway_payment_id !== null && $attempt->gateway_payment_id === $order->gateway_payment_id) {
            $accounting = DB::table('direct_booking_stays_actions')->where('direct_booking_order_id', $order->id)
                ->where('action_type', 'register_payment')->value('status');
        }

        return response()->json(['item' => [
            ...$this->transactionSummary($record),
            'gatewayStatus' => $attempt->gateway_status,
            'gatewayStatusDetail' => $attempt->gateway_status_detail,
            'baseAmount' => $attempt->base_amount,
            'checkoutSurcharge' => $attempt->processing_fee_amount,
            'reservationStatus' => $order->reservation_status,
            'staysAccounting' => $accounting,
            'settlement' => 'unavailable',
            'affiliate' => $affiliate,
        ]]);
    }

    public function reservations(AdminBrowseRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = DirectBookingOrder::query()->whereNotNull('stays_reservation_id');
        if (($search = trim($filters['q'] ?? '')) !== '') {
            $match = '%'.$search.'%';
            $query->where(fn ($where) => $where->whereLike('stays_reservation_id', $match)->orWhereLike('public_reference', $match)->orWhereLike('listing_id', $match));
        }
        if (isset($filters['from'], $filters['to'])) {
            $query->where('check_in', '<=', $filters['to'])->where('check_out', '>', $filters['from']);
        }
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->simplePaginate(30, [
            'id', 'public_reference', 'stays_reservation_id', 'listing_id', 'reservation_status', 'check_in', 'check_out', 'status', 'origin',
        ], 'page', (int) ($filters['page'] ?? 1));

        return response()->json(['items' => $page->items(), 'hasMore' => $page->hasMorePages()]);
    }

    /** @return array<string, mixed> */
    private function transactionSummary(object $record): array
    {
        $metadata = is_string($record->marketing_attribution ?? null) ? json_decode($record->marketing_attribution, true) : null;
        $attributes = data_get($metadata, 'lastTouch.values', []);
        $campaign = $this->attributionText(data_get($attributes, 'utm_campaign'));
        $medium = $this->attributionText(data_get($attributes, 'utm_medium'));

        return [
            'id' => $record->id,
            'provider' => $record->gateway_provider,
            'method' => $record->payment_method,
            'status' => $record->status,
            'amount' => (string) $record->amount,
            'currency' => $record->currency,
            'gatewayPaymentId' => $record->gateway_payment_id,
            'gatewayOrderId' => $record->gateway_order_id,
            'orderReference' => $record->public_reference,
            'reservationId' => $record->stays_reservation_id,
            'createdAt' => $record->created_at,
            'paidAt' => $record->paid_at,
            'attribution' => [
                'kind' => $campaign !== null ? 'campaign' : ($medium === 'organic' ? 'organic' : 'unknown'),
                'campaign' => $campaign,
                'medium' => $medium,
                'source' => $this->attributionText(data_get($attributes, 'utm_source')),
            ],
        ];
    }

    private function attributionText(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? Str::limit(trim($value), 160, '') : null;
    }
}
