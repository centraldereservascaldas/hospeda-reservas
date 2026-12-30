<?php

namespace App\Services;

use App\Enums\DirectBookingOrderStatus;
use App\Models\DirectBookingOrder;
use App\Models\DirectBookingPaymentAttempt;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class ExistingReservationPaymentCycleRegistry
{
    /** Reconciles eligible legacy Pix and prepares evidence before entering a transaction. */
    public function prepare(string $reservationId): ?array
    {
        if (DB::transactionLevel() !== 0 || ! preg_match('/^[a-f0-9]{24}$/iD', $reservationId)) {
            return null;
        }
        $verified = [];
        $verifiedCycles = [];
        $currentAudit = null;
        $auditsDisagree = false;
        if (config('direct-booking.experimental_existing_cycle_settlement_enabled', false) === true) {
            $legacy = DirectBookingPaymentAttempt::query()
                ->where('gateway_provider', 'mercadopago_qr_orders')->where('status', 'approved')
                ->whereHas('order', fn ($query) => $query->where('origin', 'stays_existing')
                    ->whereRaw('LOWER(stays_reservation_id) = ?', [strtolower($reservationId)]))
                ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('existing_reservation_payment_cycles')
                    ->whereColumn('direct_booking_payment_attempt_id', 'direct_booking_payment_attempts.id'))
                ->with('order')->get();
            if ($legacy->count() === 1) {
                app(ExperimentalExistingCycleSettlement::class)->close($legacy->first()->order, recoverLegacyQr: true);
            }
            $cycles = DB::table('existing_reservation_payment_cycles')->where('stays_reservation_id', strtolower($reservationId))
                ->where('state', 'settled')->whereNotNull('direct_booking_payment_attempt_id')->get();
            foreach ($cycles as $cycle) {
                $audit = app(ExperimentalExistingCycleSettlement::class)->revalidateHistorical($cycle);
                if ($audit !== null) {
                    if ($currentAudit !== null && $currentAudit !== $audit) {
                        $auditsDisagree = true;
                    }
                    $currentAudit = $audit;
                    $verified[$cycle->direct_booking_payment_attempt_id] = $cycle->settlement_proof_hash;
                    $verifiedCycles[$cycle->id] = $cycle->settlement_proof_hash;
                }
            }
        }

        return compact('verified', 'verifiedCycles', 'currentAudit', 'auditsDisagree') + ['reservationId' => strtolower($reservationId)];
    }

    /**
     * Coordinates payment attempts for the feature-gated existing checkout.
     *
     * Only a validated Cielo card decline may close a cycle automatically.
     * Never clear active_reservation_id merely because a local timer expires.
     * A replay confirms identity only; it is not permission to charge again.
     *
     * @return array{status: string, cycle_id: string|null}
     */
    public function open(string $reservationId, string $orderId, string $idempotencyKey, ?string $verifiedCode = null, ?array $prepared = null): array
    {
        if (! preg_match('/^[a-f0-9]{24}$/iD', $reservationId)
            || ! preg_match('/^[A-Za-z0-9._~-]{16,128}$/D', $idempotencyKey)
            || ($verifiedCode !== null && ! preg_match('/^[A-Z0-9]{5}$/D', $verifiedCode))) {
            throw new InvalidArgumentException('A canonical reservation ID and valid idempotency key are required.');
        }

        $verified = ($prepared['reservationId'] ?? null) === strtolower($reservationId) && is_array($prepared['verified'] ?? null) ? $prepared['verified'] : [];
        $verifiedCycles = ($prepared['reservationId'] ?? null) === strtolower($reservationId) && is_array($prepared['verifiedCycles'] ?? null) ? $prepared['verifiedCycles'] : [];
        $currentAudit = ($prepared['reservationId'] ?? null) === strtolower($reservationId) ? ($prepared['currentAudit'] ?? null) : null;
        $auditsDisagree = ($prepared['auditsDisagree'] ?? true) !== false;
        try {
            return app(ExistingReservationPaymentLock::class)->synchronized($reservationId, function (string $canonical) use ($orderId, $idempotencyKey, $verifiedCode, $verified, $verifiedCycles, $currentAudit, $auditsDisagree): array {
                $order = DirectBookingOrder::query()->lockForUpdate()->find($orderId);
                if (! $order || strtolower((string) $order->stays_reservation_id) !== $canonical) {
                    return ['status' => 'order_reservation_mismatch', 'cycle_id' => null];
                }

                $existing = DB::table('existing_reservation_payment_cycles')->where('idempotency_key', $idempotencyKey)->first();
                if ($existing !== null) {
                    if ($existing->stays_reservation_id !== $canonical || $existing->direct_booking_order_id !== $orderId) {
                        return ['status' => 'idempotency_conflict', 'cycle_id' => null];
                    }

                    return ['status' => 'replayed', 'cycle_id' => $existing->id];
                }

                if (DB::table('existing_reservation_payment_cycles')->where('active_reservation_id', $canonical)->exists()) {
                    return ['status' => 'cycle_in_progress', 'cycle_id' => null];
                }

                if (config('direct-booking.experimental_existing_cycle_settlement_enabled', false) !== true
                    && DB::table('existing_reservation_payment_cycles')->where('stays_reservation_id', $canonical)
                        ->where('state', 'settled')->whereNotNull('settlement_proof_hash')->exists()) {
                    return ['status' => 'payment_requires_reconciliation', 'cycle_id' => null];
                }

                if (config('direct-booking.experimental_existing_cycle_settlement_enabled', false) === true) {
                    $settled = DB::table('existing_reservation_payment_cycles')->where('stays_reservation_id', $canonical)
                        ->where('state', 'settled')->lockForUpdate()->get();
                    if ($settled->isNotEmpty() && ($auditsDisagree || ! is_array($currentAudit))) {
                        return ['status' => 'payment_requires_reconciliation', 'cycle_id' => null];
                    }
                    foreach ($settled as $cycle) {
                        if (! isset($verifiedCycles[$cycle->id]) || ! is_string($cycle->settlement_proof_hash)
                            || ! hash_equals($verifiedCycles[$cycle->id], $cycle->settlement_proof_hash)
                            || ! app(ExperimentalExistingCycleSettlement::class)->recordedProofValid($cycle)) {
                            return ['status' => 'payment_requires_reconciliation', 'cycle_id' => null];
                        }
                        $balance = $currentAudit['balance_cents'] ?? null;
                        $snapshot = $order->quote_snapshot['existing_reservation'] ?? null;
                        $pending = $currentAudit['pending_cents'] ?? null;
                        $previousOrder = DirectBookingOrder::query()->find($cycle->direct_booking_order_id);
                        $previousPaymentId = $previousOrder?->staysActions()
                            ->where('action_type', 'settle_existing_receivable')->where('status', 'succeeded')->value('external_id');
                        $bootstrap = is_array($snapshot) && ($snapshot['bootstrap_receivable'] ?? false) === true
                            && ($snapshot['receivable_creation_timing'] ?? null) === 'after_capture';
                        $bootstrapMatches = $bootstrap && ($snapshot['payment_id'] ?? null) === null
                            && array_key_exists('pending_payment_id', $currentAudit) && $currentAudit['pending_payment_id'] === null
                            && array_key_exists('pending_provider_id', $currentAudit) && $currentAudit['pending_provider_id'] === null
                            && array_key_exists('pending_cents', $currentAudit) && $currentAudit['pending_cents'] === null
                            && ($snapshot['reported_paid_present'] ?? null) === true
                            && is_int($currentAudit['paid_cents'] ?? null)
                            && $currentAudit['paid_cents'] === ($snapshot['reported_paid_cents'] ?? null)
                            && ($currentAudit['total_cents'] ?? null) === ($snapshot['reservation_total_cents'] ?? null)
                            && ($snapshot['pending_provider_id'] ?? null) === ($snapshot['channel_provider_ids']['pix'] ?? null)
                            && is_string($snapshot['pending_provider_id'] ?? null)
                            && $snapshot['pending_provider_id'] !== ''
                            && in_array($snapshot['selected_payment_method'] ?? null, ['pix', 'card'], true)
                            && is_int($balance) && $balance > 0
                            && ($snapshot['outstanding_balance_cents'] ?? null) === $balance
                            && is_int($snapshot['pending_amount_cents'] ?? null) && $snapshot['pending_amount_cents'] > 0
                            && $snapshot['pending_amount_cents'] <= $balance
                            && MoneyAmount::toCents($order->quote_total) === $snapshot['pending_amount_cents'];
                        $pendingMatches = ! $bootstrap && is_array($snapshot) && is_int($balance) && is_int($pending)
                            && $pending > 0 && $pending <= $balance
                            && MoneyAmount::toCents($order->quote_total) === $pending
                            && ($snapshot['pending_amount_cents'] ?? null) === $pending
                            && is_string($snapshot['payment_id'] ?? null)
                            && $previousPaymentId !== $snapshot['payment_id']
                            && ($currentAudit['pending_payment_id'] ?? null) === $snapshot['payment_id']
                            && ($currentAudit['pending_provider_id'] ?? null) === ($snapshot['pending_provider_id'] ?? null);
                        if (! is_string($previousPaymentId) || ! preg_match('/^[a-f0-9]{24}$/iD', $previousPaymentId)
                            || (! $bootstrapMatches && ! $pendingMatches)) {
                            return ['status' => 'payment_requires_reconciliation', 'cycle_id' => null];
                        }
                    }
                }

                $unresolved = DirectBookingPaymentAttempt::query()
                    ->where(fn ($query) => $query->whereRaw('LOWER(stays_reservation_canonical_id) = ?', [$canonical])
                        ->orWhereHas('order', fn ($query) => $query
                            ->where(fn ($identity) => $identity->whereRaw('LOWER(stays_reservation_id) = ?', [$canonical])
                                ->when($verifiedCode !== null, fn ($identity) => $identity->orWhere('stays_reservation_id', $verifiedCode)))))
                    ->whereIn('status', ['processing', 'pending', 'in_process', 'approved', 'unknown', 'attention_required'])
                    ->get();
                foreach ($unresolved as $attempt) {
                    $cycle = $attempt->status === 'approved' && isset($verified[$attempt->id])
                        ? DB::table('existing_reservation_payment_cycles')->where('direct_booking_payment_attempt_id', $attempt->id)->lockForUpdate()->first()
                        : null;
                    if (! $cycle || ! is_string($cycle->settlement_proof_hash) || ! hash_equals($verified[$attempt->id], $cycle->settlement_proof_hash)
                        || ! app(ExperimentalExistingCycleSettlement::class)->recordedProofValid($cycle)) {
                        return ['status' => 'payment_requires_reconciliation', 'cycle_id' => null];
                    }
                }

                $id = (string) Str::uuid();
                DB::table('existing_reservation_payment_cycles')->insert([
                    'id' => $id,
                    'stays_reservation_id' => $canonical,
                    'active_reservation_id' => $canonical,
                    'direct_booking_order_id' => $orderId,
                    'idempotency_key' => $idempotencyKey,
                    'state' => 'open',
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

                return ['status' => 'opened', 'cycle_id' => $id];
            });
        } catch (UniqueConstraintViolationException) {
            return ['status' => 'cycle_conflict', 'cycle_id' => null];
        }
    }

    /** Must be called inside the reservation lock and the attempt-creation transaction. */
    public function bindAttempt(string $cycleId, DirectBookingOrder $order, DirectBookingPaymentAttempt $attempt): bool
    {
        if (DB::transactionLevel() < 1 || $attempt->direct_booking_order_id !== $order->id || $attempt->status !== 'processing') {
            return false;
        }

        return DB::table('existing_reservation_payment_cycles')->where('id', $cycleId)
            ->where('direct_booking_order_id', $order->id)
            ->where('active_reservation_id', strtolower((string) $order->stays_reservation_id))
            ->where('state', 'open')->whereNull('direct_booking_payment_attempt_id')
            ->update(['direct_booking_payment_attempt_id' => $attempt->id, 'updated_at' => now()]) === 1;
    }

    /** Must be called while holding the same reservation lock after gateway validation. */
    public function closeDeclined(DirectBookingOrder $order, DirectBookingPaymentAttempt $attempt): bool
    {
        if (DB::transactionLevel() < 1 || $attempt->direct_booking_order_id !== $order->id
            || $attempt->status !== 'rejected'
            || $attempt->gateway_status !== 'rejected' || ! is_string($attempt->gateway_payment_id)
            || $attempt->gateway_payment_id === '' || $attempt->gateway_provider !== $order->gateway_provider
            || ! is_string($order->gateway_merchant_id) || $order->gateway_merchant_id === ''
            || $attempt->gateway_merchant_id !== $order->gateway_merchant_id
            || $order->status !== DirectBookingOrderStatus::PagamentoRecusado
            || $order->payment_status !== 'rejected'
            || $attempt->paid_at !== null) {
            return false;
        }

        return DB::table('existing_reservation_payment_cycles')->where('direct_booking_payment_attempt_id', $attempt->id)
            ->where('direct_booking_order_id', $order->id)
            ->where('active_reservation_id', strtolower((string) $order->stays_reservation_id))
            ->where('state', 'open')
            ->update(['state' => 'declined', 'active_reservation_id' => null, 'updated_at' => now()]) === 1;
    }

    /** Release a cycle only after the gateway authoritatively reports cancellation or expiry. */
    public function closeCancelledOrExpired(DirectBookingOrder $order, DirectBookingPaymentAttempt $attempt): bool
    {
        $terminalStatus = $attempt->status;
        $validOrderStatuses = match ($terminalStatus) {
            'expired' => [DirectBookingOrderStatus::LiberacaoPendente, DirectBookingOrderStatus::Expirado],
            'cancelled' => [DirectBookingOrderStatus::PagamentoRecusado],
            default => [],
        };
        $isQr = $attempt->gateway_provider === 'mercadopago_qr_orders' && $order->origin === 'stays_existing';
        if ($isQr) {
            $validOrderStatuses[] = DirectBookingOrderStatus::PagamentoPendente;
        }
        $hasGatewayId = $isQr
            ? is_string($attempt->gateway_order_id) && preg_match('/^ORD[A-Za-z0-9]+$/D', $attempt->gateway_order_id) === 1
            : is_string($attempt->gateway_payment_id) && $attempt->gateway_payment_id !== '';
        if (DB::transactionLevel() < 1 || $attempt->direct_booking_order_id !== $order->id
            || ! in_array($terminalStatus, ['cancelled', 'expired'], true)
            || $attempt->gateway_status !== $terminalStatus
            || $attempt->paid_at !== null
            || ! $hasGatewayId
            || $attempt->gateway_provider !== $order->gateway_provider
            || ! is_string($order->gateway_merchant_id) || $order->gateway_merchant_id === ''
            || $attempt->gateway_merchant_id !== $order->gateway_merchant_id
            || ! in_array($order->status, $validOrderStatuses, true)
            || $order->payment_status !== $terminalStatus) {
            return false;
        }

        return DB::table('existing_reservation_payment_cycles')->where('direct_booking_payment_attempt_id', $attempt->id)
            ->where('direct_booking_order_id', $order->id)
            ->where('active_reservation_id', strtolower((string) $order->stays_reservation_id))
            ->where('state', 'open')
            ->update(['state' => 'declined', 'active_reservation_id' => null, 'updated_at' => now()]) === 1;
    }
}
