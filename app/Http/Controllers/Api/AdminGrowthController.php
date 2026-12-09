<?php

namespace App\Http\Controllers\Api;

use App\Enums\DirectBookingOrderStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\AdminBrowseRequest;
use App\Models\DirectBookingOrder;
use App\Services\HospedaAdminAccess;
use App\Services\StaysDiscoveryCatalog;
use App\Services\StaysExternalApiClient;
use App\Services\StaysPublicContentMapper;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

class AdminGrowthController extends Controller
{
    private const EVENTS = ['visit', 'view_item', 'reserve_click', 'checkout_loaded'];

    private const REVIEW_SOURCE = ['airbnb' => 'Airbnb', 'bookingcom' => 'Booking.com', 'expedia' => 'Expedia', 'internal' => 'Stays'];

    public function recordMetric(Request $request): Response
    {
        $data = $request->validate([
            'id' => ['required', 'uuid'],
            'event' => ['required', Rule::in(self::EVENTS)],
            'visitor' => ['required', 'uuid'],
            'session' => ['required', 'uuid'],
            'listingId' => ['required_unless:event,visit', 'prohibited_if:event,visit', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/'],
        ]);
        $key = (string) config('app.key');
        DB::table('hospeda_site_events')->insertOrIgnore([
            'id' => $data['id'],
            'event' => $data['event'],
            'visitor' => hash_hmac('sha256', 'visitor:'.$data['visitor'], $key),
            'session' => hash_hmac('sha256', 'session:'.$data['session'], $key),
            'listing_id' => $data['listingId'] ?? null,
            'recorded_at' => now(),
        ]);

        return response()->noContent()->header('Cache-Control', 'no-store');
    }

    public function metrics(AdminBrowseRequest $request, StaysDiscoveryCatalog $catalog): JsonResponse
    {
        $days = (int) ($request->validated('days') ?? 7);
        $from = now('America/Sao_Paulo')->startOfDay()->subDays($days - 1);
        $range = DB::table('hospeda_site_events')->where('recorded_at', '>=', $from->copy()->utc());
        $totals = (clone $range)->select('event')
            ->selectRaw('COUNT(DISTINCT visitor) AS visitors, COUNT(DISTINCT session) AS sessions')
            ->groupBy('event')->get()->keyBy('event');
        $rank = (clone $range)->where('event', 'view_item')->whereNotNull('listing_id')
            ->select('listing_id')->selectRaw('COUNT(*) AS views')
            ->groupBy('listing_id')->orderByDesc('views')->orderBy('listing_id')->limit(10)->get();
        $snapshot = $catalog->snapshot();
        $labels = [];
        foreach ($snapshot['listings'] ?? [] as $item) {
            $labels[$item['id']] = $item['name'];
            if (($item['objectId'] ?? '') !== '') {
                $labels[$item['objectId']] = $item['name'];
            }
        }

        return response()->json([
            'available' => $totals->isNotEmpty(),
            'from' => $from->toDateString(),
            'through' => now('America/Sao_Paulo')->toDateString(),
            'sessions' => (int) ($totals->get('visit')->sessions ?? 0),
            'metrics' => collect(self::EVENTS)->mapWithKeys(fn (string $event): array => [$event => (int) ($totals->get($event)->visitors ?? 0)]),
            'ranking' => $rank->map(fn (object $item): array => ['id' => $item->listing_id, 'name' => $labels[$item->listing_id] ?? null, 'views' => (int) $item->views]),
        ]);
    }

    public function reviews(AdminBrowseRequest $request): JsonResponse
    {
        $filters = $request->validated();
        $query = DB::table('hospeda_stay_reviews as review')->join('direct_booking_orders as booking', 'booking.id', '=', 'review.direct_booking_order_id');
        if (isset($filters['listing'])) {
            $query->where('review.listing_id', $filters['listing']);
        }
        if (isset($filters['status'])) {
            $query->where('review.status', $filters['status']);
        }
        if (($queryText = trim($filters['q'] ?? '')) !== '') {
            $query->where(fn ($scope) => $scope->whereLike('review.listing_id', '%'.$queryText.'%')->orWhereLike('booking.stays_reservation_id', '%'.$queryText.'%'));
        }
        $page = $query->orderByDesc('review.id')->simplePaginate(30, [
            'review.id', 'review.listing_id', 'review.rating', 'review.body', 'review.status', 'review.created_at', 'booking.stays_reservation_id',
        ], 'page', (int) ($filters['page'] ?? 1));

        return response()->json(['items' => $page->items(), 'hasMore' => $page->hasMorePages()]);
    }

    public function importedReviews(AdminBrowseRequest $request, StaysExternalApiClient $stays, StaysPublicContentMapper $mapper): JsonResponse
    {
        $page = (int) ($request->validated('page') ?? 1);
        $key = 'hospeda-admin-stays-reviews:'.hash('sha256', config('services.stays.base_url').':'.config('services.stays.client_id').':'.$page);
        $result = cache()->remember($key, 120, fn () => $stays->get('/reviews/guest', [
            'from' => now()->subDays(90)->toDateString(), 'to' => now()->toDateString(), 'limit' => 20, 'page' => $page - 1,
        ], timeout: 8));
        $reviews = $result['reviewList'] ?? null;
        abort_unless(is_array($reviews) && array_is_list($reviews), 503, 'A consulta de avaliações da Stays não está disponível.');
        $items = [];
        foreach ($reviews as $raw) {
            if (! is_array($raw) || ! is_string($raw['source'] ?? null) || ! isset(self::REVIEW_SOURCE[$raw['source']])) {
                continue;
            }
            $items[] = [
                'id' => $mapper->identifier($raw['_id'] ?? null),
                'listing_id' => $mapper->identifier($raw['apartment']['id'] ?? $raw['apartment']['_id'] ?? null),
                'source' => self::REVIEW_SOURCE[$raw['source']],
                'status' => $raw['status'] ?? null,
                'rating' => $raw['rating'] ?? $raw['overallRating'] ?? null,
                'body' => $mapper->text($raw['publicReview'] ?? $raw['reviewText'] ?? $raw['headlineComment'] ?? ''),
                'created_at' => $raw['day'] ?? null,
            ];
        }

        return response()->json(['items' => $items, 'hasMore' => count($reviews) === 20]);
    }

    public function moderate(Request $request, int $review, HospedaAdminAccess $access): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:published,hidden']]);

        return DB::transaction(function () use ($request, $review, $data, $access): JsonResponse {
            $row = DB::table('hospeda_stay_reviews')->where('id', $review)->lockForUpdate()->first();
            abort_if($row === null, 404);
            if ($row->status !== $data['status']) {
                DB::table('hospeda_stay_reviews')->where('id', $review)->update([
                    'status' => $data['status'],
                    'published_at' => $data['status'] === 'published' ? now() : null,
                    'updated_at' => now(),
                ]);
                $access->record($request->user(), 'avaliacao_'.$data['status'], (string) $review);
            }

            return response()->json(['success' => true]);
        });
    }

