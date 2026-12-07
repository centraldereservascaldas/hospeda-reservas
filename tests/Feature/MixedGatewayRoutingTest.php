<?php

namespace Tests\Feature;

use App\Enums\DirectBookingOrderStatus;
use App\Http\Requests\StoreCheckoutPaymentRequest;
use App\Models\DirectBookingOrder;
use App\Models\DirectBookingPaymentAttempt;
use App\Services\DirectStaysReservationService;
use App\Services\Payments\CieloCheckoutPaymentService;
use App\Services\Payments\CieloDirectConfiguration;
use App\Services\Payments\DirectCheckoutPaymentService;
use App\Services\Payments\MercadoPagoQrOrdersClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MixedGatewayRoutingTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_checkout_offers_card_and_qr_pix_only_when_qr_is_ready(): void
    {
        config([
            'direct-booking.enabled' => true, 'direct-booking.payments_enabled' => true,
            'direct-booking.confirmation_enabled' => true, 'direct-booking.send_confirmation_email' => false,
            'direct-booking.reservation_hold_minutes' => 60, 'direct-booking.resume_token_ttl_days' => 30,
            'direct-booking.stays_payment_type' => 'credit', 'direct-booking.stays_mercadopago_pix_provider_id' => str_repeat('a', 24),
            'services.stays.client_id' => 'client', 'services.stays.client_secret' => 'secret',
            'services.mercadopago_site_pix.enabled' => true, 'services.mercadopago_site_pix.user_id' => '123',
            'services.mercadopago_site_pix.application_id' => 'app', 'services.mercadopago_site_pix.access_token' => 'token',
            'services.mercadopago_site_pix.webhook_secret' => 'secret', 'services.mercadopago_site_pix.pos_external_id' => 'POS1',
            'services.mercadopago_site_pix.webhook_queue_connection' => 'database',
        ]);
        $cielo = $this->mock(CieloCheckoutPaymentService::class);
        $cielo->shouldReceive('isAvailable')->andReturn(true);
        $cielo->shouldReceive('availableMethods')->andReturn(['card', 'pix']);
        $configuration = $this->mock(CieloDirectConfiguration::class);
        $configuration->shouldReceive('provider')->andReturn('cielo');
        $configuration->shouldReceive('value')->with('merchant_id')->andReturn('cielo-account');
        $order = new DirectBookingOrder;
        $order->forceFill(['origin' => 'website', 'gateway_provider' => 'cielo', 'gateway_merchant_id' => 'cielo-account']);
        $service = app(DirectCheckoutPaymentService::class);
        $this->assertSame(['card', 'pix'], $service->availableMethods($order));
        config(['services.mercadopago_site_pix.access_token' => '']);
        $this->assertSame(['card'], $service->availableMethods($order));
        config(['services.mercadopago_site_pix.enabled' => false]);
        $this->assertSame(['card', 'pix'], $service->availableMethods($order));
        $order->gateway_merchant_id = 'other-account';
        $this->assertSame([], $service->availableMethods($order));
    }

    public function test_pix_attempt_on_cielo_checkout_order_is_created_only_by_qr_orders(): void
    {
        config([
            'direct-booking.enabled' => true, 'direct-booking.payments_enabled' => true,
            'direct-booking.confirmation_enabled' => true, 'direct-booking.send_confirmation_email' => false,
            'direct-booking.payment_provider' => 'cielo', 'direct-booking.resume_token_ttl_days' => 14,
            'direct-booking.existing_reservation_checkout_enabled' => false,
            'direct-booking.reservation_hold_minutes' => 60, 'direct-booking.pix_minimum_remaining_minutes' => 30,
            'direct-booking.payment_safety_margin_minutes' => 5,
            'direct-booking.stays_payment_type' => 'credit', 'direct-booking.stays_mercadopago_pix_provider_id' => str_repeat('a', 24),
            'services.stays.client_id' => 'client', 'services.stays.client_secret' => 'secret',
            'services.mercadopago_site_pix.enabled' => true, 'services.mercadopago_site_pix.user_id' => '123',
            'services.mercadopago_site_pix.application_id' => 'app', 'services.mercadopago_site_pix.access_token' => 'token',
            'services.mercadopago_site_pix.webhook_secret' => 'secret', 'services.mercadopago_site_pix.pos_external_id' => 'POS1',
            'services.mercadopago_site_pix.webhook_queue_connection' => 'database',
        ]);
        $order = DirectBookingOrder::query()->create([
            'status' => DirectBookingOrderStatus::PreReservado, 'idempotency_key' => 'mixed-gateway-order-123456',
            'request_fingerprint' => str_repeat('a', 64), 'listing_id' => 'listing', 'stays_listing_id' => 'listing',
            'stays_reservation_id' => 'RESVTEST', 'reservation_status' => 'reserved',
            'check_in' => '2027-01-10', 'check_out' => '2027-01-12', 'guests' => ['adults' => 2],
            'guest_name' => 'Test Guest', 'guest_email' => 'test@example.test', 'guest_phone' => '11999999999',
            'quote_total' => '3.00', 'currency' => 'BRL', 'quote_snapshot' => [],
            'accepted_terms_version' => 'test', 'accepted_terms_snapshot' => [], 'terms_accepted_at' => now(),
            'expires_at' => now()->addHour(), 'origin' => 'website', 'gateway_provider' => 'cielo',
            'gateway_merchant_id' => 'cielo-account', 'operational_events' => [],
        ]);
        $this->mock(DirectStaysReservationService::class)
            ->shouldReceive('validateReservedOrderForPayment')->once()->withArgs(fn (DirectBookingOrder $candidate): bool => $candidate->id === $order->id)->andReturnTrue();
        $request = $this->mock(StoreCheckoutPaymentRequest::class);
        $request->shouldReceive('validated')->with('paymentMethod')->andReturn('pix');
        $request->shouldReceive('validated')->withNoArgs()->andReturn([
            'idempotencyKey' => 'mixed-gateway-attempt-123456', 'paymentMethod' => 'pix', 'paymentMethodId' => 'pix',
        ]);
        $qrOrders = $this->mock(MercadoPagoQrOrdersClient::class);
        $qrOrders->shouldReceive('createOrder')->once()->withArgs(fn (DirectBookingOrder $candidate): bool => $candidate->id === $order->id)
            ->andReturn(['id' => 'ORDTEST123']);
        $qrOrders->shouldReceive('getOrder')->once()->with('ORDTEST123')->andReturn([
            'id' => 'ORDTEST123', 'type' => 'qr', 'user_id' => '123', 'external_reference' => $order->id,
            'total_amount' => '3.00', 'total_paid_amount' => '0.00', 'status' => 'created', 'status_detail' => 'created',
            'config' => ['qr' => ['external_pos_id' => 'POS1']], 'type_response' => ['qr_data' => 'pix-copy-paste-test'],
            'transactions' => ['payments' => [[
                'id' => 'PAYTEST12345', 'amount' => '3.00', 'paid_amount' => '0.00', 'status' => 'created',
            ]]],
        ]);

        $service = app(DirectCheckoutPaymentService::class);
        $this->assertSame(['pix'], $service->availableMethods($order, 'mercadopago_qr_orders'));
        $result = $service->createAttempt($order, $request);

        $this->assertSame('pending', $result['code'], $result['message']);
        $this->assertSame('pending', $result['attempt']?->status);
        $this->assertSame('mercadopago_qr_orders', $result['attempt']?->gateway_provider);
        $this->assertSame('123', $result['attempt']?->gateway_merchant_id);
        $this->assertSame('cielo', $order->fresh()->gateway_provider);
        $this->assertSame('pix-copy-paste-test', $result['attempt']?->pix_copy_paste);
    }

    public function test_expired_qr_attempt_is_reconciled_before_creating_a_replacement_pix(): void
    {
        $this->freezeTime();
        $this->configureQrOrderRetry();
        $order = $this->createPendingQrOrder();
        $previousAttempt = $this->createExpiredQrAttempt($order);

        $this->mock(DirectStaysReservationService::class)
            ->shouldReceive('validateReservedOrderForPayment')->once()->andReturnTrue();
        $qrOrders = $this->mock(MercadoPagoQrOrdersClient::class);
        $qrOrders->shouldReceive('getOrder')->once()->with('ORDOLD123')->andReturn(
            $this->qrOrderResponse($order, 'ORDOLD123', 'expired'),
        );
        $qrOrders->shouldReceive('createOrder')->once()->withArgs(fn (DirectBookingOrder $candidate): bool => $candidate->id === $order->id)
            ->andReturn(['id' => 'ORDNEW123']);
        $qrOrders->shouldReceive('getOrder')->once()->with('ORDNEW123')->andReturn(
            $this->qrOrderResponse($order, 'ORDNEW123', 'created', 'new-copy-paste-code'),
        );

        $result = app(DirectCheckoutPaymentService::class)->createAttempt($order, $this->pixRequest('retry-pix-attempt-123456'));

        $this->assertSame('pending', $result['code']);
        $this->assertSame('expired', $previousAttempt->fresh()->status);
        $this->assertSame('pending', $result['attempt']?->status);
        $this->assertSame('new-copy-paste-code', $result['attempt']?->pix_copy_paste);
        $this->assertSame('pagamento_pendente', $order->fresh()->status->value);
        $this->assertSame('pending', $order->fresh()->payment_status);
        $this->assertSame(2, DirectBookingPaymentAttempt::query()->where('direct_booking_order_id', $order->id)->count());
    }

    public function test_expired_local_pix_does_not_create_replacement_while_gateway_still_reports_active_order(): void
    {
        $this->freezeTime();
        $this->configureQrOrderRetry();
        $order = $this->createPendingQrOrder();
        $previousAttempt = $this->createExpiredQrAttempt($order, 'pending');

        $qrOrders = $this->mock(MercadoPagoQrOrdersClient::class);
        $qrOrders->shouldReceive('getOrder')->once()->with('ORDOLD123')->andReturn(
            $this->qrOrderResponse($order, 'ORDOLD123', 'created', 'still-active-copy-paste'),
        );
        $qrOrders->shouldReceive('createOrder')->never();

        $result = app(DirectCheckoutPaymentService::class)->createAttempt($order, $this->pixRequest('retry-pix-attempt-654321'));

        $this->assertSame('pix_order_still_active', $result['code']);
        $this->assertSame(409, $result['status']);
        $this->assertStringContainsString('Não gerei outra cobrança', $result['message']);
        $this->assertSame('pending', $previousAttempt->fresh()->status);
        $this->assertSame(1, DirectBookingPaymentAttempt::query()->where('direct_booking_order_id', $order->id)->count());
    }

    private function configureQrOrderRetry(): void
    {
        config([
            'direct-booking.enabled' => true, 'direct-booking.payments_enabled' => true,
            'direct-booking.confirmation_enabled' => true, 'direct-booking.send_confirmation_email' => false,
            'direct-booking.payment_provider' => 'cielo', 'direct-booking.resume_token_ttl_days' => 14,
            'direct-booking.existing_reservation_checkout_enabled' => false,
            'direct-booking.reservation_hold_minutes' => 60, 'direct-booking.pix_minimum_remaining_minutes' => 30,
            'direct-booking.payment_safety_margin_minutes' => 5,
            'direct-booking.stays_payment_type' => 'credit', 'direct-booking.stays_mercadopago_pix_provider_id' => str_repeat('a', 24),
            'services.stays.client_id' => 'client', 'services.stays.client_secret' => 'secret',
            'services.mercadopago_site_pix.enabled' => true, 'services.mercadopago_site_pix.user_id' => '123',
            'services.mercadopago_site_pix.application_id' => 'app', 'services.mercadopago_site_pix.access_token' => 'token',
            'services.mercadopago_site_pix.webhook_secret' => 'secret', 'services.mercadopago_site_pix.pos_external_id' => 'POS1',
            'services.mercadopago_site_pix.webhook_queue_connection' => 'database',
        ]);
    }

    private function createPendingQrOrder(): DirectBookingOrder
    {
        return DirectBookingOrder::query()->create([
            'status' => DirectBookingOrderStatus::PagamentoPendente,
            'idempotency_key' => 'pending-qr-order-123456', 'public_reference' => 'pending-qr-order-public-123456',
            'request_fingerprint' => str_repeat('a', 64), 'listing_id' => 'listing', 'stays_listing_id' => 'listing',
            'stays_reservation_id' => 'RESVQRRETRY', 'reservation_status' => 'reserved',
            'check_in' => '2027-01-10', 'check_out' => '2027-01-12', 'guests' => ['adults' => 2],
            'guest_name' => 'Test Guest', 'guest_email' => 'test@example.test', 'guest_phone' => '11999999999',
            'quote_total' => '3.00', 'currency' => 'BRL', 'quote_snapshot' => [],
            'accepted_terms_version' => 'test', 'accepted_terms_snapshot' => [], 'terms_accepted_at' => now(),
            'expires_at' => now()->addHours(2), 'origin' => 'website', 'gateway_provider' => 'cielo',
            'gateway_merchant_id' => 'cielo-account', 'payment_status' => 'pending', 'payment_amount' => '3.00',
            'payment_currency' => 'BRL', 'payment_method' => 'pix', 'payment_expires_at' => now()->subSecond(),
            'operational_events' => [],
        ]);
    }

    private function createExpiredQrAttempt(DirectBookingOrder $order, string $status = 'pending'): DirectBookingPaymentAttempt
    {
        return DirectBookingPaymentAttempt::query()->create([
            'direct_booking_order_id' => $order->id,
            'idempotency_key' => 'initial-qr-attempt-'.strtolower($status),
            'request_fingerprint' => str_repeat('b', 64),
            'gateway_order_id' => 'ORDOLD123', 'gateway_provider' => 'mercadopago_qr_orders',
            'gateway_merchant_id' => '123', 'payment_method' => 'pix', 'payment_method_id' => 'pix',
            'status' => $status, 'gateway_status' => 'created', 'amount' => '3.00', 'currency' => 'BRL',
            'expires_at' => now()->subSecond(),
        ]);
    }

    /** @return array<string, mixed> */
    private function qrOrderResponse(DirectBookingOrder $order, string $id, string $status, ?string $copyPaste = null): array
    {
        return [
            'id' => $id, 'type' => 'qr', 'user_id' => '123', 'external_reference' => $order->id,
            'total_amount' => '3.00', 'total_paid_amount' => '0.00', 'status' => $status, 'status_detail' => $status,
            'config' => ['qr' => ['external_pos_id' => 'POS1']],
            'type_response' => $copyPaste === null ? [] : ['qr_data' => $copyPaste],
            'transactions' => $status === 'expired' ? ['payments' => []] : ['payments' => [[
                'id' => 'PAY'.substr($id, 3), 'amount' => '3.00', 'paid_amount' => '0.00', 'status' => 'created',
            ]]],
        ];
    }

    private function pixRequest(string $idempotencyKey): StoreCheckoutPaymentRequest
    {
        $request = $this->mock(StoreCheckoutPaymentRequest::class);
        $request->shouldReceive('validated')->with('paymentMethod')->andReturn('pix');
        $request->shouldReceive('validated')->withNoArgs()->andReturn([
            'idempotencyKey' => $idempotencyKey, 'paymentMethod' => 'pix', 'paymentMethodId' => 'pix',
        ]);

        return $request;
    }
}
