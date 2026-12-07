<?php

namespace Tests\Feature;

use App\Jobs\ReconcileMercadoPagoQrOrder;
use App\Models\DirectBookingPaymentWebhook;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class MercadoPagoQrWebhookTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.mercadopago_site_pix.webhook_secret' => 'test-secret', 'services.mercadopago_site_pix.application_id' => 'app-123', 'services.mercadopago_site_pix.user_id' => '123', 'services.mercadopago_site_pix.webhook_queue_connection' => 'database']);
        Queue::fake();
    }

    public function test_signed_qr_webhook_is_recorded_once_and_dispatches_reconciliation(): void
    {
        $payload = ['type' => 'order', 'action' => 'order.processed', 'application_id' => 'app-123', 'user_id' => '123', 'data' => ['id' => 'ORDTEST123', 'type' => 'qr']];
        $headers = $this->signedHeaders('ORDTEST123');
        $this->postJson('/webhook/mercado-pago-crcn', $payload, $headers)->assertOk()->assertJsonPath('received', true);
        $this->postJson('/webhook/mercado-pago-crcn', $payload, $headers)->assertOk()->assertJsonPath('duplicate', true);
        $this->assertDatabaseCount('direct_booking_payment_webhooks', 1);
        $this->assertSame('ORDTEST123', DirectBookingPaymentWebhook::query()->sole()->gateway_order_id);
        Queue::assertPushed(ReconcileMercadoPagoQrOrder::class, 1);
    }

    public function test_invalid_signature_and_foreign_account_are_rejected(): void
    {
        $payload = ['type' => 'order', 'action' => 'order.processed', 'application_id' => 'app-123', 'user_id' => 'other', 'data' => ['id' => 'ORDTEST123', 'type' => 'qr']];
        $this->postJson('/webhook/mercado-pago-crcn', $payload, $this->signedHeaders('ORDTEST123'))->assertStatus(400);
        $payload['user_id'] = '123';
        $this->postJson('/webhook/mercado-pago-crcn', $payload, ['x-request-id' => 'request-1', 'x-signature' => 'ts=1704908010,v1=invalid'])->assertStatus(400);
        $this->assertDatabaseCount('direct_booking_payment_webhooks', 0);
        Queue::assertNothingPushed();
    }

    public function test_webhook_is_not_acknowledged_when_async_queue_is_unavailable(): void
    {
        config(['services.mercadopago_site_pix.webhook_queue_connection' => 'sync']);
        $payload = ['type' => 'order', 'action' => 'order.processed', 'application_id' => 'app-123', 'user_id' => '123', 'data' => ['id' => 'ORDTEST123', 'type' => 'qr']];
        $this->postJson('/webhook/mercado-pago-crcn', $payload, $this->signedHeaders('ORDTEST123'))->assertStatus(503);
        $this->assertDatabaseCount('direct_booking_payment_webhooks', 0);
        Queue::assertNothingPushed();
    }

    private function signedHeaders(string $id): array
    {
        $timestamp = '1704908010';
        $requestId = 'request-1';
        $manifest = 'id:'.strtolower($id).';request-id:'.$requestId.';ts:'.$timestamp.';';

        return ['x-request-id' => $requestId, 'x-signature' => 'ts='.$timestamp.',v1='.hash_hmac('sha256', $manifest, 'test-secret')];
    }
}
