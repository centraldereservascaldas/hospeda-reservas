<?php

namespace App\Services;

use App\Models\PartnerCheckoutOrder;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class PartnerManualPaymentService
{
    public function __construct(private readonly PartnerCheckoutAvailability $availability) {}

    public function record(string $id, string $operator, int $amountCents, string $reference): void
    {
        if (! $this->availability->operationsEnabled() || trim($operator) === '' || mb_strlen($operator) > 100 || $amountCents < 1 || trim($reference) === '' || mb_strlen($reference) > 100) {
            throw new RuntimeException('Registro de teste inválido.');
        }
        DB::transaction(function () use ($id, $operator, $amountCents, $reference): void {
            $order = PartnerCheckoutOrder::query()->lockForUpdate()->findOrFail($id);
            if (! $this->availability->canOperateOnOrder($order)) {
                throw new RuntimeException('Pedido fora da operação de produção.');
            }
            if ($order->status !== 'awaiting_seller_payment' || ! $order->reservation_reference) {
                throw new RuntimeException('Pedido não aguarda pagamento manual.');
            }
            if ($order->supplier_payable_observed_cents === null || (int) $order->supplier_payable_observed_cents !== $amountCents) {
                throw new RuntimeException('Valor do pagamento precisa de conferência.');
            }
            $order->update(['status' => 'supplier_payment_recorded', 'supplier_paid_cents' => $amountCents, 'supplier_payment_reference' => trim($reference), 'supplier_paid_by' => trim($operator), 'supplier_paid_at' => now()]);
        });
    }
}
