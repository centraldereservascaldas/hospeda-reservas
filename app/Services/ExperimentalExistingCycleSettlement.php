<?php

namespace App\Services;

use App\Models\DirectBookingOrder;
use App\Models\DirectBookingPaymentAttempt;
use App\Models\DirectBookingStaysAction;
use App\Services\Payments\MercadoPagoQrOrdersClient;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/** Experimental local state transition; it is not permission to charge. */
class ExperimentalExistingCycleSettlement
{
    /** Read-only revalidation; a later payment may legitimately change the balance. */
    public function revalidateHistorical(object $cycle): ?array
    {
        if (config('direct-booking.experimental_existing_cycle_settlement_enabled', false) !== true) {
            return null;
        }
        $valid = app(ExistingReservationPaymentLock::class)->synchronized($cycle->stays_reservation_id, function () use ($cycle): bool {
            $locked = DB::table('existing_reservation_payment_cycles')->where('id', $cycle->id)->lockForUpdate()->first();

            return $locked !== null && $this->recordedProofValid($locked);
        });
        if (! $valid) {
            return null;
        }
        $order = DirectBookingOrder::query()->find($cycle->direct_booking_order_id);
        $snapshot = $order?->quote_snapshot['existing_reservation'] ?? null;
        $action = $order?->staysActions()->where('action_type', 'settle_existing_receivable')->first();
        $proof = json_decode($cycle->settlement_proof ?? '', true);
        if (! is_array($snapshot) || ! $action || ! is_array($proof['audit'] ?? null)) {
            return null;
        }
        $attempt = DirectBookingPaymentAttempt::query()->find($cycle->direct_booking_payment_attempt_id);
        if ($attempt?->gateway_provider === 'mercadopago_qr_orders' && ! $this->gatewayConfirmsQrPayment($order, $attempt)) {
            return null;
        }
        $audit = app(ExistingReservationLedgerAudit::class)->inspect($snapshot['reservation_code'], $snapshot['_id']);
        $paid = $audit['paid_cents'] ?? null;
        $oldPaid = $proof['audit']['paid_cents'] ?? null;
        if (($audit['status'] ?? null) !== 'consistent_candidate' || ! is_int($paid) || ! is_int($oldPaid) || $paid < $oldPaid
            || ($audit['total_cents'] ?? null) !== ($proof['audit']['total_cents'] ?? null)
            || ($audit['balance_cents'] ?? null) !== max(0, $audit['total_cents'] - $paid)
            || ! $this->readback($snapshot, $action)) {
            return null;
        }

        return $audit;
    }

    /** Verify local proof while holding the reservation lock; no external calls. */
    public function recordedProofValid(object $cycle): bool
    {
        if (DB::transactionLevel() < 1 || config('direct-booking.experimental_existing_cycle_settlement_enabled', false) !== true
            || ($cycle->state ?? null) !== 'settled' || ($cycle->active_reservation_id ?? null) !== null
            || ! is_string($cycle->settlement_proof ?? null) || ! is_string($cycle->settlement_proof_hash ?? null)) {
            return false;
        }
        $proof = json_decode($cycle->settlement_proof, true);
        $order = DirectBookingOrder::query()->lockForUpdate()->find($cycle->direct_booking_order_id);
        $attempt = DirectBookingPaymentAttempt::query()->lockForUpdate()->find($cycle->direct_booking_payment_attempt_id);
        $action = $order?->staysActions()->where('action_type', 'settle_existing_receivable')->lockForUpdate()->first();
        $snapshot = $order?->quote_snapshot['existing_reservation'] ?? null;
        if (! is_array($proof) || ! is_array($proof['audit'] ?? null) || ! is_string($proof['local_hash'] ?? null)
            || ! $order || ! $attempt || ! $action || ! is_array($snapshot)
            || strtolower((string) $order->stays_reservation_id) !== $cycle->stays_reservation_id
            || $order->paymentAttempts()->where('status', 'approved')->count() !== 1
            || ! $this->validAction($order, $attempt, $action, $snapshot)
            || ! hash_equals($proof['local_hash'], $this->proof($order, $attempt, $action))) {
            return false;
        }

        return hash_equals($cycle->settlement_proof_hash, hash('sha256', json_encode([$proof['local_hash'], $proof['audit']], JSON_THROW_ON_ERROR)));
    }

