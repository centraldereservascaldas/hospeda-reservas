<?php

namespace App\Services\Payments;

use App\Enums\DirectBookingOrderStatus;
use App\Http\Requests\StoreCheckoutPaymentRequest;
use App\Jobs\ReconcileCieloPaymentWebhook;
use App\Jobs\ReconcileMercadoPagoPayment;
use App\Jobs\ReconcileMercadoPagoQrOrder;
use App\Models\DirectBookingOrder;
use App\Models\DirectBookingPaymentAttempt;
use App\Models\DirectBookingPaymentWebhook;
use App\Services\BrazilianTaxId;
use App\Services\DirectStaysReservationService;
use App\Services\ExistingReservationLedgerAudit;
use App\Services\ExistingReservationPaymentChannels;
use App\Services\ExistingReservationPaymentCycleRegistry;
use App\Services\ExistingReservationPaymentLock;
use App\Services\MoneyAmount;
use App\Services\ReservationCoordinationMode;
use App\Services\ReservationReleaseGuard;
use App\Services\StaysReservationIdentity;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class DirectCheckoutPaymentService
{
    public function __construct(
        private readonly MercadoPagoClient $mercadoPago,
        private readonly CieloClient $cielo,
        private readonly DirectStaysReservationService $reservations,
        private readonly CieloCheckoutPaymentService $cieloPayments,
        private readonly CieloSilentOrderPostClient $cieloSop,
        private readonly CieloDirectConfiguration $cieloConfiguration,
        private readonly MercadoPagoQrOrdersClient $mercadoPagoQrOrders,
    ) {}

    /** @return list<string> */
    public function availableMethods(?DirectBookingOrder $order = null, ?string $providerOverride = null): array
    {
        if ($order?->origin === 'stays_existing' && ! config('direct-booking.existing_reservation_checkout_enabled', false)) {
            return [];
        }
        if (! config('direct-booking.enabled', false)
            || ! config('direct-booking.payments_enabled', false)
            || ! config('direct-booking.confirmation_enabled', false)
            || ! $this->livePaymentsAreAuthorized()
            || DirectBookingOrder::resumeTokenTtlDays() === null
            || ((bool) config('direct-booking.send_confirmation_email', false) && ! $this->hasExternalMailTransport())) {
            return [];
        }

        $paymentProvider = $providerOverride ?? $order?->gateway_provider ?? (string) config('direct-booking.payment_provider', 'mercadopago');
        if (! in_array($paymentProvider, ['mercadopago', 'mercadopago_qr_orders', 'cielo_sandbox', 'cielo', 'cielo_checkout'], true)) {
            return [];
        }
        if (CieloDirectConfiguration::isProvider($paymentProvider)) {
            if ($paymentProvider !== $this->cieloConfiguration->provider()
                || ! $this->cieloPayments->isAvailable()
                || ($order !== null && (! is_string($order->gateway_merchant_id)
                    || ! hash_equals($order->gateway_merchant_id, (string) $this->cieloConfiguration->value('merchant_id'))))) {
                return [];
            }

            $methods = $this->cieloPayments->availableMethods();

            if ($providerOverride === null && $order?->origin !== 'stays_existing' && config('services.mercadopago_site_pix.enabled')) {
                $methods = array_values(array_filter($methods, fn (string $method): bool => $method !== 'pix'));
                if (in_array('pix', $this->availableMethods(null, 'mercadopago_qr_orders'), true)) {
                    $methods[] = 'pix';
                }
            }

            return $order?->origin === 'stays_existing'
                ? app(ExistingReservationPaymentChannels::class)->availableMethods($methods, $paymentProvider)
                : $methods;
        }
        if ($paymentProvider === 'cielo_checkout') {
            $merchantId = config('services.cielo.checkout_merchant_id');
            if (! $this->hasCieloHostedConfiguration()
                || ($order !== null && (! is_string($merchantId)
                    || ! is_string($order->gateway_merchant_id)
                    || ! hash_equals($merchantId, $order->gateway_merchant_id)))) {
                return [];
            }

            return ['card'];
        }
        if ($paymentProvider === 'mercadopago_qr_orders') {
            $userId = config('services.mercadopago_site_pix.user_id');
            $appId = config('services.mercadopago_site_pix.application_id');
            $accessToken = config('services.mercadopago_site_pix.access_token');
            $webhookSecret = config('services.mercadopago_site_pix.webhook_secret');
            $posExternalId = config('services.mercadopago_site_pix.pos_external_id');
            $queue = (string) config('services.mercadopago_site_pix.webhook_queue_connection', 'database');
            $holdMinutes = filter_var(config('direct-booking.reservation_hold_minutes'), FILTER_VALIDATE_INT);
            $minimumPixMinutes = (int) config('direct-booking.pix_minimum_remaining_minutes', 30);
            $safetyMarginMinutes = (int) config('direct-booking.payment_safety_margin_minutes', 5);
            if (! config('services.mercadopago_site_pix.enabled')
                || ! is_string($userId) || trim($userId) === ''
                || ! is_string($appId) || trim($appId) === ''
                || ! is_string($accessToken) || trim($accessToken) === ''
                || ! is_string($webhookSecret) || trim($webhookSecret) === ''
                || ! is_string($posExternalId) || trim($posExternalId) === ''
                || $queue === 'sync' || ! config("queue.connections.{$queue}")
                || ! is_string(config('direct-booking.stays_payment_type'))
                || ! in_array(config('direct-booking.stays_payment_type'), ['credit', 'debit'], true)
                || ! is_string(config('direct-booking.stays_mercadopago_pix_provider_id'))
                || trim((string) config('direct-booking.stays_mercadopago_pix_provider_id')) === ''
                || ! is_string(config('services.stays.client_id')) || trim((string) config('services.stays.client_id')) === ''
                || ! is_string(config('services.stays.client_secret')) || trim((string) config('services.stays.client_secret')) === ''
                || $holdMinutes === false || $holdMinutes > 1440 || $holdMinutes <= $minimumPixMinutes + $safetyMarginMinutes
                || ($order !== null && $providerOverride === null && (! is_string($order->gateway_merchant_id) || ! hash_equals($order->gateway_merchant_id, $userId)))) {
                return [];
            }

            return ['pix'];
        }
        if ($paymentProvider !== 'mercadopago') {
            return [];
        }

        $staysPaymentType = config('direct-booking.stays_payment_type');
        $staysPaymentProviderId = config('direct-booking.stays_payment_provider_id');
        $staysClientId = config('services.stays.client_id');
        $staysClientSecret = config('services.stays.client_secret');
        $mercadoPagoAccessToken = config('services.mercadopago.access_token');
        $mercadoPagoWebhookSecret = config('services.mercadopago.webhook_secret');
        $webhookQueueConnection = (string) config('services.mercadopago.webhook_queue_connection', 'database');
        $notificationQueueConnection = (string) config('direct-booking.notification_queue_connection', 'database');
        $holdMinutes = filter_var(config('direct-booking.reservation_hold_minutes'), FILTER_VALIDATE_INT);
        $minimumPixMinutes = (int) config('direct-booking.pix_minimum_remaining_minutes', 30);
        $safetyMarginMinutes = (int) config('direct-booking.payment_safety_margin_minutes', 5);

        if (! in_array($staysPaymentType, ['credit', 'debit'], true)
            || ! is_string($staysPaymentProviderId)
            || trim($staysPaymentProviderId) === ''
            || ! is_string($staysClientId)
            || trim($staysClientId) === ''
            || ! is_string($staysClientSecret)
            || trim($staysClientSecret) === ''
            || ! is_string($mercadoPagoAccessToken)
            || trim($mercadoPagoAccessToken) === ''
            || ! is_string($mercadoPagoWebhookSecret)
            || trim($mercadoPagoWebhookSecret) === ''
            || $webhookQueueConnection === 'sync'
            || ! config("queue.connections.{$webhookQueueConnection}")
            || $notificationQueueConnection === 'sync'
            || ! config("queue.connections.{$notificationQueueConnection}")
            || $holdMinutes === false
            || $holdMinutes > 1440
            || $holdMinutes <= $minimumPixMinutes + $safetyMarginMinutes) {
            return [];
        }

        $methods = ['pix'];
        $mercadoPagoPublicKey = config('services.mercadopago.public_key');
        if (is_string($mercadoPagoPublicKey) && trim($mercadoPagoPublicKey) !== '') {
            $methods[] = 'card';
        }

        return $methods;
    }

    /** @param array<string, scalar|null> $context */
    private function logCheckoutPaymentEvent(string $level, string $event, array $context): void
    {
        $safeContext = array_filter([
            'event' => $event,
            'correlation_id' => $context['attempt_id'] ?? $context['order_id'] ?? null,
            'order_id' => $context['order_id'] ?? null,
            'attempt_id' => $context['attempt_id'] ?? null,
            'payment_method' => $context['payment_method'] ?? null,
            'gateway' => $context['gateway'] ?? null,
            'reason' => $context['reason'] ?? null,
            'result_code' => $context['result_code'] ?? null,
            'http_status' => $context['http_status'] ?? null,
            'gateway_http_status' => $context['gateway_http_status'] ?? null,
            'payment_status' => $context['payment_status'] ?? null,
            'exception_class' => $context['exception_class'] ?? null,
            'phase' => $context['phase'] ?? null,
        ], static fn (mixed $value): bool => $value !== null);

        Log::log($level, $event, $safeContext);
    }

    /** Resolve before any payment lock: Stays is an external HTTP dependency. */
    private function reservationPaymentIdentity(DirectBookingOrder $order, bool $required): ?array
    {
        if (! $required || ! is_string($order->stays_reservation_id)) {
            return null;
        }

        return app(StaysReservationIdentity::class)->resolve($order->stays_reservation_id);
    }

    /** Called under the reservation lock when identity has been resolved. */
    private function hasBlockingAttempt(DirectBookingOrder $order, ?array $identity, bool $verifyApprovedWithCycle = false): bool
    {
        $statuses = ['processing', 'pending', 'in_process', 'approved', 'unknown', 'attention_required'];
        if ($verifyApprovedWithCycle) {
            $statuses = array_values(array_diff($statuses, ['approved']));
        }
        $attempts = DirectBookingPaymentAttempt::query()->whereIn('status', $statuses);
        if ($identity === null) {
            $attempts->where('direct_booking_order_id', $order->id);
        } else {
            $aliases = [$identity['canonical'], strtoupper($identity['canonical']), $identity['code']];
            $attempts->where(fn ($query) => $query->where('stays_reservation_canonical_id', $identity['canonical'])
                ->orWhereHas('order', fn ($query) => $query->whereIn('stays_reservation_id', $aliases)));
        }

        return $attempts->exists();
    }

    /** Bind old website attempts only when Stays proves they refer to this order. */
    private function reconciliationReservationId(DirectBookingPaymentAttempt $attempt): ?string
    {
        $id = $attempt->stays_reservation_canonical_id;
        if (is_string($id) && preg_match('/^[a-f0-9]{24}$/iD', $id)) {
            return strtolower($id);
        }
        if ($id !== null || $attempt->order->origin !== 'website') {
            return null;
        }
        $order = $attempt->order;
        $identity = app(StaysReservationIdentity::class)->resolveForLegacyOrder($order);
        if ($identity === null) {
            return null;
        }
        $orderFields = ['origin', 'stays_reservation_id', 'stays_client_id', 'stays_listing_id', 'check_in', 'check_out'];
        $attemptFields = ['direct_booking_order_id', 'gateway_provider', 'gateway_merchant_id', 'merchant_order_id', 'gateway_payment_id', 'gateway_order_id', 'gateway_idempotency_key', 'payment_method', 'amount', 'currency'];

        return app(ExistingReservationPaymentLock::class)->synchronized($identity['canonical'], function () use ($order, $attempt, $identity, $orderFields, $attemptFields): ?string {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $lockedAttempt = DirectBookingPaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            foreach ($orderFields as $field) {
                if ($lockedOrder->getRawOriginal($field) !== $order->getRawOriginal($field)) {
                    return null;
                }
            }
            foreach ($attemptFields as $field) {
                $actual = $field === 'amount' ? MoneyAmount::toCents($lockedAttempt->amount) : $lockedAttempt->getRawOriginal($field);
                $expected = $field === 'amount' ? MoneyAmount::toCents($attempt->amount) : $attempt->getRawOriginal($field);
                if ($actual !== $expected) {
                    return null;
                }
            }
            if ($lockedAttempt->stays_reservation_canonical_id !== null
                && $lockedAttempt->stays_reservation_canonical_id !== $identity['canonical']) {
                return null;
            }
            $lockedAttempt->forceFill(['stays_reservation_canonical_id' => $identity['canonical']])->save();
            $attempt->setRawAttributes($lockedAttempt->getAttributes(), true);

            return $identity['canonical'];
        });
    }

    private function protectSubmissionResult(DirectBookingPaymentAttempt $attempt, \Closure $apply): DirectBookingPaymentAttempt
    {
        $canonicalId = $attempt->stays_reservation_canonical_id;
        if (! is_string($canonicalId) || ! preg_match('/^[a-f0-9]{24}$/iD', $canonicalId)) {
            return $attempt->fresh();
        }

        return app(ExistingReservationPaymentLock::class)->synchronized($canonicalId, function () use ($attempt, $apply, $canonicalId): DirectBookingPaymentAttempt {
            $order = DirectBookingOrder::query()->lockForUpdate()->findOrFail($attempt->direct_booking_order_id);
            $locked = DirectBookingPaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($locked->direct_booking_order_id !== $order->id || $locked->stays_reservation_canonical_id !== $canonicalId) {
                throw new \RuntimeException('Reservation payment identity changed during submission.');
            }
            if (in_array($locked->status, ['approved', 'rejected', 'cancelled', 'expired', 'refunded', 'attention_required'], true)
                || in_array($order->payment_status, ['approved', 'refunded', 'charged_back'], true)
                || (in_array($locked->status, ['pending', 'in_process'], true) && $locked->gateway_payment_id !== null && $locked->gateway_status !== null)) {
                return $locked;
            }
            $apply($locked, $order);

            return $locked->refresh();
        });
    }

    public function createCieloCheckoutPage(DirectBookingOrder $order, string $idempotencyKey): array
    {
        if ($order->gateway_provider !== 'cielo_checkout'
            || ! in_array('card', $this->availableMethods($order), true)) {
            return $this->result(null, 'payments_disabled', 'O pagamento no site ainda não está habilitado.', 503);
        }

        if (! in_array($order->status, [DirectBookingOrderStatus::PreReservado, DirectBookingOrderStatus::PagamentoRecusado], true)
            || $order->stays_reservation_id === null
            || $order->reservation_status !== 'reserved'
            || $order->expires_at === null
            || $order->expires_at->lessThanOrEqualTo(now())) {
            return $this->result(null, 'order_not_payable', 'Este pedido não está disponível para iniciar um novo checkout.', 409);
        }

        $amountInCents = MoneyAmount::toCents($order->quote_total);
        if ($order->currency !== 'BRL' || $amountInCents === null || $amountInCents <= 0) {
            return $this->result(null, 'unsupported_payment_amount', 'O valor ou a moeda do pedido não são compatíveis com o Checkout Cielo.', 422);
        }

        $input = ['paymentMethod' => 'card', 'paymentMethodId' => 'cielo_checkout'];
        $fingerprint = $this->requestFingerprint($input);
        $existingAttempt = DirectBookingPaymentAttempt::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existingAttempt !== null) {
            return $this->replay($existingAttempt, $order, $fingerprint);
        }

        $reservationMatches = $this->reservations->validateReservedOrderForPayment($order);
        if ($reservationMatches === null) {
            return $this->result(null, 'reservation_state_unavailable', 'Não foi possível confirmar os dados da pré-reserva na Stays. Nenhum checkout foi criado.', 503);
        }
        if (! $reservationMatches) {
            return $this->result(null, 'stays_reservation_mismatch', 'A pré-reserva não corresponde mais ao pedido. Nenhum checkout foi criado.', 409);
        }

        $coordinationRequired = app(ReservationCoordinationMode::class)->isRequired($order);
        $identity = $this->reservationPaymentIdentity($order, $coordinationRequired);
        if ($coordinationRequired && $identity === null) {
            return $this->result(null, 'existing_reservation_unverified', 'A identidade da reserva precisa ser conferida. Nenhum checkout foi criado.', 409);
        }

        try {
            $create = function () use ($order, $idempotencyKey, $fingerprint, $identity): DirectBookingPaymentAttempt|array {
                $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
                $existingAttempt = DirectBookingPaymentAttempt::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existingAttempt !== null) {
                    return ['existing' => $existingAttempt];
                }

                $configuredMerchantId = (string) config('services.cielo.checkout_merchant_id');
                if (($identity !== null && ($lockedOrder->origin !== $order->origin || $lockedOrder->stays_reservation_id !== $order->stays_reservation_id))
                    || ($identity !== null && app(ReservationReleaseGuard::class)->paymentBlocked($identity['canonical'], $identity['code']))
                    || $lockedOrder->gateway_provider !== 'cielo_checkout'
                    || ! is_string($lockedOrder->gateway_merchant_id)
                    || ! hash_equals($configuredMerchantId, $lockedOrder->gateway_merchant_id)
                    || ! in_array($lockedOrder->status, [DirectBookingOrderStatus::PreReservado, DirectBookingOrderStatus::PagamentoRecusado], true)
                    || $lockedOrder->stays_reservation_id === null
                    || $lockedOrder->reservation_status !== 'reserved'
                    || $lockedOrder->expires_at === null
                    || $lockedOrder->expires_at->lessThanOrEqualTo(now())) {
                    return ['error' => 'order_not_payable'];
                }

                $activeAttemptExists = $this->hasBlockingAttempt($lockedOrder, $identity);
                if ($activeAttemptExists) {
                    return ['error' => 'payment_attempt_in_progress'];
                }

                $attempt = DirectBookingPaymentAttempt::query()->create([
                    'direct_booking_order_id' => $lockedOrder->id,
                    'stays_reservation_canonical_id' => $identity['canonical'] ?? null,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                    'payment_method' => 'card',
                    'payment_method_id' => 'cielo_checkout',
                    'status' => 'processing',
                    'amount' => $lockedOrder->quote_total,
                    'currency' => $lockedOrder->currency,
                    'expires_at' => $lockedOrder->expires_at,
                    'gateway_idempotency_key' => 'CRCN'.Str::upper(Str::random(16)),
                    'gateway_provider' => 'cielo_checkout',
                    'gateway_merchant_id' => $lockedOrder->gateway_merchant_id,
                    'gateway_submission_started_at' => now(),
                    'gateway_submission_count' => 1,
                ]);

                $lockedOrder->transitionTo(DirectBookingOrderStatus::PagamentoPendente, ['source' => 'cielo_checkout_started']);
                $lockedOrder->payment_status = 'pending';
                $lockedOrder->payment_amount = $lockedOrder->quote_total;
                $lockedOrder->payment_currency = $lockedOrder->currency;
                $lockedOrder->payment_method = 'card';
                $lockedOrder->payment_expires_at = $lockedOrder->expires_at;
                $lockedOrder->save();

                return $attempt;
            };
            $attempt = $identity !== null
                ? app(ExistingReservationPaymentLock::class)->synchronized($identity['canonical'], $create)
                : DB::transaction($create);
        } catch (UniqueConstraintViolationException) {
            $existingAttempt = DirectBookingPaymentAttempt::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existingAttempt !== null) {
                return $this->replay($existingAttempt, $order, $fingerprint);
            }

            return $this->result(null, 'payment_attempt_conflict', 'Não foi possível registrar a tentativa de pagamento.', 409);
        }

        if (is_array($attempt)) {
            if (isset($attempt['existing'])) {
                return $this->replay($attempt['existing'], $order, $fingerprint);
            }

            return $this->result(null, $attempt['error'], 'Este pedido não está disponível para iniciar um novo checkout.', 409);
        }

        $order->refresh();
        $orderNumber = (string) $attempt->gateway_idempotency_key;
        $listingName = (string) data_get($order->quote_snapshot, 'listingName', 'Hospedagem em Caldas Novas');
        $customer = [
            'FullName' => mb_substr($order->guest_name, 0, 255),
            'Email' => $order->guest_email,
        ];
        $phone = preg_replace('/\D+/', '', $order->guest_phone);
        if (is_string($phone) && $phone !== '') {
            $customer['Phone'] = $phone;
        }
        $sku = preg_replace('/[^A-Za-z0-9]/', '', $order->listing_id);
        $payload = [
            'OrderNumber' => $orderNumber,
            'SoftDescriptor' => 'CRCN CALDAS',
            'Cart' => ['Items' => [[
                'Name' => mb_substr($listingName, 0, 100),
                'Description' => mb_substr('Hospedagem '.$order->check_in->format('d/m/Y').' a '.$order->check_out->format('d/m/Y'), 0, 255),
                'UnitPrice' => $amountInCents,
                'Quantity' => 1,
                'Type' => 'Service',
                'Sku' => is_string($sku) && $sku !== '' ? mb_substr($sku, 0, 16) : 'HOSPEDA',
            ]]],
            'Payment' => ['MaxNumberOfInstallments' => 12],
            'Customer' => $customer,
        ];

        try {
            $checkout = $this->cielo->createCheckoutPage($payload);
            $saveCheckout = function (DirectBookingPaymentAttempt $current) use ($checkout): void {
                $current->forceFill(['status' => 'pending', 'gateway_status' => 'checkout_created', 'gateway_retry_payload' => ['checkoutUrl' => $checkout['checkoutUrl']]])->save();
            };
            if ($identity !== null) {
                $attempt = $this->protectSubmissionResult($attempt, $saveCheckout);
            } else {
                $saveCheckout($attempt);
            }
        } catch (Throwable) {
            if ($identity !== null) {
                $attempt = $this->protectSubmissionResult($attempt, function (DirectBookingPaymentAttempt $current, DirectBookingOrder $lockedOrder): void {
                    $current->forceFill(['status' => 'unknown', 'error_code' => 'cielo_checkout_creation_unknown'])->save();
                    $this->markOrderForAttention($lockedOrder, 'cielo_checkout_creation_unknown');
                });
                if ($attempt->status !== 'unknown') {
                    return $this->result($attempt, $attempt->status, $this->paymentMessage($attempt->status), 200, replayed: true);
                }

                return $this->result($attempt, 'cielo_checkout_creation_unknown', 'Não foi possível confirmar se a Cielo criou o checkout. O pedido ficará em conferência.', 503);
            }
            $attempt->forceFill(['status' => 'unknown', 'error_code' => 'cielo_checkout_creation_unknown'])->save();
            $this->markOrderForAttention($order, 'cielo_checkout_creation_unknown');

            return $this->result($attempt->refresh(), 'cielo_checkout_creation_unknown', 'Não foi possível confirmar se a Cielo criou o checkout. O pedido ficará em conferência para evitar uma tentativa duplicada.', 503);
        }

        if ($identity !== null && $attempt->status !== 'pending') {
            return $this->result($attempt, $attempt->status, $this->paymentMessage($attempt->status), 200, replayed: true);
        }

        return $this->result($attempt->refresh(), 'pending', 'Checkout Cielo criado. A reserva só será confirmada após a notificação e validação do pagamento.', 201);
    }

    /** @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool} */
    public function reconcileCieloCheckoutNotification(string $checkoutOrderNumber, string $merchantOrderNumber): array
    {
        $attempt = DirectBookingPaymentAttempt::query()
            ->where('gateway_provider', 'cielo_checkout')
            ->where('gateway_idempotency_key', $merchantOrderNumber)
            ->first();
        if ($attempt === null || ! preg_match('/^[A-Za-z0-9]{1,32}$/', $checkoutOrderNumber)) {
            return $this->result(null, 'cielo_checkout_order_not_found', 'A notificação não corresponde a um checkout registrado.', 404);
        }

        $order = $attempt->order;
        if ($order === null || $order->gateway_provider !== 'cielo_checkout'
            || ! is_string($order->gateway_merchant_id)
            || ! is_string($attempt->gateway_merchant_id)
            || ! hash_equals($order->gateway_merchant_id, $attempt->gateway_merchant_id)) {
            return $this->result(null, 'cielo_checkout_order_not_found', 'O pedido associado ao checkout não foi encontrado.', 404);
        }

        $response = $this->cielo->getCheckoutOrder($checkoutOrderNumber);
        try {
            $gatewayPayment = $this->normalizeCieloCheckoutPayment($response, $order, $attempt, $checkoutOrderNumber);
        } catch (Throwable) {
            return $this->result($attempt, 'cielo_checkout_payment_mismatch', 'Os dados consultados na Cielo não correspondem ao pedido. A confirmação foi interrompida.', 409);
        }

        return $this->applyGatewayPayment($order, $attempt, $gatewayPayment);
    }

    private function normalizeCieloCheckoutPayment(
        array $response,
        DirectBookingOrder $order,
        DirectBookingPaymentAttempt $attempt,
        string $checkoutOrderNumber,
    ): array {
        $merchantOrderNumber = data_get($response, 'order_number') ?? data_get($response, 'OrderNumber');
        $reportedCheckoutNumber = data_get($response, 'checkout_cielo_order_number') ?? data_get($response, 'Checkout_Cielo_Order_Number');
        $reportedAmount = data_get($response, 'amount') ?? data_get($response, 'Amount');
        $amountInCents = is_numeric($reportedAmount) ? (int) $reportedAmount : null;
        $expectedAmountInCents = MoneyAmount::toCents($attempt->amount);

        if ($merchantOrderNumber !== $attempt->gateway_idempotency_key
            || $reportedCheckoutNumber !== $checkoutOrderNumber
            || $amountInCents === null
            || $amountInCents !== $expectedAmountInCents
            || data_get($response, 'payment_method_type', data_get($response, 'Payment.Type')) !== null
                && ! in_array(data_get($response, 'payment_method_type', data_get($response, 'Payment.Type')), [1, '1', 'CreditCard'], true)) {
            throw new \RuntimeException('Cielo Checkout order details do not match the payment attempt.');
        }

        $rawStatus = data_get($response, 'payment.status') ?? data_get($response, 'payment_status') ?? data_get($response, 'Payment.Status');
        $status = match (is_numeric($rawStatus) ? (int) $rawStatus : mb_strtolower((string) $rawStatus)) {
            1, 'pending' => 'pending',
            2, 'paid' => 'approved',
            3, 'denied' => 'rejected',
            4, 'expired', 5, 'voided' => 'cancelled',
            7, 10, 'authorized', 'authorizedidpaypending' => 'in_process',
            default => 'unknown',
        };

        return [
            'id' => $checkoutOrderNumber,
            'status' => $status,
            'transaction_amount' => number_format($amountInCents / 100, 2, '.', ''),
            'currency_id' => 'BRL',
            'external_reference' => $order->id,
            'payment_method_id' => 'cielo_checkout',
            'status_detail' => is_string($rawStatus) || is_int($rawStatus) ? (string) $rawStatus : null,
            'date_approved' => $status === 'approved' ? now()->toISOString() : null,
        ];
    }

    private function hasCieloHostedConfiguration(): bool
    {
        foreach ([
            'services.cielo.checkout_merchant_id',
            'services.cielo.checkout_sop_client_id',
            'services.cielo.checkout_sop_client_secret',
        ] as $configurationKey) {
            $value = config($configurationKey);
            if (! is_string($value) || trim($value) === '') {
                return false;
            }
        }

        return in_array(config('services.cielo.checkout_environment', 'sandbox'), ['sandbox', 'production'], true);
    }

    private function hasExternalMailTransport(?string $mailerName = null, array $visitedMailers = []): bool
    {
        $mailerName ??= (string) config('mail.default', 'log');
        if ($mailerName === '' || in_array($mailerName, $visitedMailers, true)) {
            return false;
        }

        $mailer = config("mail.mailers.{$mailerName}");
        if (! is_array($mailer) || ! is_string($mailer['transport'] ?? null)) {
            return false;
        }

        $transport = $mailer['transport'];
        if (in_array($transport, ['log', 'array'], true)) {
            return false;
        }

        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            $fallbackMailers = $mailer['mailers'] ?? null;
            if (! is_array($fallbackMailers) || $fallbackMailers === []) {
                return false;
            }

            foreach ($fallbackMailers as $fallbackMailer) {
                if (! is_string($fallbackMailer)
                    || ! $this->hasExternalMailTransport($fallbackMailer, [...$visitedMailers, $mailerName])) {
                    return false;
                }
            }

            return true;
        }

        return in_array($transport, ['smtp', 'sendmail', 'mailgun', 'ses', 'ses-v2', 'postmark', 'resend'], true);
    }

    public function publicKey(?DirectBookingOrder $order = null): ?string
    {
        $publicKey = config('services.mercadopago.public_key');
        if (! in_array('card', $this->availableMethods($order), true)
            || ($order?->gateway_provider ?? config('direct-booking.payment_provider', 'mercadopago')) !== 'mercadopago'
            || ! is_string($publicKey)
            || trim($publicKey) === '') {
            return null;
        }

        return trim($publicKey);
    }

    /** @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool} */
    /** @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool} */
    public function provider(?DirectBookingOrder $order = null): string
    {
        $provider = $order?->gateway_provider ?? (string) config('direct-booking.payment_provider', 'mercadopago');

        return match ($provider) {
            'mercadopago', 'mercadopago_qr_orders', 'cielo_sandbox', 'cielo' => $provider,
            'cielo_checkout' => 'cielo_hosted',
            default => 'unavailable',
        };
    }

    public function cieloSopAccessToken(DirectBookingOrder $order): string
    {
        if (! CieloDirectConfiguration::isProvider($order->gateway_provider)
            || ! in_array('card', $this->availableMethods($order), true)) {
            throw new \RuntimeException('Cielo Silent Order Post is not available for this order.');
        }

        return $this->cieloSop->createBrowserAccessToken();
    }

    public function cieloEnvironment(): string
    {
        return $this->cieloConfiguration->environment();
    }

    /** @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool} */
    public function createAttempt(DirectBookingOrder $order, StoreCheckoutPaymentRequest $request): array
    {
        $visit = $order->quote_snapshot['lagoa']['date'] ?? null;
        if ($visit !== null && ! DirectBookingOrder::allowsLagoaVisit($visit)) {
            return $this->result(null, 'lagoa_closed', 'A venda para essa data encerrou. Reinicie a reserva e escolha outro dia.', 422);
        }
        if ($order->origin === 'website' && CieloDirectConfiguration::isProvider($order->gateway_provider)
            && config('services.mercadopago_site_pix.enabled') && $request->validated('paymentMethod') === 'pix') {
            return $this->createQrOrderAttempt($order, $request);
        }
        if ($order->origin === 'stays_existing' && CieloDirectConfiguration::isProvider($order->gateway_provider)) {
            $replay = $this->cieloPayments->replayExistingAttempt($order, $request);
            if ($replay !== null) {
                return $replay;
            }
        }

        if ($order->origin === 'stays_existing') {
            $identification = $request->validated()['payerIdentification'] ?? null;
            if (! is_array($identification) || ! is_string($identification['type'] ?? null)
                || ! is_string($identification['number'] ?? null)
                || ! BrazilianTaxId::isValid($identification['type'], $identification['number'])) {
                throw ValidationException::withMessages(['payerIdentification.number' => 'Informe um CPF ou CNPJ válido do pagador.']);
            }
        }

        if ($this->availableMethods($order) === []) {
            $this->logCheckoutPaymentEvent('warning', 'checkout.payment.blocked', [
                'order_id' => $order->id,
                'reason' => 'payments_disabled_or_not_ready',
            ]);

            return $this->result(null, 'payments_disabled', 'O pagamento no site ainda não está habilitado.', 503);
        }

        if (CieloDirectConfiguration::isProvider($order->gateway_provider)) {
            return $this->cieloPayments->createAttempt($order, $request);
        }

        if ($order->gateway_provider === 'mercadopago_qr_orders') {
            return $this->createQrOrderAttempt($order, $request);
        }

        if ($order->gateway_provider !== 'mercadopago') {
            return $this->result(null, 'payment_method_unavailable', 'Este endpoint não processa pagamentos deste provedor.', 503);
        }

        $staysPaymentType = config('direct-booking.stays_payment_type');
        $staysPaymentProviderId = config('direct-booking.stays_payment_provider_id');
        $staysClientId = config('services.stays.client_id');
        $staysClientSecret = config('services.stays.client_secret');
        $mercadoPagoAccessToken = config('services.mercadopago.access_token');
        $mercadoPagoWebhookSecret = config('services.mercadopago.webhook_secret');
        $webhookQueueConnection = (string) config('services.mercadopago.webhook_queue_connection', 'database');

        if (! in_array($staysPaymentType, ['credit', 'debit'], true)
            || ! is_string($staysPaymentProviderId)
            || trim($staysPaymentProviderId) === ''
            || ! is_string($staysClientId)
            || trim($staysClientId) === ''
            || ! is_string($staysClientSecret)
            || trim($staysClientSecret) === ''
            || ! is_string($mercadoPagoAccessToken)
            || trim($mercadoPagoAccessToken) === ''
            || ! is_string($mercadoPagoWebhookSecret)
            || trim($mercadoPagoWebhookSecret) === ''
            || $webhookQueueConnection === 'sync'
            || ! config("queue.connections.{$webhookQueueConnection}")) {
            $this->logCheckoutPaymentEvent('warning', 'checkout.payment.blocked', [
                'order_id' => $order->id,
                'reason' => 'payment_configuration_incomplete',
            ]);

            return $this->result(null, 'payment_configuration_incomplete', 'A configuração necessária para cobrar e confirmar a reserva ainda não está completa.', 503);
        }

        $input = $request->validated();
        if (! in_array($input['paymentMethod'], $this->availableMethods(), true)) {
            $this->logCheckoutPaymentEvent('warning', 'checkout.payment.blocked', [
                'order_id' => $order->id,
                'payment_method' => $input['paymentMethod'],
                'reason' => 'payment_method_unavailable',
            ]);

            return $this->result(null, 'payment_method_unavailable', 'Este método de pagamento ainda não está disponível.', 503);
        }
        if ($input['paymentMethod'] === 'card'
            && mb_strtolower(trim($input['cardholderEmail'])) !== mb_strtolower(trim($order->guest_email))) {
            $this->logCheckoutPaymentEvent('warning', 'checkout.payment.blocked', [
                'order_id' => $order->id,
                'payment_method' => 'card',
                'reason' => 'cardholder_email_mismatch',
            ]);

            return $this->result(null, 'cardholder_email_mismatch', 'Use o mesmo e-mail informado no pedido para pagar com cartão.', 422);
        }

        $idempotencyKey = $input['idempotencyKey'];
        $fingerprint = $this->requestFingerprint($input);
        $existingAttempt = DirectBookingPaymentAttempt::query()->where('idempotency_key', $idempotencyKey)->first();
        if ($existingAttempt !== null) {
            return $this->replay($existingAttempt, $order, $fingerprint);
        }

        $methodData = ['payment_method_id' => $input['paymentMethodId']];
        if ($input['paymentMethod'] === 'card') {
            $methodData['token'] = $input['token'];
            $methodData['installments'] = (int) $input['installments'];
            if (isset($input['issuerId'])) {
                $methodData['issuer_id'] = (int) $input['issuerId'];
            }
        }

        $payer = ['email' => $order->guest_email];
        if (isset($input['payerIdentification'])) {
            $payer['identification'] = $input['payerIdentification'];
        }
        if ($input['paymentMethod'] === 'card') {
            $nameParts = preg_split('/\s+/', trim($input['cardholderName']), 2) ?: [];
            $payer['first_name'] = $nameParts[0] ?? '';
            if (isset($nameParts[1]) && trim($nameParts[1]) !== '') {
                $payer['last_name'] = trim($nameParts[1]);
            }
        }
        $additionalData = [
            'description' => 'Reserva CRCN '.$order->listing_id,
            'payer' => $payer,
        ];
        if ($input['paymentMethod'] === 'pix') {
            $additionalData['date_of_expiration'] = $order->expires_at?->toIso8601String();
        }

        $reservationMatches = $this->reservations->validateReservedOrderForPayment($order);
        if ($reservationMatches === null) {
            $this->logCheckoutPaymentEvent('warning', 'checkout.payment.blocked', [
                'order_id' => $order->id,
                'payment_method' => $input['paymentMethod'],
                'reason' => 'reservation_state_unavailable',
            ]);

            return $this->result(null, 'reservation_state_unavailable', 'Não foi possível confirmar os dados da pré-reserva na Stays. Nenhuma cobrança foi iniciada.', 503);
        }
        if (! $reservationMatches) {
            $this->logCheckoutPaymentEvent('warning', 'checkout.payment.blocked', [
                'order_id' => $order->id,
                'payment_method' => $input['paymentMethod'],
                'reason' => 'stays_reservation_mismatch',
            ]);

            return $this->result(null, 'stays_reservation_mismatch', 'A pré-reserva não corresponde mais ao pedido. Nenhuma cobrança foi iniciada.', 409);
        }

        $coordinationRequired = app(ReservationCoordinationMode::class)->isRequired($order);
        $identity = $this->reservationPaymentIdentity($order, $coordinationRequired);
        if ($coordinationRequired && $identity === null) {
            return $this->result(null, 'existing_reservation_unverified', 'A identidade da reserva precisa ser conferida. Nenhuma cobrança foi iniciada.', 409);
        }

        try {
            $create = function () use ($order, $input, $idempotencyKey, $fingerprint, $methodData, $additionalData, $identity): DirectBookingPaymentAttempt|array {
                $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
                $existingAttempt = DirectBookingPaymentAttempt::query()->where('idempotency_key', $idempotencyKey)->first();
                if ($existingAttempt !== null) {
                    return ['existing' => $existingAttempt];
                }

                if (($identity !== null && ($lockedOrder->origin !== $order->origin || $lockedOrder->stays_reservation_id !== $order->stays_reservation_id))
                    || ($identity !== null && app(ReservationReleaseGuard::class)->paymentBlocked($identity['canonical'], $identity['code']))
                    || ! in_array($lockedOrder->status, [DirectBookingOrderStatus::PreReservado, DirectBookingOrderStatus::PagamentoRecusado], true)
                    || $lockedOrder->stays_reservation_id === null
                    || $lockedOrder->reservation_status !== 'reserved'
                    || $lockedOrder->expires_at === null
                    || $lockedOrder->expires_at->lessThanOrEqualTo(now())) {
                    return ['error' => 'order_not_payable'];
                }

                $activeAttemptExists = $this->hasBlockingAttempt($lockedOrder, $identity);
                if ($activeAttemptExists) {
                    return ['error' => 'payment_attempt_in_progress'];
                }

                if ($input['paymentMethod'] === 'pix') {
                    $minimumMinutes = (int) config('direct-booking.pix_minimum_remaining_minutes', 30);
                    $safetyMarginMinutes = (int) config('direct-booking.payment_safety_margin_minutes', 5);
                    if ($lockedOrder->expires_at->lessThan(now()->addMinutes($minimumMinutes + $safetyMarginMinutes))) {
                        return ['error' => 'reservation_expires_too_soon'];
                    }
                }

                $attempt = DirectBookingPaymentAttempt::query()->create([
                    'direct_booking_order_id' => $lockedOrder->id,
                    'stays_reservation_canonical_id' => $identity['canonical'] ?? null,
                    'idempotency_key' => $idempotencyKey,
                    'request_fingerprint' => $fingerprint,
                    'payment_method' => $input['paymentMethod'],
                    'payment_method_id' => $input['paymentMethodId'],
                    'installments' => $input['installments'] ?? null,
                    'status' => 'processing',
                    'amount' => $lockedOrder->quote_total,
                    'currency' => $lockedOrder->currency,
                    'expires_at' => $lockedOrder->expires_at,
                    'gateway_idempotency_key' => (string) Str::uuid(),
                    'gateway_retry_payload' => $input['paymentMethod'] === 'pix'
                        ? ['paymentMethodData' => $methodData, 'additionalData' => $additionalData]
                        : null,
                ]);

                if ($lockedOrder->status !== DirectBookingOrderStatus::PagamentoPendente) {
                    $lockedOrder->transitionTo(DirectBookingOrderStatus::PagamentoPendente, ['source' => 'payment_attempt_started']);
                }
                $lockedOrder->payment_status = 'pending';
                $lockedOrder->payment_amount = $lockedOrder->quote_total;
                $lockedOrder->payment_currency = $lockedOrder->currency;
                $lockedOrder->payment_method = $input['paymentMethod'];
                $lockedOrder->payment_expires_at = $lockedOrder->expires_at;
                $lockedOrder->save();

                return $attempt;
            };
            $attempt = $identity !== null
                ? app(ExistingReservationPaymentLock::class)->synchronized($identity['canonical'], $create)
                : DB::transaction($create);
        } catch (UniqueConstraintViolationException) {
            $existingAttempt = DirectBookingPaymentAttempt::query()->where('idempotency_key', $idempotencyKey)->first();
            if ($existingAttempt !== null) {
                return $this->replay($existingAttempt, $order, $fingerprint);
            }

            $this->logCheckoutPaymentEvent('error', 'checkout.payment.persistence_conflict', [
                'order_id' => $order->id,
                'payment_method' => $input['paymentMethod'],
                'reason' => 'payment_attempt_conflict',
            ]);

            return $this->result(null, 'payment_attempt_conflict', 'Não foi possível registrar a tentativa de pagamento.', 409);
        }

        if (is_array($attempt) && isset($attempt['existing'])) {
            return $this->replay($attempt['existing'], $order, $fingerprint);
        }

        if (is_array($attempt)) {
            $this->logCheckoutPaymentEvent('warning', 'checkout.payment.blocked', [
                'order_id' => $order->id,
                'payment_method' => $input['paymentMethod'],
                'reason' => $attempt['error'],
            ]);

            return match ($attempt['error']) {
                'reservation_expires_too_soon' => $this->result(null, $attempt['error'], 'A retenção da reserva é curta demais para iniciar um Pix com segurança. Nenhuma cobrança foi iniciada.', 409),
                'payment_attempt_in_progress' => $this->result(null, $attempt['error'], 'Já existe uma tentativa de pagamento pendente para este pedido.', 409),
                default => $this->result(null, 'order_not_payable', 'Este pedido não está em estado válido para receber um pagamento.', 409),
            };
        }

        $order->refresh();

        $gatewayId = null;
        try {
            $gatewayPhase = 'create_payment';
            if (! $this->claimInitialGatewaySubmission($attempt)) {
                return $this->result($attempt->refresh(), 'payment_attempt_in_progress', 'A tentativa de pagamento está sendo processada.', 409, replayed: true);
            }

            $this->logCheckoutPaymentEvent('info', 'checkout.gateway.payment_submission_started', [
                'order_id' => $order->id,
                'attempt_id' => $attempt->id,
                'payment_method' => $attempt->payment_method,
                'gateway' => 'mercadopago',
            ]);

            $createdPayment = $this->mercadoPago->createPayment(
                (string) $order->quote_total,
                $order->id,
                (string) $attempt->gateway_idempotency_key,
                $methodData,
                $additionalData,
            );
            $this->logCheckoutPaymentEvent('info', 'checkout.gateway.payment_created', [
                'order_id' => $order->id,
                'attempt_id' => $attempt->id,
                'payment_method' => $attempt->payment_method,
                'gateway' => 'mercadopago',
            ]);
            $gatewayId = $createdPayment['id'] ?? null;
            if (! $this->isValidGatewayPaymentId($gatewayId)) {
                throw new \RuntimeException('Mercado Pago did not return a payment identifier.');
            }
            if (! $this->persistGatewayPaymentId($attempt, (string) $gatewayId)) {
                $this->markOrderForAttention($order, 'gateway_payment_id_conflict');

                return $this->result($attempt->refresh(), 'gateway_payment_id_conflict', 'O gateway retornou mais de um pagamento para esta tentativa. A conciliação foi interrompida para conferência.', 503);
            }
            $gatewayPhase = 'fetch_payment';
            $gatewayPayment = $this->mercadoPago->getPayment($gatewayId);
        } catch (Throwable $exception) {
            $this->logCheckoutPaymentEvent('error', 'checkout.gateway.payment_result_unknown', [
                'order_id' => $order->id,
                'attempt_id' => $attempt->id,
                'payment_method' => $attempt->payment_method,
                'gateway' => 'mercadopago',
                'phase' => $gatewayPhase ?? 'claim_submission',
                'exception_class' => $exception::class,
                'gateway_http_status' => $exception instanceof RequestException
                    ? $exception->response->status()
                    : null,
            ]);
            if ($identity !== null) {
                $attempt = $this->protectSubmissionResult($attempt, function (DirectBookingPaymentAttempt $current, DirectBookingOrder $lockedOrder) use ($gatewayId): void {
                    $current->forceFill(['status' => 'unknown', 'error_code' => 'gateway_result_unknown',
                        'gateway_payment_id' => isset($gatewayId) && $this->isValidGatewayPaymentId($gatewayId) ? (string) $gatewayId : null])->save();
                    $this->markOrderForAttention($lockedOrder, 'gateway_result_unknown');
                });
                if ($attempt->status !== 'unknown') {
                    return $this->result($attempt, $attempt->status, $this->paymentMessage($attempt->status), 200, replayed: true);
                }

                return $this->result($attempt, 'gateway_result_unknown', 'O resultado da solicitação ao gateway exige conciliação.', 503);
            }
            $attempt->forceFill([
                'status' => 'unknown',
                'error_code' => 'gateway_result_unknown',
                'gateway_payment_id' => isset($gatewayId) && $this->isValidGatewayPaymentId($gatewayId) ? (string) $gatewayId : null,
            ])->save();
            $this->markOrderForAttention($order, 'gateway_result_unknown');

            return $this->result($attempt->refresh(), 'gateway_result_unknown', 'O resultado da solicitação ao gateway é incerto e será conciliado antes de permitir outra tentativa.', 503);
        }

        $result = $this->applyGatewayPayment($order, $attempt, $gatewayPayment);
        $this->logCheckoutPaymentEvent(
            in_array($result['status'], [200, 201], true) ? 'info' : 'warning',
            'checkout.gateway.payment_reconciled',
            [
                'order_id' => $order->id,
                'attempt_id' => $attempt->id,
                'payment_method' => $attempt->payment_method,
                'gateway' => 'mercadopago',
                'result_code' => $result['code'],
                'http_status' => $result['status'],
                'payment_status' => $attempt->refresh()->status,
            ],
        );

        return $result;
    }

    /** @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool} */
    private function createQrOrderAttempt(DirectBookingOrder $order, StoreCheckoutPaymentRequest $request): array
    {
        $input = $request->validated();
        $qrMerchantId = config('services.mercadopago_site_pix.user_id');
        if (($input['paymentMethod'] ?? null) !== 'pix' || ($input['paymentMethodId'] ?? null) !== 'pix'
            || ! is_string($qrMerchantId) || trim($qrMerchantId) === ''
            || ($order->gateway_provider === 'mercadopago_qr_orders'
                && (! is_string($order->gateway_merchant_id) || ! hash_equals($order->gateway_merchant_id, $qrMerchantId)))) {
            return $this->result(null, 'payment_method_unavailable', 'Este provedor aceita somente Pix para a conta configurada.', 503);
        }
        if ($order->origin === 'stays_existing') {
            $identification = $input['payerIdentification'] ?? null;
            if (! is_array($identification) || ! is_string($identification['type'] ?? null)
                || ! is_string($identification['number'] ?? null)
                || ! BrazilianTaxId::isValid($identification['type'], $identification['number'])) {
                throw ValidationException::withMessages(['payerIdentification.number' => 'Informe um CPF ou CNPJ válido do pagador.']);
            }
            $existingSnapshot = is_array($order->quote_snapshot) ? ($order->quote_snapshot['existing_reservation'] ?? null) : null;
            $channelSnapshot = is_array($existingSnapshot) ? ($existingSnapshot['channel_provider_ids'] ?? null) : null;
            $channels = app(ExistingReservationPaymentChannels::class);
            $provider = is_array($channelSnapshot)
                ? $channels->verifiedProvider($channelSnapshot, 'pix', null, 'mercadopago_qr_orders')
                : null;
            if (! in_array('pix', $channels->availableMethods(['pix'], 'mercadopago_qr_orders'), true)
                || $provider === null || ! is_array($existingSnapshot)
                || ($existingSnapshot['selected_payment_method'] ?? null) !== 'pix'
                || ($existingSnapshot['pending_provider_id'] ?? null) !== $provider) {
                return $this->result(null, 'existing_payment_channel_unavailable', 'O canal Pix desta reserva não está habilitado na Stays.', 503);
            }
        }
        if (! in_array('pix', $this->availableMethods($order, 'mercadopago_qr_orders'), true)) {
            return $this->result(null, 'payment_configuration_incomplete', 'A configuração Pix QR Orders não está pronta.', 503);
        }
        $fingerprint = $this->requestFingerprint($input);
        $existing = DirectBookingPaymentAttempt::query()->where('idempotency_key', $input['idempotencyKey'])->first();
        if ($existing !== null) {
            return $this->replay($existing, $order, $fingerprint);
        }

        if ($order->origin === 'website') {
            $refreshResult = $this->reconcileExpiredQrAttempt($order);
            if ($refreshResult !== null) {
                return $refreshResult;
            }
            $order->refresh();
        }

        $reservationMatches = $this->reservations->validateReservedOrderForPayment($order);
        if ($reservationMatches !== true) {
            return $this->result(null, 'stays_reservation_mismatch', 'A pré-reserva ainda não foi confirmada na Stays. Nenhuma cobrança foi iniciada.', 503);
        }
        $coordinationRequired = app(ReservationCoordinationMode::class)->isRequired($order);
        $identity = $this->reservationPaymentIdentity($order, $coordinationRequired);
        if ($coordinationRequired && $identity === null) {
            return $this->result(null, 'existing_reservation_unverified', 'A identidade da reserva precisa ser conferida. Nenhuma cobrança foi iniciada.', 409);
        }
        $ledgerSnapshot = null;
        $cyclePreparation = null;
        if ($order->origin === 'stays_existing') {
            if ($identity === null) {
                return $this->result(null, 'existing_reservation_unverified', 'A identidade da reserva precisa ser conferida.', 409);
            }
            if (config('direct-booking.experimental_existing_ledger_audit_enabled', false) === true) {
                $ledgerSnapshot = $order->quote_snapshot['existing_reservation'] ?? null;
                if (! is_array($ledgerSnapshot) || ! app(ExistingReservationLedgerAudit::class)->confirmsSnapshot($ledgerSnapshot)) {
                    return $this->result(null, 'existing_balance_unverified', 'O saldo desta reserva precisa de nova conferência.', 409);
                }
            }
            $cyclePreparation = app(ExistingReservationPaymentCycleRegistry::class)->prepare($identity['canonical']);
            if ($ledgerSnapshot !== null && ! app(ExistingReservationLedgerAudit::class)->confirmsSnapshot($ledgerSnapshot)) {
                return $this->result(null, 'existing_balance_unverified', 'O saldo desta reserva precisa de nova conferência.', 409);
            }
            if (config('direct-booking.experimental_existing_cycle_settlement_enabled', false) === true) {
                $latest = app(ExistingReservationPaymentCycleRegistry::class)->prepare($identity['canonical']);
                if ($cyclePreparation === null || $latest !== $cyclePreparation) {
                    return $this->result(null, 'existing_balance_unverified', 'O histórico de pagamentos precisa de nova conferência.', 409);
                }
                $cyclePreparation = $latest;
            }
        }
        $created = function () use ($order, $input, $fingerprint, $identity, $qrMerchantId, $ledgerSnapshot, $cyclePreparation): DirectBookingPaymentAttempt|array {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $latestAttempt = $lockedOrder->paymentAttempts()
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();
            $canRetryExpiredQr = $input['paymentMethod'] === 'pix'
                && $lockedOrder->origin === 'website'
                && $lockedOrder->status === DirectBookingOrderStatus::PagamentoPendente
                && in_array($lockedOrder->payment_status, ['expired', 'cancelled'], true)
                && $latestAttempt?->gateway_provider === 'mercadopago_qr_orders'
                && $latestAttempt->payment_method === 'pix'
                && in_array($latestAttempt->status, ['expired', 'cancelled'], true);

            if (($identity !== null && app(ReservationReleaseGuard::class)->paymentBlocked($identity['canonical'], $identity['code']))
                || ($ledgerSnapshot !== null && ($lockedOrder->quote_snapshot['existing_reservation'] ?? null) !== $ledgerSnapshot)
                || (! in_array($lockedOrder->status, [DirectBookingOrderStatus::PreReservado, DirectBookingOrderStatus::PagamentoRecusado], true)
                    && ! $canRetryExpiredQr)
                || $lockedOrder->expires_at === null || $lockedOrder->expires_at->lessThanOrEqualTo(now())
                || $lockedOrder->expires_at->lessThan(now()->addSeconds((int) config('services.mercadopago_site_pix.order_expiration_seconds', 1800)))) {
                return ['error' => 'order_not_payable'];
            }
            $verifyApprovedWithCycle = $lockedOrder->origin === 'stays_existing'
                && config('direct-booking.experimental_existing_cycle_settlement_enabled', false) === true;
            if ($this->hasBlockingAttempt($lockedOrder, $identity, $verifyApprovedWithCycle)) {
                return ['error' => 'payment_attempt_in_progress'];
            }
            $cycle = null;
            if ($lockedOrder->origin === 'stays_existing') {
                $cycle = app(ExistingReservationPaymentCycleRegistry::class)->open($identity['canonical'], $lockedOrder->id, $input['idempotencyKey'], $identity['code'], $cyclePreparation);
                if ($cycle['status'] !== 'opened' || ! is_string($cycle['cycle_id'])) {
                    return ['error' => 'payment_cycle_unavailable'];
                }
            }
            $qrExpiresAt = now()->addSeconds((int) config('services.mercadopago_site_pix.order_expiration_seconds', 1800));
            if ($lockedOrder->expires_at->lessThan($qrExpiresAt)) {
                $qrExpiresAt = $lockedOrder->expires_at;
            }
            $attempt = DirectBookingPaymentAttempt::query()->create([
                'direct_booking_order_id' => $lockedOrder->id,
                'stays_reservation_canonical_id' => $identity['canonical'] ?? null,
                'idempotency_key' => $input['idempotencyKey'],
                'request_fingerprint' => $fingerprint,
                'gateway_provider' => 'mercadopago_qr_orders',
                'gateway_merchant_id' => $qrMerchantId,
                'payment_method' => 'pix', 'payment_method_id' => 'pix',
                'status' => 'processing', 'amount' => $lockedOrder->quote_total,
                'currency' => $lockedOrder->currency, 'expires_at' => $qrExpiresAt,
                'gateway_idempotency_key' => (string) Str::uuid(),
            ]);
            if ($cycle !== null && ! app(ExistingReservationPaymentCycleRegistry::class)->bindAttempt($cycle['cycle_id'], $lockedOrder, $attempt)) {
                throw new \RuntimeException('Could not bind the Pix attempt to its reservation cycle.');
            }
            if ($lockedOrder->status !== DirectBookingOrderStatus::PagamentoPendente) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::PagamentoPendente, ['source' => 'payment_attempt_started']);
            }
            $lockedOrder->payment_status = 'pending';
            $lockedOrder->payment_amount = $lockedOrder->quote_total;
            $lockedOrder->payment_currency = $lockedOrder->currency;
            $lockedOrder->payment_method = 'pix';
            $lockedOrder->payment_expires_at = $qrExpiresAt;
            $lockedOrder->save();

            return $attempt;
        };
        $attempt = $identity !== null ? app(ExistingReservationPaymentLock::class)->synchronized($identity['canonical'], $created) : DB::transaction($created);
        if (is_array($attempt)) {
            return $this->result(null, $attempt['error'], 'Este pedido não está disponível para uma nova tentativa Pix.', 409);
        }
        if (! $this->claimInitialGatewaySubmission($attempt)) {
            return $this->result($attempt->refresh(), 'payment_attempt_in_progress', 'A tentativa Pix está sendo processada.', 409);
        }

        $order->refresh();
        $gatewayOrderId = null;
        try {
            $createdOrder = $this->mercadoPagoQrOrders->createOrder($order, (string) $attempt->gateway_idempotency_key);
            $gatewayOrderId = $createdOrder['id'] ?? null;
            if (! is_string($gatewayOrderId) || ! preg_match('/^ORD[A-Za-z0-9]+$/D', $gatewayOrderId)) {
                throw new \RuntimeException('Mercado Pago did not return an order identifier.');
            }
            DB::transaction(function () use ($attempt, $gatewayOrderId): void {
                $locked = DirectBookingPaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
                if ($locked->gateway_order_id !== null && $locked->gateway_order_id !== $gatewayOrderId) {
                    throw new \RuntimeException('Mercado Pago returned conflicting QR order identifiers.');
                }
                $locked->gateway_order_id = $gatewayOrderId;
                $locked->gateway_retry_payload = null;
                $locked->save();
            });
            $gatewayOrder = $this->mercadoPagoQrOrders->getOrder($gatewayOrderId);
        } catch (Throwable $exception) {
            $attempt->forceFill([
                'status' => 'unknown', 'error_code' => 'gateway_result_unknown',
                'gateway_order_id' => is_string($gatewayOrderId) ? $gatewayOrderId : null,
            ])->save();
            $this->markOrderForAttention($order, 'gateway_result_unknown');
            $this->logCheckoutPaymentEvent('error', 'checkout.gateway.qr_order_result_unknown', [
                'order_id' => $order->id, 'attempt_id' => $attempt->id,
                'gateway' => 'mercadopago_qr_orders', 'exception_class' => $exception::class,
            ]);

            return $this->result($attempt->refresh(), 'gateway_result_unknown', 'A order Pix exige conciliação antes de tentar novamente.', 503);
        }

        return $this->applyQrOrder($order, $attempt, $gatewayOrder);
    }

    /** @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool}|null */
    private function reconcileExpiredQrAttempt(DirectBookingOrder $order): ?array
    {
        $attempt = $order->paymentAttempts()
            ->where('gateway_provider', 'mercadopago_qr_orders')
            ->whereIn('status', ['processing', 'pending', 'in_process', 'unknown'])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if ($attempt === null) {
            return null;
        }

        if (! is_string($attempt->gateway_order_id) || trim($attempt->gateway_order_id) === '') {
            return $this->result($attempt, 'gateway_result_unknown', 'Não foi possível confirmar a situação do Pix anterior. Nenhuma nova cobrança foi iniciada.', 503);
        }

        try {
            $result = $this->reconcileGatewayOrder($attempt->gateway_order_id);
        } catch (Throwable) {
            return $this->result($attempt->refresh(), 'gateway_result_unknown', 'Não foi possível confirmar a situação do Pix anterior. Nenhuma nova cobrança foi iniciada.', 503);
        }

        $attempt->refresh();
        if (in_array($attempt->status, ['expired', 'cancelled'], true)) {
            return null;
        }

        if ($attempt->status === 'pending') {
            return $this->result($attempt, 'pix_order_still_active', 'O Mercado Pago ainda informa o Pix anterior como ativo. Não gerei outra cobrança. Atualize a situação em instantes e tente novamente.', 409);
        }

        return $result;
    }

    /** @param array<string, mixed> $gatewayOrder
     * @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool}
     */
    private function applyQrOrder(DirectBookingOrder $order, DirectBookingPaymentAttempt $attempt, array $gatewayOrder): array
    {
        $approvedAt = null;
        if (($gatewayOrder['status'] ?? null) === 'processed' && ($gatewayOrder['status_detail'] ?? null) === 'accredited') {
            $orderMethod = data_get($gatewayOrder, 'transactions.payments.0.payment_method.id');
            $reference = data_get($gatewayOrder, 'transactions.payments.0.reference_id');
            if (! is_string($reference) && ! is_int($reference)) {
                return $this->result($attempt, 'gateway_payment_time_unavailable', 'O horário do pagamento requer conferência.', 503);
            }
            $reference = (string) $reference;
            try {
                $payment = $this->mercadoPagoQrOrders->getPaymentForApprovalTime($reference);
                $date = $this->parseDate($payment['date_approved'] ?? null);
                if ((string) ($payment['id'] ?? '') !== $reference || ($payment['status'] ?? null) !== 'approved'
                    || ($payment['status_detail'] ?? null) !== 'accredited'
                    || ! in_array($orderMethod, ['pix', 'account_money'], true)
                    || ($payment['payment_method_id'] ?? null) !== $orderMethod
                    || ($payment['currency_id'] ?? null) !== 'BRL' || ! is_string($attempt->gateway_merchant_id)
                    || (string) ($payment['collector_id'] ?? '') !== $attempt->gateway_merchant_id
                    || ($payment['external_reference'] ?? null) !== $order->id
                    || MoneyAmount::toCents($payment['transaction_amount'] ?? null) !== MoneyAmount::toCents($attempt->amount)
                    || $date === null || $date->isFuture()) {
                    return $this->result($attempt, 'gateway_payment_time_mismatch', 'O horário ou os dados do pagamento exigem conferência.', 503);
                }
                $approvedAt = $date->toISOString();
            } catch (Throwable) {
                return $this->result($attempt, 'gateway_payment_time_unavailable', 'O horário do pagamento requer conferência.', 503);
            }
        }

        $apply = function () use ($order, $attempt, $gatewayOrder, $approvedAt): array {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $lockedAttempt = DirectBookingPaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);

            return $this->applyLockedQrOrder($lockedOrder, $lockedAttempt, $gatewayOrder, $approvedAt);
        };
        if ($order->origin === 'stays_existing' && in_array($gatewayOrder['status'] ?? null, ['expired', 'canceled'], true)) {
            $canonical = $this->reconciliationReservationId($attempt);
            if ($canonical === null) {
                return $this->result($attempt, 'existing_reservation_unverified', 'A identidade da reserva precisa ser conferida.', 409);
            }

            return app(ExistingReservationPaymentLock::class)->synchronized($canonical, $apply);
        }

        return DB::transaction($apply);
    }

    /** @param array<string, mixed> $gatewayOrder
     * @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool}
     */
    private function applyLockedQrOrder(DirectBookingOrder $order, DirectBookingPaymentAttempt $attempt, array $gatewayOrder, ?string $approvedAt): array
    {
        $transactions = data_get($gatewayOrder, 'transactions.payments', []);
        $transaction = is_array($transactions) && count($transactions) === 1 && is_array($transactions[0]) ? $transactions[0] : [];
        $orderId = $gatewayOrder['id'] ?? null;
        $payment = $transaction;
        $isCredited = ($gatewayOrder['type'] ?? null) === 'qr'
            && ($gatewayOrder['status'] ?? null) === 'processed'
            && ($gatewayOrder['status_detail'] ?? null) === 'accredited'
            && ($transaction['status'] ?? null) === 'processed'
            && ($transaction['status_detail'] ?? null) === 'accredited'
            && in_array(data_get($transaction, 'payment_method.id'), ['pix', 'account_money'], true)
            && MoneyAmount::toCents($gatewayOrder['total_paid_amount'] ?? null) === MoneyAmount::toCents($attempt->amount)
            && MoneyAmount::toCents($transaction['paid_amount'] ?? null) === MoneyAmount::toCents($attempt->amount);
        $copyPaste = data_get($gatewayOrder, 'type_response.qr_data');
        $status = $isCredited ? 'approved' : match ($gatewayOrder['status'] ?? null) {
            'created' => 'pending', 'canceled' => 'cancelled', 'expired' => 'expired', 'refunded' => 'refunded', default => 'unknown',
        };
        $normalized = [
            'id' => is_string($payment['id'] ?? null) ? $payment['id'] : $orderId,
            'status' => $status,
            'status_detail' => $gatewayOrder['status_detail'] ?? null,
            'transaction_amount' => $payment['amount'] ?? $gatewayOrder['total_amount'] ?? null,
            'currency_id' => 'BRL',
            'external_reference' => $gatewayOrder['external_reference'] ?? null,
            'payment_method_id' => $isCredited ? 'pix' : data_get($payment, 'payment_method.id'),
            'payment_method_detail' => data_get($payment, 'payment_method.id'),
            'date_last_updated' => $gatewayOrder['last_updated_date'] ?? $gatewayOrder['created_date'] ?? null,
            'date_approved' => $approvedAt,
            'date_of_expiration' => $attempt->expires_at?->toISOString(),
            'point_of_interaction' => ['transaction_data' => ['qr_code' => is_string($copyPaste) ? $copyPaste : null]],
        ];
        if (! is_string($orderId) || ! preg_match('/^ORD[A-Za-z0-9]+$/D', $orderId)
            || ($attempt->gateway_order_id !== null && ! hash_equals($attempt->gateway_order_id, $orderId))
            || ! is_string($gatewayOrder['external_reference'] ?? null)
            || ($gatewayOrder['type'] ?? null) !== 'qr'
            || ! hash_equals($order->id, $gatewayOrder['external_reference'])
            || ! is_string($attempt->gateway_merchant_id)
            || ! is_string($gatewayOrder['user_id'] ?? null)
            || ! hash_equals($attempt->gateway_merchant_id, $gatewayOrder['user_id'])
            || ! is_string(data_get($gatewayOrder, 'config.qr.external_pos_id'))
            || ! hash_equals((string) config('services.mercadopago_site_pix.pos_external_id'), data_get($gatewayOrder, 'config.qr.external_pos_id'))
            || MoneyAmount::toCents($gatewayOrder['total_amount'] ?? null) !== MoneyAmount::toCents($attempt->amount)
            || ($status === 'pending'
                && (! is_string($copyPaste) || trim($copyPaste) === ''))) {
            return $this->result($attempt, 'gateway_order_mismatch', 'A resposta da order QR não corresponde à cobrança esperada.', 503);
        }
        if (in_array($status, ['pending', 'expired', 'cancelled'], true)
            && (in_array($attempt->gateway_status, ['approved', 'refunded', 'charged_back'], true)
                || in_array($order->payment_status, ['approved', 'refunded', 'charged_back'], true))) {
            return $this->result($attempt, $attempt->status, $this->paymentMessage($attempt->status), 200);
        }
        if ($status === 'pending') {
            if (MoneyAmount::toCents($payment['amount'] ?? null) !== MoneyAmount::toCents($attempt->amount)
                || (data_get($payment, 'payment_method.id') !== null
                    && data_get($payment, 'payment_method.id') !== 'pix')) {
                return $this->result($attempt, 'gateway_order_mismatch', 'A transação Pix não corresponde ao valor esperado.', 503);
            }
            $attempt->forceFill(['gateway_order_id' => $orderId, 'gateway_payment_id' => is_string($payment['id'] ?? null) ? $payment['id'] : null,
                'pix_copy_paste' => $copyPaste, 'status' => 'pending', 'gateway_status' => 'created',
                'gateway_status_detail' => $gatewayOrder['status_detail'] ?? null])->save();

            return $this->result($attempt->refresh(), 'pending', $this->paymentMessage('pending'), 201);
        }

        if ($order->origin === 'stays_existing' && in_array($status, ['expired', 'cancelled'], true)
            && (! is_array($transactions) || count($transactions) !== 1 || ! is_array($transaction)
                || MoneyAmount::toCents($gatewayOrder['total_paid_amount'] ?? null) !== 0
                || MoneyAmount::toCents($transaction['paid_amount'] ?? null) !== 0
                || ($transaction['status'] ?? null) === 'processed'
                || ($transaction['status_detail'] ?? null) === 'accredited')) {
            return $this->result($attempt, 'gateway_order_mismatch', 'A situação do Pix exige conferência antes de outra cobrança.', 503);
        }
        if ($status === 'expired') {
            $attempt->forceFill(['gateway_order_id' => $orderId, 'status' => 'expired', 'gateway_status' => 'expired',
                'gateway_status_detail' => $gatewayOrder['status_detail'] ?? null, 'pix_copy_paste' => null])->save();
            $order->forceFill(['payment_status' => 'expired'])->save();
            if ($order->origin === 'stays_existing') {
                app(ExistingReservationPaymentCycleRegistry::class)->closeCancelledOrExpired($order, $attempt);
            }

            return $this->result($attempt->refresh(), 'expired', $this->paymentMessage('expired'), 200);
        }
        if ($status === 'cancelled') {
            $attempt->forceFill(['gateway_order_id' => $orderId, 'status' => 'cancelled', 'gateway_status' => 'cancelled',
                'gateway_status_detail' => $gatewayOrder['status_detail'] ?? null, 'pix_copy_paste' => null])->save();
            $order->forceFill(['payment_status' => 'cancelled'])->save();
            if ($order->origin === 'stays_existing') {
                app(ExistingReservationPaymentCycleRegistry::class)->closeCancelledOrExpired($order, $attempt);
            }

            return $this->result($attempt->refresh(), 'cancelled', $this->paymentMessage('cancelled'), 200);
        }
        if ($status === 'refunded') {
            $attempt->forceFill(['gateway_order_id' => $orderId, 'status' => 'attention_required', 'gateway_status' => 'refunded',
                'gateway_status_detail' => $gatewayOrder['status_detail'] ?? null, 'pix_copy_paste' => null,
                'error_code' => 'gateway_refund_reported'])->save();
            $this->markOrderForAttention($order, 'gateway_refund_reported');

            return $this->result($attempt->refresh(), 'attention_required', $this->paymentMessage('attention_required'), 200);
        }

        $result = $this->applyGatewayPayment($order, $attempt, $normalized);

        return $result;
    }

    /** @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool, gatewayStatus: string|null} */
    public function reconcileGatewayOrder(string $gatewayOrderId): array
    {
        $attempt = DirectBookingPaymentAttempt::query()->where('gateway_order_id', $gatewayOrderId)->first();
        if ($attempt === null || $attempt->gateway_provider !== 'mercadopago_qr_orders') {
            throw new \RuntimeException('The QR order does not match a persisted payment attempt.');
        }
        $order = $this->mercadoPagoQrOrders->getOrder($gatewayOrderId);
        $result = $this->applyQrOrder($attempt->order, $attempt, $order);
        $result['gatewayStatus'] = is_string($order['status'] ?? null) ? $order['status'] : null;

        return $result;
    }

    public function reconcileQrWebhook(DirectBookingPaymentWebhook $webhook): array
    {
        if ($webhook->gateway_provider !== 'mercadopago_qr_orders' || ! is_string($webhook->gateway_order_id)) {
            throw new \RuntimeException('The webhook is not a QR Orders notification.');
        }

        return $this->reconcileGatewayOrder($webhook->gateway_order_id);
    }

    /** @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool, gatewayStatus: string|null} */
    public function reconcileGatewayPayment(string $gatewayPaymentId): array
    {
        $persistedAttempt = DirectBookingPaymentAttempt::query()
            ->where('gateway_payment_id', $gatewayPaymentId)
            ->first();
        if (CieloDirectConfiguration::isProvider($persistedAttempt?->gateway_provider)) {
            return $this->cieloPayments->reconcilePaymentId($gatewayPaymentId);
        }
        if ($persistedAttempt !== null && $persistedAttempt->gateway_provider !== 'mercadopago') {
            $persistedAttempt->forceFill([
                'status' => 'attention_required',
                'error_code' => 'unknown_gateway_provider',
            ])->save();
            $this->markOrderForAttention($persistedAttempt->order, 'unknown_gateway_provider');

            return $this->result($persistedAttempt->refresh(), 'unknown_gateway_provider', 'O provedor desta tentativa não é reconhecido e precisa de conferência manual.', 503);
        }

        $gatewayPayment = $this->mercadoPago->getPayment($gatewayPaymentId);
        $attempt = DirectBookingPaymentAttempt::query()
            ->where('gateway_payment_id', $gatewayPaymentId)
            ->where('gateway_provider', 'mercadopago')
            ->first();

        if ($attempt === null && is_string($gatewayPayment['external_reference'] ?? null)) {
            $unlinkedAttempts = DirectBookingPaymentAttempt::query()
                ->where('direct_booking_order_id', $gatewayPayment['external_reference'])
                ->where('gateway_provider', 'mercadopago')
                ->whereNull('gateway_payment_id')
                ->whereIn('status', ['processing', 'pending', 'in_process', 'unknown'])
                ->limit(2)
                ->get();

            if ($unlinkedAttempts->count() === 1) {
                $attempt = $unlinkedAttempts->first();
            }
        }

        if ($attempt === null) {
            throw new \RuntimeException('The payment notification does not match a persisted payment attempt yet.');
        }

        $result = $this->applyGatewayPayment($attempt->order, $attempt, $gatewayPayment);
        $result['gatewayStatus'] = is_string($gatewayPayment['status'] ?? null)
            ? $gatewayPayment['status']
            : null;

        return $result;
    }

    public function reconcileCieloPaymentId(string $gatewayPaymentId): array
    {
        return $this->cieloPayments->reconcilePaymentId($gatewayPaymentId);
    }

    public function reconcileAttempt(DirectBookingPaymentAttempt $attempt): array
    {
        if (CieloDirectConfiguration::isProvider($attempt->gateway_provider)) {
            return $this->cieloPayments->reconcileAttempt($attempt);
        }

        if ($attempt->gateway_provider === 'mercadopago_qr_orders') {
            if ($attempt->gateway_order_id !== null) {
                return $this->reconcileGatewayOrder((string) $attempt->gateway_order_id);
            }
            if ($attempt->gateway_submission_started_at === null) {
                return ['status' => $this->markUnsubmittedAttemptRetryable($attempt) ? 200 : 503];
            }

            return $this->replayQrOrderSubmission($attempt);
        }

        if ($attempt->gateway_provider !== 'mercadopago') {
            $attempt->forceFill([
                'status' => 'attention_required',
                'error_code' => 'unknown_gateway_provider',
            ])->save();
            $this->markOrderForAttention($attempt->order, 'unknown_gateway_provider');

            return ['status' => 503];
        }

        if ($attempt->gateway_payment_id !== null) {
            return $this->reconcileGatewayPayment((string) $attempt->gateway_payment_id);
        }

        return ['status' => $this->markUnsubmittedAttemptRetryable($attempt) ? 200 : 503];
    }

    /** @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool} */
    private function replayQrOrderSubmission(DirectBookingPaymentAttempt $attempt): array
    {
        if (! in_array($attempt->status, ['processing', 'unknown'], true)
            || ! is_string($attempt->gateway_idempotency_key) || trim($attempt->gateway_idempotency_key) === '') {
            return $this->result($attempt, 'gateway_result_unknown', 'A tentativa QR Orders exige conferência operacional.', 503);
        }
        try {
            $created = $this->mercadoPagoQrOrders->createOrder($attempt->order, (string) $attempt->gateway_idempotency_key);
            $orderId = $created['id'] ?? null;
            if (! is_string($orderId) || ! preg_match('/^ORD[A-Za-z0-9]+$/D', $orderId)) {
                throw new \RuntimeException('Mercado Pago did not return a valid QR order identifier.');
            }
            DB::transaction(function () use ($attempt, $orderId): void {
                $locked = DirectBookingPaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
                if ($locked->gateway_order_id !== null && $locked->gateway_order_id !== $orderId) {
                    throw new \RuntimeException('Mercado Pago returned conflicting QR order identifiers.');
                }
                $locked->gateway_order_id = $orderId;
                $locked->save();
            });

            return $this->applyQrOrder($attempt->order, $attempt->refresh(), $this->mercadoPagoQrOrders->getOrder($orderId));
        } catch (Throwable $exception) {
            $this->logCheckoutPaymentEvent('warning', 'checkout.gateway.qr_order_replay_failed', [
                'order_id' => $attempt->direct_booking_order_id, 'attempt_id' => $attempt->id,
                'gateway' => 'mercadopago_qr_orders', 'exception_class' => $exception::class,
            ]);

            return $this->result($attempt->refresh(), 'gateway_result_unknown', 'A order Pix permanece em conciliação.', 503, replayed: true);
        }
    }

    /** @return array{processed: int, attention: int} */
    public function recoverPendingPayments(): array
    {
        $this->purgeExpiredPixInstructions();

        $hasMercadoPagoCredentials = is_string(config('services.mercadopago.access_token'))
            && trim((string) config('services.mercadopago.access_token')) !== '';
        $hasQrOrderCredentials = config('services.mercadopago_site_pix.enabled')
            && is_string(config('services.mercadopago_site_pix.access_token'))
            && trim((string) config('services.mercadopago_site_pix.access_token')) !== '';

        $staleBefore = now()->subSeconds(max(60, (int) config('direct-booking.payment_reconciliation_interval_seconds', 300)));
        $settledPaymentStaleBefore = now()->subSeconds(max(
            3600,
            (int) config('direct-booking.settled_payment_reconciliation_interval_seconds', 86400),
        ));
        $attempts = DirectBookingPaymentAttempt::query()
            ->whereHas('order', fn ($order) => $order->where(fn ($history) => $history
                ->whereNull('operational_events')
                ->orWhereRaw('length(CAST(operational_events AS TEXT)) <= ?', [DirectBookingOrder::MAX_RECOVERY_EVENT_BYTES])))
            ->where(function ($query) use ($staleBefore, $settledPaymentStaleBefore): void {
                $query->where(function ($query) use ($staleBefore): void {
                    $query->whereIn('status', ['processing', 'pending', 'in_process', 'unknown'])
                        ->where(function ($query) use ($staleBefore): void {
                            $query->where(function ($query) use ($staleBefore): void {
                                $query->where(fn ($identifier) => $identifier->whereNotNull('gateway_payment_id')->orWhereNotNull('gateway_order_id'))
                                    ->where('updated_at', '<=', $staleBefore);
                            })->orWhere(function ($query) use ($staleBefore): void {
                                $query->whereNull('gateway_payment_id')->whereNull('gateway_order_id')
                                    ->whereNotNull('gateway_submission_started_at')
                                    ->where('gateway_submission_started_at', '<=', $staleBefore);
                            })->orWhere(function ($query) use ($staleBefore): void {
                                $query->where('status', 'processing')
                                    ->whereNull('gateway_payment_id')->whereNull('gateway_order_id')
                                    ->whereNull('gateway_submission_started_at')
                                    ->where('updated_at', '<=', $staleBefore);
                            });
                        });
                })->orWhere(function ($query) use ($staleBefore): void {
                    $query->where('status', 'attention_required')
                        ->where('payment_method', 'card')
                        ->where('error_code', 'gateway_fraud_analysis_requires_review')
                        ->where(fn ($identifier) => $identifier->whereNotNull('gateway_payment_id')->orWhereNotNull('gateway_order_id'))
                        ->where('updated_at', '<=', $staleBefore);
                })->orWhere(function ($query) use ($settledPaymentStaleBefore): void {
                    $query->whereIn('status', ['approved', 'attention_required'])
                        ->whereIn('gateway_status', ['approved', 'refunded', 'charged_back', 'captured', 'authorized'])
                        ->where(fn ($identifier) => $identifier->whereNotNull('gateway_payment_id')->orWhereNotNull('gateway_order_id'))
                        ->where('updated_at', '<=', $settledPaymentStaleBefore);
                });
            })
            ->orderBy('updated_at')
            ->orderBy('id')
            ->limit(20)
            ->get();

        $processed = 0;
        $attention = 0;
        foreach ($attempts as $attempt) {
            try {
                if (CieloDirectConfiguration::isProvider($attempt->gateway_provider)) {
                    $result = $this->cieloPayments->reconcileAttempt($attempt);
                } elseif ($attempt->gateway_provider === 'mercadopago_qr_orders') {
                    if (! $hasQrOrderCredentials) {
                        continue;
                    }
                    $result = $this->reconcileAttempt($attempt);
                } elseif (! in_array($attempt->gateway_provider, ['mercadopago', 'mercadopago_qr_orders'], true)) {
                    $attempt->forceFill([
                        'status' => 'attention_required',
                        'error_code' => 'unknown_gateway_provider',
                    ])->save();
                    $this->markOrderForAttention($attempt->order, 'unknown_gateway_provider');
                    $result = ['status' => 503];
                } elseif ($attempt->gateway_provider === 'mercadopago' && ! $hasMercadoPagoCredentials) {
                    continue;
                } elseif ($attempt->gateway_provider === 'mercadopago_qr_orders' && $attempt->gateway_order_id !== null) {
                    $result = $this->reconcileGatewayOrder((string) $attempt->gateway_order_id);
                } elseif ($attempt->gateway_payment_id !== null) {
                    $result = $this->reconcileGatewayPayment((string) $attempt->gateway_payment_id);
                } elseif ($attempt->gateway_submission_started_at === null) {
                    $result = ['status' => $this->markUnsubmittedAttemptRetryable($attempt) ? 200 : 503];
                } else {
                    $result = $this->replayUnknownGatewaySubmission($attempt, $staleBefore);
                }
                $processed++;
                if ($result['status'] >= 500) {
                    $attention++;
                }
            } catch (Throwable $exception) {
                Log::warning('checkout.payment.recovery_failed', [
                    'attempt_id' => $attempt->id,
                    'order_id' => $attempt->direct_booking_order_id,
                    'gateway' => $attempt->gateway_provider,
                    'exception_class' => $exception::class,
                ]);
                $attempt->forceFill([
                    'updated_at' => now(),
                    'gateway_submission_started_at' => $attempt->gateway_payment_id === null ? now() : $attempt->gateway_submission_started_at,
                ])->save();
                $processed++;
                $attention++;
            }
        }

        $recoverableWebhookProviders = [];
        foreach (['mercadopago', 'mercadopago_qr_orders', $this->cieloConfiguration->provider()] as $provider) {
            $queueConfig = CieloDirectConfiguration::isProvider($provider)
                ? ($provider === 'cielo' ? 'services.cielo.production.webhook_queue_connection' : 'services.cielo.webhook_queue_connection')
                : ($provider === 'mercadopago_qr_orders' ? 'services.mercadopago_site_pix.webhook_queue_connection' : 'services.mercadopago.webhook_queue_connection');
            $connection = (string) config($queueConfig, 'database');
            if ($connection !== 'sync' && config("queue.connections.{$connection}")) {
                $recoverableWebhookProviders[$provider] = $connection;
            }
        }

        if ($recoverableWebhookProviders !== []) {
            $staleWebhookBefore = now()->subSeconds(max(
                600,
                (int) config('direct-booking.payment_reconciliation_interval_seconds', 300) * 2,
            ));
            $recoverableWebhookStatuses = ['received', 'retrying', 'failed', 'queued', 'processing'];
            $staleWebhooks = DirectBookingPaymentWebhook::query()
                ->whereIn('status', $recoverableWebhookStatuses)
                ->whereIn('gateway_provider', array_keys($recoverableWebhookProviders))
                ->where('reconciliation_attempts', '<', ReconcileMercadoPagoPayment::MAX_RECONCILIATION_ATTEMPTS)
                ->where('updated_at', '<=', $staleWebhookBefore)
                ->orderBy('updated_at')
                ->orderBy('id')
                ->limit(20)
                ->get();

            foreach ($staleWebhooks as $webhook) {
                try {
                    $connection = $recoverableWebhookProviders[$webhook->gateway_provider] ?? null;
                    if ($connection === null) {
                        continue;
                    }

                    $claim = DB::transaction(function () use ($webhook, $recoverableWebhookStatuses, $staleWebhookBefore): ?string {
                        $lockedWebhook = DirectBookingPaymentWebhook::query()->lockForUpdate()->findOrFail($webhook->id);
                        $updatedAt = $lockedWebhook->updated_at;
                        if (! in_array($lockedWebhook->status, $recoverableWebhookStatuses, true)
                            || $lockedWebhook->reconciliation_attempts >= ($lockedWebhook->gateway_provider === 'mercadopago_qr_orders'
                                ? ReconcileMercadoPagoQrOrder::MAX_RECONCILIATION_ATTEMPTS
                                : ReconcileMercadoPagoPayment::MAX_RECONCILIATION_ATTEMPTS)
                            || $updatedAt === null
                            || $updatedAt->greaterThan($staleWebhookBefore)) {
                            return null;
                        }

                        $lockedWebhook->forceFill([
                            'status' => 'queued',
                            'error_code' => null,
                        ])->save();

                        return 'queued';
                    });

                    if ($claim !== 'queued') {
                        continue;
                    }

                    if (CieloDirectConfiguration::isProvider($webhook->gateway_provider)) {
                        ReconcileCieloPaymentWebhook::dispatch($webhook->id)->onConnection($connection);
                    } elseif ($webhook->gateway_provider === 'mercadopago_qr_orders') {
                        ReconcileMercadoPagoQrOrder::dispatch($webhook->id)->onConnection($connection);
                    } else {
                        ReconcileMercadoPagoPayment::dispatch($webhook->id)->onConnection($connection);
                    }
                    $processed++;
                } catch (Throwable $exception) {
                    Log::warning('checkout.webhook.recovery_failed', [
                        'webhook_id' => $webhook->id,
                        'gateway' => $webhook->gateway_provider,
                        'exception_class' => $exception::class,
                    ]);
                    $attention++;
                }
            }
        }

        return compact('processed', 'attention');
    }

    private function purgeExpiredPixInstructions(): void
    {
        DirectBookingPaymentAttempt::query()
            ->where('payment_method', 'pix')
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->where(function ($query): void {
                $query->whereNotNull('pix_copy_paste')
                    ->orWhereNotNull('pix_qr_code_base64')
                    ->orWhereNotNull('gateway_retry_payload');
            })
            ->update([
                'pix_copy_paste' => null,
                'pix_qr_code_base64' => null,
                'gateway_retry_payload' => null,
                'updated_at' => now(),
            ]);

        DirectBookingOrder::query()
            ->whereNotNull('payment_expires_at')
            ->where('payment_expires_at', '<=', now())
            ->whereNotNull('payment_qr_code')
            ->update([
                'payment_qr_code' => null,
                'updated_at' => now(),
            ]);
    }

    private function claimInitialGatewaySubmission(DirectBookingPaymentAttempt $attempt): bool
    {
        if (! config('direct-booking.enabled', false)
            || ! config('direct-booking.payments_enabled', false)
            || ! config('direct-booking.confirmation_enabled', false)
            || ! $this->livePaymentsAreAuthorized()) {
            return false;
        }

        return DB::transaction(function () use ($attempt): bool {
            $lockedAttempt = DirectBookingPaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($lockedAttempt->status !== 'processing'
                || $lockedAttempt->gateway_payment_id !== null || $lockedAttempt->gateway_order_id !== null
                || $lockedAttempt->gateway_submission_started_at !== null) {
                return false;
            }

            $lockedAttempt->gateway_submission_started_at = now();
            $lockedAttempt->gateway_submission_count++;
            $lockedAttempt->save();

            return true;
        });
    }

    private function markUnsubmittedAttemptRetryable(DirectBookingPaymentAttempt $attempt): bool
    {
        return DB::transaction(function () use ($attempt): bool {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($attempt->direct_booking_order_id);
            $lockedAttempt = DirectBookingPaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($lockedAttempt->direct_booking_order_id !== $lockedOrder->id) {
                return false;
            }

            if ($lockedAttempt->status !== 'processing'
                || $lockedAttempt->gateway_payment_id !== null || $lockedAttempt->gateway_order_id !== null
                || $lockedAttempt->gateway_submission_started_at !== null
                || $lockedOrder->payment_status !== 'pending') {
                return false;
            }

            $lockedAttempt->forceFill(['status' => 'cancelled', 'error_code' => 'gateway_submission_not_started'])->save();
            $lockedOrder->payment_status = 'cancelled';
            if (in_array($lockedOrder->status, [DirectBookingOrderStatus::PagamentoPendente, DirectBookingOrderStatus::AtencaoOperacional], true)) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::PagamentoRecusado, ['source' => 'gateway_submission_not_started']);
            }
            $lockedOrder->save();

            return true;
        });
    }

    /** @return array{claimed: bool, order: DirectBookingOrder, payload: array<string, mixed>|null} */
    private function claimUnknownPixGatewayRetry(DirectBookingPaymentAttempt $attempt, Carbon $staleBefore): array
    {
        $serializeReservation = app(ReservationCoordinationMode::class)->isRequired($attempt->order);
        $canonicalId = $serializeReservation ? $this->reconciliationReservationId($attempt) : null;
        if ($serializeReservation && $canonicalId === null) {
            return ['claimed' => false, 'order' => $attempt->order, 'payload' => null];
        }

        $claim = function () use ($attempt, $staleBefore, $serializeReservation, $canonicalId): array {
            $order = DirectBookingOrder::query()->lockForUpdate()->findOrFail($attempt->direct_booking_order_id);
            $lockedAttempt = DirectBookingPaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($lockedAttempt->direct_booking_order_id !== $order->id
                || ($serializeReservation && ($lockedAttempt->stays_reservation_canonical_id !== $canonicalId
                    || app(ReservationReleaseGuard::class)->paymentBlocked($canonicalId)))) {
                return ['claimed' => false, 'order' => $order, 'payload' => null];
            }

            $retryPayload = $lockedAttempt->gateway_retry_payload;
            $isStale = $lockedAttempt->gateway_submission_started_at !== null
                && $lockedAttempt->gateway_submission_started_at->lessThanOrEqualTo($staleBefore);
            if (! $isStale || $lockedAttempt->gateway_payment_id !== null
                || ! in_array($lockedAttempt->status, ['processing', 'pending', 'in_process', 'unknown'], true)) {
                return ['claimed' => false, 'order' => $order, 'payload' => null];
            }

            if ($lockedAttempt->gateway_idempotency_key === null) {
                $lockedAttempt->forceFill(['status' => 'attention_required', 'error_code' => 'gateway_idempotency_key_missing'])->save();

                return ['claimed' => false, 'order' => $order, 'payload' => null];
            }

            if ($lockedAttempt->gateway_submission_count >= 3) {
                $lockedAttempt->forceFill(['status' => 'attention_required', 'error_code' => 'gateway_retry_limit_reached'])->save();

                return ['claimed' => false, 'order' => $order, 'payload' => null];
            }

            if ($lockedAttempt->payment_method !== 'pix') {
                $lockedAttempt->forceFill(['status' => 'attention_required', 'error_code' => 'card_token_not_retained'])->save();

                return ['claimed' => false, 'order' => $order, 'payload' => null];
            }

            if (! config('direct-booking.enabled', false)
                || ! config('direct-booking.payments_enabled', false)
                || ! config('direct-booking.confirmation_enabled', false)
                || ! $this->livePaymentsAreAuthorized()) {
                $lockedAttempt->forceFill(['status' => 'attention_required', 'error_code' => 'gateway_retry_disabled'])->save();

                return ['claimed' => false, 'order' => $order, 'payload' => null];
            }

            if (! in_array($order->status, [DirectBookingOrderStatus::PagamentoPendente, DirectBookingOrderStatus::AtencaoOperacional], true)
                || ! in_array($order->payment_status, ['pending', 'unknown'], true)
                || $order->expires_at === null
                || $order->expires_at->isPast()) {
                $lockedAttempt->forceFill(['status' => 'attention_required', 'error_code' => 'gateway_submission_requires_review'])->save();

                return ['claimed' => false, 'order' => $order, 'payload' => null];
            }

            if (! is_array($retryPayload)
                || ! is_array($retryPayload['paymentMethodData'] ?? null)
                || ! is_array($retryPayload['additionalData'] ?? null)) {
                $lockedAttempt->forceFill(['status' => 'attention_required', 'error_code' => 'gateway_retry_payload_missing'])->save();

                return ['claimed' => false, 'order' => $order, 'payload' => null];
            }

            $lockedAttempt->gateway_submission_started_at = now();
            $lockedAttempt->gateway_submission_count++;
            $lockedAttempt->save();

            return ['claimed' => true, 'order' => $order, 'payload' => $retryPayload];
        };

        return $serializeReservation
            ? app(ExistingReservationPaymentLock::class)->synchronized($canonicalId, $claim)
            : DB::transaction($claim);
    }

    /** @return array{status: int} */
    private function replayUnknownGatewaySubmission(DirectBookingPaymentAttempt $attempt, Carbon $staleBefore): array
    {
        $claim = $this->claimUnknownPixGatewayRetry($attempt, $staleBefore);
        if (! $claim['claimed']) {
            if ($attempt->fresh()?->status === 'attention_required') {
                $this->markOrderForAttention($claim['order'], (string) ($attempt->fresh()?->error_code ?? 'gateway_submission_requires_review'));
            }

            return ['status' => 503];
        }

        $order = $claim['order'];
        if (! is_array($claim['payload'])) {
            $attempt->forceFill(['status' => 'attention_required', 'error_code' => 'gateway_retry_payload_missing'])->save();
            $this->markOrderForAttention($order, 'gateway_retry_payload_missing');

            return ['status' => 503];
        }

        $retryPayload = $claim['payload'];

        try {
            $createdPayment = $this->mercadoPago->createPayment(
                (string) $attempt->amount,
                $order->id,
                (string) $attempt->gateway_idempotency_key,
                $retryPayload['paymentMethodData'],
                $retryPayload['additionalData'],
            );
            $gatewayId = $createdPayment['id'] ?? null;
            if (! $this->isValidGatewayPaymentId($gatewayId)) {
                throw new \RuntimeException('Mercado Pago did not return a valid payment identifier.');
            }

            if (! $this->persistGatewayPaymentId($attempt, (string) $gatewayId)) {
                $this->markOrderForAttention($order, 'gateway_payment_id_conflict');

                return ['status' => 503];
            }

            return $this->applyGatewayPayment($order, $attempt, $this->mercadoPago->getPayment($gatewayId));
        } catch (Throwable) {
            if (app(ReservationCoordinationMode::class)->isRequired($attempt->order)) {
                $current = $this->protectSubmissionResult($attempt, function (DirectBookingPaymentAttempt $lockedAttempt, DirectBookingOrder $lockedOrder): void {
                    $lockedAttempt->forceFill(['status' => 'unknown', 'error_code' => 'gateway_result_unknown'])->save();
                    $this->markOrderForAttention($lockedOrder, 'gateway_result_unknown');
                });

                return ['status' => in_array($current->status, ['approved', 'pending', 'in_process', 'rejected', 'cancelled'], true) ? 200 : 503];
            }
            $attempt->forceFill(['status' => 'unknown', 'error_code' => 'gateway_result_unknown'])->save();
            $this->markOrderForAttention($order, 'gateway_result_unknown');

            return ['status' => 503];
        }
    }

    /** @param array<string, mixed> $gatewayPayment
     * @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool}
     */
    private function applyGatewayPayment(DirectBookingOrder $order, DirectBookingPaymentAttempt $attempt, array $gatewayPayment): array
    {
        $gatewayId = $gatewayPayment['id'] ?? null;
        $status = $gatewayPayment['status'] ?? null;
        $amount = $gatewayPayment['transaction_amount'] ?? null;
        $currency = $gatewayPayment['currency_id'] ?? null;
        $externalReference = $gatewayPayment['external_reference'] ?? null;
        $gatewayAmountCents = MoneyAmount::toCents($amount);
        $orderAmountCents = MoneyAmount::toCents($order->quote_total);
        $attemptAmountCents = MoneyAmount::toCents($attempt->amount);
        $validGatewayId = $attempt->gateway_provider === 'mercadopago_qr_orders'
            ? $this->isValidQrOrderPaymentId($gatewayId)
            : ($attempt->gateway_provider === 'cielo_checkout'
            ? (is_string($gatewayId) && preg_match('/^[A-Za-z0-9]{1,32}$/', $gatewayId) === 1)
            : $this->isValidGatewayPaymentId($gatewayId));
        if (! $validGatewayId
            || ! is_string($status)
            || $gatewayAmountCents === null
            || $orderAmountCents === null
            || $attemptAmountCents !== $orderAmountCents
            || $gatewayAmountCents !== $orderAmountCents
            || $currency !== $order->currency
            || $externalReference !== $order->id
            || ! is_string($gatewayPayment['payment_method_id'] ?? null)
            || $gatewayPayment['payment_method_id'] !== $attempt->payment_method_id) {
            if (app(ReservationCoordinationMode::class)->isRequired($order)) {
                $canonicalId = $this->reconciliationReservationId($attempt);
                if ($canonicalId === null) {
                    return $this->result($attempt->fresh(), 'gateway_payment_mismatch', 'O gateway retornou dados inconsistentes. A confirmação exige conferência.', 503);
                }
                $current = $this->protectSubmissionResult($attempt, function (DirectBookingPaymentAttempt $lockedAttempt, DirectBookingOrder $lockedOrder): void {
                    $lockedAttempt->forceFill(['status' => 'attention_required', 'error_code' => 'gateway_payment_mismatch'])->save();
                    $this->markOrderForAttention($lockedOrder, 'gateway_payment_mismatch');
                });

                return $this->result($current, 'gateway_payment_mismatch', 'O gateway retornou dados que não correspondem ao pedido. A confirmação foi interrompida.', 503);
            }
            $attempt->forceFill(['status' => 'attention_required', 'error_code' => 'gateway_payment_mismatch'])->save();
            $this->markOrderForAttention($order, 'gateway_payment_mismatch');

            return $this->result($attempt->refresh(), 'gateway_payment_mismatch', 'O gateway retornou dados que não correspondem ao pedido. A confirmação foi interrompida.', 503);
        }

        $transactionData = data_get($gatewayPayment, 'point_of_interaction.transaction_data', []);
        $expiresAt = $this->parseDate($gatewayPayment['date_of_expiration'] ?? null) ?? $order->expires_at;
        $paidAt = $status === 'approved'
            ? ($this->parseDate($gatewayPayment['date_approved'] ?? null) ?? ($attempt->gateway_provider === 'mercadopago_qr_orders' ? null : now()))
            : null;
        $gatewayUpdatedAt = $this->parseDate($gatewayPayment['date_last_updated'] ?? null);
        $pixInstructionsAreCurrent = $attempt->payment_method === 'pix'
            && in_array($status, ['pending', 'in_process'], true)
            && $expiresAt?->isFuture() === true;
        $attemptStatus = match ($status) {
            'approved' => 'approved',
            'pending' => 'pending',
            'in_process' => 'in_process',
            'rejected' => 'rejected',
            'cancelled' => 'cancelled',
            'refunded', 'charged_back' => 'attention_required',
            default => 'unknown',
        };
        if ($attempt->gateway_provider === 'mercadopago_qr_orders' && $status === 'pending'
            && (! is_string($attempt->pix_copy_paste) || trim($attempt->pix_copy_paste) === '')) {
            return $this->result($attempt, 'gateway_qr_missing', 'A ordem ainda não retornou o Pix copia e cola.', 503);
        }
        $eventSource = match ($attempt->gateway_provider) {
            'cielo_checkout' => 'cielo_checkout_authoritative_lookup',
            'cielo_sandbox', 'cielo' => 'cielo_authoritative_lookup',
            'mercadopago_qr_orders' => 'mercadopago_qr_order_authoritative_lookup',
            default => 'mercadopago_authoritative_lookup',
        };

        $serializeReservation = app(ReservationCoordinationMode::class)->isRequired($order);
        $canonicalId = $serializeReservation ? $this->reconciliationReservationId($attempt) : null;
        if ($serializeReservation && $canonicalId === null) {
            return $this->result($attempt, 'existing_reservation_unverified', 'A reserva exige conferência antes da conciliação.', 503);
        }

        $apply = function () use ($order, $attempt, $gatewayPayment, $gatewayId, $status, $attemptStatus, $expiresAt, $paidAt, $gatewayUpdatedAt, $transactionData, $pixInstructionsAreCurrent, $eventSource, $serializeReservation, $canonicalId): bool {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $lockedAttempt = DirectBookingPaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($serializeReservation && ($lockedOrder->origin !== $order->origin
                || $lockedOrder->stays_reservation_id !== $order->stays_reservation_id
                || $lockedAttempt->direct_booking_order_id !== $lockedOrder->id
                || $lockedAttempt->stays_reservation_canonical_id !== $canonicalId)) {
                throw new \RuntimeException('Reservation payment identity changed during reconciliation.');
            }
            if ($lockedAttempt->gateway_payment_id !== null && $lockedAttempt->gateway_payment_id !== (string) $gatewayId) {
                $preserveOrderStatus = in_array($lockedOrder->status, [
                    DirectBookingOrderStatus::ReembolsoPendente,
                    DirectBookingOrderStatus::Reembolsado,
                    DirectBookingOrderStatus::Contestado,
                    DirectBookingOrderStatus::Concluido,
                ], true);
                if ($lockedOrder->status !== DirectBookingOrderStatus::AtencaoOperacional && ! $preserveOrderStatus) {
                    $lockedOrder->transitionTo(DirectBookingOrderStatus::AtencaoOperacional, [
                        'source' => 'payment_gateway',
                        'code' => 'gateway_payment_id_conflict',
                        'payment_id' => (string) $gatewayId,
                    ]);
                } else {
                    $events = $lockedOrder->operational_events ?? [];
                    $lastEvent = $events[array_key_last($events)] ?? null;
                    if (($lastEvent['code'] ?? null) !== 'gateway_payment_id_conflict' || ($lastEvent['payment_id'] ?? null) !== (string) $gatewayId) {
                        $events[] = [
                            'source' => 'payment_gateway',
                            'code' => 'gateway_payment_id_conflict',
                            'payment_id' => (string) $gatewayId,
                            'status' => $lockedOrder->status->value,
                            'at' => now()->toISOString(),
                        ];
                        $lockedOrder->operational_events = $events;
                    }
                }
                if (! in_array($lockedOrder->payment_status, ['approved', 'refunded', 'charged_back'], true)) {
                    $lockedOrder->payment_status = 'unknown';
                }
                $lockedOrder->save();

                return true;
            }

            $terminalGatewayStatusAdvanced = in_array($lockedAttempt->gateway_status, ['refunded', 'charged_back'], true)
                && in_array($status, ['refunded', 'charged_back'], true)
                && $lockedAttempt->gateway_status !== $status
                && $gatewayUpdatedAt !== null
                && $lockedAttempt->gateway_updated_at !== null
                && $gatewayUpdatedAt->greaterThan($lockedAttempt->gateway_updated_at);
            if (($gatewayUpdatedAt !== null && $lockedAttempt->gateway_updated_at !== null && $gatewayUpdatedAt->lessThan($lockedAttempt->gateway_updated_at))
                || ($this->isGatewayStatusRegression($lockedAttempt->gateway_status, $status) && ! $terminalGatewayStatusAdvanced)) {
                return false;
            }

            $previousGatewayStatus = $lockedAttempt->gateway_status;

            $lockedAttempt->forceFill([
                'gateway_payment_id' => (string) $gatewayId,
                'status' => $attemptStatus,
                'gateway_status' => $status,
                'gateway_status_detail' => $gatewayPayment['status_detail'] ?? null,
                'payment_method_detail' => $gatewayPayment['payment_method_detail'] ?? $gatewayPayment['payment_method_id'] ?? null,
                'expires_at' => $expiresAt,
                'paid_at' => $paidAt,
                'gateway_updated_at' => $gatewayUpdatedAt ?? $lockedAttempt->gateway_updated_at,
                'pix_copy_paste' => $attempt->gateway_provider === 'mercadopago_qr_orders'
                    ? ($pixInstructionsAreCurrent ? $attempt->pix_copy_paste : null)
                    : ($pixInstructionsAreCurrent ? data_get($transactionData, 'qr_code') : null),
                'pix_qr_code_base64' => $pixInstructionsAreCurrent ? data_get($transactionData, 'qr_code_base64') : null,
                'error_code' => $status === 'charged_back' ? 'gateway_chargeback_reported' : null,
            ])->save();

            $lockedOrder->gateway_payment_id = (string) $gatewayId;
            $lockedOrder->payment_status = $status;
            $lockedOrder->payment_amount = $lockedAttempt->amount;
            $lockedOrder->payment_currency = $lockedAttempt->currency;
            $lockedOrder->payment_method = $lockedAttempt->payment_method;
            $lockedOrder->payment_detail = $gatewayPayment['payment_method_detail'] ?? $gatewayPayment['payment_method_id'] ?? null;
            $lockedOrder->payment_status_detail = $gatewayPayment['status_detail'] ?? null;
            $lockedOrder->payment_expires_at = $expiresAt;
            $lockedOrder->payment_qr_code = $pixInstructionsAreCurrent ? data_get($transactionData, 'qr_code') : null;

            if ($status === 'approved') {
                $lockedOrder->paid_at = $paidAt;
                $reservationIsStillValid = $lockedOrder->reservation_status === 'reserved'
                    && $lockedOrder->expires_at !== null
                    && $lockedOrder->expires_at->isFuture();
                if ($reservationIsStillValid && in_array($lockedOrder->status, [
                    DirectBookingOrderStatus::PagamentoPendente,
                    DirectBookingOrderStatus::AtencaoOperacional,
                ], true)) {
                    $lockedOrder->transitionTo(DirectBookingOrderStatus::PagoEmConfirmacao, ['source' => $eventSource, 'payment_id' => (string) $gatewayId]);
                } elseif (! in_array($lockedOrder->status, [
                    DirectBookingOrderStatus::PagoEmConfirmacao,
                    DirectBookingOrderStatus::Confirmado,
                    DirectBookingOrderStatus::CancelamentoSolicitado,
                    DirectBookingOrderStatus::ReembolsoPendente,
                    DirectBookingOrderStatus::Reembolsado,
                    DirectBookingOrderStatus::Contestado,
                    DirectBookingOrderStatus::Concluido,
                ], true)) {
                    $attentionEvent = [
                        'source' => 'late_or_unreserved_payment',
                        'code' => 'payment_approved_after_hold',
                        'payment_id' => (string) $gatewayId,
                    ];
                    if ($lockedOrder->status !== DirectBookingOrderStatus::AtencaoOperacional) {
                        $lockedOrder->transitionTo(DirectBookingOrderStatus::AtencaoOperacional, $attentionEvent);
                    } else {
                        $events = $lockedOrder->operational_events ?? [];
                        $lastEvent = $events[array_key_last($events)] ?? null;
                        if (($lastEvent['code'] ?? null) !== $attentionEvent['code'] || ($lastEvent['payment_id'] ?? null) !== $attentionEvent['payment_id']) {
                            $events[] = [...$attentionEvent, 'status' => DirectBookingOrderStatus::AtencaoOperacional->value, 'at' => now()->toISOString()];
                            $lockedOrder->operational_events = $events;
                        }
                    }
                }
            } elseif ($status === 'refunded'
                && in_array($lockedOrder->status, [DirectBookingOrderStatus::ReembolsoPendente, DirectBookingOrderStatus::Reembolsado], true)) {
                $events = $lockedOrder->operational_events ?? [];
                $staysCancellationVerified = collect($events)->contains(fn (mixed $event): bool => is_array($event)
                    && ($event['code'] ?? null) === 'stays_cancellation_verified');

                if ($lockedOrder->status === DirectBookingOrderStatus::ReembolsoPendente
                    && $lockedOrder->reservation_status === 'canceled'
                    && $staysCancellationVerified) {
                    $lockedOrder->transitionTo(DirectBookingOrderStatus::Reembolsado, [
                        'source' => 'manual_cancellation_steps_verified',
                        'code' => 'stays_cancellation_and_gateway_refund_verified',
                    ]);
                    $events = $lockedOrder->operational_events ?? [];
                }

                $gatewayRefundAlreadyRecorded = collect($events)->contains(fn (mixed $event): bool => is_array($event)
                    && ($event['code'] ?? null) === 'gateway_refund_verified');
                if (! $gatewayRefundAlreadyRecorded) {
                    $events[] = [
                        'source' => $eventSource,
                        'event' => 'gateway_refund_verified',
                        'code' => 'gateway_refund_verified',
                        'payment_id' => (string) $gatewayId,
                        'status' => $lockedOrder->status->value,
                        'at' => now()->toISOString(),
                    ];
                }
                $lockedOrder->operational_events = $events;
            } elseif (in_array($status, ['rejected', 'cancelled'], true) && $lockedOrder->status === DirectBookingOrderStatus::PagamentoPendente) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::PagamentoRecusado, ['source' => $eventSource, 'payment_id' => (string) $gatewayId]);
            } elseif ($status === 'charged_back' && $lockedOrder->status !== DirectBookingOrderStatus::Contestado) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::Contestado, [
                    'source' => $eventSource,
                    'code' => 'gateway_chargeback_reported',
                    'payment_id' => (string) $gatewayId,
                ]);
            } elseif ($attemptStatus === 'unknown' || ($attemptStatus === 'attention_required' && $status !== 'charged_back')) {
                $preserveOrderStatus = in_array($lockedOrder->status, [
                    DirectBookingOrderStatus::ReembolsoPendente,
                    DirectBookingOrderStatus::Reembolsado,
                    DirectBookingOrderStatus::Contestado,
                    DirectBookingOrderStatus::Concluido,
                ], true);
                if ($lockedOrder->status !== DirectBookingOrderStatus::AtencaoOperacional && ! $preserveOrderStatus) {
                    $lockedOrder->transitionTo(DirectBookingOrderStatus::AtencaoOperacional, ['source' => $eventSource, 'payment_id' => (string) $gatewayId]);
                } elseif ($preserveOrderStatus) {
                    $events = $lockedOrder->operational_events ?? [];
                    $lastEvent = $events[array_key_last($events)] ?? null;
                    if (($lastEvent['event'] ?? null) !== 'payment_gateway_attention'
                        || ($lastEvent['payment_id'] ?? null) !== (string) $gatewayId) {
                        $events[] = [
                            'event' => 'payment_gateway_attention',
                            'source' => $eventSource,
                            'code' => 'gateway_status_requires_review',
                            'payment_id' => (string) $gatewayId,
                            'status' => $lockedOrder->status->value,
                            'at' => now()->toISOString(),
                        ];
                        $lockedOrder->operational_events = $events;
                    }
                }
            }

            if ($terminalGatewayStatusAdvanced) {
                $events = $lockedOrder->operational_events ?? [];
                $events[] = [
                    'source' => $eventSource,
                    'event' => 'gateway_terminal_status_updated',
                    'code' => 'gateway_terminal_status_updated',
                    'previous_gateway_status' => $previousGatewayStatus,
                    'gateway_status' => $status,
                    'payment_id' => (string) $gatewayId,
                    'gateway_updated_at' => $gatewayUpdatedAt->toISOString(),
                    'status' => $lockedOrder->status->value,
                    'at' => now()->toISOString(),
                ];
                $lockedOrder->operational_events = $events;
            }

            $lockedOrder->save();

            return false;
        };
        $gatewayPaymentIdConflict = $serializeReservation
            ? app(ExistingReservationPaymentLock::class)->synchronized($canonicalId, $apply)
            : DB::transaction($apply);

        $attempt = $attempt->refresh();
        if ($gatewayPaymentIdConflict) {
            return $this->result($attempt, 'gateway_payment_id_conflict', 'O gateway retornou mais de um pagamento para esta tentativa. A conciliação foi interrompida para conferência.', 503);
        }

        $currentAttemptStatus = $attempt->status;
        $httpStatus = in_array($currentAttemptStatus, ['pending', 'in_process', 'approved', 'rejected', 'cancelled'], true) ? 201 : 503;

        return $this->result($attempt, $currentAttemptStatus, $this->paymentMessage($currentAttemptStatus), $httpStatus);
    }

    private function isGatewayStatusRegression(?string $currentStatus, string $incomingStatus): bool
    {
        if ($currentStatus === null || $currentStatus === $incomingStatus) {
            return false;
        }

        if ($currentStatus === 'in_process' && $incomingStatus === 'pending') {
            return true;
        }

        if ($currentStatus === 'approved') {
            return ! in_array($incomingStatus, ['refunded', 'charged_back'], true);
        }

        if (in_array($currentStatus, ['refunded', 'charged_back'], true)) {
            return true;
        }

        if (in_array($currentStatus, ['rejected', 'cancelled'], true)) {
            return ! in_array($incomingStatus, ['approved', 'refunded', 'charged_back'], true);
        }

        return false;
    }

    private function persistGatewayPaymentId(DirectBookingPaymentAttempt $attempt, string $gatewayPaymentId): bool
    {
        return DB::transaction(function () use ($attempt, $gatewayPaymentId): bool {
            $lockedAttempt = DirectBookingPaymentAttempt::query()->lockForUpdate()->findOrFail($attempt->id);
            if ($lockedAttempt->gateway_payment_id !== null && $lockedAttempt->gateway_payment_id !== $gatewayPaymentId) {
                return false;
            }

            $lockedAttempt->forceFill([
                'gateway_payment_id' => $gatewayPaymentId,
                'gateway_retry_payload' => null,
            ])->save();

            return true;
        });
    }

    /** @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool} */
    private function replay(DirectBookingPaymentAttempt $attempt, DirectBookingOrder $order, string $fingerprint): array
    {
        if ($attempt->direct_booking_order_id !== $order->id || ! hash_equals($attempt->request_fingerprint, $fingerprint)) {
            return $this->result(null, 'idempotency_key_reused', 'Esta chave já foi usada em outra tentativa ou com dados diferentes.', 409);
        }

        return [
            'attempt' => $attempt,
            'code' => $attempt->status,
            'message' => $this->paymentMessage($attempt->status),
            'status' => 200,
            'replayed' => true,
        ];
    }

    /** @param array<string, mixed> $input */
    private function requestFingerprint(array $input): string
    {
        unset($input['idempotencyKey']);
        ksort($input);

        return hash_hmac('sha256', json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), (string) config('app.key'));
    }

    private function markOrderForAttention(DirectBookingOrder $order, string $code): void
    {
        DB::transaction(function () use ($order, $code): void {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($lockedOrder->status !== DirectBookingOrderStatus::AtencaoOperacional) {
                if (in_array($lockedOrder->status, [
                    DirectBookingOrderStatus::ReembolsoPendente,
                    DirectBookingOrderStatus::Reembolsado,
                    DirectBookingOrderStatus::Contestado,
                    DirectBookingOrderStatus::Concluido,
                ], true)) {
                    $events = $lockedOrder->operational_events ?? [];
                    $lastEvent = $events[array_key_last($events)] ?? null;
                    if (($lastEvent['event'] ?? null) !== 'payment_gateway_attention'
                        || ($lastEvent['code'] ?? null) !== $code) {
                        $events[] = [
                            'event' => 'payment_gateway_attention',
                            'source' => 'payment_gateway',
                            'code' => $code,
                            'status' => $lockedOrder->status->value,
                            'at' => now()->toISOString(),
                        ];
                        $lockedOrder->operational_events = $events;
                    }
                } else {
                    $lockedOrder->transitionTo(DirectBookingOrderStatus::AtencaoOperacional, ['source' => 'payment_gateway', 'code' => $code]);
                }
            }
            if (! in_array($lockedOrder->payment_status, ['approved', 'refunded', 'charged_back'], true)) {
                $lockedOrder->payment_status = 'unknown';
            }
            $lockedOrder->save();
        });
    }

    private function livePaymentsAreAuthorized(): bool
    {
        return ! app()->isProduction() || (bool) config('direct-booking.live_payments_enabled', false);
    }

    private function isValidGatewayPaymentId(mixed $gatewayId): bool
    {
        return (is_int($gatewayId) && $gatewayId > 0)
            || (is_string($gatewayId) && preg_match('/^[0-9]*[1-9][0-9]*$/D', $gatewayId) === 1);
    }

    private function isValidQrOrderPaymentId(mixed $gatewayId): bool
    {
        return is_string($gatewayId) && preg_match('/^PAY[A-Za-z0-9]{8,60}$/D', $gatewayId) === 1;
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function paymentMessage(string $status): string
    {
        return match ($status) {
            'approved' => 'Pagamento recebido. A reserva ainda depende de confirmação na Stays.',
            'pending', 'in_process' => 'Pagamento em processamento. A reserva ainda não está confirmada.',
            'rejected' => 'Pagamento não aprovado. O pedido pode aceitar uma nova tentativa enquanto a pré-reserva estiver válida.',
            'cancelled' => 'A tentativa de pagamento foi cancelada.',
            'unknown' => 'O estado do pagamento precisa de reconciliação antes de qualquer nova tentativa.',
            'attention_required' => 'A tentativa exige conferência operacional.',
            default => 'Tentativa de pagamento registrada.',
        };
    }

    /** @return array{attempt: DirectBookingPaymentAttempt|null, code: string, message: string, status: int, replayed: bool} */
    private function result(?DirectBookingPaymentAttempt $attempt, string $code, string $message, int $status, bool $replayed = false): array
    {
        return compact('attempt', 'code', 'message', 'status', 'replayed');
    }
}
