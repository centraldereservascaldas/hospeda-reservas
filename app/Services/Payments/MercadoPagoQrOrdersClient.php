<?php

namespace App\Services\Payments;

use App\Models\DirectBookingOrder;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class MercadoPagoQrOrdersClient
{
    private const BASE_URL = 'https://api.mercadopago.com';

    /** @return array<string, mixed> */
    public function createOrder(DirectBookingOrder $order, string $idempotencyKey): array
    {
        $seconds = max(30, min(3600, (int) config('services.mercadopago_site_pix.order_expiration_seconds', 1800)));
        $body = [
            'type' => 'qr',
            'total_amount' => number_format((float) $order->quote_total, 2, '.', ''),
            'description' => 'Reserva CRCN',
            'external_reference' => $order->id,
            'expiration_time' => 'PT'.$seconds.'S',
            'config' => ['qr' => [
                'external_pos_id' => (string) config('services.mercadopago_site_pix.pos_external_id'),
                'mode' => 'dynamic',
            ]],
            'transactions' => ['payments' => [[
                'amount' => number_format((float) $order->quote_total, 2, '.', ''),
            ]]],
        ];

        return $this->decode($this->request()->withHeaders(['X-Idempotency-Key' => $idempotencyKey])
            ->post('/v1/orders', $body)->throw());
    }

    /** @return array<string, mixed> */
    public function getOrder(string $orderId): array
    {
        return $this->decode($this->request()->get('/v1/orders/'.rawurlencode($orderId))->throw());
    }

    /** @return array<string, mixed> */
    public function getPaymentForApprovalTime(string $referenceId): array
    {
        if (! preg_match('/^[0-9]{1,32}$/D', $referenceId)) {
            throw new RuntimeException('Invalid payment reference.');
        }

        return $this->decode($this->request()->get('/v1/payments/'.rawurlencode($referenceId))->throw());
    }

    private function request(): PendingRequest
    {
        $token = config('services.mercadopago_site_pix.access_token');
        if (! config('services.mercadopago_site_pix.enabled') || ! is_string($token) || trim($token) === '') {
            throw new RuntimeException('Site QR Orders credentials are unavailable.');
        }

        return Http::baseUrl(self::BASE_URL)->acceptJson()->asJson()->withToken($token)
            ->connectTimeout(3)->timeout(10);
    }

    /** @return array<string, mixed> */
    private function decode(Response $response): array
    {
        $data = $response->json();
        if (! is_array($data) || array_is_list($data)) {
            throw new RuntimeException('Mercado Pago returned an invalid QR order response.');
        }

        return $data;
    }
}
