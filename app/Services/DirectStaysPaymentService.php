<?php

namespace App\Services;

use App\Enums\DirectBookingOrderStatus;
use App\Models\DirectBookingOrder;
use App\Models\DirectBookingPaymentAttempt;
use App\Models\DirectBookingStaysAction;
use App\Services\Payments\CieloDirectConfiguration;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class DirectStaysPaymentService
{
    public function __construct(
        private readonly StaysExternalApiClient $stays,
        private readonly DirectStaysReservationMatcher $reservationMatcher,
    ) {}

    /** @return array{ready: bool, code: string, message: string} */
    public function confirmPaidReservation(DirectBookingOrder $order): array
    {
        $order->refresh();
        if ($order->status === DirectBookingOrderStatus::Contestado || $order->payment_status === 'charged_back') {
            return $this->result(false, 'gateway_chargeback_requires_review', 'A contestação do pagamento exige revisão operacional; nenhuma confirmação automática foi iniciada.');
        }

        if ($order->origin === 'stays_existing' && $order->status === DirectBookingOrderStatus::EntradaConciliada
            && $order->payment_status === 'approved') {
            return $this->revalidateSettledDeposit($order);
        }

        if (! config('direct-booking.confirmation_enabled', false)) {
            return $this->result(false, 'stays_confirmation_disabled', 'A confirmação automática na Stays permanece desabilitada.');
        }

        if (! in_array($order->status, [
            DirectBookingOrderStatus::PagoEmConfirmacao,
            DirectBookingOrderStatus::AtencaoOperacional,
        ], true)) {
            return $this->result(false, 'confirmation_order_state_changed', 'O estado do pedido não permite iniciar a confirmação automática na Stays.');
        }

        if (DirectBookingStaysAction::query()
            ->where('direct_booking_order_id', $order->id)
            ->where('action_type', 'cancel_reservation')
            ->whereIn('status', ['processing', 'unknown', 'attention_required'])
            ->exists()) {
            return $this->result(false, 'reservation_release_in_progress', 'A liberação da pré-reserva está em andamento ou exige reconciliação. A confirmação Stays foi interrompida.');
        }

        if (! $this->stays->isConfigured()) {
            return $this->attention($order, 'stays_not_configured', 'A Stays não está configurada para confirmar este pedido pago.');
        }

        if ($order->payment_status !== 'approved' || $order->stays_reservation_id === null || $order->expires_at === null) {
            return $this->attention($order, 'paid_order_not_confirmable', 'O pagamento ou a pré-reserva não está em estado confirmado para continuar.');
        }

        $approvedAttempts = DirectBookingPaymentAttempt::query()
            ->where('direct_booking_order_id', $order->id)
            ->where('status', 'approved')
            ->get();
        if ($approvedAttempts->count() !== 1) {
            return $this->attention($order, 'approved_payment_attempt_ambiguous', 'O pedido não tem exatamente uma tentativa aprovada; a confirmação foi interrompida.');
        }

        $attempt = $approvedAttempts->first();
        $attemptAmountCents = MoneyAmount::toCents($attempt->base_amount ?? $attempt->amount);
        $orderAmountCents = MoneyAmount::toCents($order->quote_total);
        if (($attempt->gateway_provider === 'mercadopago_qr_orders'
                ? $attempt->gateway_order_id === null || $attempt->gateway_payment_id === null
                : $attempt->gateway_payment_id === null)
            || $attemptAmountCents === null
            || $attemptAmountCents !== $orderAmountCents
            || $attempt->currency !== $order->currency
            || $order->currency !== 'BRL') {
            return $this->attention($order, 'approved_payment_mismatch', 'O pagamento aprovado não corresponde ao valor e moeda congelados no pedido.');
        }

        if ($order->origin === 'stays_existing') {
            // An approved gateway result is not sufficient for automatic settlement:
            // a late Pix may overlap a new payment or a manual Stays adjustment.
            // Compare the capture time with both deadlines, not the notification time.
            if ($attempt->paid_at === null || $attempt->expires_at === null
                || $attempt->paid_at->greaterThanOrEqualTo($attempt->expires_at)
                || $attempt->paid_at->greaterThanOrEqualTo($order->expires_at)) {
                return $this->attention($order, 'existing_payment_after_expiration', 'O pagamento foi confirmado após o prazo ou sem horário verificável. A reserva exige conferência antes da baixa automática.');
            }

            return $this->confirmExistingReservation($order);
        }

        $reservationEndpoint = '/booking/reservations/'.rawurlencode($order->stays_reservation_id);
        $reservation = $this->stays->get($reservationEndpoint);
        if (! is_array($reservation) || ! $this->matchesReservationForConfirmation($reservation, $order)) {
            return $this->attention($order, 'stays_reservation_mismatch', 'A reserva consultada na Stays não corresponde ao imóvel, datas, hóspedes e valores do pedido.');
        }

        if (($reservation['type'] ?? null) === 'reserved' && $order->expires_at->isPast()) {
            return $this->attention($order, 'payment_approved_after_hold', 'O pagamento foi aprovado após o prazo interno da pré-reserva; nenhum lançamento financeiro ou confirmação será enviado à Stays antes da conferência operacional.');
        }

        $paymentResult = $this->ensureStaysPaymentRecorded($order, $attempt);
        if (! $paymentResult['ready']) {
            return $paymentResult;
        }

        $reservation = $this->stays->get($reservationEndpoint);
        if (! is_array($reservation) || ! $this->matchesReservationForConfirmation($reservation, $order)) {
            return $this->attention($order, 'stays_reservation_changed_during_confirmation', 'A reserva mudou após o lançamento do pagamento na Stays; a confirmação foi interrompida para revisão operacional.');
        }

        if (($reservation['type'] ?? null) === 'reserved' && $order->expires_at->isPast()) {
            return $this->attention($order, 'payment_approved_after_hold', 'A retenção venceu durante a reconciliação do pagamento; a reserva não será confirmada automaticamente.');
        }

        if (($reservation['type'] ?? null) === 'booked') {
            $action = $this->action($order, 'confirm_reservation', ['type' => 'booked']);
            if ($action->status !== 'succeeded') {
                $this->markActionSucceeded($action, (string) $order->stays_reservation_id, $this->safeReservationSnapshot($reservation));
            }

            return $this->markConfirmed($order, $reservation);
        }
        if (($reservation['type'] ?? null) !== 'reserved') {
            return $this->attention($order, 'stays_reservation_not_bookable', 'A reserva Stays não está em estado reserved; a confirmação automática foi interrompida.');
        }

        return $this->confirmReservationType($order, $reservationEndpoint, $reservation);
    }

    /** @return array{ready: bool, code: string, message: string} */
    private function confirmExistingReservation(DirectBookingOrder $order): array
    {
        if (! config('direct-booking.existing_reservation_checkout_enabled', false)) {
            return $this->attention($order, 'existing_checkout_disabled', 'A conciliação da reserva existente está desativada e exige conferência.');
        }
        $snapshot = is_array($order->quote_snapshot) ? ($order->quote_snapshot['existing_reservation'] ?? null) : null;
        if (! is_array($snapshot)) {
            return $this->attention($order, 'existing_snapshot_missing', 'Os dados da reserva precisam de conferência.');
        }

        $result = app(ExistingReservationSettlement::class)->settle($order);
        if (! $result['ready']) {
            return $this->attention($order, $result['code'], 'O pagamento aprovado requer conferência antes da confirmação da reserva.');
        }
        $endpoint = '/booking/reservations/'.rawurlencode((string) $order->stays_reservation_id);
        $reservation = $this->stays->get($endpoint);
        $guard = app(ExistingReservationPaymentGuard::class);
        if (! is_array($reservation) || ! $guard->matchesReservation($reservation, $snapshot, allowConfirmedTransition: true)) {
            return $this->attention($order, 'existing_reservation_changed', 'O estado da reserva mudou após o pagamento e requer conferência.');
        }
        if (! $guard->hasFullyPaidReservation($reservation, $snapshot)) {
            if (($snapshot['payment_plan'] ?? null) === 'deposit' && ($reservation['type'] ?? null) === 'reserved'
                && $this->confirmExistingDepositReservation($order, $snapshot, $endpoint, $reservation)) {
                return $this->result(true, 'existing_deposit_settled', 'Entrada registrada e reserva confirmada. O saldo restante permanece pendente.');
            }

            if (($snapshot['payment_plan'] ?? null) === 'deposit' && ($reservation['type'] ?? null) === 'booked'
                && $this->markVerifiedDeposit($order, $snapshot)) {
                return $this->result(true, 'existing_deposit_settled', 'Entrada registrada e reserva confirmada. O saldo restante permanece pendente.');
            }

            return $this->attention($order, 'existing_balance_remaining', 'O pagamento foi registrado, mas o saldo total da reserva ainda não aparece como pago na Stays.');
        }

        $action = $this->action($order, 'confirm_reservation', ['type' => 'booked']);
        if (($reservation['type'] ?? null) === 'booked') {
            if ($action->status !== 'succeeded') {
                $this->markActionSucceeded($action, (string) $order->stays_reservation_id, $this->safeExistingReservationSnapshot($reservation));
            }

            return $this->markConfirmed($order, $reservation);
        }
        if ($action->attempt_count > 0 || $action->status !== 'pending') {
            return $this->markAttention($action, $order, 'existing_confirmation_unconfirmed', 'A confirmação anterior exige conferência; nenhuma repetição foi enviada.');
        }
        $claim = $this->claim($action, $order);
        if (! $claim['claimed']) {
            return $this->result(false, $claim['status'], 'A confirmação da reserva já está em andamento ou requer conferência.');
        }
        $latest = $this->stays->get($endpoint);
        if (! is_array($latest) || ! $guard->matchesReservation($latest, $snapshot, allowConfirmedTransition: true)
            || ! $guard->hasFullyPaidReservation($latest, $snapshot) || ($latest['type'] ?? null) !== 'reserved') {
            return $this->markAttention($action, $order, 'existing_reservation_changed', 'O estado da reserva mudou antes da confirmação.');
        }
        $order->refresh();
        if ($order->payment_status !== 'approved' || ! in_array($order->status, [DirectBookingOrderStatus::PagoEmConfirmacao, DirectBookingOrderStatus::AtencaoOperacional], true)) {
            return $this->markAttention($action, $order, 'existing_payment_state_changed', 'O pagamento mudou antes da confirmação da reserva.');
        }
        $this->stays->request('PATCH', $endpoint, payload: ['type' => 'booked']);
        $verified = $this->stays->get($endpoint);
        if (! is_array($verified) || ($verified['type'] ?? null) !== 'booked'
            || ! $guard->matchesReservation($verified, $snapshot, allowConfirmedTransition: true)
            || ! $guard->hasFullyPaidReservation($verified, $snapshot)) {
            return $this->markAttention($action, $order, 'existing_confirmation_unconfirmed', 'A Stays não confirmou a reserva. Nenhuma repetição automática foi enviada.');
        }
        $this->markActionSucceeded($action, (string) $order->stays_reservation_id, $this->safeExistingReservationSnapshot($verified));

        return $this->markConfirmed($order, $verified);
    }

    /** @param array<string, mixed> $snapshot
     * @param  array<string, mixed>  $reservation
     */
    private function confirmExistingDepositReservation(DirectBookingOrder $order, array $snapshot, string $endpoint, array $reservation): bool
    {
        if (! $this->hasVerifiedDepositBalance($order, $snapshot)) {
            return false;
        }

        $action = $this->action($order, 'confirm_reservation', ['type' => 'booked', 'payment_plan' => 'deposit']);
        if ($action->status === 'succeeded') {
            return $this->markVerifiedDeposit($order, $snapshot);
        }
        if ($action->attempt_count > 0 || $action->status !== 'pending') {
            $this->markAttention($action, $order, 'existing_confirmation_unconfirmed', 'A confirmação anterior exige conferência; nenhuma repetição foi enviada.');

            return false;
        }

        $claim = $this->claim($action, $order);
        if (! $claim['claimed']) {
            return false;
        }

        $latest = $this->stays->get($endpoint);
        if (! is_array($latest) || ! app(ExistingReservationPaymentGuard::class)->matchesReservation($latest, $snapshot, allowConfirmedTransition: true)
            || ($latest['type'] ?? null) !== 'reserved' || ! $this->hasVerifiedDepositBalance($order, $snapshot)) {
            $this->markAttention($action, $order, 'existing_reservation_changed', 'A reserva ou a entrada mudou antes da confirmação.');

            return false;
        }

        $order->refresh();
        if ($order->payment_status !== 'approved'
            || ! in_array($order->status, [DirectBookingOrderStatus::PagoEmConfirmacao, DirectBookingOrderStatus::AtencaoOperacional], true)) {
            $this->markAttention($action, $order, 'existing_payment_state_changed', 'O estado do pagamento mudou antes da confirmação.');

            return false;
        }

        $this->stays->request('PATCH', $endpoint, payload: ['type' => 'booked']);
        $verified = $this->stays->get($endpoint);
        if (! is_array($verified) || ($verified['type'] ?? null) !== 'booked'
            || ! app(ExistingReservationPaymentGuard::class)->matchesReservation($verified, $snapshot, allowConfirmedTransition: true)
            || ! $this->hasVerifiedDepositBalance($order, $snapshot)) {
            $this->markAttention($action, $order, 'existing_confirmation_unconfirmed', 'A Stays não confirmou a reserva mantendo o saldo restante em aberto.');

            return false;
        }

        $this->markActionSucceeded($action, (string) $order->stays_reservation_id, $this->safeExistingReservationSnapshot($verified));

        return $this->markVerifiedDeposit($order, $snapshot);
    }

    /** @param array<string, mixed> $snapshot */
    private function hasVerifiedDepositBalance(DirectBookingOrder $order, array $snapshot): bool
    {
        if (config('direct-booking.experimental_existing_deposit_enabled', false) !== true
            || config('direct-booking.experimental_existing_cycle_settlement_enabled', false) !== true
            || config('direct-booking.experimental_existing_ledger_audit_enabled', false) !== true) {
            return false;
        }

        $cycle = DB::table('existing_reservation_payment_cycles')->where('direct_booking_order_id', $order->id)
            ->where('state', 'settled')->first();
        if ($cycle === null) {
            return false;
        }

        $audit = app(ExperimentalExistingCycleSettlement::class)->revalidateHistorical($cycle);

        return is_array($audit) && is_int($audit['balance_cents'] ?? null) && $audit['balance_cents'] > 0
            && ($audit['total_cents'] ?? null) === ($snapshot['reservation_total_cents'] ?? null);
    }

    /** @return array{ready: bool, code: string, message: string} */
    private function revalidateSettledDeposit(DirectBookingOrder $order): array
    {
        $verificationId = $this->beginDepositVerification($order);
        $unverified = function () use ($order, $verificationId): array {
            if ($verificationId !== null) {
                $this->recordDepositVerification($order, $verificationId, false);
            }

            return $this->result(false, 'existing_deposit_revalidation_required', 'Não foi possível confirmar novamente a entrada na Stays. Consulte o atendimento.');
        };
        $snapshot = $order->quote_snapshot['existing_reservation'] ?? null;
        if ($verificationId === null || ! is_array($snapshot) || ($snapshot['payment_plan'] ?? null) !== 'deposit'
            || ! is_string($order->stays_reservation_id) || $order->stays_reservation_id === ''
            || config('direct-booking.experimental_existing_deposit_enabled', false) !== true
            || config('direct-booking.experimental_existing_ledger_audit_enabled', false) !== true
            || config('direct-booking.experimental_existing_cycle_settlement_enabled', false) !== true) {
            return $unverified();
        }
        $cycle = DB::table('existing_reservation_payment_cycles')->where('direct_booking_order_id', $order->id)
            ->where('state', 'settled')->first();
        if ($cycle === null || ! is_string($cycle->settlement_proof_hash)) {
            return $unverified();
        }
        // Revalidation reads the Stays outside the reservation lock. The local
        // proof is checked again afterwards before reporting a successful replay.
        $audit = app(ExperimentalExistingCycleSettlement::class)->revalidateHistorical($cycle);
        if (! is_array($audit) || ($audit['total_cents'] ?? null) !== ($snapshot['reservation_total_cents'] ?? null)) {
            return $unverified();
        }
        $verified = app(ExistingReservationPaymentLock::class)->synchronized($order->stays_reservation_id, function () use ($order, $snapshot, $cycle, $verificationId): bool {
            $locked = DirectBookingOrder::query()->lockForUpdate()->find($order->id);
            $current = DB::table('existing_reservation_payment_cycles')->where('id', $cycle->id)->lockForUpdate()->first();

            $latestStart = collect($locked?->operational_events ?? [])->filter(fn ($event) => is_array($event) && ($event['event'] ?? null) === 'existing_deposit_verification_started')->last();
            if (($latestStart['id'] ?? null) !== $verificationId) {
                return false;
            }
            $valid = $locked !== null && $current !== null && $locked->origin === 'stays_existing'
                && $locked->status === DirectBookingOrderStatus::EntradaConciliada && $locked->payment_status === 'approved'
                && ($locked->quote_snapshot['existing_reservation'] ?? null) === $snapshot
                && is_string($current->settlement_proof_hash) && hash_equals($cycle->settlement_proof_hash, $current->settlement_proof_hash)
                && config('direct-booking.experimental_existing_deposit_enabled', false) === true
                && config('direct-booking.experimental_existing_ledger_audit_enabled', false) === true
                && app(ExperimentalExistingCycleSettlement::class)->recordedProofValid($current);
            if ($valid) {
                $events = $locked->operational_events ?? [];
                $events[] = ['event' => 'existing_deposit_verification', 'id' => $verificationId, 'verified' => true, 'at' => now()->toISOString()];
                $locked->operational_events = $events;
                $locked->deposit_verification_due_at = now()->addSeconds(max(3600, (int) config('direct-booking.settled_payment_reconciliation_interval_seconds', 86400)));
                $locked->save();
            }

            return $valid;
        });

        if (! $verified) {
            return $unverified();
        }

        return $this->result(true, 'existing_deposit_settled', 'Entrada registrada. Consulte o saldo atual da reserva.');
    }

    private function beginDepositVerification(DirectBookingOrder $order): ?string
    {
        return DB::transaction(function () use ($order): ?string {
            $locked = DirectBookingOrder::query()->lockForUpdate()->find($order->id);
            if (! $locked || $locked->origin !== 'stays_existing' || $locked->status !== DirectBookingOrderStatus::EntradaConciliada || $locked->payment_status !== 'approved') {
                return null;
            }
            $id = (string) Str::uuid();
            $events = $locked->operational_events ?? [];
            $events[] = ['event' => 'existing_deposit_verification_started', 'id' => $id, 'at' => now()->toISOString()];
            $locked->deposit_verification_due_at = now()->addSeconds(min(max(3600, (int) config('direct-booking.settled_payment_reconciliation_interval_seconds', 86400)), max(60, (int) config('direct-booking.payment_reconciliation_interval_seconds', 300))));
            $locked->operational_events = $events;
            $locked->save();

            return $id;
        });
    }

    private function recordDepositVerification(DirectBookingOrder $order, string $verificationId, bool $verified): void
    {
        DB::transaction(function () use ($order, $verificationId, $verified): void {
            $locked = DirectBookingOrder::query()->lockForUpdate()->find($order->id);
            if (! $locked || $locked->origin !== 'stays_existing' || $locked->status !== DirectBookingOrderStatus::EntradaConciliada || $locked->payment_status !== 'approved') {
                return;
            }
            $events = $locked->operational_events ?? [];
            $latestStart = collect($events)->filter(fn ($event) => is_array($event) && ($event['event'] ?? null) === 'existing_deposit_verification_started')->last();
            if (($latestStart['id'] ?? null) !== $verificationId) {
                return;
            }
            $events[] = ['event' => 'existing_deposit_verification', 'id' => $verificationId, 'verified' => $verified, 'at' => now()->toISOString()];
            $locked->operational_events = $events;
            $locked->save();
        });
    }

    /** @param array<string, mixed> $snapshot */
    private function markVerifiedDeposit(DirectBookingOrder $order, array $snapshot): bool
    {
        if (config('direct-booking.experimental_existing_deposit_enabled', false) !== true
            || config('direct-booking.experimental_existing_cycle_settlement_enabled', false) !== true
            || config('direct-booking.experimental_existing_ledger_audit_enabled', false) !== true
            || ! is_string($order->stays_reservation_id)) {
            return false;
        }
        $cycle = DB::table('existing_reservation_payment_cycles')->where('direct_booking_order_id', $order->id)
            ->where('state', 'settled')->first();
        if ($cycle === null || ! is_string($cycle->settlement_proof_hash)) {
            return false;
        }
        $audit = app(ExperimentalExistingCycleSettlement::class)->revalidateHistorical($cycle);
        if (! is_array($audit) || ! is_int($audit['balance_cents'] ?? null) || $audit['balance_cents'] <= 0
            || ($audit['total_cents'] ?? null) !== ($snapshot['reservation_total_cents'] ?? null)) {
            return false;
        }

        return app(ExistingReservationPaymentLock::class)->synchronized($order->stays_reservation_id, function () use ($order, $snapshot, $cycle): bool {
            $locked = DirectBookingOrder::query()->lockForUpdate()->find($order->id);
            $current = DB::table('existing_reservation_payment_cycles')->where('id', $cycle->id)->lockForUpdate()->first();
            if (! $locked || ! $current || $locked->origin !== 'stays_existing' || $locked->payment_status !== 'approved'
                || ($locked->quote_snapshot['existing_reservation'] ?? null) !== $snapshot
                || ! in_array($locked->status, [DirectBookingOrderStatus::PagoEmConfirmacao, DirectBookingOrderStatus::AtencaoOperacional], true)
                || ! is_string($current->settlement_proof_hash) || ! hash_equals($cycle->settlement_proof_hash, $current->settlement_proof_hash)
                || ! app(ExperimentalExistingCycleSettlement::class)->recordedProofValid($current)
                || config('direct-booking.experimental_existing_deposit_enabled', false) !== true
                || config('direct-booking.experimental_existing_ledger_audit_enabled', false) !== true) {
                return false;
            }
            $locked->transitionTo(DirectBookingOrderStatus::EntradaConciliada, ['source' => 'existing_deposit_settled']);
            $locked->reservation_status = 'booked';
            $events = $locked->operational_events ?? [];
            $events[] = ['event' => 'existing_deposit_reservation_confirmed', 'at' => now()->toISOString(), 'snapshot' => $snapshot];
            $locked->operational_events = $events;
            $locked->save();

            return true;
        });
    }

    /** @return array{ready: bool, code: string, message: string} */
    private function ensureStaysPaymentRecorded(DirectBookingOrder $order, DirectBookingPaymentAttempt $attempt): array
    {
        $paymentType = config('direct-booking.stays_payment_type');
        $providerId = $this->paymentProviderId($attempt);
        if (! in_array($paymentType, ['credit', 'debit'], true) || ! is_string($providerId) || trim($providerId) === '') {
            return $this->attention($order, 'stays_payment_mapping_unconfigured', 'O tipo e o provedor do lançamento financeiro Stays ainda não foram aprovados e configurados.');
        }

        $gateway = match ($attempt->gateway_provider) {
            'cielo', 'cielo_sandbox' => ['marker' => 'CIELO', 'name' => 'CRCN Cielo'],
            'cielo_checkout' => ['marker' => 'CIELO_CHECKOUT', 'name' => 'CRCN Checkout Cielo'],
            'mercadopago_qr_orders' => ['marker' => 'MERCADO_PAGO', 'name' => 'CRCN Mercado Pago QR Orders'],
            default => ['marker' => 'MP', 'name' => 'CRCN Mercado Pago'],
        };
        $marker = 'CRCN_DIRECT_ORDER:'.$order->id.':'.$gateway['marker'].':'.$attempt->gateway_payment_id;
        $legacyMarker = $attempt->gateway_provider === 'mercadopago'
            ? $marker
            : 'CRCN_DIRECT_ORDER:'.$order->id.':MP:'.$attempt->gateway_payment_id;
        $qrOrderMarker = $attempt->gateway_provider === 'mercadopago_qr_orders' && $attempt->gateway_order_id !== null
            ? 'CRCN_DIRECT_ORDER:'.$order->id.':MP_QR_ORDERS:'.$attempt->gateway_order_id
            : $marker;
        $paidAt = $attempt->paid_at?->toDateString() ?? now()->toDateString();
        $paymentName = $gateway['name'];
        if (CieloDirectConfiguration::isProvider($attempt->gateway_provider) && $attempt->payment_method === 'pix') {
            $paymentName = 'Pix API Cielo';
        } elseif ($attempt->gateway_provider === 'mercadopago_qr_orders' && $attempt->payment_method === 'pix') {
            $paymentName = 'Mercado Pago Pix';
        } elseif (CieloDirectConfiguration::isProvider($attempt->gateway_provider) && $attempt->payment_method === 'card' && $attempt->installments >= 1 && $attempt->installments <= 6) {
            $paymentName = 'Cartão API Cielo '.$attempt->installments.'x';
        }
        $payload = [
            'type' => $paymentType,
            '_f_val' => (float) ($attempt->base_amount ?? $attempt->amount),
            'status' => 'completed',
            'expirationDate' => $attempt->expires_at?->toDateString() ?? $paidAt,
            'paymentDate' => $paidAt,
            'name' => $paymentName,
            'desc' => $marker,
        ];
        $payload['_idpaymentProvider'] = trim($providerId);

        $endpoint = '/booking/reservations/'.rawurlencode((string) $order->stays_reservation_id).'/payments';
        $payments = $this->findPayments($endpoint);
        if ($payments === null) {
            return $this->attention($order, 'stays_payment_lookup_failed', 'Não foi possível consultar os lançamentos da reserva Stays.');
        }

        $matches = collect($payments)
            ->filter(fn (array $payment): bool => in_array(($payment['desc'] ?? null), [$marker, $legacyMarker, $qrOrderMarker], true))
            ->values();
        if ($matches->count() > 1) {
            return $this->attention($order, 'stays_payment_duplicate', 'Há mais de um lançamento Stays para o pagamento; a confirmação foi interrompida.');
        }

        $action = $this->action($order, 'register_payment', $payload);
        if ($matches->count() === 1) {
            if (($matches->first()['status'] ?? null) === 'pending') {
                return $this->completePendingPayment($order, $attempt, $action, $matches->first(), $payload, $endpoint);
            }
            if (! $this->matchesPayment($matches->first(), $attempt)) {
                return $this->markAttention($action, $order, 'stays_payment_mismatch', 'O lançamento encontrado na Stays não corresponde ao valor e estado aprovados.');
            }

            $this->markActionSucceeded($action, (string) ($matches->first()['_id'] ?? ''), $this->safePaymentSnapshot($matches->first()));

            return $this->result(true, 'stays_payment_recorded', 'O pagamento aprovado está registrado na Stays.');
        }

        if ($action->attempt_count > 0 || ! in_array($action->status, ['pending'], true)) {
            return $this->markAttention($action, $order, 'stays_payment_write_unknown', 'A escrita anterior do pagamento não pode ser reconciliada; não será repetida automaticamente.');
        }

        $claim = $this->claim($action, $order);
        if (! $claim['claimed']) {
            return $this->result(false, $claim['status'], 'O lançamento do pagamento Stays já está em andamento ou requer revisão.');
        }

        $response = $this->stays->request('POST', $endpoint, payload: $payload);
        if ($response?->successful()) {
            $createdPayment = $response->json();
            if (is_array($createdPayment) && $this->matchesPayment($createdPayment, $attempt) && ($createdPayment['desc'] ?? null) === $marker) {
                $this->markActionSucceeded($action, (string) ($createdPayment['_id'] ?? ''), $this->safePaymentSnapshot($createdPayment));

                return $this->result(true, 'stays_payment_recorded', 'O pagamento aprovado está registrado na Stays.');
            }
        }

        $paymentsAfterWrite = $this->findPayments($endpoint);
        $reconciled = $paymentsAfterWrite === null
            ? collect()
            : collect($paymentsAfterWrite)
                ->filter(fn (array $payment): bool => in_array(($payment['desc'] ?? null), [$marker, $legacyMarker, $qrOrderMarker], true))
                ->values();
        if ($reconciled->count() === 1 && $this->matchesPayment($reconciled->first(), $attempt)) {
            $this->markActionSucceeded($action, (string) ($reconciled->first()['_id'] ?? ''), $this->safePaymentSnapshot($reconciled->first()));

            return $this->result(true, 'stays_payment_recorded', 'O pagamento aprovado foi localizado na Stays após a escrita.');
        }

        return $this->markAttention($action, $order, 'stays_payment_write_unknown', 'A Stays não confirmou o lançamento do pagamento; nenhuma repetição automática será feita.');
    }

    /** @param array<string, mixed> $payment
     * @param  array<string, mixed>  $payload
     * @return array{ready: bool, code: string, message: string}
     */
    private function completePendingPayment(DirectBookingOrder $order, DirectBookingPaymentAttempt $attempt, DirectBookingStaysAction $action, array $payment, array $payload, string $endpoint): array
    {
        $paymentId = $payment['_id'] ?? null;
        $recordedPendingId = $order->staysActions()->where('action_type', 'register_pending_payment')->where('status', 'succeeded')->value('external_id');
        if (! $this->matchesPaymentDetails($payment, $attempt)
            || ! is_string($paymentId) || trim($paymentId) === ''
            || ($recordedPendingId !== null && $recordedPendingId !== $paymentId)
            || filled($payment['paymentDate'] ?? null)
            || ($payment['readonly'] ?? false) !== false) {
            return $this->markAttention($action, $order, 'stays_pending_payment_mismatch', 'O lançamento pendente não corresponde ao pagamento aprovado ou não permite alteração. Nenhuma baixa foi enviada.');
        }
        if ($action->attempt_count > 0 || $action->status !== 'pending') {
            return $this->markAttention($action, $order, 'stays_payment_write_unknown', 'A baixa anterior ainda não foi confirmada na Stays. A alteração não será repetida e nenhum lançamento duplicado será criado.');
        }
        $claim = $this->claim($action, $order);
        if (! $claim['claimed']) {
            return $this->result(false, $claim['status'], 'A baixa do pagamento pendente está em andamento ou requer revisão.');
        }

        $this->stays->request('PATCH', $endpoint.'/'.rawurlencode($paymentId), payload: [
            'paymentDate' => $payload['paymentDate'],
            'name' => $payload['name'],
        ]);

        $payments = $this->findPayments($endpoint);
        $matches = collect($payments ?? [])->filter(fn (array $candidate): bool => ($candidate['desc'] ?? null) === ($payment['desc'] ?? null))->values();
        if ($matches->count() === 1
            && ($matches->first()['_id'] ?? null) === $paymentId
            && $this->matchesPayment($matches->first(), $attempt)
            && ($matches->first()['paymentDate'] ?? null) === $payload['paymentDate']) {
            $this->markActionSucceeded($action, $paymentId, $this->safePaymentSnapshot($matches->first()));

            return $this->result(true, 'stays_payment_recorded', 'O mesmo lançamento pendente foi baixado na Stays após confirmação do gateway.');
        }

        return $this->markAttention($action, $order, 'stays_payment_write_unknown', 'A consulta não confirmou a baixa do lançamento pendente. Nenhuma reserva será confirmada nem será criado outro lançamento.');
    }

    /** @return array{ready: bool, code: string, message: string} */
    private function confirmReservationType(DirectBookingOrder $order, string $endpoint, array $reservation): array
    {
        $order->refresh();
        if (! in_array($order->status, [
            DirectBookingOrderStatus::PagoEmConfirmacao,
            DirectBookingOrderStatus::AtencaoOperacional,
        ], true)) {
            return $this->result(false, 'confirmation_order_state_changed', 'O estado do pedido mudou antes da confirmação; nenhuma alteração foi enviada à Stays.');
        }

        if ($order->payment_status !== 'approved') {
            return $this->attention($order, 'confirmation_payment_state_changed', 'O pagamento deixou de estar aprovado antes da confirmação; nenhuma alteração foi enviada à Stays.');
        }

        if ($order->expires_at === null || $order->expires_at->isPast()) {
            return $this->attention($order, 'payment_approved_after_hold', 'A retenção venceu antes da confirmação na Stays; a reserva não será alterada automaticamente.');
        }

        $action = $this->action($order, 'confirm_reservation', ['type' => 'booked']);
        if ($action->status === 'succeeded') {
            return $this->markAttention($action, $order, 'stays_booking_state_regressed', 'A reserva voltou a reserved após confirmação anterior; revisão operacional necessária.');
        }

        $claim = $this->claim($action, $order);
        if (! $claim['claimed']) {
            return $this->result(false, $claim['status'], 'A confirmação Stays já está em andamento ou requer revisão.');
        }

        if ($claim['previousAttempts'] > 0) {
            return $this->markAttention($action, $order, 'stays_booking_write_unknown', 'A confirmação anterior não foi concluída; a alteração não será repetida sem revisão.');
        }

        $order->refresh();
        $stateError = match (true) {
            ! in_array($order->status, [DirectBookingOrderStatus::PagoEmConfirmacao, DirectBookingOrderStatus::AtencaoOperacional], true) => ['confirmation_order_state_changed', 'O estado do pedido mudou antes da confirmação; nenhuma alteração foi enviada à Stays.'],
            $order->payment_status !== 'approved' => ['confirmation_payment_state_changed', 'O pagamento deixou de estar aprovado antes da confirmação; nenhuma alteração foi enviada à Stays.'],
            $order->expires_at === null || $order->expires_at->isPast() => ['payment_approved_after_hold', 'A retenção venceu antes da confirmação na Stays; a reserva não será alterada automaticamente.'],
            default => null,
        };
        if ($stateError !== null) {
            $action->forceFill([
                'status' => 'attention_required',
                'attention_required_at' => now(),
                'error_code' => $stateError[0],
                'error_message' => $stateError[1],
            ])->save();

            return $this->result(false, $stateError[0], $stateError[1]);
        }

        $this->stays->request('PATCH', $endpoint, payload: ['type' => 'booked']);
        $verified = $this->stays->get($endpoint);
        if (! is_array($verified) || ! $this->matchesBookedReservation($verified, $order)) {
            return $this->markAttention($action, $order, 'stays_booking_not_confirmed', 'A Stays não confirmou type=booked após a alteração.');
        }

        $safeSnapshot = $this->safeReservationSnapshot($verified);
        $this->markActionSucceeded($action, (string) $order->stays_reservation_id, $safeSnapshot);

        return $this->markConfirmed($order, $verified);
    }

    /** @return array<int, array<string, mixed>>|null */
    private function findPayments(string $endpoint): ?array
    {
        $response = $this->stays->get($endpoint);
        if (! is_array($response)) {
            return null;
        }

        if (array_is_list($response)) {
            $payments = $response;
        } else {
            $payments = $response['payments'] ?? $response['data'] ?? null;
        }
        if (! is_array($payments)) {
            return null;
        }

        if (! array_is_list($payments)) {
            return null;
        }

        foreach ($payments as $payment) {
            if (! is_array($payment)) {
                return null;
            }
        }

        return array_values($payments);
    }

    /** @param array<string, mixed> $payment */
    private function matchesPayment(array $payment, DirectBookingPaymentAttempt $attempt): bool
    {
        return $this->matchesPaymentDetails($payment, $attempt) && ($payment['status'] ?? null) === 'completed';
    }

    /** @param array<string, mixed> $payment */
    private function matchesPaymentDetails(array $payment, DirectBookingPaymentAttempt $attempt): bool
    {
        $paymentAmountCents = MoneyAmount::toCents($payment['_f_val'] ?? null);
        $attemptAmountCents = MoneyAmount::toCents($attempt->base_amount ?? $attempt->amount);

        $knownProviderIds = array_filter([
            $this->paymentProviderId($attempt),
            config('direct-booking.stays_payment_provider_id'),
            ...$attempt->order->staysActions()->whereIn('action_type', ['register_payment', 'register_pending_payment'])->get()->map(fn ($action) => $action->request_snapshot['_idpaymentProvider'] ?? null)->all(),
        ], fn ($id): bool => is_string($id) && trim($id) !== '');

        return $paymentAmountCents !== null
            && $attemptAmountCents !== null
            && $paymentAmountCents === $attemptAmountCents
            && ($payment['type'] ?? null) === config('direct-booking.stays_payment_type')
            && in_array((string) ($payment['_idpaymentProvider'] ?? ''), $knownProviderIds, true);
    }

    private function paymentProviderId(DirectBookingPaymentAttempt $attempt): mixed
    {
        if ($attempt->gateway_provider === 'mercadopago_qr_orders') {
            return config('direct-booking.stays_mercadopago_pix_provider_id');
        }
        if (CieloDirectConfiguration::isProvider($attempt->gateway_provider)) {
            $specific = match ($attempt->payment_method) {
                'pix' => config('direct-booking.stays_cielo_pix_provider_id'),
                'card' => $attempt->installments >= 1 && $attempt->installments <= 6
                    ? config('direct-booking.stays_cielo_card_provider_ids.'.$attempt->installments)
                    : null,
                default => null,
            };
            if (is_string($specific) && trim($specific) !== '') {
                return trim($specific);
            }
        }

        return config('direct-booking.stays_payment_provider_id');
    }

    /** @param array<string, mixed> $reservation */
    private function matchesReservationForConfirmation(array $reservation, DirectBookingOrder $order): bool
    {
        if (! $this->reservationMatcher->matchesIdentity($reservation, $order)) {
            return false;
        }

        return match ($reservation['type'] ?? null) {
            'reserved' => $this->reservationMatcher->matchesCommercialDetails($reservation, $order),
            'booked' => $this->reservationMatcher->matchesProvidedCommercialDetails($reservation, $order),
            default => false,
        };
    }

    /** @param array<string, mixed> $reservation */
    private function matchesBookedReservation(array $reservation, DirectBookingOrder $order): bool
    {
        return ($reservation['type'] ?? null) === 'booked'
            && $this->reservationMatcher->matchesIdentity($reservation, $order)
            && $this->reservationMatcher->matchesProvidedCommercialDetails($reservation, $order);
    }

    /** @param array<string, mixed> $reservation
     * @return array{ready: bool, code: string, message: string}
     */
    private function markConfirmed(DirectBookingOrder $order, array $reservation): array
    {
        $snapshot = $this->safeReservationSnapshot($reservation);
        DB::transaction(function () use ($order, $snapshot): void {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $paymentStillApproved = $lockedOrder->payment_status === 'approved';
            $canConfirmLocally = in_array($lockedOrder->status, [
                DirectBookingOrderStatus::PagoEmConfirmacao,
                DirectBookingOrderStatus::AtencaoOperacional,
                DirectBookingOrderStatus::Confirmado,
            ], true);
            if ($paymentStillApproved && $canConfirmLocally && $lockedOrder->status !== DirectBookingOrderStatus::Confirmado) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::Confirmado, ['source' => 'stays_booked_verified', 'external_id' => $lockedOrder->stays_reservation_id]);
            } elseif ((! $paymentStillApproved || ! $canConfirmLocally)
                && ! in_array($lockedOrder->status, [
                    DirectBookingOrderStatus::Contestado,
                    DirectBookingOrderStatus::ReembolsoPendente,
                    DirectBookingOrderStatus::Reembolsado,
                    DirectBookingOrderStatus::Concluido,
                ], true)) {
                if ($lockedOrder->status !== DirectBookingOrderStatus::AtencaoOperacional) {
                    $lockedOrder->transitionTo(DirectBookingOrderStatus::AtencaoOperacional, ['source' => 'stays_booked_requires_review']);
                }
            }
            $lockedOrder->reservation_status = 'booked';
            $requiresReview = ! $paymentStillApproved || ! $canConfirmLocally;
            $events = $lockedOrder->operational_events ?? [];
            $event = [
                'event' => $paymentStillApproved && $canConfirmLocally ? 'stays_booked_confirmed' : 'stays_booked_requires_review',
                'at' => now()->toISOString(),
                'snapshot' => $snapshot,
            ];
            if ($requiresReview) {
                $event['source'] = 'stays';
                $event['status'] = $lockedOrder->status->value;
                $event['code'] = 'stays_booked_requires_review';
            }
            $events[] = $event;
            $lockedOrder->operational_events = $events;
            $lockedOrder->save();
        });

        $order->refresh();
        if ($order->status !== DirectBookingOrderStatus::Confirmado) {
            return $this->result(false, 'confirmation_state_changed', 'A reserva foi verificada, mas o estado local requer reconciliação.');
        }

        return $this->result(true, 'booking_confirmed', 'Pagamento aprovado e reserva Stays confirmada.');
    }

    /** @param array<string, mixed> $payment
     * @return array<string, mixed>
     */
    private function safePaymentSnapshot(array $payment): array
    {
        return array_intersect_key($payment, array_flip(['_id', '_idpaymentProvider', 'type', '_f_val', 'status', 'expirationDate', 'paymentDate', 'name', 'desc']));
    }

    /** @param array<string, mixed> $reservation
     * @return array<string, mixed>
     */
    private function safeReservationSnapshot(array $reservation): array
    {
        return array_intersect_key($reservation, array_flip(['_id', 'id', 'partnerCode', '_idlisting', '_idclient', 'type', 'checkInDate', 'checkInTime', 'checkOutDate', 'checkOutTime', 'guests', 'price']));
    }

    /** @param array<string, mixed> $reservation
     * @return array<string, mixed>
     */
    private function safeExistingReservationSnapshot(array $reservation): array
    {
        return array_diff_key($this->safeReservationSnapshot($reservation), ['partnerCode' => true]);
    }

    private function action(DirectBookingOrder $order, string $type, array $payload): DirectBookingStaysAction
    {
        try {
            return DirectBookingStaysAction::query()->firstOrCreate(
                ['direct_booking_order_id' => $order->id, 'action_type' => $type],
                ['status' => 'pending', 'idempotency_key' => 'direct-booking:'.$order->id.':'.$type, 'request_snapshot' => $payload],
            );
        } catch (UniqueConstraintViolationException) {
            return DirectBookingStaysAction::query()->where('direct_booking_order_id', $order->id)->where('action_type', $type)->firstOrFail();
        }
    }

    /** @return array{claimed: bool, status: string, previousAttempts: int} */
    private function claim(DirectBookingStaysAction $action, DirectBookingOrder $order): array
    {
        return DB::transaction(function () use ($action, $order): array {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $locked = DirectBookingStaysAction::query()->lockForUpdate()->findOrFail($action->id);
            $previousAttempts = $locked->attempt_count;
            $previousStatus = $locked->status;
            if (! in_array($lockedOrder->status, [
                DirectBookingOrderStatus::PagoEmConfirmacao,
                DirectBookingOrderStatus::AtencaoOperacional,
            ], true) || $lockedOrder->payment_status !== 'approved' || $lockedOrder->stays_reservation_id === null) {
                return ['claimed' => false, 'status' => 'order_not_confirmable', 'previousAttempts' => $previousAttempts];
            }

            $releaseInProgress = DirectBookingStaysAction::query()
                ->where('direct_booking_order_id', $lockedOrder->id)
                ->where('action_type', 'cancel_reservation')
                ->whereIn('status', ['processing', 'unknown', 'attention_required'])
                ->exists();
            if ($releaseInProgress) {
                return ['claimed' => false, 'status' => 'reservation_release_in_progress', 'previousAttempts' => $previousAttempts];
            }

            $timeout = max(10, (int) config('direct-booking.reservation_claim_timeout_seconds', 60));
            if (in_array($previousStatus, ['processing', 'attention_required'], true) && $locked->last_attempt_at?->greaterThan(now()->subSeconds($timeout))) {
                return ['claimed' => false, 'status' => 'processing', 'previousAttempts' => $previousAttempts];
            }
            if (in_array($previousStatus, ['succeeded', 'failed'], true)) {
                return ['claimed' => false, 'status' => $previousStatus, 'previousAttempts' => $previousAttempts];
            }

            $locked->status = 'processing';
            $locked->attempt_count++;
            $locked->last_attempt_at = now();
            $locked->save();

            return ['claimed' => true, 'status' => 'processing', 'previousAttempts' => $previousAttempts];
        });
    }

    /** @param array<string, mixed> $snapshot */
    private function markActionSucceeded(DirectBookingStaysAction $action, string $externalId, array $snapshot): void
    {
        $action->forceFill([
            'status' => 'succeeded',
            'external_id' => $externalId !== '' ? $externalId : null,
            'response_snapshot' => $snapshot,
            'error_code' => null,
            'error_message' => null,
            'completed_at' => now(),
        ])->save();
    }

    /** @return array{ready: bool, code: string, message: string} */
    private function markAttention(DirectBookingStaysAction $action, DirectBookingOrder $order, string $code, string $message): array
    {
        DB::transaction(function () use ($action, $order, $code, $message): void {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $lockedAction = DirectBookingStaysAction::query()->lockForUpdate()->findOrFail($action->id);
            $lockedAction->forceFill([
                'status' => 'attention_required',
                'attention_required_at' => now(),
                'error_code' => $code,
                'error_message' => $message,
            ])->save();

            if (! in_array($lockedOrder->status, [
                DirectBookingOrderStatus::AtencaoOperacional,
                DirectBookingOrderStatus::Expirado,
                DirectBookingOrderStatus::Contestado,
                DirectBookingOrderStatus::ReembolsoPendente,
                DirectBookingOrderStatus::Reembolsado,
                DirectBookingOrderStatus::Concluido,
            ], true)) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::AtencaoOperacional, ['source' => 'stays_payment_confirmation', 'code' => $code]);
            }
            $events = $lockedOrder->operational_events ?? [];
            $lastEvent = $events[array_key_last($events)] ?? null;
            if (($lastEvent['event'] ?? null) !== 'stays_payment_confirmation_attention' || ($lastEvent['code'] ?? null) !== $code) {
                $events[] = ['event' => 'stays_payment_confirmation_attention', 'at' => now()->toISOString(), 'code' => $code];
            }
            $lockedOrder->operational_events = $events;
            $lockedOrder->save();
        });

        return $this->result(false, $code, $message);
    }

    /** @return array{ready: bool, code: string, message: string} */
    private function attention(DirectBookingOrder $order, string $code, string $message): array
    {
        $alreadySettled = DB::transaction(function () use ($order, $code): bool {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($lockedOrder->origin === 'stays_existing' && $lockedOrder->status === DirectBookingOrderStatus::EntradaConciliada
                && $lockedOrder->payment_status === 'approved'
                && in_array($code, ['existing_payment_not_confirmable', 'existing_settlement_already_started'], true)
                && $order->status !== DirectBookingOrderStatus::EntradaConciliada) {
                return true;
            }
            if (! in_array($lockedOrder->status, [
                DirectBookingOrderStatus::AtencaoOperacional,
                DirectBookingOrderStatus::Expirado,
                DirectBookingOrderStatus::Contestado,
                DirectBookingOrderStatus::ReembolsoPendente,
                DirectBookingOrderStatus::Reembolsado,
                DirectBookingOrderStatus::Concluido,
            ], true)) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::AtencaoOperacional, ['source' => 'stays_payment_confirmation', 'code' => $code]);
            }
            $events = $lockedOrder->operational_events ?? [];
            $lastEvent = $events[array_key_last($events)] ?? null;
            if (($lastEvent['event'] ?? null) !== 'stays_payment_confirmation_attention' || ($lastEvent['code'] ?? null) !== $code) {
                $events[] = ['event' => 'stays_payment_confirmation_attention', 'at' => now()->toISOString(), 'code' => $code];
            }
            $lockedOrder->operational_events = $events;
            $lockedOrder->save();

            return false;
        });

        if ($alreadySettled) {
            return $this->revalidateSettledDeposit($order->fresh());
        }

        return $this->result(false, $code, $message);
    }

    /** @return array{ready: bool, code: string, message: string} */
    private function result(bool $ready, string $code, string $message): array
    {
        return ['ready' => $ready, 'code' => $code, 'message' => $message];
    }
}
