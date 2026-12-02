<?php

namespace App\Services;

use App\Models\PartnerCheckoutOrder;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Creates the supplier hold before exposing a payment action to the guest. */
class PartnerPreReservationService
{
    public function __construct(
        private readonly ImobSysPreReservationClient $supplier,
        private readonly PartnerCheckoutAvailability $availability,
    ) {}

    public function create(string $id): void
    {
        if (! $this->availability->enabled() || ! config('services.partner_api.reservations_enabled')) {
            throw new RuntimeException('Pré-reserva indisponível.');
        }

        $claimed = DB::transaction(function () use ($id): ?PartnerCheckoutOrder {
            $order = PartnerCheckoutOrder::query()->lockForUpdate()->findOrFail($id);
            if (in_array($order->status, ['awaiting_payment', 'payment_pending', 'payment_verified', 'awaiting_seller_payment'], true)) {
                return null;
            }
            if ($order->status !== 'quoted' || $order->reservation_reference !== null || $order->payment_id !== null || $order->currency !== 'BRL') {
                throw new RuntimeException('Pedido requer conferência.');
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
                    $order->update([
                        'status' => 'awaiting_payment',
                        'reservation_reference' => $result['id'],
                        'supplier_payable_observed_cents' => $result['supplierPayableObservedCents'] ?? null,
                    ]);
                } elseif ($order->status === 'attention_required' && $order->attention_reason === 'supplier_outcome_unknown' && $order->reservation_reference === null) {
                    // Keep late supplier responses for review; never start payment from an uncertain state.
                    $order->update([
                        'reservation_reference' => $result['id'],
                        'supplier_payable_observed_cents' => $result['supplierPayableObservedCents'] ?? null,
                    ]);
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
