<?php

namespace App\Jobs;

use App\Enums\DirectBookingOrderStatus;
use App\Models\DirectBookingPaymentAttempt;
use App\Models\DirectBookingPaymentWebhook;
use App\Services\DirectStaysPaymentService;
use App\Services\Payments\DirectCheckoutPaymentService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class ReconcileMercadoPagoQrOrder implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 5;

    public const MAX_RECONCILIATION_ATTEMPTS = 10;

    public function __construct(public readonly string $webhookId) {}

    /** @return array<int, int> */
    public function backoff(): array
    {
        return [10, 30, 90, 180];
    }

    /**
     * Execute the job.
     */
    public function handle(DirectCheckoutPaymentService $payments, DirectStaysPaymentService $reservations): void
    {
        $claimed = DB::transaction(function (): bool {
            $webhook = DirectBookingPaymentWebhook::query()->lockForUpdate()->findOrFail($this->webhookId);
            if ($webhook->gateway_provider !== 'mercadopago_qr_orders'
                || in_array($webhook->status, ['processed', 'processing'], true)) {
                return false;
            }
            if ($webhook->reconciliation_attempts >= self::MAX_RECONCILIATION_ATTEMPTS) {
                $webhook->forceFill(['status' => 'failed', 'error_code' => 'reconciliation_attempt_limit_reached'])->save();

                return false;
            }
            $webhook->forceFill(['status' => 'processing', 'error_code' => null,
                'reconciliation_attempts' => $webhook->reconciliation_attempts + 1])->save();

            return true;
        });
        if (! $claimed) {
            return;
        }
        $webhook = DirectBookingPaymentWebhook::query()->findOrFail($this->webhookId);
        try {
            $result = $payments->reconcileQrWebhook($webhook);
            if ($result['status'] >= 500 && ! in_array($result['attempt']?->gateway_status, ['refunded', 'canceled', 'expired'], true)) {
                throw new RuntimeException('The QR order could not be reconciled safely.');
            }
            $attempt = $result['attempt'] ?? null;
            if ($attempt instanceof DirectBookingPaymentAttempt && $attempt->status === 'approved') {
                $order = $attempt->order->fresh();
                if (in_array($order->status, [DirectBookingOrderStatus::PagoEmConfirmacao, DirectBookingOrderStatus::AtencaoOperacional], true)) {
                    $confirmation = $reservations->confirmPaidReservation($order);
                    if (! $confirmation['ready']) {
                        throw new RuntimeException('Stays confirmation requires reconciliation.');
                    }
                }
            }
            $webhook->forceFill(['status' => 'processed', 'error_code' => null, 'processed_at' => now()])->save();
            Log::info('checkout.webhook.qr_order_reconciled', [
                'event' => 'checkout.webhook.qr_order_reconciled', 'webhook_id' => $webhook->id,
                'gateway' => 'mercadopago_qr_orders', 'result_code' => $result['code'],
            ]);
        } catch (Throwable $exception) {
            DB::transaction(function () use ($webhook): void {
                $locked = DirectBookingPaymentWebhook::query()->lockForUpdate()->find($webhook->id);
                if ($locked !== null && $locked->status !== 'processed') {
                    $locked->forceFill(['status' => 'retrying', 'error_code' => 'qr_order_reconciliation_failed'])->save();
                }
            });
            Log::warning('checkout.webhook.qr_order_retrying', [
                'event' => 'checkout.webhook.qr_order_retrying', 'webhook_id' => $webhook->id,
                'gateway' => 'mercadopago_qr_orders', 'exception_class' => $exception::class,
            ]);
            throw $exception;
        }
    }

    public function failed(?Throwable $exception): void
    {
        DB::transaction(function (): void {
            $webhook = DirectBookingPaymentWebhook::query()->lockForUpdate()->find($this->webhookId);
            if ($webhook === null || $webhook->status === 'processed') {
                return;
            }
            $webhook->forceFill([
                'status' => 'failed',
                'error_code' => $webhook->reconciliation_attempts >= self::MAX_RECONCILIATION_ATTEMPTS
                    ? 'reconciliation_attempt_limit_reached' : 'qr_order_reconciliation_failed',
            ])->save();
        });
    }
}
