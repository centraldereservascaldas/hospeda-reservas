<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\ReconcileMercadoPagoQrOrder;
use App\Models\DirectBookingPaymentWebhook;
use App\Services\Payments\MercadoPagoWebhookSignature;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class MercadoPagoQrOrderWebhookController extends Controller
{
    public function __invoke(Request $request, MercadoPagoWebhookSignature $signature): JsonResponse
    {
        $orderId = $request->query('data.id') ?? $request->input('data.id');
        $requestId = $request->header('x-request-id');
        $action = $request->input('action');
        $secret = config('services.mercadopago_site_pix.webhook_secret');
        $applicationId = config('services.mercadopago_site_pix.application_id');
        $userId = config('services.mercadopago_site_pix.user_id');
        if ($request->input('type') !== 'order' || data_get($request->input('data'), 'type') !== 'qr'
            || ! is_string($orderId) || ! preg_match('/^ORD[A-Za-z0-9]+$/D', $orderId)
            || ! is_string($applicationId) || (string) $request->input('application_id') !== $applicationId
            || ! is_string($userId) || (string) $request->input('user_id') !== $userId
            || ! is_string($action) || ! preg_match('/^order\.(processed|canceled|refunded|expired)$/D', $action)
            || ! is_string($secret)
            || ! $signature->isValid($request->header('x-signature'), $requestId, $orderId, $secret)) {
            return response()->json(['success' => false, 'code' => 'invalid_notification'], 400);
        }
        $queue = (string) config('services.mercadopago_site_pix.webhook_queue_connection', 'database');
        if ($queue === 'sync' || ! config("queue.connections.{$queue}")) {
            return response()->json(['success' => false, 'code' => 'webhook_queue_unavailable'], 503);
        }
        $eventKey = hash('sha256', implode('|', [(string) $requestId, $orderId, $action]));
        try {
            $webhook = DB::transaction(function () use ($eventKey, $orderId, $requestId, $queue): DirectBookingPaymentWebhook {
                $webhook = DirectBookingPaymentWebhook::query()->create([
                    'event_key' => $eventKey, 'gateway_provider' => 'mercadopago_qr_orders',
                    'gateway_order_id' => $orderId, 'change_type' => null,
                    'request_id' => is_string($requestId) ? Str::limit($requestId, 150, '') : null,
                    'status' => 'received', 'received_at' => now(),
                ]);
                ReconcileMercadoPagoQrOrder::dispatch($webhook->id)->onConnection($queue)->afterCommit();

                return $webhook;
            });
        } catch (UniqueConstraintViolationException) {
            return response()->json(['success' => true, 'duplicate' => true], 200);
        }

        return response()->json(['success' => true, 'received' => true], 200);
    }
}