    public function close(DirectBookingOrder $order, bool $recoverLegacyQr = false): bool
    {
        if (config('direct-booking.experimental_existing_cycle_settlement_enabled', false) !== true) {
            return false;
        }
        $order->refresh();
        $snapshot = $order->quote_snapshot['existing_reservation'] ?? null;
        if ($order->origin !== 'stays_existing' || $order->payment_status !== 'approved' || ! is_array($snapshot)
            || ! is_string($snapshot['_id'] ?? null) || $snapshot['_id'] !== $order->stays_reservation_id
            || ! is_string($snapshot['reservation_code'] ?? null) || ! is_int($snapshot['reservation_total_cents'] ?? null)
            || ! is_int($snapshot['pending_amount_cents'] ?? null) || ($snapshot['reported_paid_present'] ?? null) !== true
            || ! is_int($snapshot['reported_paid_cents'] ?? null) || $snapshot['reported_paid_cents'] < 0
            || $snapshot['pending_amount_cents'] <= 0) {
            return false;
        }
        $attempts = $order->paymentAttempts()->where('status', 'approved')->get();
        $action = $order->staysActions()->where('action_type', 'settle_existing_receivable')->first();
        if ($attempts->count() !== 1 || ! $action || ! $this->validAction($order, $attempts->first(), $action, $snapshot)) {
            return false;
        }
        $attempt = $attempts->first();
        if ($recoverLegacyQr && ! $this->gatewayConfirmsQrPayment($order, $attempt)) {
            return false;
        }
        $before = $this->proof($order, $attempt, $action);
        $audit = app(ExistingReservationLedgerAudit::class)->inspect($snapshot['reservation_code'], $snapshot['_id']);
        $expectedPaid = $snapshot['reported_paid_cents'] + $snapshot['pending_amount_cents'];
        if (($audit['status'] ?? null) !== 'consistent_candidate' || ($audit['total_cents'] ?? null) !== $snapshot['reservation_total_cents']
            || ! is_int($audit['paid_cents'] ?? null) || $audit['paid_cents'] < $expectedPaid
            || ($audit['balance_cents'] ?? null) !== max(0, $snapshot['reservation_total_cents'] - $audit['paid_cents'])
            || ! $this->readback($snapshot, $action)) {
            return false;
        }

        return app(ExistingReservationPaymentLock::class)->synchronized($order->stays_reservation_id, function () use ($order, $attempt, $action, $snapshot, $before, $audit, $recoverLegacyQr): bool {
            $locked = DirectBookingOrder::query()->lockForUpdate()->find($order->id);
            $currentAttempt = DirectBookingPaymentAttempt::query()->lockForUpdate()->find($attempt->id);
            $currentAction = DirectBookingStaysAction::query()->lockForUpdate()->find($action->id);
            if (config('direct-booking.experimental_existing_cycle_settlement_enabled', false) !== true
                || ! $locked || ! $currentAttempt || ! $currentAction || $locked->paymentAttempts()->where('status', 'approved')->count() !== 1
                || ! $this->validAction($locked, $currentAttempt, $currentAction, $snapshot)
                || ($locked->quote_snapshot['existing_reservation'] ?? null) !== $snapshot
                || ! hash_equals($before, $this->proof($locked, $currentAttempt, $currentAction))) {
                return false;
            }
            $cycleProof = hash('sha256', json_encode([$before, $audit], JSON_THROW_ON_ERROR));

            $existing = DB::table('existing_reservation_payment_cycles')->where('direct_booking_order_id', $locked->id)
                ->where('direct_booking_payment_attempt_id', $currentAttempt->id)->lockForUpdate()->first();
            if ($existing && $existing->state === 'settled' && $existing->active_reservation_id === null) {
                return is_string($existing->settlement_proof_hash) && hash_equals($existing->settlement_proof_hash, $cycleProof);
            }
            if ($recoverLegacyQr && $existing === null) {
                $canonical = strtolower($locked->stays_reservation_id);
                $otherAttempts = DirectBookingPaymentAttempt::query()
                    ->where('id', '!=', $currentAttempt->id)
                    ->whereIn('status', ['processing', 'pending', 'in_process', 'approved', 'unknown', 'attention_required'])
                    ->where(fn ($query) => $query->whereRaw('LOWER(stays_reservation_canonical_id) = ?', [$canonical])
                        ->orWhereHas('order', fn ($orders) => $orders->whereRaw('LOWER(stays_reservation_id) = ?', [$canonical])
                            ->orWhere('stays_reservation_id', $snapshot['reservation_code'])))
                    ->exists();
                if ($otherAttempts || DB::table('existing_reservation_payment_cycles')
                    ->where(fn ($query) => $query->where('active_reservation_id', $canonical)
                        ->orWhere('direct_booking_order_id', $locked->id)
                        ->orWhere('direct_booking_payment_attempt_id', $currentAttempt->id))->exists()) {
                    return false;
                }
                DB::table('existing_reservation_payment_cycles')->insert([
                    'id' => (string) Str::uuid(), 'stays_reservation_id' => $canonical,
                    'active_reservation_id' => null, 'direct_booking_order_id' => $locked->id,
                    'direct_booking_payment_attempt_id' => $currentAttempt->id,
                    'idempotency_key' => 'legacy-qr:'.$currentAttempt->id,
                    'state' => 'settled', 'settlement_proof_hash' => $cycleProof,
                    'settlement_proof' => json_encode(['local_hash' => $before, 'audit' => $audit], JSON_THROW_ON_ERROR),
                    'created_at' => now(), 'updated_at' => now(),
                ]);

                return true;
            }

            return DB::table('existing_reservation_payment_cycles')->where('direct_booking_order_id', $locked->id)
                ->where('direct_booking_payment_attempt_id', $currentAttempt->id)
                ->where('active_reservation_id', strtolower($locked->stays_reservation_id))->where('state', 'open')
                ->whereNull('settlement_proof_hash')->update(['state' => 'settled', 'active_reservation_id' => null,
                    'settlement_proof_hash' => $cycleProof, 'settlement_proof' => json_encode(['local_hash' => $before, 'audit' => $audit], JSON_THROW_ON_ERROR),
                    'updated_at' => now()]) === 1;
        });
    }

