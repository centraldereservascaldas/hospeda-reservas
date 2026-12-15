<?php

namespace App\Services;

use App\Enums\DirectBookingOrderStatus;
use App\Models\DirectBookingOrder;
use App\Models\DirectBookingStaysAction;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class DirectStaysReservationService
{
    private const PAYMENT_ATTEMPT_RECONCILIATION_STATUSES = ['pending', 'in_process', 'approved', 'unknown', 'attention_required'];

    private const TERMINAL_UNPAID_PAYMENT_STATUSES = ['expired', 'cancelled', 'canceled', 'rejected'];

    public function __construct(
        private readonly StaysExternalApiClient $stays,
        private readonly DirectStaysPaymentService $payments,
        private readonly DirectStaysReservationMatcher $reservationMatcher,
    ) {}

    /** @return array{ready: bool, code: string, message: string} */
    public function reserve(DirectBookingOrder $order, bool $revalidateBeforeCreate = true): array
    {
        $order->refresh();
        if ($this->chargebackRequiresManualReview($order)) {
            return $this->result(false, 'gateway_chargeback_requires_review', 'A contestação do pagamento exige revisão operacional; nenhuma nova pré-reserva foi iniciada.');
        }

        if (! config('direct-booking.enabled', false)) {
            return $this->result(false, 'checkout_disabled', 'A criação e retomada de pré-reservas está desabilitada. Nenhuma alteração foi enviada à Stays.');
        }

        $holdMinutes = filter_var(config('direct-booking.reservation_hold_minutes'), FILTER_VALIDATE_INT);
        if ($holdMinutes === false || $holdMinutes < 1 || $holdMinutes > 1440) {
            return $this->result(false, 'reservation_hold_unconfigured', 'A duração da pré-reserva ainda não foi aprovada e configurada. Nenhuma reserva foi iniciada.');
        }

        $canReconcileExistingReservation = $order->stays_reservation_id !== null
            && in_array($order->status, [
                DirectBookingOrderStatus::Cotado,
                DirectBookingOrderStatus::PreReservado,
                DirectBookingOrderStatus::AtencaoOperacional,
            ], true);
        $canCreateReservation = $order->stays_reservation_id === null
            && in_array($order->status, [DirectBookingOrderStatus::Cotado, DirectBookingOrderStatus::AtencaoOperacional], true)
            && $order->payment_status === null
            && ! $this->paymentRequiresReconciliation($order);

        if (! $canReconcileExistingReservation && ! $canCreateReservation) {
            $pendingActions = DirectBookingStaysAction::query()
                ->where('direct_booking_order_id', $order->id)
                ->whereIn('action_type', ['create_client', 'create_reservation'])
                ->whereIn('status', ['pending', 'unknown'])
                ->get();

            foreach ($pendingActions as $pendingAction) {
                $pendingAction->forceFill([
                    'status' => 'attention_required',
                    'attention_required_at' => now(),
                    'error_code' => 'reservation_order_state_not_eligible',
                    'error_message' => 'O estado atual do pedido não permite iniciar ou retomar uma pré-reserva automaticamente. Nenhuma escrita foi enviada à Stays.',
                ])->save();
            }

            return $this->attention($order, 'reservation_order_state_not_eligible', 'O estado atual do pedido não permite iniciar ou retomar uma pré-reserva automaticamente. Nenhuma escrita foi enviada à Stays.');
        }

        if (! $this->stays->isConfigured()) {
            return $this->attention($order, 'stays_not_configured', 'A Stays não está configurada; nenhuma pré-reserva foi iniciada.');
        }

        if ($order->stays_reservation_id !== null) {
            return $this->adoptReservation($order, $order->stays_reservation_id, $holdMinutes);
        }

        if (! config('direct-booking.payments_enabled', false)
            || ! config('direct-booking.confirmation_enabled', false)) {
            return $this->result(false, 'payments_disabled', 'Pagamentos e confirmação estão desabilitados. Nenhum cliente ou pré-reserva foi criado na Stays.');
        }

        $minimumPixMinutes = (int) config('direct-booking.pix_minimum_remaining_minutes', 30);
        $safetyMarginMinutes = (int) config('direct-booking.payment_safety_margin_minutes', 5);
        if ($holdMinutes <= $minimumPixMinutes + $safetyMarginMinutes) {
            return $this->result(false, 'reservation_hold_too_short_for_pix', 'A retenção configurada não comporta o prazo mínimo de pagamento Pix e a margem de segurança. Nenhum cliente ou pré-reserva foi criado na Stays.');
        }

        $clientResult = $this->resolveClient($order);
        if (! $clientResult['ready']) {
            return $this->attention($order, $clientResult['code'], $clientResult['message']);
        }

        $order->stays_client_id = $clientResult['clientId'];
        $order->save();

        $correlation = $this->reservationCorrelation($order);
        $payload = [
            'type' => 'reserved',
            'listingId' => $order->stays_listing_id,
            'checkInDate' => $order->check_in->toDateString(),
            'checkOutDate' => $order->check_out->toDateString(),
            '_idclient' => $clientResult['clientId'],
            'guests' => (int) $order->guests['adults'] + (int) $order->guests['children'] + (int) $order->guests['infants'],
            'guestsDetails' => [
                'adults' => (int) $order->guests['adults'],
                'children' => (int) $order->guests['children'],
                'infants' => (int) $order->guests['infants'],
            ],
            'internalNote' => $correlation,
        ];
        $action = $this->action($order, 'create_reservation', $payload);
        if ($action->status === 'succeeded' && $action->external_id !== null) {
            return $this->adoptReservation($order, $action->external_id, $holdMinutes, $action);
        }
        $claim = $this->claim($action, $order);
        if (! $claim['claimed']) {
            return $this->result(false, $claim['status'], 'A tentativa de pré-reserva já está em andamento ou requer conferência operacional.');
        }

        if ($claim['previousStatus'] !== 'pending' || $claim['previousAttempts'] > 0) {
            $reservation = $this->findReservationByCorrelation($order, $correlation);
            if ($reservation !== null) {
                return $this->adoptReservation($order, $this->reservationId($reservation), $holdMinutes, $action, $reservation);
            }

            return $this->markAttention($action, $order, 'reservation_write_outcome_unknown', 'A escrita anterior não pode ser localizada com segurança; não foi repetida para evitar reserva duplicada.');
        }

        if ($revalidateBeforeCreate) {
            $availability = $this->stays->post('/booking/search-listings', [
                'from' => $order->check_in->toDateString(),
                'to' => $order->check_out->toDateString(),
                'guests' => $payload['guests'],
                'listingId' => $order->stays_listing_id,
                'limit' => 100,
                'skip' => 0,
            ]);
            $availableListing = is_array($availability) && array_is_list($availability)
                ? collect($availability)->first(fn (mixed $listing): bool => is_array($listing)
                    && in_array($order->stays_listing_id, [$listing['id'] ?? null, $listing['_idlisting'] ?? null, $listing['_id'] ?? null, $listing['code'] ?? null], true))
                : null;
            if (! is_array($availableListing)) {
                return $this->rejectUnwrittenClaim($action, $order, $claim, 'availability_revalidation_failed', 'Não foi possível confirmar a disponibilidade atual. Nenhuma pré-reserva ou cobrança foi iniciada.');
            }
            $liveCapacity = $availableListing['_i_maxGuests'] ?? $availableListing['maxGuests'] ?? null;
            if (is_numeric($liveCapacity) && (int) $liveCapacity < $payload['guests']) {
                return $this->rejectUnwrittenClaim($action, $order, $claim, 'invalid_guest_count', 'A quantidade de hóspedes excede a capacidade atual deste imóvel. Nenhuma pré-reserva ou cobrança foi iniciada.');
            }
            $quote = DirectCheckoutService::extractQuote($this->stays->post('/booking/calculate-price', [
                'from' => $order->check_in->toDateString(),
                'to' => $order->check_out->toDateString(),
                'listingIds' => [$order->stays_listing_id],
                'guests' => $payload['guests'],
            ]), array_values(array_unique(array_filter([
                $order->stays_listing_id,
                $availableListing['id'] ?? null,
                $availableListing['_idlisting'] ?? null,
                $availableListing['_id'] ?? null,
                $availableListing['code'] ?? null,
            ], fn (mixed $id): bool => is_string($id) && $id !== ''))));
            if ($quote === null || $quote['currency'] !== $order->currency
                || MoneyAmount::toCents($quote['total']) !== $order->lodgingCents()) {
                return $this->rejectUnwrittenClaim($action, $order, $claim, 'quote_revalidation_failed', 'Não foi possível confirmar o preço anterior. Atualize a cotação para iniciar uma nova tentativa.');
            }
        }

        if (! $this->fenceReservationWrite($action, $order, $claim)) {
            return $this->result(false, 'reservation_claim_lost', 'A tentativa de pré-reserva perdeu sua autorização de envio. Nenhuma nova escrita foi enviada por esta tentativa.');
        }

        $response = $this->stays->request('POST', '/booking/reservations', payload: $payload);
        if ($response?->status() === 201) {
            $reservation = $response->json();
            if (is_array($reservation) && $this->reservationMatcher->matchesIdentity($reservation, $order)) {
                return $this->adoptReservation($order, $this->reservationId($reservation), $holdMinutes, $action, $reservation);
            }
        }

        if ($response !== null && $response->clientError() && $response->status() !== 408 && $response->status() !== 429) {
            $action->forceFill([
                'status' => 'failed',
                'error_code' => 'stays_reservation_rejected',
                'error_message' => 'A Stays rejeitou a criação da pré-reserva. Verifique os dados e o contrato da conta.',
            ])->save();

            return $this->attention($order, 'stays_reservation_rejected', 'Não foi possível concluir a pré-reserva. As datas podem não estar mais disponíveis ou os dados podem precisar de conferência. Nenhuma cobrança foi iniciada. Entre em contato com nosso atendimento para verificar.');
        }

        $reservation = $this->findReservationByCorrelation($order, $correlation);
        if ($reservation !== null) {
            return $this->adoptReservation($order, $this->reservationId($reservation), $holdMinutes, $action, $reservation);
        }

        return $this->markAttention($action, $order, 'stays_reservation_write_unknown', 'A resposta da Stays não confirmou a escrita e a consulta não encontrou correlação única. A escrita não será repetida automaticamente.');
    }

    /** @return array{processed: int, attention: int} */
    public function recover(): array
    {
        $processed = 0;
        $attention = 0;
        $holdMinutes = filter_var(config('direct-booking.reservation_hold_minutes'), FILTER_VALIDATE_INT);
        if (! $this->stays->isConfigured()) {
            return compact('processed', 'attention');
        }
        $oversizedOrders = DirectBookingOrder::query()
            ->whereRaw('length(CAST(operational_events AS TEXT)) > ?', [DirectBookingOrder::MAX_RECOVERY_EVENT_BYTES])
            ->orderBy('id')->limit(20)->pluck('id');
        foreach ($oversizedOrders as $orderId) {
            Log::warning('checkout.reservation.oversized_history_requires_review', ['order_id' => $orderId]);
            $attention++;
        }
        $canRetryReservationCreation = config('direct-booking.enabled', false)
            && config('direct-booking.payments_enabled', false)
            && config('direct-booking.confirmation_enabled', false)
            && $holdMinutes !== false
            && $holdMinutes >= 1
            && $holdMinutes <= 1440;

        $staleBefore = now()->subSeconds(max(10, (int) config('direct-booking.reservation_claim_timeout_seconds', 60)));
        DirectBookingStaysAction::query()
            ->whereIn('action_type', ['create_client', 'create_reservation'])
            ->whereHas('order', fn ($orderQuery) => $orderQuery->whereNotIn('status', [
                DirectBookingOrderStatus::Cotado,
                DirectBookingOrderStatus::PreReservado,
                DirectBookingOrderStatus::AtencaoOperacional,
            ]))
            ->where(function ($query) use ($staleBefore): void {
                $query->whereIn('status', ['pending', 'unknown'])
                    ->orWhere(fn ($query) => $query->where('status', 'processing')->where('last_attempt_at', '<=', $staleBefore));
            })
            ->update([
                'status' => 'attention_required',
                'attention_required_at' => now(),
                'error_code' => 'reservation_order_state_not_eligible',
                'error_message' => 'O pedido avançou para um estado que não permite retomar automaticamente a criação na Stays. Verifique o resultado externo antes de qualquer nova ação.',
                'updated_at' => now(),
            ]);

        DirectBookingStaysAction::query()
            ->with('order')
            ->whereHas('order', fn ($query) => $query->where(fn ($history) => $history
                ->whereNull('operational_events')
                ->orWhereRaw('length(CAST(operational_events AS TEXT)) <= ?', [DirectBookingOrder::MAX_RECOVERY_EVENT_BYTES])))
            ->whereIn('action_type', ['create_client', 'create_reservation', 'cancel_reservation'])
            ->when(! $canRetryReservationCreation, fn ($query) => $query->where('action_type', 'cancel_reservation'))
            ->where(function ($query): void {
                $query->where(fn ($cancelQuery) => $cancelQuery
                    ->where('action_type', 'cancel_reservation')
                    ->whereHas('order', fn ($orderQuery) => $orderQuery
                        ->whereIn('status', [
                            DirectBookingOrderStatus::PreReservado,
                            DirectBookingOrderStatus::PagamentoRecusado,
                            DirectBookingOrderStatus::LiberacaoPendente,
                            DirectBookingOrderStatus::AtencaoOperacional,
                        ])
                        ->where(fn ($paymentQuery) => $paymentQuery
                            ->whereNull('payment_status')
                            ->orWhereNotIn('payment_status', self::PAYMENT_ATTEMPT_RECONCILIATION_STATUSES))
                        ->whereDoesntHave('paymentAttempts', fn ($attemptQuery) => $attemptQuery
                            ->whereIn('status', array_merge(['processing'], self::PAYMENT_ATTEMPT_RECONCILIATION_STATUSES)))))
                    ->orWhere(fn ($query) => $query
                        ->whereIn('action_type', ['create_client', 'create_reservation'])
                        ->whereHas('order', fn ($orderQuery) => $orderQuery->whereIn('status', [
                            DirectBookingOrderStatus::Cotado,
                            DirectBookingOrderStatus::PreReservado,
                            DirectBookingOrderStatus::AtencaoOperacional,
                        ])));
            })
            ->where(function ($query) use ($staleBefore): void {
                $query->whereIn('status', ['pending', 'unknown', 'attention_required'])
                    ->orWhere(fn ($query) => $query->where('status', 'processing')->where('last_attempt_at', '<=', $staleBefore))
                    ->orWhere(fn ($query) => $query
                        ->where('action_type', 'cancel_reservation')
                        ->where('status', 'succeeded')
                        ->whereHas('order', fn ($orderQuery) => $orderQuery->where('status', DirectBookingOrderStatus::LiberacaoPendente)));
            })
            ->orderBy('created_at')
            ->limit(100)
            ->get()
            ->each(function (DirectBookingStaysAction $action) use (&$processed, &$attention): void {
                $result = match ($action->action_type) {
                    'create_client', 'create_reservation' => $this->reserve($action->order),
                    'cancel_reservation' => $this->release($action->order),
                    default => $this->result(false, 'unsupported_action', 'Tipo de ação Stays não suportado.'),
                };
                $processed++;
                if (! $result['ready']) {
                    $attention++;
                }
            });

        DirectBookingOrder::query()
            ->where(fn ($history) => $history->whereNull('operational_events')
                ->orWhereRaw('length(CAST(operational_events AS TEXT)) <= ?', [DirectBookingOrder::MAX_RECOVERY_EVENT_BYTES]))
            ->whereNotNull('stays_reservation_id')
            ->where(fn ($query) => $query->whereNull('origin')->orWhere('origin', '!=', 'stays_existing'))
            ->where(function ($query): void {
                $query->whereIn('status', [DirectBookingOrderStatus::PreReservado, DirectBookingOrderStatus::PagamentoRecusado, DirectBookingOrderStatus::LiberacaoPendente])
                    ->orWhere('status', DirectBookingOrderStatus::AtencaoOperacional)
                    ->orWhere(fn ($pendingQuery) => $pendingQuery
                        ->where('status', DirectBookingOrderStatus::PagamentoPendente)
                        ->whereIn('payment_status', self::TERMINAL_UNPAID_PAYMENT_STATUSES));
            })
            ->where(function ($query): void {
                $query->whereNull('payment_status')
                    ->orWhereNotIn('payment_status', self::PAYMENT_ATTEMPT_RECONCILIATION_STATUSES);
            })
            ->whereDoesntHave('paymentAttempts', fn ($query) => $query->whereIn('status', array_merge(['processing'], self::PAYMENT_ATTEMPT_RECONCILIATION_STATUSES)))
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->orderBy('expires_at')
            ->limit(100)
            ->get()
            ->each(function (DirectBookingOrder $order) use (&$processed, &$attention): void {
                $result = $this->release($order);
                $processed++;
                if (! $result['ready']) {
                    $attention++;
                }
            });

        if (config('direct-booking.confirmation_enabled', false)) {
            DirectBookingOrder::query()
                ->where(fn ($history) => $history->whereNull('operational_events')
                    ->orWhereRaw('length(CAST(operational_events AS TEXT)) <= ?', [DirectBookingOrder::MAX_RECOVERY_EVENT_BYTES]))
                ->whereIn('status', [DirectBookingOrderStatus::PagoEmConfirmacao, DirectBookingOrderStatus::AtencaoOperacional])
                ->where('payment_status', 'approved')
                ->whereIn('reservation_status', ['reserved', 'booked'])
                ->whereNotNull('stays_reservation_id')
                ->orderBy('updated_at')
                ->limit(100)
                ->get()
                ->each(function (DirectBookingOrder $order) use (&$processed, &$attention): void {
                    $result = $this->payments->confirmPaidReservation($order);
                    $processed++;
                    if (! $result['ready']) {
                        $attention++;
                    }
                });
        }

        if (config('direct-booking.confirmation_enabled', false)
            && config('direct-booking.experimental_existing_deposit_enabled', false) === true
            && config('direct-booking.experimental_existing_ledger_audit_enabled', false) === true
            && config('direct-booking.experimental_existing_cycle_settlement_enabled', false) === true) {
            // A bounded, ordered query avoids walking an unbounded collection of
            // recent orders. A durable lease survives worker crashes and does not
            // depend on unrelated writes to updated_at.
            $orders = DirectBookingOrder::query()
                ->where(fn ($history) => $history->whereNull('operational_events')
                    ->orWhereRaw('length(CAST(operational_events AS TEXT)) <= ?', [DirectBookingOrder::MAX_RECOVERY_EVENT_BYTES]))
                ->where('origin', 'stays_existing')
                ->where('status', DirectBookingOrderStatus::EntradaConciliada)
                ->where('payment_status', 'approved')
                ->whereNotNull('stays_reservation_id')
                ->where(fn ($query) => $query->whereNull('deposit_verification_due_at')->orWhere('deposit_verification_due_at', '<=', now()))
                ->where(fn ($query) => $query->whereNull('deposit_verification_lease_until')->orWhere('deposit_verification_lease_until', '<=', now()))
                ->orderByRaw('COALESCE(deposit_verification_due_at, created_at)')
                ->orderBy('id')
                ->limit(20)
                ->get();
            foreach ($orders as $order) {
                $leaseToken = (string) Str::uuid();
                $claimed = DB::table('direct_booking_orders')->where('id', $order->id)
                    ->where('origin', 'stays_existing')
                    ->where('status', DirectBookingOrderStatus::EntradaConciliada->value)
                    ->where('payment_status', 'approved')
                    ->where(fn ($query) => $query->whereNull('deposit_verification_due_at')->orWhere('deposit_verification_due_at', '<=', now()))
                    ->where(fn ($query) => $query->whereNull('deposit_verification_lease_until')->orWhere('deposit_verification_lease_until', '<=', now()))
                    ->update(['deposit_verification_lease_token' => $leaseToken, 'deposit_verification_lease_until' => now()->addMinutes(5)]);
                if ($claimed !== 1) {
                    continue;
                }
                try {
                    $result = $this->payments->confirmPaidReservation($order);
                    $processed++;
                    if (! $result['ready']) {
                        $attention++;
                    }
                } catch (\Throwable $exception) {
                    $processed++;
                    $attention++;
                    Log::error('Deposit verification failed unexpectedly.', [
                        'order_id' => $order->id,
                        'exception_class' => get_class($exception),
                    ]);
                } finally {
                    // If the verifier failed before it could record a generation,
                    // defer retry without overwriting a newer verification's due time.
                    $retrySeconds = min(max(3600, (int) config('direct-booking.settled_payment_reconciliation_interval_seconds', 86400)), max(60, (int) config('direct-booking.payment_reconciliation_interval_seconds', 300)));
                    DB::table('direct_booking_orders')->where('id', $order->id)
                        ->where('deposit_verification_lease_token', $leaseToken)
                        ->where(fn ($query) => $query->whereNull('deposit_verification_due_at')->orWhere('deposit_verification_due_at', '<=', now()))
                        ->update(['deposit_verification_due_at' => now()->addSeconds($retrySeconds)]);
                    DB::table('direct_booking_orders')->where('id', $order->id)
                        ->where('deposit_verification_lease_token', $leaseToken)
                        ->update(['deposit_verification_lease_token' => null, 'deposit_verification_lease_until' => null]);
                }
            }
        }

        return ['processed' => $processed, 'attention' => $attention];
    }

    /** @return array{ready: bool, code: string, message: string} */
    public function release(DirectBookingOrder $order): array
    {
        $order->refresh();
        if ($order->origin === 'stays_existing') {
            return $this->result(false, 'existing_reservation_not_released', 'O vencimento do checkout não cancela uma reserva existente.');
        }
        if ($this->chargebackRequiresManualReview($order)) {
            return $this->result(false, 'gateway_chargeback_requires_review', 'A contestação do pagamento exige revisão operacional; nenhuma liberação automática foi enviada à Stays.');
        }

        if ($order->stays_reservation_id === null) {
            return $this->attention($order, 'reservation_id_missing', 'Não há ID Stays para confirmar a liberação da unidade.');
        }

        if ($this->paymentRequiresReconciliation($order)) {
            return $this->attention($order, 'payment_state_requires_reconciliation', 'A situação do pagamento exige conciliação antes de liberar a unidade.');
        }

        $serializeReservation = app(ReservationCoordinationMode::class)->isRequired($order);
        $identity = $serializeReservation ? app(StaysReservationIdentity::class)->resolve($order->stays_reservation_id) : null;
        if ($serializeReservation && $identity === null) {
            return $this->result(false, 'reservation_identity_unverified', 'A identidade da reserva precisa ser conferida antes da liberação.');
        }

        $prepareRelease = function () use ($order, $identity): ?string {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($identity !== null && ($lockedOrder->origin !== $order->origin || $lockedOrder->stays_reservation_id !== $order->stays_reservation_id)) {
                return 'reservation_no_longer_releasable';
            }
            if ($this->paymentRequiresReconciliation($lockedOrder)) {
                return 'payment_state_requires_reconciliation';
            }
            if (! in_array($lockedOrder->status, [
                DirectBookingOrderStatus::PreReservado,
                DirectBookingOrderStatus::PagamentoPendente,
                DirectBookingOrderStatus::PagamentoRecusado,
                DirectBookingOrderStatus::LiberacaoPendente,
                DirectBookingOrderStatus::AtencaoOperacional,
            ], true)) {
                return 'reservation_no_longer_releasable';
            }
            if ($lockedOrder->status === DirectBookingOrderStatus::PagamentoPendente
                && ! in_array($lockedOrder->payment_status, self::TERMINAL_UNPAID_PAYMENT_STATUSES, true)) {
                return 'payment_state_requires_reconciliation';
            }
            if ($identity !== null && ! app(ReservationReleaseGuard::class)->claim($lockedOrder, $identity)) {
                return 'reservation_shared_or_payment_active';
            }
            if ($lockedOrder->status !== DirectBookingOrderStatus::LiberacaoPendente) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::LiberacaoPendente, ['source' => 'reservation_expiration']);
                $lockedOrder->save();
            }

            return null;
        };
        $releaseError = $identity !== null
            ? app(ExistingReservationPaymentLock::class)->synchronized($identity['canonical'], $prepareRelease)
            : DB::transaction($prepareRelease);
        if ($releaseError !== null) {
            if ($releaseError === 'payment_state_requires_reconciliation') {
                return $this->attention($order, $releaseError, 'A tentativa de pagamento ativa exige conciliação antes de liberar a unidade.');
            }

            return $this->result(false, $releaseError, 'O estado do pedido mudou durante a liberação. Nenhum cancelamento foi enviado à Stays.');
        }

        $action = $this->action($order, 'cancel_reservation', [
            'type' => 'canceled',
            'cancelMessage' => 'Liberação da pré-reserva CRCN '.$order->id,
            'isGuestCancellationRequested' => false,
        ]);
        if ($action->status === 'succeeded') {
            $reservation = $this->stays->get('/booking/reservations/'.rawurlencode($order->stays_reservation_id));
            $reservationId = is_array($reservation) ? ($reservation['_id'] ?? $reservation['id'] ?? null) : null;

            if (is_array($reservation)
                && $reservationId === $order->stays_reservation_id
                && $action->external_id === $order->stays_reservation_id
                && $this->reservationMatcher->matchesIdentity($reservation, $order)
                && ($reservation['type'] ?? null) === 'canceled') {
                return $this->markReleased($action, $order, $reservation);
            }

            return $this->attention($order, 'reservation_release_prior_success_unverified', 'A ação anterior de liberação consta como concluída, mas a consulta à Stays não confirmou o mesmo cancelamento. Nenhuma nova escrita foi enviada.');
        }

        $claim = $this->claim($action, $order);
        if (! $claim['claimed']) {
            return $this->result(false, $claim['status'], 'A tentativa de liberação está em andamento ou requer conferência operacional.');
        }

        $reservation = $this->stays->get('/booking/reservations/'.rawurlencode($order->stays_reservation_id));
        if (! is_array($reservation)) {
            return $this->markAttention($action, $order, 'reservation_state_unavailable', 'Não foi possível consultar o estado da pré-reserva; a unidade não foi considerada liberada.');
        }
        if (! $this->reservationMatcher->matchesIdentity($reservation, $order)) {
            return $this->markAttention($action, $order, 'reservation_identity_mismatch', 'A reserva consultada não corresponde ao hóspede, imóvel, datas e correlação deste pedido; nenhum cancelamento foi enviado.');
        }
        if (($reservation['type'] ?? null) === 'canceled') {
            return $this->markReleased($action, $order, $reservation);
        }
        if (($reservation['type'] ?? null) !== 'reserved') {
            return $this->markAttention($action, $order, 'reservation_not_releasable', 'A reserva não está em estado reserved; a liberação automática foi interrompida.');
        }

        $verifyRelease = function () use ($order, $identity): bool {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);

            $confirmationActionInProgress = DirectBookingStaysAction::query()
                ->where('direct_booking_order_id', $lockedOrder->id)
                ->whereIn('action_type', ['register_payment', 'confirm_reservation'])
                ->whereIn('status', ['processing', 'unknown', 'attention_required'])
                ->exists();

            return $lockedOrder->status === DirectBookingOrderStatus::LiberacaoPendente
                && ! $this->paymentRequiresReconciliation($lockedOrder)
                && ($identity === null || (app(ReservationReleaseGuard::class)->claim($lockedOrder, $identity)))
                && ! $confirmationActionInProgress;
        };
        $mayRelease = $identity !== null
            ? app(ExistingReservationPaymentLock::class)->synchronized($identity['canonical'], $verifyRelease)
            : DB::transaction($verifyRelease);
        if (! $mayRelease) {
            return $this->markAttention($action, $order, 'reservation_release_interrupted', 'O estado do pagamento ou pedido mudou antes do cancelamento. Nenhum novo cancelamento foi enviado à Stays.');
        }

        if ($claim['previousAttempts'] >= 3) {
            return $this->markAttention($action, $order, 'reservation_release_attempt_limit', 'A Stays continua retornando uma pré-reserva ativa após tentativas limitadas de liberação.');
        }

        $response = $this->stays->request('PATCH', '/booking/reservations/'.rawurlencode($order->stays_reservation_id), payload: $action->request_snapshot);
        $verified = $this->stays->get('/booking/reservations/'.rawurlencode($order->stays_reservation_id));
        if (is_array($verified) && ($verified['_id'] ?? $verified['id'] ?? null) === $order->stays_reservation_id
            && $this->reservationMatcher->matchesIdentity($verified, $order)
            && ($verified['type'] ?? null) === 'canceled') {
            return $this->markReleased($action, $order, $verified);
        }

        $errorCode = $response?->successful() ? 'reservation_release_unconfirmed' : 'reservation_release_failed';

        return $this->markAttention($action, $order, $errorCode, 'A Stays não confirmou o estado canceled. A unidade permanece em atenção operacional.');
    }

    public function validateReservedOrderForPayment(DirectBookingOrder $order): ?bool
    {
        if (! $this->stays->isConfigured() || $order->stays_reservation_id === null) {
            return false;
        }

        $reservation = $this->stays->get('/booking/reservations/'.rawurlencode($order->stays_reservation_id));
        if (! is_array($reservation)) {
            return null;
        }

        if ($order->origin === 'stays_existing') {
            if (! config('direct-booking.existing_reservation_checkout_enabled', false)) {
                return false;
            }
            $snapshot = is_array($order->quote_snapshot) ? ($order->quote_snapshot['existing_reservation'] ?? null) : null;
            $guestDetails = is_array($order->guests) ? $order->guests : [];
            $guestCount = 0;
            foreach (['adults', 'children', 'infants'] as $guestType) {
                if (! is_int($guestDetails[$guestType] ?? null) || $guestDetails[$guestType] < 0) {
                    return false;
                }
                $guestCount += $guestDetails[$guestType];
            }
            if (! is_array($snapshot) || ($snapshot['_id'] ?? null) !== $order->stays_reservation_id
                || ($snapshot['_idclient'] ?? null) !== $order->stays_client_id
                || ($snapshot['_idlisting'] ?? null) !== $order->stays_listing_id
                || ($snapshot['checkInDate'] ?? null) !== $order->check_in?->toDateString()
                || ($snapshot['checkOutDate'] ?? null) !== $order->check_out?->toDateString()
                || ($snapshot['guests'] ?? null) !== $guestCount || $order->currency !== 'BRL'
                || ($snapshot['pending_amount_cents'] ?? null) !== MoneyAmount::toCents($order->quote_total)) {
                return false;
            }
            $payments = $this->stays->get('/booking/reservations/'.rawurlencode($order->stays_reservation_id).'/payments');
            if (! is_array($payments)) {
                return null;
            }

            return app(ExistingReservationPaymentGuard::class)->matches($reservation, $payments, $snapshot);
        }

        return ($reservation['type'] ?? null) === 'reserved'
            && $this->reservationMatcher->matches($reservation, $order);
    }

    /** @return array{ready: bool, clientId: string, code: string, message: string} */
    private function resolveClient(DirectBookingOrder $order): array
    {
        if ($order->stays_client_id !== null) {
            return $this->syncExistingClientCpf($order, $order->stays_client_id);
        }

        $clients = $this->findClientsByEmail($order->guest_email);
        if ($clients === null) {
            return ['ready' => false, 'clientId' => '', 'code' => 'stays_client_lookup_failed', 'message' => 'Não foi possível consultar o cliente na Stays; nenhuma reserva foi iniciada.'];
        }

        if (count($clients) === 1) {
            return $this->syncExistingClientCpf($order, $this->clientId($clients[0]));
        }
        if (count($clients) > 1) {
            return ['ready' => false, 'clientId' => '', 'code' => 'stays_client_ambiguous', 'message' => 'Há mais de um cliente com o e-mail exato na Stays; a associação requer revisão operacional.'];
        }

        $parts = preg_split('/\s+/', trim($order->guest_name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $phoneDigits = preg_replace('/\D+/', '', $order->guest_phone);
        $phoneIso = '+'.(strlen($phoneDigits) <= 11 ? '55' : '').$phoneDigits;
        $payload = [
            'kind' => 'person',
            'fName' => $parts[0] ?? '',
            'lName' => implode(' ', array_slice($parts, 1)),
            'email' => $order->guest_email,
            'phones' => [['iso' => $phoneIso, 'hint' => 'checkout']],
            'internalNote' => 'CRCN_DIRECT_ORDER:'.$order->id,
        ];
        if ($order->guest_cpf) {
            $payload['documents'] = [['type' => 'cpf', 'numb' => $order->guest_cpf]];
        }
        $action = $this->action($order, 'create_client', $payload);
        $claim = $this->claim($action, $order);
        if (! $claim['claimed']) {
            return ['ready' => false, 'clientId' => '', 'code' => $claim['status'], 'message' => 'A criação do cadastro Stays está em andamento ou requer revisão operacional.'];
        }

        if ($claim['previousAttempts'] > 0 || $claim['previousStatus'] !== 'pending') {
            $clients = $this->findClientsByEmail($order->guest_email);
            if (is_array($clients) && count($clients) === 1) {
                $clientId = $this->clientId($clients[0]);
                $this->markActionSucceeded($action, $clientId, ['_id' => $clientId]);

                return $this->syncExistingClientCpf($order, $clientId);
            }

            $this->markAttention($action, $order, 'stays_client_write_unknown', 'A escrita anterior do cliente não pode ser reconciliada por e-mail exato; não foi repetida.');

            return ['ready' => false, 'clientId' => '', 'code' => 'stays_client_write_unknown', 'message' => 'O cadastro Stays não pôde ser reconciliado; nenhuma reserva foi iniciada.'];
        }

        $response = $this->stays->request('POST', '/booking/clients', payload: $payload);
        if ($response?->status() === 201 && is_array($response->json())) {
            $clientId = $this->clientId($response->json());
            if ($clientId !== '') {
                $this->markActionSucceeded($action, $clientId, ['_id' => $clientId]);

                return ['ready' => true, 'clientId' => $clientId, 'code' => 'client_ready', 'message' => ''];
            }
        }

        if ($response?->status() === 409) {
            $conflictClientId = $response->json('metadata._idclient');
            if (is_string($conflictClientId) && preg_match('/^[a-f0-9]{24}$/iD', $conflictClientId)) {
                $existing = $this->stays->get('/booking/clients/'.rawurlencode($conflictClientId));
                if (is_array($existing)
                    && $this->clientId($existing) === $conflictClientId
                    && is_string($existing['email'] ?? null)
                    && mb_strtolower(trim($existing['email'])) === mb_strtolower(trim($order->guest_email))) {
                    $this->markActionSucceeded($action, $conflictClientId, ['_id' => $conflictClientId]);

                    return $this->syncExistingClientCpf($order, $conflictClientId);
                }
            }

            $this->markAttention($action, $order, 'stays_client_conflict_unverified', 'A Stays indicou um cadastro existente, mas não foi possível confirmar a identidade. Nenhuma reserva foi iniciada.');

            return ['ready' => false, 'clientId' => '', 'code' => 'stays_client_conflict_unverified', 'message' => 'O cadastro existente não pôde ser confirmado. Nenhuma reserva foi iniciada.'];
        }

        if ($response !== null && $response->clientError() && $response->status() !== 408 && $response->status() !== 429) {
            $action->forceFill(['status' => 'failed', 'error_code' => 'stays_client_rejected', 'error_message' => 'A Stays rejeitou a criação do cliente.'])->save();

            return ['ready' => false, 'clientId' => '', 'code' => 'stays_client_rejected', 'message' => 'A Stays rejeitou o cadastro do hóspede; nenhuma reserva foi iniciada.'];
        }

        $clients = $this->findClientsByEmail($order->guest_email);
        if (is_array($clients) && count($clients) === 1) {
            $clientId = $this->clientId($clients[0]);
            $this->markActionSucceeded($action, $clientId, ['_id' => $clientId]);

            return $this->syncExistingClientCpf($order, $clientId);
        }

        return $this->markAttention($action, $order, 'stays_client_write_unknown', 'A resposta da Stays não confirmou o cadastro e a busca por e-mail não encontrou resultado único.');
    }

    /** @return array{ready: bool, clientId: string, code: string, message: string} */
    private function syncExistingClientCpf(DirectBookingOrder $order, string $clientId): array
    {
        $ready = ['ready' => true, 'clientId' => $clientId, 'code' => 'client_ready', 'message' => ''];
        if (! $order->guest_cpf) {
            return $ready;
        }

        $path = '/booking/clients/'.rawurlencode($clientId);
        $client = $this->stays->get($path);
        if (! is_array($client) || $this->clientId($client) !== $clientId
            || mb_strtolower(trim((string) ($client['email'] ?? ''))) !== mb_strtolower(trim($order->guest_email))
            || (isset($client['documents']) && ! is_array($client['documents']))) {
            return ['ready' => false, 'clientId' => '', 'code' => 'stays_client_identity_unverified', 'message' => 'Não foi possível verificar o cadastro existente; nenhuma reserva foi iniciada.'];
        }

        $documents = $client['documents'] ?? [];
        foreach ($documents as $document) {
            if (! is_array($document)) {
                return ['ready' => false, 'clientId' => '', 'code' => 'stays_client_documents_invalid', 'message' => 'O cadastro existente requer conferência; nenhuma reserva foi iniciada.'];
            }
            if (strtolower((string) ($document['type'] ?? '')) === 'cpf') {
                if (preg_replace('/\D+/', '', (string) ($document['numb'] ?? '')) === $order->guest_cpf) {
                    return $ready;
                }

                return ['ready' => false, 'clientId' => '', 'code' => 'stays_client_cpf_conflict', 'message' => 'O CPF informado difere do cadastro existente. Nossa equipe precisa conferir antes de continuar.'];
            }
        }

        $documents[] = ['type' => 'cpf', 'numb' => $order->guest_cpf];
        $response = $this->stays->request('PATCH', $path, payload: ['documents' => $documents]);
        $confirmed = $this->stays->get($path);
        if ($response?->successful() && is_array($confirmed) && $this->clientId($confirmed) === $clientId) {
            foreach ($confirmed['documents'] ?? [] as $document) {
                if (is_array($document) && strtolower((string) ($document['type'] ?? '')) === 'cpf'
                    && preg_replace('/\D+/', '', (string) ($document['numb'] ?? '')) === $order->guest_cpf) {
                    return $ready;
                }
            }
        }

        return ['ready' => false, 'clientId' => '', 'code' => 'stays_client_cpf_unconfirmed', 'message' => 'Não foi possível confirmar o cadastro do CPF. Nossa equipe precisa conferir antes de continuar.'];
    }

    /** @return array<int, array<string, mixed>>|null */
    private function findClientsByEmail(string $email): ?array
    {
        $clients = $this->stays->get('/booking/clients', ['email' => $email, 'limit' => 100]);
        if (! is_array($clients)) {
            return null;
        }

        $clients = $clients['clients'] ?? $clients['data'] ?? $clients;
        if (! is_array($clients)) {
            return null;
        }

        return collect($clients)
            ->filter(fn (mixed $client): bool => is_array($client) && mb_strtolower(trim((string) ($client['email'] ?? ''))) === mb_strtolower(trim($email)))
            ->values()
            ->all();
    }

    /** @return array<string, mixed>|null */
    private function findReservationByCorrelation(DirectBookingOrder $order, string $correlation): ?array
    {
        $reservations = $this->stays->get('/booking/reservations', [
            'from' => $order->check_in->toDateString(),
            'to' => $order->check_in->toDateString(),
            'dateType' => 'arrival',
            'listingId' => $order->stays_listing_id,
            'limit' => 100,
            'skip' => 0,
        ]);
        if (! is_array($reservations)) {
            return null;
        }

        $matches = collect($reservations)
            ->filter(fn (mixed $reservation): bool => is_array($reservation)
                && $this->reservationMatcher->matchesIdentity($reservation, $order)
                && hash_equals($correlation, (string) ($reservation['internalNote'] ?? '')))
            ->values();

        return $matches->count() === 1 ? $matches->first() : null;
    }

    /** @param array<string, mixed>|null $reservation
     * @return array{ready: bool, code: string, message: string}
     */
    private function adoptReservation(DirectBookingOrder $order, string $reservationId, int $holdMinutes, ?DirectBookingStaysAction $action = null, ?array $reservation = null): array
    {
        app(StaysCalendarService::class)->invalidate($order->stays_listing_id);
        if ($reservationId === '') {
            return $this->attention($order, 'stays_reservation_id_missing', 'A Stays não retornou identificador para a pré-reserva.');
        }

        $reservation ??= $this->stays->get('/booking/reservations/'.rawurlencode($reservationId));
        if (! is_array($reservation) || ! $this->reservationMatcher->matchesIdentity($reservation, $order)) {
            return $action
                ? $this->markAttention($action, $order, 'stays_reservation_mismatch', 'O estado retornado pela Stays não corresponde ao imóvel, às datas e à correlação do pedido.')
                : $this->attention($order, 'stays_reservation_mismatch', 'A consulta Stays não confirmou a pré-reserva correspondente ao pedido.');
        }
        if (($reservation['type'] ?? null) !== 'reserved') {
            return $action
                ? $this->markAttention($action, $order, 'stays_reservation_not_reserved', 'A reserva correspondente na Stays não está em estado reserved; a adoção automática foi interrompida.')
                : $this->attention($order, 'stays_reservation_not_reserved', 'A reserva correspondente na Stays não está em estado reserved; a adoção automática foi interrompida.');
        }

        $commercialDetailsVerified = $this->reservationMatcher->matchesCommercialDetails($reservation, $order);
        $serializeReservation = app(ReservationCoordinationMode::class)->isRequired($order);
        $identity = $serializeReservation ? app(StaysReservationIdentity::class)->resolve($reservationId) : null;
        if ($serializeReservation && $identity === null) {
            return $action
                ? $this->markAttention($action, $order, 'reservation_identity_unverified', 'A identidade da reserva precisa ser conferida antes da associação ao pedido.')
                : $this->attention($order, 'reservation_identity_unverified', 'A identidade da reserva precisa ser conferida antes da associação ao pedido.');
        }

        $safeSnapshot = array_intersect_key($reservation, array_flip(['_id', 'id', '_idlisting', '_idclient', 'type', 'checkInDate', 'checkOutDate', 'guests', 'price']));
        if ($action !== null && $identity === null) {
            $this->markActionSucceeded($action, $reservationId, $safeSnapshot);
        }

        $reservationAction = $action?->fresh();
        $holdStartedAt = $reservationAction?->created_at ?? $order->created_at;
        $holdExpiresAt = $holdStartedAt?->copy()->addMinutes($holdMinutes) ?? now()->addMinutes($holdMinutes);

        $adopt = function () use ($order, $reservationId, $safeSnapshot, $holdExpiresAt, $commercialDetailsVerified, $identity): bool {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            if ($identity !== null && app(ReservationReleaseGuard::class)->paymentBlocked($identity['canonical'], $identity['code'])) {
                return false;
            }
            if (in_array($lockedOrder->status, [
                DirectBookingOrderStatus::Expirado,
                DirectBookingOrderStatus::ReembolsoPendente,
                DirectBookingOrderStatus::Reembolsado,
                DirectBookingOrderStatus::Contestado,
                DirectBookingOrderStatus::Concluido,
            ], true)) {
                $events = $lockedOrder->operational_events ?? [];
                $events[] = [
                    'event' => 'stays_reserved_after_order_closed',
                    'at' => now()->toISOString(),
                    'external_id' => $reservationId,
                    'status' => $lockedOrder->status->value,
                    'snapshot' => $safeSnapshot,
                ];
                $lockedOrder->operational_events = $events;
                $lockedOrder->save();

                return true;
            }
            $lockedOrder->stays_reservation_id = $reservationId;
            $lockedOrder->reservation_status = 'reserved';
            $lockedOrder->expires_at ??= $holdExpiresAt;
            $canMarkPreReserved = in_array($lockedOrder->status, [
                DirectBookingOrderStatus::Cotado,
                DirectBookingOrderStatus::AtencaoOperacional,
            ], true)
                && in_array($lockedOrder->payment_status, [null, 'rejected', 'cancelled'], true)
                && ! $this->paymentRequiresReconciliation($lockedOrder);

            if (! $commercialDetailsVerified && $lockedOrder->status !== DirectBookingOrderStatus::AtencaoOperacional) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::AtencaoOperacional, ['source' => 'stays_reservation_details_unverified', 'external_id' => $reservationId]);
            } elseif ($commercialDetailsVerified && $canMarkPreReserved) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::PreReservado, ['source' => 'stays_reservation', 'external_id' => $reservationId]);
            }
            $events = $lockedOrder->operational_events ?? [];
            $events[] = [
                'event' => $commercialDetailsVerified ? 'stays_reserved_reconciled' : 'stays_reserved_details_unverified',
                'at' => now()->toISOString(),
                'external_id' => $reservationId,
                'snapshot' => $safeSnapshot,
            ];
            $lockedOrder->operational_events = $events;
            $lockedOrder->save();

            return true;
        };
        $adopted = $identity !== null
            ? app(ExistingReservationPaymentLock::class)->synchronized($identity['canonical'], $adopt)
            : DB::transaction($adopt);
        if (! $adopted) {
            return $action
                ? $this->markAttention($action, $order, 'reservation_release_in_progress', 'A reserva está em liberação ou exige conferência; nenhuma cobrança será iniciada.')
                : $this->attention($order, 'reservation_release_in_progress', 'A reserva está em liberação ou exige conferência; nenhuma cobrança será iniciada.');
        }
        if ($action !== null && $identity !== null) {
            $this->markActionSucceeded($action, $reservationId, $safeSnapshot);
        }

        if (! $commercialDetailsVerified) {
            return $this->result(false, 'stays_reservation_details_unverified', 'A Stays não confirmou quantidade de hóspedes, valor e moeda da pré-reserva. Nenhuma cobrança será iniciada.');
        }

        $order->refresh();
        if ($order->status !== DirectBookingOrderStatus::PreReservado || $order->expires_at?->isFuture() !== true) {
            return $this->result(false, 'reservation_not_ready_for_payment', 'A pré-reserva foi conferida na Stays, mas o pedido continua em análise ou fora do prazo. Nenhuma nova tentativa de pagamento deve ser iniciada.');
        }

        return $this->result(true, 'pre_reserved', 'Pré-reserva criada e registrada. Pagamentos continuam desabilitados.');
    }

    /** @return array{ready: bool, claimed: bool, status: string, previousStatus: string, previousAttempts: int} */
    private function claim(DirectBookingStaysAction $action, DirectBookingOrder $order): array
    {
        return DB::transaction(function () use ($action, $order): array {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $locked = DirectBookingStaysAction::query()->lockForUpdate()->findOrFail($action->id);
            $previousStatus = $locked->status;
            $previousAttempts = $locked->attempt_count;

            if ($locked->direct_booking_order_id !== $lockedOrder->id) {
                return ['ready' => false, 'claimed' => false, 'status' => 'order_action_mismatch', 'previousStatus' => $previousStatus, 'previousAttempts' => $previousAttempts];
            }

            $activePaymentActions = DirectBookingStaysAction::query()
                ->where('direct_booking_order_id', $lockedOrder->id)
                ->whereIn('action_type', ['register_payment', 'confirm_reservation'])
                ->whereIn('status', ['processing', 'unknown', 'attention_required'])
                ->exists();
            $activeReleaseAction = DirectBookingStaysAction::query()
                ->where('direct_booking_order_id', $lockedOrder->id)
                ->where('action_type', 'cancel_reservation')
                ->whereIn('status', ['processing', 'unknown', 'attention_required'])
                ->exists();

            if (($locked->action_type === 'cancel_reservation'
                    && ($this->paymentRequiresReconciliation($lockedOrder) || $activePaymentActions))
                || ($locked->action_type !== 'cancel_reservation' && $activeReleaseAction)) {
                return ['ready' => false, 'claimed' => false, 'status' => 'conflicting_stays_action', 'previousStatus' => $previousStatus, 'previousAttempts' => $previousAttempts];
            }

            $timeout = max(10, (int) config('direct-booking.reservation_claim_timeout_seconds', 60));
            if ($previousStatus === 'succeeded' || $previousStatus === 'failed') {
                return ['ready' => $previousStatus === 'succeeded', 'claimed' => false, 'status' => $previousStatus, 'previousStatus' => $previousStatus, 'previousAttempts' => $previousAttempts];
            }
            if (in_array($previousStatus, ['processing', 'attention_required'], true) && $locked->last_attempt_at?->greaterThan(now()->subSeconds($timeout))) {
                return ['ready' => false, 'claimed' => false, 'status' => 'processing', 'previousStatus' => $previousStatus, 'previousAttempts' => $previousAttempts];
            }

            $token = (string) Str::uuid();
            $locked->claim_token = $token;
            $locked->status = 'processing';
            $locked->attempt_count++;
            $locked->last_attempt_at = now();
            $locked->save();

            return ['ready' => false, 'claimed' => true, 'status' => 'processing', 'previousStatus' => $previousStatus, 'previousAttempts' => $previousAttempts, 'token' => $token];
        });
    }

    /** Atomically fence the owner before any reservation write can be sent. */
    private function fenceReservationWrite(DirectBookingStaysAction $action, DirectBookingOrder $order, array $claim): bool
    {
        return DB::transaction(function () use ($action, $order, $claim): bool {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $locked = DirectBookingStaysAction::query()->lockForUpdate()->findOrFail($action->id);
            $timeout = max(10, (int) config('direct-booking.reservation_claim_timeout_seconds', 60));
            if ($locked->direct_booking_order_id !== $lockedOrder->id
                || $locked->status !== 'processing' || $locked->claim_token !== $claim['token']
                || $locked->attempt_count !== $claim['previousAttempts'] + 1
                || ! $locked->last_attempt_at?->greaterThan(now()->subSeconds($timeout))
                || $lockedOrder->stays_reservation_id !== null
                || ! in_array($lockedOrder->status, [DirectBookingOrderStatus::Cotado, DirectBookingOrderStatus::AtencaoOperacional], true)
                || $lockedOrder->payment_status !== null || $this->paymentRequiresReconciliation($lockedOrder)
                || DirectBookingStaysAction::query()->where('direct_booking_order_id', $lockedOrder->id)
                    ->where('action_type', 'cancel_reservation')->whereIn('status', ['processing', 'unknown', 'attention_required'])->exists()) {
                return false;
            }

            // A stale recovery may reconcile this attempt but must never resend it.
            $locked->claim_token = null;
            $locked->save();

            return true;
        });
    }

    /** Release only our claim and record failure while holding the same order lock. */
    private function rejectUnwrittenClaim(DirectBookingStaysAction $action, DirectBookingOrder $order, array $claim, string $code, string $message): array
    {
        return DB::transaction(function () use ($action, $order, $claim, $code, $message): array {
            DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $locked = DirectBookingStaysAction::query()->lockForUpdate()->findOrFail($action->id);
            $timeout = max(10, (int) config('direct-booking.reservation_claim_timeout_seconds', 60));
            if ($locked->status !== 'processing' || $locked->claim_token !== $claim['token']
                || $locked->attempt_count !== $claim['previousAttempts'] + 1
                || ! $locked->last_attempt_at?->greaterThan(now()->subSeconds($timeout))) {
                return $this->result(false, 'reservation_claim_lost', 'A tentativa de pré-reserva perdeu sua autorização de envio.');
            }
            $locked->forceFill(['status' => 'pending', 'attempt_count' => $claim['previousAttempts'], 'last_attempt_at' => null, 'claim_token' => null])->save();

            return $this->attention($order, $code, $message);
        });
    }

    /** @param array<string, mixed> $payload */
    private function action(DirectBookingOrder $order, string $type, array $payload): DirectBookingStaysAction
    {
        $key = 'direct-booking:'.$order->id.':'.$type;
        $snapshot = $payload;
        if ($type === 'create_client') {
            unset($snapshot['fName'], $snapshot['lName'], $snapshot['email'], $snapshot['phones'], $snapshot['documents']);
        }
        try {
            return DirectBookingStaysAction::query()->firstOrCreate(
                ['direct_booking_order_id' => $order->id, 'action_type' => $type],
                ['status' => 'pending', 'idempotency_key' => $key, 'request_snapshot' => $snapshot],
            );
        } catch (UniqueConstraintViolationException) {
            return DirectBookingStaysAction::query()->where('direct_booking_order_id', $order->id)->where('action_type', $type)->firstOrFail();
        }
    }

    /** @param array<string, mixed> $snapshot */
    private function markActionSucceeded(DirectBookingStaysAction $action, string $externalId, array $snapshot): void
    {
        $action->forceFill([
            'status' => 'succeeded',
            'external_id' => $externalId,
            'response_snapshot' => $snapshot,
            'error_code' => null,
            'error_message' => null,
            'completed_at' => now(),
        ])->save();
    }

    /** @param array<string, mixed> $reservation */
    private function markReleased(DirectBookingStaysAction $action, DirectBookingOrder $order, array $reservation): array
    {
        $snapshot = array_intersect_key($reservation, array_flip(['_id', 'id', '_idlisting', 'type', 'checkInDate', 'checkOutDate']));
        DB::transaction(function () use ($action, $order, $snapshot): void {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            $lockedAction = DirectBookingStaysAction::query()->lockForUpdate()->findOrFail($action->id);
            $this->markActionSucceeded($lockedAction, $lockedOrder->stays_reservation_id ?? '', $snapshot);

            $paymentRequiresReview = $this->paymentRequiresReconciliation($lockedOrder);
            $lockedOrder->reservation_status = 'canceled';
            if ($paymentRequiresReview
                && in_array($lockedOrder->status, [DirectBookingOrderStatus::LiberacaoPendente, DirectBookingOrderStatus::Expirado], true)) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::AtencaoOperacional, [
                    'source' => 'stays_release_after_payment_change',
                    'code' => 'payment_state_changed_during_reservation_release',
                ]);
            } elseif (! $paymentRequiresReview && in_array($lockedOrder->status, [
                DirectBookingOrderStatus::PreReservado,
                DirectBookingOrderStatus::PagamentoPendente,
                DirectBookingOrderStatus::LiberacaoPendente,
                DirectBookingOrderStatus::AtencaoOperacional,
            ], true)) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::Expirado, ['source' => 'stays_cancel_verified']);
            }
            $events = $lockedOrder->operational_events ?? [];
            $events[] = [
                'event' => $paymentRequiresReview ? 'stays_release_payment_requires_review' : 'stays_release_confirmed',
                'at' => now()->toISOString(),
                'external_id' => $lockedOrder->stays_reservation_id,
                'snapshot' => $snapshot,
                ...($paymentRequiresReview ? ['code' => 'payment_state_changed_during_reservation_release'] : []),
            ];
            $lockedOrder->operational_events = $events;
            $lockedOrder->save();
        });

        $order->refresh();
        if ($order->status === DirectBookingOrderStatus::AtencaoOperacional) {
            return $this->result(false, 'payment_state_changed_during_reservation_release', 'A Stays cancelou a pré-reserva, mas o estado do pagamento mudou durante a liberação. O pedido requer revisão operacional.');
        }

        app(StaysCalendarService::class)->invalidate($order->stays_listing_id);

        return $this->result(true, 'reservation_released', 'A Stays retornou type=canceled. A liberação efetiva do inventário da conta ainda requer validação controlada.');
    }

    /** @param array<string, mixed> $snapshot */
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
                $lockedOrder->transitionTo(DirectBookingOrderStatus::AtencaoOperacional, ['source' => 'stays_reservation', 'code' => $code]);
            }
            $events = $lockedOrder->operational_events ?? [];
            $lastEvent = $events[array_key_last($events)] ?? null;
            if (($lastEvent['event'] ?? null) !== 'stays_attention_required' || ($lastEvent['code'] ?? null) !== $code || ($lastEvent['message'] ?? null) !== $message) {
                $events[] = ['event' => 'stays_attention_required', 'at' => now()->toISOString(), 'code' => $code, 'message' => $message];
                $lockedOrder->operational_events = $events;
            }
            $lockedOrder->reservation_status = $lockedOrder->stays_reservation_id === null ? 'unknown' : $lockedOrder->reservation_status;
            $lockedOrder->save();
        });

        return $this->result(false, $code, $message);
    }

    /** @return array{ready: bool, code: string, message: string} */
    private function attention(DirectBookingOrder $order, string $code, string $message): array
    {
        DB::transaction(function () use ($order, $code, $message): void {
            $lockedOrder = DirectBookingOrder::query()->lockForUpdate()->findOrFail($order->id);
            if (! in_array($lockedOrder->status, [
                DirectBookingOrderStatus::AtencaoOperacional,
                DirectBookingOrderStatus::Expirado,
                DirectBookingOrderStatus::Contestado,
                DirectBookingOrderStatus::ReembolsoPendente,
                DirectBookingOrderStatus::Reembolsado,
                DirectBookingOrderStatus::Concluido,
            ], true)) {
                $lockedOrder->transitionTo(DirectBookingOrderStatus::AtencaoOperacional, ['source' => 'stays_reservation', 'code' => $code]);
            }
            $events = $lockedOrder->operational_events ?? [];
            $lastEvent = $events[array_key_last($events)] ?? null;
            if (($lastEvent['event'] ?? null) !== 'stays_attention_required' || ($lastEvent['code'] ?? null) !== $code || ($lastEvent['message'] ?? null) !== $message) {
                $events[] = ['event' => 'stays_attention_required', 'at' => now()->toISOString(), 'code' => $code, 'message' => $message];
                $lockedOrder->operational_events = $events;
            }
            $lockedOrder->reservation_status = $lockedOrder->stays_reservation_id === null ? 'unknown' : $lockedOrder->reservation_status;
            $lockedOrder->save();
        });

        return $this->result(false, $code, $message);
    }

    /** @return array{ready: bool, code: string, message: string} */
    private function result(bool $ready, string $code, string $message): array
    {
        return ['ready' => $ready, 'code' => $code, 'message' => $message];
    }

    private function paymentRequiresReconciliation(DirectBookingOrder $order): bool
    {
        return in_array($order->payment_status, self::PAYMENT_ATTEMPT_RECONCILIATION_STATUSES, true)
            || $order->paymentAttempts()
                ->whereIn('status', array_merge(['processing'], self::PAYMENT_ATTEMPT_RECONCILIATION_STATUSES))
                ->exists();
    }

    private function chargebackRequiresManualReview(DirectBookingOrder $order): bool
    {
        return $order->status === DirectBookingOrderStatus::Contestado
            || $order->payment_status === 'charged_back';
    }

    private function reservationCorrelation(DirectBookingOrder $order): string
    {
        $ticket = $order->quote_snapshot['lagoa'] ?? null;

        return 'CRCN_DIRECT_ORDER:'.$order->id.($ticket ? "\nLagoa: {$ticket['quantity']} ingresso(s) para {$ticket['date']}. Conferir pagamento e emissão no painel CRCN." : '');
    }

    /** @param array<string, mixed> $reservation */
    private function reservationId(array $reservation): string
    {
        return (string) ($reservation['_id'] ?? $reservation['id'] ?? '');
    }

    /** @param array<string, mixed> $client */
    private function clientId(array $client): string
    {
        return (string) ($client['_id'] ?? $client['id'] ?? '');
    }
}
