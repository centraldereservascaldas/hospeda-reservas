<?php

namespace App\Services;

use App\Models\PartnerCheckoutOrder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

class PartnerPaidReservationService
{
    public function __construct(private readonly ImobSysPreReservationClient $supplier, private readonly PartnerCheckoutAvailability $availability) {}

    /** The calling payment handler must independently verify and persist the captured payment. */
    public function create(string $id): void
    {
        $productionCieloPayment = PartnerCheckoutOrder::query()->whereKey($id)
            ->whereHas('paymentAttempts', fn ($query) => $query->where('gateway_provider', 'cielo'))
            ->exists();
        if ($productionCieloPayment) {
            DB::transaction(function () use ($id): void {
                $order = PartnerCheckoutOrder::query()->lockForUpdate()->findOrFail($id);
                if ($order->status === 'awaiting_seller_payment') {
                    return;
                }
                if ($order->status !== 'payment_verified' || ! $order->payment_id || ! $order->reservation_reference || $order->currency !== 'BRL') {
                    throw new RuntimeException('Pagamento ou pré-reserva precisa de conferência.');
                }
                $order->update(['status' => 'awaiting_seller_payment']);
            });

            return;
        }

        if (! app()->environment(['local', 'testing']) || config('services.cielo.direct_environment') !== 'sandbox' || ! config('services.partner_checkout_sandbox.enabled')) {
            throw new RuntimeException('Pré-reserva experimental disponível apenas em sandbox.');
        }

        $claimed = DB::transaction(function () use ($id): ?PartnerCheckoutOrder {
            $order = PartnerCheckoutOrder::query()->lockForUpdate()->findOrFail($id);
            if ($order->status === 'awaiting_seller_payment') {
                return null;
            }
            if ($order->status !== 'payment_verified' || ! $order->payment_id || $order->currency !== 'BRL') {
                throw new RuntimeException('Pagamento precisa de conferência.');
            }
            $order->update(['status' => 'reservation_starting']);

            return $order;
        });
        if ($claimed === null) {
            return;
        }

        try {
            $operationConflict = false;
            $result = $this->supplier->create([
                'propertyId' => $claimed->supplier_property_id,
                'from' => $claimed->check_in->format('Y-m-d'),
                'to' => $claimed->check_out->format('Y-m-d'),
                'guests' => (int) $claimed->guests,
                'acceptedTotalCents' => (int) $claimed->base_cents,
                'customer' => $claimed->encrypted_customer,
            ], $claimed->reservation_idempotency_key, function (string $operationId) use ($id, &$operationConflict): void {
                $operationConflict = ! DB::transaction(function () use ($id, $operationId): bool {
                    $order = PartnerCheckoutOrder::query()->lockForUpdate()->findOrFail($id);
                    if (! in_array($order->status, ['reservation_starting', 'attention_required'], true)
                        || ($order->status === 'attention_required' && $order->attention_reason !== 'supplier_outcome_unknown')
                        || ($order->supplier_operation_id !== null && $order->supplier_operation_id !== $operationId)) {
                        return false;
                    }

                    if ($order->supplier_operation_id === null) {
                        $order->update(['supplier_operation_id' => $operationId]);
                    }

                    return true;
                });
            });
            if ($operationConflict) {
                throw new RuntimeException('Identificador da operação exige conferência.');
            }
            DB::transaction(function () use ($id, $result): void {
                $order = PartnerCheckoutOrder::query()->lockForUpdate()->findOrFail($id);
                if ($order->status === 'reservation_starting') {
                    $order->update(['status' => 'awaiting_seller_payment', 'reservation_reference' => $result['id'], 'supplier_payable_observed_cents' => $result['supplierPayableObservedCents'] ?? null]);

                    return;
                }
                // Recovery may have marked a slow request uncertain while it was
                // still running. Preserve the validated response for review, but
                // do not override the operational state or start another request.
                if ($order->status === 'attention_required' && $order->attention_reason === 'supplier_outcome_unknown' && $order->reservation_reference === null) {
                    $order->update(['reservation_reference' => $result['id'], 'supplier_payable_observed_cents' => $result['supplierPayableObservedCents'] ?? null]);
                }
            });
        } catch (Throwable $exception) {
            DB::transaction(function () use ($id): void {
                $order = PartnerCheckoutOrder::query()->lockForUpdate()->findOrFail($id);
                if ($order->status === 'reservation_starting') {
                    $order->update(['status' => 'attention_required', 'attention_reason' => 'supplier_outcome_unknown']);
                }
            });
            throw $exception;
        }
    }
}