    /** Confirm a historical Pix against both authoritative Mercado Pago resources. */
    private function gatewayConfirmsQrPayment(DirectBookingOrder $order, DirectBookingPaymentAttempt $attempt): bool
    {
        if ($attempt->gateway_provider !== 'mercadopago_qr_orders' || $attempt->payment_method !== 'pix'
            || $attempt->gateway_status !== 'approved' || $attempt->gateway_status_detail !== 'accredited'
            || ! is_string($attempt->gateway_order_id) || ! preg_match('/^ORD[A-Za-z0-9]+$/D', $attempt->gateway_order_id)
            || ! is_string($attempt->gateway_payment_id) || ! is_string($attempt->gateway_merchant_id)
            || ! $attempt->paid_at || ! $attempt->expires_at || $attempt->paid_at->isAfter($attempt->expires_at)) {
            return false;
        }
        try {
            $client = app(MercadoPagoQrOrdersClient::class);
            $gatewayOrder = $client->getOrder($attempt->gateway_order_id);
            $payments = data_get($gatewayOrder, 'transactions.payments');
            $transaction = is_array($payments) && count($payments) === 1 ? $payments[0] : null;
            $reference = is_array($transaction) ? ($transaction['reference_id'] ?? null) : null;
            if ((! is_string($reference) && ! is_int($reference)) || ! preg_match('/^[0-9]{1,32}$/D', (string) $reference)) {
                return false;
            }
            $payment = $client->getPaymentForApprovalTime((string) $reference);
            if (! is_string($payment['date_approved'] ?? null) || trim($payment['date_approved']) === '') {
                return false;
            }
            $approvedAt = Carbon::parse($payment['date_approved']);
            $pos = config('services.mercadopago_site_pix.pos_external_id');
            $amount = MoneyAmount::toCents($attempt->amount);

            return $amount !== null && $amount > 0 && $order->currency === 'BRL' && $attempt->currency === 'BRL'
                && ($gatewayOrder['id'] ?? null) === $attempt->gateway_order_id
                && ($gatewayOrder['type'] ?? null) === 'qr' && ($gatewayOrder['status'] ?? null) === 'processed'
                && ($gatewayOrder['status_detail'] ?? null) === 'accredited'
                && (string) ($gatewayOrder['user_id'] ?? '') === $attempt->gateway_merchant_id
                && ($gatewayOrder['external_reference'] ?? null) === $order->id
                && is_string($pos) && $pos !== '' && data_get($gatewayOrder, 'config.qr.external_pos_id') === $pos
                && MoneyAmount::toCents($gatewayOrder['total_amount'] ?? null) === $amount
                && MoneyAmount::toCents($gatewayOrder['total_paid_amount'] ?? null) === $amount
                && ($transaction['id'] ?? null) === $attempt->gateway_payment_id
                && ($transaction['status'] ?? null) === 'processed' && ($transaction['status_detail'] ?? null) === 'accredited'
                && MoneyAmount::toCents($transaction['amount'] ?? null) === $amount
                && MoneyAmount::toCents($transaction['paid_amount'] ?? null) === $amount
                && in_array(data_get($transaction, 'payment_method.id'), ['pix', 'account_money'], true)
                && (string) ($payment['id'] ?? '') === (string) $reference
                && ($payment['status'] ?? null) === 'approved' && ($payment['status_detail'] ?? null) === 'accredited'
                && ($payment['payment_method_id'] ?? null) === data_get($transaction, 'payment_method.id')
                && ($payment['currency_id'] ?? null) === 'BRL'
                && (string) ($payment['collector_id'] ?? '') === $attempt->gateway_merchant_id
                && ($payment['external_reference'] ?? null) === $order->id
                && MoneyAmount::toCents($payment['transaction_amount'] ?? null) === $amount
                && ! $approvedAt->isFuture()
                && $approvedAt->getTimestamp() === $attempt->paid_at->getTimestamp();
        } catch (Throwable) {
            return false;
        }
    }

