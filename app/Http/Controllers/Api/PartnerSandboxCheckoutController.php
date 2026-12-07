<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\CompletePartnerCheckout;
use App\Models\PartnerCheckoutOrder;
use App\Services\AffiliateAttributionService;
use App\Services\PartnerCheckoutAvailability;
use App\Services\PartnerCheckoutOrderFactory;
use App\Services\PartnerPaymentStartService;
use App\Services\PartnerPreReservationService;
use App\Services\Payments\CieloDirectConfiguration;
use App\Services\Payments\CieloSilentOrderPostClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class PartnerSandboxCheckoutController extends Controller
{
    public function availability(Request $request, PartnerCheckoutAvailability $availability, CieloDirectConfiguration $configuration): JsonResponse
    {
        $enabled = $this->available($request, $availability);
        $methods = $enabled ? array_values(array_filter(['pix', 'card'], fn (string $method): bool => $availability->canUsePaymentMethod($method))) : [];

        return response()->json([
            'success' => true,
            'enabled' => $enabled && $methods !== [],
            'methods' => $methods,
            'environment' => $enabled ? $configuration->environment() : null,
        ])->header('Cache-Control', 'no-store, private');
    }

    private function available(Request $request, PartnerCheckoutAvailability $availability): bool
    {
        return $availability->enabledForRequest($request->path());
    }

    public function store(Request $request, PartnerCheckoutOrderFactory $factory, PartnerPreReservationService $preReservations): JsonResponse
    {
        abort_unless($this->available($request, app(PartnerCheckoutAvailability::class)), 404);
        $input = $request->validate(['propertyId' => ['required', 'string', 'max:100'], 'from' => ['required', 'date_format:Y-m-d'], 'to' => ['required', 'date_format:Y-m-d', 'after:from'], 'guests' => ['required', 'integer', 'min:1', 'max:10'], 'method' => ['required', 'in:pix,card'], 'installments' => ['nullable', 'integer', 'min:1', 'max:6'], 'acceptedBaseCents' => ['required', 'integer', 'min:1'], 'customer.fullName' => ['required', 'string', 'max:150'], 'customer.email' => ['required', 'email:rfc', 'max:254'], 'customer.cpf' => ['required', 'digits:11'], 'customer.phone' => ['required', 'digits_between:10,13']]);
        if (! app(PartnerCheckoutAvailability::class)->canUsePaymentMethod($input['method'])) {
            return response()->json(['success' => false, 'message' => 'Este meio de pagamento está indisponível.'], 503);
        }
        try {
            $attributionId = $request->cookie(AffiliateAttributionService::COOKIE_NAME);
            $order = $factory->create($input, (string) $request->header('Idempotency-Key'), is_string($attributionId) ? $attributionId : null);
            if ($order->status === 'quoted' && app(PartnerCheckoutAvailability::class)->customerEnabled()) {
                $preReservations->create($order->id);
                $order->refresh();
            }
        } catch (Throwable) {
            return response()->json(['success' => false, 'message' => 'Não foi possível confirmar a cotação.'], 409);
        }

        return response()->json(['success' => true, 'reference' => $order->public_reference, 'baseCents' => (int) $order->base_cents, 'paymentCents' => (int) $order->payment_cents, 'status' => $order->status], 201)->header('Cache-Control', 'no-store, private');
    }

    public function payment(Request $request, string $reference, PartnerPaymentStartService $payments): JsonResponse
    {
        abort_unless($this->available($request, app(PartnerCheckoutAvailability::class)), 404);
        abort_unless((bool) preg_match('/\A[A-Za-z0-9]{40}\z/D', $reference), 404);
        $input = $request->validate(['paymentToken' => ['nullable', 'string', 'max:36']]);
        $order = PartnerCheckoutOrder::query()->where('public_reference', $reference)->firstOrFail();
        try {
            $result = $payments->start($order->id, $input['paymentToken'] ?? null);
        } catch (Throwable) {
            return response()->json(['success' => false, 'message' => 'Pagamento precisa de conferência.'], 409);
        }

        return response()->json(['success' => true, 'status' => 'payment_pending', 'pix' => $order->payment_method === 'pix' && $order->hasCurrentPixWindow() ? data_get($result, 'Payment.QrCodeString') : null])->header('Cache-Control', 'no-store');
    }

    public function cardToken(Request $request, string $reference, CieloSilentOrderPostClient $sop, PartnerCheckoutAvailability $availability, CieloDirectConfiguration $configuration): JsonResponse
    {
        abort_unless($this->available($request, $availability), 404);
        abort_unless((bool) preg_match('/\A[A-Za-z0-9]{40}\z/D', $reference), 404);
        $order = PartnerCheckoutOrder::query()->where('public_reference', $reference)->firstOrFail();
        $expectedStatus = app(PartnerCheckoutAvailability::class)->customerEnabled() ? 'awaiting_payment' : 'quoted';
        if ($order->status !== $expectedStatus || $order->payment_method !== 'card') {
            return response()->json(['success' => false], 409)->header('Cache-Control', 'no-store, private');
        }
        try {
            return response()->json(['success' => true, 'environment' => $configuration->environment(), 'accessToken' => $sop->createBrowserAccessToken($availability->customerEnabled())])
                ->header('Cache-Control', 'no-store, private');
        } catch (Throwable) {
            return response()->json(['success' => false], 503)->header('Cache-Control', 'no-store, private');
        }
    }

    public function show(Request $request, string $reference): JsonResponse
    {
        abort_unless($this->available($request, app(PartnerCheckoutAvailability::class)), 404);
        abort_unless((bool) preg_match('/\A[A-Za-z0-9]{40}\z/D', $reference), 404);
        $order = PartnerCheckoutOrder::query()->where('public_reference', $reference)->firstOrFail();

        return response()->json(['success' => true, 'status' => $order->status, 'propertyId' => $order->supplier_property_id, 'from' => $order->check_in->format('Y-m-d'), 'to' => $order->check_out->format('Y-m-d'), 'guests' => (int) $order->guests, 'baseCents' => (int) $order->base_cents, 'paymentCents' => (int) $order->payment_cents, 'method' => $order->payment_method, 'installments' => $order->installments, 'pix' => $order->status === 'payment_pending' && $order->payment_method === 'pix' && $order->hasCurrentPixWindow() ? $order->payment_qr_code : null])->header('Cache-Control', 'no-store');
    }

    public function reconcile(Request $request, string $reference): JsonResponse
    {
        abort_unless($this->available($request, app(PartnerCheckoutAvailability::class)), 404);
        abort_unless((bool) preg_match('/\A[A-Za-z0-9]{40}\z/D', $reference), 404);
        $order = PartnerCheckoutOrder::query()->where('public_reference', $reference)->firstOrFail();
        if (in_array($order->status, ['payment_pending', 'payment_verified'], true) || ($order->status === 'attention_required' && $order->attention_reason === 'payment_outcome_unknown')) {
            CompletePartnerCheckout::dispatch($order->id)->afterCommit();
        }

        return response()->json(['success' => true, 'status' => $order->status], 202)->header('Cache-Control', 'no-store');
    }
}
