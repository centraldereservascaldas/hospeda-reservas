<?php

namespace Tests\Feature;

use App\Enums\DirectBookingOrderStatus;
use App\Jobs\ReconcileMercadoPagoQrOrder;
use App\Models\DirectBookingOrder;
use App\Models\DirectBookingPaymentAttempt;
use App\Models\DirectBookingPaymentWebhook;
use App\Services\DirectStaysPaymentService;
use App\Services\Payments\DirectCheckoutPaymentService;
use App\Services\Payments\MercadoPagoQrOrdersClient;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class QrOrderReconciliationTest extends TestCase
{
    use RefreshDatabase;

    public function test_credited_account_money_order_is_verified_and_preserves_the_actual_method(): void
    {
        [$order, $attempt] = $this->payment();
        $response = $this->response($order, 'processed');
        $response['transactions']['payments'][0]['payment_method']['id'] = 'account_money';
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->once()->andReturn($response);
        $client->shouldReceive('getPaymentForApprovalTime')->once()->andReturn(array_replace($this->approvedPayment($order), ['payment_method_id' => 'account_money']));

        $result = app(DirectCheckoutPaymentService::class)->reconcileGatewayOrder('ORDTEST123');

        $this->assertSame('approved', $result['code']);
        $this->assertSame('account_money', $attempt->refresh()->payment_method_detail);
        $this->assertSame('account_money', $order->refresh()->payment_detail);
    }

    public function test_account_money_order_with_mismatched_payment_method_is_not_approved(): void
    {
        [$order, $attempt] = $this->payment();
        $response = $this->response($order, 'processed');
        $response['transactions']['payments'][0]['payment_method']['id'] = 'account_money';
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->once()->andReturn($response);
        $client->shouldReceive('getPaymentForApprovalTime')->once()->andReturn($this->approvedPayment($order));

        $result = app(DirectCheckoutPaymentService::class)->reconcileGatewayOrder('ORDTEST123');

        $this->assertSame('gateway_payment_time_mismatch', $result['code']);
        $this->assertNotSame('approved', $attempt->refresh()->status);
    }

    public function test_exhausted_job_marks_webhook_failed_without_overwriting_processed_events(): void
    {
        $webhook = DirectBookingPaymentWebhook::query()->create([
            'event_key' => str_repeat('b', 64), 'gateway_provider' => 'mercadopago_qr_orders',
            'gateway_order_id' => 'ORDTEST123', 'status' => 'retrying', 'received_at' => now(),
        ]);
        $job = new ReconcileMercadoPagoQrOrder($webhook->id);
        $job->failed(null);
        $this->assertSame('failed', $webhook->refresh()->status);
        $webhook->update(['status' => 'processed', 'error_code' => null]);
        $job->failed(null);
        $this->assertSame('processed', $webhook->refresh()->status);
    }

    public function test_processed_webhook_reconciles_order_and_calls_stays_confirmation_once(): void
    {
        [$order, $attempt] = $this->payment();
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->once()->andReturn($this->response($order, 'processed'));
        $client->shouldReceive('getPaymentForApprovalTime')->once()->andReturn($this->approvedPayment($order));
        $stays = $this->mock(DirectStaysPaymentService::class);
        $stays->shouldReceive('confirmPaidReservation')->once()->withArgs(fn ($value) => $value->id === $order->id)->andReturn(['ready' => true]);
        $webhook = DirectBookingPaymentWebhook::query()->create([
            'event_key' => str_repeat('a', 64), 'gateway_provider' => 'mercadopago_qr_orders',
            'gateway_order_id' => 'ORDTEST123', 'status' => 'received', 'received_at' => now(),
        ]);
        $job = new ReconcileMercadoPagoQrOrder($webhook->id);
        $job->handle(app(DirectCheckoutPaymentService::class), $stays);
        $job->handle(app(DirectCheckoutPaymentService::class), $stays);
        $this->assertSame('approved', $attempt->refresh()->status);
        $this->assertSame('processed', $webhook->refresh()->status);
    }

    public function test_paid_order_uses_verified_approval_time_and_stale_pending_does_not_reverse_it(): void
    {
        [$order, $attempt] = $this->payment();
        $response = $this->response($order, 'processed');
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->twice()->andReturn($response, $this->response($order, 'created'));
        $client->shouldReceive('getPaymentForApprovalTime')->once()->andReturn($this->approvedPayment($order));
        $service = app(DirectCheckoutPaymentService::class);
        $result = $service->reconcileGatewayOrder('ORDTEST123');
        $this->assertSame('approved', $result['code']);
        $this->assertSame('approved', $attempt->refresh()->status);
        $this->assertNotNull($attempt->paid_at);
        $service->reconcileGatewayOrder('ORDTEST123');
        $this->assertSame('approved', $attempt->refresh()->status);
        $this->assertSame('approved', $order->refresh()->payment_status);
    }

    public function test_created_order_exposes_pix_and_expired_order_clears_it(): void
    {
        [$order, $attempt] = $this->payment();
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->twice()->andReturn($this->response($order, 'created'), $this->response($order, 'expired'));
        $service = app(DirectCheckoutPaymentService::class);
        $service->reconcileGatewayOrder('ORDTEST123');
        $this->assertSame('pending', $attempt->refresh()->status);
        $this->assertSame('pix-test-code', $attempt->pix_copy_paste);
        $service->reconcileGatewayOrder('ORDTEST123');
        $this->assertSame('expired', $attempt->refresh()->status);
        $this->assertNull($attempt->pix_copy_paste);
    }

    public function test_expired_existing_reservation_pix_closes_its_payment_cycle(): void
    {
        [$order, $attempt] = $this->payment();
        $reservationId = str_repeat('c', 24);
        $order->update(['origin' => 'stays_existing', 'stays_reservation_id' => $reservationId,
            'gateway_provider' => 'mercadopago_qr_orders']);
        $attempt->update(['stays_reservation_canonical_id' => $reservationId]);
        DB::table('existing_reservation_payment_cycles')->insert([
            'id' => (string) Str::uuid(), 'stays_reservation_id' => $reservationId,
            'active_reservation_id' => $reservationId, 'direct_booking_order_id' => $order->id,
            'direct_booking_payment_attempt_id' => $attempt->id, 'idempotency_key' => 'qr-existing-cycle-123',
            'state' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->once()->andReturn($this->response($order, 'expired'));

        $result = app(DirectCheckoutPaymentService::class)->reconcileGatewayOrder('ORDTEST123');

        $this->assertSame('expired', $result['code']);
        $this->assertDatabaseHas('existing_reservation_payment_cycles', [
            'direct_booking_payment_attempt_id' => $attempt->id, 'state' => 'declined', 'active_reservation_id' => null,
        ]);
    }

    public function test_expiry_with_evidence_of_payment_keeps_cycle_open(): void
    {
        [$order, $attempt] = $this->payment();
        $reservationId = str_repeat('c', 24);
        $order->update(['origin' => 'stays_existing', 'stays_reservation_id' => $reservationId,
            'gateway_provider' => 'mercadopago_qr_orders']);
        $attempt->update(['stays_reservation_canonical_id' => $reservationId]);
        DB::table('existing_reservation_payment_cycles')->insert([
            'id' => (string) Str::uuid(), 'stays_reservation_id' => $reservationId,
            'active_reservation_id' => $reservationId, 'direct_booking_order_id' => $order->id,
            'direct_booking_payment_attempt_id' => $attempt->id, 'idempotency_key' => 'qr-existing-cycle-123',
            'state' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $response = $this->response($order, 'expired');
        $response['transactions']['payments'][0]['paid_amount'] = '3.00';
        $client->shouldReceive('getOrder')->once()->andReturn($response);

        $result = app(DirectCheckoutPaymentService::class)->reconcileGatewayOrder('ORDTEST123');

        $this->assertSame('gateway_order_mismatch', $result['code']);
        $this->assertDatabaseHas('existing_reservation_payment_cycles', [
            'direct_booking_payment_attempt_id' => $attempt->id, 'state' => 'open', 'active_reservation_id' => $reservationId,
        ]);
    }

    public function test_cancelled_existing_reservation_pix_closes_its_payment_cycle(): void
    {
        [$order, $attempt] = $this->payment();
        $reservationId = str_repeat('c', 24);
        $order->update(['origin' => 'stays_existing', 'stays_reservation_id' => $reservationId,
            'gateway_provider' => 'mercadopago_qr_orders']);
        $attempt->update(['stays_reservation_canonical_id' => $reservationId]);
        DB::table('existing_reservation_payment_cycles')->insert([
            'id' => (string) Str::uuid(), 'stays_reservation_id' => $reservationId,
            'active_reservation_id' => $reservationId, 'direct_booking_order_id' => $order->id,
            'direct_booking_payment_attempt_id' => $attempt->id, 'idempotency_key' => 'qr-existing-cycle-123',
            'state' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->once()->andReturn($this->response($order, 'canceled'));

        $result = app(DirectCheckoutPaymentService::class)->reconcileGatewayOrder('ORDTEST123');

        $this->assertSame('cancelled', $result['code']);
        $this->assertDatabaseHas('existing_reservation_payment_cycles', [
            'direct_booking_payment_attempt_id' => $attempt->id, 'state' => 'declined', 'active_reservation_id' => null,
        ]);
    }

    public function test_stale_expiry_never_closes_an_approved_existing_reservation_pix(): void
    {
        [$order, $attempt] = $this->payment();
        $reservationId = str_repeat('c', 24);
        $order->update(['origin' => 'stays_existing', 'stays_reservation_id' => $reservationId,
            'gateway_provider' => 'mercadopago_qr_orders']);
        $order->update(['payment_status' => 'approved']);
        $attempt->update(['stays_reservation_canonical_id' => $reservationId, 'status' => 'approved', 'gateway_status' => 'approved', 'paid_at' => now()]);
        DB::table('existing_reservation_payment_cycles')->insert([
            'id' => (string) Str::uuid(), 'stays_reservation_id' => $reservationId,
            'active_reservation_id' => $reservationId, 'direct_booking_order_id' => $order->id,
            'direct_booking_payment_attempt_id' => $attempt->id, 'idempotency_key' => 'qr-existing-cycle-123',
            'state' => 'open', 'created_at' => now(), 'updated_at' => now(),
        ]);
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->once()->andReturn($this->response($order, 'expired'));

        $result = app(DirectCheckoutPaymentService::class)->reconcileGatewayOrder('ORDTEST123');

        $this->assertSame('approved', $result['code']);
        $this->assertDatabaseHas('existing_reservation_payment_cycles', [
            'direct_booking_payment_attempt_id' => $attempt->id, 'state' => 'open', 'active_reservation_id' => $reservationId,
        ]);
    }

    public function test_refund_after_payment_requires_attention_and_stale_cancellation_cannot_reverse_it(): void
    {
        [$order, $attempt] = $this->payment();
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->times(3)->andReturn($this->response($order, 'processed'), $this->response($order, 'refunded'), $this->response($order, 'canceled'));
        $client->shouldReceive('getPaymentForApprovalTime')->once()->andReturn($this->approvedPayment($order));
        $service = app(DirectCheckoutPaymentService::class);
        $service->reconcileGatewayOrder('ORDTEST123');
        $service->reconcileGatewayOrder('ORDTEST123');
        $this->assertSame('attention_required', $attempt->refresh()->status);
        $this->assertSame('refunded', $attempt->gateway_status);
        $service->reconcileGatewayOrder('ORDTEST123');
        $this->assertSame('refunded', $attempt->refresh()->gateway_status);
    }

    public function test_order_with_incorrect_amount_is_not_confirmed(): void
    {
        [$order, $attempt] = $this->payment();
        $response = $this->response($order, 'processed');
        $response['total_amount'] = '4.00';
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->once()->andReturn($response);
        $client->shouldReceive('getPaymentForApprovalTime')->once()->andReturn($this->approvedPayment($order));
        $result = app(DirectCheckoutPaymentService::class)->reconcileGatewayOrder('ORDTEST123');
        $this->assertSame('gateway_order_mismatch', $result['code']);
        $this->assertNotSame('approved', $attempt->refresh()->status);
    }

    public function test_order_without_reported_pos_is_not_confirmed(): void
    {
        [$order, $attempt] = $this->payment();
        $response = $this->response($order, 'created');
        unset($response['config']['qr']['external_pos_id']);
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->once()->andReturn($response);

        $result = app(DirectCheckoutPaymentService::class)->reconcileGatewayOrder('ORDTEST123');

        $this->assertSame('gateway_order_mismatch', $result['code']);
        $this->assertNotSame('approved', $attempt->refresh()->status);
        $this->assertNull($attempt->pix_copy_paste);
    }

    public function test_mismatched_approval_lookup_does_not_approve(): void
    {
        [$order, $attempt] = $this->payment();
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->once()->andReturn($this->response($order, 'processed'));
        $client->shouldReceive('getPaymentForApprovalTime')->once()->andReturn(array_replace($this->approvedPayment($order), ['collector_id' => 'other']));
        $result = app(DirectCheckoutPaymentService::class)->reconcileGatewayOrder('ORDTEST123');
        $this->assertSame('gateway_payment_time_mismatch', $result['code']);
        $this->assertNotSame('approved', $attempt->refresh()->status);
    }

    public function test_qr_reconciliation_checks_the_attempt_account_instead_of_the_order_account(): void
    {
        [$order, $attempt] = $this->payment();
        $order->update(['gateway_merchant_id' => 'cielo-merchant']);
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->once()->andReturn($this->response($order, 'processed'));
        $client->shouldReceive('getPaymentForApprovalTime')->once()->andReturn($this->approvedPayment($order));
        $result = app(DirectCheckoutPaymentService::class)->reconcileGatewayOrder('ORDTEST123');
        $this->assertSame('approved', $result['code']);
        $this->assertSame('123', $attempt->refresh()->gateway_merchant_id);
    }

    public function test_missing_payment_reference_does_not_approve(): void
    {
        [$order, $attempt] = $this->payment();
        $response = $this->response($order, 'processed');
        unset($response['transactions']['payments'][0]['reference_id']);
        $client = $this->mock(MercadoPagoQrOrdersClient::class);
        $client->shouldReceive('getOrder')->once()->andReturn($response);
        $client->shouldNotReceive('getPaymentForApprovalTime');
        $result = app(DirectCheckoutPaymentService::class)->reconcileGatewayOrder('ORDTEST123');
        $this->assertSame('gateway_payment_time_unavailable', $result['code']);
        $this->assertNotSame('approved', $attempt->refresh()->status);
    }

    private function approvedPayment(DirectBookingOrder $order): array
    {
        return ['id' => 123456, 'status' => 'approved', 'status_detail' => 'accredited', 'payment_method_id' => 'pix',
            'currency_id' => 'BRL', 'collector_id' => 123, 'external_reference' => $order->id,
            'transaction_amount' => 3, 'date_approved' => now()->subMinute()->toISOString()];
    }

    private function payment(): array
    {
        config(['services.mercadopago_site_pix.pos_external_id' => 'POS1', 'direct-booking.existing_reservation_checkout_enabled' => false]);
        $order = DirectBookingOrder::query()->create([
            'status' => DirectBookingOrderStatus::PagamentoPendente, 'idempotency_key' => 'qr-order-test',
            'public_reference' => bin2hex(random_bytes(20)), 'request_fingerprint' => str_repeat('a', 64),
            'listing_id' => 'test', 'stays_listing_id' => 'test', 'check_in' => '2027-01-10', 'check_out' => '2027-01-13',
            'guests' => ['adults' => 2], 'guest_name' => 'Test Guest', 'guest_email' => 'test@example.test',
            'guest_phone' => '11999999999', 'quote_total' => '3.00', 'currency' => 'BRL', 'quote_snapshot' => [],
            'accepted_terms_version' => 'test', 'accepted_terms_snapshot' => [], 'terms_accepted_at' => now(),
            'origin' => 'website', 'reservation_status' => 'reserved', 'stays_reservation_id' => 'test-reservation',
            'expires_at' => now()->addHour(), 'operational_events' => [], 'gateway_merchant_id' => '123', 'payment_status' => 'pending',
        ]);
        $attempt = DirectBookingPaymentAttempt::query()->create([
            'direct_booking_order_id' => $order->id, 'idempotency_key' => 'qr-attempt-test',
            'request_fingerprint' => str_repeat('b', 64), 'gateway_provider' => 'mercadopago_qr_orders',
            'gateway_order_id' => 'ORDTEST123', 'gateway_merchant_id' => '123', 'payment_method' => 'pix',
            'payment_method_id' => 'pix', 'status' => 'processing', 'amount' => '3.00', 'currency' => 'BRL',
            'expires_at' => now()->addMinutes(30),
        ]);

        return [$order, $attempt];
    }

    private function response(DirectBookingOrder $order, string $status): array
    {
        $paid = $status === 'processed';

        return [
            'id' => 'ORDTEST123', 'type' => 'qr', 'user_id' => '123', 'external_reference' => $order->id,
            'total_amount' => '3.00', 'total_paid_amount' => $paid ? '3.00' : '0.00', 'status' => $status,
            'status_detail' => $paid ? 'accredited' : $status, 'config' => ['qr' => ['external_pos_id' => 'POS1']],
            'type_response' => $paid ? [] : ['qr_data' => 'pix-test-code'],
            'transactions' => ['payments' => [[
                'id' => 'PAYTEST12345', 'reference_id' => '123456', 'amount' => '3.00', 'paid_amount' => $paid ? '3.00' : '0.00',
                'status' => $paid ? 'processed' : 'created', 'status_detail' => $paid ? 'accredited' : 'ready_to_process',
                'payment_method' => ['id' => 'pix'],
            ]]],
        ];
    }
}