    private function validAction(DirectBookingOrder $order, DirectBookingPaymentAttempt $attempt, DirectBookingStaysAction $action, array $snapshot): bool
    {
        $request = $action->request_snapshot;
        $response = $action->response_snapshot;
        $gatewayLabel = $attempt->gateway_provider === 'mercadopago_qr_orders' ? 'MERCADO_PAGO' : 'CIELO';
        $markerPattern = is_string($attempt->gateway_payment_id)
            ? '/^CRCN_SETTLEMENT:[A-Za-z0-9]{32}(?:\\nCRCN_DIRECT_ORDER:'
                .preg_quote($order->id, '/').':'.$gatewayLabel.':'.preg_quote($attempt->gateway_payment_id, '/').')?$/D'
            : '/^CRCN_SETTLEMENT:[A-Za-z0-9]{32}$/D';

        return $order->origin === 'stays_existing' && $order->payment_status === 'approved'
            && $attempt->direct_booking_order_id === $order->id && $attempt->status === 'approved'
            && $action->direct_booking_order_id === $order->id && $action->action_type === 'settle_existing_receivable'
            && $action->status === 'succeeded' && $this->verifiedPaymentId($snapshot, $action) !== null
            && is_array($response) && ($response['payment_id'] ?? null) === $action->external_id
            && ($response['status'] ?? null) === 'completed' && ($response['payment_date'] ?? null) === ($request['payment_date'] ?? null)
            && $action->attempt_count === 1 && is_array($request) && ($request['write_started'] ?? null) === true
            && ($request['attempt_id'] ?? null) === $attempt->id && ($request['payment_id'] ?? null) === ($snapshot['payment_id'] ?? null)
            && ($request['amount_cents'] ?? null) === MoneyAmount::toCents($attempt->amount)
            && ($request['base_amount_cents'] ?? $snapshot['pending_amount_cents'] ?? null) === ($snapshot['pending_amount_cents'] ?? null)
            && is_string($request['marker'] ?? null) && preg_match($markerPattern, $request['marker']) === 1
            && is_string($request['original_desc_hash'] ?? null) && preg_match('/^[a-f0-9]{64}$/D', $request['original_desc_hash']) === 1
            && is_string($request['provider_id'] ?? null) && $request['provider_id'] !== ''
            && ($request['provider_id'] ?? null) === ($snapshot['pending_provider_id'] ?? null)
            && is_string($request['payment_date'] ?? null) && $attempt->paid_at !== null
            && $request['payment_date'] === $attempt->paid_at->setTimezone('America/Sao_Paulo')->toDateString()
            && is_string($attempt->gateway_payment_id) && $attempt->gateway_payment_id !== ''
            && $attempt->gateway_provider === $order->gateway_provider && $attempt->gateway_merchant_id === $order->gateway_merchant_id
            && is_string($order->gateway_merchant_id) && $order->gateway_merchant_id !== ''
            && is_string($request['attempt_hash'] ?? null) && hash_equals($request['attempt_hash'], $this->attemptHash($attempt))
            && MoneyAmount::toCents($attempt->base_amount ?? $attempt->amount) === $snapshot['pending_amount_cents'];
    }