    public function submitReview(Request $request, string $publicReference): JsonResponse
    {
        $data = $request->validate(['rating' => ['required', 'integer', 'between:1,5'], 'body' => ['required', 'string', 'max:2000']]);
        $order = DirectBookingOrder::query()->where('public_reference', $publicReference)
            ->where('guest_email', mb_strtolower(trim($request->user()->email)))->firstOrFail();
        $reservation = $order->stays_reservation_id;
        abort_unless(is_string($reservation) && $reservation !== '' && $order->check_out !== null
            && $order->check_out->toDateString() < now('America/Sao_Paulo')->toDateString()
            && in_array($order->status, [DirectBookingOrderStatus::Confirmado, DirectBookingOrderStatus::Concluido], true)
            && $order->reservation_status === 'booked' && $order->payment_status === 'approved', 409, 'A avaliação fica disponível após o término da estadia confirmada.');
        $inserted = DB::table('hospeda_stay_reviews')->insertOrIgnore([
            'user_id' => $request->user()->getKey(),
            'direct_booking_order_id' => $order->id,
            'reservation_id' => $reservation,
            'listing_id' => $order->stays_listing_id ?: $order->listing_id,
            'rating' => $data['rating'],
            'body' => $data['body'],
            'status' => 'pending',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        abort_if($inserted === 0, 409, 'Já existe uma avaliação para esta reserva.');

        return response()->json(['success' => true], 201);
    }

    public function publicReviews(string $identifier, StaysDiscoveryCatalog $catalog): JsonResponse
    {
        $listing = $catalog->listing($identifier);
        $ids = array_values(array_unique(array_filter([$identifier, $listing['id'] ?? null, $listing['objectId'] ?? null])));
        $query = DB::table('hospeda_stay_reviews')->whereIn('listing_id', $ids)->where('status', 'published');
        $average = (clone $query)->avg('rating');
        $count = (clone $query)->count();
        $items = $query->orderByDesc('published_at')->orderByDesc('id')->limit(20)->get(['id', 'rating', 'body', 'published_at']);

        return response()->json(['items' => $items, 'count' => $count, 'average' => $average === null ? null : round((float) $average, 2)]);
    }
}