    private function verifiedPaymentId(array $snapshot, DirectBookingStaysAction $action): ?string
    {
        $request = $action->request_snapshot;
        $id = $action->external_id;
        if (! is_array($request) || ! is_string($id) || ! preg_match('/^[a-f0-9]{24}$/iD', $id)) {
            return null;
        }
        if (($snapshot['receivable_creation_timing'] ?? null) === 'after_capture') {
            return ($snapshot['bootstrap_receivable'] ?? false) === true
                && ($snapshot['payment_id'] ?? null) === null
                && array_key_exists('payment_id', $request) && $request['payment_id'] === null
                && ($request['operation'] ?? null) === 'post_completed' ? $id : null;
        }

        return ($snapshot['payment_id'] ?? null) === $id
            && ($request['payment_id'] ?? null) === $id
            && in_array($request['operation'] ?? 'patch_pending', ['patch_pending'], true) ? $id : null;
    }

    private function readback(array $snapshot, DirectBookingStaysAction $action): bool
    {
        $request = $action->request_snapshot;
        $id = $this->verifiedPaymentId($snapshot, $action);
        if (! is_string($id) || ! preg_match('/^[a-f0-9]{24}$/iD', $id)) {
            return false;
        }
        $stays = app(StaysExternalApiClient::class);
        $payments = $stays->get('/booking/reservations/'.rawurlencode($snapshot['_id']).'/payments');
        $matches = is_array($payments) && array_is_list($payments) ? array_values(array_filter($payments, fn ($p) => is_array($p) && ($p['_id'] ?? null) === $id)) : [];
        $payment = count($matches) === 1 ? $matches[0] : null;
        if (($request['operation'] ?? null) === 'post_completed' && is_array($payments) && array_is_list($payments)) {
            $marked = array_values(array_filter($payments, fn ($p) => is_array($p) && is_string($p['desc'] ?? null)
                && str_ends_with($p['desc'], $request['marker'])));
            if (count($marked) !== 1 || ($marked[0]['_id'] ?? null) !== $id) {
                return false;
            }
        }
        $finance = $stays->get('/finance/accounting-transactions/'.rawurlencode($id));
        $marker = $request['marker'];
        $description = is_array($payment) ? ($payment['desc'] ?? null) : null;
        if (! is_string($description) || ! str_ends_with($description, $marker)) {
            return false;
        }
        $prefix = substr($description, 0, -strlen($marker));
        if ($prefix !== '' && ! str_ends_with($prefix, "\n")) {
            return false;
        }
        $original = $prefix === '' ? '' : substr($prefix, 0, -1);

        return hash_equals($request['original_desc_hash'], hash('sha256', $original))
            && ($payment['type'] ?? null) === 'credit' && ($payment['status'] ?? null) === 'completed'
            && ($payment['paymentDate'] ?? null) === $request['payment_date']
            && ($payment['_idpaymentProvider'] ?? null) === $request['provider_id']
            && MoneyAmount::toCents($payment['_f_val'] ?? null) === ($request['amount_cents'] ?? null)
            && is_array($finance) && ($finance['_id'] ?? null) === $id && ($finance['reserveId'] ?? null) === $snapshot['_id']
            && ($finance['type'] ?? null) === 'credit' && ($finance['paid'] ?? null) === true
            && ($finance['bankAccountId'] ?? null) === $request['provider_id']
            && ($finance['payment']['paymentDate'] ?? null) === $request['payment_date']
            && MoneyAmount::toCents($finance['_mcval']['BRL'] ?? null) === ($request['amount_cents'] ?? null);
    }

    private function attemptHash(DirectBookingPaymentAttempt $attempt): string
    {
        return hash('sha256', json_encode([
            $attempt->id, $attempt->status, $attempt->gateway_payment_id, $attempt->gateway_provider, $attempt->gateway_merchant_id,
            $attempt->payment_method, $attempt->payment_method_id, $attempt->installments, $attempt->currency,
            $attempt->amount, $attempt->base_amount, $attempt->processing_fee_amount, $attempt->processing_fee_basis_points,
            $attempt->paid_at?->utc()->format('Y-m-d\TH:i:s.uP'), $attempt->expires_at?->utc()->format('Y-m-d\TH:i:s.uP'),
        ], JSON_THROW_ON_ERROR));
    }

    private function proof(DirectBookingOrder $order, DirectBookingPaymentAttempt $attempt, DirectBookingStaysAction $action): string
    {
        return hash('sha256', json_encode([$order->id, $order->stays_reservation_id, $order->payment_status,
            $order->quote_snapshot, $this->attemptHash($attempt), $action->id, $action->status, $action->external_id,
            $action->attempt_count, $action->request_snapshot, $action->response_snapshot], JSON_THROW_ON_ERROR));
    }
}
